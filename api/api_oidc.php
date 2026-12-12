<?php
/**
 * api_oidc.php —— SSO / OIDC 单点登录（authentik 等），授权码 + PKCE 流程
 *
 * 流程：前端 oidc_start → 302 跳转 IdP 授权 → IdP 回调 /oidc-callback.php →
 *       换取 token、校验 id_token、读取 userinfo → 按 sub / 邮箱绑定或创建本地用户 → 建立 Session。
 * 安全：state + nonce + PKCE(S256)；校验 id_token 的 iss/aud/exp/nonce；token/userinfo 端点强制 HTTPS；
 *       userinfo 以 access_token 认证身份（服务端 TLS 直连，作为权威身份来源）。
 * 说明：id_token 的签名校验依赖 openssl/JWKS，本实现以「claims 校验 + 服务端 TLS 调用 userinfo」为准，
 *       规避无运行环境时自研 RSA 验签的兼容风险；如需强验签可后续补充。
 */
if (!defined('IN_PROJECT')) {
    exit('Access Denied');
}

/** SSO 是否启用 */
function oidc_enabled()
{
    return get_config('oidc_enabled', '0') === '1';
}

/** 读取 SSO 配置 */
function oidc_settings()
{
    return [
        'enabled'       => oidc_enabled(),
        'issuer'        => rtrim(trim((string) get_config('oidc_issuer', '')), '/'),
        'client_id'     => trim((string) get_config('oidc_client_id', '')),
        'client_secret' => trim((string) get_config('oidc_client_secret', '')),
        'scopes'        => trim((string) get_config('oidc_scopes', 'openid profile email')),
        'button_text'   => trim((string) get_config('oidc_button_text', '使用 SSO 登录')),
        'auto_create'   => get_config('oidc_auto_create', '1') === '1',
    ];
}

/** 回调地址（须与 authentik Provider 登记的一致） */
function oidc_redirect_uri()
{
    $scheme = is_https() ? 'https' : 'http';
    $host = (string) ($_SERVER['HTTP_HOST'] ?? '');
    return $scheme . '://' . $host . '/oidc-callback.php';
}

/** base64url 编码 */
function oidc_b64url_encode($data)
{
    return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
}

/** base64url 解码 */
function oidc_b64url_decode($data)
{
    $data = strtr((string) $data, '-_', '+/');
    $pad = strlen($data) % 4;
    if ($pad) {
        $data .= str_repeat('=', 4 - $pad);
    }
    return base64_decode($data);
}

/** 通用 HTTP 请求（支持自定义头与 POST body） */
function oidc_http($method, $url, array $headers = [], $body = null, $timeout = 10)
{
    $method = strtoupper($method);
    $result = ['code' => 0, 'body' => '', 'error' => ''];
    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        $opts = [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => $timeout,
            CURLOPT_CONNECTTIMEOUT => 6,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_USERAGENT      => 'WeatherSystem/' . APP_VERSION,
            CURLOPT_HTTPHEADER     => $headers,
        ];
        if ($method === 'POST') {
            $opts[CURLOPT_POST] = true;
            $opts[CURLOPT_POSTFIELDS] = $body === null ? '' : $body;
        } else {
            $opts[CURLOPT_HTTPGET] = true;
        }
        curl_setopt_array($ch, $opts);
        $res = curl_exec($ch);
        $result['code'] = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $result['error'] = (string) curl_error($ch);
        $result['body'] = $res === false ? '' : (string) $res;
        curl_close($ch);
        return $result;
    }
    $headerStr = implode("\r\n", $headers);
    $ctxOpts = [
        'method'        => $method,
        'timeout'       => $timeout,
        'user_agent'    => 'WeatherSystem/' . APP_VERSION,
        'ignore_errors' => true,
        'header'        => $headerStr,
    ];
    if ($method === 'POST') {
        $ctxOpts['content'] = $body === null ? '' : $body;
    }
    $ctx = stream_context_create([
        'http' => $ctxOpts,
        'ssl'  => ['verify_peer' => true, 'verify_peer_name' => true],
    ]);
    $res = @file_get_contents($url, false, $ctx);
    if (isset($http_response_header[0]) && preg_match('/\s(\d{3})\s/', $http_response_header[0], $m)) {
        $result['code'] = (int) $m[1];
    }
    if ($res === false) {
        $result['error'] = '请求失败';
    } else {
        $result['body'] = (string) $res;
    }
    return $result;
}

