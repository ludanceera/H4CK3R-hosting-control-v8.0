<?php
/** @var array $user */
/** @var string $pageTitle */
/** @var string $pageActive */
/** @var string $pageSubtitle */
/** @var string $pageActions */
$pageTitle = $pageTitle ?? 'Dashboard';
$pageActive = $pageActive ?? 'dashboard';
$pageSubtitle = $pageSubtitle ?? '';
$pageActions = $pageActions ?? '';
$menuItems = $menuItems ?? getMenuItems($user);
$appName = (string) panel_config('app.name', 'H4CK3R Panel');
$appVersion = (string) panel_config('app.version', '8.0');
?>
<!DOCTYPE html>
<html lang="ru">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="robots" content="noindex, nofollow">
    <meta name="theme-color" content="#06090c">
    <title><?= escape($pageTitle) ?> // <?= escape($appName) ?></title>
    <link rel="stylesheet" href="<?= escape(asset_url('css/style.css')) ?>">
</head>
<body class="panel-body">
<div class="app-shell">
    <aside class="sidebar" id="sidebar">
        <div class="brand">
            <a href="index.php" class="brand-mark" aria-label="Dashboard">
                <span class="brand-bracket">[</span><span class="brand-glyph">H</span><span class="brand-bracket">]</span>
            </a>
            <div>
                <div class="brand-name">H4CK3R</div>
                <div class="brand-meta">hosting control <span>v<?= escape($appVersion) ?></span></div>
            </div>
        </div>

        <div class="user-card">
            <div class="avatar"><?= escape(strtoupper(mb_substr((string) $user['username'], 0, 1))) ?></div>
            <div class="user-meta">
                <div class="user-name"><?= escape($user['username']) ?></div>
                <div class="user-role"><?= ($user['role'] ?? '') === 'admin' ? 'root access' : 'user access' ?></div>
            </div>
            <span class="status-dot" title="Online"></span>
        </div>

        <nav class="nav" aria-label="Main navigation">
            <div class="nav-label">Workspace</div>
            <?php foreach ($menuItems as $key => $item): ?>
                <?php if ($key === 'logout') continue; ?>
                <a href="<?= escape($item['link']) ?>" class="nav-item <?= $pageActive === $key ? 'active' : '' ?>">
                    <span class="nav-icon"><?= $item['icon'] ?></span>
                    <span><?= escape($item['label']) ?></span>
                </a>
            <?php endforeach; ?>
        </nav>

        <div class="sidebar-footer">
            <div class="server-pill">
                <span class="status-dot"></span>
                <span>PHP <?= escape(PHP_VERSION) ?></span>
            </div>
            <a href="logout.php" class="nav-item logout">
                <span class="nav-icon"><?= $menuItems['logout']['icon'] ?></span>
                <span>Logout</span>
            </a>
        </div>
    </aside>

    <div class="sidebar-backdrop" id="sidebarBackdrop" onclick="toggleMenu()"></div>

    <div class="main-content">
        <header class="topbar">
            <div class="topbar-left">
                <button class="menu-toggle" type="button" onclick="toggleMenu()" aria-label="Открыть меню">
                    <span></span><span></span><span></span>
                </button>
                <div class="breadcrumb">
                    <span>panel</span><span class="sep">/</span><strong><?= escape(strtolower($pageTitle)) ?></strong>
                </div>
            </div>
            <div class="topbar-right">
                <div class="clock" id="liveClock"><?= date('H:i:s') ?></div>
                <div class="user-chip" title="<?= escape($user['username']) ?>">
                    <?= escape(strtoupper(mb_substr((string) $user['username'], 0, 1))) ?>
                </div>
            </div>
        </header>

        <main class="page">
            <div class="page-heading">
                <div>
                    <h1><?= escape($pageTitle) ?></h1>
                    <?php if ($pageSubtitle !== ''): ?>
                        <p><?= $pageSubtitle ?></p>
                    <?php endif; ?>
                </div>
                <?php if ($pageActions !== ''): ?>
                    <div class="page-actions"><?= $pageActions ?></div>
                <?php endif; ?>
            </div>

            <?php foreach (flashes() as $flash): ?>
                <div class="message <?= escape($flash['type']) ?>" data-autohide="6000">
                    <span class="message-mark"><?= $flash['type'] === 'success' ? '✓' : ($flash['type'] === 'error' ? '!' : 'i') ?></span>
                    <span><?= nl2br(escape($flash['message'])) ?></span>
                    <button type="button" class="message-close" onclick="this.parentElement.remove()">×</button>
                </div>
            <?php endforeach; ?>
