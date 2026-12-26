<?php

declare(strict_types=1);

require_once __DIR__ . '/../../backend/bootstrap.php';

use Panel\Core\Auth;
use Panel\Core\Database;
use Panel\Core\Logger;

Auth::requireAdmin();
$user = Auth::getUser();
if (!$user) {
    redirect('login.php');
}

$pdo = Database::getInstance()->getConnection();

if (request_is_post()) {
    if (!csrf_ok()) {
        flash('error', 'Сессия истекла. Обновите страницу.');
        redirect('users.php');
    }

    if (isset($_POST['create_user'])) {
        $username = strtolower(trim((string) ($_POST['username'] ?? '')));
        $password = (string) ($_POST['password'] ?? '');
        $role = ($_POST['role'] ?? 'user') === 'admin' ? 'admin' : 'user';
        $maxSites = max(1, min(500, (int) ($_POST['max_sites'] ?? 5)));

        if (!preg_match('/^[a-z0-9][a-z0-9._-]{2,31}$/', $username)) {
            flash('error', 'Логин: 3–32 символа, только a-z, 0-9, точка, дефис и подчёркивание.');
            redirect('users.php');
        }
        if ($password === '') {
            $password = generatePassword(20);
        }
        if (mb_strlen($password) < 8) {
            flash('error', 'Пароль должен быть не короче 8 символов.');
            redirect('users.php');
        }

        $check = $pdo->prepare('SELECT id FROM users WHERE username = ? LIMIT 1');
        $check->execute([$username]);
        if ($check->fetch()) {
            flash('error', 'Пользователь с таким логином уже существует.');
            redirect('users.php');
        }

        $stmt = $pdo->prepare(
            'INSERT INTO users (username, password, role, max_sites, is_active, is_blocked, created_at, updated_at)
             VALUES (?, ?, ?, ?, 1, 0, NOW(), NOW())'
        );
        $stmt->execute([
            $username,
            password_hash($password, PASSWORD_BCRYPT, ['cost' => 12]),
            $role,
            $maxSites,
        ]);

        Logger::info("User created: {$username} ({$role}) by {$user['username']}");
        flash('success', "Пользователь {$username} создан.\nПароль (сохраните сейчас): {$password}");
        redirect('users.php');
    }

    if (isset($_POST['update_limit'])) {
        $targetId = (int) ($_POST['user_id'] ?? 0);
        $newLimit = max(1, min(500, (int) ($_POST['max_sites'] ?? 5)));
        if ($targetId > 0) {
            $pdo->prepare('UPDATE users SET max_sites = ?, updated_at = NOW() WHERE id = ?')
                ->execute([$newLimit, $targetId]);
            Logger::info("Site limit for user #{$targetId} set to {$newLimit} by {$user['username']}");
            flash('success', 'Лимит сайтов обновлён.');
        }
        redirect('users.php');
    }

    if (isset($_POST['toggle_block'])) {
        $targetId = (int) ($_POST['user_id'] ?? 0);
        if ($targetId > 0 && $targetId !== (int) $user['id']) {
            $stmt = $pdo->prepare('SELECT is_blocked FROM users WHERE id = ? LIMIT 1');
            $stmt->execute([$targetId]);
            $current = $stmt->fetchColumn();
            if ($current !== false) {
                $newStatus = $current ? 0 : 1;
                $pdo->prepare('UPDATE users SET is_blocked = ?, updated_at = NOW() WHERE id = ?')
                    ->execute([$newStatus, $targetId]);
                if ($newStatus) {
                    $pdo->prepare('DELETE FROM user_sessions WHERE user_id = ?')->execute([$targetId]);
                }
                Logger::info("User #{$targetId} " . ($newStatus ? 'blocked' : 'unblocked') . " by {$user['username']}");
                flash('success', $newStatus ? 'Пользователь заблокирован.' : 'Пользователь разблокирован.');
            }
        }
        redirect('users.php');
    }

    if (isset($_POST['reset_password'])) {
        $targetId = (int) ($_POST['user_id'] ?? 0);
        $newPassword = generatePassword(20);
        $stmt = $pdo->prepare('SELECT username FROM users WHERE id = ? LIMIT 1');
        $stmt->execute([$targetId]);
        $target = $stmt->fetch();
        if ($target) {
            $pdo->prepare('UPDATE users SET password = ?, updated_at = NOW() WHERE id = ?')
                ->execute([password_hash($newPassword, PASSWORD_BCRYPT, ['cost' => 12]), $targetId]);
            $pdo->prepare('DELETE FROM user_sessions WHERE user_id = ?')->execute([$targetId]);
            Logger::info("Password reset for user {$target['username']} by {$user['username']}");
            flash('success', "Пароль для {$target['username']} сброшен.\nНовый пароль (сохраните сейчас): {$newPassword}");
        }
        redirect('users.php');
    }

    if (isset($_POST['delete_user'])) {
        $targetId = (int) ($_POST['user_id'] ?? 0);
        if ($targetId <= 0 || $targetId === (int) $user['id']) {
            flash('error', 'Нельзя удалить самого себя.');
            redirect('users.php');
        }

        $stmt = $pdo->prepare('SELECT username, role FROM users WHERE id = ? LIMIT 1');
        $stmt->execute([$targetId]);
        $target = $stmt->fetch();
        if (!$target) {
            flash('error', 'Пользователь не найден.');
            redirect('users.php');
        }

        if ($target['role'] === 'admin') {
            $adminCount = (int) $pdo->query("SELECT COUNT(*) FROM users WHERE role = 'admin' AND is_active = 1 AND is_blocked = 0")->fetchColumn();
            if ($adminCount <= 1) {
                flash('error', 'Нельзя удалить последнего администратора.');
                redirect('users.php');
            }
        }

        $sitesCount = $pdo->prepare('SELECT COUNT(*) FROM user_sites WHERE user_id = ?');
        $sitesCount->execute([$targetId]);
        if ((int) $sitesCount->fetchColumn() > 0) {
            flash('error', 'У пользователя есть сайты. Сначала удалите или передайте их.');
            redirect('users.php');
        }

        $pdo->prepare('DELETE FROM user_sessions WHERE user_id = ?')->execute([$targetId]);
        $pdo->prepare('DELETE FROM login_attempts WHERE username = ?')->execute([$target['username']]);
        $pdo->prepare('DELETE FROM users WHERE id = ?')->execute([$targetId]);
        Logger::info("User deleted: {$target['username']} by {$user['username']}");
        flash('success', 'Пользователь удалён.');
        redirect('users.php');
    }
}

