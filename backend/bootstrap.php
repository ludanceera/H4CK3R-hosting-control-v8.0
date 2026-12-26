<?php
/**
 * Единая точка входа для backend-кода.
 * Подключает конфиг, автозагрузчик, сессию, заголовки безопасности и helpers.
 */

declare(strict_types=1);

if (!defined('PANEL_ROOT')) {
    define('PANEL_ROOT', dirname(__DIR__));
}

$GLOBALS['panel_config'] = require __DIR__ . '/config/config.php';

if (!function_exists('panel_config')) {
    function panel_config(?string $path = null, mixed $default = null): mixed
    {
        $config = $GLOBALS['panel_config'] ?? [];
        if ($path === null || $path === '') {
            return $config;
        }

        $value = $config;
        foreach (explode('.', $path) as $key) {
            if (!is_array($value) || !array_key_exists($key, $value)) {
                return $default;
            }
            $value = $value[$key];
        }

        return $value;
    }
}

spl_autoload_register(static function (string $class): void {
    $prefix = 'Panel\\';
    if (!str_starts_with($class, $prefix)) {
        return;
    }

    $relative = str_replace('\\', '/', substr($class, strlen($prefix)));
    $file = __DIR__ . '/' . $relative . '.php';
    // На Linux путь чувствителен к регистру: namespace Panel\Core\* лежит в backend/core/.
    if (!is_file($file)) {
        $dir = strtolower(dirname($relative));
        $file = __DIR__ . '/' . ($dir === '.' ? '' : $dir . '/') . basename($relative) . '.php';
    }
    if (is_file($file)) {
        require_once $file;
    }
});

require_once __DIR__ . '/helpers/functions.php';

// PHP-страницы панели (/frontend/admin/*) доступны только с домена админки
// (и с localhost для разработки), но не с основного домена или чужих Host-ов.
$scriptName = str_replace('\\', '/', (string) ($_SERVER['SCRIPT_NAME'] ?? ''));
if (str_contains($scriptName, '/frontend/admin/') && !panel_admin_access_allowed()) {
    http_response_code(403);
    header('Content-Type: text/plain; charset=UTF-8');
    exit('Доступ к панели разрешён только с домена админки.');
}

$config = panel_config();

date_default_timezone_set((string) panel_config('app.timezone', 'UTC'));

$logDir = (string) panel_config('paths.logs', PANEL_ROOT . '/storage/logs');
if (!is_dir($logDir)) {
    @mkdir($logDir, 0750, true);
}
@ini_set('error_log', $logDir . '/php_errors.log');
@ini_set('log_errors', '1');

if (panel_config('app.debug', false)) {
    @ini_set('display_errors', '1');
    error_reporting(E_ALL);
} else {
    @ini_set('display_errors', '0');
    error_reporting(E_ALL & ~E_DEPRECATED);
}

// Сессия: единые безопасные настройки для всех страниц.
if (session_status() !== PHP_SESSION_ACTIVE) {
    $isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https')
        || (int) ($_SERVER['SERVER_PORT'] ?? 0) === 443;

    $cookieSecure = (bool) panel_config('security.cookie_secure', true);
    // На локальном http не выставляем Secure, иначе браузер не сохранит cookie.
    if (!$isHttps && in_array(strtolower((string) ($_SERVER['HTTP_HOST'] ?? '')), ['localhost', '127.0.0.1'], true)) {
        $cookieSecure = false;
    }
    if (!$isHttps && (int) ($_SERVER['SERVER_PORT'] ?? 80) !== 443) {
        $cookieSecure = false;
    }

    session_name('PANEL_SESSID');
    session_set_cookie_params([
        'lifetime' => (int) panel_config('security.session_lifetime', 3600),
        'path' => '/',
        'domain' => '',
        'secure' => $cookieSecure,
        'httponly' => true,
        'samesite' => (string) panel_config('security.cookie_samesite', 'Lax'),
    ]);
    session_start();
}

// Базовые защитные заголовки.
if (!headers_sent()) {
    header('X-Content-Type-Options: nosniff');
    header('X-Frame-Options: DENY');
    header('Referrer-Policy: strict-origin-when-cross-origin');
    header('Permissions-Policy: geolocation=(), microphone=(), camera=()');
    header("Content-Security-Policy: default-src 'self'; img-src 'self' data: https:; style-src 'self' 'unsafe-inline' https://fonts.googleapis.com https://cdnjs.cloudflare.com; font-src 'self' https://fonts.gstatic.com https://cdnjs.cloudflare.com data:; script-src 'self' 'unsafe-inline'; connect-src 'self'; frame-ancestors 'none'; base-uri 'self'; form-action 'self'");
}
