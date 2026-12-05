<?php
namespace TPT\Core;

use Firebase\JWT\JWT;
use Firebase\JWT\Key;

/**
 * Authentication Class
 * Handles JWT token generation and validation
 */
class Auth
{
    private $db;
    private $secret;
    private $expiry;

    public function __construct($db)
    {
        $this->db = $db;
        $this->secret = JWT_SECRET;
        $this->expiry = JWT_EXPIRY;
    }

    /**
     * Authenticate user with email and password
     */
    public function authenticate($email, $password)
    {
        // Find user by email
        $user = $this->db->fetchOne(
            "SELECT id, email, password_hash, is_active FROM users WHERE email = ?",
            [$email]
        );

        if (!$user || !$user['is_active']) {
            return false;
        }

        // Verify password
        if (!password_verify($password, $user['password_hash'])) {
            return false;
        }

        // Generate JWT token
        return $this->generateToken($user['id']);
    }

    /**
     * Generate JWT token for user
     */
    public function generateToken($userId)
    {
        $issuedAt = time();
        $expireAt = $issuedAt + $this->expiry;

        $payload = [
            'iat' => $issuedAt,
            'exp' => $expireAt,
            'user_id' => $userId
        ];

        return JWT::encode($payload, $this->secret, 'HS256');
    }

    /**
     * Validate JWT token
     */
    public function validateToken($token)
    {
        try {
            $decoded = JWT::decode($token, new Key($this->secret, 'HS256'));
            return (array) $decoded;
        } catch (\Exception $e) {
            return false;
        }
    }

    /**
     * User id from the Bearer token on the current request, or null.
     * The auth middleware already rejects missing tokens on protected routes; this is for
     * controllers that need to know who is calling.
     */
    public function getCurrentUserId()
    {
        $header = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
        if (strpos($header, 'Bearer ') !== 0) {
            return null;
        }

        $payload = $this->validateToken(substr($header, 7));
        if (!$payload) {
            return null;
        }
        // AuthManager/JWTHandler put the user in 'sub'; 'user_id' is the older claim name
        $userId = $payload['sub'] ?? $payload['user_id'] ?? null;
        return $userId ?: null;
    }

    /**
     * Get current authenticated user
     */
    public function getCurrentUser($token = null)
    {
        if (!$token) {
            return null;
        }

        $payload = $this->validateToken($token);
        if (!$payload || !isset($payload['user_id'])) {
            return null;
        }

        return $this->db->fetchOne(
            "SELECT id, email, first_name, last_name, is_active FROM users WHERE id = ? AND is_active = true",
            [$payload['user_id']]
        );
    }

    /**
     * Check if user has specific permission
     */
    public function hasPermission($userId, $permission)
    {
        $userId = $this->resolveUserId($userId);
        if ($userId === null) {
            return false; // unauthenticated: deny
        }
        $rbac = new RBAC($this->db);
        return $rbac->hasPermission($userId, $permission);
    }

    /**
     * Controllers pass the Request; the user id comes from the user AuthMiddleware attached.
     */
    private function resolveUserId($subject)
    {
        if ($subject instanceof Request) {
            return is_array($subject->user) ? ($subject->user['id'] ?? null) : null;
        }
        return $subject;
    }

    /**
     * Check if user has specific role
     */
    public function hasRole($userId, $role)
    {
        $userId = $this->resolveUserId($userId);
        if ($userId === null) {
            return false;
        }
        $rbac = new RBAC($this->db);
        return $rbac->hasRole($userId, $role);
    }

    /**
     * Get user roles
     */
    public function getUserRoles($userId)
    {
        $rbac = new RBAC($this->db);
        return $rbac->getUserRoles($userId);
    }

    /**
     * Get user permissions
     */
    public function getUserPermissions($userId)
    {
        $rbac = new RBAC($this->db);
        return $rbac->getUserPermissions($userId);
    }

    /**
     * Refresh token
     */
    public function refreshToken($token)
    {
        $payload = $this->validateToken($token);
        if (!$payload || !isset($payload['user_id'])) {
            return false;
        }

        return $this->generateToken($payload['user_id']);
    }

    /**
     * Hash password
     */
    public function hashPassword($password)
    {
        return password_hash($password, PASSWORD_BCRYPT, ['cost' => BCRYPT_COST]);
    }

    /**
     * Verify password
     */
    public function verifyPassword($password, $hash)
    {
        return password_verify($password, $hash);
    }
}
?>