$usersList = $pdo->query(
    "SELECT u.*, (SELECT COUNT(*) FROM user_sites us WHERE us.user_id = u.id) AS site_count
     FROM users u ORDER BY u.created_at DESC"
)->fetchAll();

$pageTitle = 'Пользователи';
$pageActive = 'users';
$pageSubtitle = 'Учётные записи, роли, лимиты сайтов и блокировка доступа.';
$pageActions = '<span class="badge badge-active">' . count($usersList) . ' аккаунтов</span>';

require __DIR__ . '/partials/header.php';
?>

<div class="two-col">
    <section class="card">
        <h3>Создать пользователя</h3>
        <form method="post" action="users.php">
            <?= csrf_field() ?>
            <div class="form-row">
                <div class="field">
                    <label for="newUsername">Логин</label>
                    <input type="text" id="newUsername" name="username" placeholder="username" required pattern="[a-z0-9][a-z0-9._-]{2,31}" autocomplete="off">
                </div>
                <div class="field">
                    <label for="newPassword">Пароль <span class="muted-2">(пусто = сгенерировать)</span></label>
                    <input type="text" id="newPassword" name="password" placeholder="оставьте пустым" autocomplete="new-password">
                </div>
                <div class="field">
                    <label for="newRole">Роль</label>
                    <select id="newRole" name="role">
                        <option value="user">Пользователь</option>
                        <option value="admin">Администратор</option>
                    </select>
                </div>
                <div class="field" style="max-width:120px;">
                    <label for="newMaxSites">Лимит</label>
                    <input type="number" id="newMaxSites" name="max_sites" value="5" min="1" max="500">
                </div>
                <div class="field" style="flex:0 0 auto;">
                    <button type="submit" name="create_user" class="btn btn-primary">Создать</button>
                </div>
            </div>
        </form>
    </section>

    <section class="card">
        <h3>Правила доступа</h3>
        <div class="info-list">
            <div class="info-row"><span>admin</span><span>Все сайты, пользователи, аналитика, настройки сервера.</span></div>
            <div class="info-row"><span>user</span><span>Только свои сайты и свои файлы/базы.</span></div>
            <div class="info-row"><span>Лимит</span><span>Максимальное число сайтов на аккаунт.</span></div>
            <div class="info-row"><span>Блокировка</span><span>Мгновенно завершает активные сессии пользователя.</span></div>
        </div>
    </section>
</div>

