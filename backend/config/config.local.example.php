<?php
/**
 * Скопируйте этот файл в config.local.php и заполните значения.
 * Файл config.local.php не должен попадать в git и в публичный доступ.
 */
return [
    'app' => [
        'debug' => false,
        'base_path' => '/panel',
    ],
    'db' => [
        'host' => '127.0.0.1',
        'port' => 3306,
        'name' => 'panel_auth',
        'user' => 'panel_user',
        'pass' => 'CHANGE_ME',
        // Пользователь с правами CREATE DATABASE / CREATE USER.
        'provision_user' => 'panel_provision',
        'provision_pass' => 'CHANGE_ME',
    ],
    'security' => [
        'app_key' => 'CHANGE_ME_32_RANDOM_CHARS',
        'cookie_secure' => true,
    ],
    'domains' => [
        // Зона поддоменов сайтов. Пусто — берётся из admin (admin.example.com -> example.com).
        'zone' => '',
        'admin' => 'admin.example.com',
        'pma' => 'pma.example.com',
    ],
    'paths' => [
        'sites' => '/var/www/html/user_sites',
        'backups' => '/var/www/html/backups',
        'certs' => '/var/www/html/panel/storage/certs',
    ],
    'apache' => [
        'enabled' => true,
        'use_helper' => true,
        // Пусто — автоопределение (на Ubuntu 26.04 предпочтёт classic /usr/bin/sudo.ws).
        'sudo_path' => '',
        'cert_path' => '/etc/ssl/certs/example.com.crt',
        'key_path' => '/etc/ssl/private/example.com.key',
        'ssl' => true,
        'server_admin' => 'admin@example.com',
    ],
    'database' => [
        'create_enabled' => true,
    ],
];
