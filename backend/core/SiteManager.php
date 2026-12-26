<?php

declare(strict_types=1);

namespace Panel\Core;

use PDO;
use PDOException;

final class SiteManager
{
    private PDO $pdo;
    private array $config;

    private const RESERVED = [
        'admin', 'administrator', 'panel', 'pma', 'phpmyadmin', 'mail', 'ftp',
        'www', 'api', 'cdn', 'static', 'assets', 'cgi-bin', 'webmail', 'ns1', 'ns2',
    ];

    public function __construct()
    {
        $this->config = panel_config();
        $this->pdo = Database::getInstance()->getConnection();
    }

    public function createSite(string $siteName, int $userId, bool $createDb = false): array
    {
        $siteName = strtolower(trim($siteName));
        if (!validateSiteName($siteName)) {
            return ['success' => false, 'message' => 'Недопустимое имя сайта. Используйте a-z, 0-9 и дефис.'];
        }
        if (in_array($siteName, self::RESERVED, true)) {
            return ['success' => false, 'message' => 'Это имя зарезервировано системой.'];
        }

        $user = $this->getUser($userId);
        if (!$user) {
            return ['success' => false, 'message' => 'Пользователь не найден.'];
        }

        $check = $this->pdo->prepare('SELECT id FROM user_sites WHERE site_name = ? LIMIT 1');
        $check->execute([$siteName]);
        if ($check->fetch()) {
            return ['success' => false, 'message' => 'Сайт с таким именем уже существует.'];
        }

        $countStmt = $this->pdo->prepare('SELECT COUNT(*) FROM user_sites WHERE user_id = ?');
        $countStmt->execute([$userId]);
        $limit = max(1, (int) ($user['max_sites'] ?? 5));
        if ((int) $countStmt->fetchColumn() >= $limit) {
            return ['success' => false, 'message' => "Достигнут лимит сайтов ({$limit})."];
        }

        $baseDir = rtrim((string) panel_config('paths.sites'), '/\\');
        if (!is_dir($baseDir) && !@mkdir($baseDir, 0755, true)) {
            return ['success' => false, 'message' => 'Не удалось создать каталог для сайтов. Проверьте права.'];
        }
        if (!is_writable($baseDir)) {
            return ['success' => false, 'message' => 'Каталог сайтов недоступен для записи веб-серверу.'];
        }

        $safeUser = sanitizeUsername((string) $user['username']) ?: 'user' . $userId;
        $userDir = $baseDir . '/' . $safeUser;
        $sitePath = $userDir . '/sites/' . $siteName;

        foreach ([$userDir, $userDir . '/sites', $userDir . '/logs'] as $dir) {
            if (!is_dir($dir) && !@mkdir($dir, 0755, true)) {
                return ['success' => false, 'message' => 'Не удалось создать структуру каталогов: ' . $dir];
            }
        }

        if (is_dir($sitePath)) {
            return ['success' => false, 'message' => 'Каталог сайта уже существует.'];
        }
        if (!@mkdir($sitePath, 0755, true)) {
            return ['success' => false, 'message' => 'Не удалось создать каталог сайта.'];
        }

        $ssl = $this->sslEnabled($siteName);
        @file_put_contents($sitePath . '/index.php', $this->siteTemplate($siteName));
        @file_put_contents($sitePath . '/.htaccess', $this->htaccessTemplate($ssl));
        @mkdir($sitePath . '/uploads', 0755, true);

        $warnings = [];
        $dbInfo = null;

        if ($createDb) {
            $dbInfo = $this->createDatabase($siteName, (string) $user['username']);
            if ($dbInfo === null) {
                $warnings[] = 'Сайт создан, но базу данных создать не удалось. Проверьте права panel_provision.';
            } else {
                $dbConfig = "<?php\n"
                    . "// Сгенерировано панелью. Не публикуйте этот файл.\n"
                    . "define('DB_HOST', " . var_export((string) panel_config('db.host'), true) . ");\n"
                    . "define('DB_NAME', " . var_export($dbInfo['name'], true) . ");\n"
                    . "define('DB_USER', " . var_export($dbInfo['user'], true) . ");\n"
                    . "define('DB_PASS', " . var_export($dbInfo['pass'], true) . ");\n"
                    . "define('SITE_URL', " . var_export(site_url($siteName), true) . ");\n";
                @file_put_contents($sitePath . '/db_config.php', $dbConfig);
                @chmod($sitePath . '/db_config.php', 0640);
            }
        }

        $vhost = $this->provisionVhost($siteName, $sitePath);
        if (!$vhost['ok']) {
            $warnings[] = 'Файлы сайта созданы, но виртуальный хост не активирован: ' . $vhost['message'];
        }

        $siteSize = getDirectorySize($sitePath);
        $stmt = $this->pdo->prepare(
            'INSERT INTO user_sites
                (user_id, site_name, site_path, database_name, database_user, database_password, status, disk_usage, created_at, updated_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, NOW(), NOW())'
        );
        $stmt->execute([
            $userId,
            $siteName,
            $sitePath,
            $dbInfo['name'] ?? null,
            $dbInfo['user'] ?? null,
            $dbInfo ? Crypto::encrypt($dbInfo['pass']) : null,
            $vhost['ok'] ? 'active' : 'pending',
            $siteSize,
        ]);

        Logger::info("Site created: $siteName (user: {$user['username']})");

        return [
            'success' => true,
            'warnings' => $warnings,
            'site' => [
                'name' => $siteName,
                'url' => site_url($siteName),
                'path' => $sitePath,
                'db' => $dbInfo,
            ],
        ];
    }

