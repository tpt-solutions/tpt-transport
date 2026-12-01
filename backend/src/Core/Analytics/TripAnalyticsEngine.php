<?php

namespace TPT\Core\Analytics;

use TPT\Core\Database;
use TPT\Core\Logger;
use PDO;

/**
 * Trip Analytics Engine
 * Processes and analyzes trip data for business intelligence
 */
class TripAnalyticsEngine
{
    private $db;
    private $logger;
    private $cache = [];

    public function __construct()
    {
        $this->db = Database::getInstance();
        $this->logger = new \TPT\Core\Logger();
    }

    /**
     * Get comprehensive trip analytics for a date range
     *
     * @param string $startDate Start date (Y-m-d)
     * @param string $endDate End date (Y-m-d)
     * @param array $filters Additional filters
     * @return array Analytics data
     */
    public function getTripAnalytics(string $startDate, string $endDate, array $filters = []): array
    {
        $cacheKey = "trip_analytics_{$startDate}_{$endDate}_" . md5(serialize($filters));

        if (isset($this->cache[$cacheKey])) {
            return $this->cache[$cacheKey];
        }

        $analytics = [
            'summary' => $this->getTripSummary($startDate, $endDate, $filters),
            'trends' => $this->getTripTrends($startDate, $endDate, $filters),
            'geographic' => $this->getGeographicAnalytics($startDate, $endDate, $filters),
            'temporal' => $this->getTemporalAnalytics($startDate, $endDate, $filters),
            'performance' => $this->getPerformanceMetrics($startDate, $endDate, $filters),
            'demographics' => $this->getUserDemographics($startDate, $endDate, $filters)
        ];

        $this->cache[$cacheKey] = $analytics;
        return $analytics;
    }

    /**
     * Get trip summary statistics
     */
    private function getTripSummary(string $startDate, string $endDate, array $filters): array
    {
        $whereClause = $this->buildWhereClause($startDate, $endDate, $filters);

        $query = "
            SELECT
                COUNT(*) as total_trips,
                COUNT(DISTINCT user_id) as unique_users,
                SUM(fare_amount) as total_revenue,
                AVG(fare_amount) as avg_fare,
                SUM(distance_km) as total_distance,
                AVG(distance_km) as avg_distance,
                AVG(duration_minutes) as avg_duration,
                COUNT(CASE WHEN status = 'completed' THEN 1 END) as completed_trips,
                COUNT(CASE WHEN status = 'cancelled' THEN 1 END) as cancelled_trips,
                COUNT(CASE WHEN payment_method = 'cash' THEN 1 END) as cash_payments,
                COUNT(CASE WHEN payment_method = 'credit_card' THEN 1 END) as card_payments,
                COUNT(CASE WHEN payment_method = 'balance' THEN 1 END) as balance_payments
            FROM trips
            WHERE {$whereClause}
        ";

        $stmt = $this->db->prepare($query);
        $stmt->execute($this->buildParams($startDate, $endDate, $filters));
        $result = $stmt->fetch(PDO::FETCH_ASSOC);

        return [
            'total_trips' => (int) $result['total_trips'],
            'unique_users' => (int) $result['unique_users'],
            'total_revenue' => (float) $result['total_revenue'],
            'average_fare' => round((float) $result['avg_fare'], 2),
            'total_distance_km' => round((float) $result['total_distance'], 2),
            'average_distance_km' => round((float) $result['avg_distance'], 2),
            'average_duration_minutes' => round((float) $result['avg_duration'], 2),
            'completion_rate' => $result['total_trips'] > 0 ?
                round(($result['completed_trips'] / $result['total_trips']) * 100, 2) : 0,
            'payment_methods' => [
                'cash' => (int) $result['cash_payments'],
                'credit_card' => (int) $result['card_payments'],
                'balance' => (int) $result['balance_payments']
            ]
        ];
    }

