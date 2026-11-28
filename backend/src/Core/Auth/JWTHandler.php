<?php
namespace TPT\Core\Auth;

use TPT\Core\Database;
use TPT\Core\Logger;

/**
 * JWT Token Handler
 * Manages JWT token creation, validation, and refresh
 */
class JWTHandler
{
    private $db;
    private $logger;
    private $config;

    public function __construct()
    {
        $this->db = Database::getInstance();
        $this->logger = new Logger();

        $this->config = [
            'secret_key' => JWT_SECRET, // single source of truth (config.php enforces a real value in production)
            'algorithm' => 'HS256',
            'access_token_ttl' => 3600, // 1 hour
            'refresh_token_ttl' => 604800, // 7 days
            'issuer' => 'TPT Transport API',
            'audience' => 'tpt-transport-app'
        ];
    }

    /**
     * Generate JWT access token
     */
    public function generateAccessToken($userId, $scopes = [], $customClaims = [])
    {
        $issuedAt = time();
        $expiresAt = $issuedAt + $this->config['access_token_ttl'];

        $payload = [
            'iss' => $this->config['issuer'],
            'aud' => $this->config['audience'],
            'iat' => $issuedAt,
            'exp' => $expiresAt,
            'nbf' => $issuedAt,
            'jti' => $this->generateJti(),
            'sub' => $userId,
            'type' => 'access',
            'scopes' => $scopes
        ];

        // Add custom claims
        $payload = array_merge($payload, $customClaims);

        $header = [
            'alg' => $this->config['algorithm'],
            'typ' => 'JWT'
        ];

        $token = $this->encodeToken($header, $payload);

        // Log token generation
        $this->logTokenEvent('generated', 'access', $userId, $token);

        return [
            'token' => $token,
            'expires_at' => date('c', $expiresAt),
            'token_type' => 'Bearer'
        ];
    }

    /**
     * Generate JWT refresh token
     */
    public function generateRefreshToken($userId, $deviceFingerprint = null, $context = [])
    {
        $issuedAt = time();
        $expiresAt = $issuedAt + $this->config['refresh_token_ttl'];

        $payload = [
            'iss' => $this->config['issuer'],
            'aud' => $this->config['audience'],
            'iat' => $issuedAt,
            'exp' => $expiresAt,
            'nbf' => $issuedAt,
            'jti' => $this->generateJti(),
            'sub' => $userId,
            'type' => 'refresh',
            'device_fingerprint' => $deviceFingerprint
        ];

        $header = [
            'alg' => $this->config['algorithm'],
            'typ' => 'JWT'
        ];

        $token = $this->encodeToken($header, $payload);

        // Store refresh token in database
        $this->storeRefreshToken($userId, $token, $deviceFingerprint, $context, $expiresAt);

        // Log token generation
        $this->logTokenEvent('generated', 'refresh', $userId, $token);

        return [
            'token' => $token,
            'expires_at' => date('c', $expiresAt),
            'token_type' => 'Refresh'
        ];
    }

    /**
     * Validate JWT token
     */
    public function validateToken($token, $type = 'access')
    {
        try {
            $parts = explode('.', $token);
            if (count($parts) !== 3) {
                return ['valid' => false, 'error' => 'Invalid token format'];
            }

            $header = json_decode($this->base64UrlDecode($parts[0]), true);
            $payload = json_decode($this->base64UrlDecode($parts[1]), true);
            $signature = $parts[2];

            // Verify algorithm
            if (!isset($header['alg']) || $header['alg'] !== $this->config['algorithm']) {
                return ['valid' => false, 'error' => 'Invalid algorithm'];
            }

            // Verify signature
            $expectedSignature = $this->base64UrlEncode(
                hash_hmac('sha256', $parts[0] . '.' . $parts[1], $this->config['secret_key'], true)
            );

            if (!hash_equals($signature, $expectedSignature)) {
                return ['valid' => false, 'error' => 'Invalid signature'];
            }

            // Verify claims
            $now = time();

            if (isset($payload['exp']) && $payload['exp'] < $now) {
                return ['valid' => false, 'error' => 'Token expired'];
            }

            if (isset($payload['nbf']) && $payload['nbf'] > $now) {
                return ['valid' => false, 'error' => 'Token not yet valid'];
            }

            if (isset($payload['iss']) && $payload['iss'] !== $this->config['issuer']) {
                return ['valid' => false, 'error' => 'Invalid issuer'];
            }

            if (isset($payload['aud']) && $payload['aud'] !== $this->config['audience']) {
                return ['valid' => false, 'error' => 'Invalid audience'];
            }

            if (isset($payload['type']) && $payload['type'] !== $type) {
                return ['valid' => false, 'error' => 'Invalid token type'];
            }

            // For refresh tokens, check if revoked
            if ($type === 'refresh') {
                $isValid = $this->isRefreshTokenValid($token);
                if (!$isValid) {
                    return ['valid' => false, 'error' => 'Token revoked'];
                }
            }

            return [
                'valid' => true,
                'payload' => $payload,
                'header' => $header
            ];

        } catch (\Exception $e) {
            $this->logger->error('Token validation error: ' . $e->getMessage());
            return ['valid' => false, 'error' => 'Token validation failed'];
        }
    }

