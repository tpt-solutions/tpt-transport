<?php
namespace TPT\Core\Cache;

/**
 * Cache Monitoring and Analytics
 * Tracks cache performance, hit/miss ratios, and provides insights
 */
class CacheMonitor
{
    private $cache;
    private $metrics = [
        'total_requests' => 0,
        'cache_hits' => 0,
        'cache_misses' => 0,
        'l1_hits' => 0,
        'l1_misses' => 0,
        'l2_hits' => 0,
        'l2_misses' => 0,
        'errors' => 0,
        'last_reset' => null
    ];

    private $performanceData = [];
    private $alerts = [];

    public function __construct(CacheInterface $cache)
    {
        $this->cache = $cache;
        $this->metrics['last_reset'] = date('c');
    }

    /**
     * Record a cache hit
     */
    public function recordHit(string $key, string $level = 'l2'): void
    {
        $this->metrics['total_requests']++;
        $this->metrics['cache_hits']++;

        if ($level === 'l1') {
            $this->metrics['l1_hits']++;
        } elseif ($level === 'l2') {
            $this->metrics['l2_hits']++;
        }

        $this->performanceData[] = [
            'timestamp' => microtime(true),
            'key' => $key,
            'result' => 'hit',
            'level' => $level
        ];

        // Keep only last 1000 entries for memory efficiency
        if (count($this->performanceData) > 1000) {
            array_shift($this->performanceData);
        }
    }

    /**
     * Record a cache miss
     */
    public function recordMiss(string $key, string $level = 'l2'): void
    {
        $this->metrics['total_requests']++;
        $this->metrics['cache_misses']++;

        if ($level === 'l1') {
            $this->metrics['l1_misses']++;
        } elseif ($level === 'l2') {
            $this->metrics['l2_misses']++;
        }

        $this->performanceData[] = [
            'timestamp' => microtime(true),
            'key' => $key,
            'result' => 'miss',
            'level' => $level
        ];

        // Keep only last 1000 entries for memory efficiency
        if (count($this->performanceData) > 1000) {
            array_shift($this->performanceData);
        }
    }

    /**
     * Record a cache error
     */
    public function recordError(string $operation, string $error): void
    {
        $this->metrics['errors']++;

        $this->performanceData[] = [
            'timestamp' => microtime(true),
            'operation' => $operation,
            'result' => 'error',
            'error' => $error
        ];

        // Check for alert conditions
        $this->checkAlerts();
    }

    /**
     * Get cache hit ratio
     */
    public function getHitRatio(): float
    {
        if ($this->metrics['total_requests'] === 0) {
            return 0.0;
        }

        return round(($this->metrics['cache_hits'] / $this->metrics['total_requests']) * 100, 2);
    }

    /**
     * Get L1 cache hit ratio
     */
    public function getL1HitRatio(): float
    {
        $l1Total = $this->metrics['l1_hits'] + $this->metrics['l1_misses'];
        if ($l1Total === 0) {
            return 0.0;
        }

        return round(($this->metrics['l1_hits'] / $l1Total) * 100, 2);
    }

    /**
     * Get L2 cache hit ratio
     */
    public function getL2HitRatio(): float
    {
        $l2Total = $this->metrics['l2_hits'] + $this->metrics['l2_misses'];
        if ($l2Total === 0) {
            return 0.0;
        }

        return round(($this->metrics['l2_hits'] / $l2Total) * 100, 2);
    }

    /**
     * Get comprehensive cache statistics
     */
    public function getStats(): array
    {
        $cacheStats = $this->cache->getStats();

        return [
            'overall' => [
                'hit_ratio' => $this->getHitRatio(),
                'total_requests' => $this->metrics['total_requests'],
                'cache_hits' => $this->metrics['cache_hits'],
                'cache_misses' => $this->metrics['cache_misses'],
                'error_count' => $this->metrics['errors'],
                'uptime' => $this->getUptime()
            ],
            'l1_cache' => [
                'hit_ratio' => $this->getL1HitRatio(),
                'hits' => $this->metrics['l1_hits'],
                'misses' => $this->metrics['l1_misses']
            ],
            'l2_cache' => [
                'hit_ratio' => $this->getL2HitRatio(),
                'hits' => $this->metrics['l2_hits'],
                'misses' => $this->metrics['l2_misses']
            ],
            'backend' => $cacheStats,
            'performance' => $this->getPerformanceMetrics(),
            'alerts' => $this->alerts,
            'last_reset' => $this->metrics['last_reset']
        ];
    }

    /**
     * Get performance metrics
     */
    private function getPerformanceMetrics(): array
    {
        if (empty($this->performanceData)) {
            return ['average_response_time' => 0, 'throughput' => 0];
        }

        $recentData = array_slice($this->performanceData, -100); // Last 100 operations
        $responseTimes = array_map(function($entry) {
            return $entry['timestamp'];
        }, $recentData);

        $avgResponseTime = 0;
        if (count($responseTimes) > 1) {
            $diffs = [];
            for ($i = 1; $i < count($responseTimes); $i++) {
                $diffs[] = $responseTimes[$i] - $responseTimes[$i - 1];
            }
            $avgResponseTime = array_sum($diffs) / count($diffs);
        }

        return [
            'average_response_time_ms' => round($avgResponseTime * 1000, 2),
            'operations_per_second' => $this->calculateThroughput(),
            'recent_operations' => count($recentData)
        ];
    }

