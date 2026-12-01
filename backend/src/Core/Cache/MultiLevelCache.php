<?php
namespace TPT\Core\Cache;

use TPT\Core\CDN\CDNManager;

/**
 * Multi-Level Cache Implementation
 * L1: In-memory cache (APC/APCu)
 * L2: Redis cache
 * L3: CDN cache
 */
class MultiLevelCache implements CacheInterface
{
    private $l1Cache;
    private $l2Cache;
    private $cdnManager;
    private $stats = [
        'l1_hits' => 0,
        'l1_misses' => 0,
        'l2_hits' => 0,
        'l2_misses' => 0,
        'total_requests' => 0
    ];

    public function __construct(?RedisCache $l2Cache = null, ?CDNManager $cdnManager = null)
    {
        // L1 Cache - In-memory (APCu/APC)
        $this->l1Cache = $this->initializeL1Cache();

        // L2 Cache - Redis
        $this->l2Cache = $l2Cache;

        // L3 Cache - CDN
        $this->cdnManager = $cdnManager;
    }

    /**
     * Initialize L1 in-memory cache
     */
    private function initializeL1Cache()
    {
        if (function_exists('apcu_enabled') && apcu_enabled()) {
            return new class {
                public function get($key) { return apcu_fetch($key); }
                public function set($key, $value, $ttl = 0) { return apcu_store($key, $value, $ttl); }
                public function delete($key) { return apcu_delete($key); }
                public function clear() { return apcu_clear_cache(); }
                public function exists($key) { return apcu_exists($key); }
                public function isAvailable() { return true; }
            };
        } elseif (function_exists('apc_enabled') && apc_enabled()) {
            return new class {
                public function get($key) { return apc_fetch($key); }
                public function set($key, $value, $ttl = 0) { return apc_store($key, $value, $ttl); }
                public function delete($key) { return apc_delete($key); }
                public function clear() { return apc_clear_cache(); }
                public function exists($key) { return apc_exists($key); }
                public function isAvailable() { return true; }
            };
        } else {
            // Fallback to simple array-based cache
            return new class {
                private $storage = [];
                public function get($key) { return $this->storage[$key] ?? null; }
                public function set($key, $value, $ttl = 0) {
                    $this->storage[$key] = $value;
                    return true;
                }
                public function delete($key) { unset($this->storage[$key]); return true; }
                public function clear() { $this->storage = []; return true; }
                public function exists($key) { return isset($this->storage[$key]); }
                public function isAvailable() { return true; }
            };
        }
    }

    /**
     * Get value from multi-level cache
     */
    public function get(string $key, $default = null)
    {
        $this->stats['total_requests']++;

        // Try L1 cache first
        $value = $this->l1Cache->get($key);
        if ($value !== null) {
            $this->stats['l1_hits']++;
            return $value;
        }
        $this->stats['l1_misses']++;

        // Try L2 cache
        if ($this->l2Cache && $this->l2Cache->isAvailable()) {
            $value = $this->l2Cache->get($key);
            if ($value !== null) {
                $this->stats['l2_hits']++;
                // Store in L1 for faster future access
                $this->l1Cache->set($key, $value, 300); // 5 minutes in L1
                return $value;
            }
            $this->stats['l2_misses']++;
        }

        return $default;
    }

    /**
     * Set value in multi-level cache
     */
    public function set(string $key, $value, ?int $ttl = null): bool
    {
        $ttl = $ttl ?? CACHE_TTL;

        // Set in L1 cache
        $l1Result = $this->l1Cache->set($key, $value, min($ttl, 300)); // Max 5 minutes in L1

        // Set in L2 cache
        $l2Result = true;
        if ($this->l2Cache && $this->l2Cache->isAvailable()) {
            $l2Result = $this->l2Cache->set($key, $value, $ttl);
        }

        return $l1Result && $l2Result;
    }

    /**
     * Delete value from multi-level cache
     */
    public function delete(string $key): bool
    {
        // Delete from L1
        $l1Result = $this->l1Cache->delete($key);

        // Delete from L2
        $l2Result = true;
        if ($this->l2Cache && $this->l2Cache->isAvailable()) {
            $l2Result = $this->l2Cache->delete($key);
        }

        // Invalidate CDN cache if applicable
        if ($this->cdnManager && $this->isCDNCacheable($key)) {
            $this->cdnManager->invalidate($key);
        }

        return $l1Result && $l2Result;
    }

