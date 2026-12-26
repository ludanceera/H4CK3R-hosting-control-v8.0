<?php

declare(strict_types=1);

require_once __DIR__ . '/../../backend/bootstrap.php';

use Panel\Core\Auth;
use Panel\Core\Crypto;
use Panel\Core\Database;
use Panel\Core\Logger;
use Panel\Core\SiteManager;

Auth::requireLogin();
$user = Auth::getUser();
if (!$user) {
    redirect('login.php');
}

$pdo = Database::getInstance()->getConnection();
$siteManager = new SiteManager();

$siteName = strtolower(trim((string) ($_GET['site'] ?? '')));
if (!validateSiteName($siteName)) {
    flash('error', 'Некорректное имя сайта.');
    redirect('index.php?tab=sites');
}

$site = $siteManager->getSite($siteName);
if (!$site) {
    flash('error', 'Сайт не найден.');
    redirect('index.php?tab=sites');
}

$isAdmin = ($user['role'] ?? '') === 'admin';
if (!$isAdmin && (int) $site['user_id'] !== (int) $user['id']) {
    Logger::security("Access denied to site {$siteName} by {$user['username']}");
    http_response_code(403);
    exit('Доступ запрещён.');
}

$sitesRoot = realpath((string) panel_config('paths.sites'));
$sitePath = realpath((string) $site['site_path']);
if ($sitesRoot === false || $sitePath === false
    || !str_starts_with($sitePath . DIRECTORY_SEPARATOR, $sitesRoot . DIRECTORY_SEPARATOR)) {
    http_response_code(500);
    exit('Путь сайта находится вне разрешённого каталога. Проверьте запись в БД.');
}

$allowedTabs = ['overview', 'domains', 'files', 'database', 'ssl'];
$tab = in_array($_GET['tab'] ?? '', $allowedTabs, true) ? (string) $_GET['tab'] : 'overview';

$siteUrl = 'site_settings.php?site=' . urlencode($siteName);
$tabUrl = static function (string $tabName, array $extra = []) use ($siteName): string {
    $params = array_merge(['site' => $siteName, 'tab' => $tabName], $extra);
    return 'site_settings.php?' . http_build_query($params);
};

/* ============================= POST ============================= */

