<?php
namespace TPT\Core\Middleware;

use TPT\Core\Request;
use TPT\Core\Response;
use TPT\Core\Database;
use TPT\Core\RateLimit;

/**
 * DDoS Protection Middleware
 * Detects and mitigates DDoS attacks using multiple strategies
 */
class DDoSMiddleware
{
    private $db;
    private $rateLimit;
    private $logger;
    private $config;

    // DDoS detection thresholds
    private $ddosThresholds = [
        'requests_per_minute' => 1000,
        'requests_per_second' => 50,
        'unique_ips_per_minute' => 500,
        'error_rate_threshold' => 0.8, // 80% error rate
        'suspicious_patterns' => [
            'user_agent_variety' => 10, // Max different user agents per IP per minute
            'path_diversity' => 20, // Max different paths per IP per minute
        ]
    ];

    public function __construct()
    {
        $this->db = Database::getInstance();
        $this->rateLimit = new RateLimit();
        $this->logger = new \TPT\Core\Logger();

        $this->config = [
            'enable_ddos_protection' => true,
            'auto_block_duration' => 3600, // 1 hour
            'alert_threshold' => 100, // Alert when this many requests exceed threshold
            'whitelist_ips' => [], // IPs to never block
            'blacklist_ips' => [] // IPs to always block
        ];
    }

    /**
     * Handle incoming request
     */
    public function handle(Request $request, callable $next)
    {
        if (!$this->config['enable_ddos_protection']) {
            return $next($request);
        }

        $clientIp = $request->getClientIp();
        $userAgent = $request->getHeader('User-Agent');
        $route = $request->getPath();
        $method = $request->getMethod();

        // Check whitelist/blacklist first
        if ($this->isBlacklisted($clientIp)) {
            return $this->blockResponse('IP address is blacklisted');
        }

        if ($this->isWhitelisted($clientIp)) {
            return $next($request);
        }

        // Check if IP is already blocked
        $blocked = $this->rateLimit->isBlocked($clientIp);
        if ($blocked['blocked']) {
            return $this->blockResponse('IP address is temporarily blocked', $blocked['expires_at']);
        }

        // Perform DDoS detection
        $ddosCheck = $this->detectDDoS($clientIp, $route, $method, $userAgent);
        if ($ddosCheck['is_attack']) {
            $this->mitigateAttack($ddosCheck, $clientIp, $route, $method);
            return $this->blockResponse('Suspicious activity detected');
        }

        // Check rate limits
        $identifier = $this->getRequestIdentifier($request);
        $rateLimitCheck = $this->rateLimit->checkLimit(
            $identifier,
            $route,
            $method,
            $request->user['id'] ?? null,
            $request->user['roles'] ?? []
        );

        if (!$rateLimitCheck['allowed']) {
            // Record the violation
            $this->recordViolation($clientIp, $route, $method, 'rate_limit_exceeded', $rateLimitCheck);

            // Check if this triggers DDoS mitigation
            if ($this->shouldTriggerMitigation($clientIp)) {
                $this->triggerDDoSMitigation($clientIp);
            }

            return Response::error('Rate limit exceeded', 429, [
                'retry_after' => $rateLimitCheck['retry_after'] ?? 60,
                'limit' => $rateLimitCheck['requests_limit'] ?? null,
                'remaining' => $rateLimitCheck['requests_remaining'] ?? null
            ]);
        }

        // Record the request for monitoring
        $this->rateLimit->recordRequest($identifier, $route, $method, $userAgent);

        // Add DDoS protection headers
        $response = $next($request);

        if ($response instanceof Response) {
            $response->setHeader('X-RateLimit-Remaining', $rateLimitCheck['requests_remaining'] ?? 'unknown');
            $response->setHeader('X-DDoS-Protection', 'enabled');
        }

        return $response;
    }