    /**
     * Check if key exists in cache
     */
    public function has(string $key): bool
    {
        return $this->l1Cache->exists($key) ||
               ($this->l2Cache && $this->l2Cache->isAvailable() && $this->l2Cache->has($key));
    }

    /**
     * Get multiple values from cache
     */
    public function getMultiple(array $keys, $default = null): array
    {
        $results = [];
        foreach ($keys as $key) {
            $results[$key] = $this->get($key, $default);
        }
        return $results;
    }

    /**
     * Set multiple values in cache
     */
    public function setMultiple(array $values, ?int $ttl = null): bool
    {
        $ttl = $ttl ?? CACHE_TTL;
        $success = true;

        foreach ($values as $key => $value) {
            if (!$this->set($key, $value, $ttl)) {
                $success = false;
            }
        }

        return $success;
    }

    /**
     * Delete multiple values from cache
     */
    public function deleteMultiple(array $keys): bool
    {
        $success = true;
        foreach ($keys as $key) {
            if (!$this->delete($key)) {
                $success = false;
            }
        }
        return $success;
    }

    /**
     * Clear all cache entries
     */
    public function clear(): bool
    {
        // Clear L1
        $l1Result = $this->l1Cache->clear();

        // Clear L2
        $l2Result = true;
        if ($this->l2Cache && $this->l2Cache->isAvailable()) {
            $l2Result = $this->l2Cache->clear();
        }

        return $l1Result && $l2Result;
    }

    /**
     * Check if cache is available
     */
    public function isAvailable(): bool
    {
        return $this->l1Cache->isAvailable() ||
               ($this->l2Cache && $this->l2Cache->isAvailable());
    }

    /**
     * Get cache statistics
     */
    public function getStats(): array
    {
        $stats = $this->stats;

        // Add L2 stats if available
        if ($this->l2Cache && $this->l2Cache->isAvailable()) {
            $l2Stats = $this->l2Cache->getStats();
            $stats = array_merge($stats, ['l2_' . key($l2Stats) => current($l2Stats)]);
        }

        return $stats;
    }

    /**
     * Warm up cache with frequently accessed data
     */
    public function warmUp(array $keys): bool
    {
        // This would typically load frequently accessed data
        // For now, just ensure the keys are in cache
        foreach ($keys as $key) {
            if (!$this->has($key)) {
                // Could implement logic to fetch from database and cache
                // For now, just mark as warmed
            }
        }
        return true;
    }

    /**
     * Invalidate cache by pattern
     */
    public function invalidatePattern(string $pattern): bool
    {
        // For Redis, we can use KEYS command to find matching keys
        if ($this->l2Cache && $this->l2Cache->isAvailable()) {
            try {
                // This is a simplified implementation
                // In production, you'd want to use Redis SCAN for better performance
                $redis = new \Redis();
                $redis->connect(REDIS_HOST, REDIS_PORT);
                $keys = $redis->keys($pattern);

                if (!empty($keys)) {
                    $redis->del($keys);
                }

                // Also clear L1 cache (simplified - in production you'd track L1 keys)
                $this->l1Cache->clear();

                return true;
            } catch (\Exception $e) {
                error_log('Cache pattern invalidation failed: ' . $e->getMessage());
                return false;
            }
        }

        // Fallback: clear all caches
        return $this->clear();
    }

    /**
     * Get cache hit/miss ratio
     */
    public function getHitRatio(): float
    {
        if ($this->stats['total_requests'] === 0) {
            return 0.0;
        }

        $totalHits = $this->stats['l1_hits'] + $this->stats['l2_hits'];
        return round($totalHits / $this->stats['total_requests'], 4);
    }

    /**
     * Check if key should be cached in CDN
     */
    private function isCDNCacheable(string $key): bool
    {
        // Define patterns for CDN-cacheable content
        $cdnPatterns = [
            '/api/routes',
            '/api/fares',
            '/static/',
            '/assets/'
        ];

        foreach ($cdnPatterns as $pattern) {
            if (strpos($key, $pattern) !== false) {
                return true;
            }
        }

        return false;
    }
}
?>
