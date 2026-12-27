<?php
namespace TPT\Core;

/**
 * Sends the access and refresh tokens as HttpOnly, SameSite=Strict cookies. The browser
 * attaches them to API requests, but page scripts cannot read them, so an XSS bug cannot
 * copy a token out of localStorage.
 */
class AuthCookie
{
    const ACCESS = 'auth_token';
    const REFRESH = 'refresh_token';

    // Refresh cookie is scoped to the API prefix so it is not sent with page requests.
    const REFRESH_PATH = '/api';

    // Matches JWTHandler's refresh_token_ttl (7 days)
    const REFRESH_TTL = 604800;

    public static function setAccess(string $token, int $ttl): void
    {
        self::send(self::ACCESS, $token, $ttl, '/');
    }

    public static function setRefresh(string $token, int $ttl): void
    {
        self::send(self::REFRESH, $token, $ttl, self::REFRESH_PATH);
    }

    public static function clear(): void
    {
        self::send(self::ACCESS, '', -1, '/');
        self::send(self::REFRESH, '', -1, self::REFRESH_PATH);
    }

    private static function send(string $name, string $value, int $ttl, string $path): void
    {
        if (headers_sent()) {
            error_log("[TPT] Cannot set {$name} cookie: headers already sent");
            return;
        }
        setcookie($name, $value, [
            'expires' => $ttl > 0 ? time() + $ttl : 1,
            'path' => $path,
            'secure' => self::isSecure(),
            'httponly' => true,
            'samesite' => 'Strict',
        ]);
    }

    /**
     * Secure is set over HTTPS and in production. Plain HTTP in development still works.
     */
    private static function isSecure(): bool
    {
        if (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') {
            return true;
        }
        return defined('APP_ENV') && APP_ENV === 'production';
    }
}
