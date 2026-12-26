<?php

declare(strict_types=1);

/**
 * Общие helper-функции панели.
 */

if (!function_exists('escape')) {
    function escape(mixed $value): string
    {
        return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}

if (!function_exists('formatSize')) {
    function formatSize(int|float $bytes): string
    {
        $bytes = max(0, (float) $bytes);
        if ($bytes >= 1073741824) {
            return round($bytes / 1073741824, 2) . ' GB';
        }
        if ($bytes >= 1048576) {
            return round($bytes / 1048576, 2) . ' MB';
        }
        if ($bytes >= 1024) {
            return round($bytes / 1024, 2) . ' KB';
        }
        return (int) $bytes . ' B';
    }
}

if (!function_exists('formatDateTime')) {
    function formatDateTime(?string $value, string $format = 'd.m.Y H:i'): string
    {
        if (!$value) {
            return '—';
        }
        $ts = strtotime($value);
        return $ts ? date($format, $ts) : '—';
    }
}

if (!function_exists('panel_base_path')) {
    function panel_base_path(): string
    {
        $configured = trim((string) panel_config('app.base_path', ''));
        if ($configured !== '') {
            $configured = '/' . trim($configured, '/');
            return $configured === '/' ? '' : $configured;
        }

        $script = str_replace('\\', '/', (string) ($_SERVER['SCRIPT_NAME'] ?? '/index.php'));
        foreach (['/frontend/admin/', '/frontend/mainsite/'] as $marker) {
            $pos = strpos($script, $marker);
            if ($pos !== false) {
                return rtrim(substr($script, 0, $pos), '/');
            }
        }
        if ($script === '/index.php' || $script === 'index.php') {
            return '';
        }
        return rtrim(str_replace('/index.php', '', $script), '/');
    }
}

if (!function_exists('panel_url')) {
    function panel_url(string $path = ''): string
    {
        $base = panel_base_path();
        return ($base === '' ? '' : $base) . '/' . ltrim($path, '/');
    }
}

if (!function_exists('admin_url')) {
    function admin_url(string $path = ''): string
    {
        return panel_url('frontend/admin/' . ltrim($path, '/'));
    }
}

if (!function_exists('asset_url')) {
    function asset_url(string $path): string
    {
        $url = admin_url('assets/' . ltrim($path, '/'));
        $version = trim((string) panel_config('app.version', ''));
        return $version === '' ? $url : $url . '?v=' . rawurlencode($version);
    }
}

if (!function_exists('panel_admin_domain')) {
    function panel_admin_domain(): string
    {
        return strtolower(trim((string) panel_config('domains.admin', ''), '.'));
    }
}

if (!function_exists('panel_zone_domain')) {
    /**
     * Зона автоматических поддоменов сайтов (site.<zone>).
     * По умолчанию выводится из домена админки: admin.example.com -> example.com.
     */
    function panel_zone_domain(): string
    {
        $zone = strtolower(trim((string) panel_config('domains.zone', ''), '.'));
        if ($zone !== '') {
            return $zone;
        }

        $admin = panel_admin_domain();
        if ($admin !== '') {
            foreach (['admin.', 'panel.'] as $prefix) {
                if (str_starts_with($admin, $prefix)) {
                    return substr($admin, strlen($prefix));
                }
            }
            return $admin;
        }

        return '';
    }
}

if (!function_exists('site_domain')) {
    function site_domain(string $siteName): string
    {
        $siteName = strtolower($siteName);
        $zone = panel_zone_domain();
        return $zone === '' ? $siteName : $siteName . '.' . $zone;
    }
}

if (!function_exists('site_url')) {
    function site_url(string $siteName): string
    {
        return 'https://' . site_domain($siteName);
    }
}

if (!function_exists('panel_is_admin_host')) {
    function panel_is_admin_host(?string $host = null): bool
    {
        $host = strtolower(trim((string) ($host ?? ($_SERVER['HTTP_HOST'] ?? ''))));
        $host = (string) preg_replace('/:\d+$/', '', $host);
        if ($host === '') {
            return false;
        }

        $candidates = [];
        $admin = panel_admin_domain();
        if ($admin !== '') {
            $candidates[] = $admin;
        }
        $zone = panel_zone_domain();
        if ($zone !== '') {
            $candidates[] = 'admin.' . $zone;
            $candidates[] = 'panel.' . $zone;
        }

        return in_array($host, array_unique($candidates), true);
    }
}

if (!function_exists('panel_is_local_host')) {
    function panel_is_local_host(?string $host = null): bool
    {
        $host = strtolower(trim((string) ($host ?? ($_SERVER['HTTP_HOST'] ?? ''))));
        if (preg_match('/^\[([^\]]+)\](?::\d+)?$/', $host, $m)) {
            $host = $m[1];
        } else {
            $host = (string) preg_replace('/:\d+$/', '', $host);
        }
        return in_array($host, ['localhost', '127.0.0.1', '::1'], true);
    }
}

if (!function_exists('panel_admin_access_allowed')) {
    /**
     * Доступ к PHP-страницам /frontend/admin разрешён только с домена админки
     * (domains.admin / admin.<zone> / panel.<zone>) и с localhost для локальной разработки.
     */
    function panel_admin_access_allowed(?string $host = null): bool
    {
        if (!(bool) panel_config('security.restrict_admin_host', true)) {
            return true;
        }
        if (panel_is_admin_host($host)) {
            return true;
        }
        return panel_is_local_host($host);
    }
}

if (!function_exists('mysql_timezone_offset')) {
    function mysql_timezone_offset(): string
    {
        try {
            $tz = new DateTimeZone((string) panel_config('app.timezone', 'UTC'));
            return (new DateTimeImmutable('now', $tz))->format('P');
        } catch (Throwable) {
            return '+00:00';
        }
    }
}

if (!function_exists('client_ip')) {
    function client_ip(): string
    {
        return filter_var($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0', FILTER_VALIDATE_IP) ?: '0.0.0.0';
    }
}

if (!function_exists('request_is_post')) {
    function request_is_post(): bool
    {
        return strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')) === 'POST';
    }
}

if (!function_exists('redirect')) {
    function redirect(string $url): never
    {
        header('Location: ' . $url);
        exit;
    }
}

if (!function_exists('flash')) {
    function flash(string $type, string $message): void
    {
        $_SESSION['flashes'] ??= [];
        $_SESSION['flashes'][] = ['type' => $type, 'message' => $message];
    }
}

if (!function_exists('flashes')) {
    function flashes(): array
    {
        $items = $_SESSION['flashes'] ?? [];
        unset($_SESSION['flashes']);
        return $items;
    }
}

if (!function_exists('csrf_field')) {
    function csrf_field(): string
    {
        return '<input type="hidden" name="csrf_token" value="' . escape(\Panel\Core\Auth::csrfToken()) . '">';
    }
}

if (!function_exists('csrf_ok')) {
    function csrf_ok(): bool
    {
        return \Panel\Core\Auth::validateCSRF($_POST['csrf_token'] ?? null);
    }
}

if (!function_exists('abort_csrf')) {
    function abort_csrf(): never
    {
        http_response_code(419);
        exit('CSRF token expired. Reload the page and try again.');
    }
}

/* ============================= СИСТЕМА ============================= */

if (!function_exists('getSystemInfo')) {
    function getSystemInfo(): array
    {
        $disk = getDiskUsage();
        return [
            'load' => function_exists('sys_getloadavg') ? (sys_getloadavg()[0] ?? 0) : 0,
            'memory' => [
                'used' => round(memory_get_usage(true) / 1048576, 2),
                'limit' => ini_get('memory_limit') ?: 'N/A',
            ],
            'disk' => [
                'free' => $disk['free'],
                'total' => $disk['total'],
                'percent' => $disk['percent_used'],
            ],
            'php' => PHP_VERSION,
            'os' => PHP_OS_FAMILY,
        ];
    }
}

if (!function_exists('panel_exec_command')) {
    /**
     * Запуск системной команды для аналитики. В Apache shell_exec может быть
     * отключён, поэтому пробуем exec(), затем proc_open(), затем shell_exec().
     */
    function panel_exec_command(string $command): string
    {
        if (function_exists('exec')) {
            $output = [];
            $code = 0;
            @exec($command, $output, $code);
            return implode("\n", $output);
        }
        if (function_exists('proc_open')) {
            $descriptors = [1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
            $pipes = [];
            $proc = @proc_open($command, $descriptors, $pipes);
            if (is_resource($proc)) {
                $stdout = stream_get_contents($pipes[1]);
                $stderr = stream_get_contents($pipes[2]);
                fclose($pipes[1]);
                fclose($pipes[2]);
                proc_close($proc);
                return (string) $stdout . (string) $stderr;
            }
        }
        if (function_exists('shell_exec')) {
            return (string) @shell_exec($command);
        }
        return '';
    }
}

if (!function_exists('getServerLoad')) {
    function getServerLoad(): array
    {
        $load = function_exists('sys_getloadavg') ? @sys_getloadavg() : false;
        if (!is_array($load)) {
            $load = [0, 0, 0];
        }
        $cores = 1;
        $cpuinfo = @file_get_contents('/proc/cpuinfo');
        if (is_string($cpuinfo) && $cpuinfo !== '') {
            $cores = max(1, substr_count($cpuinfo, 'processor'));
        } elseif (PHP_OS_FAMILY === 'Linux') {
            $nproc = (int) trim(panel_exec_command('nproc 2>/dev/null'));
            if ($nproc > 0) {
                $cores = $nproc;
            }
        } elseif (getenv('NUMBER_OF_PROCESSORS') !== false) {
            $cores = max(1, (int) getenv('NUMBER_OF_PROCESSORS'));
        }
        return [
            '1min' => round((float) ($load[0] ?? 0), 2),
            '5min' => round((float) ($load[1] ?? 0), 2),
            '15min' => round((float) ($load[2] ?? 0), 2),
            'cpu_cores' => $cores,
        ];
    }
}

if (!function_exists('getMemoryUsage')) {
    function getMemoryUsage(): array
    {
        $meminfo = @file_get_contents('/proc/meminfo');
        $totalMem = 0;
        $availableMem = 0;
        $freeMem = 0;

        if (is_string($meminfo) && $meminfo !== '') {
            preg_match('/MemTotal:\s+(\d+)/', $meminfo, $total);
            preg_match('/MemAvailable:\s+(\d+)/', $meminfo, $available);
            preg_match('/MemFree:\s+(\d+)/', $meminfo, $free);
            $totalMem = (int) ($total[1] ?? 0);
            $availableMem = (int) ($available[1] ?? 0);
            $freeMem = (int) ($free[1] ?? 0);
            $totalMem *= 1024;
            $availableMem *= 1024;
            $freeMem *= 1024;
        }

        // Fallback: free -b (актуально, если /proc/meminfo недоступен напрямую).
        if ($totalMem <= 0 && PHP_OS_FAMILY === 'Linux') {
            $freeOut = panel_exec_command('free -b 2>/dev/null');
            foreach (preg_split('/\r?\n/', $freeOut) ?: [] as $line) {
                if (preg_match('/^Mem:\s+(\d+)\s+(\d+)\s+(\d+)\s+(\d+)\s+(\d+)\s+(\d+)/', trim($line), $m)) {
                    $totalMem = (int) $m[1];
                    $freeMem = (int) $m[3];
                    $availableMem = (int) $m[6];
                    break;
                }
            }
        }

        if ($totalMem <= 0) {
            return [
                'total' => 0,
                'used' => 0,
                'free' => 0,
                'available' => 0,
                'percent_used' => 0,
                'supported' => false,
            ];
        }

        $usedMem = max(0, $totalMem - $availableMem);
        return [
            'total' => $totalMem,
            'used' => $usedMem,
            'free' => $freeMem,
            'available' => $availableMem,
            'percent_used' => round(($usedMem / $totalMem) * 100, 2),
            'supported' => true,
        ];
    }
}

if (!function_exists('getDiskUsage')) {
    function getDiskUsage(): array
    {
        $path = (string) panel_config('paths.base', PANEL_ROOT);
        $total = @disk_total_space($path) ?: 0;
        $free = @disk_free_space($path) ?: 0;
        $used = max(0, $total - $free);
        return [
            'total' => $total,
            'used' => $used,
            'free' => $free,
            'percent_used' => $total > 0 ? round(($used / $total) * 100, 2) : 0,
        ];
    }
}

if (!function_exists('getNetworkStats')) {
    function getNetworkStats(): array
    {
        $interfaces = [];
        $netDev = @file_get_contents('/proc/net/dev');
        if (!is_string($netDev) || $netDev === '') {
            $netDev = panel_exec_command('cat /proc/net/dev 2>/dev/null');
        }
        if ($netDev === '') {
            return $interfaces;
        }

        foreach (explode("\n", $netDev) as $line) {
            if (preg_match('/^\s*(eth\d+|ens\d+|enp\d+s\d+|wlan\d+|venet\d+|vmbr\d+):\s+(\d+)\s+\d+\s+\d+\s+\d+\s+\d+\s+\d+\s+\d+\s+\d+\s+(\d+)/', $line, $m)) {
                $interfaces[$m[1]] = [
                    'rx_bytes' => (int) $m[2],
                    'tx_bytes' => (int) $m[3],
                ];
            }
        }
        return $interfaces;
    }
}

if (!function_exists('getTopProcesses')) {
    function getTopProcesses(int $limit = 12): array
    {
        if (PHP_OS_FAMILY !== 'Linux') {
            return [];
        }
        $output = panel_exec_command('ps aux --sort=-%cpu 2>/dev/null | head -' . max(1, $limit));
        if (trim($output) === '') {
            return [];
        }

        $processes = [];
        foreach (preg_split('/\r?\n/', trim($output)) ?: [] as $line) {
            $parts = preg_split('/\s+/', trim($line), 11) ?: [];
            if (count($parts) < 11 || $parts[0] === 'USER' || !ctype_digit($parts[1])) {
                continue;
            }
            $processes[] = [
                'user' => $parts[0],
                'pid' => (int) $parts[1],
                'cpu' => (float) $parts[2],
                'mem' => (float) $parts[3],
                'command' => mb_substr(trim($parts[10]), 0, 70),
            ];
        }
        return $processes;
    }
}

if (!function_exists('getSitesStatistics')) {
    function getSitesStatistics(PDO $pdo): array
    {
        $stats = ['total_sites' => 0, 'total_size' => 0, 'sites_by_owner' => []];
        try {
            $stmt = $pdo->query('SELECT COUNT(*) AS c, COALESCE(SUM(disk_usage), 0) AS s FROM user_sites');
            $row = $stmt->fetch() ?: [];
            $stats['total_sites'] = (int) ($row['c'] ?? 0);
            $stats['total_size'] = (int) ($row['s'] ?? 0);
            $stmt = $pdo->query(
                'SELECT u.username, COUNT(us.id) AS site_count
                 FROM users u LEFT JOIN user_sites us ON u.id = us.user_id
                 GROUP BY u.id, u.username ORDER BY site_count DESC, u.username ASC'
            );
            $stats['sites_by_owner'] = $stmt->fetchAll();
        } catch (PDOException $e) {
            // Старая схема без disk_usage — считаем по каталогам.
            try {
                $stmt = $pdo->query('SELECT site_path FROM user_sites');
                foreach ($stmt->fetchAll() as $site) {
                    $stats['total_sites']++;
                    $stats['total_size'] += getDirectorySize((string) $site['site_path']);
                }
            } catch (PDOException) {
                // ignore
            }
        }
        return $stats;
    }
}

if (!function_exists('getDatabaseStats')) {
    function getDatabaseStats(PDO $pdo): array
    {
        $stats = ['total_databases' => 0, 'user_databases' => 0, 'total_size' => 0];
        try {
            $databases = $pdo->query('SHOW DATABASES')->fetchAll(PDO::FETCH_COLUMN);
        } catch (PDOException) {
            return $stats;
        }

        $exclude = ['information_schema', 'performance_schema', 'mysql', 'sys', (string) panel_config('db.name', 'panel_auth')];
        $stats['total_databases'] = count($databases);
        foreach ($databases as $db) {
            if (in_array($db, $exclude, true)) {
                continue;
            }
            $stats['user_databases']++;
            try {
                $stmt = $pdo->prepare(
                    'SELECT COALESCE(SUM(data_length + index_length), 0)
                     FROM information_schema.tables WHERE table_schema = ?'
                );
                $stmt->execute([$db]);
                $stats['total_size'] += (int) $stmt->fetchColumn();
            } catch (PDOException) {
                // ignore
            }
        }
        return $stats;
    }
}

if (!function_exists('getApacheStats')) {
    function getApacheStats(): array
    {
        $stats = ['total_requests' => 0, 'active_connections' => 0, 'uptime' => 'N/A', 'version' => 'N/A'];
        if (PHP_OS_FAMILY !== 'Linux') {
            return $stats;
        }
        if (function_exists('apache_get_version')) {
            $stats['version'] = (string) apache_get_version();
        }
        $connections = panel_exec_command("ss -H state established '( sport = :80 or sport = :443 )' 2>/dev/null | wc -l");
        $stats['active_connections'] = (int) trim($connections);
        $log = '/var/log/apache2/access.log';
        if (is_readable($log)) {
            $stats['total_requests'] = (int) trim(panel_exec_command('wc -l < ' . escapeshellarg($log)));
        }
        $stats['uptime'] = trim(panel_exec_command('uptime -p 2>/dev/null')) ?: 'N/A';
        return $stats;
    }
}

if (!function_exists('getPHPMetrics')) {
    function getPHPMetrics(): array
    {
        return [
            'version' => PHP_VERSION,
            'memory_limit' => ini_get('memory_limit') ?: 'N/A',
            'max_execution_time' => ini_get('max_execution_time') ?: 'N/A',
            'upload_max_filesize' => ini_get('upload_max_filesize') ?: 'N/A',
            'post_max_size' => ini_get('post_max_size') ?: 'N/A',
            'loaded_extensions' => count(get_loaded_extensions()),
            'pdo_mysql' => extension_loaded('pdo_mysql'),
            'openssl' => extension_loaded('openssl'),
            'mbstring' => extension_loaded('mbstring'),
        ];
    }
}

/* ============================= ВАЛИДАЦИЯ ============================= */

if (!function_exists('validateSiteName')) {
    function validateSiteName(string $name): bool
    {
        return (bool) preg_match('/^[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?$/', $name);
    }
}

if (!function_exists('validateDomain')) {
    function validateDomain(string $domain): bool
    {
        return strlen($domain) <= 253
            && (bool) preg_match('/^(?=.{1,253}$)(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/', $domain);
    }
}

if (!function_exists('sanitizeUsername')) {
    function sanitizeUsername(string $username): string
    {
        return preg_replace('/[^a-z0-9]/', '', strtolower($username)) ?: '';
    }
}

if (!function_exists('generatePassword')) {
    function generatePassword(int $length = 20): string
    {
        return \Panel\Core\Crypto::randomPassword($length);
    }
}

/* ============================= ФАЙЛЫ ============================= */

if (!function_exists('getDirectorySize')) {
    function getDirectorySize(string $path): int
    {
        if (!is_dir($path)) {
            return 0;
        }
        $size = 0;
        try {
            $files = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS),
                RecursiveIteratorIterator::LEAVES_ONLY
            );
            foreach ($files as $file) {
                if ($file->isFile()) {
                    $size += $file->getSize();
                }
            }
        } catch (UnexpectedValueException) {
            return 0;
        }
        return $size;
    }
}

if (!function_exists('removeDirectory')) {
    function removeDirectory(string $path): bool
    {
        if (!is_dir($path)) {
            return true;
        }
        try {
            $items = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS),
                RecursiveIteratorIterator::CHILD_FIRST
            );
            foreach ($items as $item) {
                if ($item->isDir()) {
                    @rmdir($item->getPathname());
                } else {
                    @unlink($item->getPathname());
                }
            }
        } catch (UnexpectedValueException) {
            return false;
        }
        return @rmdir($path);
    }
}

