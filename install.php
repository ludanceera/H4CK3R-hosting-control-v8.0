<?php

declare(strict_types=1);

require_once __DIR__ . '/backend/bootstrap.php';

$configFile = __DIR__ . '/backend/config/config.local.php';
$lockFile = __DIR__ . '/backend/config/install.lock';
$keyFile = __DIR__ . '/backend/config/install.key';

if (is_file($lockFile)) {
    http_response_code(403);
    exit('Установка уже выполнена. Для повторной установки удалите backend/config/install.lock (только через SSH).');
}

$expectedKey = trim((string) getenv('PANEL_SETUP_KEY'));
if ($expectedKey === '' && is_file($keyFile)) {
    $expectedKey = trim((string) file_get_contents($keyFile));
}
if ($expectedKey === '') {
    $keyPath = htmlspecialchars($keyFile, ENT_QUOTES);
    exit(
        '<!doctype html><meta charset="utf-8"><title>Setup key required</title>'
        . '<body style="background:#06090c;color:#e7f0f5;font-family:monospace;padding:40px;line-height:1.7">'
        . '<h1 style="color:#39f59d">Нужен setup key</h1>'
        . '<p>Создайте файл <code>' . $keyPath . '</code> на сервере и запишите в него случайную строку:</p>'
        . '<pre style="background:#0d151b;padding:16px;border:1px solid #223;border-radius:8px">php -r "echo bin2hex(random_bytes(16));" &gt; ' . $keyPath . '</pre>'
        . '<p>Затем откройте установщик так: <code>install.php?key=ВАШ_КЛЮЧ</code></p>'
        . '<p style="color:#8a9aa6">Так установщик не сможет запустить посторонний, пока вы не закончите настройку.</p>'
        . '</body>'
    );
}

$providedKey = (string) ($_GET['key'] ?? $_POST['setup_key'] ?? '');
if (!hash_equals($expectedKey, $providedKey)) {
    http_response_code(403);
    exit('Неверный setup key.');
}

$requirements = [
    'PHP 8.0+' => version_compare(PHP_VERSION, '8.0.0', '>='),
    'PDO' => extension_loaded('pdo'),
    'PDO MySQL' => extension_loaded('pdo_mysql'),
    'OpenSSL' => extension_loaded('openssl'),
    'mbstring' => extension_loaded('mbstring'),
    'json' => extension_loaded('json'),
    'session' => extension_loaded('session'),
];

$requirementsOk = !in_array(false, $requirements, true);

$defaults = [
    'db_host' => '127.0.0.1',
    'db_port' => '3306',
    'db_name' => 'panel_auth',
    'db_user' => 'panel_user',
    'db_pass' => '',
    'create_database' => true,
    'root_user' => 'root',
    'root_pass' => '',
    'admin_domain' => (string) panel_config('domains.admin', 'admin.example.com'),
    'pma_domain' => (string) panel_config('domains.pma', 'pma.example.com'),
    'sites_path' => dirname(__DIR__) . '/user_sites',
    'backups_path' => dirname(__DIR__) . '/backups',
    // Каталог сертификатов сайтов (paths.certs) и каталог/имена глобального сертификата панели.
    'certs_dir' => __DIR__ . '/storage/certs',
    'ssl_dir' => __DIR__ . '/storage/certs/panel-selfsigned',
    'ssl_cert_name' => 'fullchain.pem',
    'ssl_key_name' => 'privkey.pem',
    'apache_enabled' => true,
    'database_enabled' => false,
    'admin_user' => 'admin',
    'admin_pass' => '',
    'admin_pass2' => '',
    'timezone' => 'Europe/Moscow',
];

$errors = [];
$installed = false;
$finalize = null;
$vhostSetup = null;
$form = $defaults;

// Абсолютный путь в стиле Linux: начинается с /, без «..» и нулевых байтов.
$isAbsolutePath = static function (string $path): bool {
    if ($path === '' || $path[0] !== '/' || str_contains($path, "\0")) {
        return false;
    }
    foreach (explode('/', $path) as $segment) {
        if ($segment === '..') {
            return false;
        }
    }
    return true;
};

