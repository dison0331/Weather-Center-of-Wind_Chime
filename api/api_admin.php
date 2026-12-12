<?php
/**
 * api_admin.php —— 管理后台接口：登录、看板、日志、用户、配置、黑名单
 */
if (!defined('IN_PROJECT')) {
    exit('Access Denied');
}

/** 管理员专属登录（要求角色为 admin） */
function adm_login($identity)
{
    $username = str_param('username');
    $password = (string) param('password', '');
    if ($username === '' || $password === '') {
        fail(1001, '请输入管理员账号和密码', 400);
    }
    login_fail_guard('admin_login', client_ip());

    $user = authenticate($username, $password, true);
    session_login($user, client_fingerprint());

    return ['user' => $user];
}

/** 数据看板汇总 */
function adm_overview($identity)
{
    $todayStart = strtotime('today');

    $requestsToday = (int) db_val('SELECT COUNT(*) FROM access_logs WHERE ts >= ?', [$todayStart], 0);
    $usersTotal = (int) db_val('SELECT COUNT(*) FROM users', [], 0);
    $usersBanned = (int) db_val('SELECT COUNT(*) FROM users WHERE status = 0', [], 0);
    $guestTokens = (int) db_val('SELECT COUNT(*) FROM guest_tokens WHERE expires_at > ?', [time()], 0);

    $amap = db_one(
        'SELECT
            SUM(CASE WHEN cached = 0 THEN 1 ELSE 0 END) AS real_calls,
            SUM(CASE WHEN cached = 1 THEN 1 ELSE 0 END) AS cache_hits,
            SUM(CASE WHEN cached = 0 AND ok = 1 THEN 1 ELSE 0 END) AS succ,
            SUM(CASE WHEN cached = 0 AND ok = 0 THEN 1 ELSE 0 END) AS faild,
            AVG(CASE WHEN cached = 0 THEN elapsed_ms END) AS avg_ms
         FROM amap_calls WHERE ts >= ?',
        [$todayStart]
    );
    $real = (int) ($amap['real_calls'] ?? 0);
    $succ = (int) ($amap['succ'] ?? 0);
    $faild = (int) ($amap['faild'] ?? 0);
    $quota = get_config_int('amap_daily_quota', 5000);

    $rows = db_all('SELECT ts FROM access_logs WHERE ts >= ?', [$todayStart]);
    $hourMap = [];
    foreach ($rows as $row) {
        $hour = (int) date('G', (int) $row['ts']);
        $hourMap[$hour] = ($hourMap[$hour] ?? 0) + 1;
    }
    $trend = [];
    for ($h = 0; $h < 24; $h++) {
        $trend[] = ['hour' => $h, 'count' => $hourMap[$h] ?? 0];
    }

    $recent = db_all(
        'SELECT ts, service, ok, http_code, elapsed_ms, info, cached FROM amap_calls ORDER BY id DESC LIMIT 15'
    );
    foreach ($recent as &$row) {
        $row['time'] = date('H:i:s', (int) $row['ts']);
        $row['ok'] = (int) $row['ok'];
        $row['cached'] = (int) $row['cached'];
    }
    unset($row);

    return [
        'requests_today' => $requestsToday,
        'users_total'    => $usersTotal,
        'users_banned'   => $usersBanned,
        'guest_tokens'   => $guestTokens,
        'amap' => [
            'real_calls'   => $real,
            'cache_hits'   => (int) ($amap['cache_hits'] ?? 0),
            'success'      => $succ,
            'failed'       => $faild,
            'success_rate' => $real > 0 ? round($succ / $real * 100, 1) : 100,
            'avg_ms'       => (int) round((float) ($amap['avg_ms'] ?? 0)),
            'quota'        => $quota,
            'quota_used'   => $real,
            'quota_left'   => $quota > 0 ? max(0, $quota - $real) : -1,
        ],
        'trend'        => $trend,
        'recent_calls' => $recent,
    ];
}

