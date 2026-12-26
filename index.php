<?php

declare(strict_types=1);

require_once __DIR__ . '/backend/bootstrap.php';

// Пока панель не установлена — ведём в установщик.
if (!is_file(__DIR__ . '/backend/config/config.local.php')) {
    if (is_file(__DIR__ . '/backend/config/install.lock')) {
        http_response_code(500);
        exit('Конфигурация панели отсутствует. Восстановите backend/config/config.local.php или удалите install.lock для повторной установки.');
    }
    redirect('install.php');
}

// Панель живёт только на домене админки (и на localhost для локальной разработки).
// На остальных хостах корень панели ничего не отдаёт — уводим на домен админки.
if (!panel_admin_access_allowed()) {
    $adminHost = panel_admin_domain();
    if ($adminHost !== '') {
        redirect('https://' . $adminHost . admin_url('login.php'));
    }
    http_response_code(404);
    exit('Not Found');
}

// На домене админки корень открывает страницу входа; login.php сам перекинет
// авторизованного пользователя в dashboard.
require __DIR__ . '/frontend/admin/login.php';