if (request_is_post()) {
    foreach ($defaults as $key => $default) {
        if ($key === 'create_database' || $key === 'apache_enabled' || $key === 'database_enabled') {
            $form[$key] = isset($_POST[$key]);
        } else {
            $form[$key] = trim((string) ($_POST[$key] ?? ''));
        }
    }
    foreach (['sites_path', 'backups_path', 'certs_dir', 'ssl_dir'] as $pathKey) {
        $form[$pathKey] = rtrim(str_replace('\\', '/', $form[$pathKey]), '/');
    }

    if (!$requirementsOk) {
        $errors[] = 'Не выполнены требования к PHP. Установите недостающие расширения.';
    }
    if ($form['db_name'] === '' || !preg_match('/^[a-zA-Z0-9_]+$/', $form['db_name'])) {
        $errors[] = 'Имя базы данных: только латиница, цифры и подчёркивание.';
    }
    if (!validateDomain($form['admin_domain'])) {
        $errors[] = 'Некорректный домен админки.';
    }
    if (!preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{0,31}$/', (string) $form['db_user'])) {
        $errors[] = 'Пользователь БД: 1–32 символа, латиница/цифры/._-';
    }
    if ($form['db_pass'] === '') {
        $errors[] = 'Укажите пароль пользователя базы данных панели.';
    }
    if (!preg_match('/^[A-Za-z0-9_.:\[\]-]+$/', (string) $form['db_host'])) {
        $errors[] = 'Некорректный хост базы данных.';
    }
    if ((int) $form['db_port'] < 1 || (int) $form['db_port'] > 65535) {
        $errors[] = 'Порт MySQL должен быть в диапазоне 1–65535.';
    }
    if (($form['create_database'] || $form['database_enabled']) && $form['root_user'] === '') {
        $errors[] = 'Укажите privileged-пользователя MySQL для создания баз данных.';
    }
    if ($form['root_user'] !== '' && !preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{0,31}$/', (string) $form['root_user'])) {
        $errors[] = 'Некорректное имя privileged-пользователя MySQL.';
    }
    if (!preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{2,31}$/', $form['admin_user'])) {
        $errors[] = 'Логин администратора: 3–32 символа, латиница/цифры/._-';
    }
    if (strlen($form['admin_pass']) < 10) {
        $errors[] = 'Пароль администратора должен быть не короче 10 символов.';
    }
    if ($form['admin_pass'] !== $form['admin_pass2']) {
        $errors[] = 'Пароли администратора не совпадают.';
    }
    if (!is_dir($form['sites_path']) && !@mkdir($form['sites_path'], 0755, true)) {
        $errors[] = 'Не удалось создать каталог сайтов: ' . $form['sites_path'];
    }
    if (!is_dir($form['backups_path']) && !@mkdir($form['backups_path'], 0750, true)) {
        $errors[] = 'Не удалось создать каталог бэкапов: ' . $form['backups_path'];
    }

    // SSL: каталог и имена файлов сертификата/ключа.
    if (!$isAbsolutePath($form['certs_dir'])) {
        $errors[] = 'Каталог сертификатов сайтов: укажите абсолютный путь (начинается с /, без ..).';
    } elseif (!is_dir($form['certs_dir']) && !@mkdir($form['certs_dir'], 0750, true)) {
        $errors[] = 'Не удалось создать каталог сертификатов сайтов: ' . $form['certs_dir'];
    }
    if (!$isAbsolutePath($form['ssl_dir'])) {
        $errors[] = 'Каталог сертификата: укажите абсолютный путь (начинается с /, без ..).';
    } elseif (!is_dir($form['ssl_dir']) && !@mkdir($form['ssl_dir'], 0750, true)) {
        $errors[] = 'Не удалось создать каталог сертификата: ' . $form['ssl_dir'];
    }
    if (!preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{0,127}$/', (string) $form['ssl_cert_name'])) {
        $errors[] = 'Имя файла сертификата: 1–128 символов, латиница, цифры, точка, дефис и подчёркивание (без слэшей).';
    }
    if (!preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{0,127}$/', (string) $form['ssl_key_name'])) {
        $errors[] = 'Имя файла ключа: 1–128 символов, латиница, цифры, точка, дефис и подчёркивание (без слэшей).';
    }
    // Содержимое сертификата и ключа установщик не читает и не проверяет:
    // пути просто записываются в config.local.php, а читает их Apache (master-процесс от root).
    // Если файлов по указанным путям нет — helper создаст самоподписанный сертификат.

    if (!is_writable(dirname($configFile))) {
        $errors[] = 'Нет прав на запись в backend/config. Выполните установку через CLI или дайте права www-data.';
    }

    if (!$errors) {
        try {
            $serverDsn = sprintf('mysql:host=%s;port=%d;charset=utf8mb4', $form['db_host'], (int) $form['db_port']);

            if ($form['create_database']) {
                $root = new PDO($serverDsn, $form['root_user'], $form['root_pass'], [
                    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                ]);
                $root->exec("SET time_zone = " . $root->quote(mysql_timezone_offset()));
                $root->exec("CREATE DATABASE IF NOT EXISTS `{$form['db_name']}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
                $quotedPass = $root->quote($form['db_pass']);
                foreach (['localhost', '127.0.0.1'] as $userHost) {
                    $root->exec("CREATE USER IF NOT EXISTS '{$form['db_user']}'@'{$userHost}' IDENTIFIED BY {$quotedPass}");
                    $root->exec("ALTER USER '{$form['db_user']}'@'{$userHost}' IDENTIFIED BY {$quotedPass}");
                    $root->exec("GRANT ALL PRIVILEGES ON `{$form['db_name']}`.* TO '{$form['db_user']}'@'{$userHost}'");
                }
            }

            $pdo = new PDO(
                $serverDsn . ';dbname=' . $form['db_name'],
                $form['db_user'],
                $form['db_pass'],
                [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]
            );
            $pdo->exec("SET time_zone = " . $pdo->quote(mysql_timezone_offset()));

            $schema = [
                "CREATE TABLE IF NOT EXISTS users (
                    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
                    username VARCHAR(64) NOT NULL,
                    password VARCHAR(255) NOT NULL,
                    role VARCHAR(16) NOT NULL DEFAULT 'user',
                    is_active TINYINT(1) NOT NULL DEFAULT 1,
                    is_blocked TINYINT(1) NOT NULL DEFAULT 0,
                    max_sites INT UNSIGNED NOT NULL DEFAULT 5,
                    last_login DATETIME NULL,
                    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                    PRIMARY KEY (id),
                    UNIQUE KEY uniq_username (username)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
                "CREATE TABLE IF NOT EXISTS user_sessions (
                    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                    user_id INT UNSIGNED NOT NULL,
                    session_token CHAR(64) NOT NULL,
                    ip_address VARCHAR(45) NOT NULL DEFAULT '',
                    user_agent VARCHAR(255) NOT NULL DEFAULT '',
                    expires_at DATETIME NOT NULL,
                    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    PRIMARY KEY (id),
                    UNIQUE KEY uniq_token (session_token),
                    KEY idx_user (user_id),
                    KEY idx_expires (expires_at)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
                "CREATE TABLE IF NOT EXISTS login_attempts (
                    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                    username VARCHAR(64) NOT NULL,
                    ip_address VARCHAR(45) NOT NULL,
                    user_agent VARCHAR(255) NOT NULL DEFAULT '',
                    success TINYINT(1) NOT NULL DEFAULT 0,
                    attempted_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    PRIMARY KEY (id),
                    KEY idx_lookup (username, ip_address, attempted_at)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
                "CREATE TABLE IF NOT EXISTS user_sites (
                    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
                    user_id INT UNSIGNED NOT NULL,
                    site_name VARCHAR(63) NOT NULL,
                    site_path VARCHAR(512) NOT NULL,
                    database_name VARCHAR(64) NULL,
                    database_user VARCHAR(64) NULL,
                    database_password VARCHAR(512) NULL,
                    status VARCHAR(20) NOT NULL DEFAULT 'active',
                    disk_usage BIGINT UNSIGNED NOT NULL DEFAULT 0,
                    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                    PRIMARY KEY (id),
                    UNIQUE KEY uniq_site_name (site_name),
                    KEY idx_user (user_id)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
                "CREATE TABLE IF NOT EXISTS site_domains (
                    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
                    site_name VARCHAR(63) NOT NULL,
                    domain VARCHAR(253) NOT NULL,
                    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    PRIMARY KEY (id),
                    UNIQUE KEY uniq_domain (domain),
                    KEY idx_site (site_name)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            ];
            foreach ($schema as $statement) {
                $pdo->exec($statement);
            }

            $hash = password_hash($form['admin_pass'], PASSWORD_BCRYPT, ['cost' => 12]);
            $stmt = $pdo->prepare('SELECT id FROM users WHERE username = ? LIMIT 1');
            $stmt->execute([$form['admin_user']]);
            $existing = $stmt->fetchColumn();
            if ($existing) {
                $pdo->prepare(
                    'UPDATE users SET password = ?, role = "admin", is_active = 1, is_blocked = 0, updated_at = NOW() WHERE id = ?'
                )->execute([$hash, $existing]);
            } else {
                $pdo->prepare(
                    'INSERT INTO users (username, password, role, max_sites, is_active, is_blocked, created_at, updated_at)
                     VALUES (?, ?, "admin", 100, 1, 0, NOW(), NOW())'
                )->execute([$form['admin_user'], $hash]);
            }

            $logDir = __DIR__ . '/storage/logs';
            $tmpDir = __DIR__ . '/storage/tmp';
            $certsDir = $form['certs_dir'];
            $sslDir = $form['ssl_dir'];
            foreach ([$logDir, $tmpDir, $certsDir, $sslDir] as $dir) {
                if (!is_dir($dir)) {
                    @mkdir($dir, 0750, true);
                }
            }

            $zoneDomain = preg_replace('/^(admin|panel)\./i', '', $form['admin_domain']) ?: $form['admin_domain'];
            // Пути и имена сертификата/ключа берутся из полей установщика.
            // Если файлов там нет, helper (panel-ops) создаст самоподписанный сертификат
            // в этом каталоге с этими именами.
            $certPath = $sslDir . '/' . $form['ssl_cert_name'];
            $keyPath = $sslDir . '/' . $form['ssl_key_name'];

            $local = [
                'app' => [
                    'debug' => false,
                    'timezone' => $form['timezone'],
                    'base_path' => rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '/install.php')), '/'),
                ],
                'db' => [
                    'host' => $form['db_host'],
                    'port' => (int) $form['db_port'],
                    'name' => $form['db_name'],
                    'user' => $form['db_user'],
                    'pass' => $form['db_pass'],
                    // Privileged-доступ нужен только для создания БД сайтов.
                    // Для установки самой панели он больше не сохраняется.
                    'provision_user' => $form['database_enabled'] ? $form['root_user'] : '',
                    'provision_pass' => $form['database_enabled'] ? $form['root_pass'] : '',
                ],
                'security' => [
                    'app_key' => bin2hex(random_bytes(32)),
                    'cookie_secure' => !empty($_SERVER['HTTPS']),
                ],
                'domains' => [
                    'admin' => $form['admin_domain'],
                    'pma' => $form['pma_domain'],
                ],
                'paths' => [
                    'sites' => rtrim(str_replace('\\', '/', $form['sites_path']), '/'),
                    'backups' => rtrim(str_replace('\\', '/', $form['backups_path']), '/'),
                    'certs' => $certsDir,
                ],
                'apache' => [
                    'enabled' => (bool) $form['apache_enabled'],
                    'use_helper' => true,
                    'cert_path' => $certPath,
                    'key_path' => $keyPath,
                    'ssl' => true,
                    'server_admin' => 'admin@' . $zoneDomain,
                ],
                'database' => [
                    'create_enabled' => (bool) $form['database_enabled'],
                ],
            ];

            $php = "<?php\n\n// Сгенерировано установщиком " . date('Y-m-d H:i:s') . ".\n"
                . "// Не публикуйте этот файл и не добавляйте его в git.\n\n"
                . 'return ' . var_export($local, true) . ";\n";
            if (file_put_contents($configFile, $php) === false) {
                throw new RuntimeException('Не удалось записать config.local.php');
            }
            @chmod($configFile, 0640);

            file_put_contents($lockFile, 'installed=' . date('c') . PHP_EOL . 'admin=' . $form['admin_user'] . PHP_EOL);
            @chmod($lockFile, 0640);
            @unlink($keyFile);

            // Если сервер подготовлен через setup.sh, фиксируем права backend/config
            // от root через helper (иначе панель-helper откажется работать с конфигом).
            $helperPath = __DIR__ . '/backend/bin/panel-ops';
            $finalize = ['ok' => false, 'message' => 'helper не найден'];
            if (is_file($helperPath) && function_exists('exec')) {
                $sudoBin = 'sudo';
                foreach (['/usr/bin/sudo.ws', '/usr/bin/sudo', '/bin/sudo'] as $candidate) {
                    if (@is_executable($candidate)) {
                        $sudoBin = $candidate;
                        break;
                    }
                }
                $out = [];
                $code = 1;
                @exec(escapeshellarg($sudoBin) . ' -n ' . escapeshellarg($helperPath) . ' finalize-config 2>&1', $out, $code);
                $finalize = ['ok' => $code === 0, 'message' => trim(implode(' ', $out))];

                // Vhost'ы панели (admin-домен) и phpMyAdmin (копия в /var/www/html).
                if ($finalize['ok'] && !empty($local['apache']['enabled'])) {
                    $out = [];
                    $code = 1;
                    @exec(escapeshellarg($sudoBin) . ' -n ' . escapeshellarg($helperPath) . ' panel-vhosts-install 2>&1', $out, $code);
                    $vhostSetup = ['ok' => $code === 0, 'message' => trim(implode("\n", $out))];
                } elseif ($finalize['ok']) {
                    $vhostSetup = ['ok' => true, 'skipped' => true, 'message' => 'управление Apache отключено — vhost\'ы панели и pma не создавались.'];
                } else {
                    $vhostSetup = ['ok' => false, 'message' => 'vhost\'ы панели и pma не созданы: helper не получил права на backend/config (выполните setup.sh и затем: sudo ' . $helperPath . ' panel-vhosts-install).'];
                }
            }

            $installed = true;
            $loginUrl = rtrim((string) $local['app']['base_path'], '/') . '/frontend/admin/login.php';
            $loginUrl = $loginUrl === '/frontend/admin/login.php' ? 'frontend/admin/login.php' : $loginUrl;
        } catch (Throwable $e) {
            $errors[] = 'Ошибка установки: ' . $e->getMessage();
        }
    }
}
?>
<!DOCTYPE html>
<html lang="ru">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="robots" content="noindex, nofollow">
    <title>Установка панели</title>
    <link rel="stylesheet" href="frontend/admin/assets/css/style.css">