    /**
     * Refresh access token using refresh token
     */
    public function refreshAccessToken($refreshToken, $context = [])
    {
        $validation = $this->validateToken($refreshToken, 'refresh');

        if (!$validation['valid']) {
            return ['success' => false, 'error' => $validation['error']];
        }

        $payload = $validation['payload'];
        $userId = $payload['sub'];

        // Update refresh token usage
        $this->updateRefreshTokenUsage($refreshToken, $context);

        // Generate new access token
        $accessToken = $this->generateAccessToken($userId, $payload['scopes'] ?? []);

        // Optionally generate new refresh token
        $newRefreshToken = null;
        if ($this->shouldRotateRefreshToken($refreshToken)) {
            $newRefreshToken = $this->generateRefreshToken(
                $userId,
                $payload['device_fingerprint'] ?? null,
                $context
            );

            // Revoke old refresh token
            $this->revokeRefreshToken($refreshToken, 'rotated');
        }

        return [
            'success' => true,
            'access_token' => $accessToken,
            'refresh_token' => $newRefreshToken
        ];
    }

    /**
     * Revoke token
     */
    public function revokeToken($token, $type = 'access', $reason = 'user_logout')
    {
        if ($type === 'refresh') {
            return $this->revokeRefreshToken($token, $reason);
        }

        // For access tokens, we can't revoke them directly since they're stateless
        // But we can log the revocation for monitoring
        $this->logTokenEvent('revoked', $type, null, $token, $reason);

        return true;
    }

    /**
     * Revoke all tokens for a user
     */
    public function revokeAllUserTokens($userId, $reason = 'security')
    {
        try {
            // Revoke all refresh tokens
            $this->db->update(
                'refresh_tokens',
                ['is_valid' => false, 'revoked_at' => 'NOW()', 'revoked_reason' => $reason],
                ['user_id' => $userId, 'is_valid' => true]
            );

            // Log the event
            $this->logTokenEvent('revoked_all', 'all', $userId, null, $reason);

            return true;
        } catch (\Exception $e) {
            $this->logger->error('Failed to revoke user tokens: ' . $e->getMessage());
            return false;
        }
    }

    /**
     * Get token payload without validation
     */
    public function getTokenPayload($token)
    {
        try {
            $parts = explode('.', $token);
            if (count($parts) !== 3) {
                return null;
            }

            return json_decode($this->base64UrlDecode($parts[1]), true);
        } catch (\Exception $e) {
            return null;
        }
    }

    /**
     * Check if token is expired
     */
    public function isTokenExpired($token)
    {
        $payload = $this->getTokenPayload($token);

        if (!$payload || !isset($payload['exp'])) {
            return true;
        }

        return $payload['exp'] < time();
    }

    /**
     * Generate unique JWT ID
     */
    private function generateJti()
    {
        return bin2hex(random_bytes(16));
    }

    /**
     * Encode JWT token
     */
    private function encodeToken($header, $payload)
    {
        $headerEncoded = $this->base64UrlEncode(json_encode($header));
        $payloadEncoded = $this->base64UrlEncode(json_encode($payload));

        $signature = hash_hmac('sha256', $headerEncoded . '.' . $payloadEncoded, $this->config['secret_key'], true);
        $signatureEncoded = $this->base64UrlEncode($signature);

        return $headerEncoded . '.' . $payloadEncoded . '.' . $signatureEncoded;
    }

