<?php
namespace TPT\Core\Cache;

/**
 * Cache Invalidation Strategies
 * Handles intelligent cache invalidation for real-time data
 */
class CacheInvalidator
{
    private $cache;
    private $patterns;

    public function __construct(CacheInterface $cache)
    {
        $this->cache = $cache;
        $this->patterns = $this->defineInvalidationPatterns();
    }

    /**
     * Define cache invalidation patterns
     */
    private function defineInvalidationPatterns(): array
    {
        return [
            'user' => [
                'patterns' => ['user:*', 'users:*', 'stats:users'],
                'related' => ['groups:*', 'trips:*']
            ],
            'trip' => [
                'patterns' => ['trip:*', 'trips:*', 'analytics:*'],
                'related' => ['user:*', 'routes:*']
            ],
            'route' => [
                'patterns' => ['route:*', 'routes:*', 'fares:*'],
                'related' => ['trips:*']
            ],
            'fare' => [
                'patterns' => ['fare:*', 'fares:*'],
                'related' => ['routes:*', 'trips:*']
            ],
            'payment' => [
                'patterns' => ['payment:*', 'payments:*', 'balance:*'],
                'related' => ['user:*', 'analytics:*']
            ],
            'group' => [
                'patterns' => ['group:*', 'groups:*'],
                'related' => ['user:*', 'balance:*']
            ],
            'system' => [
                'patterns' => ['config:*', 'system:*'],
                'related' => []
            ]
        ];
    }

    /**
     * Invalidate cache for a specific entity type and ID
     */
    public function invalidateEntity(string $entityType, $entityId = null): bool
    {
        if (!isset($this->patterns[$entityType])) {
            return false;
        }

        $patterns = $this->patterns[$entityType];

        try {
            // Invalidate direct patterns
            foreach ($patterns['patterns'] as $pattern) {
                if ($entityId !== null) {
                    // Invalidate specific entity
                    $this->cache->delete("{$entityType}:{$entityId}");
                    $this->cache->invalidatePattern($pattern);
                } else {
                    // Invalidate all entities of this type
                    $this->cache->invalidatePattern($pattern);
                }
            }

            // Invalidate related patterns
            foreach ($patterns['related'] as $relatedPattern) {
                $this->cache->invalidatePattern($relatedPattern);
            }

            // Log invalidation
            $this->logInvalidation($entityType, $entityId);

            return true;
        } catch (\Exception $e) {
            error_log("Cache invalidation failed for {$entityType}:{$entityId} - " . $e->getMessage());
            return false;
        }
    }

    /**
     * Invalidate cache for multiple entities
     */
    public function invalidateEntities(array $entities): bool
    {
        $success = true;
        foreach ($entities as $entity) {
            $entityType = $entity['type'] ?? null;
            $entityId = $entity['id'] ?? null;

            if ($entityType && !$this->invalidateEntity($entityType, $entityId)) {
                $success = false;
            }
        }
        return $success;
    }

    /**
     * Invalidate cache by custom pattern
     */
    public function invalidateByPattern(string $pattern): bool
    {
        try {
            return $this->cache->invalidatePattern($pattern);
        } catch (\Exception $e) {
            error_log("Pattern invalidation failed for {$pattern} - " . $e->getMessage());
            return false;
        }
    }

    /**
     * Invalidate cache for real-time updates
     */
    public function invalidateForRealTime(string $eventType, array $eventData): bool
    {
        $invalidations = $this->getInvalidationsForEvent($eventType, $eventData);

        if (empty($invalidations)) {
            return true;
        }

        return $this->invalidateEntities($invalidations);
    }

