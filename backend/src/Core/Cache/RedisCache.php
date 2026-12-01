<?php
namespace TPT\Core\Cache;

use Redis;
use RedisException;

/**
 * Redis Cache Implementation
 * Provides caching functionality with Redis backend
 */
class RedisCache implements CacheInterface
{
    private $redis;
    private $prefix;
    private $defaultTtl;

    public function __construct($host = 'localhost', $port = 6379, $password = null, $database = 0)
    {
        $this->redis = new Redis();
        $this->prefix = 'tpt:';
        $this->defaultTtl = 3600; // 1 hour

        try {
            $this->redis->connect($host, $port);
            if ($password) {
                $this->redis->auth($password);
            }
            $this->redis->select($database);

            // Test connection
            $this->redis->ping();

        } catch (RedisException $e) {
            // Log error but don't fail - cache should be optional
            error_log('Redis connection failed: ' . $e->getMessage());
            $this->redis = null;
        }
    }

    /**
     * Check if Redis is available
     */
    public function isAvailable(): bool
    {
        return $this->redis !== null;
    }

    /**
     * Get value from cache
     */
    public function get(string $key, $default = null)
    {
        if (!$this->isAvailable()) {
            return $default;
        }

        try {
            $value = $this->redis->get($this->prefix . $key);
            if ($value === false) {
                return $default;
            }

            return json_decode($value, true);
        } catch (RedisException $e) {
            error_log('Redis get error: ' . $e->getMessage());
            return $default;
        }
    }

    /**
     * Set value in cache
     */
    public function set(string $key, $value, ?int $ttl = null): bool
    {
        if (!$this->isAvailable()) {
            return false;
        }

        try {
            $ttl = $ttl ?? $this->defaultTtl;
            $serialized = json_encode($value);

            return $this->redis->setex($this->prefix . $key, $ttl, $serialized);
        } catch (RedisException $e) {
            error_log('Redis set error: ' . $e->getMessage());
            return false;
        }
    }

    /**
     * Delete value from cache
     */
    public function delete(string $key): bool
    {
        if (!$this->isAvailable()) {
            return false;
        }

        try {
            return $this->redis->del($this->prefix . $key) > 0;
        } catch (RedisException $e) {
            error_log('Redis delete error: ' . $e->getMessage());
            return false;
        }
    }

    /**
     * Check if key exists in cache
     */
    public function has(string $key): bool
    {
        if (!$this->isAvailable()) {
            return false;
        }

        try {
            return $this->redis->exists($this->prefix . $key);
        } catch (RedisException $e) {
            error_log('Redis exists error: ' . $e->getMessage());
            return false;
        }
    }

    /**
     * Get multiple values from cache
     */
    public function getMultiple(array $keys, $default = null): array
    {
        if (!$this->isAvailable()) {
            return array_fill_keys($keys, $default);
        }

        try {
            $prefixedKeys = array_map(function($key) {
                return $this->prefix . $key;
            }, $keys);

            $values = $this->redis->mget($prefixedKeys);
            $result = [];

            foreach ($keys as $index => $key) {
                $value = $values[$index];
                $result[$key] = ($value === false) ? $default : json_decode($value, true);
            }

            return $result;
        } catch (RedisException $e) {
            error_log('Redis mget error: ' . $e->getMessage());
            return array_fill_keys($keys, $default);
        }
    }

    /**
     * Set multiple values in cache
     */
    public function setMultiple(array $values, ?int $ttl = null): bool
    {
        if (!$this->isAvailable()) {
            return false;
        }

        try {
            $ttl = $ttl ?? $this->defaultTtl;
            $serialized = [];

            foreach ($values as $key => $value) {
                $serialized[$this->prefix . $key] = json_encode($value);
            }

            // Use pipeline for atomic operation
            $pipeline = $this->redis->pipeline();
            foreach ($serialized as $key => $value) {
                $pipeline->setex($key, $ttl, $value);
            }

            $pipeline->exec();
            return true;
        } catch (RedisException $e) {
            error_log('Redis mset error: ' . $e->getMessage());
            return false;
        }
    }