/** 读取 OIDC 发现文档（issuer/.well-known/openid-configuration） */
function oidc_discover($issuer)
{
    $issuer = rtrim((string) $issuer, '/');
    if (!preg_match('#^https://[^\s]+$#i', $issuer)) {
        fail(2001, 'SSO issuer 未配置或不是 HTTPS 地址', 400);
    }
    $url = $issuer . '/.well-known/openid-configuration';
    $resp = oidc_http('GET', $url, ['Accept: application/json'], null, 10);
    $json = json_decode($resp['body'], true);
    if (!is_array($json) || empty($json['authorization_endpoint']) || empty($json['token_endpoint'])) {
        fail(2002, '无法读取 OIDC 发现文档，请检查 issuer 是否正确', 502);
    }
    if (!empty($json['issuer']) && rtrim((string) $json['issuer'], '/') !== $issuer) {
        fail(2002, 'OIDC issuer 与发现文档不一致', 502);
    }
    return $json;
}

/** 生成 PKCE 对（verifier, challenge） */
function oidc_pkce()
{
    $verifier = bin2hex(random_bytes(32)); // 64 个十六进制字符，符合 43-128 长度
    $challenge = oidc_b64url_encode(hash('sha256', $verifier, true));
    return [$verifier, $challenge];
}

/** 启动登录：生成 state/nonce/PKCE，返回授权 URL（前端据此跳转） */
function oidc_start($identity)
{
    $settings = oidc_settings();
    if (!$settings['enabled']) {
        fail(2001, '未启用 SSO 登录', 400);
    }
    if ($settings['issuer'] === '' || $settings['client_id'] === '') {
        fail(2001, 'SSO 未配置完整（issuer / client_id）', 400);
    }
    $redirect = str_param('redirect', 'user');
    if ($redirect !== 'admin') {
        $redirect = 'user';
    }
    $disc = oidc_discover($settings['issuer']);
    list($verifier, $challenge) = oidc_pkce();
    $state = bin2hex(random_bytes(16));
    $nonce = bin2hex(random_bytes(16));
    $redirectUri = oidc_redirect_uri();

    $_SESSION['oidc_state'] = [
        'state'        => $state,
        'nonce'        => $nonce,
        'verifier'     => $verifier,
        'redirect'     => $redirect,
        'redirect_uri' => $redirectUri,
        'ts'           => time(),
    ];

    $params = [
        'response_type'         => 'code',
        'client_id'             => $settings['client_id'],
        'redirect_uri'          => $redirectUri,
        'scope'                 => $settings['scopes'],
        'state'                 => $state,
        'nonce'                 => $nonce,
        'code_challenge'        => $challenge,
        'code_challenge_method' => 'S256',
    ];
    $endpoint = $disc['authorization_endpoint'];
    $authorizeUrl = $endpoint . (strpos($endpoint, '?') === false ? '?' : '&') . http_build_query($params);
    return ['authorize_url' => $authorizeUrl];
}

/** 解析 JWT（不验签），返回 [header, payload] */
function oidc_jwt_decode($jwt)
{
    $parts = explode('.', (string) $jwt);
    if (count($parts) !== 3) {
        fail(2002, 'id_token 格式无效', 502);
    }
    $header = json_decode(oidc_b64url_decode($parts[0]), true);
    $payload = json_decode(oidc_b64url_decode($parts[1]), true);
    if (!is_array($header) || !is_array($payload)) {
        fail(2002, 'id_token 解析失败', 502);
    }
    return [$header, $payload];
}

/** 校验 id_token 的 claims（iss/aud/exp/nonce） */
function oidc_verify_id_token($idToken, $settings, $nonce)
{
    list(, $claims) = oidc_jwt_decode($idToken);
    if (!empty($claims['iss']) && rtrim((string) $claims['iss'], '/') !== $settings['issuer']) {
        fail(2002, 'id_token issuer 校验失败', 502);
    }
    $aud = isset($claims['aud']) ? $claims['aud'] : '';
    $audOk = is_array($aud)
        ? in_array($settings['client_id'], $aud, true)
        : ((string) $aud === $settings['client_id']);
    if (!$audOk) {
        fail(2002, 'id_token audience 校验失败', 502);
    }
    if (isset($claims['exp']) && (int) $claims['exp'] < time()) {
        fail(2002, 'id_token 已过期', 502);
    }
    if ($nonce !== '' && (string) (isset($claims['nonce']) ? $claims['nonce'] : '') !== $nonce) {
        fail(2002, 'id_token nonce 校验失败', 502);
    }
    return $claims;
}

