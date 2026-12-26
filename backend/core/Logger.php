<?php

declare(strict_types=1);

namespace Panel\Core;

final class Logger
{
    private static ?string $logDir = null;

    private static function dir(): string
    {
        if (self::$logDir === null) {
            self::$logDir = rtrim((string) panel_config('paths.logs', PANEL_ROOT . '/storage/logs'), '/\\');
            if (!is_dir(self::$logDir)) {
                @mkdir(self::$logDir, 0750, true);
            }
        }
        return self::$logDir;
    }

    private static function write(string $type, string $message): void
    {
        $file = self::dir() . '/' . preg_replace('/[^a-z0-9_-]/i', '', $type) . '.log';
        $ip = function_exists('client_ip') ? client_ip() : ($_SERVER['REMOTE_ADDR'] ?? '-');
        $user = $_SESSION['username'] ?? '-';
        $line = sprintf(
            "[%s] [%s] %s user=%s %s%s",
            date('Y-m-d H:i:s'),
            strtoupper($type),
            $ip,
            $user,
            str_replace(["\r", "\n"], ' ', $message),
            PHP_EOL
        );

        @file_put_contents($file, $line, FILE_APPEND | LOCK_EX);
        @chmod($file, 0640);
    }

    public static function security(string $message): void
    {
        self::write('security', $message);
    }

    public static function info(string $message): void
    {
        self::write('panel', $message);
    }

    public static function warning(string $message): void
    {
        self::write('panel', 'WARNING: ' . $message);
    }

    public static function error(string $message): void
    {
        self::write('panel', 'ERROR: ' . $message);
    }
}