    /**
     * Delete multiple values from cache
     */
    public function deleteMultiple(array $keys): bool
    {
        if (!$this->isAvailable()) {
            return false;
        }

        try {
            $prefixedKeys = array_map(function($key) {
                return $this->prefix . $key;
            }, $keys);

            return $this->redis->del($prefixedKeys) > 0;
        } catch (RedisException $e) {
            error_log('Redis del error: ' . $e->getMessage());
            return false;
        }
    }

    /**
     * Clear all cache entries
     */
    public function clear(): bool
    {
        if (!$this->isAvailable()) {
            return false;
        }

        try {
            // Delete all keys with our prefix
            $keys = $this->redis->keys($this->prefix . '*');
            if (!empty($keys)) {
                return $this->redis->del($keys) > 0;
            }
            return true;
        } catch (RedisException $e) {
            error_log('Redis clear error: ' . $e->getMessage());
            return false;
        }
    }

    /**
     * Get cache statistics
     */
    public function getStats(): array
    {
        if (!$this->isAvailable()) {
            return ['available' => false];
        }

        try {
            $info = $this->redis->info();
            $keys = $this->redis->keys($this->prefix . '*');

            return [
                'available' => true,
                'total_keys' => count($keys),
                'used_memory' => $info['used_memory_human'] ?? 'unknown',
                'connected_clients' => $info['connected_clients'] ?? 'unknown',
                'uptime_days' => $info['uptime_in_days'] ?? 'unknown'
            ];
        } catch (RedisException $e) {
            return ['available' => false, 'error' => $e->getMessage()];
        }
    }

    /**
     * Set default TTL
     */
    public function setDefaultTtl(int $ttl): void
    {
        $this->defaultTtl = $ttl;
    }

    /**
     * Get default TTL
     */
    public function getDefaultTtl(): int
    {
        return $this->defaultTtl;
    }

    /**
     * Set key prefix
     */
    public function setPrefix(string $prefix): void
    {
        $this->prefix = $prefix;
    }

    /**
     * Get key prefix
     */
    public function getPrefix(): string
    {
        return $this->prefix;
    }

    /**
     * Increment numeric value
     */
    public function increment(string $key, int $value = 1): int
    {
        if (!$this->isAvailable()) {
            return 0;
        }

        try {
            return $this->redis->incrby($this->prefix . $key, $value);
        } catch (RedisException $e) {
            error_log('Redis increment error: ' . $e->getMessage());
            return 0;
        }
    }

    /**
     * Decrement numeric value
     */
    public function decrement(string $key, int $value = 1): int
    {
        if (!$this->isAvailable()) {
            return 0;
        }

        try {
            return $this->redis->decrby($this->prefix . $key, $value);
        } catch (RedisException $e) {
            error_log('Redis decrement error: ' . $e->getMessage());
            return 0;
        }
    }

    /**
     * Set expiration time for key
     */
    public function expire(string $key, int $ttl): bool
    {
        if (!$this->isAvailable()) {
            return false;
        }

        try {
            return $this->redis->expire($this->prefix . $key, $ttl);
        } catch (RedisException $e) {
            error_log('Redis expire error: ' . $e->getMessage());
            return false;
        }
    }

    /**
     * Get time to live for key
     */
    public function ttl(string $key): int
    {
        if (!$this->isAvailable()) {
            return -1;
        }

        try {
            return $this->redis->ttl($this->prefix . $key);
        } catch (RedisException $e) {
            error_log('Redis ttl error: ' . $e->getMessage());
            return -1;
        }
    }

    /**
     * Warm up cache with frequently accessed data
     */
    public function warmUp(array $keys): bool
    {
        // For Redis, warming up means ensuring keys exist
        // In a real implementation, this would fetch data from database
        // For now, just return true
        return true;
    }

    /**
     * Invalidate cache by pattern
     */
    public function invalidatePattern(string $pattern): bool
    {
        if (!$this->isAvailable()) {
            return false;
        }

        try {
            $keys = $this->redis->keys($this->prefix . $pattern);
            if (!empty($keys)) {
                return $this->redis->del($keys) > 0;
            }
            return true;
        } catch (RedisException $e) {
            error_log('Redis pattern invalidation error: ' . $e->getMessage());
            return false;
        }
    }

    /**
     * Get cache hit/miss ratio
     */
    public function getHitRatio(): float
    {
        // Redis doesn't provide built-in hit/miss statistics
        // This would require additional tracking
        // For now, return a placeholder
        return 0.0;
    }
}