</head>
<body class="auth-body" style="align-items:flex-start;padding:36px 20px;">
<main style="width:min(860px,100%);">
    <div class="auth-card" style="width:100%;max-width:none;">
        <div class="auth-brand">
            <span class="brand-mark"><span class="brand-bracket">[</span><span class="brand-glyph">H</span><span class="brand-bracket">]</span></span>
            <div>
                <div class="auth-title">Установка панели</div>
                <div class="brand-meta">one-time setup</div>
            </div>
        </div>

        <?php if ($installed): ?>
            <div class="message success">
                <span class="message-mark">✓</span>
                <span>Установка завершена. Конфигурация записана, таблицы созданы, администратор добавлен.</span>
            </div>
            <div class="info-list mb-2">
                <div class="info-row"><span>Логин</span><span class="mono"><?= escape($form['admin_user']) ?></span></div>
                <div class="info-row"><span>Панель</span><span class="mono"><?= escape($loginUrl) ?></span></div>
                <div class="info-row"><span>База</span><span class="mono"><?= escape($form['db_name']) ?></span></div>
                <div class="info-row"><span>SSL-сертификат</span><span class="mono"><?= escape((string) ($local['apache']['cert_path'] ?? '')) ?></span></div>
                <div class="info-row"><span>SSL-ключ</span><span class="mono"><?= escape((string) ($local['apache']['key_path'] ?? '')) ?></span></div>
            </div>
            <?php if (is_array($vhostSetup)): ?>
                <div class="message <?= $vhostSetup['ok'] ? (empty($vhostSetup['skipped']) ? 'success' : 'info') : 'warning' ?>">
                    <span class="message-mark"><?= $vhostSetup['ok'] ? 'i' : '!' ?></span>
                    <span>
                        <strong>Vhost'ы панели и phpMyAdmin</strong><br>
                        <?= nl2br(escape($vhostSetup['message'])) ?>
                    </span>
                </div>
            <?php endif; ?>
            <?php if (is_array($finalize) && !$finalize['ok']): ?>
                <div class="message warning">
                    <span class="message-mark">!</span>
                    <span>
                        Права <code class="inline">backend/config</code> не зафиксированы автоматически.
                        Выполните на сервере один раз:
                        <code class="inline">sudo bash <?= escape(__DIR__ . '/setup.sh') ?></code>
                        — после этого панель сможет создавать vhost-ы Apache.
                    </span>
                </div>
            <?php endif; ?>
            <a class="btn btn-primary" href="<?= escape($loginUrl) ?>">Перейти к входу</a>
            <p class="small muted mt-2">Удалите или закройте <code class="inline">install.php</code> после проверки. Повторный запуск заблокирован файлом <code class="inline">backend/config/install.lock</code>.</p>
        <?php else: ?>
            <?php if (!$requirementsOk): ?>
                <div class="message error">
                    <span class="message-mark">!</span>
                    <span>Не все требования выполнены:
                        <?php foreach ($requirements as $name => $ok): ?>
                            <br><?= $ok ? '✓' : '✗' ?> <?= escape($name) ?>
                        <?php endforeach; ?>
                    </span>
                </div>
            <?php endif; ?>

            <?php if ($errors): ?>
                <div class="message error">
                    <span class="message-mark">!</span>
                    <span><?php foreach ($errors as $error): ?><div><?= escape($error) ?></div><?php endforeach; ?></span>
                </div>
            <?php endif; ?>

            <form method="post" action="install.php?key=<?= urlencode($providedKey) ?>">
                <input type="hidden" name="setup_key" value="<?= escape($providedKey) ?>">

                <div class="divider-label">База данных панели</div>
                <div class="form-row">
                    <div class="field"><label>Host</label><input name="db_host" value="<?= escape($form['db_host']) ?>" required></div>
                    <div class="field" style="max-width:110px;"><label>Port</label><input name="db_port" value="<?= escape($form['db_port']) ?>" required></div>
                    <div class="field"><label>Database</label><input name="db_name" value="<?= escape($form['db_name']) ?>" required></div>
                </div>
                <div class="form-row">
                    <div class="field"><label>Пользователь панели</label><input name="db_user" value="<?= escape($form['db_user']) ?>" required></div>
                    <div class="field"><label>Пароль панели</label><input type="password" name="db_pass" value="<?= escape($form['db_pass']) ?>" required></div>
                </div>

                <div class="check-row mb-2">
                    <input type="checkbox" id="create_database" name="create_database" <?= $form['create_database'] ? 'checked' : '' ?>>
                    <label class="check-text" for="create_database">
                        <strong>Создать базу и пользователя автоматически</strong>
                        <small>Нужны привилегии root/администратора MySQL. Если БД уже создана — снимите галочку.</small>
                    </label>
                </div>

                <div class="form-row">
                    <div class="field"><label>MySQL root / privileged user</label><input name="root_user" value="<?= escape($form['root_user']) ?>"></div>
                    <div class="field"><label>Пароль root</label><input type="password" name="root_pass" value="<?= escape($form['root_pass']) ?>"></div>
                </div>
                <p class="small muted">Если включено создание БД для сайтов, эти данные сохранятся как provision-доступ и будут использоваться только для CREATE DATABASE/USER.</p>

                <div class="divider-label">Домены и пути</div>
                <div class="form-row">
                <div class="field"><label>Домен админки</label><input name="admin_domain" value="<?= escape($form['admin_domain']) ?>" placeholder="admin.example.com" required></div>
                <div class="field"><label>phpMyAdmin</label><input name="pma_domain" value="<?= escape($form['pma_domain']) ?>" required></div>
                </div>
                <div class="form-row">
                    <div class="field"><label>Каталог сайтов</label><input name="sites_path" value="<?= escape($form['sites_path']) ?>" required></div>
                    <div class="field"><label>Каталог бэкапов</label><input name="backups_path" value="<?= escape($form['backups_path']) ?>" required></div>
                </div>

                <div class="divider-label">SSL-сертификат</div>
                <div class="form-row">
                    <div class="field">
                        <label>Каталог сертификата</label>
                        <input name="ssl_dir" value="<?= escape($form['ssl_dir']) ?>" placeholder="/etc/apache2/ssl/panel" required>
                        <div class="small muted">Абсолютный путь к каталогу с файлами сертификата и ключа (например, /etc/apache2/ssl/panel). Установщик просто запишет эти пути в конфиг Apache; содержимое файлов не проверяется. Если файлов там нет — helper создаст самоподписанный сертификат с указанными ниже именами.</div>
                    </div>
                    <div class="field">
                        <label>Имя файла сертификата</label>
                        <input name="ssl_cert_name" value="<?= escape($form['ssl_cert_name']) ?>" placeholder="fullchain.pem" required>
                    </div>
                    <div class="field">
                        <label>Имя файла ключа</label>
                        <input name="ssl_key_name" value="<?= escape($form['ssl_key_name']) ?>" placeholder="privkey.pem" required>
                    </div>
                </div>
                <div class="form-row">
                    <div class="field">
                        <label>Каталог сертификатов сайтов</label>
                        <input name="certs_dir" value="<?= escape($form['certs_dir']) ?>" required>
                        <div class="small muted">Сюда панель сохраняет собственные сертификаты сайтов: <code class="inline">&lt;каталог&gt;/&lt;сайт&gt;/fullchain.pem</code> и <code class="inline">privkey.pem</code> (paths.certs).</div>
                    </div>
                </div>
                <p class="small muted">Если в каталоге сертификата уже лежат файлы сертификата и ключа (например, от провайдера домена), укажите их в полях выше — установщик просто пропишет эти пути в конфиг Apache (<code class="inline">SSLCertificateFile</code> / <code class="inline">SSLCertificateKeyFile</code>) и не будет их читать. Если файлов нет — HTTPS для панели и phpMyAdmin будет на самоподписанном сертификате.</p>

                <div class="two-col">
                    <div class="check-row">
                        <input type="checkbox" id="apache_enabled" name="apache_enabled" <?= $form['apache_enabled'] ? 'checked' : '' ?>>
                        <label class="check-text" for="apache_enabled">
                            <strong>Управлять Apache</strong>
                            <small>Создавать vhost через helper. Требует sudoers (см. DEPLOY.md).</small>
                        </label>
                    </div>
                    <div class="check-row">
                        <input type="checkbox" id="database_enabled" name="database_enabled" <?= $form['database_enabled'] ? 'checked' : '' ?>>
                        <label class="check-text" for="database_enabled">
                            <strong>Создавать БД для сайтов</strong>
                            <small>Нужны provision-доступ и включённая опция в конфиге.</small>
                        </label>
                    </div>
                </div>

                <div class="divider-label">Администратор</div>
                <div class="form-row">
                    <div class="field"><label>Логин</label><input name="admin_user" value="<?= escape($form['admin_user']) ?>" required></div>
                    <div class="field"><label>Пароль (мин. 10 символов)</label><input type="password" name="admin_pass" required></div>
                    <div class="field"><label>Повтор пароля</label><input type="password" name="admin_pass2" required></div>
                    <div class="field" style="max-width:160px;"><label>Timezone</label><input name="timezone" value="<?= escape($form['timezone']) ?>"></div>
                </div>

                <button type="submit" class="btn btn-primary" style="width:100%;height:44px;margin-top:8px;">Установить</button>
            </form>

            <div class="auth-meta">
                <span>PHP <?= PHP_VERSION ?></span>
                <span><?= $requirementsOk ? 'requirements ok' : 'check requirements' ?></span>
            </div>
        <?php endif; ?>
    </div>
</main>
</body>
</html>
