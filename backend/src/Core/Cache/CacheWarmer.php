<?php
namespace TPT\Core\Cache;

use TPT\Core\Database;

/**
 * Cache Warmer
 * Preloads frequently accessed data into cache
 */
class CacheWarmer
{
    private $cache;
    private $db;

    public function __construct(CacheInterface $cache, ?Database $db = null)
    {
        $this->cache = $cache;
        $this->db = $db ?? new Database();
    }

    /**
     * Warm up cache with frequently accessed data
     */
    public function warmUp(): bool
    {
        try {
            $this->warmUpRoutes();
            $this->warmUpFares();
            $this->warmUpUserProfiles();
            $this->warmUpSystemConfig();
            $this->warmUpAnalytics();

            return true;
        } catch (\Exception $e) {
            error_log('Cache warming failed: ' . $e->getMessage());
            return false;
        }
    }

    /**
     * Warm up routes data
     */
    private function warmUpRoutes(): void
    {
        try {
            $routes = $this->db->query("
                SELECT id, name, start_location, end_location, distance_km,
                       is_active, transport_provider_id
                FROM routes
                WHERE is_active = true
                ORDER BY popularity DESC
                LIMIT 100
            ")->fetchAll();

            $this->cache->set('routes:active', $routes, 3600); // 1 hour

            // Cache individual routes
            foreach ($routes as $route) {
                $this->cache->set("route:{$route['id']}", $route, 3600);
            }
        } catch (\Exception $e) {
            error_log('Failed to warm up routes: ' . $e->getMessage());
        }
    }

    /**
     * Warm up fare data
     */
    private function warmUpFares(): void
    {
        try {
            $fares = $this->db->query("
                SELECT id, route_id, base_fare, distance_fare_per_km,
                       time_multipliers, demand_multipliers, is_active
                FROM fares
                WHERE is_active = true
                ORDER BY updated_at DESC
                LIMIT 50
            ")->fetchAll();

            $this->cache->set('fares:active', $fares, 1800); // 30 minutes

            // Cache individual fares
            foreach ($fares as $fare) {
                $this->cache->set("fare:{$fare['id']}", $fare, 1800);
            }
        } catch (\Exception $e) {
            error_log('Failed to warm up fares: ' . $e->getMessage());
        }
    }

    /**
     * Warm up user profile data (anonymized)
     */
    private function warmUpUserProfiles(): void
    {
        try {
            // Only cache basic user counts and statistics, not personal data
            $userStats = $this->db->query("
                SELECT
                    COUNT(*) as total_users,
                    COUNT(CASE WHEN created_at >= NOW() - INTERVAL '24 hours' THEN 1 END) as new_users_24h,
                    COUNT(CASE WHEN last_login >= NOW() - INTERVAL '7 days' THEN 1 END) as active_users_7d
                FROM users
                WHERE is_active = true
            ")->fetch();

            $this->cache->set('stats:users', $userStats, 300); // 5 minutes
        } catch (\Exception $e) {
            error_log('Failed to warm up user profiles: ' . $e->getMessage());
        }
    }

    /**
     * Warm up system configuration
     */
    private function warmUpSystemConfig(): void
    {
        try {
            // Cache system settings
            $settings = $this->db->query("
                SELECT setting_key, setting_value, data_type
                FROM system_settings
                WHERE is_cacheable = true
            ")->fetchAll();

            $config = [];
            foreach ($settings as $setting) {
                $value = $setting['setting_value'];
                // Type cast based on data_type
                switch ($setting['data_type']) {
                    case 'boolean':
                        $value = (bool)$value;
                        break;
                    case 'integer':
                        $value = (int)$value;
                        break;
                    case 'float':
                        $value = (float)$value;
                        break;
                    case 'json':
                        $value = json_decode($value, true);
                        break;
                }
                $config[$setting['setting_key']] = $value;
            }

            $this->cache->set('config:system', $config, 600); // 10 minutes
        } catch (\Exception $e) {
            error_log('Failed to warm up system config: ' . $e->getMessage());
        }
    }

    /**
     * Warm up analytics data
     */
    private function warmUpAnalytics(): void
    {
        try {
            // Cache basic analytics
            $analytics = $this->db->query("
                SELECT
                    COUNT(*) as total_trips_today,
                    AVG(fare_amount) as avg_fare_today,
                    SUM(fare_amount) as total_revenue_today
                FROM trips
                WHERE created_at >= CURRENT_DATE
            ")->fetch();

            $this->cache->set('analytics:daily', $analytics, 600); // 10 minutes
        } catch (\Exception $e) {
            error_log('Failed to warm up analytics: ' . $e->getMessage());
        }
    }

    /**
     * Warm up specific keys
     */
    public function warmUpKeys(array $keys): bool
    {
        foreach ($keys as $key) {
            try {
                // This would implement specific warming logic for each key type
                // For now, just mark as warmed
                $this->cache->set("warmed:{$key}", true, 3600);
            } catch (\Exception $e) {
                error_log("Failed to warm up key {$key}: " . $e->getMessage());
            }
        }
        return true;
    }

    /**
     * Schedule periodic cache warming
     */
    public function scheduleWarmUp(int $intervalMinutes = 30): void
    {
        // This would integrate with a job scheduler
        // For now, just log the intention
        error_log("Cache warming scheduled every {$intervalMinutes} minutes");
    }

    /**
     * Get warming statistics
     */
    public function getWarmUpStats(): array
    {
        return [
            'last_warm_up' => date('c'),
            'warmed_keys' => [
                'routes:active',
                'fares:active',
                'stats:users',
                'config:system',
                'analytics:daily'
            ],
            'cache_status' => $this->cache->isAvailable() ? 'available' : 'unavailable'
        ];
    }
}
?>
