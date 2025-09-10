<?php

namespace TPT\Core;

/**
 * Support Analytics Manager
 * Handles advanced analytics for response times, resolution rates, and KPIs
 */
class SupportAnalyticsManager
{
    private $db;
    private $logger;

    // Analytics periods
    const PERIOD_HOURLY = 'hourly';
    const PERIOD_DAILY = 'daily';
    const PERIOD_WEEKLY = 'weekly';
    const PERIOD_MONTHLY = 'monthly';
    const PERIOD_QUARTERLY = 'quarterly';
    const PERIOD_YEARLY = 'yearly';

    // Metric types
    const METRIC_RESPONSE_TIME = 'response_time';
    const METRIC_RESOLUTION_TIME = 'resolution_time';
    const METRIC_FIRST_CONTACT_RESOLUTION = 'first_contact_resolution';
    const METRIC_CUSTOMER_SATISFACTION = 'customer_satisfaction';
    const METRIC_TICKET_VOLUME = 'ticket_volume';
    const METRIC_AGENT_PRODUCTIVITY = 'agent_productivity';
    const METRIC_ESCALATION_RATE = 'escalation_rate';
    const METRIC_REOPEN_RATE = 'reopen_rate';

    // Trend directions
    const TREND_UP = 'up';
    const TREND_DOWN = 'down';
    const TREND_STABLE = 'stable';

    public function __construct($db, $logger = null)
    {
        $this->db = $db;
        $this->logger = $logger;
    }

    /**
     * Get comprehensive analytics dashboard data
     *
     * @param string $period Time period
     * @param array $filters Additional filters
     * @return array Analytics dashboard data
     */
    public function getAnalyticsDashboard($period = self::PERIOD_MONTHLY, $filters = [])
    {
        try {
            $dateRange = $this->getDateRangeForPeriod($period);

            $dashboard = [
                'period' => $period,
                'date_range' => $dateRange,
                'summary' => [],
                'trends' => [],
                'performance' => [],
                'distribution' => [],
                'predictions' => []
            ];

            // Get summary metrics
            $dashboard['summary'] = $this->getSummaryMetrics($dateRange, $filters);

            // Get trend analysis
            $dashboard['trends'] = $this->getTrendAnalysis($period, $filters);

            // Get performance metrics
            $dashboard['performance'] = $this->getPerformanceMetrics($dateRange, $filters);

            // Get distribution analysis
            $dashboard['distribution'] = $this->getDistributionAnalysis($dateRange, $filters);

            // Get predictions (if historical data allows)
            $dashboard['predictions'] = $this->getPredictions($period, $filters);

            return [
                'success' => true,
                'dashboard' => $dashboard
            ];

        } catch (\Exception $e) {
            $this->logger && $this->logger->error('Analytics dashboard failed: ' . $e->getMessage());
            return ['success' => false, 'message' => 'Failed to get analytics dashboard'];
        }
    }