/** 访问日志分页查询 */
function adm_logs($identity)
{
    $page = max(1, int_param('page', 1));
    $size = min(100, max(5, int_param('size', 20)));
    $where = [];
    $args = [];

    $ip = trim((string) param('ip', ''));
    if ($ip !== '') {
        $where[] = 'ip LIKE ?';
        $args[] = '%' . $ip . '%';
    }
    $action = trim((string) param('action', ''));
    if ($action !== '') {
        $where[] = 'action LIKE ?';
        $args[] = '%' . $action . '%';
    }
    $uid = int_param('uid', 0);
    if ($uid > 0) {
        $where[] = 'user_id = ?';
        $args[] = $uid;
    }
    $from = trim((string) param('date_from', ''));
    if ($from !== '' && ($tsFrom = strtotime($from . ' 00:00:00')) !== false) {
        $where[] = 'ts >= ?';
        $args[] = $tsFrom;
    }
    $to = trim((string) param('date_to', ''));
    if ($to !== '' && ($tsTo = strtotime($to . ' 00:00:00')) !== false) {
        $where[] = 'ts < ?';
        $args[] = $tsTo + 86400;
    }
    $whereSql = $where ? ' WHERE ' . implode(' AND ', $where) : '';

    $total = (int) db_val('SELECT COUNT(*) FROM access_logs' . $whereSql, $args, 0);
    $offset = ($page - 1) * $size;
    $items = db_all(
        'SELECT id, created_at, ip, fingerprint, user_id, action, method, status, code, elapsed_ms, ua
         FROM access_logs' . $whereSql . ' ORDER BY id DESC LIMIT ' . $size . ' OFFSET ' . $offset,
        $args
    );
    foreach ($items as &$row) {
        $row['id'] = (int) $row['id'];
        $row['status'] = (int) $row['status'];
        $row['code'] = (int) $row['code'];
        $row['elapsed_ms'] = (int) $row['elapsed_ms'];
        $row['user_id'] = $row['user_id'] === null ? null : (int) $row['user_id'];
    }
    unset($row);

    return ['page' => $page, 'size' => $size, 'total' => $total, 'pages' => (int) ceil($total / $size), 'items' => $items];
}

/** 账号列表 */
function adm_users($identity)
{
    $page = max(1, int_param('page', 1));
    $size = min(100, max(5, int_param('size', 20)));
    $keyword = trim((string) param('keyword', ''));
    $where = '';
    $args = [];
    if ($keyword !== '') {
        $where = ' WHERE u.username LIKE ? OR u.last_ip LIKE ? OR u.email LIKE ?';
        $args = ['%' . $keyword . '%', '%' . $keyword . '%', '%' . $keyword . '%'];
    }
    $total = (int) db_val('SELECT COUNT(*) FROM users u' . $where, $args, 0);
    $offset = ($page - 1) * $size;
    $items = db_all(
        'SELECT u.id, u.username, u.email, u.role, u.status, u.account_state,
                u.warning, u.warned_at, u.last_ip, u.last_login_at, u.created_at,
                (SELECT COUNT(*) FROM user_cities c WHERE c.user_id = u.id) AS city_count
         FROM users u' . $where . ' ORDER BY u.id DESC LIMIT ' . $size . ' OFFSET ' . $offset,
        $args
    );
    foreach ($items as &$row) {
        $row['id'] = (int) $row['id'];
        $row['status'] = (int) $row['status'];
        $row['city_count'] = (int) $row['city_count'];
    }
    unset($row);
    return ['page' => $page, 'size' => $size, 'total' => $total, 'pages' => (int) ceil($total / $size), 'items' => $items];
}