    /**
     * Get invalidation rules for specific events
     */
    private function getInvalidationsForEvent(string $eventType, array $eventData): array
    {
        $invalidations = [];

        switch ($eventType) {
            case 'trip_created':
            case 'trip_updated':
            case 'trip_completed':
                $invalidations[] = ['type' => 'trip', 'id' => $eventData['trip_id'] ?? null];
                $invalidations[] = ['type' => 'user', 'id' => $eventData['user_id'] ?? null];
                $invalidations[] = ['type' => 'analytics'];
                break;

            case 'user_balance_updated':
                $invalidations[] = ['type' => 'user', 'id' => $eventData['user_id'] ?? null];
                $invalidations[] = ['type' => 'payment'];
                break;

            case 'route_updated':
                $invalidations[] = ['type' => 'route', 'id' => $eventData['route_id'] ?? null];
                $invalidations[] = ['type' => 'fare'];
                break;

            case 'fare_updated':
                $invalidations[] = ['type' => 'fare', 'id' => $eventData['fare_id'] ?? null];
                $invalidations[] = ['type' => 'route'];
                break;

            case 'group_updated':
                $invalidations[] = ['type' => 'group', 'id' => $eventData['group_id'] ?? null];
                $invalidations[] = ['type' => 'user'];
                break;

            case 'system_config_updated':
                $invalidations[] = ['type' => 'system'];
                break;

            case 'bulk_data_updated':
                // Invalidate multiple entity types
                $types = $eventData['types'] ?? [];
                foreach ($types as $type) {
                    $invalidations[] = ['type' => $type];
                }
                break;
        }

        return $invalidations;
    }

    /**
     * Schedule deferred invalidation
     */
    public function scheduleInvalidation(string $entityType, $entityId = null, int $delaySeconds = 0): bool
    {
        if ($delaySeconds <= 0) {
            return $this->invalidateEntity($entityType, $entityId);
        }

        // In a real implementation, this would use a job queue
        // For now, we'll simulate with a simple approach
        $jobData = [
            'type' => 'cache_invalidation',
            'entity_type' => $entityType,
            'entity_id' => $entityId,
            'scheduled_at' => time() + $delaySeconds
        ];

        // Store in cache for processing
        $key = "scheduled_invalidation:" . uniqid();
        return $this->cache->set($key, $jobData, $delaySeconds + 60);
    }

    /**
     * Process scheduled invalidations
     */
    public function processScheduledInvalidations(): int
    {
        // In a real implementation, this would be called by a cron job or queue worker
        // For now, return 0 processed
        return 0;
    }

    /**
     * Get invalidation statistics
     */
    public function getInvalidationStats(): array
    {
        return [
            'supported_entity_types' => array_keys($this->patterns),
            'cache_backend' => $this->cache->isAvailable() ? 'available' : 'unavailable',
            'last_invalidation' => date('c')
        ];
    }

    /**
     * Log cache invalidation
     */
    private function logInvalidation(string $entityType, $entityId = null): void
    {
        $logData = [
            'timestamp' => date('c'),
            'entity_type' => $entityType,
            'entity_id' => $entityId,
            'action' => 'cache_invalidated'
        ];

        error_log('Cache invalidation: ' . json_encode($logData));
    }

    /**
     * Invalidate cache for maintenance
     */
    public function invalidateForMaintenance(): bool
    {
        try {
            // Clear all application caches but preserve system caches
            $patterns = [
                'user:*',
                'trip:*',
                'route:*',
                'fare:*',
                'payment:*',
                'group:*',
                'analytics:*'
            ];

            foreach ($patterns as $pattern) {
                $this->cache->invalidatePattern($pattern);
            }

            error_log('Cache invalidated for maintenance');
            return true;
        } catch (\Exception $e) {
            error_log('Maintenance cache invalidation failed: ' . $e->getMessage());
            return false;
        }
    }

    /**
     * Warm up cache after invalidation
     */
    public function warmUpAfterInvalidation(string $entityType): bool
    {
        // This would trigger cache warming for the invalidated entity type
        // For now, just log the intention
        error_log("Cache warming triggered for {$entityType} after invalidation");
        return true;
    }
}
?>
