<?php
namespace TPT\Core;

use TPT\Core\Database;

/**
 * Rate Limiting System
 * Implements multiple rate limiting algorithms with DDoS protection
 */
class RateLimit
{
    private $db;
    private $redis; // For high-performance caching (optional)
    private $policies = [];
    private $logger;

    public function __construct($redis = null)
    {
        $this->db = Database::getInstance();
        $this->redis = $redis;
        $this->logger = new Logger();

        $this->loadPolicies();
    }

    /**
     * Check if request should be allowed
     */
    public function checkLimit($identifier, $route, $method, $userId = null, $userRoles = [])
    {
        // Get applicable policies
        $policies = $this->getApplicablePolicies($route, $method, $userId, $userRoles);

        if (empty($policies)) {
            return ['allowed' => true];
        }

        // Check each policy
        foreach ($policies as $policy) {
            $result = $this->checkPolicy($identifier, $route, $method, $policy);
            if (!$result['allowed']) {
                return $result;
            }
        }

        return ['allowed' => true];
    }

    /**
     * Record a request for rate limiting
     */
    public function recordRequest($identifier, $route, $method, $userAgent = null)
    {
        // Count into the window of every policy that applies, so checkPolicy() reads
        // the same counter it writes. Each window length gets its own row.
        $windows = array_unique(array_map(
            fn($policy) => (int) $policy['window_seconds'],
            $this->getApplicablePolicies($route, $method)
        ));
        if (empty($windows)) {
            return; // no policy applies to this request: nothing to count
        }

        foreach ($windows as $windowSeconds) {
            $this->recordWindow($identifier, $route, $method, $userAgent, $windowSeconds);
        }
    }