/** 新增用户（管理员创建，不受注册开关限制） */
function adm_user_create($identity)
{
    $username = str_param('username');
    $password = (string) param('password', '');
    $email = trim((string) param('email', ''));

    if (!valid_username($username)) {
        fail(1001, '用户名需为 3-20 位字母、数字、下划线或中文', 400);
    }
    $generated = false;
    if ($password === '') {
        $password = random_token(6);
        $generated = true;
    }
    if (strlen($password) < 6 || strlen($password) > 72) {
        fail(1001, '密码长度需为 6-72 位', 400);
    }
    if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        fail(1001, '验证邮箱格式无效', 400);
    }
    if (db_val('SELECT id FROM users WHERE username = ?', [$username])) {
        fail(1009, '用户名已存在', 409);
    }
    if ($email !== '' && db_val('SELECT id FROM users WHERE email = ?', [$email])) {
        fail(1009, '邮箱已被使用', 409);
    }

    try {
        db_exec(
            'INSERT INTO users (username, password_hash, role, status, email, account_state, warning, warned_at, fingerprint, last_ip, created_at)
             VALUES (?, ?, ?, 1, ?, ?, ?, ?, ?, ?, ?)',
            [
                $username,
                password_hash($password, PASSWORD_DEFAULT),
                'user',
                $email,
                'active',
                '',
                '',
                '',
                '',
                date('Y-m-d H:i:s'),
            ]
        );
    } catch (PDOException $e) {
        fail(1009, '用户名或邮箱已存在', 409);
    }

    return [
        'id'                 => (int) db()->lastInsertId(),
        'username'           => $username,
        'email'              => $email,
        'generated_password' => $generated ? $password : null,
    ];
}

/** 停用 / 启用 / 封禁账号 */
function adm_user_action($identity)
{
    $id = int_param('id');
    $action = str_param('action');
    $states = ['enable' => 'active', 'disable' => 'disabled', 'ban' => 'banned'];
    if ($id <= 0 || !isset($states[$action])) {
        fail(1001, '参数无效', 400);
    }

    $target = db_one('SELECT id, role, status, account_state FROM users WHERE id = ?', [$id]);
    if (!$target) {
        fail(1001, '账号不存在', 404);
    }
    if ($id === (int) $identity['user_id'] && $action !== 'enable') {
        fail(1001, '不能停用或封禁当前登录账号', 400);
    }
    if ($action !== 'enable' && $target['role'] === 'admin') {
        $adminCount = (int) db_val(
            "SELECT COUNT(*) FROM users WHERE role = 'admin' AND status = 1 AND account_state = 'active'",
            [],
            0
        );
        if ($adminCount <= 1) {
            fail(1001, '不能停用或封禁最后一个可用管理员', 400);
        }
    }

    $status = $action === 'enable' ? 1 : 0;
    $state = $states[$action];
    db_exec('UPDATE users SET status = ?, account_state = ? WHERE id = ?', [$status, $state, $id]);
    return ['id' => $id, 'status' => $status, 'account_state' => $state];
}

/** 封禁 / 解封账号（兼容旧接口） */
function adm_user_status($identity)
{
    $id = int_param('id');
    $status = int_param('status', -1);
    if ($id <= 0 || !in_array($status, [0, 1], true)) {
        fail(1001, '参数无效', 400);
    }
    $target = db_one('SELECT id, role, status FROM users WHERE id = ?', [$id]);
    if (!$target) {
        fail(1001, '账号不存在', 404);
    }
    if ($id === (int) $identity['user_id'] && $status === 0) {
        fail(1001, '不能封禁当前登录账号', 400);
    }
    if ($target['role'] === 'admin' && $status === 0) {
        $adminCount = (int) db_val(
            "SELECT COUNT(*) FROM users WHERE role = 'admin' AND status = 1 AND account_state = 'active'",
            [],
            0
        );
        if ($adminCount <= 1) {
            fail(1001, '不能封禁最后一个可用管理员', 400);
        }
    }
    $state = $status === 1 ? 'active' : 'banned';
    db_exec('UPDATE users SET status = ?, account_state = ? WHERE id = ?', [$status, $state, $id]);
    return ['id' => $id, 'status' => $status, 'account_state' => $state];
}