    /**
     * Calculate throughput (operations per second)
     */
    private function calculateThroughput(): float
    {
        if (empty($this->performanceData)) {
            return 0.0;
        }

        $recentData = array_slice($this->performanceData, -100);
        if (count($recentData) < 2) {
            return 0.0;
        }

        $timeSpan = end($recentData)['timestamp'] - $recentData[0]['timestamp'];
        if ($timeSpan <= 0) {
            return 0.0;
        }

        return round(count($recentData) / $timeSpan, 2);
    }

    /**
     * Get system uptime
     */
    private function getUptime(): string
    {
        $startTime = strtotime($this->metrics['last_reset']);
        $uptime = time() - $startTime;

        $days = floor($uptime / 86400);
        $hours = floor(($uptime % 86400) / 3600);
        $minutes = floor(($uptime % 3600) / 60);

        return "{$days}d {$hours}h {$minutes}m";
    }

    /**
     * Check for alert conditions
     */
    private function checkAlerts(): void
    {
        $hitRatio = $this->getHitRatio();

        // Low hit ratio alert
        if ($hitRatio < 50 && $this->metrics['total_requests'] > 100) {
            $this->addAlert('low_hit_ratio', "Cache hit ratio is below 50%: {$hitRatio}%");
        }

        // High error rate alert
        $errorRate = ($this->metrics['errors'] / max(1, $this->metrics['total_requests'])) * 100;
        if ($errorRate > 5) {
            $this->addAlert('high_error_rate', "Cache error rate is above 5%: {$errorRate}%");
        }

        // Cache unavailable alert
        if (!$this->cache->isAvailable()) {
            $this->addAlert('cache_unavailable', 'Cache backend is unavailable');
        }
    }

    /**
     * Add an alert
     */
    private function addAlert(string $type, string $message): void
    {
        $this->alerts[$type] = [
            'message' => $message,
            'timestamp' => date('c'),
            'severity' => $this->getAlertSeverity($type)
        ];

        // Log alert
        error_log("Cache Alert [{$type}]: {$message}");
    }

    /**
     * Get alert severity
     */
    private function getAlertSeverity(string $type): string
    {
        $severities = [
            'cache_unavailable' => 'critical',
            'high_error_rate' => 'warning',
            'low_hit_ratio' => 'info'
        ];

        return $severities[$type] ?? 'info';
    }

    /**
     * Reset metrics
     */
    public function resetMetrics(): void
    {
        $this->metrics = [
            'total_requests' => 0,
            'cache_hits' => 0,
            'cache_misses' => 0,
            'l1_hits' => 0,
            'l1_misses' => 0,
            'l2_hits' => 0,
            'l2_misses' => 0,
            'errors' => 0,
            'last_reset' => date('c')
        ];

        $this->performanceData = [];
        $this->alerts = [];
    }

    /**
     * Get top cache keys by access frequency
     */
    public function getTopKeys(int $limit = 10): array
    {
        $keyCounts = [];
        foreach ($this->performanceData as $entry) {
            $key = $entry['key'] ?? 'unknown';
            $keyCounts[$key] = ($keyCounts[$key] ?? 0) + 1;
        }

        arsort($keyCounts);
        return array_slice($keyCounts, 0, $limit, true);
    }

    /**
     * Export metrics for external monitoring
     */
    public function exportMetrics(): array
    {
        return [
            'cache_hit_ratio' => $this->getHitRatio(),
            'cache_requests_total' => $this->metrics['total_requests'],
            'cache_hits_total' => $this->metrics['cache_hits'],
            'cache_misses_total' => $this->metrics['cache_misses'],
            'cache_errors_total' => $this->metrics['errors'],
            'l1_hit_ratio' => $this->getL1HitRatio(),
            'l2_hit_ratio' => $this->getL2HitRatio(),
            'cache_available' => $this->cache->isAvailable() ? 1 : 0,
            'active_alerts' => count($this->alerts)
        ];
    }

    /**
     * Generate performance report
     */
    public function generateReport(): array
    {
        return [
            'summary' => $this->getStats(),
            'recommendations' => $this->getRecommendations(),
            'top_keys' => $this->getTopKeys(),
            'generated_at' => date('c')
        ];
    }

    /**
     * Get performance recommendations
     */
    private function getRecommendations(): array
    {
        $recommendations = [];
        $hitRatio = $this->getHitRatio();

        if ($hitRatio < 60) {
            $recommendations[] = 'Consider increasing cache TTL for frequently accessed data';
            $recommendations[] = 'Review cache warming strategy to preload hot data';
        }

        if ($this->metrics['errors'] > 10) {
            $recommendations[] = 'Investigate cache backend connectivity issues';
            $recommendations[] = 'Consider implementing circuit breaker pattern for cache operations';
        }

        if (!$this->cache->isAvailable()) {
            $recommendations[] = 'Cache backend is unavailable - check Redis/APC configuration';
        }

        $l1Ratio = $this->getL1HitRatio();
        if ($l1Ratio < 80 && $this->metrics['l1_hits'] + $this->metrics['l1_misses'] > 100) {
            $recommendations[] = 'Consider increasing L1 cache TTL or size';
        }

        return $recommendations;
    }
}
?>
