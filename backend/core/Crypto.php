<?php

declare(strict_types=1);

namespace Panel\Core;

use RuntimeException;

/**
 * Шифрование секретов приложения (пароли БД сайтов, служебные токены).
 * Использует AES-256-GCM и ключ security.app_key.
 */
final class Crypto
{
    private const PREFIX = 'enc:v1:';

    public static function isConfigured(): bool
    {
        $key = (string) panel_config('security.app_key', '');
        return strlen($key) >= 32 && !str_contains(strtoupper($key), 'CHANGE_ME');
    }

    public static function encrypt(string $plain): string
    {
        if (!self::isConfigured()) {
            return $plain;
        }

        $key = hash('sha256', (string) panel_config('security.app_key'), true);
        $iv = random_bytes(12);
        $tag = '';
        $cipher = openssl_encrypt($plain, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag);
        if ($cipher === false) {
            throw new RuntimeException('Encryption failed');
        }

        return self::PREFIX . base64_encode($iv . $tag . $cipher);
    }

    public static function decrypt(string $value): string
    {
        if (!str_starts_with($value, self::PREFIX)) {
            return $value;
        }
        if (!self::isConfigured()) {
            return '';
        }

        $payload = base64_decode(substr($value, strlen(self::PREFIX)), true);
        if ($payload === false || strlen($payload) < 28) {
            return '';
        }

        $iv = substr($payload, 0, 12);
        $tag = substr($payload, 12, 16);
        $cipher = substr($payload, 28);
        $key = hash('sha256', (string) panel_config('security.app_key'), true);
        $plain = openssl_decrypt($cipher, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag);

        return $plain === false ? '' : $plain;
    }

    public static function randomToken(int $bytes = 32): string
    {
        return bin2hex(random_bytes($bytes));
    }

    public static function randomPassword(int $length = 20): string
    {
        $alphabet = 'abcdefghijkmnopqrstuvwxyzABCDEFGHJKLMNPQRSTUVWXYZ23456789!@#$%^&*';
        $max = strlen($alphabet) - 1;
        $out = '';
        for ($i = 0; $i < $length; $i++) {
            $out .= $alphabet[random_int(0, $max)];
        }
        return $out;
    }
}
