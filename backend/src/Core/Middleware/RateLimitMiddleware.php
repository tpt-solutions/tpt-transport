<?php
namespace TPT\Core\Middleware;

use TPT\Core\Request;
use TPT\Core\Response;
use TPT\Core\Database;
use TPT\Core\Logger;

/**
 * Rate Limiting Middleware
 * Prevents abuse by limiting request frequency per user/IP
 */
class RateLimitMiddleware
{
    private $db;
    private $logger;
    private $maxRequests;
    private $windowSeconds;

    public function __construct($maxRequests = 100, $windowSeconds = 60)
    {
        $this->db = Database::getInstance();
        $this->logger = new Logger();
        $this->maxRequests = $maxRequests;
        $this->windowSeconds = $windowSeconds;
    }

    /**
     * Handle rate limiting
     */
    public function handle(Request $request, $next)
    {
        $identifier = $this->getIdentifier($request);
        $route = $request->getMethod() . ' ' . $request->getPath();

        // Skip rate limiting for certain routes
        if ($this->shouldSkipRateLimit($route)) {
            return $next($request);
        }

        // Check rate limit
        if (!$this->checkRateLimit($identifier, $route)) {
            $this->logger->warning("Rate limit exceeded for {$identifier} on route {$route}");
            return Response::error('Too many requests. Please try again later.', 429, [
                'Retry-After' => $this->windowSeconds
            ]);
        }

        // Record the request
        $this->recordRequest($identifier, $route);

        return $next($request);
    }

    /**
     * Get unique identifier for rate limiting
     */
    private function getIdentifier(Request $request)
    {
        // Use user ID if authenticated, otherwise IP address
        if (isset($request->user) && isset($request->user['id'])) {
            return 'user:' . $request->user['id'];
        }

        return 'ip:' . $this->getClientIP();
    }

    /**
     * Get client IP address
     */
    private function getClientIP()
    {
        $headers = [
            'HTTP_CF_CONNECTING_IP', // Cloudflare
            'HTTP_X_FORWARDED_FOR',  // Standard proxy
            'HTTP_X_REAL_IP',        // Nginx
            'HTTP_CLIENT_IP',        // Apache
            'REMOTE_ADDR'            // Fallback
        ];

        foreach ($headers as $header) {
            if (!empty($_SERVER[$header])) {
                $ip = $_SERVER[$header];

                // Handle comma-separated IPs (from proxies)
                if (strpos($ip, ',') !== false) {
                    $ip = trim(explode(',', $ip)[0]);
                }

                // Validate IP
                if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
                    return $ip;
                }
            }
        }

        return $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1';
    }

    /**
     * Check if route should skip rate limiting
     */
    private function shouldSkipRateLimit($route)
    {
        $skipRoutes = [
            'GET /api/health',
            'GET /api/docs',
            'OPTIONS', // CORS preflight
        ];

        foreach ($skipRoutes as $skipRoute) {
            if (strpos($route, $skipRoute) === 0) {
                return true;
            }
        }

        return false;
    }

    /**
     * Check if request is within rate limit
     */
    private function checkRateLimit($identifier, $route)
    {
        $windowStart = time() - $this->windowSeconds;

        $count = $this->db->fetchValue("
            SELECT COUNT(*) FROM rate_limits
            WHERE identifier = ? AND route = ? AND created_at >= ?
        ", [$identifier, $route, date('c', $windowStart)]);

        return $count < $this->maxRequests;
    }

    /**
     * Record request for rate limiting
     */
    private function recordRequest($identifier, $route)
    {
        // Clean up old records periodically (1% chance)
        if (rand(1, 100) === 1) {
            $this->cleanupOldRecords();
        }

        try {
            $this->db->insert('rate_limits', [
                'identifier' => $identifier,
                'route' => $route,
                'created_at' => date('c')
            ]);
        } catch (\Exception $e) {
            // Log but don't fail the request
            $this->logger->warning('Failed to record rate limit: ' . $e->getMessage());
        }
    }

    /**
     * Clean up old rate limit records
     */
    private function cleanupOldRecords()
    {
        $cutoff = date('c', time() - ($this->windowSeconds * 2));

        try {
            $this->db->execute("DELETE FROM rate_limits WHERE created_at < ?", [$cutoff]);
            $this->logger->info('Cleaned up old rate limit records');
        } catch (\Exception $e) {
            $this->logger->warning('Failed to cleanup rate limit records: ' . $e->getMessage());
        }
    }

    /**
     * Get rate limit status for an identifier
     */
    public function getRateLimitStatus($identifier, $route)
    {
        $windowStart = time() - $this->windowSeconds;

        $count = $this->db->fetchValue("
            SELECT COUNT(*) FROM rate_limits
            WHERE identifier = ? AND route = ? AND created_at >= ?
        ", [$identifier, $route, date('c', $windowStart)]);

        $remaining = max(0, $this->maxRequests - $count);
        $resetTime = time() + $this->windowSeconds;

        return [
            'limit' => $this->maxRequests,
            'remaining' => $remaining,
            'reset' => $resetTime,
            'retry_after' => $remaining === 0 ? $this->windowSeconds : 0
        ];
    }
}
?>
