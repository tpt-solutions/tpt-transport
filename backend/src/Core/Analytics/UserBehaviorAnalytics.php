<?php

namespace TPT\Core\Analytics;

use TPT\Core\Database;
use TPT\Core\Logger;
use PDO;

/**
 * User Behavior Analytics Engine
 * Analyzes user behavior patterns and engagement metrics
 */
class UserBehaviorAnalytics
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
     * Get comprehensive user behavior analytics
     *
     * @param string $startDate Start date (Y-m-d)
     * @param string $endDate End date (Y-m-d)
     * @param array $filters Additional filters
     * @return array User behavior analytics data
     */
    public function getUserBehaviorAnalytics(string $startDate, string $endDate, array $filters = []): array
    {
        $cacheKey = "user_behavior_{$startDate}_{$endDate}_" . md5(serialize($filters));

        if (isset($this->cache[$cacheKey])) {
            return $this->cache[$cacheKey];
        }

        $analytics = [
            'engagement' => $this->getEngagementMetrics($startDate, $endDate, $filters),
            'retention' => $this->getRetentionAnalysis($startDate, $endDate, $filters),
            'journey' => $this->getUserJourneyAnalysis($startDate, $endDate, $filters),
            'preferences' => $this->getUserPreferences($startDate, $endDate, $filters),
            'churn' => $this->getChurnAnalysis($startDate, $endDate, $filters),
            'segments' => $this->getBehavioralSegments($startDate, $endDate, $filters)
        ];

        $this->cache[$cacheKey] = $analytics;
        return $analytics;
    }

    /**
     * Get user engagement metrics
     */
    private function getEngagementMetrics(string $startDate, string $endDate, array $filters): array
    {
        $whereClause = $this->buildWhereClause($startDate, $endDate, $filters);

        $query = "
            SELECT
                COUNT(DISTINCT user_id) as active_users,
                COUNT(*) as total_sessions,
                AVG(session_duration_minutes) as avg_session_duration,
                SUM(page_views) as total_page_views,
                AVG(page_views) as avg_page_views_per_session,
                COUNT(CASE WHEN session_duration_minutes > 10 THEN 1 END) as engaged_sessions,
                COUNT(CASE WHEN page_views > 5 THEN 1 END) as deep_sessions,
                AVG(time_between_sessions_hours) as avg_time_between_sessions
            FROM user_sessions
            WHERE {$whereClause}
        ";

        $stmt = $this->db->prepare($query);
        $stmt->execute($this->buildParams($startDate, $endDate, $filters));
        $result = $stmt->fetch(PDO::FETCH_ASSOC);

        // Calculate engagement rate
        $totalSessions = (int) $result['total_sessions'];
        $engagedSessions = (int) $result['engaged_sessions'];

        return [
            'active_users' => (int) $result['active_users'],
            'total_sessions' => $totalSessions,
            'avg_session_duration_minutes' => round((float) $result['avg_session_duration'], 2),
            'total_page_views' => (int) $result['total_page_views'],
            'avg_page_views_per_session' => round((float) $result['avg_page_views_per_session'], 2),
            'engagement_rate' => $totalSessions > 0 ? round(($engagedSessions / $totalSessions) * 100, 2) : 0,
            'deep_engagement_rate' => $totalSessions > 0 ? round(((int) $result['deep_sessions'] / $totalSessions) * 100, 2) : 0,
            'avg_time_between_sessions_hours' => round((float) $result['avg_time_between_sessions'], 2)
        ];
    }

    /**
     * Get user retention analysis
     */
    private function getRetentionAnalysis(string $startDate, string $endDate, array $filters): array
    {
        $whereClause = $this->buildWhereClause($startDate, $endDate, $filters);

        // Cohort analysis
        $cohortQuery = "
            SELECT
                cohort_date,
                COUNT(DISTINCT user_id) as cohort_size,
                COUNT(DISTINCT CASE WHEN days_since_first = 1 THEN user_id END) as retained_day_1,
                COUNT(DISTINCT CASE WHEN days_since_first = 7 THEN user_id END) as retained_day_7,
                COUNT(DISTINCT CASE WHEN days_since_first = 30 THEN user_id END) as retained_day_30,
                COUNT(DISTINCT CASE WHEN days_since_first = 90 THEN user_id END) as retained_day_90
            FROM (
                SELECT
                    user_id,
                    DATE(first_session) as cohort_date,
                    DATE(session_date) - DATE(first_session) as days_since_first
                FROM (
                    SELECT
                        user_id,
                        MIN(created_at::date) OVER (PARTITION BY user_id) as first_session,
                        created_at::date as session_date
                    FROM user_sessions
                    WHERE {$whereClause}
                ) user_sessions
            ) cohort_data
            GROUP BY cohort_date
            ORDER BY cohort_date DESC
            LIMIT 12
        ";

        $stmt = $this->db->prepare($cohortQuery);
        $stmt->execute($this->buildParams($startDate, $endDate, $filters));
        $cohortData = $stmt->fetchAll(PDO::FETCH_ASSOC);

        // Calculate retention rates
        $retentionRates = array_map(function($cohort) {
            $cohortSize = (int) $cohort['cohort_size'];
            return [
                'cohort_date' => $cohort['cohort_date'],
                'cohort_size' => $cohortSize,
                'retention' => [
                    'day_1' => $cohortSize > 0 ? round(((int) $cohort['retained_day_1'] / $cohortSize) * 100, 2) : 0,
                    'day_7' => $cohortSize > 0 ? round(((int) $cohort['retained_day_7'] / $cohortSize) * 100, 2) : 0,
                    'day_30' => $cohortSize > 0 ? round(((int) $cohort['retained_day_30'] / $cohortSize) * 100, 2) : 0,
                    'day_90' => $cohortSize > 0 ? round(((int) $cohort['retained_day_90'] / $cohortSize) * 100, 2) : 0
                ]
            ];
        }, $cohortData);

        // Overall retention metrics
        $overallQuery = "
            SELECT
                AVG(CASE WHEN days_since_first = 1 THEN 1.0 ELSE 0 END) as avg_retention_day_1,
                AVG(CASE WHEN days_since_first = 7 THEN 1.0 ELSE 0 END) as avg_retention_day_7,
                AVG(CASE WHEN days_since_first = 30 THEN 1.0 ELSE 0 END) as avg_retention_day_30
            FROM (
                SELECT
                    user_id,
                    DATE(session_date) - DATE(first_session) as days_since_first
                FROM (
                    SELECT
                        user_id,
                        MIN(created_at::date) OVER (PARTITION BY user_id) as first_session,
                        created_at::date as session_date
                    FROM user_sessions
                    WHERE {$whereClause}
                ) user_sessions
            ) retention_data
        ";

        $stmt = $this->db->prepare($overallQuery);
        $stmt->execute($this->buildParams($startDate, $endDate, $filters));
        $overallResult = $stmt->fetch(PDO::FETCH_ASSOC);

        return [
            'cohort_analysis' => $retentionRates,
            'overall_retention' => [
                'day_1' => round((float) $overallResult['avg_retention_day_1'] * 100, 2),
                'day_7' => round((float) $overallResult['avg_retention_day_7'] * 100, 2),
                'day_30' => round((float) $overallResult['avg_retention_day_30'] * 100, 2)
            ]
        ];
    }

    /**
     * Get user journey analysis
     */
    private function getUserJourneyAnalysis(string $startDate, string $endDate, array $filters): array
    {
        $whereClause = $this->buildWhereClause($startDate, $endDate, $filters);

        // User onboarding funnel
        $funnelQuery = "
            SELECT
                COUNT(CASE WHEN step = 'registration' THEN 1 END) as registrations,
                COUNT(CASE WHEN step = 'email_verification' THEN 1 END) as email_verifications,
                COUNT(CASE WHEN step = 'first_trip' THEN 1 END) as first_trips,
                COUNT(CASE WHEN step = 'payment_setup' THEN 1 END) as payment_setups,
                COUNT(CASE WHEN step = 'profile_completion' THEN 1 END) as profile_completions
            FROM user_journey_events
            WHERE {$whereClause}
        ";

        $stmt = $this->db->prepare($funnelQuery);
        $stmt->execute($this->buildParams($startDate, $endDate, $filters));
        $funnelData = $stmt->fetch(PDO::FETCH_ASSOC);

        // Calculate conversion rates
        $registrations = (int) $funnelData['registrations'];
        $funnel = [
            'registration' => $registrations,
            'email_verification' => [
                'count' => (int) $funnelData['email_verifications'],
                'conversion_rate' => $registrations > 0 ? round(((int) $funnelData['email_verifications'] / $registrations) * 100, 2) : 0
            ],
            'first_trip' => [
                'count' => (int) $funnelData['first_trips'],
                'conversion_rate' => $registrations > 0 ? round(((int) $funnelData['first_trips'] / $registrations) * 100, 2) : 0
            ],
            'payment_setup' => [
                'count' => (int) $funnelData['payment_setups'],
                'conversion_rate' => $registrations > 0 ? round(((int) $funnelData['payment_setups'] / $registrations) * 100, 2) : 0
            ],
            'profile_completion' => [
                'count' => (int) $funnelData['profile_completions'],
                'conversion_rate' => $registrations > 0 ? round(((int) $funnelData['profile_completions'] / $registrations) * 100, 2) : 0
            ]
        ];

        // User flow analysis
        $flowQuery = "
            SELECT
                from_step,
                to_step,
                COUNT(*) as transitions,
                AVG(time_spent_seconds) as avg_time_spent
            FROM user_flow_transitions
            WHERE {$whereClause}
            GROUP BY from_step, to_step
            ORDER BY transitions DESC
            LIMIT 20
        ";

        $stmt = $this->db->prepare($flowQuery);
        $stmt->execute($this->buildParams($startDate, $endDate, $filters));
        $flowData = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $userFlows = array_map(function($flow) {
            return [
                'from_step' => $flow['from_step'],
                'to_step' => $flow['to_step'],
                'transitions' => (int) $flow['transitions'],
                'avg_time_spent_seconds' => round((float) $flow['avg_time_spent'], 2)
            ];
        }, $flowData);

        // Drop-off points analysis
        $dropoffQuery = "
            SELECT
                step,
                COUNT(*) as users_at_step,
                COUNT(CASE WHEN completed = false THEN 1 END) as dropoffs,
                AVG(time_spent_seconds) as avg_time_at_step
            FROM user_journey_steps
            WHERE {$whereClause}
            GROUP BY step
            ORDER BY dropoffs DESC
        ";

        $stmt = $this->db->prepare($dropoffQuery);
        $stmt->execute($this->buildParams($startDate, $endDate, $filters));
        $dropoffData = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $dropoffPoints = array_map(function($point) {
            $usersAtStep = (int) $point['users_at_step'];
            $dropoffs = (int) $point['dropoffs'];
            return [
                'step' => $point['step'],
                'users_at_step' => $usersAtStep,
                'dropoffs' => $dropoffs,
                'dropoff_rate' => $usersAtStep > 0 ? round(($dropoffs / $usersAtStep) * 100, 2) : 0,
                'avg_time_at_step' => round((float) $point['avg_time_at_step'], 2)
            ];
        }, $dropoffData);

        return [
            'onboarding_funnel' => $funnel,
            'user_flows' => $userFlows,
            'dropoff_points' => $dropoffPoints
        ];
    }

    /**
     * Get user preferences and behavior patterns
     */
    private function getUserPreferences(string $startDate, string $endDate, array $filters): array
    {
        $whereClause = $this->buildWhereClause($startDate, $endDate, $filters);

        // Transport type preferences
        $transportQuery = "
            SELECT
                transport_type,
                COUNT(*) as usage_count,
                COUNT(DISTINCT user_id) as unique_users,
                AVG(fare_amount) as avg_fare,
                AVG(trip_duration_minutes) as avg_duration
            FROM trips
            WHERE {$whereClause} AND status = 'completed'
            GROUP BY transport_type
            ORDER BY usage_count DESC
        ";

        $stmt = $this->db->prepare($transportQuery);
        $stmt->execute($this->buildParams($startDate, $endDate, $filters));
        $transportPrefs = $stmt->fetchAll(PDO::FETCH_ASSOC);

        // Time-based preferences
        $timeQuery = "
            SELECT
                CASE
                    WHEN EXTRACT(HOUR FROM created_at) BETWEEN 6 AND 11 THEN 'morning'
                    WHEN EXTRACT(HOUR FROM created_at) BETWEEN 12 AND 17 THEN 'afternoon'
                    WHEN EXTRACT(HOUR FROM created_at) BETWEEN 18 AND 23 THEN 'evening'
                    ELSE 'night'
                END as time_preference,
                COUNT(*) as trip_count,
                AVG(fare_amount) as avg_fare
            FROM trips
            WHERE {$whereClause} AND status = 'completed'
            GROUP BY
                CASE
                    WHEN EXTRACT(HOUR FROM created_at) BETWEEN 6 AND 11 THEN 'morning'
                    WHEN EXTRACT(HOUR FROM created_at) BETWEEN 12 AND 17 THEN 'afternoon'
                    WHEN EXTRACT(HOUR FROM created_at) BETWEEN 18 AND 23 THEN 'evening'
                    ELSE 'night'
                END
            ORDER BY trip_count DESC
        ";

        $stmt = $this->db->prepare($timeQuery);
        $stmt->execute($this->buildParams($startDate, $endDate, $filters));
        $timePrefs = $stmt->fetchAll(PDO::FETCH_ASSOC);

        // Device preferences
        $deviceQuery = "
            SELECT
                device_type,
                browser,
                COUNT(*) as session_count,
                AVG(session_duration_minutes) as avg_session_duration
            FROM user_sessions
            WHERE {$whereClause}
            GROUP BY device_type, browser
            ORDER BY session_count DESC
            LIMIT 10
        ";

        $stmt = $this->db->prepare($deviceQuery);
        $stmt->execute($this->buildParams($startDate, $endDate, $filters));
        $devicePrefs = $stmt->fetchAll(PDO::FETCH_ASSOC);

        // Feature usage analysis
        $featureQuery = "
            SELECT
                feature_name,
                COUNT(*) as usage_count,
                COUNT(DISTINCT user_id) as unique_users,
                AVG(time_spent_seconds) as avg_time_spent
            FROM feature_usage
            WHERE {$whereClause}
            GROUP BY feature_name
            ORDER BY usage_count DESC
            LIMIT 15
        ";

        $stmt = $this->db->prepare($featureQuery);
        $stmt->execute($this->buildParams($startDate, $endDate, $filters));
        $featureUsage = $stmt->fetchAll(PDO::FETCH_ASSOC);

        return [
            'transport_preferences' => array_map(function($pref) {
                return [
                    'transport_type' => $pref['transport_type'],
                    'usage_count' => (int) $pref['usage_count'],
                    'unique_users' => (int) $pref['unique_users'],
                    'avg_fare' => round((float) $pref['avg_fare'], 2),
                    'avg_duration' => round((float) $pref['avg_duration'], 2)
                ];
            }, $transportPrefs),
            'time_preferences' => array_map(function($pref) {
                return [
                    'time_period' => $pref['time_preference'],
                    'trip_count' => (int) $pref['trip_count'],
                    'avg_fare' => round((float) $pref['avg_fare'], 2)
                ];
            }, $timePrefs),
            'device_preferences' => array_map(function($pref) {
                return [
                    'device_type' => $pref['device_type'],
                    'browser' => $pref['browser'],
                    'session_count' => (int) $pref['session_count'],
                    'avg_session_duration' => round((float) $pref['avg_session_duration'], 2)
                ];
            }, $devicePrefs),
            'feature_usage' => array_map(function($feature) {
                return [
                    'feature_name' => $feature['feature_name'],
                    'usage_count' => (int) $feature['usage_count'],
                    'unique_users' => (int) $feature['unique_users'],
                    'avg_time_spent' => round((float) $feature['avg_time_spent'], 2)
                ];
            }, $featureUsage)
        ];
    }

    /**
     * Get churn analysis
     */
    private function getChurnAnalysis(string $startDate, string $endDate, array $filters): array
    {
        $whereClause = $this->buildWhereClause($startDate, $endDate, $filters);

        // Identify churned users (no activity for 30+ days)
        $churnQuery = "
            SELECT
                COUNT(DISTINCT CASE WHEN days_since_last_activity >= 30 THEN user_id END) as churned_users,
                COUNT(DISTINCT user_id) as total_users,
                AVG(days_since_last_activity) as avg_days_inactive,
                COUNT(DISTINCT CASE WHEN days_since_last_activity BETWEEN 7 AND 29 THEN user_id END) as at_risk_users
            FROM (
                SELECT
                    user_id,
                    EXTRACT(EPOCH FROM (CURRENT_DATE - MAX(created_at::date))) / 86400 as days_since_last_activity
                FROM user_sessions
                WHERE {$whereClause}
                GROUP BY user_id
            ) user_activity
        ";

        $stmt = $this->db->prepare($churnQuery);
        $stmt->execute($this->buildParams($startDate, $endDate, $filters));
        $churnResult = $stmt->fetch(PDO::FETCH_ASSOC);

        $totalUsers = (int) $churnResult['total_users'];
        $churnedUsers = (int) $churnResult['churned_users'];
        $atRiskUsers = (int) $churnResult['at_risk_users'];

        // Churn reasons analysis
        $churnReasonsQuery = "
            SELECT
                churn_reason,
                COUNT(*) as count
            FROM user_churn_feedback
            WHERE {$whereClause}
            GROUP BY churn_reason
            ORDER BY count DESC
        ";

        $stmt = $this->db->prepare($churnReasonsQuery);
        $stmt->execute($this->buildParams($startDate, $endDate, $filters));
        $churnReasons = $stmt->fetchAll(PDO::FETCH_ASSOC);

        return [
            'churn_rate' => $totalUsers > 0 ? round(($churnedUsers / $totalUsers) * 100, 2) : 0,
            'churned_users' => $churnedUsers,
            'at_risk_users' => $atRiskUsers,
            'avg_days_inactive' => round((float) $churnResult['avg_days_inactive'], 2),
            'churn_reasons' => array_map(function($reason) {
                return [
                    'reason' => $reason['churn_reason'],
                    'count' => (int) $reason['count']
                ];
            }, $churnReasons)
        ];
    }

    /**
     * Get behavioral segments
     */
    private function getBehavioralSegments(string $startDate, string $endDate, array $filters): array
    {
        $whereClause = $this->buildWhereClause($startDate, $endDate, $filters);

        // User segmentation based on behavior
        $segmentQuery = "
            SELECT
                CASE
                    WHEN trip_count >= 50 AND total_spent > 500 THEN 'high_value_power_user'
                    WHEN trip_count >= 20 AND total_spent > 200 THEN 'regular_power_user'
                    WHEN trip_count >= 10 AND total_spent > 100 THEN 'regular_user'
                    WHEN trip_count >= 3 AND total_spent > 20 THEN 'occasional_user'
                    WHEN trip_count = 1 THEN 'one_time_user'
                    ELSE 'new_user'
                END as segment,
                COUNT(*) as user_count,
                AVG(trip_count) as avg_trips,
                AVG(total_spent) as avg_spent,
                AVG(days_since_last_trip) as avg_days_inactive
            FROM (
                SELECT
                    user_id,
                    COUNT(*) as trip_count,
                    SUM(fare_amount) as total_spent,
                    EXTRACT(EPOCH FROM (CURRENT_DATE - MAX(created_at::date))) / 86400 as days_since_last_trip
                FROM trips
                WHERE {$whereClause} AND status = 'completed'
                GROUP BY user_id
            ) user_behavior
            GROUP BY
                CASE
                    WHEN trip_count >= 50 AND total_spent > 500 THEN 'high_value_power_user'
                    WHEN trip_count >= 20 AND total_spent > 200 THEN 'regular_power_user'
                    WHEN trip_count >= 10 AND total_spent > 100 THEN 'regular_user'
                    WHEN trip_count >= 3 AND total_spent > 20 THEN 'occasional_user'
                    WHEN trip_count = 1 THEN 'one_time_user'
                    ELSE 'new_user'
                END
            ORDER BY user_count DESC
        ";

        $stmt = $this->db->prepare($segmentQuery);
        $stmt->execute($this->buildParams($startDate, $endDate, $filters));
        $segments = $stmt->fetchAll(PDO::FETCH_ASSOC);

        return array_map(function($segment) {
            return [
                'segment_name' => $segment['segment'],
                'user_count' => (int) $segment['user_count'],
                'avg_trips_per_user' => round((float) $segment['avg_trips'], 2),
                'avg_spent_per_user' => round((float) $segment['avg_spent'], 2),
                'avg_days_inactive' => round((float) $segment['avg_days_inactive'], 2)
            ];
        }, $segments);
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

        if (isset($filters['user_id'])) {
            $conditions[] = "user_id = ?";
        }

        if (isset($filters['device_type'])) {
            $conditions[] = "device_type = ?";
        }

        if (isset($filters['browser'])) {
            $conditions[] = "browser = ?";
        }

        return implode(' AND ', $conditions);
    }

    private function buildParams(string $startDate, string $endDate, array $filters): array
    {
        $params = [$startDate . ' 00:00:00', $endDate . ' 23:59:59'];

        if (isset($filters['user_id'])) {
            $params[] = $filters['user_id'];
        }

        if (isset($filters['device_type'])) {
            $params[] = $filters['device_type'];
        }

        if (isset($filters['browser'])) {
            $params[] = $filters['browser'];
        }

        return $params;
    }

    /**
     * Track user behavior event
     */
    public function trackEvent(int $userId, string $eventType, array $eventData = []): void
    {
        $query = "
            INSERT INTO user_behavior_events (user_id, event_type, event_data, created_at)
            VALUES (?, ?, ?, NOW())
        ";

        $stmt = $this->db->prepare($query);
        $stmt->execute([$userId, $eventType, json_encode($eventData)]);
    }

    /**
     * Get user behavior insights for specific user
     */
    public function getUserInsights(int $userId, string $startDate, string $endDate): array
    {
        $query = "
            SELECT
                event_type,
                COUNT(*) as event_count,
                MAX(created_at) as last_occurrence,
                AVG(CASE WHEN event_data->>'duration' IS NOT NULL THEN (event_data->>'duration')::float END) as avg_duration
            FROM user_behavior_events
            WHERE user_id = ? AND created_at BETWEEN ? AND ?
            GROUP BY event_type
            ORDER BY event_count DESC
        ";

        $stmt = $this->db->prepare($query);
        $stmt->execute([$userId, $startDate . ' 00:00:00', $endDate . ' 23:59:59']);
        $events = $stmt->fetchAll(PDO::FETCH_ASSOC);

        return array_map(function($event) {
            return [
                'event_type' => $event['event_type'],
                'event_count' => (int) $event['event_count'],
                'last_occurrence' => $event['last_occurrence'],
                'avg_duration' => $event['avg_duration'] ? round((float) $event['avg_duration'], 2) : null
            ];
        }, $events);
    }

    /**
     * Clear behavior analytics cache
     */
    public function clearCache(): void
    {
        $this->cache = [];
        $this->logger->info('User behavior analytics cache cleared');
    }
}
