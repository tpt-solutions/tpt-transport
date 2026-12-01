<?php
namespace TPT\Core\Cache;

/**
 * Cache Interface
 * Defines the contract for cache implementations
 */
interface CacheInterface
{
    /**
     * Get value from cache
     */
    public function get(string $key, $default = null);

    /**
     * Set value in cache
     */
    public function set(string $key, $value, ?int $ttl = null): bool;

    /**
     * Delete value from cache
     */
    public function delete(string $key): bool;

    /**
     * Check if key exists in cache
     */
    public function has(string $key): bool;

    /**
     * Get multiple values from cache
     */
    public function getMultiple(array $keys, $default = null): array;

    /**
     * Set multiple values in cache
     */
    public function setMultiple(array $values, ?int $ttl = null): bool;

    /**
     * Delete multiple values from cache
     */
    public function deleteMultiple(array $keys): bool;

    /**
     * Clear all cache entries
     */
    public function clear(): bool;

    /**
     * Check if cache is available
     */
    public function isAvailable(): bool;

    /**
     * Get cache statistics
     */
    public function getStats(): array;

    /**
     * Warm up cache with frequently accessed data
     */
    public function warmUp(array $keys): bool;

    /**
     * Invalidate cache by pattern
     */
    public function invalidatePattern(string $pattern): bool;

    /**
     * Get cache hit/miss ratio
     */
    public function getHitRatio(): float;
}