if (request_is_post()) {
    if (!csrf_ok()) {
        flash('error', 'Сессия истекла. Обновите страницу.');
        redirect($tabUrl($tab));
    }

    if (isset($_POST['rename_site'])) {
        $newName = strtolower(trim((string) ($_POST['new_name'] ?? '')));
        $result = $siteManager->renameSite($siteName, $newName, (int) $user['id'], $isAdmin);
        if ($result['success']) {
            flash('success', $result['message']);
            foreach ($result['warnings'] ?? [] as $warning) {
                flash('warning', $warning);
            }
            redirect('site_settings.php?site=' . urlencode($newName));
        }
        flash('error', $result['message']);
        redirect($tabUrl('overview'));
    }

    if (isset($_POST['add_domain'])) {
        $domain = strtolower(trim((string) ($_POST['domain'] ?? '')));
        $primary = site_domain($siteName);

        if (!validateDomain($domain)) {
            flash('error', 'Некорректный домен. Укажите полное имя, например example.com.');
            redirect($tabUrl('domains'));
        }
        if ($domain === $primary) {
            flash('error', 'Этот домен уже является поддоменом сайта.');
            redirect($tabUrl('domains'));
        }
        $reserved = array_filter([panel_admin_domain(), strtolower(trim((string) panel_config('domains.pma', ''), '.'))]);
        if (in_array($domain, $reserved, true)) {
            flash('error', 'Этот домен занят панелью (админка или phpMyAdmin).');
            redirect($tabUrl('domains'));
        }

        try {
            $check = $pdo->prepare('SELECT id FROM site_domains WHERE domain = ? LIMIT 1');
            $check->execute([$domain]);
            if ($check->fetch()) {
                flash('error', 'Этот домен уже привязан к другому сайту.');
                redirect($tabUrl('domains'));
            }

            $result = $siteManager->addDomain($domain, $sitePath);
            if (!$result['success']) {
                flash('error', 'Не удалось добавить домен: ' . $result['message']);
                redirect($tabUrl('domains'));
            }

            $pdo->prepare('INSERT INTO site_domains (site_name, domain, created_at) VALUES (?, ?, NOW())')
                ->execute([$siteName, $domain]);
            Logger::info("Domain {$domain} added to {$siteName} by {$user['username']}");
            flash('success', 'Домен добавлен: ' . $domain);
        } catch (PDOException $e) {
            Logger::error('Add domain failed: ' . $e->getMessage());
            flash('error', 'Не удалось сохранить домен. Проверьте схему БД (таблица site_domains).');
        }
        redirect($tabUrl('domains'));
    }

    if (isset($_POST['remove_domain'])) {
        $domainId = (int) ($_POST['domain_id'] ?? 0);
        $stmt = $pdo->prepare('SELECT * FROM site_domains WHERE id = ? AND site_name = ? LIMIT 1');
        $stmt->execute([$domainId, $siteName]);
        $domain = $stmt->fetch();
        if ($domain) {
            $result = $siteManager->removeDomain((string) $domain['domain']);
            if ($result['success']) {
                $pdo->prepare('DELETE FROM site_domains WHERE id = ?')->execute([$domainId]);
                Logger::info("Domain {$domain['domain']} removed from {$siteName} by {$user['username']}");
                flash('success', 'Домен удалён: ' . $domain['domain']);
            } else {
                flash('error', 'Не удалось удалить vhost домена: ' . $result['message']);
            }
        }
        redirect($tabUrl('domains'));
    }

    if (isset($_POST['create_folder'])) {
        $folder = trim((string) ($_POST['folder_name'] ?? ''));
        $rel = trim((string) ($_POST['path'] ?? ''), '/');

        if ($folder === '' || str_contains($folder, '/') || str_contains($folder, '\\') || in_array($folder, ['.', '..'], true)) {
            flash('error', 'Некорректное имя папки.');
            redirect($tabUrl('files', ['path' => $rel]));
        }

        $target = safe_path($sitePath, ($rel !== '' ? $rel . '/' : '') . $folder);
        if ($target === null || !is_dir(dirname($target)) || !is_writable(dirname($target))) {
            flash('error', 'Не удалось создать папку: нет прав или путь вне сайта.');
            redirect($tabUrl('files', ['path' => $rel]));
        }
        if (is_dir($target)) {
            flash('warning', 'Папка уже существует.');
            redirect($tabUrl('files', ['path' => $rel]));
        }

        if (@mkdir($target, 0755)) {
            @chmod($target, 0755);
            Logger::info("Folder created: {$folder} in {$siteName}");
            flash('success', 'Папка создана.');
        } else {
            flash('error', 'Не удалось создать папку. Проверьте права www-data.');
        }
        redirect($tabUrl('files', ['path' => $rel]));
    }

    if (isset($_POST['upload_file'])) {
        $rel = trim((string) ($_POST['path'] ?? ''), '/');
        $isAjax = !empty($_POST['ajax']);
        $maxBytes = (int) panel_config('files.max_upload_mb', 64) * 1024 * 1024;
        $uploadDir = safe_path($sitePath, $rel);
        $siteRoot = realpath($sitePath);

        $respond = static function (string $type, string $message, array $uploaded = [], array $errors = []) use ($isAjax, $tabUrl, $rel): never {
            flash($type, $message);
            if ($isAjax) {
                header('Content-Type: application/json; charset=UTF-8');
                echo json_encode([
                    'ok' => $type !== 'error',
                    'message' => $message,
                    'uploaded' => $uploaded,
                    'errors' => $errors,
                ], JSON_UNESCAPED_UNICODE);
                exit;
            }
            redirect($tabUrl('files', ['path' => $rel]));
        };

        if ($uploadDir === null || !is_dir($uploadDir) || !is_writable($uploadDir)) {
            $respond('error', 'Нет прав на загрузку в эту папку.');
        }

        $sanitizeRel = static function (string $value): string {
            $value = str_replace('\\', '/', $value);
            $value = preg_replace('#/+#', '/', $value) ?? '';
            $parts = [];
            foreach (explode('/', $value) as $part) {
                $part = trim($part);
                if ($part === '' || $part === '.' || $part === '..') {
                    continue;
                }
                $part = preg_replace('/[^\p{L}\p{N}._-]+/u', '_', $part) ?? '';
                if ($part === '' || $part === '.' || $part === '..') {
                    continue;
                }
                $parts[] = $part;
            }
            return implode('/', $parts);
        };

        $relativeMap = $_POST['relative_paths'] ?? null;
        $relativeMap = is_array($relativeMap) ? array_values($relativeMap) : [];
        $incoming = [];
        foreach (['upload', 'upload_dir'] as $field) {
            if (!isset($_FILES[$field]) || !is_array($_FILES[$field]) || !isset($_FILES[$field]['name'])) {
                continue;
            }
            $raw = $_FILES[$field];
            if (is_array($raw['name'])) {
                $count = count($raw['name']);
                for ($i = 0; $i < $count; $i++) {
                    $incoming[] = [
                        'field' => $field,
                        'index' => $i,
                        'name' => (string) ($raw['name'][$i] ?? ''),
                        'tmp_name' => (string) ($raw['tmp_name'][$i] ?? ''),
                        'error' => (int) ($raw['error'][$i] ?? UPLOAD_ERR_NO_FILE),
                        'size' => (int) ($raw['size'][$i] ?? 0),
                        'full_path' => (string) ($raw['full_path'][$i] ?? ''),
                    ];
                }
            } else {
                $incoming[] = [
                    'field' => $field,
                    'index' => 0,
                    'name' => (string) $raw['name'],
                    'tmp_name' => (string) ($raw['tmp_name'] ?? ''),
                    'error' => (int) ($raw['error'] ?? UPLOAD_ERR_NO_FILE),
                    'size' => (int) ($raw['size'] ?? 0),
                    'full_path' => (string) ($raw['full_path'] ?? ''),
                ];
            }
        }

        if (count($incoming) > 1000) {
            $respond('error', 'Слишком много файлов за один раз (максимум 1000).');
        }

        $uploaded = [];
        $errors = [];
        foreach ($incoming as $file) {
            if ($file['error'] === UPLOAD_ERR_NO_FILE) {
                continue;
            }
            if ($file['error'] !== UPLOAD_ERR_OK) {
                $reason = match ($file['error']) {
                    UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE => 'файл слишком большой для PHP',
                    UPLOAD_ERR_PARTIAL => 'загрузка прервана',
                    default => 'ошибка загрузки (' . $file['error'] . ')',
                };
                $errors[] = ($file['name'] !== '' ? $file['name'] : 'файл') . ': ' . $reason;
                continue;
            }
            if ($file['size'] > $maxBytes) {
                $errors[] = $file['name'] . ': больше допустимого размера (' . formatSize($maxBytes) . ')';
                continue;
            }

            $rawRel = '';
            if ($file['field'] === 'upload'
                && isset($relativeMap[$file['index']])
                && is_string($relativeMap[$file['index']])
                && trim($relativeMap[$file['index']]) !== '') {
                $rawRel = $relativeMap[$file['index']];
            } elseif ($file['full_path'] !== '' && ($file['field'] === 'upload_dir' || str_contains($file['full_path'], '/'))) {
                $rawRel = $file['full_path'];
            }
            if ($rawRel === '') {
                $rawRel = $file['name'];
            }

            $clean = $sanitizeRel($rawRel);
            if ($clean === '') {
                $errors[] = $file['name'] . ': некорректное имя файла';
                continue;
            }

            $subDir = dirname($clean);
            $targetDir = $uploadDir;
            if ($subDir !== '.' && $subDir !== '') {
                foreach (explode('/', $subDir) as $segment) {
                    $targetDir .= '/' . $segment;
                    if (!is_dir($targetDir)) {
                        if (!@mkdir($targetDir, 0755) && !is_dir($targetDir)) {
                            $errors[] = $clean . ': не удалось создать папку';
                            continue 2;
                        }
                        @chmod($targetDir, 0755);
                    }
                }
            }

            $targetDirReal = realpath($targetDir);
            if ($targetDirReal === false || $siteRoot === false
                || !str_starts_with($targetDirReal . DIRECTORY_SEPARATOR, $siteRoot . DIRECTORY_SEPARATOR)) {
                $errors[] = $clean . ': путь вне сайта';
                continue;
            }
            if (!is_writable($targetDirReal)) {
                $errors[] = $clean . ': нет прав на запись в папку';
                continue;
            }

            $target = $targetDirReal . '/' . basename($clean);
            if (!move_uploaded_file($file['tmp_name'], $target)) {
                $errors[] = $clean . ': не удалось сохранить файл';
                continue;
            }
            @chmod($target, 0644);
            $uploaded[] = $clean;
        }

        if (!$uploaded && !$errors) {
            $respond('error', 'Файл не загружен или возникла ошибка загрузки.');
        }

        Logger::info('Uploaded files: ' . count($uploaded) . " to {$siteName}" . ($errors ? ' (errors: ' . count($errors) . ')' : ''));
        $message = $uploaded
            ? 'Загружено файлов: ' . count($uploaded) . (count($uploaded) <= 3 ? ' (' . implode(', ', $uploaded) . ')' : '')
            : 'Файлы не загружены';
        if ($errors) {
            $message .= '. Ошибки: ' . implode('; ', array_slice($errors, 0, 5)) . (count($errors) > 5 ? ' …' : '');
        }
        $respond($errors ? ($uploaded ? 'warning' : 'error') : 'success', $message, $uploaded, $errors);
    }

    if (isset($_POST['save_file'])) {
        $rel = trim((string) ($_POST['file_path'] ?? ''), '/');
        $target = safe_path($sitePath, $rel);
        $content = (string) ($_POST['content'] ?? '');
        $maxEdit = (int) panel_config('files.max_edit_bytes', 1048576);

        if ($target === null || !is_file($target) || !is_writable($target)) {
            flash('error', 'Файл недоступен для записи.');
            redirect($tabUrl('files', ['path' => dirname($rel) === '.' ? '' : dirname($rel)]));
        }
        if (strlen($content) > $maxEdit) {
            flash('error', 'Содержимое превышает допустимый размер редактирования.');
            redirect($tabUrl('files', ['path' => dirname($rel) === '.' ? '' : dirname($rel)]));
        }

        if (file_put_contents($target, $content) === false) {
            flash('error', 'Не удалось сохранить файл.');
        } else {
            @chmod($target, 0644);
            Logger::info("File saved: {$rel} in {$siteName}");
            flash('success', 'Файл сохранён: ' . basename($rel));
        }
        redirect($tabUrl('files', ['path' => dirname($rel) === '.' ? '' : dirname($rel)]));
    }

    if (isset($_POST['delete_path'])) {
        $rel = trim((string) ($_POST['target_path'] ?? ''), '/');
        $target = safe_path($sitePath, $rel);

        if ($target === null || $target === $sitePath) {
            flash('error', 'Нельзя удалить корень сайта.');
            redirect($tabUrl('files'));
        }
        if (!file_exists($target)) {
            flash('error', 'Файл или папка не найдены.');
            redirect($tabUrl('files'));
        }
        if (!is_writable(dirname($target))) {
            flash('error', 'Нет прав на удаление.');
            redirect($tabUrl('files'));
        }

        $ok = is_dir($target) ? removeDirectory($target) : @unlink($target);
        if ($ok) {
            Logger::info("Path deleted: {$rel} from {$siteName}");
            flash('success', 'Удалено: ' . basename($rel));
        } else {
            flash('error', 'Не удалось удалить объект.');
        }
        redirect($tabUrl('files'));
    }

    if (isset($_POST['reprovision_vhost'])) {
        $result = $siteManager->reprovisionVhost($siteName);
        if ($result['success']) {
            flash('success', $result['message']);
        } else {
            flash('error', $result['message']);
        }
        redirect($tabUrl('overview'));
    }

    if (isset($_POST['save_ssl'])) {
        $certsRoot = rtrim((string) panel_config('paths.certs', PANEL_ROOT . '/storage/certs'), '/\\');
        $certDir = $certsRoot . '/' . $siteName;
        $certUpload = $_FILES['cert_file'] ?? null;
        $keyUpload = $_FILES['key_file'] ?? null;
        $maxCertBytes = 262144;

        if (!$certUpload || ($certUpload['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK
            || !$keyUpload || ($keyUpload['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            flash('error', 'Загрузите оба файла: сертификат и приватный ключ.');
            redirect($tabUrl('ssl'));
        }
        if ((int) $certUpload['size'] > $maxCertBytes || (int) $keyUpload['size'] > $maxCertBytes) {
            flash('error', 'Файл сертификата или ключа слишком большой.');
            redirect($tabUrl('ssl'));
        }

        $certPem = trim((string) @file_get_contents($certUpload['tmp_name']));
        $keyPem = trim((string) @file_get_contents($keyUpload['tmp_name']));
        if ($certPem === '' || $keyPem === '') {
            flash('error', 'Файлы сертификата и ключа пустые.');
            redirect($tabUrl('ssl'));
        }
        if (!function_exists('openssl_x509_read')) {
            flash('error', 'Расширение OpenSSL недоступно на сервере.');
            redirect($tabUrl('ssl'));
        }

        $certRes = @openssl_x509_read($certPem);
        if ($certRes === false) {
            flash('error', 'Не удалось прочитать сертификат. Ожидается файл PEM (fullchain.pem).');
            redirect($tabUrl('ssl'));
        }
        $keyRes = @openssl_pkey_get_private($keyPem);
        if ($keyRes === false) {
            flash('error', 'Не удалось прочитать приватный ключ. Ожидается PEM без пароля (privkey.pem).');
            redirect($tabUrl('ssl'));
        }
        if (!@openssl_x509_check_private_key($certRes, $keyRes)) {
            flash('error', 'Сертификат и приватный ключ не соответствуют друг другу.');
            redirect($tabUrl('ssl'));
        }

        if (!is_dir($certDir) && !@mkdir($certDir, 0750, true)) {
            flash('error', 'Не удалось создать каталог для сертификатов сайта.');
            redirect($tabUrl('ssl'));
        }
        if (!is_writable($certDir)) {
            flash('error', 'Каталог сертификатов недоступен для записи. Проверьте права storage/certs.');
            redirect($tabUrl('ssl'));
        }

        $certTmp = $certDir . '/.fullchain.tmp';
        $keyTmp = $certDir . '/.privkey.tmp';
        $written = @file_put_contents($certTmp, $certPem . "\n") !== false
            && @file_put_contents($keyTmp, $keyPem . "\n") !== false;
        if ($written) {
            @chmod($certTmp, 0640);
            @chmod($keyTmp, 0640);
            $written = @rename($certTmp, $certDir . '/fullchain.pem')
                && @rename($keyTmp, $certDir . '/privkey.pem');
        }
        if (!$written) {
            @unlink($certTmp);
            @unlink($keyTmp);
            flash('error', 'Не удалось сохранить файлы сертификата.');
            redirect($tabUrl('ssl'));
        }

        Logger::info("SSL certificate uploaded for {$siteName} by {$user['username']}");
        $result = $siteManager->reprovisionVhost($siteName);
        if ($result['success']) {
            flash('success', 'Сертификат сохранён и применён к vhost сайта.');
        } else {
            flash('warning', 'Сертификат сохранён, но vhost не обновлён: ' . $result['message']);
        }
        redirect($tabUrl('ssl'));
    }

    if (isset($_POST['remove_ssl'])) {
        $certsRoot = realpath((string) panel_config('paths.certs', PANEL_ROOT . '/storage/certs'));
        $certDir = $certsRoot !== false ? realpath($certsRoot . '/' . $siteName) : false;
        if ($certsRoot !== false && $certDir !== false
            && str_starts_with($certDir . DIRECTORY_SEPARATOR, $certsRoot . DIRECTORY_SEPARATOR)) {
            removeDirectory($certDir);
            Logger::info("Custom SSL certificate removed for {$siteName} by {$user['username']}");
        }
        $result = $siteManager->reprovisionVhost($siteName);
        if ($result['success']) {
            flash('success', 'Пользовательский сертификат удалён, vhost обновлён.');
        } else {
            flash('warning', 'Сертификат удалён, но vhost не обновлён: ' . $result['message']);
        }
        redirect($tabUrl('ssl'));
    }
}

/* ============================= DATA ============================= */

$siteSize = getDirectorySize($sitePath);
try {
    $pdo->prepare('UPDATE user_sites SET disk_usage = ? WHERE id = ?')->execute([$siteSize, $site['id']]);
} catch (PDOException) {
    // ignore
}

try {
    $stmt = $pdo->prepare('SELECT * FROM site_domains WHERE site_name = ? ORDER BY created_at ASC');
    $stmt->execute([$siteName]);
    $domains = $stmt->fetchAll();
} catch (PDOException) {
    $domains = [];
    flash('warning', 'Таблица site_domains не найдена. Запустите install.php для обновления схемы.');
}

$dbInfo = null;
if (!empty($site['database_name'])) {
    $dbInfo = [
        'name' => (string) $site['database_name'],
        'user' => (string) ($site['database_user'] ?? ''),
        'pass' => Crypto::decrypt((string) ($site['database_password'] ?? '')),
    ];
}

// Данные SSL: пользовательский сертификат сайта или глобальный из конфига.
$certsRoot = rtrim((string) panel_config('paths.certs', PANEL_ROOT . '/storage/certs'), '/\\');
$hasCustomCert = is_file($certsRoot . '/' . $siteName . '/fullchain.pem')
    && is_file($certsRoot . '/' . $siteName . '/privkey.pem');
$sslFiles = $siteManager->sslFiles($siteName);
$sslCertInfo = null;
if ($sslFiles !== null) {
    $certPem = @file_get_contents($sslFiles['cert']);
    if (is_string($certPem) && function_exists('openssl_x509_parse')) {
        $parsed = @openssl_x509_parse($certPem);
        if (is_array($parsed)) {
            $validTo = isset($parsed['validTo_time_t']) ? (int) $parsed['validTo_time_t'] : null;
            $sslCertInfo = [
                'subject' => (string) ($parsed['subject']['CN'] ?? ($parsed['name'] ?? '—')),
                'issuer' => (string) ($parsed['issuer']['CN'] ?? ($parsed['issuer']['O'] ?? '—')),
                'valid_from' => isset($parsed['validFrom_time_t']) ? date('d.m.Y H:i', (int) $parsed['validFrom_time_t']) : '—',
                'valid_to' => $validTo !== null ? date('d.m.Y H:i', $validTo) : '—',
                'days_left' => $validTo !== null ? (int) floor(($validTo - time()) / 86400) : null,
            ];
        }
    }
}
$globalCertPath = (string) panel_config('apache.cert_path', '');
$globalKeyPath = (string) panel_config('apache.key_path', '');
$globalSslReady = (bool) panel_config('apache.ssl', false)
    && $globalCertPath !== '' && $globalKeyPath !== ''
    && is_file($globalCertPath) && is_file($globalKeyPath);

// Текущая директория файлового менеджера.
$relRequest = trim((string) ($_GET['path'] ?? ''), '/');
$currentPath = safe_path($sitePath, $relRequest);
if ($currentPath === null || !is_dir($currentPath)) {
    $currentPath = $sitePath;
}
$relPath = trim(str_replace('\\', '/', substr($currentPath, strlen($sitePath))), '/');

$editingFile = false;
$editRel = '';
$editContent = '';
$editError = '';
$editRequest = trim((string) ($_GET['edit'] ?? ''), '/');
if ($editRequest !== '') {
    $editTarget = safe_path($sitePath, $editRequest);
    $maxEdit = (int) panel_config('files.max_edit_bytes', 1048576);
    $ext = strtolower((string) pathinfo($editRequest, PATHINFO_EXTENSION));
    $allowedExt = (array) panel_config('files.editable_extensions', []);

    if ($editTarget === null || !is_file($editTarget)) {
        $editError = 'Файл не найден.';
    } elseif (!in_array($ext, $allowedExt, true)) {
        $editError = 'Редактирование файлов .' . $ext . ' запрещено.';
    } elseif (filesize($editTarget) > $maxEdit) {
        $editError = 'Файл слишком большой для редактора.';
    } elseif (!is_readable($editTarget)) {
        $editError = 'Нет прав на чтение файла.';
    } else {
        $editingFile = true;
        $editRel = $editRequest;
        $editContent = (string) file_get_contents($editTarget);
        $tab = 'files';
    }
}

$files = [];
$dirEntries = @scandir($currentPath);
if ($dirEntries !== false) {
    foreach ($dirEntries as $entry) {
        if ($entry === '.' || $entry === '..') {
            continue;
        }
        $full = $currentPath . '/' . $entry;
        $isDir = is_dir($full);
        $files[] = [
            'name' => $entry,
            'rel' => ($relPath !== '' ? $relPath . '/' : '') . $entry,
            'dir' => $isDir,
            'size' => $isDir ? 0 : (int) @filesize($full),
            'modified' => @filemtime($full) ?: 0,
            'perms' => substr(sprintf('%o', @fileperms($full) ?: 0), -4),
            'writable' => is_writable($full),
        ];
    }
}
usort($files, static function (array $a, array $b): int {
    if ($a['dir'] !== $b['dir']) {
        return $a['dir'] ? -1 : 1;
    }
    return strnatcasecmp($a['name'], $b['name']);
});

$breadcrumbs = [];
if ($relPath !== '') {
    $parts = explode('/', $relPath);
    $accum = '';
    foreach ($parts as $part) {
        $accum = $accum === '' ? $part : $accum . '/' . $part;
        $breadcrumbs[] = ['name' => $part, 'path' => $accum];
    }
}

$zoneDomain = panel_zone_domain();
$pageTitle = 'Настройки сайта';
$pageActive = 'sites';
$pageSubtitle = '<span class="mono">' . escape(site_domain($siteName)) . '</span> · ' . escape(formatSize($siteSize)) . ' · владелец: ' . escape($site['owner_name'] ?? $user['username']);
$pageActions = '<a class="btn btn-ghost" href="index.php?tab=sites">← Назад</a>'
    . '<a class="btn btn-primary" href="' . escape(site_url($siteName)) . '" target="_blank" rel="noopener">Открыть сайт ↗</a>';

require __DIR__ . '/partials/header.php';
?>

<div class="tabs">
    <button class="tab-btn <?= $tab === 'overview' ? 'active' : '' ?>" data-tab="overview" onclick="showTab('overview')">Обзор</button>
    <button class="tab-btn <?= $tab === 'domains' ? 'active' : '' ?>" data-tab="domains" onclick="showTab('domains')">Домены</button>
    <button class="tab-btn <?= $tab === 'files' ? 'active' : '' ?>" data-tab="files" onclick="showTab('files')">Файлы</button>
    <button class="tab-btn <?= $tab === 'database' ? 'active' : '' ?>" data-tab="database" onclick="showTab('database')">База данных</button>
    <button class="tab-btn <?= $tab === 'ssl' ? 'active' : '' ?>" data-tab="ssl" onclick="showTab('ssl')">SSL</button>
</div>

<!-- ============================= OVERVIEW ============================= -->
<div id="tab-overview" class="tab-content <?= $tab === 'overview' ? 'active' : '' ?>">
    <div class="two-col">
        <section class="card">
            <h3>Имя сайта</h3>
            <form method="post" action="<?= escape($tabUrl('overview')) ?>">
                <?= csrf_field() ?>
                <div class="field">
                    <label for="newName">Новое имя</label>
                    <div class="input-group">
                        <input type="text" id="newName" name="new_name" value="<?= escape($siteName) ?>" required pattern="[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?">
                        <?php if ($zoneDomain !== ''): ?><span class="suffix">.<?= escape($zoneDomain) ?></span><?php endif; ?>
                    </div>
                    <div class="field-help">Каталог и основной vhost будут переименованы. Поддомен изменится сразу.</div>
                </div>
                <button type="submit" name="rename_site" class="btn btn-primary" onclick="return confirm('Переименовать сайт? Старый поддомен перестанет работать.');">Переименовать</button>
            </form>
        </section>

        <section class="card">
            <h3>Информация</h3>
            <div class="info-list">
                <div class="info-row"><span>Основной домен</span><span class="mono"><?= escape(site_domain($siteName)) ?></span></div>
                <div class="info-row"><span>Путь</span><span class="mono small"><?= escape($sitePath) ?></span></div>
                <div class="info-row"><span>Создан</span><span><?= escape(formatDateTime($site['created_at'] ?? null)) ?></span></div>
                <div class="info-row"><span>Обновлён</span><span><?= escape(formatDateTime($site['updated_at'] ?? null)) ?></span></div>
                <div class="info-row"><span>Размер</span><span><?= escape(formatSize($siteSize)) ?></span></div>
                <div class="info-row"><span>Статус</span><span class="badge badge-active"><?= escape($site['status'] ?? 'active') ?></span></div>
                <div class="info-row"><span>Владелец</span><span><?= escape($site['owner_name'] ?? $user['username']) ?></span></div>
            </div>
            <form method="post" action="<?= escape($tabUrl('overview')) ?>" class="mt-2">
                <?= csrf_field() ?>
                <button type="submit" name="reprovision_vhost" class="btn-sm btn-ghost">Переактивировать vhost</button>
            </form>
        </section>
    </div>

    <section class="card">
        <h3>Публикация файлов</h3>
        <div class="info-list">
            <div class="info-row"><span>FTP / SFTP</span><span>Подключитесь к серверу и работайте в каталоге <code class="inline"><?= escape($sitePath) ?></code></span></div>
            <div class="info-row"><span>Права</span><span>Каталог должен быть доступен пользователю веб-сервера (<code class="inline">www-data</code>) на запись.</span></div>
            <div class="info-row"><span>Точка входа</span><span><code class="inline">index.php</code> или <code class="inline">index.html</code></span></div>
        </div>
    </section>
</div>

<!-- ============================= DOMAINS ============================= -->
<div id="tab-domains" class="tab-content <?= $tab === 'domains' ? 'active' : '' ?>">
    <div class="two-col">
        <section class="card">
            <h3>Поддомен сайта</h3>
            <div class="domain-item">
                <span class="badge badge-active">primary</span>
                <span class="domain-name"><?= escape(site_domain($siteName)) ?></span>
                <a class="btn-sm btn-ghost" href="<?= escape(site_url($siteName)) ?>" target="_blank" rel="noopener">Открыть</a>
            </div>
            <p class="small muted mt-2">
                Поддомен создаётся автоматически<?= $zoneDomain !== '' ? ' в зоне <code class="inline">' . escape($zoneDomain) . '</code>' : '' ?>.
                Для него нужен wildcard DNS и wildcard TLS. Свой домен (например, основной) добавьте справа — панель создаст для него отдельный vhost.
            </p>
        </section>

        <section class="card">
            <h3>Добавить домен</h3>
            <form method="post" action="<?= escape($tabUrl('domains')) ?>">
                <?= csrf_field() ?>
                <div class="field">
                    <label for="domain">Полное имя домена</label>
                    <input type="text" id="domain" name="domain" placeholder="example.com" required autocomplete="off">
                    <div class="field-help">Домен должен указывать A/AAAA-записью на этот сервер. Панель создаст отдельный vhost (с алиасом www).</div>
                </div>
                <button type="submit" name="add_domain" class="btn btn-primary">Добавить домен</button>
            </form>
        </section>
    </div>

    <section class="card">
        <h3>Дополнительные домены</h3>
        <?php if (!$domains): ?>
            <div class="empty-state" style="padding:30px 16px;">
                <p class="mb-0">Дополнительных доменов нет.</p>
            </div>
        <?php else: ?>
            <?php foreach ($domains as $domain): ?>
                <div class="domain-item">
                    <span class="badge">alias</span>
                    <span class="domain-name"><?= escape($domain['domain']) ?></span>
                    <form method="post" action="<?= escape($tabUrl('domains')) ?>" onsubmit="return confirm('Удалить домен <?= escape($domain['domain']) ?>?');">
                        <?= csrf_field() ?>
                        <input type="hidden" name="domain_id" value="<?= (int) $domain['id'] ?>">
                        <button type="submit" name="remove_domain" class="btn-sm btn-danger">Удалить</button>
                    </form>
                </div>
            <?php endforeach; ?>
        <?php endif; ?>
    </section>
</div>

<!-- ============================= FILES ============================= -->
<div id="tab-files" class="tab-content <?= $tab === 'files' ? 'active' : '' ?>">
    <?php if ($editError !== ''): ?>
        <div class="message error"><span class="message-mark">!</span><span><?= escape($editError) ?></span></div>
    <?php endif; ?>

    <?php if ($editingFile): ?>
        <section class="card">
            <div class="editor-toolbar">
                <h3 style="margin:0;">Редактор</h3>
                <span class="file-path"><?= escape($editRel) ?></span>
            </div>
            <form method="post" action="<?= escape($tabUrl('files')) ?>">
                <?= csrf_field() ?>
                <input type="hidden" name="file_path" value="<?= escape($editRel) ?>">
                <textarea class="code-editor" name="content" spellcheck="false"><?= escape($editContent) ?></textarea>
                <div class="mt-2" style="display:flex;gap:8px;flex-wrap:wrap;">
                    <button type="submit" name="save_file" class="btn btn-primary">Сохранить</button>
                    <a class="btn btn-ghost" href="<?= escape($tabUrl('files', ['path' => dirname($editRel) === '.' ? '' : dirname($editRel)])) ?>">Отмена</a>
                    <span class="small muted" style="align-self:center;"><?= escape(formatSize(strlen($editContent))) ?> · UTF-8</span>
                </div>
            </form>
        </section>
    <?php endif; ?>

    <section class="card">
        <div class="card-head">
            <h3>Файловый менеджер</h3>
            <div class="table-actions">
                <form method="post" action="<?= escape($tabUrl('files')) ?>" class="inline-form">
                    <?= csrf_field() ?>
                    <input type="hidden" name="path" value="<?= escape($relPath) ?>">
                    <input type="text" name="folder_name" placeholder="новая папка" required style="width:130px;height:33px;">
                    <button type="submit" name="create_folder" class="btn-sm btn-ghost">+ Папка</button>
                </form>
            </div>
        </div>

        <div class="breadcrumb-trail">
            <a href="<?= escape($tabUrl('files')) ?>"><?= escape($siteName) ?></a>
            <?php foreach ($breadcrumbs as $crumb): ?>
                <span class="sep">/</span>
                <a href="<?= escape($tabUrl('files', ['path' => $crumb['path']])) ?>"><?= escape($crumb['name']) ?></a>
            <?php endforeach; ?>
            <?php if ($relPath === ''): ?><span class="sep">/</span><span class="muted-2">public_html</span><?php endif; ?>
        </div>

        <div class="upload-zone" id="uploadDropzone">
            <form method="post" action="<?= escape($tabUrl('files')) ?>" enctype="multipart/form-data" id="uploadForm" class="upload-form">
                <?= csrf_field() ?>
                <input type="hidden" name="path" value="<?= escape($relPath) ?>">
                <div class="upload-zone-inner">
                    <div class="upload-zone-icon">
                        <svg width="26" height="26" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"><path d="M12 16V4"/><path d="m7 9 5-5 5 5"/><path d="M4 16v3a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2v-3"/></svg>
                    </div>
                    <div class="upload-zone-text">
                        <strong>Перетащите файлы или папки сюда</strong>
                        <span>или выберите вручную: можно сразу несколько файлов и целую папку. Лимит — <?= (int) panel_config('files.max_upload_mb', 64) ?> МБ на файл.</span>
                    </div>
                    <div class="upload-zone-actions">
                        <label class="btn-sm btn-ghost upload-pick">
                            Выбрать файлы
                            <input type="file" id="uploadFiles" name="upload[]" multiple>
                        </label>
                        <label class="btn-sm btn-ghost upload-pick">
                            Выбрать папку
                            <input type="file" id="uploadFolder" name="upload_dir[]" webkitdirectory directory multiple>
                        </label>
                        <button type="submit" name="upload_file" class="btn-sm btn-primary" id="uploadSubmit">Загрузить</button>
                    </div>
                    <div class="upload-zone-selection small muted" id="uploadSelection"></div>
                    <div class="upload-zone-progress" id="uploadStatus" aria-live="polite"></div>
                </div>
            </form>
        </div>

        <div class="table-wrapper">
            <table>
                <thead>
                <tr>
                    <th>Имя</th>
                    <th>Тип</th>
                    <th>Размер</th>
                    <th>Изменён</th>
                    <th>Права</th>
                    <th></th>
                </tr>
                </thead>
                <tbody>
                <?php if ($relPath !== ''): ?>
                    <tr>
                        <td colspan="6">
                            <a href="<?= escape($tabUrl('files', ['path' => dirname($relPath) === '.' ? '' : dirname($relPath)])) ?>" class="file-name">← ..</a>
                        </td>
                    </tr>
                <?php endif; ?>

                <?php foreach ($files as $file): ?>
                    <tr>
                        <td>
                            <?php if ($file['dir']): ?>
                                <a class="file-name" href="<?= escape($tabUrl('files', ['path' => $file['rel']])) ?>">
                                    <span class="file-icon dir"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7"><path d="M3 7a2 2 0 0 1 2-2h5l2 2h7a2 2 0 0 1 2 2v9a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2Z"/></svg></span>
                                    <?= escape($file['name']) ?>/
                                </a>
                            <?php else: ?>
                                <a class="file-name" href="<?= escape($tabUrl('files', ['path' => $relPath, 'edit' => $file['rel']])) ?>">
                                    <span class="file-icon"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8Z"/><path d="M14 2v6h6"/></svg></span>
                                    <?= escape($file['name']) ?>
                                </a>
                            <?php endif; ?>
                        </td>
                        <td><span class="badge <?= $file['dir'] ? 'badge-admin' : '' ?>"><?= $file['dir'] ? 'DIR' : 'FILE' ?></span></td>
                        <td class="mono"><?= $file['dir'] ? '—' : escape(formatSize($file['size'])) ?></td>
                        <td class="mono muted"><?= $file['modified'] ? date('d.m.Y H:i', $file['modified']) : '—' ?></td>
                        <td class="mono muted"><?= escape($file['perms']) ?></td>
                        <td>
                            <div class="table-actions">
                                <?php if (!$file['dir']): ?>
                                    <a class="btn-sm btn-ghost" href="<?= escape($tabUrl('files', ['path' => $relPath, 'edit' => $file['rel']])) ?>">Редактировать</a>
                                <?php endif; ?>
                                <form method="post" action="<?= escape($tabUrl('files')) ?>" class="inline-form" onsubmit="return confirm('Удалить <?= $file['dir'] ? 'папку' : 'файл' ?> <?= escape($file['name']) ?> безвозвратно?');">
                                    <?= csrf_field() ?>
                                    <input type="hidden" name="target_path" value="<?= escape($file['rel']) ?>">
                                    <button type="submit" name="delete_path" class="btn-sm btn-danger">Удалить</button>
                                </form>
                            </div>
                        </td>
                    </tr>
                <?php endforeach; ?>

                <?php if (!$files): ?>
                    <tr><td colspan="6" class="muted" style="text-align:center;padding:28px;">Папка пуста</td></tr>
                <?php endif; ?>
                </tbody>
            </table>
        </div>

        <?php if (!is_writable($currentPath)): ?>
            <div class="message warning mt-2"><span class="message-mark">!</span><span>Каталог недоступен для записи. Выполните на сервере: <code class="inline">chown -R www-data:www-data <?= escape($currentPath) ?></code></span></div>
        <?php endif; ?>
    </section>
</div>

<!-- ============================= SSL ============================= -->
<div id="tab-ssl" class="tab-content <?= $tab === 'ssl' ? 'active' : '' ?>">
    <div class="two-col">
        <section class="card">
            <h3>Текущий сертификат</h3>
            <?php if ($sslFiles !== null): ?>
                <div class="info-list">
                    <div class="info-row">
                        <span>Источник</span>
                        <span><span class="badge badge-active"><?= $hasCustomCert ? 'свой сертификат' : 'глобальный (wildcard)' ?></span></span>
                    </div>
                    <?php if ($sslCertInfo !== null): ?>
                        <div class="info-row"><span>Домен (CN)</span><span class="mono"><?= escape($sslCertInfo['subject']) ?></span></div>
                        <div class="info-row"><span>Издатель</span><span><?= escape($sslCertInfo['issuer']) ?></span></div>
                        <div class="info-row"><span>Действует с</span><span><?= escape($sslCertInfo['valid_from']) ?></span></div>
                        <div class="info-row"><span>Действует до</span><span><?= escape($sslCertInfo['valid_to']) ?></span></div>
                        <div class="info-row"><span>Осталось</span><span><?= $sslCertInfo['days_left'] !== null ? (int) $sslCertInfo['days_left'] . ' дн.' : '—' ?></span></div>
                    <?php endif; ?>
                    <div class="info-row"><span>Сертификат</span><span class="mono small"><?= escape($sslFiles['cert']) ?></span></div>
                    <div class="info-row"><span>Ключ</span><span class="mono small"><?= escape($sslFiles['key']) ?></span></div>
                </div>
                <?php if ($hasCustomCert): ?>
                    <form method="post" action="<?= escape($tabUrl('ssl')) ?>" class="mt-2" onsubmit="return confirm('Удалить пользовательский сертификат сайта?');">
                        <?= csrf_field() ?>
                        <button type="submit" name="remove_ssl" class="btn-sm btn-danger">Удалить свой сертификат</button>
                    </form>
                <?php endif; ?>
            <?php else: ?>
                <div class="message warning">
                    <span class="message-mark">!</span>
                    <span>HTTPS не настроен: ни пользовательский, ни глобальный сертификат не найдены. Загрузите сертификат и ключ справа.</span>
                </div>
            <?php endif; ?>
        </section>

        <section class="card">
            <h3><?= $hasCustomCert ? 'Заменить сертификат' : 'Добавить сертификат' ?></h3>
            <form method="post" action="<?= escape($tabUrl('ssl')) ?>" enctype="multipart/form-data">
                <?= csrf_field() ?>
                <div class="field">
                    <label for="cert_file">Сертификат (PEM, полная цепочка)</label>
                    <input type="file" id="cert_file" name="cert_file" accept=".pem,.crt,.cer" required>
                    <div class="field-help">Подойдёт fullchain.pem от Let's Encrypt или самоподписанный сертификат в PEM.</div>
                </div>
                <div class="field">
                    <label for="key_file">Приватный ключ (PEM)</label>
                    <input type="file" id="key_file" name="key_file" accept=".pem,.key" required>
                    <div class="field-help">Ключ без пароля. Файлы сохраняются в <code class="inline">storage/certs/<?= escape($siteName) ?></code> и подключаются в vhost Apache.</div>
                </div>
                <button type="submit" name="save_ssl" class="btn btn-primary">Сохранить и применить</button>
            </form>
            <p class="small muted mt-2">
                Сертификат должен быть выпущен для <code class="inline"><?= escape(site_domain($siteName)) ?></code>
                (SAN). Он применится к основному и дополнительным доменам сайта. Глобальный путь:
                <code class="inline"><?= $globalSslReady ? escape($globalCertPath) : 'не найден' ?></code>.
            </p>
        </section>
    </div>
</div>

<!-- ============================= DATABASE ============================= -->
<div id="tab-database" class="tab-content <?= $tab === 'database' ? 'active' : '' ?>">
    <div class="two-col">
        <section class="card">
            <h3>Параметры подключения</h3>
            <?php if ($dbInfo): ?>
                <div class="info-list">
                    <div class="info-row"><span>База данных</span><span class="mono"><?= escape($dbInfo['name']) ?></span></div>
                    <div class="info-row"><span>Пользователь</span><span class="mono"><?= escape($dbInfo['user']) ?></span></div>
                    <div class="info-row">
                        <span>Пароль</span>
                        <span class="mono" style="display:flex;gap:6px;align-items:center;">
                            <span id="dbPassword" data-secret="<?= escape($dbInfo['pass']) ?>">••••••••••••</span>
                            <button type="button" class="btn-sm btn-ghost" onclick="toggleSecret('dbPassword', this)">показать</button>
                            <button type="button" class="btn-sm btn-ghost" data-copy-secret="<?= escape($dbInfo['pass']) ?>">копировать</button>
                        </span>
                    </div>
                    <div class="info-row"><span>Хост</span><span class="mono"><?= escape((string) panel_config('db.host')) ?></span></div>
                </div>
                <div class="message info mt-2"><span class="message-mark">i</span><span>Пароль хранится в зашифрованном виде. Не публикуйте <code class="inline">db_config.php</code>.</span></div>
            <?php else: ?>
                <div class="empty-state" style="padding:30px 16px;">
                    <p>Для сайта не создана база данных.</p>
                    <p class="small muted">Включите <code class="inline">database.create_enabled</code> и создайте новый сайт с галочкой «Создать базу данных».</p>
                </div>
            <?php endif; ?>
        </section>

        <section class="card">
            <h3>Управление</h3>
            <div class="info-list">
                <div class="info-row"><span>phpMyAdmin</span><a href="https://<?= escape((string) panel_config('domains.pma')) ?>" target="_blank" rel="noopener">Открыть ↗</a></div>
                <div class="info-row"><span>Движок</span><span>MySQL / MariaDB</span></div>
                <div class="info-row"><span>Кодировка</span><span class="mono">utf8mb4_unicode_ci</span></div>
                <div class="info-row"><span>Удаление БД</span><span>только вручную или через CLI</span></div>
            </div>
        </section>
    </div>
</div>

<script>
    function toggleSecret(id, button) {
        const el = document.getElementById(id);
        if (!el) return;
        const hidden = el.textContent.includes('•');
        el.textContent = hidden ? el.dataset.secret : '••••••••••••';
        if (button) button.textContent = hidden ? 'скрыть' : 'показать';
    }

    document.querySelectorAll('[data-copy-secret]').forEach((button) => {
        button.addEventListener('click', () => copyToClipboard(button.dataset.copySecret));
    });

    <?php if ($tab !== 'overview'): ?>
    // Вкладка уже активна сервером; синхронизируем кнопку.
    document.querySelectorAll('.tab-btn').forEach((btn) => {
        btn.classList.toggle('active', btn.dataset.tab === <?= json_encode($tab) ?>);
    });
    <?php endif; ?>

    // Загрузка файлов и папок: мультивыбор + drag&drop.
    (function () {
        const form = document.getElementById('uploadForm');
        const dropzone = document.getElementById('uploadDropzone');
        if (!form || !dropzone) return;

        const filesInput = document.getElementById('uploadFiles');
        const folderInput = document.getElementById('uploadFolder');
        const selection = document.getElementById('uploadSelection');
        const status = document.getElementById('uploadStatus');
        const csrfInput = form.querySelector('input[name="csrf_token"]');
        const pathInput = form.querySelector('input[name="path"]');
        const csrf = csrfInput ? csrfInput.value : '';
        const path = pathInput ? pathInput.value : '';
        let uploading = false;

        function setStatus(text) {
            if (status) status.textContent = text || '';
        }

        function describeSelection() {
            const parts = [];
            if (filesInput && filesInput.files.length) parts.push('файлов: ' + filesInput.files.length);
            if (folderInput && folderInput.files.length) parts.push('в папке файлов: ' + folderInput.files.length);
            if (selection) selection.textContent = parts.join(' · ');
        }

        if (filesInput) filesInput.addEventListener('change', describeSelection);
        if (folderInput) folderInput.addEventListener('change', describeSelection);

        function collectFormFiles() {
            const out = [];
            if (filesInput) {
                for (const file of filesInput.files) {
                    out.push({ file: file, path: file.webkitRelativePath || file.name });
                }
            }
            if (folderInput) {
                for (const file of folderInput.files) {
                    out.push({ file: file, path: file.webkitRelativePath || file.name });
                }
            }
            return out;
        }

        function fileFromEntry(entry) {
            if (entry._file) return Promise.resolve(entry._file);
            return new Promise((resolve, reject) => entry.file(resolve, reject));
        }

        function readAllEntries(reader) {
            return new Promise((resolve, reject) => {
                const all = [];
                const step = () => reader.readEntries((batch) => {
                    if (!batch.length) { resolve(all); return; }
                    all.push(...batch);
                    step();
                }, reject);
                step();
            });
        }

        async function collectEntries(entries, prefix) {
            prefix = prefix || '';
            const out = [];
            for (const entry of entries) {
                if (entry.isFile) {
                    try {
                        const file = await fileFromEntry(entry);
                        out.push({ file: file, path: prefix + entry.name });
                    } catch (e) { /* пропускаем нечитаемый файл */ }
                } else if (entry.isDirectory) {
                    try {
                        const children = await readAllEntries(entry.createReader());
                        out.push(...await collectEntries(children, prefix + entry.name + '/'));
                    } catch (e) { /* пропускаем нечитаемую папку */ }
                }
            }
            return out;
        }

        async function uploadItems(items) {
            if (uploading || !items.length) return;
            uploading = true;
            const total = items.length;
            let done = 0;
            let uploaded = 0;
            let errors = [];
            try {
                for (let i = 0; i < total; i += 8) {
                    const batch = items.slice(i, i + 8);
                    const fd = new FormData();
                    fd.append('csrf_token', csrf);
                    fd.append('path', path);
                    fd.append('upload_file', '1');
                    fd.append('ajax', '1');
                    for (const item of batch) {
                        fd.append('upload[]', item.file, item.file.name);
                        fd.append('relative_paths[]', item.path);
                    }
                    setStatus('Загрузка… ' + done + ' / ' + total);
                    let data = null;
                    try {
                        const res = await fetch(form.action, {
                            method: 'POST',
                            body: fd,
                            headers: { 'X-Requested-With': 'XMLHttpRequest' },
                        });
                        data = await res.json();
                    } catch (e) {
                        errors.push('ошибка сети');
                    }
                    if (data) {
                        if (Array.isArray(data.uploaded)) uploaded += data.uploaded.length;
                        if (Array.isArray(data.errors)) errors = errors.concat(data.errors);
                        if (data.ok === false && data.message && (!Array.isArray(data.errors) || !data.errors.length)) {
                            errors.push(data.message);
                        }
                    }
                    done += batch.length;
                    setStatus('Загрузка… ' + done + ' / ' + total);
                }
                if (errors.length) {
                    setStatus('Загружено: ' + uploaded + ', ошибок: ' + errors.length + '. ' + errors.slice(0, 3).join('; '));
                    if (typeof showToast === 'function') showToast('Ошибки загрузки: ' + errors.slice(0, 2).join('; '), 'error');
                } else {
                    setStatus('Загружено файлов: ' + uploaded);
                }
            } finally {
                uploading = false;
                setTimeout(() => window.location.reload(), errors.length ? 2500 : 400);
            }
        }

        form.addEventListener('submit', (event) => {
            const items = collectFormFiles();
            if (!items.length) return;
            event.preventDefault();
            uploadItems(items);
        });

        ['dragenter', 'dragover'].forEach((name) => dropzone.addEventListener(name, (event) => {
            event.preventDefault();
            event.stopPropagation();
            dropzone.classList.add('drag-active');
        }));

        ['dragleave', 'dragend'].forEach((name) => dropzone.addEventListener(name, (event) => {
            event.preventDefault();
            event.stopPropagation();
            if (name === 'dragleave' && event.relatedTarget && dropzone.contains(event.relatedTarget)) return;
            dropzone.classList.remove('drag-active');
        }));

        dropzone.addEventListener('drop', (event) => {
            event.preventDefault();
            event.stopPropagation();
            dropzone.classList.remove('drag-active');
            const dt = event.dataTransfer;
            if (!dt) return;

            const roots = [];
            const items = dt.items;
            if (items && items.length && typeof items[0].webkitGetAsEntry === 'function') {
                for (const item of items) {
                    const entry = item.webkitGetAsEntry ? item.webkitGetAsEntry() : null;
                    if (entry) {
                        roots.push(entry);
                    } else if (item.kind === 'file') {
                        const f = item.getAsFile();
                        if (f) roots.push({ isFile: true, name: f.name, _file: f });
                    }
                }
            }

            if (!roots.length && dt.files && dt.files.length) {
                const list = [];
                for (const f of dt.files) list.push({ file: f, path: f.name });
                uploadItems(list);
                return;
            }
            if (!roots.length) return;

            setStatus('Чтение файлов…');
            collectEntries(roots).then((list) => {
                if (!list.length) {
                    setStatus('Файлы не найдены');
                    return;
                }
                uploadItems(list);
            }).catch(() => setStatus('Не удалось прочитать перетащенные файлы'));
        });

        // Не даём браузеру открыть файл, если его бросили мимо зоны загрузки.
        ['dragover', 'drop'].forEach((name) => document.addEventListener(name, (event) => {
            if (dropzone.contains(event.target)) return;
            event.preventDefault();
        }));
    })();
</script>

<?php require __DIR__ . '/partials/footer.php'; ?>
