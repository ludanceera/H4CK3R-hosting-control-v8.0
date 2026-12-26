<?php
/** @var array $sites */
/** @var array $user */
$compact = $compact ?? false;
$showOwner = ($user['role'] ?? '') === 'admin';
?>
<?php if (!$sites): ?>
    <div class="empty-state">
        <div class="empty-icon">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6"><circle cx="12" cy="12" r="9"/><path d="M3 12h18M12 3a15 15 0 0 1 0 18M12 3a15 15 0 0 0 0 18"/></svg>
        </div>
        <h4>Сайтов пока нет</h4>
        <p>Создайте первый сайт — панель подготовит каталог, шаблон и виртуальный хост.</p>
        <a class="btn btn-primary" href="index.php?tab=create">Создать сайт</a>
    </div>
<?php else: ?>
    <div class="table-wrapper">
        <table>
            <thead>
            <tr>
                <th>Сайт</th>
                <?php if ($showOwner): ?><th>Владелец</th><?php endif; ?>
                <th>База</th>
                <th>Размер</th>
                <th>Создан</th>
                <th></th>
            </tr>
            </thead>
            <tbody id="sitesTableBody">
            <?php foreach ($sites as $site): ?>
                <?php
                $siteName = (string) $site['site_name'];
                $status = (string) ($site['status'] ?? 'active');
                $hasDb = !empty($site['database_name']);
                ?>
                <tr data-site-name="<?= escape($siteName) ?>">
                    <td>
                        <div class="table-site">
                            <span class="site-dot <?= $status === 'pending' ? 'pending' : '' ?>"></span>
                            <div>
                                <strong><?= escape($siteName) ?></strong>
                                <small><?= escape(site_domain($siteName)) ?></small>
                            </div>
                        </div>
                    </td>
                    <?php if ($showOwner): ?>
                        <td><?= escape($site['owner_name'] ?? '—') ?></td>
                    <?php endif; ?>
                    <td>
                        <?php if ($hasDb): ?>
                            <span class="badge badge-active">SQL</span>
                        <?php else: ?>
                            <span class="badge">—</span>
                        <?php endif; ?>
                    </td>
                    <td class="mono"><?= escape(formatSize((int) ($site['disk_usage'] ?? 0))) ?></td>
                    <td class="mono muted"><?= escape(formatDateTime($site['created_at'] ?? null, 'd.m.Y')) ?></td>
                    <td>
                        <div class="table-actions">
                            <a class="btn-sm btn-ghost" href="<?= escape(site_url($siteName)) ?>" target="_blank" rel="noopener">Открыть</a>
                            <a class="btn-sm btn-ghost" href="site_settings.php?site=<?= urlencode($siteName) ?>">Настройки</a>
                            <form method="post" action="index.php?tab=sites" class="inline-form" onsubmit="return confirm('Удалить сайт <?= escape($siteName) ?>? Файлы будут перемещены в резервную копию.');">
                                <?= csrf_field() ?>
                                <input type="hidden" name="site_name" value="<?= escape($siteName) ?>">
                                <button type="submit" name="delete_site" class="btn-sm btn-danger">Удалить</button>
                            </form>
                        </div>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
<?php endif; ?>