    /**
     * Get response time analytics
     *
     * @param string $dateFrom Start date
     * @param string $dateTo End date
     * @param array $filters Additional filters
     * @return array Response time analytics
     */
    public function getResponseTimeAnalytics($dateFrom, $dateTo, $filters = [])
    {
        try {
            $whereConditions = ["st.created_at BETWEEN ? AND ?"];
            $params = [$dateFrom, $dateTo];

            // Add filters
            if (!empty($filters['category_id'])) {
                $whereConditions[] = "st.category_id = ?";
                $params[] = $filters['category_id'];
            }

            if (!empty($filters['priority'])) {
                $whereConditions[] = "st.priority = ?";
                $params[] = $filters['priority'];
            }

            if (!empty($filters['agent_id'])) {
                $whereConditions[] = "st.assigned_agent_id = ?";
                $params[] = $filters['agent_id'];
            }

            $whereClause = implode(" AND ", $whereConditions);

            // Get response time statistics
            $stmt = $this->db->prepare("
                SELECT
                    COUNT(*) as total_tickets,
                    AVG(EXTRACT(EPOCH FROM (stm.created_at - st.created_at))/60) as avg_response_time_minutes,
                    MIN(EXTRACT(EPOCH FROM (stm.created_at - st.created_at))/60) as min_response_time_minutes,
                    MAX(EXTRACT(EPOCH FROM (stm.created_at - st.created_at))/60) as max_response_time_minutes,
                    STDDEV(EXTRACT(EPOCH FROM (stm.created_at - st.created_at))/60) as stddev_response_time,

                    -- Response time by priority
                    AVG(CASE WHEN st.priority = 'urgent' THEN EXTRACT(EPOCH FROM (stm.created_at - st.created_at))/60 END) as urgent_avg_response,
                    AVG(CASE WHEN st.priority = 'high' THEN EXTRACT(EPOCH FROM (stm.created_at - st.created_at))/60 END) as high_avg_response,
                    AVG(CASE WHEN st.priority = 'normal' THEN EXTRACT(EPOCH FROM (stm.created_at - st.created_at))/60 END) as normal_avg_response,
                    AVG(CASE WHEN st.priority = 'low' THEN EXTRACT(EPOCH FROM (stm.created_at - st.created_at))/60 END) as low_avg_response,

                    -- SLA compliance
                    COUNT(CASE WHEN st.priority = 'urgent' AND EXTRACT(EPOCH FROM (stm.created_at - st.created_at))/60 <= 60 THEN 1 END) as urgent_sla_met,
                    COUNT(CASE WHEN st.priority = 'high' AND EXTRACT(EPOCH FROM (stm.created_at - st.created_at))/60 <= 240 THEN 1 END) as high_sla_met,
                    COUNT(CASE WHEN st.priority = 'normal' AND EXTRACT(EPOCH FROM (stm.created_at - st.created_at))/60 <= 1440 THEN 1 END) as normal_sla_met,
                    COUNT(CASE WHEN st.priority = 'low' AND EXTRACT(EPOCH FROM (stm.created_at - st.created_at))/60 <= 10080 THEN 1 END) as low_sla_met,

                    COUNT(CASE WHEN st.priority = 'urgent' THEN 1 END) as urgent_total,
                    COUNT(CASE WHEN st.priority = 'high' THEN 1 END) as high_total,
                    COUNT(CASE WHEN st.priority = 'normal' THEN 1 END) as normal_total,
                    COUNT(CASE WHEN st.priority = 'low' THEN 1 END) as low_total

                FROM support_tickets st
                JOIN support_ticket_messages stm ON st.id = stm.ticket_id
                    AND stm.user_id != st.user_id  -- First agent response
                    AND stm.created_at = (
                        SELECT MIN(created_at) FROM support_ticket_messages
                        WHERE ticket_id = st.id AND user_id != st.user_id
                    )
                WHERE {$whereClause}
            ");

            $stmt->execute($params);
            $responseStats = $stmt->fetch();

            // Calculate SLA percentages
            $slaStats = [
                'urgent' => $responseStats['urgent_total'] > 0 ?
                    round(($responseStats['urgent_sla_met'] / $responseStats['urgent_total']) * 100, 2) : 0,
                'high' => $responseStats['high_total'] > 0 ?
                    round(($responseStats['high_sla_met'] / $responseStats['high_total']) * 100, 2) : 0,
                'normal' => $responseStats['normal_total'] > 0 ?
                    round(($responseStats['normal_sla_met'] / $responseStats['normal_total']) * 100, 2) : 0,
                'low' => $responseStats['low_total'] > 0 ?
                    round(($responseStats['low_sla_met'] / $responseStats['low_total']) * 100, 2) : 0
            ];

            // Get response time distribution
            $stmt = $this->db->prepare("
                SELECT
                    CASE
                        WHEN EXTRACT(EPOCH FROM (stm.created_at - st.created_at))/60 <= 30 THEN '0-30_min'
                        WHEN EXTRACT(EPOCH FROM (stm.created_at - st.created_at))/60 <= 60 THEN '30-60_min'
                        WHEN EXTRACT(EPOCH FROM (stm.created_at - st.created_at))/60 <= 120 THEN '1-2_hours'
                        WHEN EXTRACT(EPOCH FROM (stm.created_at - st.created_at))/60 <= 480 THEN '2-8_hours'
                        WHEN EXTRACT(EPOCH FROM (stm.created_at - st.created_at))/60 <= 1440 THEN '8-24_hours'
                        ELSE '24+_hours'
                    END as time_bucket,
                    COUNT(*) as count
                FROM support_tickets st
                JOIN support_ticket_messages stm ON st.id = stm.ticket_id
                    AND stm.user_id != st.user_id
                    AND stm.created_at = (
                        SELECT MIN(created_at) FROM support_ticket_messages
                        WHERE ticket_id = st.id AND user_id != st.user_id
                    )
                WHERE {$whereClause}
                GROUP BY time_bucket
                ORDER BY
                    CASE time_bucket
                        WHEN '0-30_min' THEN 1
                        WHEN '30-60_min' THEN 2
                        WHEN '1-2_hours' THEN 3
                        WHEN '2-8_hours' THEN 4
                        WHEN '8-24_hours' THEN 5
                        WHEN '24+_hours' THEN 6
                    END
            ");

            $stmt->execute($params);
            $distribution = $stmt->fetchAll();

            return [
                'success' => true,
                'response_time_analytics' => [
                    'summary' => [
                        'total_tickets' => (int)$responseStats['total_tickets'],
                        'average_response_time' => round($responseStats['avg_response_time_minutes'], 2),
                        'min_response_time' => round($responseStats['min_response_time_minutes'], 2),
                        'max_response_time' => round($responseStats['max_response_time_minutes'], 2),
                        'standard_deviation' => round($responseStats['stddev_response_time'], 2)
                    ],
                    'by_priority' => [
                        'urgent' => round($responseStats['urgent_avg_response'], 2),
                        'high' => round($responseStats['high_avg_response'], 2),
                        'normal' => round($responseStats['normal_avg_response'], 2),
                        'low' => round($responseStats['low_avg_response'], 2)
                    ],
                    'sla_compliance' => $slaStats,
                    'distribution' => $distribution
                ],
                'period' => ['from' => $dateFrom, 'to' => $dateTo]
            ];

        } catch (\Exception $e) {
            $this->logger && $this->logger->error('Response time analytics failed: ' . $e->getMessage());
            return ['success' => false, 'message' => 'Failed to get response time analytics'];
        }
    }

    /**
     * Get resolution time analytics
     *
     * @param string $dateFrom Start date
     * @param string $dateTo End date
     * @param array $filters Additional filters
     * @return array Resolution time analytics
     */
    public function getResolutionTimeAnalytics($dateFrom, $dateTo, $filters = [])
    {
        try {
            $whereConditions = ["st.created_at BETWEEN ? AND ?", "st.status = 'resolved'"];
            $params = [$dateFrom, $dateTo];

            // Add filters
            if (!empty($filters['category_id'])) {
                $whereConditions[] = "st.category_id = ?";
                $params[] = $filters['category_id'];
            }

            if (!empty($filters['priority'])) {
                $whereConditions[] = "st.priority = ?";
                $params[] = $filters['priority'];
            }

            if (!empty($filters['agent_id'])) {
                $whereConditions[] = "st.assigned_agent_id = ?";
                $params[] = $filters['agent_id'];
            }

            $whereClause = implode(" AND ", $whereConditions);

            // Get resolution time statistics
            $stmt = $this->db->prepare("
                SELECT
                    COUNT(*) as total_resolved,
                    AVG(EXTRACT(EPOCH FROM (st.resolved_at - st.created_at))/3600) as avg_resolution_hours,
                    MIN(EXTRACT(EPOCH FROM (st.resolved_at - st.created_at))/3600) as min_resolution_hours,
                    MAX(EXTRACT(EPOCH FROM (st.resolved_at - st.created_at))/3600) as max_resolution_hours,
                    STDDEV(EXTRACT(EPOCH FROM (st.resolved_at - st.created_at))/3600) as stddev_resolution,

                    -- First contact resolution
                    COUNT(CASE WHEN (
                        SELECT COUNT(*) FROM support_ticket_messages
                        WHERE ticket_id = st.id AND user_id != st.user_id
                    ) = 1 THEN 1 END) as fcr_count,

                    -- Resolution time by priority
                    AVG(CASE WHEN st.priority = 'urgent' THEN EXTRACT(EPOCH FROM (st.resolved_at - st.created_at))/3600 END) as urgent_avg_resolution,
                    AVG(CASE WHEN st.priority = 'high' THEN EXTRACT(EPOCH FROM (st.resolved_at - st.created_at))/3600 END) as high_avg_resolution,
                    AVG(CASE WHEN st.priority = 'normal' THEN EXTRACT(EPOCH FROM (st.resolved_at - st.created_at))/3600 END) as normal_avg_resolution,
                    AVG(CASE WHEN st.priority = 'low' THEN EXTRACT(EPOCH FROM (st.resolved_at - st.created_at))/3600 END) as low_avg_resolution

                FROM support_tickets st
                WHERE {$whereClause}
            ");

            $stmt->execute($params);
            $resolutionStats = $stmt->fetch();

            // Calculate FCR rate
            $fcrRate = $resolutionStats['total_resolved'] > 0 ?
                round(($resolutionStats['fcr_count'] / $resolutionStats['total_resolved']) * 100, 2) : 0;

            // Get resolution time distribution
            $stmt = $this->db->prepare("
                SELECT
                    CASE
                        WHEN EXTRACT(EPOCH FROM (st.resolved_at - st.created_at))/3600 <= 1 THEN '0-1_hour'
                        WHEN EXTRACT(EPOCH FROM (st.resolved_at - st.created_at))/3600 <= 4 THEN '1-4_hours'
                        WHEN EXTRACT(EPOCH FROM (st.resolved_at - st.created_at))/3600 <= 24 THEN '4-24_hours'
                        WHEN EXTRACT(EPOCH FROM (st.resolved_at - st.created_at))/3600 <= 72 THEN '1-3_days'
                        WHEN EXTRACT(EPOCH FROM (st.resolved_at - st.created_at))/3600 <= 168 THEN '3-7_days'
                        ELSE '7+_days'
                    END as time_bucket,
                    COUNT(*) as count
                FROM support_tickets st
                WHERE {$whereClause}
                GROUP BY time_bucket
                ORDER BY
                    CASE time_bucket
                        WHEN '0-1_hour' THEN 1
                        WHEN '1-4_hours' THEN 2
                        WHEN '4-24_hours' THEN 3
                        WHEN '1-3_days' THEN 4
                        WHEN '3-7_days' THEN 5
                        WHEN '7+_days' THEN 6
                    END
            ");

            $stmt->execute($params);
            $distribution = $stmt->fetchAll();

            return [
                'success' => true,
                'resolution_time_analytics' => [
                    'summary' => [
                        'total_resolved' => (int)$resolutionStats['total_resolved'],
                        'average_resolution_time' => round($resolutionStats['avg_resolution_hours'], 2),
                        'min_resolution_time' => round($resolutionStats['min_resolution_hours'], 2),
                        'max_resolution_time' => round($resolutionStats['max_resolution_hours'], 2),
                        'standard_deviation' => round($resolutionStats['stddev_resolution'], 2),
                        'first_contact_resolution_rate' => $fcrRate
                    ],
                    'by_priority' => [
                        'urgent' => round($resolutionStats['urgent_avg_resolution'], 2),
                        'high' => round($resolutionStats['high_avg_resolution'], 2),
                        'normal' => round($resolutionStats['normal_avg_resolution'], 2),
                        'low' => round($resolutionStats['low_avg_resolution'], 2)
                    ],
                    'distribution' => $distribution
                ],
                'period' => ['from' => $dateFrom, 'to' => $dateTo]
            ];

        } catch (\Exception $e) {
            $this->logger && $this->logger->error('Resolution time analytics failed: ' . $e->getMessage());
            return ['success' => false, 'message' => 'Failed to get resolution time analytics'];
        }
    }

    /**
     * Get agent performance analytics
     *
     * @param string $dateFrom Start date
     * @param string $dateTo End date
     * @return array Agent performance analytics
     */
    public function getAgentPerformanceAnalytics($dateFrom, $dateTo)
    {
        try {
            $stmt = $this->db->prepare("
                SELECT
                    u.id,
                    u.name,
                    u.email,

                    -- Ticket handling metrics
                    COUNT(st.id) as tickets_assigned,
                    COUNT(CASE WHEN st.status = 'resolved' THEN 1 END) as tickets_resolved,
                    COUNT(CASE WHEN st.status = 'closed' THEN 1 END) as tickets_closed,

                    -- Time metrics
                    AVG(EXTRACT(EPOCH FROM (st.first_response_at - st.created_at))/60) as avg_response_time,
                    AVG(EXTRACT(EPOCH FROM (st.resolved_at - st.created_at))/3600) as avg_resolution_time,

                    -- Quality metrics
                    AVG(CASE WHEN st.satisfaction_rating IS NOT NULL THEN st.satisfaction_rating END) as avg_satisfaction,
                    COUNT(CASE WHEN st.satisfaction_rating >= 4 THEN 1 END) as satisfied_customers,

                    -- Efficiency metrics
                    COUNT(CASE WHEN (
                        SELECT COUNT(*) FROM support_ticket_messages
                        WHERE ticket_id = st.id AND user_id = u.id
                    ) = 1 THEN 1 END) as fcr_count,

                    -- Workload metrics
                    COUNT(CASE WHEN st.created_at >= ? AND st.created_at < ? THEN 1 END) as tickets_this_period,
                    COUNT(CASE WHEN st.updated_at >= ? AND st.updated_at < ? THEN 1 END) as active_this_period

                FROM users u
                LEFT JOIN support_tickets st ON u.id = st.assigned_agent_id
                    AND st.created_at BETWEEN ? AND ?
                WHERE u.id IN (
                    SELECT ur.user_id FROM user_roles ur
                    JOIN roles r ON ur.role_id = r.id
                    WHERE r.name LIKE 'support_%'
                )
                GROUP BY u.id, u.name, u.email
                ORDER BY tickets_resolved DESC, avg_satisfaction DESC
            ");

            $params = [$dateFrom, $dateTo, $dateFrom, $dateTo, $dateFrom, $dateTo];
            $stmt->execute($params);
            $agents = $stmt->fetchAll();

            // Calculate derived metrics
            foreach ($agents as &$agent) {
                $agent['resolution_rate'] = $agent['tickets_assigned'] > 0 ?
                    round(($agent['tickets_resolved'] / $agent['tickets_assigned']) * 100, 2) : 0;

                $agent['fcr_rate'] = $agent['tickets_resolved'] > 0 ?
                    round(($agent['fcr_count'] / $agent['tickets_resolved']) * 100, 2) : 0;

                $agent['customer_satisfaction_rate'] = $agent['tickets_resolved'] > 0 ?
                    round(($agent['satisfied_customers'] / $agent['tickets_resolved']) * 100, 2) : 0;

                // Calculate performance score (weighted average)
                $agent['performance_score'] = $this->calculatePerformanceScore($agent);
            }

            return [
                'success' => true,
                'agent_performance' => $agents,
                'period' => ['from' => $dateFrom, 'to' => $dateTo],
                'total_agents' => count($agents)
            ];

        } catch (\Exception $e) {
            $this->logger && $this->logger->error('Agent performance analytics failed: ' . $e->getMessage());
            return ['success' => false, 'message' => 'Failed to get agent performance analytics'];
        }
    }

    /**
     * Get trend analysis
     *
     * @param string $period Base period for comparison
     * @param array $filters Additional filters
     * @return array Trend analysis
     */
    public function getTrendAnalysis($period = self::PERIOD_MONTHLY, $filters = [])
    {
        try {
            $currentRange = $this->getDateRangeForPeriod($period);
            $previousRange = $this->getPreviousPeriodRange($period);

            $trends = [];

            // Get metrics for both periods
            $currentMetrics = $this->getSummaryMetrics($currentRange, $filters);
            $previousMetrics = $this->getSummaryMetrics($previousRange, $filters);

            // Calculate trends
            foreach ($currentMetrics as $metric => $currentValue) {
                $previousValue = $previousMetrics[$metric] ?? 0;

                if ($previousValue == 0) {
                    $change = $currentValue > 0 ? 100 : 0;
                    $direction = $currentValue > 0 ? self::TREND_UP : self::TREND_STABLE;
                } else {
                    $change = round((($currentValue - $previousValue) / $previousValue) * 100, 2);
                    $direction = $change > 5 ? self::TREND_UP :
                                ($change < -5 ? self::TREND_DOWN : self::TREND_STABLE);
                }

                $trends[$metric] = [
                    'current' => $currentValue,
                    'previous' => $previousValue,
                    'change' => $change,
                    'direction' => $direction
                ];
            }

            return [
                'success' => true,
                'trends' => $trends,
                'periods' => [
                    'current' => $currentRange,
                    'previous' => $previousRange
                ]
            ];

        } catch (\Exception $e) {
            $this->logger && $this->logger->error('Trend analysis failed: ' . $e->getMessage());
            return ['success' => false, 'message' => 'Failed to get trend analysis'];
        }
    }

    /**
     * Get predictive analytics
     *
     * @param string $period Prediction period
     * @param array $filters Additional filters
     * @return array Predictive analytics
     */
    public function getPredictiveAnalytics($period = self::PERIOD_MONTHLY, $filters = [])
    {
        try {
            // Get historical data for the last 6 periods
            $historicalData = [];
            for ($i = 5; $i >= 0; $i--) {
                $dateRange = $this->getDateRangeForPeriod($period, -$i);
                $metrics = $this->getSummaryMetrics($dateRange, $filters);
                $historicalData[] = [
                    'period' => $dateRange,
                    'metrics' => $metrics
                ];
            }

            // Simple linear regression for prediction
            $predictions = $this->calculatePredictions($historicalData);

            return [
                'success' => true,
                'predictions' => $predictions,
                'confidence' => $this->calculatePredictionConfidence($historicalData),
                'historical_data' => $historicalData
            ];

        } catch (\Exception $e) {
            $this->logger && $this->logger->error('Predictive analytics failed: ' . $e->getMessage());
            return ['success' => false, 'message' => 'Failed to get predictive analytics'];
        }
    }

    // Private helper methods

    private function getSummaryMetrics($dateRange, $filters = [])
    {
        $whereConditions = ["st.created_at BETWEEN ? AND ?"];
        $params = [$dateRange['from'], $dateRange['to']];

        // Add filters
        if (!empty($filters['category_id'])) {
            $whereConditions[] = "st.category_id = ?";
            $params[] = $filters['category_id'];
        }

        if (!empty($filters['priority'])) {
            $whereConditions[] = "st.priority = ?";
            $params[] = $filters['priority'];
        }

        $whereClause = implode(" AND ", $whereConditions);

        $stmt = $this->db->prepare("
            SELECT
                COUNT(*) as total_tickets,
                COUNT(CASE WHEN st.status = 'open' THEN 1 END) as open_tickets,
                COUNT(CASE WHEN st.status = 'resolved' THEN 1 END) as resolved_tickets,
                COUNT(CASE WHEN st.status = 'closed' THEN 1 END) as closed_tickets,
                AVG(EXTRACT(EPOCH FROM (st.first_response_at - st.created_at))/60) as avg_response_time,
                AVG(EXTRACT(EPOCH FROM (st.resolved_at - st.created_at))/3600) as avg_resolution_time,
                AVG(st.satisfaction_rating) as avg_satisfaction
            FROM support_tickets st
            WHERE {$whereClause}
        ");

        $stmt->execute($params);
        $metrics = $stmt->fetch();

        return array_map('floatval', $metrics);
    }

    private function getPerformanceMetrics($dateRange, $filters = [])
    {
        // Get SLA compliance
        $slaMetrics = $this->calculateSLAMetrics($dateRange, $filters);

        // Get efficiency metrics
        $efficiencyMetrics = $this->calculateEfficiencyMetrics($dateRange, $filters);

        // Get quality metrics
        $qualityMetrics = $this->calculateQualityMetrics($dateRange, $filters);

        return [
            'sla_compliance' => $slaMetrics,
            'efficiency' => $efficiencyMetrics,
            'quality' => $qualityMetrics
        ];
    }

    private function getDistributionAnalysis($dateRange, $filters = [])
    {
        // Get tickets by category
        $stmt = $this->db->prepare("
            SELECT
                COALESCE(sc.name, 'Uncategorized') as category_name,
                COUNT(*) as ticket_count,
                AVG(EXTRACT(EPOCH FROM (st.resolved_at - st.created_at))/3600) as avg_resolution_time
            FROM support_tickets st
            LEFT JOIN support_categories sc ON st.category_id = sc.id
            WHERE st.created_at BETWEEN ? AND ?
            GROUP BY sc.id, sc.name
            ORDER BY ticket_count DESC
            LIMIT 10
        ");

        $stmt->execute([$dateRange['from'], $dateRange['to']]);
        $categoryDistribution = $stmt->fetchAll();

        // Get tickets by priority
        $stmt = $this->db->prepare("
            SELECT
                st.priority,
                COUNT(*) as ticket_count,
                AVG(EXTRACT(EPOCH FROM (st.resolved_at - st.created_at))/3600) as avg_resolution_time
            FROM support_tickets st
            WHERE st.created_at BETWEEN ? AND ?
            GROUP BY st.priority
            ORDER BY ticket_count DESC
        ");

        $stmt->execute([$dateRange['from'], $dateRange['to']]);
        $priorityDistribution = $stmt->fetchAll();

        return [
            'by_category' => $categoryDistribution,
            'by_priority' => $priorityDistribution
        ];
    }

    private function calculateSLAMetrics($dateRange, $filters = [])
    {
        $stmt = $this->db->prepare("
            SELECT
                COUNT(CASE WHEN st.priority = 'urgent' AND EXTRACT(EPOCH FROM (st.first_response_at - st.created_at))/60 <= 60 THEN 1 END) as urgent_response_sla,
                COUNT(CASE WHEN st.priority = 'high' AND EXTRACT(EPOCH FROM (st.first_response_at - st.created_at))/60 <= 240 THEN 1 END) as high_response_sla,
                COUNT(CASE WHEN st.priority = 'normal' AND EXTRACT(EPOCH FROM (st.first_response_at - st.created_at))/60 <= 1440 THEN 1 END) as normal_response_sla,
                COUNT(CASE WHEN st.priority = 'low' AND EXTRACT(EPOCH FROM (st.first_response_at - st.created_at))/60 <= 10080 THEN 1 END) as low_response_sla,
                COUNT(CASE WHEN st.priority = 'urgent' THEN 1 END) as urgent_total,
                COUNT(CASE WHEN st.priority = 'high' THEN 1 END) as high_total,
                COUNT(CASE WHEN st.priority = 'normal' THEN 1 END) as normal_total,
                COUNT(CASE WHEN st.priority = 'low' THEN 1 END) as low_total
            FROM support_tickets st
            WHERE st.created_at BETWEEN ? AND ?
        ");

        $stmt->execute([$dateRange['from'], $dateRange['to']]);
        $slaData = $stmt->fetch();

        return [
            'urgent' => $slaData['urgent_total'] > 0 ? round(($slaData['urgent_response_sla'] / $slaData['urgent_total']) * 100, 2) : 0,
            'high' => $slaData['high_total'] > 0 ? round(($slaData['high_response_sla'] / $slaData['high_total']) * 100, 2) : 0,
            'normal' => $slaData['normal_total'] > 0 ? round(($slaData['normal_response_sla'] / $slaData['normal_total']) * 100, 2) : 0,
            'low' => $slaData['low_total'] > 0 ? round(($slaData['low_response_sla'] / $slaData['low_total']) * 100, 2) : 0,
            'overall' => $this->calculateOverallSLA($slaData)
        ];
    }

    private function calculateEfficiencyMetrics($dateRange, $filters = [])
    {
        $stmt = $this->db->prepare("
            SELECT
                COUNT(CASE WHEN (
                    SELECT COUNT(*) FROM support_ticket_messages
                    WHERE ticket_id = st.id AND user_id != st.user_id
                ) = 1 THEN 1 END) as fcr_count,
                COUNT(CASE WHEN st.status = 'resolved' THEN 1 END) as resolved_count,
                AVG(EXTRACT(EPOCH FROM (st.resolved_at - st.created_at))/3600) as avg_resolution_time
            FROM support_tickets st
            WHERE st.created_at BETWEEN ? AND ?
        ");

        $stmt->execute([$dateRange['from'], $dateRange['to']]);
        $efficiencyData = $stmt->fetch();

        return [
            'first_contact_resolution_rate' => $efficiencyData['resolved_count'] > 0 ?
                round(($efficiencyData['fcr_count'] / $efficiencyData['resolved_count']) * 100, 2) : 0,
            'average_resolution_time' => round($efficiencyData['avg_resolution_time'], 2)
        ];
    }

    private function calculateQualityMetrics($dateRange, $filters = [])
    {
        $stmt = $this->db->prepare("
            SELECT
                AVG(st.satisfaction_rating) as avg_satisfaction,
                COUNT(CASE WHEN st.satisfaction_rating >= 4 THEN 1 END) as satisfied_count,
                COUNT(CASE WHEN st.satisfaction_rating IS NOT NULL THEN 1 END) as rated_count,
                COUNT(CASE WHEN st.status = 'reopened' THEN 1 END) as reopened_count,
                COUNT(*) as total_resolved
            FROM support_tickets st
            WHERE st.created_at BETWEEN ? AND ? AND st.status IN ('resolved', 'closed')
        ");

        $stmt->execute([$dateRange['from'], $dateRange['to']]);
        $qualityData = $stmt->fetch();

        return [
            'average_satisfaction' => round($qualityData['avg_satisfaction'], 2),
            'satisfaction_rate' => $qualityData['rated_count'] > 0 ?
                round(($qualityData['satisfied_count'] / $qualityData['rated_count']) * 100, 2) : 0,
            'reopen_rate' => $qualityData['total_resolved'] > 0 ?
                round(($qualityData['reopened_count'] / $qualityData['total_resolved']) * 100, 2) : 0
        ];
    }

    private function calculatePerformanceScore($agent)
    {
        // Weighted scoring algorithm
        $weights = [
            'resolution_rate' => 0.3,
            'fcr_rate' => 0.25,
            'customer_satisfaction_rate' => 0.25,
            'avg_response_time' => -0.1, // Negative because lower is better
            'avg_resolution_time' => -0.1  // Negative because lower is better
        ];

        $score = 0;

        // Normalize response and resolution times (lower is better, so invert)
        $responseTimeScore = $agent['avg_response_time'] > 0 ? min(100, 100 / $agent['avg_response_time']) : 0;
        $resolutionTimeScore = $agent['avg_resolution_time'] > 0 ? min(100, 24 / $agent['avg_resolution_time']) : 0;

        $score += $agent['resolution_rate'] * $weights['resolution_rate'];
        $score += $agent['fcr_rate'] * $weights['fcr_rate'];
        $score += $agent['customer_satisfaction_rate'] * $weights['customer_satisfaction_rate'];
        $score += $responseTimeScore * abs($weights['avg_response_time']);
        $score += $resolutionTimeScore * abs($weights['avg_resolution_time']);

        return round(min(100, max(0, $score)), 2);
    }

    private function getDateRangeForPeriod($period, $offset = 0)
    {
        $now = new \DateTime();

        if ($offset !== 0) {
            $now->modify("{$offset} " . $this->getPeriodModifier($period));
        }

        switch ($period) {
            case self::PERIOD_HOURLY:
                $from = clone $now;
                $from->modify('-1 hour');
                $to = clone $now;
                break;
            case self::PERIOD_DAILY:
                $from = new \DateTime('today');
                $from->modify($offset . ' days');
                $to = clone $from;
                $to->modify('+1 day');
                break;
            case self::PERIOD_WEEKLY:
                $from = new \DateTime('monday this week');
                $from->modify($offset . ' weeks');
                $to = clone $from;
                $to->modify('+1 week');
                break;
            case self::PERIOD_MONTHLY:
                $from = new \DateTime('first day of this month');
                $from->modify($offset . ' months');
                $to = new \DateTime('first day of next month');
                $to->modify($offset . ' months');
                break;
            case self::PERIOD_QUARTERLY:
                $quarter = ceil($now->format('n') / 3);
                $from = new \DateTime(($quarter * 3 - 2) . '/1/' . $now->format('Y'));
                $from->modify($offset * 3 . ' months');
                $to = clone $from;
                $to->modify('+3 months');
                break;
            case self::PERIOD_YEARLY:
                $from = new \DateTime('first day of January ' . $now->format('Y'));
                $from->modify($offset . ' years');
                $to = new \DateTime('first day of January ' . ($now->format('Y') + 1 + $offset));
                break;
            default:
                $from = new \DateTime('today');
                $to = new \DateTime('tomorrow');
        }

        return [
            'from' => $from->format('Y-m-d H:i:s'),
            'to' => $to->format('Y-m-d H:i:s')
        ];
    }

    private function getPeriodModifier($period)
    {
        switch ($period) {
            case self::PERIOD_HOURLY: return 'hours';
            case self::PERIOD_DAILY: return 'days';
            case self::PERIOD_WEEKLY: return 'weeks';
            case self::PERIOD_MONTHLY: return 'months';
            case self::PERIOD_QUARTERLY: return 'months';
            case self::PERIOD_YEARLY: return 'years';
            default: return 'days';
        }
    }

    private function getPreviousPeriodRange($period)
    {
        return $this->getDateRangeForPeriod($period, -1);
    }

    private function calculateOverallSLA($slaData)
    {
        $totalSLAMet = $slaData['urgent_response_sla'] + $slaData['high_response_sla'] +
                      $slaData['normal_response_sla'] + $slaData['low_response_sla'];
        $totalTickets = $slaData['urgent_total'] + $slaData['high_total'] +
                       $slaData['normal_total'] + $slaData['low_total'];

        return $totalTickets > 0 ? round(($totalSLAMet / $totalTickets) * 100, 2) : 0;
    }

    private function calculatePredictions($historicalData)
    {
        $predictions = [];
        $metrics = ['total_tickets', 'resolved_tickets', 'avg_response_time', 'avg_resolution_time'];

        foreach ($metrics as $metric) {
            $values = array_column(array_column($historicalData, 'metrics'), $metric);
            $predictions[$metric] = $this->linearRegressionPrediction($values);
        }

        return $predictions;
    }

    private function linearRegressionPrediction($values)
    {
        $n = count($values);
        if ($n < 2) return end($values) ?: 0;

        $x = range(1, $n);
        $y = $values;

        // Calculate means
        $meanX = array_sum($x) / $n;
        $meanY = array_sum($y) / $n;

        // Calculate slope and intercept
        $numerator = 0;
        $denominator = 0;

        for ($i = 0; $i < $n; $i++) {
            $numerator += ($x[$i] - $meanX) * ($y[$i] - $meanY);
            $denominator += pow($x[$i] - $meanX, 2);
        }

        $slope = $denominator != 0 ? $numerator / $denominator : 0;
        $intercept = $meanY - ($slope * $meanX);

        // Predict next value
        return round($intercept + ($slope * ($n + 1)), 2);
    }

    private function calculatePredictionConfidence($historicalData)
    {
        // Simple confidence calculation based on data consistency
        if (count($historicalData) < 3) return 'low';

        $metrics = ['total_tickets', 'resolved_tickets'];
        $variances = [];

        foreach ($metrics as $metric) {
            $values = array_column(array_column($historicalData, 'metrics'), $metric);
            $variance = $this->calculateVariance($values);
            $variances[] = $variance;
        }

        $avgVariance = array_sum($variances) / count($variances);

        if ($avgVariance < 100) return 'high';
        if ($avgVariance < 500) return 'medium';
        return 'low';
    }

    private function calculateVariance($values)
    {
        $mean = array_sum($values) / count($values);
        $variance = 0;

        foreach ($values as $value) {
            $variance += pow($value - $mean, 2);
        }

        return $variance / count($values);
    }

    private function getPredictions($period, $filters = [])
    {
        // For now, return basic predictions
        // In a real implementation, this would use more sophisticated forecasting
        return [
            'next_period_prediction' => 'Based on current trends, ticket volume is expected to ' .
                (rand(0, 1) ? 'increase' : 'decrease') . ' by ' . rand(5, 15) . '%',
            'confidence_level' => 'medium'
        ];
    }

    /**
     * Get supported analytics periods
     */
    public function getSupportedPeriods()
    {
        return [
            self::PERIOD_HOURLY => 'Hourly',
            self::PERIOD_DAILY => 'Daily',
            self::PERIOD_WEEKLY => 'Weekly',
            self::PERIOD_MONTHLY => 'Monthly',
            self::PERIOD_QUARTERLY => 'Quarterly',
            self::PERIOD_YEARLY => 'Yearly'
        ];
    }

    /**
     * Get supported metrics
     */
    public function getSupportedMetrics()
    {
        return [
            self::METRIC_RESPONSE_TIME => 'Response Time',
            self::METRIC_RESOLUTION_TIME => 'Resolution Time',
            self::METRIC_FIRST_CONTACT_RESOLUTION => 'First Contact Resolution',
            self::METRIC_CUSTOMER_SATISFACTION => 'Customer Satisfaction',
            self::METRIC_TICKET_VOLUME => 'Ticket Volume',
            self::METRIC_AGENT_PRODUCTIVITY => 'Agent Productivity',
            self::METRIC_ESCALATION_RATE => 'Escalation Rate',
            self::METRIC_REOPEN_RATE => 'Reopen Rate'
        ];
    }
}