    public function renameSite(string $oldName, string $newName, int $userId, bool $isAdmin = false): array
    {
        $newName = strtolower(trim($newName));
        if (!validateSiteName($newName)) {
            return ['success' => false, 'message' => 'Недопустимое новое имя.'];
        }
        if (in_array($newName, self::RESERVED, true)) {
            return ['success' => false, 'message' => 'Новое имя зарезервировано.'];
        }
        if ($oldName === $newName) {
            return ['success' => false, 'message' => 'Имя не изменилось.'];
        }

        $site = $this->getSite($oldName);
        if (!$site) {
            return ['success' => false, 'message' => 'Сайт не найден.'];
        }
        if (!$isAdmin && (int) $site['user_id'] !== $userId) {
            return ['success' => false, 'message' => 'Доступ запрещён.'];
        }

        $check = $this->pdo->prepare('SELECT id FROM user_sites WHERE site_name = ? LIMIT 1');
        $check->execute([$newName]);
        if ($check->fetch()) {
            return ['success' => false, 'message' => 'Новое имя уже занято.'];
        }

        $oldPath = (string) $site['site_path'];
        $sitesRoot = realpath((string) panel_config('paths.sites'));
        $realOldPath = realpath($oldPath);
        if ($realOldPath === false || $sitesRoot === false
            || !str_starts_with($realOldPath . DIRECTORY_SEPARATOR, $sitesRoot . DIRECTORY_SEPARATOR)) {
            return ['success' => false, 'message' => 'Путь сайта находится вне разрешённого каталога.'];
        }
        $oldPath = $realOldPath;
        $baseDir = rtrim((string) panel_config('paths.sites'), '/\\');
        $owner = $this->getUser((int) $site['user_id']);
        $safeUser = sanitizeUsername((string) ($owner['username'] ?? 'user')) ?: 'user' . (int) $site['user_id'];
        $newPath = $baseDir . '/' . $safeUser . '/sites/' . $newName;

        if (is_dir($newPath)) {
            return ['success' => false, 'message' => 'Каталог с новым именем уже существует.'];
        }
        if (!@rename($oldPath, $newPath)) {
            return ['success' => false, 'message' => 'Не удалось переименовать каталог сайта.'];
        }

        $warnings = [];
        // Переносим пользовательский сертификат сайта под новое имя, чтобы vhost его подхватил.
        $certsRoot = rtrim((string) panel_config('paths.certs', PANEL_ROOT . '/storage/certs'), '/\\');
        $oldCertDir = $certsRoot . '/' . $oldName;
        $newCertDir = $certsRoot . '/' . $newName;
        if (is_dir($oldCertDir)) {
            if (!is_dir($certsRoot)) {
                @mkdir($certsRoot, 0750, true);
            }
            if (!is_dir($newCertDir) && !@rename($oldCertDir, $newCertDir)) {
                $warnings[] = 'Не удалось перенести пользовательский сертификат в новый каталог.';
            }
        }
        $this->removeVhost($oldName);
        $vhost = $this->provisionVhost($newName, $newPath);
        if (!$vhost['ok']) {
            $warnings[] = 'Vhost не активирован: ' . $vhost['message'];
        }

        $stmt = $this->pdo->prepare(
            'UPDATE user_sites SET site_name = ?, site_path = ?, updated_at = NOW() WHERE id = ?'
        );
        $stmt->execute([$newName, $newPath, $site['id']]);

        // Обновляем SITE_URL в сгенерированном db_config.php, чтобы ссылки вели на новый домен.
        $dbConfigFile = $newPath . '/db_config.php';
        if (is_file($dbConfigFile) && is_writable($dbConfigFile)) {
            $content = (string) @file_get_contents($dbConfigFile);
            $patched = preg_replace(
                "/define\\(\\s*'SITE_URL'\\s*,\\s*'[^']*'\\s*\\);/",
                "define('SITE_URL', " . var_export(site_url($newName), true) . ");",
                $content,
                1
            );
            if (is_string($patched) && $patched !== $content) {
                @file_put_contents($dbConfigFile, $patched);
            }
        }

        try {
            $this->pdo->prepare('UPDATE site_domains SET site_name = ? WHERE site_name = ?')
                ->execute([$newName, $oldName]);
        } catch (PDOException) {
            // Таблицы может не быть.
        }

        // Дополнительные домены хранят в vhost старый DocumentRoot — перепривязываем их к новому пути.
        if ((bool) panel_config('apache.enabled', false)) {
            try {
                $domainStmt = $this->pdo->prepare('SELECT domain FROM site_domains WHERE site_name = ?');
                $domainStmt->execute([$newName]);
                foreach ($domainStmt->fetchAll() as $domainRow) {
                    $domainResult = $this->addDomain((string) $domainRow['domain'], $newPath);
                    if (!$domainResult['success']) {
                        $warnings[] = 'Домен ' . $domainRow['domain'] . ' не перепривязан: ' . $domainResult['message'];
                    }
                }
            } catch (PDOException) {
                // ignore
            }
        }

        Logger::info("Site renamed: $oldName -> $newName");

        return [
            'success' => true,
            'message' => "Сайт переименован: {$oldName} → {$newName}",
            'warnings' => $warnings,
        ];
    }

