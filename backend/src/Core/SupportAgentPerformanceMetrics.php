<?php

namespace TPT\Core;

/**
 * Support Agent Performance Metrics
 * Tracks and analyzes support agent performance metrics
 */
class SupportAgentPerformanceMetrics
{
    private $db;
    private $logger;

    // Metric types
    const METRIC_RESPONSE_TIME = 'response_time';
    const METRIC_RESOLUTION_TIME = 'resolution_time';
    const METRIC_FIRST_RESPONSE_TIME = 'first_response_time';
    const METRIC_TICKETS_RESOLVED = 'tickets_resolved';
    const METRIC_TICKETS_ASSIGNED = 'tickets_assigned';
    const METRIC_CUSTOMER_SATISFACTION = 'customer_satisfaction';
    const METRIC_ESCALATION_RATE = 'escalation_rate';
    const METRIC_PRODUCTIVITY = 'productivity';
    const METRIC_AVAILABILITY = 'availability';

    // Time periods
    const PERIOD_HOURLY = 'hourly';
    const PERIOD_DAILY = 'daily';
    const PERIOD_WEEKLY = 'weekly';
    const PERIOD_MONTHLY = 'monthly';
    const PERIOD_QUARTERLY = 'quarterly';

    public function __construct($db, $logger = null)
    {
        $this->db = $db;
        $this->logger = $logger;
    }

    /**
     * Calculate performance metrics for an agent
     *
     * @param int $agentId Agent ID
     * @param string $period Time period
     * @param string $dateFrom Start date
     * @param string $dateTo End date
     * @return array Performance metrics
     */
    public function calculateAgentMetrics($agentId, $period = self::PERIOD_MONTHLY, $dateFrom = null, $dateTo = null)
    {
        try {
            // Set default date range if not provided
            if (!$dateFrom || !$dateTo) {
                $dates = $this->getDefaultDateRange($period);
                $dateFrom = $dates['from'];
                $dateTo = $dates['to'];
            }

            $metrics = [];

            // Basic ticket metrics
            $metrics['tickets'] = $this->getTicketMetrics($agentId, $dateFrom, $dateTo);

            // Response time metrics
            $metrics['response_times'] = $this->getResponseTimeMetrics($agentId, $dateFrom, $dateTo);

            // Resolution metrics
            $metrics['resolution'] = $this->getResolutionMetrics($agentId, $dateFrom, $dateTo);

            // Customer satisfaction
            $metrics['satisfaction'] = $this->getCustomerSatisfactionMetrics($agentId, $dateFrom, $dateTo);

            // Productivity metrics
            $metrics['productivity'] = $this->getProductivityMetrics($agentId, $dateFrom, $dateTo);

            // Escalation metrics
            $metrics['escalation'] = $this->getEscalationMetrics($agentId, $dateFrom, $dateTo);

            // Availability metrics
            $metrics['availability'] = $this->getAvailabilityMetrics($agentId, $dateFrom, $dateTo);

            // Calculate overall score
            $metrics['overall_score'] = $this->calculateOverallScore($metrics);

            return [
                'success' => true,
                'agent_id' => $agentId,
                'period' => $period,
                'date_from' => $dateFrom,
                'date_to' => $dateTo,
                'metrics' => $metrics
            ];

        } catch (\Exception $e) {
            $this->logger && $this->logger->error('Calculate agent metrics failed: ' . $e->getMessage());
            return ['success' => false, 'message' => 'Failed to calculate agent metrics'];
        }
    }

