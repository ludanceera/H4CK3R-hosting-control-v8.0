<?php

declare(strict_types=1);

require_once __DIR__ . '/../../backend/bootstrap.php';

use Panel\Core\Auth;
use Panel\Core\Database;
use Panel\Core\Logger;
use Panel\Core\SiteManager;

Auth::requireLogin();
$user = Auth::getUser();
if (!$user) {
    Auth::logout();
    redirect('login.php');
}
if ((int) ($user['is_blocked'] ?? 0) === 1) {
    http_response_code(403);
    exit('Аккаунт заблокирован. Обратитесь к администратору.');
}

$config = panel_config();
$pdo = Database::getInstance()->getConnection();
$siteManager = new SiteManager();
$zoneDomain = panel_zone_domain();
$pmaDomain = (string) panel_config('domains.pma');
$maxSites = max(1, (int) ($user['max_sites'] ?? 5));

$allowedTabs = ['dashboard', 'sites', 'create'];
$activeTab = in_array($_GET['tab'] ?? '', $allowedTabs, true) ? (string) $_GET['tab'] : 'dashboard';

if (request_is_post()) {
    if (!csrf_ok()) {
        Logger::security('CSRF validation failed on dashboard');
        flash('error', 'Сессия истекла. Обновите страницу и повторите действие.');
        redirect('index.php?tab=' . $activeTab);
    }

    if (isset($_POST['create_site'])) {
        $siteName = strtolower(trim((string) ($_POST['site_name'] ?? '')));
        $createDb = isset($_POST['create_db']);
        $result = $siteManager->createSite($siteName, (int) $user['id'], $createDb);

        if ($result['success']) {
            $message = 'Сайт создан: ' . $result['site']['url'];
            if (!empty($result['site']['db']['name'])) {
                $message .= "\nБаза данных: " . $result['site']['db']['name'];
            }
            foreach ($result['warnings'] ?? [] as $warning) {
                flash('warning', $warning);
            }
            flash('success', $message);
            redirect('index.php?tab=sites');
        }

        flash('error', $result['message']);
        redirect('index.php?tab=create');
    }

    if (isset($_POST['delete_site'])) {
        $siteName = strtolower(trim((string) ($_POST['site_name'] ?? '')));
        $result = $siteManager->deleteSite(
            $siteName,
            (int) $user['id'],
            ($user['role'] ?? '') === 'admin',
            false
        );

        if ($result['success']) {
            flash('success', $result['message']);
            foreach ($result['warnings'] ?? [] as $warning) {
                flash('warning', $warning);
            }
        } else {
            flash('error', $result['message']);
        }
        redirect('index.php?tab=sites');
    }
}

$sites = $siteManager->getUserSites((int) $user['id'], (string) $user['role']);

$countStmt = $pdo->prepare('SELECT COUNT(*) FROM user_sites WHERE user_id = ?');
$countStmt->execute([$user['id']]);
$mySitesCount = (int) $countStmt->fetchColumn();
$remainingSlots = max(0, $maxSites - $mySitesCount);

$totalDisk = 0;
$dbCount = 0;
$activeCount = 0;
foreach ($sites as $site) {
    $totalDisk += (int) ($site['disk_usage'] ?? 0);
    if (!empty($site['database_name'])) {
        $dbCount++;
    }
    if (($site['status'] ?? 'active') === 'active') {
        $activeCount++;
    }
}

$sysInfo = getSystemInfo();
$serverLoad = getServerLoad();
$memory = getMemoryUsage();
$disk = getDiskUsage();