    public function deleteSite(string $siteName, int $userId, bool $isAdmin = false, bool $deleteDatabase = false): array
    {
        $site = $this->getSite($siteName);
        if (!$site) {
            return ['success' => false, 'message' => 'Сайт не найден.'];
        }
        if (!$isAdmin && (int) $site['user_id'] !== $userId) {
            return ['success' => false, 'message' => 'Доступ запрещён.'];
        }

        $sitePath = (string) $site['site_path'];
        $sitesRoot = realpath((string) panel_config('paths.sites'));
        $realSitePath = realpath($sitePath);
        if ($realSitePath !== false) {
            if ($sitesRoot === false
                || !str_starts_with($realSitePath . DIRECTORY_SEPARATOR, $sitesRoot . DIRECTORY_SEPARATOR)) {
                return ['success' => false, 'message' => 'Путь сайта находится вне разрешённого каталога.'];
            }
            $sitePath = $realSitePath;
        }
        $warnings = [];

        // Сначала пытаемся сохранить резервную копию, а не удалять безвозвратно.
        $backupRoot = rtrim((string) panel_config('paths.backups'), '/\\');
        if (!is_dir($backupRoot)) {
            @mkdir($backupRoot, 0750, true);
        }
        $safeSiteName = (string) ($site['site_name'] ?? $siteName);
        $backupBase = $backupRoot . '/' . $safeSiteName . '_' . date('Ymd_His');
        $backupPath = $backupBase;
        $suffix = 1;
        while (file_exists($backupPath)) {
            $backupPath = $backupBase . '_' . $suffix++;
        }
        $moved = false;

        if (is_dir($sitePath)) {
            if (is_dir($backupRoot) && is_writable($backupRoot)) {
                $moved = @rename($sitePath, $backupPath);
                if (!$moved) {
                    // При systemd ReadWritePaths каталоги могут быть отдельными bind-mount
                    // (rename даёт EXDEV) — копируем дерево и удаляем исходник.
                    $moved = $this->copyDirectory($sitePath, $backupPath);
                    if ($moved && !removeDirectory($sitePath)) {
                        removeDirectory($backupPath);
                        $moved = false;
                    }
                }
            }
            if (!$moved) {
                return [
                    'success' => false,
                    'message' => 'Не удалось переместить сайт в резервную копию. Проверьте права на ' . $backupRoot,
                ];
            }
        }

        // Сначала снимаем vhost-ы дополнительных доменов, иначе они останутся
        // указывать на уже перемещённый каталог.
        try {
            $domainStmt = $this->pdo->prepare('SELECT domain FROM site_domains WHERE site_name = ?');
            $domainStmt->execute([$siteName]);
            foreach ($domainStmt->fetchAll() as $domainRow) {
                $domainResult = $this->removeDomain((string) $domainRow['domain']);
                if (!$domainResult['success']) {
                    $warnings[] = 'Домен ' . $domainRow['domain'] . ' не удалён: ' . $domainResult['message'];
                }
            }
        } catch (PDOException) {
            // Таблицы может не быть на старой установке.
        }

        $this->removeVhost($siteName);

        // Удаляем только пользовательский сертификат сайта (глобальный не трогаем).
        $certsRoot = realpath((string) panel_config('paths.certs', PANEL_ROOT . '/storage/certs'));
        $certDir = realpath($certsRoot !== false ? $certsRoot . '/' . $safeSiteName : '');
        if ($certsRoot !== false && $certDir !== false
            && str_starts_with($certDir . DIRECTORY_SEPARATOR, $certsRoot . DIRECTORY_SEPARATOR)) {
            removeDirectory($certDir);
        }

        if ($deleteDatabase && !empty($site['database_name'])) {
            $drop = $this->dropDatabase((string) $site['database_name']);
            if (!$drop['ok']) {
                $warnings[] = $drop['message'];
            }
        }

        try {
            $this->pdo->prepare('DELETE FROM site_domains WHERE site_name = ?')->execute([$siteName]);
        } catch (PDOException) {
            // ignore
        }
        $this->pdo->prepare('DELETE FROM user_sites WHERE id = ?')->execute([$site['id']]);

        Logger::info("Site deleted: $siteName (backup: $backupPath)");

        return [
            'success' => true,
            'message' => 'Сайт удалён. Резервная копия: ' . $backupPath,
            'warnings' => $warnings,
        ];
    }

