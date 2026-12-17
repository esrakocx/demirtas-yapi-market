<?php

declare(strict_types=1);

namespace App\Core;

final class Security
{
    public static function hashPassword(string $plain): string
    {
        return password_hash($plain, PASSWORD_DEFAULT);
    }

    public static function verifyPassword(string $plain, string $hash): bool
    {
        return password_verify($plain, $hash);
    }

    public static function startSession(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            return;
        }
        $isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
            || (($_SERVER['SERVER_PORT'] ?? '') === '443')
            || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');

        session_set_cookie_params([
            'lifetime' => 0,
            'path' => '/',
            'httponly' => true,
            'secure' => $isHttps,
            'samesite' => 'Lax',
        ]);
        ini_set('session.use_strict_mode', '1');
        session_start();
    }

    public static function csrfToken(): string
    {
        self::startSession();
        if (empty($_SESSION['csrf_token'])) {
            $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
        }
        return $_SESSION['csrf_token'];
    }

    public static function verifyCsrf(?string $token): bool
    {
        self::startSession();
        $expected = $_SESSION['csrf_token'] ?? '';
        if ($expected === '' || $token === null || $token === '') {
            return false;
        }
        return hash_equals($expected, $token);
    }

    public static function createApiToken(array $user, string $secretKey, int $ttlSeconds = 86400 * 7): string
    {
        $payload = [
            'uid' => (int)$user['id'],
            'username' => $user['username'],
            'role' => $user['role'],
            'exp' => time() + $ttlSeconds,
        ];
        $encoded = rtrim(strtr(base64_encode(json_encode($payload, JSON_THROW_ON_ERROR)), '+/', '-_'), '=');
        $sig = hash_hmac('sha256', $encoded, $secretKey, true);
        $encodedSig = rtrim(strtr(base64_encode($sig), '+/', '-_'), '=');
        return $encoded . '.' . $encodedSig;
    }

    public static function verifyApiToken(string $token, string $secretKey): ?array
    {
        $parts = explode('.', $token);
        if (count($parts) !== 2) {
            return null;
        }
        [$encoded, $encodedSig] = $parts;
        $expectedSig = rtrim(strtr(base64_encode(hash_hmac('sha256', $encoded, $secretKey, true)), '+/', '-_'), '=');
        if (!hash_equals($expectedSig, $encodedSig)) {
            return null;
        }
        $json = base64_decode(strtr($encoded, '-_', '+/'), true);
        if ($json === false) {
            return null;
        }
        $payload = json_decode($json, true);
        if (!is_array($payload) || empty($payload['uid']) || ($payload['exp'] ?? 0) < time()) {
            return null;
        }
        return $payload;
    }
}