$activity = [];
$logFile = rtrim((string) panel_config('paths.logs'), '/\\') . '/panel.log';
if (is_readable($logFile)) {
    $lines = @file($logFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [];
    $activity = array_slice(array_reverse($lines), 0, 6);
}

$pageTitle = match ($activeTab) {
    'sites' => 'Мои сайты',
    'create' => 'Новый сайт',
    default => 'Dashboard',
};
$pageActive = $activeTab;
$pageSubtitle = match ($activeTab) {
    'sites' => 'Все сайты, которые доступны вашей учётной записи. Настройки, файлы и базы — в одном месте.',
    'create' => 'Панель создаст каталог, стартовую страницу, .htaccess и при необходимости базу данных.',
    default => 'Обзор инфраструктуры, быстрые действия и состояние сервера.',
};
$pageActions = match ($activeTab) {
    'create' => '<a class="btn btn-ghost" href="index.php?tab=sites">← К списку сайтов</a>',
    default => '<a class="btn btn-primary" href="index.php?tab=create">+ Создать сайт</a>',
};

require __DIR__ . '/partials/header.php';
?>

<?php if ($activeTab === 'dashboard'): ?>
    <div class="card-grid">
        <article class="stat-card">
            <div class="stat-top">
                <span><?= ($user['role'] ?? '') === 'admin' ? 'All sites' : 'Your sites' ?></span>
                <span class="stat-icon"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8"><circle cx="12" cy="12" r="9"/><path d="M3 12h18"/></svg></span>
            </div>
            <div class="stat-number"><?= count($sites) ?></div>
            <div class="stat-label"><?= $activeCount ?> активно · <?= max(0, count($sites) - $activeCount) ?> в ожидании</div>
            <div class="stat-foot"><strong><?= $remainingSlots ?></strong> свободных слотов</div>
        </article>

        <article class="stat-card">
            <div class="stat-top">
                <span>Disk used</span>
                <span class="stat-icon"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8"><ellipse cx="12" cy="5" rx="8" ry="3"/><path d="M4 5v14c0 1.7 3.6 3 8 3s8-1.3 8-3V5"/><path d="M4 12c0 1.7 3.6 3 8 3s8-1.3 8-3"/></svg></span>
            </div>
            <div class="stat-number"><?= escape(formatSize($totalDisk)) ?></div>
            <div class="stat-label">Суммарный размер сайтов</div>
            <div class="stat-foot"><?= $dbCount ?> баз данных подключено</div>
        </article>

        <article class="stat-card">
            <div class="stat-top">
                <span>Server load</span>
                <span class="stat-icon"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8"><path d="M3 12h4l2-7 4 14 2-7h6"/></svg></span>
            </div>
            <div class="stat-number"><?= escape((string) $serverLoad['1min']) ?></div>
            <div class="stat-label">Load average (1 min)</div>
            <div class="stat-foot"><?= (int) $serverLoad['cpu_cores'] ?> CPU cores · <?= escape((string) $sysInfo['os']) ?></div>
        </article>

        <article class="stat-card">
            <div class="stat-top">
                <span>Free slots</span>
                <span class="stat-icon"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8"><path d="M12 3v18M3 12h18"/></svg></span>
            </div>
            <div class="stat-number"><?= $remainingSlots ?></div>
            <div class="stat-label">Можно создать ещё</div>
            <div class="stat-foot">Лимит аккаунта: <strong><?= $maxSites ?></strong></div>
        </article>
    </div>

    <div class="dashboard-grid">
        <div>
            <section class="card">
                <div class="card-head">
                    <h3>Последние сайты</h3>
                    <a class="btn-sm btn-ghost" href="index.php?tab=sites">Все сайты →</a>
                </div>
                <?php
                $recentSites = array_slice($sites, 0, 5);
                $compact = true;
                require __DIR__ . '/partials/sites-table.php';
                ?>
            </section>

            <section class="card">
                <div class="card-head">
                    <h3>Быстрый доступ</h3>
                </div>
                <div class="quick-links">
                    <a class="quick-link" href="index.php?tab=create">
                        <span class="ql-icon"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8"><circle cx="12" cy="12" r="9"/><path d="M12 8v8M8 12h8"/></svg></span>
                        <span class="ql-content"><span class="ql-title">Новый сайт</span><span class="ql-desc">Каталог + vhost + БД</span></span>
                        <span class="ql-arrow">→</span>
                    </a>
                    <a class="quick-link" href="https://<?= escape($pmaDomain) ?>" target="_blank" rel="noopener">
                        <span class="ql-icon"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8"><ellipse cx="12" cy="5" rx="8" ry="3"/><path d="M4 5v14c0 1.7 3.6 3 8 3s8-1.3 8-3V5"/></svg></span>
                        <span class="ql-content"><span class="ql-title">phpMyAdmin</span><span class="ql-desc"><?= escape($pmaDomain) ?></span></span>
                        <span class="ql-arrow">→</span>
                    </a>
                    <?php if (($user['role'] ?? '') === 'admin'): ?>
                        <a class="quick-link" href="users.php">
                            <span class="ql-icon"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8"><path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/></svg></span>
                            <span class="ql-content"><span class="ql-title">Пользователи</span><span class="ql-desc">Доступы и лимиты</span></span>
                            <span class="ql-arrow">→</span>
                        </a>
                        <a class="quick-link" href="server_analytics.php">
                            <span class="ql-icon"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8"><path d="M3 3v18h18"/><path d="m7 14 4-4 3 3 5-6"/></svg></span>
                            <span class="ql-content"><span class="ql-title">Аналитика</span><span class="ql-desc">CPU, RAM, диск, процессы</span></span>
                            <span class="ql-arrow">→</span>
                        </a>
                    <?php endif; ?>
                </div>
            </section>
        </div>

        <div>
            <section class="card">
                <div class="card-head">
                    <h3>Здоровье сервера</h3>
                    <span class="badge badge-active">online</span>
                </div>

                <div class="metric">
                    <span class="metric-label">Диск</span>
                    <span class="metric-value"><?= escape(formatSize($disk['used'])) ?> / <?= escape(formatSize($disk['total'])) ?></span>
                </div>
                <div class="progress"><div class="progress-bar <?= $disk['percent_used'] > 90 ? 'danger' : ($disk['percent_used'] > 75 ? 'warning' : '') ?>" style="width: <?= min(100, (float) $disk['percent_used']) ?>%"></div></div>
                <div class="small muted"><?= escape((string) $disk['percent_used']) ?>% использовано</div>

                <div class="divider"></div>

                <div class="metric">
                    <span class="metric-label">Память PHP</span>
                    <span class="metric-value"><?= escape((string) $sysInfo['memory']['used']) ?> MB / <?= escape((string) $sysInfo['memory']['limit']) ?></span>
                </div>
                <?php if (!empty($memory['supported'])): ?>
                    <div class="progress"><div class="progress-bar <?= $memory['percent_used'] > 90 ? 'danger' : ($memory['percent_used'] > 75 ? 'warning' : '') ?>" style="width: <?= min(100, (float) $memory['percent_used']) ?>%"></div></div>
                    <div class="small muted"><?= escape((string) $memory['percent_used']) ?>% RAM использовано</div>
                <?php else: ?>
                    <div class="small muted">Системная память недоступна на этой ОС</div>
                <?php endif; ?>

                <div class="divider"></div>

                <div class="info-list">
                    <div class="info-row"><span>Apache vhosts</span><span><?= panel_config('apache.enabled', false) ? '<span class="badge badge-active">enabled</span>' : '<span class="badge">disabled</span>' ?></span></div>
                    <div class="info-row"><span>Создание БД</span><span><?= panel_config('database.create_enabled', false) ? '<span class="badge badge-active">enabled</span>' : '<span class="badge">disabled</span>' ?></span></div>
                    <div class="info-row"><span>Время сервера</span><span class="mono"><?= date('d.m.Y H:i') ?></span></div>
                    <div class="info-row"><span>Панель</span><span class="mono"><?= escape($config['app']['version'] ?? '8.0') ?></span></div>
                </div>
            </section>

            <section class="card">
                <div class="card-head">
                    <h3>Журнал</h3>
                </div>
                <?php if ($activity): ?>
                    <div class="info-list">
                        <?php foreach ($activity as $line): ?>
                            <div class="info-row">
                                <span class="mono small" style="max-width:100%;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;"><?= escape($line) ?></span>
                            </div>
                        <?php endforeach; ?>
                    </div>
                <?php else: ?>
                    <div class="muted small">Событий пока нет.</div>
                <?php endif; ?>
            </section>
        </div>
    </div>

<?php elseif ($activeTab === 'sites'): ?>
    <section class="card">
        <div class="card-head">
            <h3>Все сайты</h3>
            <input type="search" id="siteSearch" placeholder="Фильтр по имени…" style="max-width:230px;height:35px;" autocomplete="off">
        </div>
        <?php require __DIR__ . '/partials/sites-table.php'; ?>
    </section>

<?php elseif ($activeTab === 'create'): ?>
    <div class="two-col">
        <section class="card">
            <h3>Параметры сайта</h3>
            <?php if ($remainingSlots <= 0): ?>
                <div class="message warning">
                    <span class="message-mark">!</span>
                    <span>Достигнут лимит сайтов (<?= $maxSites ?>). Удалите ненужный сайт или попросите администратора увеличить лимит.</span>
                </div>
            <?php else: ?>
                <form method="post" action="index.php?tab=create" id="createSiteForm">
                    <?= csrf_field() ?>
                    <div class="field">
                        <label for="siteName">Имя сайта</label>
                        <div class="input-group">
                            <input type="text" id="siteName" name="site_name" placeholder="my-project" required minlength="1" maxlength="63" pattern="[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?" autocomplete="off" spellcheck="false">
                            <?php if ($zoneDomain !== ''): ?><span class="suffix">.<?= escape($zoneDomain) ?></span><?php endif; ?>
                        </div>
                        <div class="field-help">Только строчные латинские буквы, цифры и дефис. Имя станет поддоменом<?= $zoneDomain !== '' ? ' (.' . escape($zoneDomain) . ')' : '' ?>.</div>
                    </div>

                    <div class="field">
                        <div class="check-row">
                            <input type="checkbox" id="createDb" name="create_db" <?= panel_config('database.create_enabled', false) ? '' : 'disabled' ?>>
                            <label class="check-text" for="createDb">
                                <strong>Создать базу данных</strong>
                                <small>
                                    <?php if (panel_config('database.create_enabled', false)): ?>
                                        Отдельная MySQL-база и пользователь. Пароль будет сохранён в зашифрованном виде.
                                    <?php else: ?>
                                        Отключено в config.local.php (database.create_enabled).
                                    <?php endif; ?>
                                </small>
                            </label>
                        </div>
                    </div>

                    <div class="divider"></div>

                    <div class="info-list mb-2">
                        <div class="info-row"><span>Домен</span><span class="mono" id="domainPreview"><?= escape($zoneDomain !== '' ? $zoneDomain : '—') ?></span></div>
                        <div class="info-row"><span>Каталог</span><span class="mono">user_sites/<?= escape(sanitizeUsername((string) $user['username'])) ?>/sites/…</span></div>
                        <div class="info-row"><span>Свободных слотов</span><span><?= $remainingSlots ?> из <?= $maxSites ?></span></div>
                    </div>

                    <button type="submit" name="create_site" class="btn btn-primary" <?= $remainingSlots <= 0 ? 'disabled' : '' ?>>
                        Создать сайт
                    </button>
                </form>
            <?php endif; ?>
        </section>

        <aside>
            <section class="card">
                <h3>Что произойдёт</h3>
                <div class="info-list">
                    <div class="info-row"><span>1</span><span>Создастся каталог сайта и стартовая страница.</span></div>
                    <div class="info-row"><span>2</span><span>Будет сгенерирован .htaccess с базовой защитой.</span></div>
                    <div class="info-row"><span>3</span><span>При включённом Apache — виртуальный хост для поддомена.</span></div>
                    <div class="info-row"><span>4</span><span>При включённой опции — отдельная база и MySQL-пользователь.</span></div>
                </div>
                <div class="message info mt-2">
                    <span class="message-mark">i</span>
                    <?php if ($zoneDomain !== ''): ?>
                        <span>Для работы поддомена заранее настройте wildcard DNS <code class="inline">*.<?= escape($zoneDomain) ?></code> и wildcard TLS-сертификат. Свой домен (например, основной) можно привязать в настройках сайта во вкладке «Домены».</span>
                    <?php else: ?>
                        <span>Домен админки не задан в конфиге — поддомены сайтов создаваться не будут. Привяжите домен к сайту во вкладке «Домены».</span>
                    <?php endif; ?>
                </div>
            </section>
        </aside>
    </div>
<?php endif; ?>

<script>
    (function () {
        const input = document.getElementById('siteName');
        const preview = document.getElementById('domainPreview');
        const zone = <?= json_encode($zoneDomain, JSON_UNESCAPED_SLASHES) ?>;
        const suffix = zone ? '.' + zone : '';
        if (input) {
            input.addEventListener('input', () => {
                input.value = input.value.toLowerCase().replace(/[^a-z0-9-]/g, '').replace(/^-+/, '');
                if (preview) preview.textContent = input.value ? (input.value + suffix) : (zone || '—');
            });
        }

        const search = document.getElementById('siteSearch');
        if (search) {
            search.addEventListener('input', () => {
                const q = search.value.trim().toLowerCase();
                document.querySelectorAll('#sitesTableBody tr').forEach((row) => {
                    row.style.display = row.dataset.siteName.includes(q) ? '' : 'none';
                });
            });
        }
    })();
</script>

<?php require __DIR__ . '/partials/footer.php'; ?>