    public function addDomain(string $domain, string $sitePath): array
    {
        $domain = strtolower(trim($domain));
        if (!validateDomain($domain)) {
            return ['success' => false, 'message' => 'Некорректный домен.'];
        }
        if (!(bool) panel_config('apache.enabled', false)) {
            return ['success' => true, 'message' => 'Домен сохранён (Apache provisioning отключён).'];
        }

        $realPath = realpath($sitePath);
        $sitesRoot = realpath((string) panel_config('paths.sites'));
        if ($realPath === false || $sitesRoot === false
            || !str_starts_with($realPath . DIRECTORY_SEPARATOR, $sitesRoot . DIRECTORY_SEPARATOR)) {
            return ['success' => false, 'message' => 'Некорректный путь сайта.'];
        }

        $sudo = $this->sudoCommand();

        if ((bool) panel_config('apache.use_helper', true)) {
            $helper = (string) panel_config('apache.helper');
            $cmd = $sudo . ' -n ' . escapeshellarg($helper) . ' domain-install '
                . escapeshellarg($domain) . ' ' . escapeshellarg($realPath) . ' 2>&1';
            exec($cmd, $output, $code);
            if ($code !== 0) {
                $message = trim(implode(' ', $output));
                $this->logHelperFailure('domain-install', $domain, $message, $cmd);
                return ['success' => false, 'message' => $message];
            }
            return ['success' => true, 'message' => 'Домен добавлен.'];
        }

        $available = rtrim((string) panel_config('apache.sites_available'), '/\\') . '/' . $domain . '.conf';
        $certSite = basename($realPath);
        if (@file_put_contents($available, $this->vhostTemplate($domain, $realPath, $domain, $certSite)) === false) {
            return ['success' => false, 'message' => 'Нет прав на запись vhost.'];
        }
        exec($sudo . ' -n a2ensite ' . escapeshellarg($domain . '.conf') . ' 2>&1', $o1, $c1);
        exec($sudo . ' -n apachectl configtest 2>&1', $o2, $c2);
        exec($sudo . ' -n systemctl reload ' . escapeshellarg((string) panel_config('apache.service', 'apache2')) . ' 2>&1', $o3, $c3);
        if ($c1 !== 0 || $c2 !== 0 || $c3 !== 0) {
            return ['success' => false, 'message' => trim(implode(' ', array_merge($o1, $o2, $o3)))];
        }
        return ['success' => true, 'message' => 'Домен добавлен.'];
    }

    public function removeDomain(string $domain): array
    {
        if (!validateDomain($domain)) {
            return ['success' => false, 'message' => 'Некорректный домен.'];
        }
        if (!(bool) panel_config('apache.enabled', false)) {
            return ['success' => true, 'message' => 'Домен удалён (Apache provisioning отключён).'];
        }

        $sudo = $this->sudoCommand();

        if ((bool) panel_config('apache.use_helper', true)) {
            $helper = (string) panel_config('apache.helper');
            $cmd = $sudo . ' -n ' . escapeshellarg($helper) . ' domain-remove ' . escapeshellarg($domain) . ' 2>&1';
            exec($cmd, $output, $code);
            if ($code !== 0) {
                $message = trim(implode(' ', $output));
                $this->logHelperFailure('domain-remove', $domain, $message, $cmd);
                return ['success' => false, 'message' => $message];
            }
            return ['success' => true, 'message' => 'Домен удалён.'];
        }

        exec($sudo . ' -n a2dissite ' . escapeshellarg($domain . '.conf') . ' 2>&1');
        $file = rtrim((string) panel_config('apache.sites_available'), '/\\') . '/' . $domain . '.conf';
        if (is_file($file)) {
            @unlink($file);
        }
        exec($sudo . ' -n systemctl reload ' . escapeshellarg((string) panel_config('apache.service', 'apache2')) . ' 2>&1');
        return ['success' => true, 'message' => 'Домен удалён.'];
    }

    public function getSite(string $siteName): ?array
    {
        $stmt = $this->pdo->prepare(
            'SELECT us.*, u.username AS owner_name
             FROM user_sites us
             LEFT JOIN users u ON us.user_id = u.id
             WHERE us.site_name = ? LIMIT 1'
        );
        $stmt->execute([$siteName]);
        $site = $stmt->fetch();
        return $site ?: null;
    }