/** 警告 / 清除警告 */
function adm_user_warn($identity)
{
    $id = int_param('id');
    $warning = trim((string) param('warning', ''));
    if ($id <= 0) {
        fail(1001, '缺少用户 ID', 400);
    }
    if (!db_val('SELECT id FROM users WHERE id = ?', [$id])) {
        fail(1001, '账号不存在', 404);
    }
    if (text_len($warning) > 200) {
        $warning = text_cut($warning, 200);
    }
    $warnedAt = $warning === '' ? '' : date('Y-m-d H:i:s');
    db_exec('UPDATE users SET warning = ?, warned_at = ? WHERE id = ?', [$warning, $warnedAt, $id]);
    return ['id' => $id, 'warning' => $warning, 'warned_at' => $warnedAt];
}

/** 重置指定用户密码；密码为空时自动生成 */
function adm_user_reset_password($identity)
{
    $id = int_param('id');
    $password = (string) param('password', '');
    if ($id <= 0) {
        fail(1001, '缺少用户 ID', 400);
    }
    if (!db_val('SELECT id FROM users WHERE id = ?', [$id])) {
        fail(1001, '账号不存在', 404);
    }
    $generated = false;
    if ($password === '') {
        $password = random_token(6);
        $generated = true;
    }
    if (strlen($password) < 6 || strlen($password) > 72) {
        fail(1001, '新密码长度需为 6-72 位', 400);
    }
    db_exec('UPDATE users SET password_hash = ? WHERE id = ?', [password_hash($password, PASSWORD_DEFAULT), $id]);
    return ['id' => $id, 'generated_password' => $generated ? $password : null];
}

/** 配置文件中缺失的默认键（按默认配置顺序） */
function adm_config_missing_keys()
{
    $raw = @file_get_contents(CONFIG_FILE);
    if ($raw === false) {
        return [];
    }
    try {
        $keys = array_keys(toml_parse($raw));
    } catch (Throwable $e) {
        return [];
    }
    $missing = [];
    foreach (array_keys(default_config()) as $key) {
        if (!in_array($key, $keys, true)) {
            $missing[] = $key;
        }
    }
    return $missing;
}

/** 读取系统配置（config.toml） */
function adm_config_get($identity)
{
    $all = config_all(true);
    $result = [];
    foreach (array_keys(default_config()) as $key) {
        $result[$key] = $all[$key] ?? '';
    }
    $mtime = @filemtime(CONFIG_FILE);
    $result['updated_at'] = $mtime ? date('Y-m-d H:i:s', $mtime) : '';
    return ['config' => $result, 'file' => basename(CONFIG_FILE), 'missing' => adm_config_missing_keys()];
}

/** 一键补齐缺失的配置键（仅补默认键，不覆盖已有值） */
function adm_config_fill($identity)
{
    if (defined('CONFIG_PARSE_ERROR') && CONFIG_PARSE_ERROR !== '') {
        fail(1001, 'config.toml 存在语法错误，请先修复文件：' . CONFIG_PARSE_ERROR, 400);
    }
    if (!is_file(CONFIG_FILE) || !is_readable(CONFIG_FILE)) {
        fail(1001, '配置文件不存在或不可读：' . CONFIG_FILE, 400);
    }
    $missingKeys = adm_config_missing_keys();
    if (empty($missingKeys)) {
        return [
            'filled' => [],
            'count'  => 0,
            'config' => adm_config_get($identity)['config'],
            'file'   => basename(CONFIG_FILE),
        ];
    }

    $defaults = default_config();
    $pairs = [];
    foreach ($missingKeys as $key) {
        if (array_key_exists($key, $defaults)) {
            $pairs[$key] = $defaults[$key];
        }
    }
    try {
        set_config_many($pairs);
    } catch (Throwable $e) {
        error_log('[config] 补键失败：' . $e->getMessage());
        fail(5000, '补键失败：' . $e->getMessage(), 500);
    }

    return [
        'filled' => array_keys($pairs),
        'count'  => count($pairs),
        'config' => adm_config_get($identity)['config'],
        'file'   => basename(CONFIG_FILE),
    ];
}