    /**
     * Get trip trends over time
     */
    private function getTripTrends(string $startDate, string $endDate, array $filters): array
    {
        $whereClause = $this->buildWhereClause($startDate, $endDate, $filters);

        $query = "
            SELECT
                DATE(created_at) as date,
                COUNT(*) as trip_count,
                SUM(fare_amount) as daily_revenue,
                AVG(fare_amount) as avg_fare,
                COUNT(DISTINCT user_id) as unique_users
            FROM trips
            WHERE {$whereClause}
            GROUP BY DATE(created_at)
            ORDER BY date
        ";

        $stmt = $this->db->prepare($query);
        $stmt->execute($this->buildParams($startDate, $endDate, $filters));
        $results = $stmt->fetchAll(PDO::FETCH_ASSOC);

        return array_map(function($row) {
            return [
                'date' => $row['date'],
                'trip_count' => (int) $row['trip_count'],
                'revenue' => (float) $row['daily_revenue'],
                'avg_fare' => round((float) $row['avg_fare'], 2),
                'unique_users' => (int) $row['unique_users']
            ];
        }, $results);
    }

    /**
     * Get geographic analytics
     */
    private function getGeographicAnalytics(string $startDate, string $endDate, array $filters): array
    {
        $whereClause = $this->buildWhereClause($startDate, $endDate, $filters);

        // Popular pickup locations
        $pickupQuery = "
            SELECT
                ROUND(start_location_lat, 3) as lat,
                ROUND(start_location_lng, 3) as lng,
                COUNT(*) as trip_count,
                AVG(fare_amount) as avg_fare
            FROM trips
            WHERE {$whereClause} AND start_location_lat IS NOT NULL
            GROUP BY ROUND(start_location_lat, 3), ROUND(start_location_lng, 3)
            ORDER BY trip_count DESC
            LIMIT 50
        ";

        $stmt = $this->db->prepare($pickupQuery);
        $stmt->execute($this->buildParams($startDate, $endDate, $filters));
        $pickupLocations = $stmt->fetchAll(PDO::FETCH_ASSOC);

        // Popular dropoff locations
        $dropoffQuery = "
            SELECT
                ROUND(end_location_lat, 3) as lat,
                ROUND(end_location_lng, 3) as lng,
                COUNT(*) as trip_count,
                AVG(fare_amount) as avg_fare
            FROM trips
            WHERE {$whereClause} AND end_location_lat IS NOT NULL
            GROUP BY ROUND(end_location_lat, 3), ROUND(end_location_lng, 3)
            ORDER BY trip_count DESC
            LIMIT 50
        ";

        $stmt = $this->db->prepare($dropoffQuery);
        $stmt->execute($this->buildParams($startDate, $endDate, $filters));
        $dropoffLocations = $stmt->fetchAll(PDO::FETCH_ASSOC);

        // Route popularity
        $routeQuery = "
            SELECT
                CONCAT(
                    ROUND(start_location_lat, 2), ',',
                    ROUND(start_location_lng, 2), ' -> ',
                    ROUND(end_location_lat, 2), ',',
                    ROUND(end_location_lng, 2)
                ) as route,
                COUNT(*) as trip_count,
                AVG(fare_amount) as avg_fare,
                AVG(distance_km) as avg_distance
            FROM trips
            WHERE {$whereClause} AND start_location_lat IS NOT NULL AND end_location_lat IS NOT NULL
            GROUP BY
                ROUND(start_location_lat, 2),
                ROUND(start_location_lng, 2),
                ROUND(end_location_lat, 2),
                ROUND(end_location_lng, 2)
            ORDER BY trip_count DESC
            LIMIT 25
        ";

        $stmt = $this->db->prepare($routeQuery);
        $stmt->execute($this->buildParams($startDate, $endDate, $filters));
        $popularRoutes = $stmt->fetchAll(PDO::FETCH_ASSOC);

        return [
            'pickup_locations' => array_map(function($location) {
                return [
                    'lat' => (float) $location['lat'],
                    'lng' => (float) $location['lng'],
                    'trip_count' => (int) $location['trip_count'],
                    'avg_fare' => round((float) $location['avg_fare'], 2)
                ];
            }, $pickupLocations),
            'dropoff_locations' => array_map(function($location) {
                return [
                    'lat' => (float) $location['lat'],
                    'lng' => (float) $location['lng'],
                    'trip_count' => (int) $location['trip_count'],
                    'avg_fare' => round((float) $location['avg_fare'], 2)
                ];
            }, $dropoffLocations),
            'popular_routes' => array_map(function($route) {
                return [
                    'route' => $route['route'],
                    'trip_count' => (int) $route['trip_count'],
                    'avg_fare' => round((float) $route['avg_fare'], 2),
                    'avg_distance' => round((float) $route['avg_distance'], 2)
                ];
            }, $popularRoutes)
        ];
    }