    /**
     * Base64 URL encode
     */
    private function base64UrlEncode($data)
    {
        return str_replace(['+', '/', '='], ['-', '_', ''], base64_encode($data));
    }

    /**
     * Base64 URL decode
     */
    private function base64UrlDecode($data)
    {
        $data = str_replace(['-', '_'], ['+', '/'], $data);
        $mod4 = strlen($data) % 4;
        if ($mod4) {
            $data .= substr('====', $mod4);
        }
        return base64_decode($data);
    }

    /**
     * Store refresh token in database
     */
    private function storeRefreshToken($userId, $token, $deviceFingerprint, $context, $expiresAt)
    {
        $tokenHash = hash('sha256', $token);

        $data = [
            'user_id' => $userId,
            'token_hash' => $tokenHash,
            'device_fingerprint' => $deviceFingerprint,
            'ip_address' => $context['ip_address'] ?? null,
            'user_agent' => $context['user_agent'] ?? null,
            'expires_at' => date('c', $expiresAt)
        ];

        try {
            $this->db->insert('refresh_tokens', $data);
        } catch (\Exception $e) {
            $this->logger->error('Failed to store refresh token: ' . $e->getMessage());
        }
    }

    /**
     * Check if refresh token is valid
     */
    private function isRefreshTokenValid($token)
    {
        $tokenHash = hash('sha256', $token);

        try {
            $result = $this->db->fetchOne(
                "SELECT is_valid, expires_at FROM refresh_tokens WHERE token_hash = ?",
                [$tokenHash]
            );

            if (!$result) {
                return false;
            }

            return $result['is_valid'] && strtotime($result['expires_at']) > time();
        } catch (\Exception $e) {
            return false;
        }
    }

    /**
     * Update refresh token usage
     */
    private function updateRefreshTokenUsage($token, $context)
    {
        $tokenHash = hash('sha256', $token);

        try {
            $this->db->update(
                'refresh_tokens',
                [
                    'last_used_at' => 'NOW()',
                    'ip_address' => $context['ip_address'] ?? null,
                    'user_agent' => $context['user_agent'] ?? null
                ],
                ['token_hash' => $tokenHash]
            );
        } catch (\Exception $e) {
            $this->logger->error('Failed to update refresh token usage: ' . $e->getMessage());
        }
    }

    /**
     * Revoke refresh token
     */
    private function revokeRefreshToken($token, $reason)
    {
        $tokenHash = hash('sha256', $token);

        try {
            $this->db->update(
                'refresh_tokens',
                [
                    'is_valid' => false,
                    'revoked_at' => 'NOW()',
                    'revoked_reason' => $reason
                ],
                ['token_hash' => $tokenHash]
            );

            return true;
        } catch (\Exception $e) {
            $this->logger->error('Failed to revoke refresh token: ' . $e->getMessage());
            return false;
        }
    }

    /**
     * Check if refresh token should be rotated
     */
    private function shouldRotateRefreshToken($token)
    {
        // Rotate refresh tokens that are more than halfway through their lifetime
        $payload = $this->getTokenPayload($token);

        if (!$payload || !isset($payload['iat']) || !isset($payload['exp'])) {
            return false;
        }

        $issuedAt = $payload['iat'];
        $expiresAt = $payload['exp'];
        $totalLifetime = $expiresAt - $issuedAt;
        $elapsed = time() - $issuedAt;

        return $elapsed > ($totalLifetime / 2);
    }

    /**
     * Log token event
     */
    private function logTokenEvent($action, $type, $userId, $token, $reason = null)
    {
        $this->logger->info('JWT Token Event', [
            'action' => $action,
            'type' => $type,
            'user_id' => $userId,
            'token_jti' => $token ? $this->getTokenPayload($token)['jti'] ?? null : null,
            'reason' => $reason
        ]);
    }

    /**
     * Configure JWT settings
     */
    public function configure($settings)
    {
        $this->config = array_merge($this->config, $settings);
    }
}