/** 保存系统配置（写入 config.toml，支持热重载） */
function adm_config_save($identity)
{
    $input = param('config', []);
    if (is_string($input)) {
        $decoded = json_decode($input, true);
        $input = is_array($decoded) ? $decoded : [];
    }
    if (!is_array($input) || empty($input)) {
        fail(1001, '没有可保存的配置', 400);
    }
    if (defined('CONFIG_PARSE_ERROR') && CONFIG_PARSE_ERROR !== '') {
        fail(1001, 'config.toml 存在语法错误，请先修复文件：' . CONFIG_PARSE_ERROR, 400);
    }

    $stringFields = [
        'site_name'             => 60,
        'site_icon'             => 4000,
        'app_version'           => 30,
        'update_manifest_url'   => 300,
        'admin_email'           => 254,
        'timezone'              => 60,
        'default_city'          => 50,
        'allow_origin'          => 300,
        'database_path'         => 300,
        'amap_web_key'          => 200,
        'amap_web_secret'       => 200,
        'amap_js_key'           => 200,
        'amap_js_security_code' => 200,
        'oidc_issuer'           => 300,
        'oidc_client_id'        => 200,
        'oidc_client_secret'    => 200,
        'oidc_scopes'           => 200,
        'oidc_button_text'      => 30,
    ];
    $enumFields = [
        'register_enabled' => ['0', '1'],
        'show_map'          => ['0', '1'],
        'update_source_type' => ['manifest', 'github'],
        'trust_proxy'      => ['0', '1'],
        'language'         => ['zh-CN', 'en-US'],
        'oidc_enabled'     => ['0', '1'],
        'oidc_auto_create' => ['0', '1'],
    ];
    $numberRanges = [
        'auto_refresh'          => [30, 86400],
        'amap_daily_quota'      => [0, 100000000],
        'guest_rate_limit'      => [0, 100000],
        'guest_amap_rate_limit' => [0, 100000],
        'user_rate_limit'       => [0, 100000],
        'rate_window'           => [10, 3600],
        'login_fail_limit'      => [0, 10000],
        'login_fail_window'     => [60, 86400],
        'guest_token_ttl'       => [60, 604800],
        'cache_ttl_weather'     => [0, 86400],
        'cache_ttl_tips'        => [0, 86400],
        'cache_ttl_regeo'       => [0, 604800],
        'cache_ttl_geocode'     => [0, 604800],
        'log_retain_days'       => [1, 365],
    ];

    $pairs = [];
    foreach ($stringFields as $key => $maxLen) {
        if (!array_key_exists($key, $input)) {
            continue;
        }
        $value = trim((string) $input[$key]);
        if (text_len($value) > $maxLen) {
            fail(1001, $key . ' 内容过长', 400);
        }
        $pairs[$key] = $value;
    }
    foreach ($enumFields as $key => $allowed) {
        if (!array_key_exists($key, $input)) {
            continue;
        }
        $value = (string) $input[$key];
        if (!in_array($value, $allowed, true)) {
            fail(1001, $key . ' 取值无效', 400);
        }
        $pairs[$key] = $value;
    }
    foreach ($numberRanges as $key => $range) {
        if (!array_key_exists($key, $input)) {
            continue;
        }
        if (!is_numeric($input[$key])) {
            fail(1001, $key . ' 必须为数字', 400);
        }
        $value = (int) $input[$key];
        if ($value < $range[0] || $value > $range[1]) {
            fail(1001, $key . ' 超出允许范围 ' . $range[0] . '~' . $range[1], 400);
        }
        $pairs[$key] = (string) $value;
    }

    if (isset($pairs['timezone']) && !toml_valid_timezone($pairs['timezone'])) {
        fail(1001, '时区无效，请填写 IANA 时区（如 Asia/Shanghai）', 400);
    }
    if (isset($pairs['app_version']) && $pairs['app_version'] !== ''
        && !preg_match('/^\d{1,3}\.\d{1,3}\.\d{1,3}(?:\.\d{1,9})?$/', $pairs['app_version'])) {
        fail(1001, '版本号格式应为 X.Y.Z.N（兼容旧三段 X.Y.Z）', 400);
    }
    if (isset($pairs['admin_email']) && $pairs['admin_email'] !== ''
        && !filter_var($pairs['admin_email'], FILTER_VALIDATE_EMAIL)) {
        fail(1001, '验证邮箱格式无效', 400);
    }
    if (isset($pairs['site_icon']) && $pairs['site_icon'] !== ''
        && preg_match('/^[a-z][a-z0-9+.\-]*:/i', $pairs['site_icon'])
        && !preg_match('#^(https?://|data:image/)#i', $pairs['site_icon'])) {
        fail(1001, '站点图标仅支持 http(s)、data:image 或相对路径', 400);
    }
    if (isset($pairs['database_path']) && $pairs['database_path'] !== '') {
        $target = toml_resolve_path($pairs['database_path'], APP_ROOT);
        $dbDir = dirname($target);
        if (!is_dir($dbDir) || !is_writable($dbDir)) {
            fail(1001, '数据库目录不存在或不可写：' . $dbDir, 400);
        }
        if (in_array(strtolower(pathinfo($target, PATHINFO_EXTENSION)), ['php', 'toml', 'sql', 'ini', 'md', 'html'], true)) {
            fail(1001, '数据库路径不能指向代码或配置文件', 400);
        }
        if (is_dir($target)) {
            fail(1001, '数据库路径不能指向目录', 400);
        }
        if (is_file($target) && !is_writable($target)) {
            fail(1001, '数据库文件不可写：' . $target, 400);
        }
    }
    if (isset($pairs['update_manifest_url']) && $pairs['update_manifest_url'] !== ''
        && !preg_match('#^https://[^\s]+$#i', $pairs['update_manifest_url'])) {
        fail(1001, '更新清单 URL 必须为 HTTPS 地址', 400);
    }
    if (isset($pairs['allow_origin']) && $pairs['allow_origin'] !== '') {
        foreach (explode(',', $pairs['allow_origin']) as $origin) {
            $origin = trim($origin);
            if ($origin !== '' && !preg_match('#^https?://[^\s/]+$#i', $origin)) {
                fail(1001, '跨域白名单格式应为 https://域名', 400);
            }
        }
    }
    if (empty($pairs)) {
        fail(1001, '没有可保存的配置', 400);
    }

    try {
        set_config_many($pairs);
    } catch (Throwable $e) {
        error_log('[config] 保存失败：' . $e->getMessage());
        fail(5000, '配置保存失败：' . $e->getMessage(), 500);
    }

    $deferred = [];
    foreach (['app_version', 'timezone', 'language', 'database_path'] as $key) {
        if (array_key_exists($key, $pairs)) {
            $deferred[] = $key;
        }
    }
    $mtime = @filemtime(CONFIG_FILE);
    return [
        'saved'      => array_keys($pairs),
        'deferred'   => $deferred,
        'config'     => config_all(true),
        'updated_at' => $mtime ? date('Y-m-d H:i:s', $mtime) : '',
        'file'       => basename(CONFIG_FILE),
    ];
}