    /**
     * Increment the counter for one identifier/route/method window (atomic upsert).
     */
    private function recordWindow($identifier, $route, $method, $userAgent, $windowSeconds)
    {
        $windowStart = $this->getCurrentWindowStart($windowSeconds);
        $windowEnd = $this->getCurrentWindowEnd($windowSeconds);

        $this->db->execute("
            INSERT INTO rate_limits
                (identifier, identifier_type, route, method, window_start, window_end,
                 request_count, last_request_at, user_agent)
            VALUES (?, ?, ?, ?, ?, ?, 1, NOW(), ?)
            ON CONFLICT (identifier, route, method, window_start)
            DO UPDATE SET request_count = rate_limits.request_count + 1,
                          last_request_at = NOW(),
                          user_agent = EXCLUDED.user_agent,
                          updated_at = NOW()
        ", [
            $identifier,
            $this->getIdentifierType($identifier),
            $route,
            $method,
            $windowStart,
            $windowEnd,
            $userAgent,
        ]);
    }

    /**
     * Check if identifier is blocked
     */
    public function isBlocked($identifier)
    {
        // Check IP blocks
        if (filter_var($identifier, FILTER_VALIDATE_IP)) {
            $block = $this->db->fetchOne("
                SELECT * FROM ip_blocks
                WHERE (ip_address = ? OR ? <<= ip_range)
                AND (expires_at IS NULL OR expires_at > NOW())
            ", [$identifier, $identifier]);

            if ($block) {
                // Update hit count
                $this->db->execute("
                    UPDATE ip_blocks
                    SET hit_count = hit_count + 1, last_hit_at = NOW()
                    WHERE id = ?
                ", [$block['id']]);

                return [
                    'blocked' => true,
                    'reason' => $block['reason'],
                    'expires_at' => $block['expires_at']
                ];
            }
        }

        // Check rate limit blocks
        $blocked = $this->db->fetchOne("
            SELECT * FROM rate_limits
            WHERE identifier = ? AND blocked_until > NOW()
        ", [$identifier]);

        if ($blocked) {
            return [
                'blocked' => true,
                'reason' => 'rate_limit_exceeded',
                'expires_at' => $blocked['blocked_until']
            ];
        }

        return ['blocked' => false];
    }

    /**
     * Block an identifier
     */
    public function blockIdentifier($identifier, $reason, $durationMinutes = 60, $blockedBy = null)
    {
        $expiresAt = date('c', strtotime("+{$durationMinutes} minutes"));

        if (filter_var($identifier, FILTER_VALIDATE_IP)) {
            // Block IP
            $this->db->insert('ip_blocks', [
                'ip_address' => $identifier,
                'block_type' => 'automatic',
                'reason' => $reason,
                'severity' => 'medium',
                'blocked_by' => $blockedBy,
                'expires_at' => $expiresAt
            ]);
        } else {
            // Block identifier in rate_limits table
            $this->db->execute("
                UPDATE rate_limits
                SET blocked_until = ?, limit_exceeded = true
                WHERE identifier = ?
            ", [$expiresAt, $identifier]);
        }

        // Log security event
        $this->logSecurityEvent('ip_blocked', $identifier, null, null, null, [
            'reason' => $reason,
            'duration_minutes' => $durationMinutes,
            'blocked_by' => $blockedBy
        ]);
    }

    /**
     * Get rate limit status for an identifier
     */
    public function getStatus($identifier, $route = null, $method = null)
    {
        $conditions = ['identifier = ?'];
        $params = [$identifier];

        if ($route) {
            $conditions[] = 'route = ?';
            $params[] = $route;
        }

        if ($method) {
            $conditions[] = 'method = ?';
            $params[] = $method;
        }

        $whereClause = implode(' AND ', $conditions);

        $records = $this->db->fetchAll("
            SELECT * FROM rate_limits
            WHERE {$whereClause} AND window_start >= ?
            ORDER BY window_start DESC
        ", array_merge($params, [$this->getCurrentWindowStart()]));

        $status = [];
        foreach ($records as $record) {
            $policies = $this->getApplicablePolicies($record['route'], $record['method']);
            foreach ($policies as $policy) {
                $remaining = max(0, $policy['requests_per_window'] - $record['request_count']);
                $status[] = [
                    'route' => $record['route'],
                    'method' => $record['method'],
                    'requests_used' => $record['request_count'],
                    'requests_limit' => $policy['requests_per_window'],
                    'requests_remaining' => $remaining,
                    'window_start' => $record['window_start'],
                    'window_end' => $record['window_end'],
                    'limit_exceeded' => $record['limit_exceeded'],
                    'blocked_until' => $record['blocked_until']
                ];
            }
        }

        return $status;
    }

    /**
     * Clean up old rate limit records
     */
    public function cleanup($daysOld = 7)
    {
        $cutoffDate = date('c', strtotime("-{$daysOld} days"));

        $deleted = $this->db->execute("
            DELETE FROM rate_limits
            WHERE window_end < ?
        ", [$cutoffDate]);

        $this->logger->info('Cleaned up old rate limit records', [
            'records_deleted' => $deleted,
            'cutoff_date' => $cutoffDate
        ]);

        return $deleted;
    }

    /**
     * Load rate limiting policies from database
     */
    private function loadPolicies()
    {
        $rows = $this->db->fetchAll("
            SELECT * FROM rate_limit_policies
            WHERE is_active = true
            ORDER BY priority DESC
        ");

        // PDO returns PostgreSQL TEXT[] columns as '{a,b}' strings
        foreach ($rows as &$row) {
            foreach (['routes', 'methods', 'user_roles'] as $column) {
                $row[$column] = $this->parsePgArray($row[$column] ?? null);
            }
        }
        unset($row);

        $this->policies = $rows;
    }

    /**
     * Convert a PostgreSQL array literal such as {/auth/login,/user/profile} into a PHP array.
     * Values containing commas or spaces must be double-quoted in the literal.
     */
    private function parsePgArray($value)
    {
        if (is_array($value)) {
            return $value;
        }
        if ($value === null) {
            return [];
        }

        $inner = trim((string) $value);
        if ($inner === '' || $inner === '{}') {
            return [];
        }

        $inner = substr($inner, 1, -1); // strip the braces
        return array_map('trim', str_getcsv($inner, ',', '"', ''));
    }

    /**
     * Get applicable policies for a request
     */
    private function getApplicablePolicies($route, $method, $userId = null, $userRoles = [])
    {
        $applicable = [];

        foreach ($this->policies as $policy) {
            if ($this->policyMatches($policy, $route, $method, $userId, $userRoles)) {
                $applicable[] = $policy;
            }
        }

        return $applicable;
    }

    /**
     * Check if a policy matches the request
     */
    private function policyMatches($policy, $route, $method, $userId, $userRoles)
    {
        // Check routes
        if (!empty($policy['routes'])) {
            $routeMatches = false;
            foreach ($policy['routes'] as $policyRoute) {
                if ($this->routeMatches($route, $policyRoute)) {
                    $routeMatches = true;
                    break;
                }
            }
            if (!$routeMatches) {
                return false;
            }
        }

        // Check methods
        if (!empty($policy['methods']) && !in_array($method, $policy['methods'])) {
            return false;
        }

        // Check user roles
        if (!empty($policy['user_roles'])) {
            $roleMatches = false;
            foreach ($userRoles as $userRole) {
                if (in_array($userRole, $policy['user_roles'])) {
                    $roleMatches = true;
                    break;
                }
            }
            if (!$roleMatches) {
                return false;
            }
        }

        return true;
    }

    /**
     * Check if route matches pattern
     */
    private function routeMatches($route, $pattern)
    {
        // Convert pattern to regex
        $pattern = str_replace(['*', '?'], ['.*', '.'], $pattern);
        return preg_match("#^{$pattern}$#", $route);
    }

    /**
     * Check a specific policy
     */
    private function checkPolicy($identifier, $route, $method, $policy)
    {
        $windowStart = $this->getCurrentWindowStart($policy['window_seconds']);

        // Get current request count
        $record = $this->db->fetchOne("
            SELECT * FROM rate_limits
            WHERE identifier = ? AND route = ? AND method = ? AND window_start = ?
        ", [$identifier, $route, $method, $windowStart]);

        $currentCount = $record ? $record['request_count'] : 0;

        // Check if limit exceeded
        if ($currentCount >= $policy['requests_per_window']) {
            // Mark as exceeded and block temporarily
            $blockedUntil = date('c', strtotime('+1 hour'));

            if ($record) {
                $this->db->update('rate_limits',
                    [
                        'limit_exceeded' => true,
                        'blocked_until' => $blockedUntil
                    ],
                    'id = ?',
                    [$record['id']]
                );
            }

            // Log security event
            $this->logSecurityEvent('rate_limit_exceeded', $identifier, null, $route, $method, [
                'policy_name' => $policy['name'],
                'requests_used' => $currentCount,
                'requests_limit' => $policy['requests_per_window'],
                'window_seconds' => $policy['window_seconds']
            ]);

            return [
                'allowed' => false,
                'reason' => 'rate_limit_exceeded',
                'retry_after' => 3600, // 1 hour
                'policy' => $policy['name'],
                'requests_used' => $currentCount,
                'requests_limit' => $policy['requests_per_window']
            ];
        }

        return ['allowed' => true];
    }

    /**
     * Get current window start time
     */
    private function getCurrentWindowStart($windowSeconds = 60)
    {
        $currentTime = time();
        $windowStart = $currentTime - ($currentTime % $windowSeconds);
        return date('c', $windowStart);
    }

    /**
     * Get current window end time
     */
    private function getCurrentWindowEnd($windowSeconds = 60)
    {
        $windowStart = strtotime($this->getCurrentWindowStart($windowSeconds));
        return date('c', $windowStart + $windowSeconds);
    }

    /**
     * Get identifier type
     */
    private function getIdentifierType($identifier)
    {
        if (filter_var($identifier, FILTER_VALIDATE_IP)) {
            return 'ip';
        } elseif (preg_match('/^user:/', $identifier)) {
            return 'user';
        } elseif (preg_match('/^api_key:/', $identifier)) {
            return 'api_key';
        } else {
            return 'device';
        }
    }

    /**
     * Log security event
     */
    private function logSecurityEvent($eventType, $sourceIp, $userId, $route, $method, $details)
    {
        try {
            $this->db->insert('security_events', [
                'event_type' => $eventType,
                'source_ip' => $sourceIp,
                'user_id' => $userId,
                'route' => $route,
                'method' => $method,
                'details' => json_encode($details)
            ]);
        } catch (\Exception $e) {
            // Log error but don't fail the operation
            error_log('Failed to log security event: ' . $e->getMessage());
        }
    }
}
