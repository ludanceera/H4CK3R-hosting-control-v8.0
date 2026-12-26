<?php
/**
 * Базовая конфигурация панели.
 *
 * Секреты и настройки конкретного сервера храните в config.local.php —
 * этот файл создаётся установщиком и не должен попадать в git.
 * Любое значение можно переопределить переменной окружения (см. ниже).
 */

$root = dirname(__DIR__, 2);

$config = [
    'app' => [
        'name' => 'H4CK3R Panel',
        'version' => '8.0',
        'debug' => false,
        'timezone' => 'Europe/Moscow',
        // Путь, по которому панель доступна в браузере.
        // Оставьте пустым для автоопределения, например '/panel'.
        'base_path' => '',
        'url' => '',
    ],

    'db' => [
        'host' => '127.0.0.1',
        'port' => 3306,
        'name' => 'panel_auth',
        'user' => 'panel_user',
        'pass' => '',
        'charset' => 'utf8mb4',
        // Отдельный пользователь для CREATE DATABASE / CREATE USER.
        // Если пусто — используются данные выше.
        'provision_user' => '',
        'provision_pass' => '',
    ],

    'security' => [
        'session_lifetime' => 3600,
        'max_login_attempts' => 5,
        // Глобальный лимит неудачных попыток на логин (защита от распределённого перебора).
        'max_account_attempts' => 25,
        'block_time' => 900,
        'csrf_token_lifetime' => 7200,
        // 32+ случайных символов. Установщик генерирует автоматически.
        'app_key' => '',
        'cookie_secure' => true,
        'cookie_samesite' => 'Lax',
        'bind_ip' => true,
        // Доступ к /frontend/admin только с domains.admin / panel.<main> (и localhost).
        'restrict_admin_host' => true,
    ],

    'domains' => [
        // Зона автоматических поддоменов сайтов (site.zone). Пусто — выводится из domains.admin (admin.zone -> zone).
        'zone' => '',
        'admin' => 'admin.example.com',
        'pma' => 'pma.example.com',
    ],

    'paths' => [
        'base' => $root,
        'sites' => dirname($root) . '/user_sites',
        'logs' => $root . '/storage/logs',
        'backups' => dirname($root) . '/backups',
        'tmp' => $root . '/storage/tmp',
        // Пользовательские сертификаты сайтов (fullchain.pem, privkey.pem).
        'certs' => $root . '/storage/certs',
    ],

    'apache' => [
        // Включайте после настройки sudoers и helper-скрипта.
        'enabled' => false,
        'use_helper' => true,
        'helper' => $root . '/backend/bin/panel-ops',
        // Путь к sudo (пусто — автоопределение; на Ubuntu 26.04 предпочтётелен classic /usr/bin/sudo.ws).
        'sudo_path' => '',
        'sites_available' => '/etc/apache2/sites-available',
        'sites_enabled' => '/etc/apache2/sites-enabled',
        'service' => 'apache2',
        // Глобальный (wildcard) сертификат. Установщик подставляет пути под ваш домен.
        'cert_path' => '',
        'key_path' => '',
        'ssl' => true,
        'server_admin' => '',
    ],

    'database' => [
        // Создавать отдельную БД и пользователя для каждого сайта.
        'create_enabled' => false,
        'drop_on_delete' => false,
        'prefix' => 'site_',
    ],

    'files' => [
        'max_upload_mb' => 64,
        'max_edit_bytes' => 1048576,
        'editable_extensions' => [
            'php', 'phtml', 'html', 'htm', 'css', 'js', 'json', 'txt', 'md',
            'xml', 'svg', 'htaccess', 'env', 'sql', 'yml', 'yaml', 'ini',
        ],
    ],
];

// Локальные настройки сервера.
$localFile = __DIR__ . '/config.local.php';
if (is_file($localFile)) {
    $local = require $localFile;
    if (is_array($local)) {
        $config = array_replace_recursive($config, $local);
    }
} elseif (is_file(__DIR__ . '/config.local.example.php')) {
    // Ничего не делаем: пример не должен применяться автоматически.
}

// Переопределения через переменные окружения (удобно для Docker/CI).
$env = [
    'PANEL_APP_DEBUG' => ['app', 'debug', 'bool'],
    'PANEL_APP_BASE_PATH' => ['app', 'base_path', 'string'],
    'PANEL_DB_HOST' => ['db', 'host', 'string'],
    'PANEL_DB_PORT' => ['db', 'port', 'int'],
    'PANEL_DB_NAME' => ['db', 'name', 'string'],
    'PANEL_DB_USER' => ['db', 'user', 'string'],
    'PANEL_DB_PASS' => ['db', 'pass', 'string'],
    'PANEL_APP_KEY' => ['security', 'app_key', 'string'],
    'PANEL_DOMAINS_ZONE' => ['domains', 'zone', 'string'],
    'PANEL_DOMAINS_ADMIN' => ['domains', 'admin', 'string'],
    'PANEL_DOMAINS_PMA' => ['domains', 'pma', 'string'],
    'PANEL_SITES_PATH' => ['paths', 'sites', 'string'],
    'PANEL_APACHE_ENABLED' => ['apache', 'enabled', 'bool'],
    'PANEL_DB_CREATE_ENABLED' => ['database', 'create_enabled', 'bool'],
];

foreach ($env as $name => [$section, $key, $type]) {
    $value = getenv($name);
    if ($value === false || $value === '') {
        continue;
    }
    if ($type === 'bool') {
        $value = in_array(strtolower((string) $value), ['1', 'true', 'yes', 'on'], true);
    } elseif ($type === 'int') {
        $value = (int) $value;
    }
    $config[$section][$key] = $value;
}

return $config;
