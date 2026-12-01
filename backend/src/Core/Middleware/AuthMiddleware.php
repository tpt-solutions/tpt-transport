<?php
namespace TPT\Core\Middleware;

use TPT\Core\Request;
use TPT\Core\Response;
use TPT\Core\Auth\AuthManager;
use TPT\Core\Database;
use TPT\Core\Logger;

/**
 * Authentication Middleware
 * Advanced JWT token validation and user authentication
 */
class AuthMiddleware
{
    private $authManager;
    private $db;
    private $logger;
    private $config;

    public function __construct()
    {
        $this->authManager = new AuthManager();
        $this->db = Database::getInstance();
        $this->logger = new Logger();

        $this->config = [
            'token_header' => 'Authorization',
            'token_prefix' => 'Bearer ',
            'refresh_token_cookie' => 'refresh_token',
            'session_timeout' => 28800, // 8 hours
            'require_https' => false, // Set to true in production
            'trusted_proxies' => [] // Add trusted proxy IPs
        ];
    }

    /**
     * Handle authentication middleware
     */
    public function handle(Request $request, callable $next)
    {
        try {
            // Get authentication token
            $token = $this->extractToken($request);

            if (!$token) {
                return Response::unauthorized('Authentication token required');
            }

            // Validate token
            $validation = $this->authManager->validateToken($token);

            if (!$validation['valid']) {
                // Check if it's an expired access token that can be refreshed
                if ($validation['error'] === 'Token expired' && $this->canRefreshToken($request)) {
                    return $this->attemptTokenRefresh($request, $next);
                }

                return Response::unauthorized('Invalid or expired token');
            }

            $user = $validation['user'];
            $payload = $validation['payload'];

            // Check if user account is still active
            if (!$user['is_active']) {
                return Response::unauthorized('Account is deactivated');
            }

            // Check session validity
            if (!$this->isSessionValid($user['id'], $request)) {
                return Response::unauthorized('Session expired');
            }

            // Update session activity
            $this->updateSessionActivity($user['id'], $request);

            // Add user and token info to request
            // Never attach the password hash to the request; controllers echo $request->user
            unset($user['password_hash']);
            $request->user = $user;
            $request->token_payload = $payload;
            $request->scopes = $payload['scopes'] ?? [];

            // Log successful authentication
            $this->logAuthEvent('token_validated', $user['id'], $request);

            return $next($request);

        } catch (\Exception $e) {
            $this->logger->error('Authentication middleware error: ' . $e->getMessage());
            return Response::error('Authentication error', 500);
        }
    }

    /**
     * Handle role-based authorization
     */
    public function authorize(Request $request, callable $next, $requiredRole = null)
    {
        // First check authentication
        $result = $this->handle($request, function($req) { return null; });

        if ($result instanceof Response && $result->getStatusCode() !== 200) {
            return $result; // Authentication failed
        }

        // Check role if required
        if ($requiredRole) {
            if (!$this->hasRole($request->user['id'], $requiredRole)) {
                $this->logAuthEvent('role_denied', $request->user['id'], $request, [
                    'required_role' => $requiredRole
                ]);
                return Response::forbidden('Insufficient permissions');
            }
        }

        return $next($request);
    }

    /**
     * Handle permission-based authorization
     */
    public function can(Request $request, callable $next, $requiredPermission)
    {
        // First check authentication
        $result = $this->handle($request, function($req) { return null; });

        if ($result instanceof Response && $result->getStatusCode() !== 200) {
            return $result; // Authentication failed
        }

        // Check permission
        if (!$this->hasPermission($request->user['id'], $requiredPermission)) {
            $this->logAuthEvent('permission_denied', $request->user['id'], $request, [
                'required_permission' => $requiredPermission
            ]);
            return Response::forbidden('Insufficient permissions');
        }

        return $next($request);
    }

    /**
     * Handle scope-based authorization
     */
    public function scope(Request $request, callable $next, $requiredScope)
    {
        // First check authentication
        $result = $this->handle($request, function($req) { return null; });

        if ($result instanceof Response && $result->getStatusCode() !== 200) {
            return $result; // Authentication failed
        }

        // Check scope
        $userScopes = $request->scopes ?? [];
        if (!in_array($requiredScope, $userScopes)) {
            $this->logAuthEvent('scope_denied', $request->user['id'], $request, [
                'required_scope' => $requiredScope,
                'user_scopes' => $userScopes
            ]);
            return Response::forbidden('Insufficient scope');
        }

        return $next($request);
    }

    /**
     * Extract token from request
     */
    private function extractToken(Request $request)
    {
        // Try Authorization header first
        $authHeader = $request->getHeader($this->config['token_header']);
        if ($authHeader && strpos($authHeader, $this->config['token_prefix']) === 0) {
            return substr($authHeader, strlen($this->config['token_prefix']));
        }

        // Try query parameter
        $token = $request->getQueryParam('token');
        if ($token) {
            return $token;
        }

        // Try cookie
        $token = $request->getCookie('auth_token');
        if ($token) {
            return $token;
        }

        return null;
    }