    /**
     * Detect potential DDoS attacks
     */
    private function detectDDoS($clientIp, $route, $method, $userAgent)
    {
        $now = time();
        $oneMinuteAgo = $now - 60;
        $oneSecondAgo = $now - 1;

        // Check requests per minute
        $requestsPerMinute = $this->db->fetchOne("
            SELECT COUNT(*) as count
            FROM rate_limits
            WHERE identifier = ? AND last_request_at >= ?
        ", [$clientIp, date('c', $oneMinuteAgo)]);

        if (($requestsPerMinute['count'] ?? 0) > $this->ddosThresholds['requests_per_minute']) {
            return [
                'is_attack' => true,
                'attack_type' => 'http_flood',
                'severity' => 'high',
                'evidence' => [
                    'requests_per_minute' => $requestsPerMinute['count'],
                    'threshold' => $this->ddosThresholds['requests_per_minute']
                ]
            ];
        }

        // Check requests per second
        $requestsPerSecond = $this->db->fetchOne("
            SELECT COUNT(*) as count
            FROM rate_limits
            WHERE identifier = ? AND last_request_at >= ?
        ", [$clientIp, date('c', $oneSecondAgo)]);

        if (($requestsPerSecond['count'] ?? 0) > $this->ddosThresholds['requests_per_second']) {
            return [
                'is_attack' => true,
                'attack_type' => 'burst_flood',
                'severity' => 'critical',
                'evidence' => [
                    'requests_per_second' => $requestsPerSecond['count'],
                    'threshold' => $this->ddosThresholds['requests_per_second']
                ]
            ];
        }

        // Check user agent variety (potential botnet)
        $userAgentVariety = $this->db->fetchOne("
            SELECT COUNT(DISTINCT user_agent) as variety
            FROM rate_limits
            WHERE identifier = ? AND last_request_at >= ?
        ", [$clientIp, date('c', $oneMinuteAgo)]);

        if (($userAgentVariety['variety'] ?? 0) > $this->ddosThresholds['suspicious_patterns']['user_agent_variety']) {
            return [
                'is_attack' => true,
                'attack_type' => 'botnet_suspected',
                'severity' => 'medium',
                'evidence' => [
                    'user_agent_variety' => $userAgentVariety['variety'],
                    'threshold' => $this->ddosThresholds['suspicious_patterns']['user_agent_variety']
                ]
            ];
        }

        // Check path diversity (scanning attack)
        $pathDiversity = $this->db->fetchOne("
            SELECT COUNT(DISTINCT route) as diversity
            FROM rate_limits
            WHERE identifier = ? AND last_request_at >= ?
        ", [$clientIp, date('c', $oneMinuteAgo)]);

        if (($pathDiversity['diversity'] ?? 0) > $this->ddosThresholds['suspicious_patterns']['path_diversity']) {
            return [
                'is_attack' => true,
                'attack_type' => 'scanning_attack',
                'severity' => 'low',
                'evidence' => [
                    'path_diversity' => $pathDiversity['diversity'],
                    'threshold' => $this->ddosThresholds['suspicious_patterns']['path_diversity']
                ]
            ];
        }

        // Check for slowloris attack patterns
        $slowRequests = $this->db->fetchOne("
            SELECT COUNT(*) as count
            FROM rate_limits
            WHERE identifier = ? AND last_request_at >= ?
            AND user_agent LIKE '%Mozilla/%' AND LENGTH(user_agent) > 200
        ", [$clientIp, date('c', $oneMinuteAgo)]);

        if (($slowRequests['count'] ?? 0) > 10) {
            return [
                'is_attack' => true,
                'attack_type' => 'slowloris_suspected',
                'severity' => 'medium',
                'evidence' => [
                    'slow_requests' => $slowRequests['count']
                ]
            ];
        }

        return ['is_attack' => false];
    }

    /**
     * Mitigate detected attack
     */
    private function mitigateAttack($attackInfo, $clientIp, $route, $method)
    {
        // Log the attack
        $this->db->insert('ddos_attacks', [
            'attack_type' => $attackInfo['attack_type'],
            'severity' => $attackInfo['severity'],
            'source_ips' => [$clientIp],
            'target_routes' => [$route],
            'attack_signature' => json_encode($attackInfo['evidence']),
            'mitigation_actions' => json_encode([
                'action' => 'auto_block',
                'duration_minutes' => $this->config['auto_block_duration'] / 60
            ])
        ]);

        // Block the IP
        $this->rateLimit->blockIdentifier(
            $clientIp,
            $attackInfo['attack_type'],
            $this->config['auto_block_duration'] / 60
        );

        // Log security event
        $this->logSecurityEvent('ddos_detected', $clientIp, null, $route, $method, $attackInfo);

        $this->logger->warning('DDoS attack detected and mitigated', [
            'attack_type' => $attackInfo['attack_type'],
            'client_ip' => $clientIp,
            'severity' => $attackInfo['severity'],
            'evidence' => $attackInfo['evidence']
        ]);
    }

    /**
     * Check if mitigation should be triggered
     */
    private function shouldTriggerMitigation($clientIp)
    {
        $recentViolations = $this->db->fetchOne("
            SELECT COUNT(*) as count
            FROM security_events
            WHERE source_ip = ? AND event_type = 'rate_limit_exceeded'
            AND detected_at >= NOW() - INTERVAL '5 minutes'
        ", [$clientIp]);

        return ($recentViolations['count'] ?? 0) >= $this->config['alert_threshold'];
    }

    /**
     * Trigger DDoS mitigation for an IP
     */
    private function triggerDDoSMitigation($clientIp)
    {
        // Implement additional mitigation strategies
        // This could include:
        // - Adding to firewall rules
        // - Enabling CAPTCHA challenges
        // - Implementing request throttling
        // - Sending alerts to administrators

        $this->logger->critical('DDoS mitigation triggered', [
            'client_ip' => $clientIp,
            'timestamp' => date('c')
        ]);

        // For now, just block the IP for a longer duration
        $this->rateLimit->blockIdentifier($clientIp, 'ddos_mitigation', 1440); // 24 hours
    }

    /**
     * Record a violation
     */
    private function recordViolation($clientIp, $route, $method, $violationType, $details)
    {
        $this->db->insert('security_events', [
            'event_type' => $violationType,
            'source_ip' => $clientIp,
            'route' => $route,
            'method' => $method,
            'details' => json_encode($details)
        ]);
    }

    /**
     * Get request identifier for rate limiting
     */
    private function getRequestIdentifier(Request $request)
    {
        $clientIp = $request->getClientIp();
        $userId = $request->user['id'] ?? null;

        // Use user ID if authenticated, otherwise IP
        if ($userId) {
            return "user:{$userId}";
        }

        return $clientIp;
    }

    /**
     * Check if IP is whitelisted
     */
    private function isWhitelisted($ip)
    {
        return in_array($ip, $this->config['whitelist_ips']);
    }

    /**
     * Check if IP is blacklisted
     */
    private function isBlacklisted($ip)
    {
        return in_array($ip, $this->config['blacklist_ips']);
    }

    /**
     * Return block response
     */
    private function blockResponse($message, $retryAfter = null)
    {
        $response = Response::error($message, 429);

        if ($retryAfter) {
            $response->setHeader('Retry-After', $retryAfter);
        }

        $response->setHeader('X-DDoS-Protection', 'blocked');

        return $response;
    }

    /**
     * Log security event
     */
    private function logSecurityEvent($eventType, $sourceIp, $userId, $route, $method, $details)
    {
        try {
            $this->db->insert('security_events', [
                'event_type' => $eventType,
                'severity' => $details['severity'] ?? 'medium',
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

    /**
     * Get DDoS statistics
     */
    public function getDDoSStats($hours = 24)
    {
        $stats = [];

        // Attacks detected
        $attacks = $this->db->fetchAll("
            SELECT attack_type, severity, COUNT(*) as count
            FROM ddos_attacks
            WHERE detected_at >= NOW() - INTERVAL '{$hours} hours'
            GROUP BY attack_type, severity
        ");

        $stats['attacks_detected'] = $attacks;

        // IPs blocked
        $blockedIps = $this->db->fetchOne("
            SELECT COUNT(*) as count
            FROM ip_blocks
            WHERE blocked_at >= NOW() - INTERVAL '{$hours} hours'
        ");

        $stats['ips_blocked'] = $blockedIps['count'] ?? 0;

        // Security events
        $events = $this->db->fetchAll("
            SELECT event_type, COUNT(*) as count
            FROM security_events
            WHERE detected_at >= NOW() - INTERVAL '{$hours} hours'
            GROUP BY event_type
        ");

        $stats['security_events'] = $events;

        return $stats;
    }

    /**
     * Clean up old DDoS data
     */
    public function cleanup($daysOld = 30)
    {
        $cutoffDate = date('c', strtotime("-{$daysOld} days"));

        $tables = ['ddos_attacks', 'security_events', 'ip_blocks'];
        $totalDeleted = 0;

        foreach ($tables as $table) {
            $deleted = $this->db->execute("
                DELETE FROM {$table}
                WHERE created_at < ?
            ", [$cutoffDate]);
            $totalDeleted += $deleted;
        }

        $this->logger->info('Cleaned up old DDoS data', [
            'records_deleted' => $totalDeleted,
            'cutoff_date' => $cutoffDate
        ]);

        return $totalDeleted;
    }
}