<section class="card">
    <div class="card-head">
        <h3>Список пользователей</h3>
        <input type="search" id="userSearch" placeholder="Поиск по логину…" style="max-width:230px;height:35px;" autocomplete="off">
    </div>

    <div class="table-wrapper">
        <table>
            <thead>
            <tr>
                <th>ID</th>
                <th>Пользователь</th>
                <th>Роль</th>
                <th>Статус</th>
                <th>Сайты</th>
                <th>Лимит</th>
                <th>Последний вход</th>
                <th></th>
            </tr>
            </thead>
            <tbody id="usersTableBody">
            <?php foreach ($usersList as $item): ?>
                <?php $isSelf = (int) $item['id'] === (int) $user['id']; ?>
                <tr data-username="<?= escape(strtolower((string) $item['username'])) ?>">
                    <td class="mono muted">#<?= (int) $item['id'] ?></td>
                    <td>
                        <div class="table-site">
                            <span class="site-dot <?= (int) $item['is_blocked'] === 1 ? 'pending' : '' ?>"></span>
                            <div>
                                <strong><?= escape($item['username']) ?><?= $isSelf ? ' <span class="badge badge-active">you</span>' : '' ?></strong>
                                <small>создан <?= escape(formatDateTime($item['created_at'] ?? null, 'd.m.Y')) ?></small>
                            </div>
                        </div>
                    </td>
                    <td><span class="badge <?= $item['role'] === 'admin' ? 'badge-admin' : 'badge-user' ?>"><?= escape($item['role']) ?></span></td>
                    <td>
                        <?php if ((int) $item['is_blocked'] === 1): ?>
                            <span class="badge badge-danger">blocked</span>
                        <?php elseif ((int) $item['is_active'] === 0): ?>
                            <span class="badge">disabled</span>
                        <?php else: ?>
                            <span class="badge badge-active">active</span>
                        <?php endif; ?>
                    </td>
                    <td class="mono"><?= (int) $item['site_count'] ?></td>
                    <td>
                        <?php if (!$isSelf): ?>
                            <form method="post" action="users.php" class="inline-form">
                                <?= csrf_field() ?>
                                <input type="hidden" name="user_id" value="<?= (int) $item['id'] ?>">
                                <input type="number" name="max_sites" value="<?= (int) ($item['max_sites'] ?? 5) ?>" min="1" max="500">
                                <button type="submit" name="update_limit" class="btn-sm btn-ghost">OK</button>
                            </form>
                        <?php else: ?>
                            <span class="mono"><?= (int) ($item['max_sites'] ?? 5) ?></span>
                        <?php endif; ?>
                    </td>
                    <td class="mono muted"><?= escape(formatDateTime($item['last_login'] ?? null)) ?></td>
                    <td>
                        <?php if (!$isSelf): ?>
                            <div class="table-actions">
                                <form method="post" action="users.php" class="inline-form" onsubmit="return confirm('<?= (int) $item['is_blocked'] === 1 ? 'Разблокировать' : 'Заблокировать' ?> пользователя <?= escape($item['username']) ?>?');">
                                    <?= csrf_field() ?>
                                    <input type="hidden" name="user_id" value="<?= (int) $item['id'] ?>">
                                    <button type="submit" name="toggle_block" class="btn-sm btn-warning"><?= (int) $item['is_blocked'] === 1 ? 'Разблокировать' : 'Блок' ?></button>
                                </form>
                                <button type="button" class="btn-sm btn-ghost" onclick="openResetModal(<?= (int) $item['id'] ?>, <?= htmlspecialchars(json_encode($item['username'], JSON_UNESCAPED_UNICODE), ENT_QUOTES) ?>)">Сброс пароля</button>
                                <form method="post" action="users.php" class="inline-form" onsubmit="return confirm('Удалить пользователя <?= escape($item['username']) ?>? Действие необратимо.');">
                                    <?= csrf_field() ?>
                                    <input type="hidden" name="user_id" value="<?= (int) $item['id'] ?>">
                                    <button type="submit" name="delete_user" class="btn-sm btn-danger">Удалить</button>
                                </form>
                            </div>
                        <?php else: ?>
                            <span class="badge badge-active">current</span>
                        <?php endif; ?>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</section>

<div class="modal" id="resetModal">
    <div class="modal-content">
        <h3>Сбросить пароль</h3>
        <p>Новый пароль будет показан один раз после подтверждения. Все активные сессии пользователя <strong id="resetUsername"></strong> завершатся.</p>
        <form method="post" action="users.php">
            <?= csrf_field() ?>
            <input type="hidden" name="user_id" id="resetUserId">
            <div class="modal-actions">
                <button type="button" class="btn btn-ghost" onclick="closeModal('resetModal')">Отмена</button>
                <button type="submit" name="reset_password" class="btn btn-danger">Сбросить</button>
            </div>
        </form>
    </div>
</div>

<script>
    function openResetModal(id, username) {
        document.getElementById('resetUserId').value = id;
        document.getElementById('resetUsername').textContent = username;
        openModal('resetModal');
    }

    const userSearch = document.getElementById('userSearch');
    if (userSearch) {
        userSearch.addEventListener('input', () => {
            const q = userSearch.value.trim().toLowerCase();
            document.querySelectorAll('#usersTableBody tr').forEach((row) => {
                row.style.display = row.dataset.username.includes(q) ? '' : 'none';
            });
        });
    }
</script>

<?php require __DIR__ . '/partials/footer.php'; ?>