    /**
     * Check if token can be refreshed
     */
    private function canRefreshToken(Request $request)
    {
        // Check for refresh token in cookie or header
        $refreshToken = $request->getCookie($this->config['refresh_token_cookie']);

        if (!$refreshToken) {
            $refreshHeader = $request->getHeader('X-Refresh-Token');
            if ($refreshHeader) {
                $refreshToken = $refreshHeader;
            }
        }

        return !empty($refreshToken) && $this->authManager->validateToken($refreshToken, 'refresh')['valid'];
    }

    /**
     * Attempt to refresh token
     */
    private function attemptTokenRefresh(Request $request, callable $next)
    {
        $refreshToken = $request->getCookie($this->config['refresh_token_cookie']) ??
                       $request->getHeader('X-Refresh-Token');

        if (!$refreshToken) {
            return Response::unauthorized('Refresh token required');
        }

        $context = [
            'ip_address' => $this->getClientIP($request),
            'user_agent' => $request->getHeader('User-Agent')
        ];

        $refreshResult = $this->authManager->refreshToken($refreshToken, $context);

        if (!$refreshResult['success']) {
            return Response::unauthorized('Token refresh failed');
        }

        // Set new tokens in response
        $response = $next($request);

        if ($response instanceof Response) {
            // Add new tokens to response headers
            $response->setHeader('X-New-Access-Token', $refreshResult['access_token']['token']);
            if (isset($refreshResult['refresh_token'])) {
                $response->setHeader('X-New-Refresh-Token', $refreshResult['refresh_token']['token']);
            }
        }

        return $response;
    }

    /**
     * Check if user session is valid
     */
    private function isSessionValid($userId, Request $request)
    {
        // Check for active session
        $session = $this->db->fetchOne("
            SELECT id, expires_at, terminated_at
            FROM user_sessions
            WHERE user_id = ? AND is_active = true
            ORDER BY created_at DESC
            LIMIT 1
        ", [$userId]);

        if (!$session) {
            return true; // No session tracking, allow
        }

        if ($session['terminated_at']) {
            return false; // Session was terminated
        }

        if (strtotime($session['expires_at']) < time()) {
            return false; // Session expired
        }

        return true;
    }

    /**
     * Update session activity
     */
    private function updateSessionActivity($userId, Request $request)
    {
        $this->db->update(
            'user_sessions',
            ['last_activity' => 'NOW()'],
            ['user_id' => $userId, 'is_active' => true]
        );
    }

    /**
     * Check if user has role
     */
    private function hasRole($userId, $role)
    {
        $result = $this->db->fetchOne("
            SELECT COUNT(*) as count
            FROM user_roles ur
            JOIN roles r ON ur.role_id = r.id
            WHERE ur.user_id = ? AND r.name = ?
        ", [$userId, $role]);

        return ($result['count'] ?? 0) > 0;
    }

    /**
     * Check if user has permission
     */
    private function hasPermission($userId, $permission)
    {
        $result = $this->db->fetchOne("
            SELECT COUNT(*) as count
            FROM permissions p
            JOIN role_permissions rp ON p.id = rp.permission_id
            JOIN user_roles ur ON rp.role_id = ur.role_id
            WHERE ur.user_id = ? AND p.name = ?
            UNION
            SELECT COUNT(*) as count
            FROM permissions p
            JOIN role_permissions rp ON p.id = rp.permission_id
            JOIN user_roles ur ON rp.role_id = ur.role_id
            JOIN group_members gm ON ur.user_id = gm.user_id
            JOIN groups g ON gm.group_id = g.id
            WHERE gm.user_id = ? AND g.is_active = true AND p.name = ?
        ", [$userId, $permission, $userId, $permission]);

        return ($result['count'] ?? 0) > 0;
    }

    /**
     * Get client IP address
     */
    private function getClientIP(Request $request)
    {
        return $request->getClientIp();
    }

    /**
     * Log authentication event
     */
    private function logAuthEvent($event, $userId, Request $request, $extraData = [])
    {
        $this->logger->info('Authentication Event', array_merge([
            'event' => $event,
            'user_id' => $userId,
            'ip_address' => $this->getClientIP($request),
            'user_agent' => $request->getHeader('User-Agent'),
            'path' => $request->getPath(),
            'method' => $request->getMethod()
        ], $extraData));
    }

    /**
     * Configure middleware settings
     */
    public function configure($settings)
    {
        $this->config = array_merge($this->config, $settings);
    }

    /**
     * Optional authentication (doesn't fail if no token)
     */
    public function optional(Request $request, callable $next)
    {
        $token = $this->extractToken($request);

        if ($token) {
            // Try to authenticate, but don't fail if it doesn't work
            try {
                $validation = $this->authManager->validateToken($token);

                if ($validation['valid']) {
                    $request->user = $validation['user'];
                    $request->token_payload = $validation['payload'];
                    $request->scopes = $validation['payload']['scopes'] ?? [];
                }
            } catch (\Exception $e) {
                // Ignore authentication errors for optional auth
            }
        }

        return $next($request);
    }
}
?>