/** 修改当前管理员密码 */
function adm_change_password($identity)
{
    $old = (string) param('old_password', '');
    $new = (string) param('new_password', '');
    if ($old === '' || $new === '') {
        fail(1001, '请填写当前密码和新密码', 400);
    }
    if (strlen($new) < 6 || strlen($new) > 72) {
        fail(1001, '新密码长度需为 6-72 位', 400);
    }
    $user = db_one('SELECT id, password_hash FROM users WHERE id = ?', [$identity['user_id']]);
    if (!$user || !password_verify($old, $user['password_hash'])) {
        fail(1007, '当前密码不正确', 401);
    }
    if (password_verify($new, $user['password_hash'])) {
        fail(1001, '新密码不能与当前密码相同', 400);
    }
    db_exec('UPDATE users SET password_hash = ? WHERE id = ?', [password_hash($new, PASSWORD_DEFAULT), $identity['user_id']]);
    return ['changed' => true];
}

/** 黑名单列表 */
function adm_blacklist_list($identity)
{
    $items = db_all('SELECT id, type, value, reason, created_at FROM blacklist ORDER BY id DESC LIMIT 500');
    foreach ($items as &$row) {
        $row['id'] = (int) $row['id'];
    }
    unset($row);
    return ['items' => $items];
}