    /**
     * Get temporal analytics (hourly/daily patterns)
     */
    private function getTemporalAnalytics(string $startDate, string $endDate, array $filters): array
    {
        $whereClause = $this->buildWhereClause($startDate, $endDate, $filters);

        // Hourly patterns
        $hourlyQuery = "
            SELECT
                EXTRACT(HOUR FROM created_at) as hour,
                COUNT(*) as trip_count,
                AVG(fare_amount) as avg_fare
            FROM trips
            WHERE {$whereClause}
            GROUP BY EXTRACT(HOUR FROM created_at)
            ORDER BY hour
        ";

        $stmt = $this->db->prepare($hourlyQuery);
        $stmt->execute($this->buildParams($startDate, $endDate, $filters));
        $hourlyData = $stmt->fetchAll(PDO::FETCH_ASSOC);

        // Daily patterns
        $dailyQuery = "
            SELECT
                EXTRACT(DOW FROM created_at) as day_of_week,
                COUNT(*) as trip_count,
                AVG(fare_amount) as avg_fare
            FROM trips
            WHERE {$whereClause}
            GROUP BY EXTRACT(DOW FROM created_at)
            ORDER BY day_of_week
        ";

        $stmt = $this->db->prepare($dailyQuery);
        $stmt->execute($this->buildParams($startDate, $endDate, $filters));
        $dailyData = $stmt->fetchAll(PDO::FETCH_ASSOC);

        // Peak hours analysis
        $peakHours = array_map(function($row) {
            return [
                'hour' => (int) $row['hour'],
                'trip_count' => (int) $row['trip_count'],
                'avg_fare' => round((float) $row['avg_fare'], 2)
            ];
        }, $hourlyData);

        $weeklyPatterns = array_map(function($row) {
            $days = ['Sunday', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday'];
            return [
                'day' => $days[(int) $row['day_of_week']],
                'trip_count' => (int) $row['trip_count'],
                'avg_fare' => round((float) $row['avg_fare'], 2)
            ];
        }, $dailyData);

        return [
            'hourly_patterns' => $peakHours,
            'weekly_patterns' => $weeklyPatterns,
            'peak_hours' => $this->identifyPeakHours($peakHours),
            'busiest_day' => $this->identifyBusiestDay($weeklyPatterns)
        ];
    }

    /**
     * Get performance metrics
     */
    private function getPerformanceMetrics(string $startDate, string $endDate, array $filters): array
    {
        $whereClause = $this->buildWhereClause($startDate, $endDate, $filters);

        $query = "
            SELECT
                AVG(EXTRACT(EPOCH FROM (updated_at - created_at))/60) as avg_completion_time,
                PERCENTILE_CONT(0.5) WITHIN GROUP (ORDER BY fare_amount) as median_fare,
                PERCENTILE_CONT(0.95) WITHIN GROUP (ORDER BY fare_amount) as p95_fare,
                STDDEV(fare_amount) as fare_stddev,
                COUNT(CASE WHEN fare_amount < 2 THEN 1 END) as low_fare_trips,
                COUNT(CASE WHEN fare_amount > 20 THEN 1 END) as high_fare_trips,
                AVG(distance_km / (EXTRACT(EPOCH FROM (updated_at - created_at))/3600)) as avg_speed_kmh
            FROM trips
            WHERE {$whereClause} AND status = 'completed'
        ";

        $stmt = $this->db->prepare($query);
        $stmt->execute($this->buildParams($startDate, $endDate, $filters));
        $result = $stmt->fetch(PDO::FETCH_ASSOC);

        return [
            'avg_completion_time_minutes' => round((float) $result['avg_completion_time'], 2),
            'median_fare' => round((float) $result['median_fare'], 2),
            'p95_fare' => round((float) $result['p95_fare'], 2),
            'fare_volatility' => round((float) $result['fare_stddev'], 2),
            'fare_distribution' => [
                'low_fare_trips' => (int) $result['low_fare_trips'],
                'high_fare_trips' => (int) $result['high_fare_trips']
            ],
            'avg_speed_kmh' => round((float) $result['avg_speed_kmh'], 2)
        ];
    }

    /**
     * Get user demographics and behavior
     */
    private function getUserDemographics(string $startDate, string $endDate, array $filters): array
    {
        $whereClause = $this->buildWhereClause($startDate, $endDate, $filters);

        // User segmentation by trip frequency
        $segmentationQuery = "
            SELECT
                CASE
                    WHEN trip_count = 1 THEN 'one_time'
                    WHEN trip_count BETWEEN 2 AND 5 THEN 'occasional'
                    WHEN trip_count BETWEEN 6 AND 20 THEN 'regular'
                    WHEN trip_count BETWEEN 21 AND 50 THEN 'frequent'
                    ELSE 'power_user'
                END as segment,
                COUNT(*) as user_count,
                AVG(total_spent) as avg_total_spent,
                AVG(trip_count) as avg_trips_per_user
            FROM (
                SELECT
                    user_id,
                    COUNT(*) as trip_count,
                    SUM(fare_amount) as total_spent
                FROM trips
                WHERE {$whereClause}
                GROUP BY user_id
            ) user_stats
            GROUP BY
                CASE
                    WHEN trip_count = 1 THEN 'one_time'
                    WHEN trip_count BETWEEN 2 AND 5 THEN 'occasional'
                    WHEN trip_count BETWEEN 6 AND 20 THEN 'regular'
                    WHEN trip_count BETWEEN 21 AND 50 THEN 'frequent'
                    ELSE 'power_user'
                END
        ";

        $stmt = $this->db->prepare($segmentationQuery);
        $stmt->execute($this->buildParams($startDate, $endDate, $filters));
        $segmentation = $stmt->fetchAll(PDO::FETCH_ASSOC);

        // User retention analysis
        $retentionQuery = "
            SELECT
                DATE(first_trip) as cohort_date,
                COUNT(DISTINCT CASE WHEN days_since_first = 1 THEN user_id END) as day_1_retained,
                COUNT(DISTINCT CASE WHEN days_since_first = 7 THEN user_id END) as day_7_retained,
                COUNT(DISTINCT CASE WHEN days_since_first = 30 THEN user_id END) as day_30_retained,
                COUNT(DISTINCT user_id) as total_users
            FROM (
                SELECT
                    user_id,
                    MIN(DATE(created_at)) as first_trip,
                    DATE(created_at) - MIN(DATE(created_at)) as days_since_first
                FROM trips
                WHERE {$whereClause}
                GROUP BY user_id, DATE(created_at)
            ) cohort_data
            GROUP BY DATE(first_trip)
            ORDER BY cohort_date DESC
            LIMIT 30
        ";

        $stmt = $this->db->prepare($retentionQuery);
        $stmt->execute($this->buildParams($startDate, $endDate, $filters));
        $retentionData = $stmt->fetchAll(PDO::FETCH_ASSOC);

        return [
            'user_segments' => array_map(function($segment) {
                return [
                    'segment' => $segment['segment'],
                    'user_count' => (int) $segment['user_count'],
                    'avg_total_spent' => round((float) $segment['avg_total_spent'], 2),
                    'avg_trips_per_user' => round((float) $segment['avg_trips_per_user'], 2)
                ];
            }, $segmentation),
            'cohort_retention' => array_map(function($cohort) {
                $total = (int) $cohort['total_users'];
                return [
                    'cohort_date' => $cohort['cohort_date'],
                    'total_users' => $total,
                    'retention' => [
                        'day_1' => $total > 0 ? round(((int) $cohort['day_1_retained'] / $total) * 100, 2) : 0,
                        'day_7' => $total > 0 ? round(((int) $cohort['day_7_retained'] / $total) * 100, 2) : 0,
                        'day_30' => $total > 0 ? round(((int) $cohort['day_30_retained'] / $total) * 100, 2) : 0
                    ]
                ];
            }, $retentionData)
        ];
    }

    /**
     * Helper methods
     */
    private function buildWhereClause(string $startDate, string $endDate, array $filters): string
    {
        $conditions = [
            "created_at >= ?",
            "created_at <= ?"
        ];

        $params = [$startDate . ' 00:00:00', $endDate . ' 23:59:59'];

        if (isset($filters['transport_type'])) {
            $conditions[] = "transport_type = ?";
            $params[] = $filters['transport_type'];
        }

        if (isset($filters['status'])) {
            $conditions[] = "status = ?";
            $params[] = $filters['status'];
        }

        if (isset($filters['user_id'])) {
            $conditions[] = "user_id = ?";
            $params[] = $filters['user_id'];
        }

        if (isset($filters['min_fare'])) {
            $conditions[] = "fare_amount >= ?";
            $params[] = $filters['min_fare'];
        }

        if (isset($filters['max_fare'])) {
            $conditions[] = "fare_amount <= ?";
            $params[] = $filters['max_fare'];
        }

        return implode(' AND ', $conditions);
    }

    private function buildParams(string $startDate, string $endDate, array $filters): array
    {
        $params = [$startDate . ' 00:00:00', $endDate . ' 23:59:59'];

        if (isset($filters['transport_type'])) {
            $params[] = $filters['transport_type'];
        }

        if (isset($filters['status'])) {
            $params[] = $filters['status'];
        }

        if (isset($filters['user_id'])) {
            $params[] = $filters['user_id'];
        }

        if (isset($filters['min_fare'])) {
            $params[] = $filters['min_fare'];
        }

        if (isset($filters['max_fare'])) {
            $params[] = $filters['max_fare'];
        }

        return $params;
    }

    private function identifyPeakHours(array $hourlyData): array
    {
        if (empty($hourlyData)) return [];

        $maxTrips = max(array_column($hourlyData, 'trip_count'));
        $peakHours = array_filter($hourlyData, function($hour) use ($maxTrips) {
            return $hour['trip_count'] >= $maxTrips * 0.8; // 80% of peak
        });

        return array_map(function($hour) {
            return [
                'hour' => $hour['hour'],
                'trip_count' => $hour['trip_count'],
                'formatted_hour' => sprintf('%02d:00', $hour['hour'])
            ];
        }, $peakHours);
    }

    private function identifyBusiestDay(array $weeklyData): array
    {
        if (empty($weeklyData)) return [];

        $maxTrips = max(array_column($weeklyData, 'trip_count'));
        $busiestDay = array_filter($weeklyData, function($day) use ($maxTrips) {
            return $day['trip_count'] === $maxTrips;
        });

        return array_values($busiestDay);
    }

    /**
     * Clear analytics cache
     */
    public function clearCache(): void
    {
        $this->cache = [];
        $this->logger->info('Analytics cache cleared');
    }

    /**
     * Get real-time analytics snapshot
     */
    public function getRealtimeSnapshot(): array
    {
        $query = "
            SELECT
                COUNT(*) as active_trips,
                COUNT(DISTINCT user_id) as active_users,
                AVG(fare_amount) as avg_fare_last_hour
            FROM trips
            WHERE created_at >= NOW() - INTERVAL '1 hour'
                AND status IN ('active', 'pending')
        ";

        $stmt = $this->db->prepare($query);
        $stmt->execute();
        $result = $stmt->fetch(PDO::FETCH_ASSOC);

        return [
            'active_trips' => (int) $result['active_trips'],
            'active_users' => (int) $result['active_users'],
            'avg_fare_last_hour' => round((float) $result['avg_fare_last_hour'], 2),
            'timestamp' => date('c')
        ];
    }
}