/**
 * Безопасно склеивает базовый путь и относительный.
 * Возвращает null, если результат выходит за пределы базовой папки.
 */
if (!function_exists('safe_path')) {
    function safe_path(string $base, string $relative = ''): ?string
    {
        $baseReal = realpath($base);
        if ($baseReal === false || !is_dir($baseReal)) {
            return null;
        }

        $relative = str_replace('\\', '/', trim($relative));
        $relative = preg_replace('#/+#', '/', $relative) ?? '';
        $relative = ltrim($relative, '/');

        if ($relative === '' || $relative === '.') {
            return $baseReal;
        }

        $candidate = $baseReal . '/' . $relative;
        $parent = realpath(dirname($candidate));
        if ($parent === false) {
            return null;
        }
        if ($parent !== $baseReal && !str_starts_with($parent . DIRECTORY_SEPARATOR, $baseReal . DIRECTORY_SEPARATOR)) {
            return null;
        }

        return $candidate;
    }
}

/* ============================= МЕНЮ ============================= */

if (!function_exists('getMenuItems')) {
    function getMenuItems(array $user): array
    {
        $svg = static fn (string $body): string => '<svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">' . $body . '</svg>';

        $menu = [
            'dashboard' => [
                'icon' => $svg('<rect x="3" y="3" width="7" height="7" rx="1.5"/><rect x="14" y="3" width="7" height="7" rx="1.5"/><rect x="3" y="14" width="7" height="7" rx="1.5"/><rect x="14" y="14" width="7" height="7" rx="1.5"/>'),
                'label' => 'Dashboard',
                'link' => 'index.php?tab=dashboard',
            ],
            'sites' => [
                'icon' => $svg('<circle cx="12" cy="12" r="9"/><path d="M3 12h18M12 3a15 15 0 0 1 0 18M12 3a15 15 0 0 0 0 18"/>'),
                'label' => 'Sites',
                'link' => 'index.php?tab=sites',
            ],
            'create' => [
                'icon' => $svg('<circle cx="12" cy="12" r="9"/><path d="M12 8v8M8 12h8"/>'),
                'label' => 'Create site',
                'link' => 'index.php?tab=create',
            ],
        ];

        if (($user['role'] ?? '') === 'admin') {
            $menu['users'] = [
                'icon' => $svg('<path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M22 21v-2a4 4 0 0 0-3-3.87M16 3.13a4 4 0 0 1 0 7.75"/>'),
                'label' => 'Users',
                'link' => 'users.php',
            ];
            $menu['analytics'] = [
                'icon' => $svg('<path d="M3 3v18h18"/><path d="m7 14 4-4 3 3 5-6"/>'),
                'label' => 'Analytics',
                'link' => 'server_analytics.php',
            ];
        }

        $menu['logout'] = [
            'icon' => $svg('<path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4"/><path d="m16 17 5-5-5-5M21 12H9"/>'),
            'label' => 'Logout',
            'link' => 'logout.php',
        ];

        return $menu;
    }
}