    /**
     * Get ticket-related metrics
     */
    private function getTicketMetrics($agentId, $dateFrom, $dateTo)
    {
        $stmt = $this->db->prepare("
            SELECT
                COUNT(*) as total_assigned,
                COUNT(CASE WHEN status = 'resolved' THEN 1 END) as resolved,
                COUNT(CASE WHEN status = 'closed' THEN 1 END) as closed,
                COUNT(CASE WHEN status = 'pending' THEN 1 END) as pending,
                COUNT(CASE WHEN status = 'in_progress' THEN 1 END) as in_progress,
                COUNT(CASE WHEN priority = 'urgent' THEN 1 END) as urgent_tickets,
                COUNT(CASE WHEN priority = 'high' THEN 1 END) as high_priority_tickets,
                AVG(CASE WHEN resolved_at IS NOT NULL THEN
                    EXTRACT(EPOCH FROM (resolved_at - created_at))/3600
                END) as avg_resolution_hours
            FROM support_tickets
            WHERE assigned_agent_id = ? AND created_at BETWEEN ? AND ?
        ");

        $stmt->execute([$agentId, $dateFrom, $dateTo]);
        $result = $stmt->fetch();

        // Calculate rates
        $totalAssigned = (int)$result['total_assigned'];
        $result['resolution_rate'] = $totalAssigned > 0 ?
            round(($result['resolved'] / $totalAssigned) * 100, 2) : 0;
        $result['closure_rate'] = $totalAssigned > 0 ?
            round(($result['closed'] / $totalAssigned) * 100, 2) : 0;

        return $result;
    }

    /**
     * Get response time metrics
     */
    private function getResponseTimeMetrics($agentId, $dateFrom, $dateTo)
    {
        // First response time
        $stmt = $this->db->prepare("
            SELECT
                AVG(EXTRACT(EPOCH FROM (first_response_at - st.created_at))/60) as avg_first_response_minutes,
                MIN(EXTRACT(EPOCH FROM (first_response_at - st.created_at))/60) as min_first_response_minutes,
                MAX(EXTRACT(EPOCH FROM (first_response_at - st.created_at))/60) as max_first_response_minutes,
                COUNT(CASE WHEN first_response_at <= st.created_at + INTERVAL '1 hour' THEN 1 END) as responses_within_1hr,
                COUNT(CASE WHEN first_response_at <= st.created_at + INTERVAL '4 hours' THEN 1 END) as responses_within_4hrs,
                COUNT(CASE WHEN first_response_at <= st.created_at + INTERVAL '24 hours' THEN 1 END) as responses_within_24hrs
            FROM support_tickets st
            WHERE st.assigned_agent_id = ? AND st.created_at BETWEEN ? AND ?
                AND st.first_response_at IS NOT NULL
        ");

        $stmt->execute([$agentId, $dateFrom, $dateTo]);
        $firstResponse = $stmt->fetch();

        // Overall response time (average time between messages)
        $stmt = $this->db->prepare("
            SELECT
                AVG(EXTRACT(EPOCH FROM (stm.created_at - LAG(stm.created_at) OVER (
                    PARTITION BY stm.ticket_id ORDER BY stm.created_at
                )))/60) as avg_response_time_minutes
            FROM support_ticket_messages stm
            JOIN support_tickets st ON stm.ticket_id = st.id
            WHERE st.assigned_agent_id = ? AND stm.created_at BETWEEN ? AND ?
                AND stm.is_internal = false
        ");

        $stmt->execute([$agentId, $dateFrom, $dateTo]);
        $overallResponse = $stmt->fetch();

        return array_merge($firstResponse, $overallResponse);
    }

    /**
     * Get resolution metrics
     */
    private function getResolutionMetrics($agentId, $dateFrom, $dateTo)
    {
        $stmt = $this->db->prepare("
            SELECT
                AVG(EXTRACT(EPOCH FROM (resolved_at - created_at))/3600) as avg_resolution_hours,
                AVG(EXTRACT(EPOCH FROM (resolved_at - first_response_at))/3600) as avg_resolution_after_first_response,
                MIN(EXTRACT(EPOCH FROM (resolved_at - created_at))/3600) as fastest_resolution_hours,
                MAX(EXTRACT(EPOCH FROM (resolved_at - created_at))/3600) as slowest_resolution_hours,
                COUNT(CASE WHEN resolved_at <= created_at + INTERVAL '1 hour' THEN 1 END) as resolved_within_1hr,
                COUNT(CASE WHEN resolved_at <= created_at + INTERVAL '4 hours' THEN 1 END) as resolved_within_4hrs,
                COUNT(CASE WHEN resolved_at <= created_at + INTERVAL '24 hours' THEN 1 END) as resolved_within_24hrs,
                COUNT(CASE WHEN resolved_at <= created_at + INTERVAL '7 days' THEN 1 END) as resolved_within_7days
            FROM support_tickets
            WHERE assigned_agent_id = ? AND resolved_at IS NOT NULL
                AND created_at BETWEEN ? AND ?
        ");

        $stmt->execute([$agentId, $dateFrom, $dateTo]);
        return $stmt->fetch();
    }

    /**
     * Get customer satisfaction metrics
     */
    private function getCustomerSatisfactionMetrics($agentId, $dateFrom, $dateTo)
    {
        $stmt = $this->db->prepare("
            SELECT
                AVG(rating) as avg_rating,
                COUNT(CASE WHEN rating >= 4 THEN 1 END) as satisfied_customers,
                COUNT(CASE WHEN rating = 5 THEN 1 END) as very_satisfied_customers,
                COUNT(CASE WHEN rating <= 2 THEN 1 END) as dissatisfied_customers,
                COUNT(*) as total_ratings
            FROM support_ticket_ratings str
            JOIN support_tickets st ON str.ticket_id = st.id
            WHERE st.assigned_agent_id = ? AND str.created_at BETWEEN ? AND ?
        ");

        $stmt->execute([$agentId, $dateFrom, $dateTo]);
        $result = $stmt->fetch();

        // Calculate satisfaction rate
        $totalRatings = (int)$result['total_ratings'];
        $result['satisfaction_rate'] = $totalRatings > 0 ?
            round(($result['satisfied_customers'] / $totalRatings) * 100, 2) : 0;

        return $result;
    }

    /**
     * Get productivity metrics
     */
    private function getProductivityMetrics($agentId, $dateFrom, $dateTo)
    {
        // Messages sent per day
        $stmt = $this->db->prepare("
            SELECT
                COUNT(*) as total_messages,
                COUNT(DISTINCT DATE(stm.created_at)) as active_days,
                AVG(daily_count) as avg_messages_per_day
            FROM support_ticket_messages stm
            JOIN support_tickets st ON stm.ticket_id = st.id
            LEFT JOIN (
                SELECT
                    DATE(created_at) as message_date,
                    COUNT(*) as daily_count
                FROM support_ticket_messages stm2
                JOIN support_tickets st2 ON stm2.ticket_id = st2.id
                WHERE st2.assigned_agent_id = ? AND stm2.created_at BETWEEN ? AND ?
                GROUP BY DATE(created_at)
            ) daily ON DATE(stm.created_at) = daily.message_date
            WHERE st.assigned_agent_id = ? AND stm.created_at BETWEEN ? AND ?
        ");

        $stmt->execute([$agentId, $dateFrom, $dateTo, $agentId, $dateFrom, $dateTo]);
        $messages = $stmt->fetch();

        // Tickets handled per day
        $stmt = $this->db->prepare("
            SELECT
                COUNT(DISTINCT st.id) as total_tickets,
                COUNT(DISTINCT DATE(st.created_at)) as active_days,
                AVG(daily_count) as avg_tickets_per_day
            FROM support_tickets st
            LEFT JOIN (
                SELECT
                    DATE(created_at) as ticket_date,
                    COUNT(*) as daily_count
                FROM support_tickets
                WHERE assigned_agent_id = ? AND created_at BETWEEN ? AND ?
                GROUP BY DATE(created_at)
            ) daily ON DATE(st.created_at) = daily.ticket_date
            WHERE st.assigned_agent_id = ? AND st.created_at BETWEEN ? AND ?
        ");

        $stmt->execute([$agentId, $dateFrom, $dateTo, $agentId, $dateFrom, $dateTo]);
        $tickets = $stmt->fetch();

        return array_merge($messages, $tickets);
    }

    /**
     * Get escalation metrics
     */
    private function getEscalationMetrics($agentId, $dateFrom, $dateTo)
    {
        $stmt = $this->db->prepare("
            SELECT
                COUNT(*) as total_escalations,
                COUNT(DISTINCT st.id) as tickets_escalated
            FROM support_audit_log sa
            JOIN support_tickets st ON sa.ticket_id = st.id
            WHERE sa.event_type = 'escalated' AND st.assigned_agent_id = ?
                AND sa.created_at BETWEEN ? AND ?
        ");

        $stmt->execute([$agentId, $dateFrom, $dateTo]);
        $result = $stmt->fetch();

        // Get total tickets assigned to calculate escalation rate
        $stmt = $this->db->prepare("
            SELECT COUNT(*) as total_assigned
            FROM support_tickets
            WHERE assigned_agent_id = ? AND created_at BETWEEN ? AND ?
        ");

        $stmt->execute([$agentId, $dateFrom, $dateTo]);
        $totalAssigned = $stmt->fetch()['total_assigned'];

        $result['escalation_rate'] = $totalAssigned > 0 ?
            round(($result['tickets_escalated'] / $totalAssigned) * 100, 2) : 0;

        return $result;
    }

    /**
     * Get availability metrics
     */
    private function getAvailabilityMetrics($agentId, $dateFrom, $dateTo)
    {
        // This would typically integrate with a time tracking or scheduling system
        // For now, we'll calculate based on active days and login patterns

        $stmt = $this->db->prepare("
            SELECT
                COUNT(DISTINCT DATE(created_at)) as active_days,
                COUNT(DISTINCT DATE(created_at)) as days_with_activity
            FROM support_audit_log
            WHERE user_id = ? AND created_at BETWEEN ? AND ?
        ");

        $stmt->execute([$agentId, $dateFrom, $dateTo]);
        $result = $stmt->fetch();

        // Calculate total days in period
        $startDate = new \DateTime($dateFrom);
        $endDate = new \DateTime($dateTo);
        $totalDays = $startDate->diff($endDate)->days + 1;

        // Calculate working days (excluding weekends)
        $workingDays = 0;
        $currentDate = clone $startDate;
        while ($currentDate <= $endDate) {
            if ($currentDate->format('N') < 6) { // Monday to Friday
                $workingDays++;
            }
            $currentDate->modify('+1 day');
        }

        $result['total_days'] = $totalDays;
        $result['working_days'] = $workingDays;
        $result['availability_rate'] = $workingDays > 0 ?
            round(($result['active_days'] / $workingDays) * 100, 2) : 0;

        return $result;
    }

    /**
     * Calculate overall performance score
     */
    private function calculateOverallScore($metrics)
    {
        $score = 0;
        $weights = [
            'resolution_rate' => 0.25,
            'response_time' => 0.20,
            'satisfaction_rate' => 0.25,
            'productivity' => 0.15,
            'escalation_rate' => 0.15
        ];

        // Resolution rate score (0-100)
        $resolutionScore = min(100, $metrics['tickets']['resolution_rate'] * 2);

        // Response time score (inverse relationship - faster is better)
        $avgResponseMinutes = $metrics['response_times']['avg_first_response_minutes'] ?? 0;
        $responseScore = $avgResponseMinutes > 0 ?
            max(0, 100 - ($avgResponseMinutes / 60) * 10) : 100;

        // Satisfaction score
        $satisfactionScore = $metrics['satisfaction']['satisfaction_rate'] ?? 0;

        // Productivity score (based on tickets per day)
        $avgTicketsPerDay = $metrics['productivity']['avg_tickets_per_day'] ?? 0;
        $productivityScore = min(100, $avgTicketsPerDay * 10);

        // Escalation score (inverse relationship - lower is better)
        $escalationRate = $metrics['escalation']['escalation_rate'] ?? 0;
        $escalationScore = max(0, 100 - $escalationRate * 5);

        $score = (
            $resolutionScore * $weights['resolution_rate'] +
            $responseScore * $weights['response_time'] +
            $satisfactionScore * $weights['satisfaction_rate'] +
            $productivityScore * $weights['productivity'] +
            $escalationScore * $weights['escalation_rate']
        );

        return [
            'overall_score' => round($score, 2),
            'breakdown' => [
                'resolution_score' => round($resolutionScore, 2),
                'response_score' => round($responseScore, 2),
                'satisfaction_score' => round($satisfactionScore, 2),
                'productivity_score' => round($productivityScore, 2),
                'escalation_score' => round($escalationScore, 2)
            ]
        ];
    }

    /**
     * Get team performance comparison
     *
     * @param int $agentId Agent to compare
     * @param string $period Time period
     * @param string $dateFrom Start date
     * @param string $dateTo End date
     * @return array Comparison data
     */
    public function getTeamComparison($agentId, $period = self::PERIOD_MONTHLY, $dateFrom = null, $dateTo = null)
    {
        try {
            if (!$dateFrom || !$dateTo) {
                $dates = $this->getDefaultDateRange($period);
                $dateFrom = $dates['from'];
                $dateTo = $dates['to'];
            }

            // Get agent's metrics
            $agentMetrics = $this->calculateAgentMetrics($agentId, $period, $dateFrom, $dateTo);

            if (!$agentMetrics['success']) {
                return $agentMetrics;
            }

            // Get team averages
            $teamAverages = $this->getTeamAverages($dateFrom, $dateTo);

            // Calculate percentiles
            $percentiles = $this->calculatePercentiles($agentId, $dateFrom, $dateTo);

            return [
                'success' => true,
                'agent_metrics' => $agentMetrics['metrics'],
                'team_averages' => $teamAverages,
                'percentiles' => $percentiles,
                'comparison' => $this->generateComparison($agentMetrics['metrics'], $teamAverages)
            ];

        } catch (\Exception $e) {
            $this->logger && $this->logger->error('Get team comparison failed: ' . $e->getMessage());
            return ['success' => false, 'message' => 'Failed to get team comparison'];
        }
    }

    /**
     * Get team averages
     */
    private function getTeamAverages($dateFrom, $dateTo)
    {
        $stmt = $this->db->prepare("
            SELECT
                AVG(ticket_count) as avg_tickets_resolved,
                AVG(avg_response_time) as avg_response_time,
                AVG(resolution_rate) as avg_resolution_rate,
                AVG(satisfaction_rate) as avg_satisfaction_rate
            FROM (
                SELECT
                    st.assigned_agent_id,
                    COUNT(st.id) as ticket_count,
                    AVG(EXTRACT(EPOCH FROM (st.first_response_at - st.created_at))/60) as avg_response_time,
                    (COUNT(CASE WHEN st.status = 'resolved' THEN 1 END) * 100.0 / COUNT(*)) as resolution_rate,
                    AVG(str.rating) as satisfaction_rate
                FROM support_tickets st
                LEFT JOIN support_ticket_ratings str ON st.id = str.ticket_id
                WHERE st.assigned_agent_id IS NOT NULL
                    AND st.created_at BETWEEN ? AND ?
                GROUP BY st.assigned_agent_id
            ) agent_stats
        ");

        $stmt->execute([$dateFrom, $dateTo]);
        return $stmt->fetch();
    }

    /**
     * Calculate percentiles for agent
     */
    private function calculatePercentiles($agentId, $dateFrom, $dateTo)
    {
        // This is a simplified percentile calculation
        // In a real implementation, you might use more sophisticated statistical methods

        $stmt = $this->db->prepare("
            SELECT
                COUNT(CASE WHEN agent_tickets < user_tickets THEN 1 END) * 100.0 / COUNT(*) as tickets_percentile,
                COUNT(CASE WHEN agent_response < user_response THEN 1 END) * 100.0 / COUNT(*) as response_percentile,
                COUNT(CASE WHEN agent_resolution > user_resolution THEN 1 END) * 100.0 / COUNT(*) as resolution_percentile
            FROM (
                SELECT
                    st.assigned_agent_id,
                    COUNT(st.id) as agent_tickets,
                    AVG(EXTRACT(EPOCH FROM (st.first_response_at - st.created_at))/60) as agent_response,
                    (COUNT(CASE WHEN st.status = 'resolved' THEN 1 END) * 100.0 / COUNT(*)) as agent_resolution,
                    (SELECT COUNT(*) FROM support_tickets WHERE assigned_agent_id = ? AND created_at BETWEEN ? AND ?) as user_tickets,
                    (SELECT AVG(EXTRACT(EPOCH FROM (first_response_at - created_at))/60) FROM support_tickets WHERE assigned_agent_id = ? AND created_at BETWEEN ? AND ?) as user_response,
                    (SELECT COUNT(CASE WHEN status = 'resolved' THEN 1 END) * 100.0 / COUNT(*) FROM support_tickets WHERE assigned_agent_id = ? AND created_at BETWEEN ? AND ?) as user_resolution
                FROM support_tickets st
                WHERE st.assigned_agent_id IS NOT NULL
                    AND st.created_at BETWEEN ? AND ?
                GROUP BY st.assigned_agent_id
            ) rankings
        ");

        $stmt->execute([$agentId, $dateFrom, $dateTo, $agentId, $dateFrom, $dateTo, $agentId, $dateFrom, $dateTo, $dateFrom, $dateTo]);
        return $stmt->fetch();
    }

    /**
     * Generate comparison analysis
     */
    private function generateComparison($agentMetrics, $teamAverages)
    {
        $comparison = [];

        // Tickets resolved comparison
        $agentTickets = $agentMetrics['tickets']['resolved'] ?? 0;
        $teamAvgTickets = $teamAverages['avg_tickets_resolved'] ?? 0;
        $comparison['tickets_vs_team'] = $this->calculateDifference($agentTickets, $teamAvgTickets);

        // Response time comparison
        $agentResponse = $agentMetrics['response_times']['avg_first_response_minutes'] ?? 0;
        $teamAvgResponse = $teamAverages['avg_response_time'] ?? 0;
        $comparison['response_vs_team'] = $this->calculateDifference($agentResponse, $teamAvgResponse, true); // Lower is better

        // Resolution rate comparison
        $agentResolution = $agentMetrics['tickets']['resolution_rate'] ?? 0;
        $teamAvgResolution = $teamAverages['avg_resolution_rate'] ?? 0;
        $comparison['resolution_vs_team'] = $this->calculateDifference($agentResolution, $teamAvgResolution);

        // Satisfaction comparison
        $agentSatisfaction = $agentMetrics['satisfaction']['satisfaction_rate'] ?? 0;
        $teamAvgSatisfaction = $teamAverages['avg_satisfaction_rate'] ?? 0;
        $comparison['satisfaction_vs_team'] = $this->calculateDifference($agentSatisfaction, $teamAvgSatisfaction);

        return $comparison;
    }

    /**
     * Calculate difference between agent and team metrics
     */
    private function calculateDifference($agentValue, $teamValue, $lowerIsBetter = false)
    {
        if ($teamValue == 0) {
            return ['difference' => 0, 'percentage' => 0, 'status' => 'neutral'];
        }

        if ($lowerIsBetter) {
            $difference = $teamValue - $agentValue;
            $percentage = round(($difference / $teamValue) * 100, 2);
        } else {
            $difference = $agentValue - $teamValue;
            $percentage = round(($difference / $teamValue) * 100, 2);
        }

        $status = 'neutral';
        if ($percentage > 10) {
            $status = 'above_average';
        } elseif ($percentage < -10) {
            $status = 'below_average';
        }

        return [
            'agent_value' => round($agentValue, 2),
            'team_average' => round($teamValue, 2),
            'difference' => round($difference, 2),
            'percentage' => $percentage,
            'status' => $status
        ];
    }

    /**
     * Get performance trends over time
     *
     * @param int $agentId Agent ID
     * @param string $period Time period
     * @param int $intervals Number of intervals to return
     * @return array Performance trends
     */
    public function getPerformanceTrends($agentId, $period = self::PERIOD_WEEKLY, $intervals = 12)
    {
        try {
            $trends = [];
            $intervalFormat = $this->getIntervalFormat($period);

            for ($i = $intervals - 1; $i >= 0; $i--) {
                $date = $this->getIntervalDate($period, $i);
                $nextDate = $this->getIntervalDate($period, $i - 1);

                $metrics = $this->calculateAgentMetrics($agentId, $period, $date, $nextDate);

                if ($metrics['success']) {
                    $trends[] = [
                        'period' => date($intervalFormat, strtotime($date)),
                        'metrics' => $metrics['metrics']
                    ];
                }
            }

            return [
                'success' => true,
                'trends' => array_reverse($trends),
                'period' => $period,
                'intervals' => $intervals
            ];

        } catch (\Exception $e) {
            $this->logger && $this->logger->error('Get performance trends failed: ' . $e->getMessage());
            return ['success' => false, 'message' => 'Failed to get performance trends'];
        }
    }

    /**
     * Get default date range for period
     */
    private function getDefaultDateRange($period)
    {
        $now = new \DateTime();

        switch ($period) {
            case self::PERIOD_HOURLY:
                $from = $now->modify('-24 hours');
                $to = new \DateTime();
                break;
            case self::PERIOD_DAILY:
                $from = $now->modify('-30 days');
                $to = new \DateTime();
                break;
            case self::PERIOD_WEEKLY:
                $from = $now->modify('-12 weeks');
                $to = new \DateTime();
                break;
            case self::PERIOD_MONTHLY:
                $from = $now->modify('-12 months');
                $to = new \DateTime();
                break;
            case self::PERIOD_QUARTERLY:
                $from = $now->modify('-4 quarters');
                $to = new \DateTime();
                break;
            default:
                $from = $now->modify('-30 days');
                $to = new \DateTime();
        }

        return [
            'from' => $from->format('Y-m-d H:i:s'),
            'to' => $to->format('Y-m-d H:i:s')
        ];
    }

    /**
     * Get interval format for period
     */
    private function getIntervalFormat($period)
    {
        switch ($period) {
            case self::PERIOD_HOURLY:
                return 'Y-m-d H:i';
            case self::PERIOD_DAILY:
                return 'Y-m-d';
            case self::PERIOD_WEEKLY:
                return 'Y-W';
            case self::PERIOD_MONTHLY:
                return 'Y-m';
            case self::PERIOD_QUARTERLY:
                return 'Y-m';
            default:
                return 'Y-m-d';
        }
    }

    /**
     * Get interval date
     */
    private function getIntervalDate($period, $offset)
    {
        $now = new \DateTime();

        switch ($period) {
            case self::PERIOD_HOURLY:
                $now->modify("{$offset} hours");
                break;
            case self::PERIOD_DAILY:
                $now->modify("{$offset} days");
                break;
            case self::PERIOD_WEEKLY:
                $now->modify("{$offset} weeks");
                break;
            case self::PERIOD_MONTHLY:
                $now->modify("{$offset} months");
                break;
            case self::PERIOD_QUARTERLY:
                $offset *= 3;
                $now->modify("{$offset} months");
                break;
        }

        return $now->format('Y-m-d H:i:s');
    }

    /**
     * Get supported metric types
     */
    public function getSupportedMetrics()
    {
        return [
            self::METRIC_RESPONSE_TIME => 'Response Time',
            self::METRIC_RESOLUTION_TIME => 'Resolution Time',
            self::METRIC_FIRST_RESPONSE_TIME => 'First Response Time',
            self::METRIC_TICKETS_RESOLVED => 'Tickets Resolved',
            self::METRIC_TICKETS_ASSIGNED => 'Tickets Assigned',
            self::METRIC_CUSTOMER_SATISFACTION => 'Customer Satisfaction',
            self::METRIC_ESCALATION_RATE => 'Escalation Rate',
            self::METRIC_PRODUCTIVITY => 'Productivity',
            self::METRIC_AVAILABILITY => 'Availability'
        ];
    }

    /**
     * Get supported time periods
     */
    public function getSupportedPeriods()
    {
        return [
            self::PERIOD_HOURLY => 'Hourly',
            self::PERIOD_DAILY => 'Daily',
            self::PERIOD_WEEKLY => 'Weekly',
            self::PERIOD_MONTHLY => 'Monthly',
            self::PERIOD_QUARTERLY => 'Quarterly'
        ];
    }
}
