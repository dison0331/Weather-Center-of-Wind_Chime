<?php
/**
 * oidc-callback.php —— OIDC / SSO 登录回调入口（浏览器重定向回本站）
 *
 * 由 IdP（authentik 等）在授权后重定向到此地址，须与 Provider 中登记的 Redirect URI 完全一致。
 * 逻辑集中在 api/api_oidc.php 的 oidc_handle_callback()，处理结果一律 302 回 user.html / admin.html。
 */
define('IN_PROJECT', true);

require_once __DIR__ . '/api/config.php';
require_once __DIR__ . '/api/helpers.php';
require_once __DIR__ . '/api/db.php';
require_once __DIR__ . '/api/auth.php';
require_once __DIR__ . '/api/api_oidc.php';

ini_set('display_errors', '0');
error_reporting(E_ALL);
header_remove('X-Powered-By');

if (session_status() !== PHP_SESSION_ACTIVE) {
    session_name(SESSION_NAME);
    $secureCookie = is_https();
    if (PHP_VERSION_ID >= 70300) {
        session_set_cookie_params([
            'lifetime' => 0,
            'path'     => '/',
            'domain'   => '',
            'secure'   => $secureCookie,
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
    } else {
        session_set_cookie_params(0, '/; samesite=Lax', '', $secureCookie, true);
    }
    @session_start();
}

try {
    if (defined('CONFIG_PARSE_ERROR') && CONFIG_PARSE_ERROR !== '') {
        throw new RuntimeException('config.toml 语法错误：' . CONFIG_PARSE_ERROR);
    }
    db_init();
    oidc_handle_callback();
} catch (Throwable $e) {
    error_log('[oidc-callback] ' . $e->getMessage());
    $msg = $e->getMessage() !== '' ? $e->getMessage() : 'SSO 登录失败';
    if (!headers_sent()) {
        http_response_code(302);
        header('Location: user.html?oidc=error&msg=' . rawurlencode($msg));
    }
    exit;
}