    public function getUserSites(int $userId, string $role = 'user'): array
    {
        if ($role === 'admin') {
            $stmt = $this->pdo->query(
                'SELECT us.*, u.username AS owner_name
                 FROM user_sites us JOIN users u ON us.user_id = u.id
                 ORDER BY us.created_at DESC'
            );
        } else {
            $stmt = $this->pdo->prepare(
                'SELECT us.*, u.username AS owner_name
                 FROM user_sites us JOIN users u ON us.user_id = u.id
                 WHERE us.user_id = ? ORDER BY us.created_at DESC'
            );
            $stmt->execute([$userId]);
        }
        return $stmt->fetchAll();
    }

    public function refreshDiskUsage(array $site): int
    {
        $size = getDirectorySize((string) $site['site_path']);
        try {
            $this->pdo->prepare('UPDATE user_sites SET disk_usage = ?, updated_at = NOW() WHERE id = ?')
                ->execute([$size, $site['id']]);
        } catch (PDOException) {
            // ignore
        }
        return $size;
    }

    private function getUser(int $userId): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM users WHERE id = ? LIMIT 1');
        $stmt->execute([$userId]);
        return $stmt->fetch() ?: null;
    }

    /**
     * Возвращает пути к сертификату и ключу для сайта:
     * сначала пользовательский из storage/certs/<site>, затем глобальный из конфига.
     */
    public function sslFiles(string $siteName): ?array
    {
        if (!validateSiteName($siteName)) {
            return null;
        }
        $certsRoot = rtrim((string) panel_config('paths.certs', PANEL_ROOT . '/storage/certs'), '/\\');
        $siteCert = $certsRoot . '/' . $siteName . '/fullchain.pem';
        $siteKey = $certsRoot . '/' . $siteName . '/privkey.pem';
        if (is_file($siteCert) && is_file($siteKey)) {
            return ['cert' => $siteCert, 'key' => $siteKey, 'custom' => true];
        }

        if ((bool) panel_config('apache.ssl', false)) {
            $cert = (string) panel_config('apache.cert_path', '');
            $key = (string) panel_config('apache.key_path', '');
            if ($cert !== '' && $key !== '' && is_file($cert) && is_file($key)) {
                return ['cert' => $cert, 'key' => $key, 'custom' => false];
            }

            // Автопоиск wildcard-сертификата в типовых местах, если пути в конфиге не совпали.
            $zone = panel_zone_domain();
            if ($zone !== '') {
                $candidates = [
                    ['/var/www/html/cert/' . $zone . '.crt', '/var/www/html/cert/' . $zone . '.key'],
                    ['/etc/ssl/certs/' . $zone . '.crt', '/etc/ssl/private/' . $zone . '.key'],
                    ['/etc/letsencrypt/live/' . $zone . '/fullchain.pem', '/etc/letsencrypt/live/' . $zone . '/privkey.pem'],
                    ['/etc/letsencrypt/live/' . $zone . '/cert.pem', '/etc/letsencrypt/live/' . $zone . '/privkey.pem'],
                ];
                foreach ($candidates as [$candidateCert, $candidateKey]) {
                    if (is_file($candidateCert) && is_file($candidateKey)) {
                        return ['cert' => $candidateCert, 'key' => $candidateKey, 'custom' => false];
                    }
                }
            }
        }
        return null;
    }

    private function sslEnabled(string $siteName): bool
    {
        return $this->sslFiles($siteName) !== null;
    }

    public function reprovisionVhost(string $siteName): array
    {
        if (!validateSiteName($siteName)) {
            return ['success' => false, 'message' => 'Некорректное имя сайта.'];
        }
        $site = $this->getSite($siteName);
        if (!$site) {
            return ['success' => false, 'message' => 'Сайт не найден.'];
        }

        $sitePath = (string) $site['site_path'];
        $sitesRoot = realpath((string) panel_config('paths.sites'));
        $realPath = realpath($sitePath);
        if ($realPath === false || $sitesRoot === false
            || !str_starts_with($realPath . DIRECTORY_SEPARATOR, $sitesRoot . DIRECTORY_SEPARATOR)) {
            return ['success' => false, 'message' => 'Путь сайта находится вне разрешённого каталога.'];
        }

        $vhost = $this->provisionVhost($siteName, $realPath);
        $status = $vhost['ok'] ? 'active' : 'pending';
        $this->pdo->prepare('UPDATE user_sites SET status = ?, updated_at = NOW() WHERE id = ?')
            ->execute([$status, $site['id']]);
        Logger::info("Vhost reprovisioned for $siteName: $status");

        if (!$vhost['ok']) {
            return [
                'success' => false,
                'message' => 'Vhost не активирован: ' . $vhost['message'],
                'warnings' => ['Vhost не активирован: ' . $vhost['message']],
            ];
        }
        return ['success' => true, 'message' => 'Виртуальный хост обновлён.', 'warnings' => []];
    }

    /**
     * Абсолютный путь к sudo: в PHP-FPM/Apache PATH может отличаться от shell,
     * а на Ubuntu 26.04 /usr/bin/sudo — это sudo-rs.
     */
    private function sudoCommand(): string
    {
        $candidates = [];
        $configured = trim((string) panel_config('apache.sudo_path', ''));
        if ($configured !== '') {
            $candidates[] = $configured;
        }
        // На Ubuntu 26.04 /usr/bin/sudo — это sudo-rs, который отказывает при вызове
        // из Apache без TTY. Classic sudo (/usr/bin/sudo.ws) работает в том же окружении.
        $candidates[] = '/usr/bin/sudo.ws';
        $candidates[] = '/usr/bin/sudo';
        $candidates[] = '/bin/sudo';

        foreach ($candidates as $candidate) {
            if (@is_executable($candidate)) {
                return $candidate;
            }
        }
        return 'sudo';
    }

    private function logHelperFailure(string $action, string $subject, string $message, string $cmd): void
    {
        $uid = function_exists('posix_geteuid') ? (string) posix_geteuid() : 'n/a';
        Logger::warning(
            "$action failed for $subject: $message (cmd: $cmd; PATH=" . (string) getenv('PATH')
            . '; SAPI=' . PHP_SAPI . '; euid=' . $uid . ')'
        );
    }

    private function provisionVhost(string $siteName, string $sitePath): array
    {
        if (!(bool) panel_config('apache.enabled', false)) {
            return ['ok' => true, 'skipped' => true, 'message' => 'Apache provisioning отключён в конфиге.'];
        }

        $sudo = $this->sudoCommand();

        if ((bool) panel_config('apache.use_helper', true)) {
            $helper = (string) panel_config('apache.helper');
            $cmd = $sudo . ' -n ' . escapeshellarg($helper) . ' vhost-install '
                . escapeshellarg($siteName) . ' ' . escapeshellarg($sitePath) . ' 2>&1';
            exec($cmd, $output, $code);
            if ($code !== 0) {
                $message = trim(implode(' ', $output)) ?: 'helper завершился с ошибкой.';
                $this->logHelperFailure('vhost-install', $siteName, $message, $cmd);
                return ['ok' => false, 'message' => $message];
            }
            return ['ok' => true, 'message' => 'Vhost активирован.'];
        }

        $available = rtrim((string) panel_config('apache.sites_available'), '/\\') . '/' . $siteName . '.conf';
        if (@file_put_contents($available, $this->vhostTemplate($siteName, $sitePath)) === false) {
            return ['ok' => false, 'message' => 'Нет прав на запись в sites-available.'];
        }
        @chmod($available, 0644);

        exec($sudo . ' -n a2ensite ' . escapeshellarg($siteName . '.conf') . ' 2>&1', $out1, $c1);
        exec($sudo . ' -n apachectl configtest 2>&1', $out2, $c2);
        exec($sudo . ' -n systemctl reload ' . escapeshellarg((string) panel_config('apache.service', 'apache2')) . ' 2>&1', $out3, $c3);

        if ($c1 !== 0 || $c2 !== 0 || $c3 !== 0) {
            return ['ok' => false, 'message' => trim(implode(' ', array_merge($out1, $out2, $out3)))];
        }
        return ['ok' => true, 'message' => 'Vhost активирован.'];
    }

    private function removeVhost(string $siteName): void
    {
        if (!(bool) panel_config('apache.enabled', false)) {
            return;
        }

        $sudo = $this->sudoCommand();

        if ((bool) panel_config('apache.use_helper', true)) {
            $helper = (string) panel_config('apache.helper');
            $cmd = $sudo . ' -n ' . escapeshellarg($helper) . ' vhost-remove ' . escapeshellarg($siteName) . ' 2>&1';
            exec($cmd, $out, $code);
            if ($code !== 0) {
                $this->logHelperFailure('vhost-remove', $siteName, trim(implode(' ', $out)), $cmd);
            }
            return;
        }

        exec($sudo . ' -n a2dissite ' . escapeshellarg($siteName . '.conf') . ' 2>&1');
        $file = rtrim((string) panel_config('apache.sites_available'), '/\\') . '/' . $siteName . '.conf';
        if (is_file($file)) {
            @unlink($file);
        }
        exec($sudo . ' -n systemctl reload ' . escapeshellarg((string) panel_config('apache.service', 'apache2')) . ' 2>&1');
    }

    private function vhostTemplate(string $siteName, string $sitePath, ?string $domain = null, ?string $certSite = null): string
    {
        $domain = $domain ?: site_domain($siteName);
        $logDir = rtrim((string) panel_config('apache.log_dir', '/var/log/apache2'), '/\\');
        $escapedPath = str_replace('"', '\\"', $sitePath);
        $serverAdmin = (string) panel_config('apache.server_admin', 'admin@example.com');
        $sslFiles = $this->sslFiles($certSite ?? $siteName);
        $ssl = $sslFiles !== null;

        $vhost = "<VirtualHost *:80>\n"
            . "    ServerName {$domain}\n"
            . "    ServerAlias www.{$domain}\n"
            . "    ServerAdmin {$serverAdmin}\n"
            . "    DocumentRoot \"{$escapedPath}\"\n\n"
            . "    <Directory \"{$escapedPath}\">\n"
            . "        Options -Indexes +FollowSymLinks\n"
            . "        AllowOverride All\n"
            . "        Require all granted\n"
            . "    </Directory>\n\n"
            . "    ErrorLog {$logDir}/{$siteName}-error.log\n"
            . "    CustomLog {$logDir}/{$siteName}-access.log combined\n"
            . "</VirtualHost>\n";

        if ($ssl && $sslFiles !== null) {
            $cert = $sslFiles['cert'];
            $key = $sslFiles['key'];
            $vhost .= "\n<VirtualHost *:443>\n"
                . "    ServerName {$domain}\n"
                . "    ServerAlias www.{$domain}\n"
                . "    DocumentRoot \"{$escapedPath}\"\n\n"
                . "    SSLEngine on\n"
                . "    SSLCertificateFile {$cert}\n"
                . "    SSLCertificateKeyFile {$key}\n\n"
                . "    <Directory \"{$escapedPath}\">\n"
                . "        Options -Indexes +FollowSymLinks\n"
                . "        AllowOverride All\n"
                . "        Require all granted\n"
                . "    </Directory>\n\n"
                . "    ErrorLog {$logDir}/{$siteName}-ssl-error.log\n"
                . "    CustomLog {$logDir}/{$siteName}-ssl-access.log combined\n"
                . "</VirtualHost>\n";
        }

        return $vhost;
    }

    private function siteTemplate(string $siteName): string
    {
        $domain = site_domain($siteName);
        return '<!DOCTYPE html>
<html lang="ru">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>' . escape($siteName) . ' — сайт создан</title>
<style>
  :root { color-scheme: dark; --accent:#38f59a; --muted:#7f8c9b; }
  * { box-sizing: border-box; }
  body { margin:0; min-height:100vh; display:grid; place-items:center; background:#070a0d; color:#e8f1f7; font-family:ui-monospace,SFMono-Regular,Menlo,Consolas,monospace; padding:24px; }
  .card { width:min(640px,100%); border:1px solid rgba(56,245,154,.35); background:linear-gradient(160deg,rgba(56,245,154,.08),rgba(7,10,13,.9)); padding:36px; border-radius:16px; box-shadow:0 24px 80px rgba(0,0,0,.45); }
  .dot { display:inline-block; width:8px; height:8px; border-radius:50%; background:var(--accent); box-shadow:0 0 16px var(--accent); margin-right:8px; }
  h1 { margin:0 0 10px; font-size:clamp(26px,5vw,40px); letter-spacing:-.04em; }
  p { color:var(--muted); line-height:1.7; }
  code { color:var(--accent); }
  .rows { margin:24px 0; border-top:1px solid rgba(255,255,255,.08); }
  .row { display:flex; justify-content:space-between; gap:16px; padding:12px 0; border-bottom:1px solid rgba(255,255,255,.08); font-size:13px; }
  .row span:first-child { color:var(--muted); }
  a { color:#07100b; background:var(--accent); text-decoration:none; padding:11px 18px; border-radius:9px; font-weight:700; display:inline-block; }
</style>
</head>
<body>
  <main class="card">
    <div><span class="dot"></span><span style="color:var(--accent);font-size:12px;letter-spacing:.14em">SYSTEM ONLINE</span></div>
    <h1>' . escape($siteName) . '</h1>
    <p>Сайт успешно создан на панели. Замените этот файл своим проектом через файловый менеджер или загрузите его по FTP/SFTP.</p>
    <div class="rows">
      <div class="row"><span>Домен</span><code>' . escape($domain) . '</code></div>
      <div class="row"><span>Каталог</span><code>public_html</code></div>
      <div class="row"><span>PHP</span><code>' . PHP_VERSION . '</code></div>
      <div class="row"><span>Статус</span><code>active</code></div>
    </div>
    <a href="https://' . escape($domain) . '">Открыть сайт</a>
  </main>
</body>
</html>';
    }

    private function htaccessTemplate(bool $ssl): string
    {
        $rules = "# H4CK3R Panel — базовые правила\n"
            . "Options -Indexes\n"
            . "DirectoryIndex index.php index.html\n\n"
            . "<IfModule mod_headers.c>\n"
            . "    Header set X-Content-Type-Options \"nosniff\"\n"
            . "    Header set X-Frame-Options \"SAMEORIGIN\"\n"
            . "    Header set Referrer-Policy \"strict-origin-when-cross-origin\"\n"
            . "</IfModule>\n\n"
            . "<FilesMatch \"^(db_config\\.php|\\.env|\\.git.*)$\">\n"
            . "    Require all denied\n"
            . "</FilesMatch>\n";

        if ($ssl) {
            $rules .= "\n<IfModule mod_rewrite.c>\n"
                . "    RewriteEngine On\n"
                . "    RewriteCond %{HTTPS} off\n"
                . "    RewriteRule ^ https://%{HTTP_HOST}%{REQUEST_URI} [R=301,L]\n"
                . "</IfModule>\n";
        }

        return $rules;
    }

    private function copyDirectory(string $source, string $destination): bool
    {
        if (!is_dir($source) || file_exists($destination)) {
            return false;
        }
        if (!@mkdir($destination, 0750, true)) {
            return false;
        }
        try {
            $iterator = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($source, \FilesystemIterator::SKIP_DOTS),
                \RecursiveIteratorIterator::SELF_FIRST
            );
            $sourceLen = strlen(rtrim($source, '/\\')) + 1;
            foreach ($iterator as $item) {
                $path = $item->getPathname();
                $target = $destination . DIRECTORY_SEPARATOR . substr($path, $sourceLen);
                if ($item->isDir() && !$item->isLink()) {
                    if (!is_dir($target) && !@mkdir($target, 0750, true)) {
                        return false;
                    }
                } elseif ($item->isLink()) {
                    $linkTarget = @readlink($path);
                    if ($linkTarget === false || !@symlink($linkTarget, $target)) {
                        return false;
                    }
                } else {
                    if (!@copy($path, $target)) {
                        return false;
                    }
                    @chmod($target, $item->getPerms() & 0777);
                }
            }
            return true;
        } catch (\Throwable $e) {
            return false;
        }
    }

    private function createDatabase(string $siteName, string $ownerUsername): ?array
    {
        if (!(bool) panel_config('database.create_enabled', false)) {
            return null;
        }

        $prefix = preg_replace('/[^a-z0-9_]/', '', strtolower((string) panel_config('database.prefix', 'site_'))) ?: 'site_';
        $slug = preg_replace('/[^a-z0-9_]/', '_', strtolower($siteName));
        $dbName = substr($prefix . $slug, 0, 64);
        $dbUser = substr('u_' . sanitizeUsername($ownerUsername) . '_' . preg_replace('/[^a-z0-9_]/', '_', strtolower($siteName)), 0, 32);
        if ($dbUser === '' || $dbName === '') {
            return null;
        }
        $dbPass = Crypto::randomPassword(24);

        try {
            $conn = Database::connect(null, true);
            $conn->exec("CREATE DATABASE IF NOT EXISTS `{$dbName}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
            $quotedPass = $conn->quote($dbPass);
            // Создаём оба варианта host: часть установок MySQL не сопоставляет
            // TCP-подключение к 127.0.0.1 с аккаунтом 'user'@'localhost'.
            foreach (['localhost', '127.0.0.1'] as $host) {
                $conn->exec("CREATE USER IF NOT EXISTS '{$dbUser}'@'{$host}' IDENTIFIED BY {$quotedPass}");
                $conn->exec("ALTER USER '{$dbUser}'@'{$host}' IDENTIFIED BY {$quotedPass}");
                $conn->exec("GRANT ALL PRIVILEGES ON `{$dbName}`.* TO '{$dbUser}'@'{$host}'");
            }
            Logger::info("Database created: {$dbName}, user: {$dbUser}");
        } catch (PDOException $e) {
            Logger::error('Database creation failed: ' . $e->getMessage());
            return null;
        }

        return ['name' => $dbName, 'user' => $dbUser, 'pass' => $dbPass];
    }

    private function dropDatabase(string $dbName): array
    {
        if (!(bool) panel_config('database.drop_on_delete', false)) {
            return ['ok' => true, 'message' => 'Удаление БД отключено в конфиге — база сохранена.'];
        }
        if (!preg_match('/^[a-z0-9_]+$/', $dbName)) {
            return ['ok' => false, 'message' => 'Недопустимое имя базы данных.'];
        }

        try {
            $conn = Database::connect(null, true);
            $conn->exec("DROP DATABASE IF EXISTS `{$dbName}`");
            Logger::info("Database dropped: {$dbName}");
            return ['ok' => true, 'message' => 'База данных удалена.'];
        } catch (PDOException $e) {
            Logger::error('Drop database failed: ' . $e->getMessage());
            return ['ok' => false, 'message' => 'Не удалось удалить БД: ' . $e->getMessage()];
        }
    }
}
