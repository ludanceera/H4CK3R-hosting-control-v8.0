<?php

declare(strict_types=1);

require_once __DIR__ . '/../../backend/bootstrap.php';

use Panel\Core\Auth;

$error = '';
$username = '';

try {
    // Любой авторизованный пользователь (и admin, и user) работает в одной панели
    // /frontend/admin/index.php; не разлогиниваем его при заходе на корень admin-домена.
    if (Auth::check()) {
        redirect(admin_url('index.php'));
    }
} catch (Throwable $e) {
    $error = 'База данных панели недоступна. Проверьте config.local.php.';
    error_log('Login page auth check failed: ' . $e->getMessage());
}

if (request_is_post()) {
    if (!csrf_ok()) {
        $error = 'Сессия формы истекла. Обновите страницу и попробуйте снова.';
    } else {
        $username = trim((string) ($_POST['username'] ?? ''));
        $password = (string) ($_POST['password'] ?? '');

        try {
            $result = Auth::login($username, $password);
            if ($result['success']) {
                redirect(admin_url('index.php'));
            }

            $error = match ($result['message']) {
                'ACCOUNT_BLOCKED' => 'Аккаунт заблокирован администратором.',
                'ACCOUNT_DISABLED' => 'Аккаунт отключён.',
                'RATE_LIMITED' => 'Слишком много попыток входа. Подождите 15 минут.',
                'DATABASE_ERROR' => 'База данных панели недоступна. Проверьте config.local.php.',
                'EMPTY_FIELDS' => 'Введите логин и пароль.',
                default => 'Неверный логин или пароль.',
            };
        } catch (Throwable $e) {
            $error = 'Не удалось подключиться к базе данных. Проверьте установку и config.local.php.';
        }
    }
}

$appName = (string) panel_config('app.name', 'H4CK3R Panel');
$panelDomain = panel_admin_domain();
?>
<!DOCTYPE html>
<html lang="ru">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="robots" content="noindex, nofollow">
    <meta name="theme-color" content="#06090c">
    <title>Вход // <?= escape($appName) ?></title>
    <link rel="stylesheet" href="<?= escape(asset_url('css/style.css')) ?>">
</head>
<body class="auth-body">
    <main class="auth-card">
        <div class="auth-brand">
            <span class="brand-mark"><span class="brand-bracket">[</span><span class="brand-glyph">H</span><span class="brand-bracket">]</span></span>
            <div>
                <div class="auth-title"><?= escape($appName) ?></div>
                <div class="brand-meta">secure hosting control</div>
            </div>
        </div>

        <p class="auth-sub">Введите данные администратора панели. Сессия защищена HttpOnly-cookie и CSRF-токеном.</p>

        <?php if ($error !== ''): ?>
            <div class="message error">
                <span class="message-mark">!</span>
                <span><?= escape($error) ?></span>
            </div>
        <?php endif; ?>

        <form method="post" action="<?= escape(admin_url('login.php')) ?>" autocomplete="on">
            <?= csrf_field() ?>
            <div class="field">
                <label for="username">Логин</label>
                <input type="text" id="username" name="username" value="<?= escape($username) ?>" placeholder="admin" required autocomplete="username" autofocus>
            </div>
            <div class="field">
                <label for="password">Пароль</label>
                <div class="input-group">
                    <input type="password" id="password" name="password" placeholder="••••••••••••" required autocomplete="current-password">
                    <button type="button" class="btn btn-ghost" style="border-radius:0 9px 9px 0;border-left:0;" onclick="togglePassword('password', this)">показать</button>
                </div>
            </div>
            <button type="submit" class="btn btn-primary">Войти в панель</button>
        </form>

        <div class="auth-meta">
            <span><?= escape($panelDomain) ?></span>
            <span>v<?= escape((string) panel_config('app.version', '8.0')) ?></span>
        </div>
    </main>
    <script src="<?= escape(asset_url('js/main.js')) ?>"></script>
</body>
</html>