/** 添加黑名单（IP / 指纹） */
function adm_blacklist_add($identity)
{
    $type = str_param('type');
    $value = trim((string) param('value', ''));
    $reason = trim((string) param('reason', ''));

    if (!in_array($type, ['ip', 'fingerprint'], true) || $value === '') {
        fail(1001, '请提供有效的类型和值', 400);
    }
    if ($type === 'ip' && !filter_var($value, FILTER_VALIDATE_IP)) {
        fail(1001, 'IP 地址格式无效', 400);
    }
    if ($type === 'fingerprint' && !valid_fingerprint($value)) {
        fail(1001, '浏览器指纹格式无效', 400);
    }
    if (text_len($reason) > 100) {
        $reason = text_cut($reason, 100);
    }

    db_exec(
        'INSERT OR REPLACE INTO blacklist (type, value, reason, created_at) VALUES (?, ?, ?, ?)',
        [$type, $value, $reason, date('Y-m-d H:i:s')]
    );
    return ['type' => $type, 'value' => $value];
}

/** 删除黑名单 */
function adm_blacklist_delete($identity)
{
    $id = int_param('id');
    if ($id <= 0) {
        fail(1001, '缺少记录 ID', 400);
    }
    $stmt = db_exec('DELETE FROM blacklist WHERE id = ?', [$id]);
    if ($stmt->rowCount() === 0) {
        fail(1001, '记录不存在', 404);
    }
    return ['id' => $id];
}

return [
    'admin_login'            => ['auth' => 'public', 'rate' => false, 'handler' => 'adm_login'],
    'admin_overview'         => ['auth' => 'admin', 'rate' => false, 'handler' => 'adm_overview'],
    'admin_logs'             => ['auth' => 'admin', 'rate' => false, 'handler' => 'adm_logs'],
    'admin_users'            => ['auth' => 'admin', 'rate' => false, 'handler' => 'adm_users'],
    'admin_user_create'      => ['auth' => 'admin', 'rate' => false, 'handler' => 'adm_user_create'],
    'admin_user_action'      => ['auth' => 'admin', 'rate' => false, 'handler' => 'adm_user_action'],
    'admin_user_status'      => ['auth' => 'admin', 'rate' => false, 'handler' => 'adm_user_status'],
    'admin_user_warn'        => ['auth' => 'admin', 'rate' => false, 'handler' => 'adm_user_warn'],
    'admin_user_reset_password' => ['auth' => 'admin', 'rate' => false, 'handler' => 'adm_user_reset_password'],
    'admin_config_get'       => ['auth' => 'admin', 'rate' => false, 'handler' => 'adm_config_get'],
    'admin_config_save'      => ['auth' => 'admin', 'rate' => false, 'handler' => 'adm_config_save'],
    'admin_config_fill'      => ['auth' => 'admin', 'rate' => false, 'handler' => 'adm_config_fill'],
    'admin_change_password'  => ['auth' => 'admin', 'rate' => false, 'handler' => 'adm_change_password'],
    'admin_blacklist_list'   => ['auth' => 'admin', 'rate' => false, 'handler' => 'adm_blacklist_list'],
    'admin_blacklist_add'    => ['auth' => 'admin', 'rate' => false, 'handler' => 'adm_blacklist_add'],
    'admin_blacklist_delete' => ['auth' => 'admin', 'rate' => false, 'handler' => 'adm_blacklist_delete'],
];