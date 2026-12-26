<?php

declare(strict_types=1);

require_once __DIR__ . '/../../backend/bootstrap.php';

use Panel\Core\Auth;
use Panel\Core\Database;

Auth::requireAdmin();
$user = Auth::getUser();
if (!$user) {
    redirect('login.php');
}

$pdo = Database::getInstance()->getConnection();

$serverLoad = getServerLoad();
$memory = getMemoryUsage();
$disk = getDiskUsage();
$network = getNetworkStats();
$processes = getTopProcesses();
$siteStats = getSitesStatistics($pdo);
$dbStats = getDatabaseStats($pdo);
$apacheStats = getApacheStats();
$php = getPHPMetrics();

$cpuPercent = $serverLoad['cpu_cores'] > 0
    ? min(100, round(($serverLoad['1min'] / $serverLoad['cpu_cores']) * 100, 1))
    : 0;

$rx = 0;
$tx = 0;
foreach ($network as $iface) {
    $rx += $iface['rx_bytes'];
    $tx += $iface['tx_bytes'];
}

$refresh = isset($_GET['refresh']) ? max(10, min(300, (int) $_GET['refresh'])) : 30;
$autoRefresh = isset($_GET['auto_refresh']);

$pageTitle = 'Аналитика сервера';
$pageActive = 'analytics';
$pageSubtitle = 'Нагрузка, память, диск, сеть и процессы. Обновление данных — по запросу.';
$pageActions = '<a class="btn btn-ghost" href="server_analytics.php">Обновить</a>'
    . '<a class="btn ' . ($autoRefresh ? 'btn-primary' : 'btn-ghost') . '" href="server_analytics.php?auto_refresh=1&refresh=' . $refresh . '">Авто ' . $refresh . 'с</a>'
    . ($autoRefresh ? '<a class="btn btn-ghost" href="server_analytics.php">Стоп</a>' : '');

if ($autoRefresh) {
    header('Refresh: ' . $refresh . '; url=server_analytics.php?auto_refresh=1&refresh=' . $refresh);
}

require __DIR__ . '/partials/header.php';
?>

<div class="card-grid">
    <article class="stat-card">
        <div class="stat-top"><span>CPU 1 min</span><span class="stat-icon"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8"><rect x="4" y="4" width="16" height="16" rx="3"/><path d="M9 1v3M15 1v3M9 20v3M15 20v3M1 9h3M1 15h3M20 9h3M20 15h3"/></svg></span></div>
        <div class="stat-number"><?= escape((string) $serverLoad['1min']) ?></div>
        <div class="stat-label"><?= escape((string) $cpuPercent) ?>% от <?= (int) $serverLoad['cpu_cores'] ?> ядер</div>
        <div class="progress mt-2"><div class="progress-bar <?= $cpuPercent > 90 ? 'danger' : ($cpuPercent > 70 ? 'warning' : '') ?>" style="width:<?= $cpuPercent ?>%"></div></div>
    </article>

    <article class="stat-card">
        <div class="stat-top"><span>RAM</span><span class="stat-icon"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8"><rect x="3" y="7" width="18" height="10" rx="2"/><path d="M7 7V4M12 7V4M17 7V4M7 17v3M12 17v3M17 17v3"/></svg></span></div>
        <div class="stat-number"><?= $memory['supported'] ? escape((string) $memory['percent_used']) . '%' : 'N/A' ?></div>
        <div class="stat-label"><?= $memory['supported'] ? escape(formatSize($memory['used'])) . ' из ' . escape(formatSize($memory['total'])) : 'нет доступа к /proc/meminfo' ?></div>
        <?php if ($memory['supported']): ?>
            <div class="progress mt-2"><div class="progress-bar <?= $memory['percent_used'] > 90 ? 'danger' : ($memory['percent_used'] > 75 ? 'warning' : '') ?>" style="width:<?= min(100, (float) $memory['percent_used']) ?>%"></div></div>
        <?php endif; ?>
    </article>

    <article class="stat-card">
        <div class="stat-top"><span>Disk</span><span class="stat-icon"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8"><ellipse cx="12" cy="5" rx="8" ry="3"/><path d="M4 5v14c0 1.7 3.6 3 8 3s8-1.3 8-3V5"/><path d="M4 12c0 1.7 3.6 3 8 3s8-1.3 8-3"/></svg></span></div>
        <div class="stat-number"><?= escape((string) $disk['percent_used']) ?>%</div>
        <div class="stat-label"><?= escape(formatSize($disk['used'])) ?> из <?= escape(formatSize($disk['total'])) ?></div>
        <div class="progress mt-2"><div class="progress-bar <?= $disk['percent_used'] > 90 ? 'danger' : ($disk['percent_used'] > 75 ? 'warning' : '') ?>" style="width:<?= min(100, (float) $disk['percent_used']) ?>%"></div></div>
    </article>

    <article class="stat-card">
        <div class="stat-top"><span>Network</span><span class="stat-icon"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8"><path d="M5 12h14M12 5l7 7-7 7"/></svg></span></div>
        <div class="stat-number"><?= escape(formatSize($rx + $tx)) ?></div>
        <div class="stat-label">↓ <?= escape(formatSize($rx)) ?> · ↑ <?= escape(formatSize($tx)) ?></div>
        <div class="stat-foot"><?= count($network) ?> интерфейсов</div>
    </article>
