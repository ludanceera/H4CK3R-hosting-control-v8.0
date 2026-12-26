<?php

declare(strict_types=1);

namespace Panel\Core;

use PDO;
use PDOException;

final class Auth
{
    private static ?PDO $pdo = null;

    private static function db(): PDO
    {
        return self::$pdo ??= Database::getInstance()->getConnection();
    }

    public static function login(string $username, string $password): array
    {
        $username = trim($username);
        $ip = function_exists('client_ip') ? client_ip() : ($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0');

        if ($username === '' || $password === '') {
            return ['success' => false, 'message' => 'EMPTY_FIELDS'];
        }

        if (self::isRateLimited($username, $ip)) {
            Logger::security("Login rate limit exceeded for '$username' from $ip");
            return ['success' => false, 'message' => 'RATE_LIMITED'];
        }

        try {
            $stmt = self::db()->prepare(
                'SELECT id, username, password, role, is_blocked, is_active, max_sites
                 FROM users WHERE username = ? LIMIT 1'
            );
            $stmt->execute([$username]);
            $user = $stmt->fetch();
        } catch (PDOException $e) {
            Logger::error('Login query failed: ' . $e->getMessage());
            return ['success' => false, 'message' => 'DATABASE_ERROR'];
        }

        if (!$user) {
            self::recordAttempt($username, $ip, false);
            Logger::security("Login failed for '$username' from $ip: user not found");
            return ['success' => false, 'message' => 'INVALID_CREDENTIALS'];
        }

        if ((int) $user['is_blocked'] === 1) {
            self::recordAttempt($username, $ip, false);
            Logger::security("Blocked account login attempt: $username");
            return ['success' => false, 'message' => 'ACCOUNT_BLOCKED'];
        }

        if ((int) $user['is_active'] === 0) {
            self::recordAttempt($username, $ip, false);
            Logger::security("Disabled account login attempt: $username");
            return ['success' => false, 'message' => 'ACCOUNT_DISABLED'];
        }

        if (!password_verify($password, (string) $user['password'])) {
            self::recordAttempt($username, $ip, false);
            Logger::security("Invalid password for '$username' from $ip");
            return ['success' => false, 'message' => 'INVALID_CREDENTIALS'];
        }

        // Обновляем cost, если хеш устарел.
        if (password_needs_rehash((string) $user['password'], PASSWORD_BCRYPT, ['cost' => 12])) {
            $newHash = password_hash($password, PASSWORD_BCRYPT, ['cost' => 12]);
            self::db()->prepare('UPDATE users SET password = ? WHERE id = ?')->execute([$newHash, $user['id']]);
        }

        // Важно: очищаем старую сессию и меняем ID ДО записи данных пользователя.
        $_SESSION = [];
        session_regenerate_id(true);

        $_SESSION['logged_in'] = true;
        $_SESSION['user_id'] = (int) $user['id'];
        $_SESSION['username'] = (string) $user['username'];
        $_SESSION['role'] = (string) $user['role'];
        $_SESSION['user_ip'] = $ip;
        $_SESSION['last_activity'] = time();
        $_SESSION['initiated'] = true;
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
        $_SESSION['csrf_token_time'] = time();

        self::logSession((int) $user['id']);
        self::recordAttempt($username, $ip, true);

        try {
            self::db()->prepare('UPDATE users SET last_login = NOW() WHERE id = ?')->execute([$user['id']]);
            self::db()->exec('DELETE FROM login_attempts WHERE attempted_at < DATE_SUB(NOW(), INTERVAL 7 DAY)');
            self::db()->exec('DELETE FROM user_sessions WHERE expires_at < NOW()');
        } catch (PDOException $e) {
            Logger::warning('Post-login update failed: ' . $e->getMessage());
        }

        Logger::info("User logged in: $username");
        unset($user['password']);

        return ['success' => true, 'user' => $user];
    }

    private static function isRateLimited(string $username, string $ip): bool
    {
        $max = (int) panel_config('security.max_login_attempts', 5);
        $block = (int) panel_config('security.block_time', 900);
        if ($max <= 0) {
            return false;
        }

        $accountMax = max($max, (int) panel_config('security.max_account_attempts', $max * 4));

        try {
            $stmt = self::db()->prepare(
                'SELECT
                    COALESCE(SUM(CASE WHEN ip_address = ? THEN 1 ELSE 0 END), 0) AS ip_fails,
                    COALESCE(SUM(CASE WHEN username = ? THEN 1 ELSE 0 END), 0) AS account_fails
                 FROM login_attempts
                 WHERE success = 0 AND attempted_at > DATE_SUB(NOW(), INTERVAL ? SECOND)
                   AND (ip_address = ? OR username = ?)'
            );
            $stmt->execute([$ip, $username, $block, $ip, $username]);
            $row = $stmt->fetch() ?: [];
            return (int) ($row['ip_fails'] ?? 0) >= $max
                || (int) ($row['account_fails'] ?? 0) >= $accountMax;
        } catch (Throwable $e) {
            return false;
        }
    }

    private static function recordAttempt(string $username, string $ip, bool $success): void
    {
        try {
            $stmt = self::db()->prepare(
                'INSERT INTO login_attempts (username, ip_address, user_agent, success, attempted_at)
                 VALUES (?, ?, ?, ?, NOW())'
            );
            $stmt->execute([
                mb_substr($username, 0, 64),
                $ip,
                mb_substr((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 255),
                $success ? 1 : 0,
            ]);
        } catch (PDOException $e) {
            // Таблицы может не быть на старой установке — не блокируем вход.
        }
    }

    private static function logSession(int $userId): void
    {
        $token = bin2hex(random_bytes(32));
        $hash = hash('sha256', $token);
        $lifetime = max(60, (int) panel_config('security.session_lifetime', 3600));
        $ip = function_exists('client_ip') ? client_ip() : ($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0');

        try {
            // Срок считаем по часам MySQL, а не PHP: на сервере они могут
            // находиться в разных часовых поясах.
            $stmt = self::db()->prepare(
                'INSERT INTO user_sessions (user_id, session_token, ip_address, user_agent, expires_at, created_at)
                 VALUES (?, ?, ?, ?, DATE_ADD(NOW(), INTERVAL ? SECOND), NOW())'
            );
            $stmt->execute([
                $userId,
                $hash,
                $ip,
                mb_substr((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 255),
                $lifetime,
            ]);
            $_SESSION['session_token'] = $token;
        } catch (PDOException $e) {
            Logger::error('Failed to create session row: ' . $e->getMessage());
        }
    }

    public static function check(): bool
    {
        if (session_status() !== PHP_SESSION_ACTIVE) {
            return false;
        }
        if (empty($_SESSION['logged_in']) || $_SESSION['logged_in'] !== true || empty($_SESSION['user_id'])) {
            return false;
        }

        $lifetime = (int) panel_config('security.session_lifetime', 3600);
        if (!empty($_SESSION['last_activity']) && time() - (int) $_SESSION['last_activity'] > $lifetime) {
            self::logout();
            return false;
        }

        if ((bool) panel_config('security.bind_ip', true)) {
            $ip = $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0';
            if (!empty($_SESSION['user_ip']) && !hash_equals((string) $_SESSION['user_ip'], (string) $ip)) {
                Logger::security('Session IP mismatch for user ' . ($_SESSION['username'] ?? 'unknown'));
                self::logout();
                return false;
            }
        }

        try {
            $stmt = self::db()->prepare(
                'SELECT u.id, u.is_blocked, u.is_active
                 FROM users u WHERE u.id = ? LIMIT 1'
            );
            $stmt->execute([$_SESSION['user_id']]);
            $row = $stmt->fetch();
            if (!$row || (int) $row['is_blocked'] === 1 || (int) $row['is_active'] === 0) {
                self::logout();
                return false;
            }

            if (!empty($_SESSION['session_token'])) {
                $stmt = self::db()->prepare(
                    'SELECT id FROM user_sessions
                     WHERE user_id = ? AND session_token = ? AND expires_at > NOW() LIMIT 1'
                );
                $stmt->execute([$_SESSION['user_id'], hash('sha256', (string) $_SESSION['session_token'])]);
                $session = $stmt->fetch();
                if (!$session) {
                    self::logout();
                    return false;
                }

                // Продлеваем сессию не чаще раза в 5 минут (по часам MySQL).
                if (time() - (int) ($_SESSION['session_touched'] ?? 0) > 300) {
                    self::db()->prepare(
                        'UPDATE user_sessions SET expires_at = DATE_ADD(NOW(), INTERVAL ? SECOND) WHERE id = ?'
                    )->execute([$lifetime, $session['id']]);
                    $_SESSION['session_touched'] = time();
                }
            }
        } catch (Throwable $e) {
            Logger::error('Session validation failed: ' . $e->getMessage());
            return false;
        }

        $_SESSION['last_activity'] = time();

        if (empty($_SESSION['initiated'])) {
            session_regenerate_id(true);
            $_SESSION['initiated'] = true;
        }

        return true;
    }

    public static function logout(): void
    {
        if (session_status() !== PHP_SESSION_ACTIVE) {
            return;
        }

        if (!empty($_SESSION['session_token'])) {
            try {
                $stmt = self::db()->prepare('DELETE FROM user_sessions WHERE session_token = ?');
                $stmt->execute([hash('sha256', (string) $_SESSION['session_token'])]);
            } catch (Throwable $e) {
                // Игнорируем: выход должен работать даже без БД.
            }
        }

        $_SESSION = [];
        if (ini_get('session.use_cookies')) {
            $params = session_get_cookie_params();
            setcookie(session_name(), '', [
                'expires' => time() - 42000,
                'path' => $params['path'] ?? '/',
                'domain' => $params['domain'] ?? '',
                'secure' => (bool) ($params['secure'] ?? false),
                'httponly' => true,
                'samesite' => $params['samesite'] ?? 'Lax',
            ]);
        }
        session_destroy();
    }

    public static function getUser(): ?array
    {
        if (!self::check()) {
            return null;
        }

        try {
            $stmt = self::db()->prepare('SELECT * FROM users WHERE id = ? LIMIT 1');
            $stmt->execute([$_SESSION['user_id']]);
            $user = $stmt->fetch();
            if (!$user) {
                self::logout();
                return null;
            }
            unset($user['password']);
            return $user;
        } catch (Throwable $e) {
            Logger::error('Failed to load user: ' . $e->getMessage());
            return null;
        }
    }

    public static function isAdmin(): bool
    {
        $user = self::getUser();
        return $user !== null && ($user['role'] ?? '') === 'admin';
    }

    public static function csrfToken(): string
    {
        $lifetime = (int) panel_config('security.csrf_token_lifetime', 7200);
        if (empty($_SESSION['csrf_token']) || empty($_SESSION['csrf_token_time'])
            || time() - (int) $_SESSION['csrf_token_time'] > $lifetime) {
            $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
            $_SESSION['csrf_token_time'] = time();
        }
        return (string) $_SESSION['csrf_token'];
    }

    public static function validateCSRF(?string $token): bool
    {
        if (empty($token) || empty($_SESSION['csrf_token']) || empty($_SESSION['csrf_token_time'])) {
            return false;
        }
        if (time() - (int) $_SESSION['csrf_token_time'] > (int) panel_config('security.csrf_token_lifetime', 7200)) {
            return false;
        }
        return hash_equals((string) $_SESSION['csrf_token'], $token);
    }

    public static function requireLogin(): void
    {
        if (!self::check()) {
            header('Location: login.php');
            exit;
        }
    }

    public static function requireAdmin(): void
    {
        self::requireLogin();
        if (!self::isAdmin()) {
            http_response_code(403);
            exit('Доступ запрещён: требуется роль администратора.');
        }
    }
}
