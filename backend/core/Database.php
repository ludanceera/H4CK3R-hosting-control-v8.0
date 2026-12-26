<?php

declare(strict_types=1);

namespace Panel\Core;

use PDO;
use PDOException;
use RuntimeException;

class Database
{
    private static ?self $instance = null;
    private PDO $pdo;

    private function __construct()
    {
        if (!function_exists('panel_config')) {
            require_once dirname(__DIR__) . '/bootstrap.php';
        }

        $db = panel_config('db', []);
        $dsn = sprintf(
            'mysql:host=%s;port=%d;dbname=%s;charset=%s',
            $db['host'] ?? '127.0.0.1',
            (int) ($db['port'] ?? 3306),
            $db['name'] ?? 'panel_auth',
            $db['charset'] ?? 'utf8mb4'
        );

        try {
            $this->pdo = new PDO($dsn, (string) ($db['user'] ?? ''), (string) ($db['pass'] ?? ''), [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES => false,
                PDO::ATTR_STRINGIFY_FETCHES => false,
                PDO::MYSQL_ATTR_INIT_COMMAND => "SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci",
            ]);
            $this->pdo->exec("SET time_zone = " . $this->pdo->quote(mysql_timezone_offset()));
        } catch (PDOException $e) {
            throw new RuntimeException('Не удалось подключиться к базе данных панели. Проверьте config.local.php.', 0, $e);
        }
    }

    public static function getInstance(): self
    {
        return self::$instance ??= new self();
    }

    public function getConnection(): PDO
    {
        return $this->pdo;
    }

    /**
     * Отдельное подключение (например, для установщика или провижининга БД).
     */
    public static function connect(?string $database = null, bool $provision = false): PDO
    {
        if (!function_exists('panel_config')) {
            require_once dirname(__DIR__) . '/bootstrap.php';
        }

        $db = panel_config('db', []);
        if ($provision) {
            $user = !empty($db['provision_user']) ? $db['provision_user'] : ($db['user'] ?? '');
            $pass = !empty($db['provision_user']) ? ($db['provision_pass'] ?? '') : ($db['pass'] ?? '');
        } else {
            $user = $db['user'] ?? '';
            $pass = $db['pass'] ?? '';
        }

        $dsn = sprintf(
            'mysql:host=%s;port=%d;charset=%s',
            $db['host'] ?? '127.0.0.1',
            (int) ($db['port'] ?? 3306),
            $db['charset'] ?? 'utf8mb4'
        );
        if ($database !== null && $database !== '') {
            $dsn .= ';dbname=' . $database;
        }

        $pdo = new PDO($dsn, (string) $user, (string) $pass, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]);
        $pdo->exec("SET time_zone = " . $pdo->quote(mysql_timezone_offset()));

        return $pdo;
    }
}