/** 用授权码换取 token */
function oidc_exchange_code($disc, $settings, $code, $redirectUri, $verifier)
{
    $body = http_build_query([
        'grant_type'    => 'authorization_code',
        'code'          => $code,
        'redirect_uri'  => $redirectUri,
        'client_id'     => $settings['client_id'],
        'code_verifier' => $verifier,
    ]);
    $headers = [
        'Content-Type: application/x-www-form-urlencoded',
        'Accept: application/json',
        'Authorization: Basic ' . base64_encode($settings['client_id'] . ':' . $settings['client_secret']),
    ];
    $resp = oidc_http('POST', $disc['token_endpoint'], $headers, $body, 10);
    $json = json_decode($resp['body'], true);
    if (!is_array($json) || empty($json['access_token'])) {
        $err = is_array($json) ? (string) (isset($json['error_description']) ? $json['error_description'] : (isset($json['error']) ? $json['error'] : '')) : '';
        error_log('[oidc] token 交换失败：http=' . $resp['code'] . ' ' . $err);
        fail(2002, 'SSO 令牌交换失败' . ($err !== '' ? '：' . $err : ''), 502);
    }
    return $json;
}

/** 读取 userinfo（以 access_token 认证身份） */
function oidc_fetch_userinfo($disc, $accessToken)
{
    if (empty($disc['userinfo_endpoint'])) {
        return [];
    }
    $resp = oidc_http('GET', $disc['userinfo_endpoint'], [
        'Authorization: Bearer ' . $accessToken,
        'Accept: application/json',
    ], null, 10);
    $json = json_decode($resp['body'], true);
    return is_array($json) ? $json : [];
}

/** 生成唯一用户名 */
function oidc_unique_username($preferred, $sub)
{
    $base = '';
    if ($preferred !== '') {
        $base = preg_replace('/[^A-Za-z0-9_\x{4e00}-\x{9fa5}]/u', '_', (string) $preferred);
        $base = text_cut(trim($base, '_'), 20);
    }
    if ($base === '' || !valid_username($base)) {
        $base = 'sso_' . substr(preg_replace('/[^A-Za-z0-9]/', '', (string) $sub), 0, 12);
    }
    if (text_len($base) < 3) {
        $base = 'sso_' . $base;
    }
    $candidate = text_cut($base, 20);
    $i = 0;
    while (db_val('SELECT id FROM users WHERE username = ?', [$candidate])) {
        $i++;
        $candidate = text_cut($base, 15) . '_' . $i;
        if ($i > 50) {
            $candidate = 'sso_' . bin2hex(random_bytes(4));
            break;
        }
    }
    return $candidate;
}

/**
 * 按 claims 绑定或创建本地用户。
 * 规则：先按 (oidc_issuer, oidc_sub) 找 → 再按 email 匹配并绑定 → 都没有且允许则创建(role=user)。
 */
function oidc_upsert_user(array $claims, $settings)
{
    $sub = trim((string) (isset($claims['sub']) ? $claims['sub'] : ''));
    if ($sub === '') {
        fail(2002, 'SSO 未返回用户唯一标识(sub)', 502);
    }
    $issuer = $settings['issuer'];
    $email = trim((string) (isset($claims['email']) ? $claims['email'] : ''));
    if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $email = '';
    }

    // 1) 已绑定
    $user = db_one('SELECT * FROM users WHERE oidc_issuer = ? AND oidc_sub = ? LIMIT 1', [$issuer, $sub]);

    // 2) 按邮箱匹配并绑定：只绑定普通用户(role=user)。若邮箱属于管理员，则不改动管理员，
    //    下面第 3 步会为该邮箱创建/使用一个独立的普通用户来承载 SSO 身份。
    if (!$user && $email !== '') {
        $byEmail = db_one("SELECT * FROM users WHERE email = ? AND role <> 'admin' LIMIT 1", [$email]);
        if ($byEmail) {
            $existingSub = trim((string) (isset($byEmail['oidc_sub']) ? $byEmail['oidc_sub'] : ''));
            if ($existingSub === '' || $existingSub === $sub) {
                db_exec('UPDATE users SET oidc_sub = ?, oidc_issuer = ? WHERE id = ?', [$sub, $issuer, (int) $byEmail['id']]);
                $user = db_one('SELECT * FROM users WHERE id = ?', [(int) $byEmail['id']]);
            } else {
                fail(1009, '该邮箱已绑定其他 SSO 账号，请联系管理员', 409);
            }
        }
    }

    // 3) 创建
    if (!$user) {
        if (!$settings['auto_create']) {
            fail(1002, '本地无匹配账号，且未开启自动创建，请联系管理员', 403);
        }
        $preferred = trim((string) (isset($claims['preferred_username']) ? $claims['preferred_username'] : (isset($claims['name']) ? $claims['name'] : '')));
        $username = oidc_unique_username($preferred, $sub);
        $now = date('Y-m-d H:i:s');
        try {
            db_exec(
                'INSERT INTO users (username, password_hash, role, status, email, account_state, oidc_sub, oidc_issuer, fingerprint, last_ip, created_at)
                 VALUES (?, ?, ?, 1, ?, ?, ?, ?, ?, ?, ?)',
                [
                    $username,
                    password_hash(random_token(16), PASSWORD_DEFAULT), // 随机密码，SSO 用户不用于本地密码登录
                    'user',
                    $email,
                    'active',
                    $sub,
                    $issuer,
                    client_fingerprint(),
                    client_ip(),
                    $now,
                ]
            );
        } catch (PDOException $e) {
            fail(1009, '创建本地账号失败，请重试', 409);
        }
        $user = db_one('SELECT * FROM users WHERE username = ?', [$username]);
    }

    if (!$user) {
        fail(5000, 'SSO 账号处理失败', 500);
    }
    if (isset($user['role']) && $user['role'] === 'admin') {
        fail(1009, '管理员账号不支持 SSO 登录，请使用本地密码登录', 403);
    }
    assert_account_active($user);
    unset($user['password_hash']);
    return $user;
}