</div>

<div class="two-col">
    <section class="card">
        <h3>Load average</h3>
        <div class="load-meter"><strong><?= escape((string) $serverLoad['1min']) ?></strong><span>1 min</span></div>
        <div class="progress"><div class="progress-bar <?= $cpuPercent > 70 ? 'warning' : '' ?>" style="width:<?= min(100, $cpuPercent) ?>%"></div></div>
        <div class="info-list mt-2">
            <div class="info-row"><span>5 минут</span><span class="mono"><?= escape((string) $serverLoad['5min']) ?></span></div>
            <div class="info-row"><span>15 минут</span><span class="mono"><?= escape((string) $serverLoad['15min']) ?></span></div>
            <div class="info-row"><span>Ядер CPU</span><span class="mono"><?= (int) $serverLoad['cpu_cores'] ?></span></div>
        </div>
    </section>

    <section class="card">
        <h3>Apache / PHP</h3>
        <div class="info-list">
            <div class="info-row"><span>Apache</span><span class="mono"><?= escape((string) ($apacheStats['version'] ?? 'N/A')) ?></span></div>
            <div class="info-row"><span>Соединений</span><span class="mono"><?= (int) $apacheStats['active_connections'] ?></span></div>
            <div class="info-row"><span>Запросов в access.log</span><span class="mono"><?= number_format((int) $apacheStats['total_requests'], 0, '.', ' ') ?></span></div>
            <div class="info-row"><span>Uptime</span><span><?= escape((string) $apacheStats['uptime']) ?></span></div>
            <div class="info-row"><span>PHP</span><span class="mono"><?= escape($php['version']) ?></span></div>
            <div class="info-row"><span>PDO MySQL</span><span class="badge <?= $php['pdo_mysql'] ? 'badge-active' : 'badge-danger' ?>"><?= $php['pdo_mysql'] ? 'ok' : 'missing' ?></span></div>
        </div>
    </section>
</div>

<div class="two-col">
    <section class="card">
        <h3>Сайты и базы</h3>
        <div class="info-list">
            <div class="info-row"><span>Сайтов в панели</span><span class="mono"><?= (int) $siteStats['total_sites'] ?></span></div>
            <div class="info-row"><span>Занято сайтами</span><span class="mono"><?= escape(formatSize((int) $siteStats['total_size'])) ?></span></div>
            <div class="info-row"><span>Пользовательских БД</span><span class="mono"><?= (int) $dbStats['user_databases'] ?></span></div>
            <div class="info-row"><span>Размер БД</span><span class="mono"><?= escape(formatSize((int) $dbStats['total_size'])) ?></span></div>
        </div>
        <div class="divider"></div>
        <?php if (!empty($siteStats['sites_by_owner'])): ?>
            <?php foreach ($siteStats['sites_by_owner'] as $owner): ?>
                <div class="metric">
                    <span class="metric-label"><?= escape($owner['username']) ?></span>
                    <span class="metric-value"><?= (int) $owner['site_count'] ?> сайтов</span>
                </div>
            <?php endforeach; ?>
        <?php else: ?>
            <div class="muted small">Нет данных по владельцам.</div>
        <?php endif; ?>
    </section>

    <section class="card">
        <h3>PHP настройки</h3>
        <div class="info-list">
            <div class="info-row"><span>memory_limit</span><span class="mono"><?= escape((string) $php['memory_limit']) ?></span></div>
            <div class="info-row"><span>max_execution_time</span><span class="mono"><?= escape((string) $php['max_execution_time']) ?> s</span></div>
            <div class="info-row"><span>upload_max_filesize</span><span class="mono"><?= escape((string) $php['upload_max_filesize']) ?></span></div>
            <div class="info-row"><span>post_max_size</span><span class="mono"><?= escape((string) $php['post_max_size']) ?></span></div>
            <div class="info-row"><span>Расширений</span><span class="mono"><?= (int) $php['loaded_extensions'] ?></span></div>
            <div class="info-row"><span>OpenSSL / mbstring</span><span class="badge <?= ($php['openssl'] && $php['mbstring']) ? 'badge-active' : 'badge-danger' ?>"><?= ($php['openssl'] && $php['mbstring']) ? 'ok' : 'check' ?></span></div>
        </div>
    </section>
</div>

<section class="card">
    <div class="card-head">
        <h3>Топ процессов</h3>
        <span class="badge"><?= count($processes) ?> записей</span>
    </div>
    <?php if ($processes): ?>
        <div class="table-wrapper">
            <table>
                <thead><tr><th>PID</th><th>Пользователь</th><th>CPU</th><th>RAM</th><th>Команда</th></tr></thead>
                <tbody>
                <?php foreach ($processes as $process): ?>
                    <tr>
                        <td class="mono"><?= (int) $process['pid'] ?></td>
                        <td><?= escape($process['user']) ?></td>
                        <td class="mono"><?= escape((string) $process['cpu']) ?>%</td>
                        <td class="mono"><?= escape((string) $process['mem']) ?>%</td>
                        <td class="mono small"><?= escape($process['command']) ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php else: ?>
        <div class="muted small">Список процессов недоступен (не Linux или shell_exec отключён).</div>
    <?php endif; ?>
</section>

<?php require __DIR__ . '/partials/footer.php'; ?>