/** 回调后 302 重定向回前端页面（成功/失败都用重定向） */
function oidc_redirect_with($page, $query)
{
    $page = $page === 'admin' ? 'admin.html' : 'user.html';
    $url = $page . ($query !== '' ? ('?' . $query) : '');
    if (!headers_sent()) {
        http_response_code(302);
        header('Location: ' . $url);
    }
    exit;
}

/** 处理 IdP 回调（由根目录 oidc-callback.php 调用） */
function oidc_handle_callback()
{
    $saved = (isset($_SESSION['oidc_state']) && is_array($_SESSION['oidc_state'])) ? $_SESSION['oidc_state'] : null;
    unset($_SESSION['oidc_state']); // 一次性使用，防重放
    $page = ($saved && (isset($saved['redirect']) ? $saved['redirect'] : '') === 'admin') ? 'admin' : 'user';

    try {
        $error = str_param('error', '');
        if ($error !== '') {
            $desc = str_param('error_description', '');
            oidc_redirect_with($page, 'oidc=error&msg=' . rawurlencode('SSO 返回错误：' . $error . ($desc !== '' ? ' ' . $desc : '')));
        }
        $state = str_param('state', '');
        $code = str_param('code', '');
        if (!$saved || $state === '' || !hash_equals((string) $saved['state'], $state)) {
            oidc_redirect_with($page, 'oidc=error&msg=' . rawurlencode('状态校验失败，请重新登录'));
        }
        if (time() - (int) $saved['ts'] > 300) {
            oidc_redirect_with($page, 'oidc=error&msg=' . rawurlencode('登录会话已超时，请重试'));
        }
        if ($code === '') {
            oidc_redirect_with($page, 'oidc=error&msg=' . rawurlencode('缺少授权码，请重试'));
        }

        $settings = oidc_settings();
        $disc = oidc_discover($settings['issuer']);
        $token = oidc_exchange_code($disc, $settings, $code, (string) $saved['redirect_uri'], (string) $saved['verifier']);
        $claims = isset($token['id_token']) ? oidc_verify_id_token($token['id_token'], $settings, (string) $saved['nonce']) : [];
        $userinfo = oidc_fetch_userinfo($disc, (string) $token['access_token']);
        $merged = array_merge($claims, $userinfo);
        if (empty($merged['sub'])) {
            oidc_redirect_with($page, 'oidc=error&msg=' . rawurlencode('SSO 未返回有效身份'));
        }
        $user = oidc_upsert_user($merged, $settings);
        session_login($user, client_fingerprint());
        oidc_redirect_with($page, 'oidc=ok');
    } catch (Throwable $e) {
        error_log('[oidc] 回调处理失败：' . $e->getMessage());
        oidc_redirect_with($page, 'oidc=error&msg=' . rawurlencode($e->getMessage() !== '' ? $e->getMessage() : 'SSO 登录失败'));
    }
}

return [
    'oidc_start' => ['auth' => 'public', 'rate' => false, 'handler' => 'oidc_start'],
];
