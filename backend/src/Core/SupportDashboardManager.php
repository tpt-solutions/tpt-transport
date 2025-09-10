<?php

namespace TPT\Core;

/**
 * Support Dashboard Manager
 * Provides live queue management and dashboard functionality for support system
 */
class SupportDashboardManager
{
    private $db;
    private $logger;
    private $ticketManager;

    // Dashboard metrics
    const METRIC_TOTAL_TICKETS = 'total_tickets';
    const METRIC_OPEN_TICKETS = 'open_tickets';
    const METRIC_RESOLVED_TICKETS = 'resolved_tickets';
    const METRIC_AVERAGE_RESPONSE_TIME = 'avg_response_time';
    const METRIC_AVERAGE_RESOLUTION_TIME = 'avg_resolution_time';
    const METRIC_CUSTOMER_SATISFACTION = 'customer_satisfaction';
    const METRIC_AGENT_WORKLOAD = 'agent_workload';
    const METRIC_QUEUE_LENGTH = 'queue_length';

    // Time periods for metrics
    const PERIOD_TODAY = 'today';
    const PERIOD_WEEK = 'week';
    const PERIOD_MONTH = 'month';
    const PERIOD_QUARTER = 'quarter';

    public function __construct($db, $logger = null)
    {
        $this->db = $db;
        $this->logger = $logger;
        $this->ticketManager = new SupportTicketManager($db, $logger);
    }

    /**
     * Get dashboard overview data
     *
     * @param array $filters Optional filters
     * @return array Dashboard overview
     */
    public function getDashboardOverview($filters = [])
    {
        try {
            $period = $filters['period'] ?? self::PERIOD_TODAY;
            $dateRange = $this->getDateRangeForPeriod($period);

            $overview = [
                'period' => $period,
                'date_from' => $dateRange['from'],
                'date_to' => $dateRange['to'],
                'metrics' => [],
                'queues' => [],
                'agents' => [],
                'recent_activity' => []
            ];

            // Get key metrics
            $overview['metrics'] = $this->getKeyMetrics($dateRange['from'], $dateRange['to']);

            // Get queue status
            $overview['queues'] = $this->getQueueStatus();

            // Get agent status
            $overview['agents'] = $this->getAgentStatus();

            // Get recent activity
            $overview['recent_activity'] = $this->getRecentActivity(10);

            return [
                'success' => true,
                'overview' => $overview
            ];

        } catch (\Exception $e) {
            $this->logger && $this->logger->error('Dashboard overview failed: ' . $e->getMessage());
            return ['success' => false, 'message' => 'Failed to get dashboard overview'];
        }
    }

    /**
     * Get live queue data
     *
     * @param array $filters Optional filters
     * @return array Live queue data
     */
    public function getLiveQueueData($filters = [])
    {
        try {
            $queueData = [
                'total_queues' => 0,
                'queues' => [],
                'unassigned_tickets' => 0,
                'overdue_tickets' => 0,
                'urgent_tickets' => 0
            ];

            // Get tickets by status and priority
            $stmt = $this->db->prepare("
                SELECT
                    status,
                    priority,
                    COUNT(*) as count,
                    COUNT(CASE WHEN assigned_agent_id IS NULL THEN 1 END) as unassigned,
                    COUNT(CASE WHEN
                        (priority = 'urgent' AND created_at < NOW() - INTERVAL '1 hour') OR
                        (priority = 'high' AND created_at < NOW() - INTERVAL '4 hours') OR
                        (priority = 'normal' AND created_at < NOW() - INTERVAL '24 hours') OR
                        (priority = 'low' AND created_at < NOW() - INTERVAL '7 days')
                    THEN 1 END) as overdue
                FROM support_tickets
                WHERE status IN ('open', 'pending', 'in_progress')
                GROUP BY status, priority
                ORDER BY
                    CASE priority
                        WHEN 'urgent' THEN 1
                        WHEN 'high' THEN 2
                        WHEN 'normal' THEN 3
                        WHEN 'low' THEN 4
                    END,
                    status
            ");

            $stmt->execute();
            $queueStats = $stmt->fetchAll();

            // Organize by priority queues
            $queues = [
                'urgent' => ['name' => 'Urgent', 'tickets' => 0, 'unassigned' => 0, 'overdue' => 0],
                'high' => ['name' => 'High Priority', 'tickets' => 0, 'unassigned' => 0, 'overdue' => 0],
                'normal' => ['name' => 'Normal', 'tickets' => 0, 'unassigned' => 0, 'overdue' => 0],
                'low' => ['name' => 'Low Priority', 'tickets' => 0, 'unassigned' => 0, 'overdue' => 0]
            ];

            foreach ($queueStats as $stat) {
                $priority = $stat['priority'];
                if (isset($queues[$priority])) {
                    $queues[$priority]['tickets'] += $stat['count'];
                    $queues[$priority]['unassigned'] += $stat['unassigned'];
                    $queues[$priority]['overdue'] += $stat['overdue'];

                    $queueData['unassigned_tickets'] += $stat['unassigned'];
                    $queueData['overdue_tickets'] += $stat['overdue'];
                }
            }

            // Count urgent tickets
            $stmt = $this->db->prepare("
                SELECT COUNT(*) as urgent_count
                FROM support_tickets
                WHERE status IN ('open', 'pending', 'in_progress') AND priority = 'urgent'
            ");

            $stmt->execute();
            $queueData['urgent_tickets'] = $stmt->fetch()['urgent_count'];

            $queueData['queues'] = array_values($queues);
            $queueData['total_queues'] = count($queues);

            return [
                'success' => true,
                'queue_data' => $queueData
            ];

        } catch (\Exception $e) {
            $this->logger && $this->logger->error('Live queue data failed: ' . $e->getMessage());
            return ['success' => false, 'message' => 'Failed to get live queue data'];
        }
    }

    /**
     * Get agent workload data
     *
     * @return array Agent workload data
     */
    public function getAgentWorkloadData()
    {
        try {
            $stmt = $this->db->prepare("
                SELECT
                    u.id,
                    u.name,
                    u.email,
                    COUNT(st.id) as assigned_tickets,
                    COUNT(CASE WHEN st.status = 'in_progress' THEN 1 END) as active_tickets,
                    COUNT(CASE WHEN st.priority = 'urgent' THEN 1 END) as urgent_tickets,
                    COUNT(CASE WHEN st.status = 'resolved' AND st.updated_at >= CURRENT_DATE THEN 1 END) as resolved_today,
                    AVG(EXTRACT(EPOCH FROM (st.first_response_at - st.created_at))/60) as avg_response_time_minutes,
                    MAX(st.updated_at) as last_activity
                FROM users u
                LEFT JOIN support_tickets st ON u.id = st.assigned_agent_id AND st.status IN ('open', 'pending', 'in_progress')
                WHERE u.id IN (
                    SELECT ur.user_id FROM user_roles ur
                    JOIN roles r ON ur.role_id = r.id
                    WHERE r.name LIKE 'support_%'
                )
                GROUP BY u.id, u.name, u.email
                ORDER BY assigned_tickets DESC, urgent_tickets DESC
            ");

            $stmt->execute();
            $agents = $stmt->fetchAll();

            // Calculate workload scores
            foreach ($agents as &$agent) {
                $agent['workload_score'] = $this->calculateWorkloadScore($agent);
                $agent['capacity_percentage'] = $this->calculateCapacityPercentage($agent);
                $agent['status'] = $this->determineAgentStatus($agent);
            }

            return [
                'success' => true,
                'agents' => $agents,
                'total_agents' => count($agents),
                'avg_workload' => count($agents) > 0 ? array_sum(array_column($agents, 'workload_score')) / count($agents) : 0
            ];

        } catch (\Exception $e) {
            $this->logger && $this->logger->error('Agent workload data failed: ' . $e->getMessage());
            return ['success' => false, 'message' => 'Failed to get agent workload data'];
        }
    }

    /**
     * Get real-time dashboard updates
     *
     * @param string $lastUpdate Timestamp of last update
     * @return array Real-time updates
     */
    public function getRealTimeUpdates($lastUpdate = null)
    {
        try {
            $updates = [
                'new_tickets' => [],
                'status_changes' => [],
                'assignments' => [],
                'messages' => [],
                'timestamp' => date('Y-m-d H:i:s')
            ];

            $whereClause = "";
            $params = [];

            if ($lastUpdate) {
                $whereClause = "WHERE created_at > ?";
                $params[] = $lastUpdate;
            }

            // Get new tickets
            $stmt = $this->db->prepare("
                SELECT
                    st.id, st.subject, st.priority, st.status, st.created_at,
                    u.name as user_name, sc.name as category_name
                FROM support_tickets st
                LEFT JOIN users u ON st.user_id = u.id
                LEFT JOIN support_categories sc ON st.category_id = sc.id
                {$whereClause}
                ORDER BY st.created_at DESC
                LIMIT 10
            ");

            $stmt->execute($params);
            $updates['new_tickets'] = $stmt->fetchAll();

            // Get recent status changes from audit log
            $stmt = $this->db->prepare("
                SELECT
                    sa.ticket_id, sa.event_type, sa.description, sa.created_at,
                    JSON_EXTRACT(sa.details, '$.old_status') as old_status,
                    JSON_EXTRACT(sa.details, '$.new_status') as new_status,
                    u.name as user_name
                FROM support_audit_log sa
                LEFT JOIN users u ON sa.user_id = u.id
                WHERE sa.event_type = 'ticket_status_changed' {$whereClause}
                ORDER BY sa.created_at DESC
                LIMIT 20
            ");

            $stmt->execute($params);
            $updates['status_changes'] = $stmt->fetchAll();

            // Get recent assignments
            $stmt = $this->db->prepare("
                SELECT
                    sa.ticket_id, sa.description, sa.created_at,
                    JSON_EXTRACT(sa.details, '$.assigned_to') as assigned_to,
                    u.name as assigned_by_name,
                    ua.name as assigned_to_name
                FROM support_audit_log sa
                LEFT JOIN users u ON sa.user_id = u.id
                LEFT JOIN users ua ON JSON_EXTRACT(sa.details, '$.assigned_to') = ua.id
                WHERE sa.event_type = 'ticket_assigned' {$whereClause}
                ORDER BY sa.created_at DESC
                LIMIT 10
            ");

            $stmt->execute($params);
            $updates['assignments'] = $stmt->fetchAll();

            // Get recent messages
            $stmt = $this->db->prepare("
                SELECT
                    stm.ticket_id, stm.message, stm.created_at, stm.is_internal,
                    u.name as sender_name
                FROM support_ticket_messages stm
                JOIN users u ON stm.user_id = u.id
                {$whereClause}
                ORDER BY stm.created_at DESC
                LIMIT 15
            ");

            $stmt->execute($params);
            $updates['messages'] = $stmt->fetchAll();

            return [
                'success' => true,
                'updates' => $updates,
                'has_updates' => (
                    !empty($updates['new_tickets']) ||
                    !empty($updates['status_changes']) ||
                    !empty($updates['assignments']) ||
                    !empty($updates['messages'])
                )
            ];

        } catch (\Exception $e) {
            $this->logger && $this->logger->error('Real-time updates failed: ' . $e->getMessage());
            return ['success' => false, 'message' => 'Failed to get real-time updates'];
        }
    }

    /**
     * Get dashboard alerts and notifications
     *
     * @return array Dashboard alerts
     */
    public function getDashboardAlerts()
    {
        try {
            $alerts = [];

            // Check for overdue tickets
            $stmt = $this->db->prepare("
                SELECT COUNT(*) as overdue_count
                FROM support_tickets
                WHERE status IN ('open', 'pending', 'in_progress')
                AND (
                    (priority = 'urgent' AND created_at < NOW() - INTERVAL '1 hour') OR
                    (priority = 'high' AND created_at < NOW() - INTERVAL '4 hours') OR
                    (priority = 'normal' AND created_at < NOW() - INTERVAL '24 hours') OR
                    (priority = 'low' AND created_at < NOW() - INTERVAL '7 days')
                )
            ");

            $stmt->execute();
            $overdueCount = $stmt->fetch()['overdue_count'];

            if ($overdueCount > 0) {
                $alerts[] = [
                    'type' => 'warning',
                    'title' => 'Overdue Tickets',
                    'message' => "There are {$overdueCount} overdue tickets that need attention",
                    'count' => $overdueCount,
                    'priority' => 'high'
                ];
            }

            // Check for unassigned tickets
            $stmt = $this->db->prepare("
                SELECT COUNT(*) as unassigned_count
                FROM support_tickets
                WHERE status IN ('open', 'pending') AND assigned_agent_id IS NULL
            ");

            $stmt->execute();
            $unassignedCount = $stmt->fetch()['unassigned_count'];

            if ($unassignedCount > 0) {
                $alerts[] = [
                    'type' => 'info',
                    'title' => 'Unassigned Tickets',
                    'message' => "There are {$unassignedCount} tickets waiting for assignment",
                    'count' => $unassignedCount,
                    'priority' => 'medium'
                ];
            }

            // Check for agent capacity issues
            $agentWorkload = $this->getAgentWorkloadData();
            $overloadedAgents = array_filter($agentWorkload['agents'], function($agent) {
                return $agent['capacity_percentage'] > 90;
            });

            if (!empty($overloadedAgents)) {
                $alerts[] = [
                    'type' => 'warning',
                    'title' => 'Agent Capacity',
                    'message' => count($overloadedAgents) . " agent(s) are at or near capacity",
                    'count' => count($overloadedAgents),
                    'priority' => 'medium'
                ];
            }

            // Check for SLA breaches
            $stmt = $this->db->prepare("
                SELECT COUNT(*) as sla_breach_count
                FROM support_tickets
                WHERE status IN ('open', 'pending', 'in_progress')
                AND sla_breach_detected = true
                AND sla_breach_notified = false
            ");

            $stmt->execute();
            $slaBreachCount = $stmt->fetch()['sla_breach_count'];

            if ($slaBreachCount > 0) {
                $alerts[] = [
                    'type' => 'error',
                    'title' => 'SLA Breaches',
                    'message' => "There are {$slaBreachCount} tickets with SLA breaches",
                    'count' => $slaBreachCount,
                    'priority' => 'urgent'
                ];
            }

            return [
                'success' => true,
                'alerts' => $alerts,
                'total_alerts' => count($alerts)
            ];

        } catch (\Exception $e) {
            $this->logger && $this->logger->error('Dashboard alerts failed: ' . $e->getMessage());
            return ['success' => false, 'message' => 'Failed to get dashboard alerts'];
        }
    }

    /**
     * Get performance metrics for dashboard
     *
     * @param string $period Time period
     * @return array Performance metrics
     */
    public function getPerformanceMetrics($period = self::PERIOD_MONTH)
    {
        try {
            $dateRange = $this->getDateRangeForPeriod($period);

            $metrics = [
                'response_time' => $this->getAverageResponseTime($dateRange['from'], $dateRange['to']),
                'resolution_time' => $this->getAverageResolutionTime($dateRange['from'], $dateRange['to']),
                'customer_satisfaction' => $this->getCustomerSatisfactionScore($dateRange['from'], $dateRange['to']),
                'ticket_volume' => $this->getTicketVolumeMetrics($dateRange['from'], $dateRange['to']),
                'agent_performance' => $this->getAgentPerformanceMetrics($dateRange['from'], $dateRange['to'])
            ];

            return [
                'success' => true,
                'period' => $period,
                'metrics' => $metrics
            ];

        } catch (\Exception $e) {
            $this->logger && $this->logger->error('Performance metrics failed: ' . $e->getMessage());
            return ['success' => false, 'message' => 'Failed to get performance metrics'];
        }
    }

    // Private helper methods

    private function getKeyMetrics($dateFrom, $dateTo)
    {
        $metrics = [];

        // Total tickets
        $stmt = $this->db->prepare("
            SELECT COUNT(*) as total FROM support_tickets
            WHERE created_at BETWEEN ? AND ?
        ");
        $stmt->execute([$dateFrom, $dateTo]);
        $metrics['total_tickets'] = $stmt->fetch()['total'];

        // Open tickets
        $stmt = $this->db->prepare("
            SELECT COUNT(*) as open FROM support_tickets
            WHERE status IN ('open', 'pending', 'in_progress')
        ");
        $stmt->execute();
        $metrics['open_tickets'] = $stmt->fetch()['open'];

        // Resolved tickets in period
        $stmt = $this->db->prepare("
            SELECT COUNT(*) as resolved FROM support_tickets
            WHERE status = 'resolved' AND resolved_at BETWEEN ? AND ?
        ");
        $stmt->execute([$dateFrom, $dateTo]);
        $metrics['resolved_tickets'] = $stmt->fetch()['resolved'];

        // Average response time
        $stmt = $this->db->prepare("
            SELECT AVG(EXTRACT(EPOCH FROM (first_response_at - created_at))/60) as avg_response
            FROM support_tickets
            WHERE first_response_at IS NOT NULL AND created_at BETWEEN ? AND ?
        ");
        $stmt->execute([$dateFrom, $dateTo]);
        $metrics['avg_response_time'] = round($stmt->fetch()['avg_response'] ?? 0, 2);

        // Average resolution time
        $stmt = $this->db->prepare("
            SELECT AVG(EXTRACT(EPOCH FROM (resolved_at - created_at))/3600) as avg_resolution
            FROM support_tickets
            WHERE resolved_at IS NOT NULL AND created_at BETWEEN ? AND ?
        ");
        $stmt->execute([$dateFrom, $dateTo]);
        $metrics['avg_resolution_time'] = round($stmt->fetch()['avg_resolution'] ?? 0, 2);

        return $metrics;
    }

    private function getQueueStatus()
    {
        $stmt = $this->db->prepare("
            SELECT
                status,
                priority,
                COUNT(*) as count,
                AVG(EXTRACT(EPOCH FROM (NOW() - created_at))/3600) as avg_age_hours
            FROM support_tickets
            WHERE status IN ('open', 'pending', 'in_progress')
            GROUP BY status, priority
            ORDER BY
                CASE priority
                    WHEN 'urgent' THEN 1
                    WHEN 'high' THEN 2
                    WHEN 'normal' THEN 3
                    WHEN 'low' THEN 4
                END,
                status
        ");

        $stmt->execute();
        return $stmt->fetchAll();
    }

    private function getAgentStatus()
    {
        $stmt = $this->db->prepare("
            SELECT
                u.id,
                u.name,
                COUNT(st.id) as active_tickets,
                MAX(st.updated_at) as last_activity,
                CASE
                    WHEN MAX(st.updated_at) > NOW() - INTERVAL '30 minutes' THEN 'active'
                    WHEN MAX(st.updated_at) > NOW() - INTERVAL '2 hours' THEN 'busy'
                    ELSE 'away'
                END as status
            FROM users u
            LEFT JOIN support_tickets st ON u.id = st.assigned_agent_id
                AND st.status IN ('open', 'pending', 'in_progress')
            WHERE u.id IN (
                SELECT ur.user_id FROM user_roles ur
                JOIN roles r ON ur.role_id = r.id
                WHERE r.name LIKE 'support_%'
            )
            GROUP BY u.id, u.name
            ORDER BY active_tickets DESC
        ");

        $stmt->execute();
        return $stmt->fetchAll();
    }

    private function getRecentActivity($limit = 10)
    {
        $stmt = $this->db->prepare("
            SELECT
                sa.ticket_id,
                sa.event_type,
                sa.description,
                sa.created_at,
                u.name as user_name,
                st.subject as ticket_subject
            FROM support_audit_log sa
            LEFT JOIN users u ON sa.user_id = u.id
            LEFT JOIN support_tickets st ON sa.ticket_id = st.id
            ORDER BY sa.created_at DESC
            LIMIT ?
        ");

        $stmt->execute([$limit]);
        return $stmt->fetchAll();
    }

    private function calculateWorkloadScore($agent)
    {
        // Simple workload calculation based on active tickets and priorities
        $baseScore = $agent['assigned_tickets'] * 10;
        $urgentBonus = $agent['urgent_tickets'] * 20;
        $activeBonus = $agent['active_tickets'] * 5;

        return $baseScore + $urgentBonus + $activeBonus;
    }

    private function calculateCapacityPercentage($agent)
    {
        // Assume max capacity of 10 active tickets
        $maxCapacity = 10;
        return min(100, ($agent['active_tickets'] / $maxCapacity) * 100);
    }

    private function determineAgentStatus($agent)
    {
        if ($agent['capacity_percentage'] > 90) {
            return 'overloaded';
        } elseif ($agent['capacity_percentage'] > 70) {
            return 'busy';
        } elseif ($agent['active_tickets'] > 0) {
            return 'active';
        } else {
            return 'available';
        }
    }

    private function getDateRangeForPeriod($period)
    {
        $now = new \DateTime();

        switch ($period) {
            case self::PERIOD_TODAY:
                $from = new \DateTime('today');
                $to = new \DateTime('tomorrow');
                break;
            case self::PERIOD_WEEK:
                $from = new \DateTime('monday this week');
                $to = new \DateTime('monday next week');
                break;
            case self::PERIOD_MONTH:
                $from = new \DateTime('first day of this month');
                $to = new \DateTime('first day of next month');
                break;
            case self::PERIOD_QUARTER:
                $quarter = ceil($now->format('n') / 3);
                $from = new \DateTime(($quarter * 3 - 2) . '/1/' . $now->format('Y'));
                $to = new \DateTime((($quarter * 3) % 12 + 1) . '/1/' . $now->format('Y'));
                if ($quarter == 4) {
                    $to->modify('+1 year');
                }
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

    private function getAverageResponseTime($dateFrom, $dateTo)
    {
        $stmt = $this->db->prepare("
            SELECT
                AVG(EXTRACT(EPOCH FROM (first_response_at - created_at))/60) as avg_response_minutes,
                MIN(EXTRACT(EPOCH FROM (first_response_at - created_at))/60) as min_response_minutes,
                MAX(EXTRACT(EPOCH FROM (first_response_at - created_at))/60) as max_response_minutes
            FROM support_tickets
            WHERE first_response_at IS NOT NULL AND created_at BETWEEN ? AND ?
        ");

        $stmt->execute([$dateFrom, $dateTo]);
        return $stmt->fetch();
    }

    private function getAverageResolutionTime($dateFrom, $dateTo)
    {
        $stmt = $this->db->prepare("
            SELECT
                AVG(EXTRACT(EPOCH FROM (resolved_at - created_at))/3600) as avg_resolution_hours,
                MIN(EXTRACT(EPOCH FROM (resolved_at - created_at))/3600) as min_resolution_hours,
                MAX(EXTRACT(EPOCH FROM (resolved_at - created_at))/3600) as max_resolution_hours
            FROM support_tickets
            WHERE resolved_at IS NOT NULL AND created_at BETWEEN ? AND ?
        ");

        $stmt->execute([$dateFrom, $dateTo]);
        return $stmt->fetch();
    }

    private function getCustomerSatisfactionScore($dateFrom, $dateTo)
    {
        $stmt = $this->db->prepare("
            SELECT
                AVG(rating) as avg_rating,
                COUNT(CASE WHEN rating >= 4 THEN 1 END) as satisfied_count,
                COUNT(*) as total_ratings
            FROM support_ticket_ratings
            WHERE created_at BETWEEN ? AND ?
        ");

        $stmt->execute([$dateFrom, $dateTo]);
        $result = $stmt->fetch();

        if ($result['total_ratings'] > 0) {
            $result['satisfaction_percentage'] = round(($result['satisfied_count'] / $result['total_ratings']) * 100, 2);
        } else {
            $result['satisfaction_percentage'] = 0;
        }

        return $result;
    }

    private function getTicketVolumeMetrics($dateFrom, $dateTo)
    {
        $stmt = $this->db->prepare("
            SELECT
                COUNT(*) as total_tickets,
                COUNT(CASE WHEN status = 'resolved' THEN 1 END) as resolved_tickets,
                COUNT(CASE WHEN status = 'closed' THEN 1 END) as closed_tickets,
                COUNT(CASE WHEN priority = 'urgent' THEN 1 END) as urgent_tickets
            FROM support_tickets
            WHERE created_at BETWEEN ? AND ?
        ");

        $stmt->execute([$dateFrom, $dateTo]);
        $result = $stmt->fetch();

        $result['resolution_rate'] = $result['total_tickets'] > 0 ?
            round(($result['resolved_tickets'] / $result['total_tickets']) * 100, 2) : 0;

        return $result;
    }

    private function getAgentPerformanceMetrics($dateFrom, $dateTo)
    {
        $stmt = $this->db->prepare("
            SELECT
                u.name as agent_name,
                COUNT(st.id) as tickets_handled,
                AVG(EXTRACT(EPOCH FROM (st.first_response_at - st.created_at))/60) as avg_response_time,
                AVG(EXTRACT(EPOCH FROM (st.resolved_at - st.created_at))/3600) as avg_resolution_time,
                COUNT(CASE WHEN st.status = 'resolved' THEN 1 END) as tickets_resolved
            FROM users u
            LEFT JOIN support_tickets st ON u.id = st.assigned_agent_id
                AND st.created_at BETWEEN ? AND ?
            WHERE u.id IN (
                SELECT ur.user_id FROM user_roles ur
                JOIN roles r ON ur.role_id = r.id
                WHERE r.name LIKE 'support_%'
            )
            GROUP BY u.id, u.name
            ORDER BY tickets_handled DESC
        ");

        $stmt->execute([$dateFrom, $dateTo]);
        return $stmt->fetchAll();
    }

    /**
     * Get supported metrics
     */
    public function getSupportedMetrics()
    {
        return [
            self::METRIC_TOTAL_TICKETS => 'Total Tickets',
            self::METRIC_OPEN_TICKETS => 'Open Tickets',
            self::METRIC_RESOLVED_TICKETS => 'Resolved Tickets',
            self::METRIC_AVERAGE_RESPONSE_TIME => 'Average Response Time',
            self::METRIC_AVERAGE_RESOLUTION_TIME => 'Average Resolution Time',
            self::METRIC_CUSTOMER_SATISFACTION => 'Customer Satisfaction',
            self::METRIC_AGENT_WORKLOAD => 'Agent Workload',
            self::METRIC_QUEUE_LENGTH => 'Queue Length'
        ];
    }

    /**
     * Get supported time periods
     */
    public function getSupportedPeriods()
    {
        return [
            self::PERIOD_TODAY => 'Today',
            self::PERIOD_WEEK => 'This Week',
            self::PERIOD_MONTH => 'This Month',
            self::PERIOD_QUARTER => 'This Quarter'
        ];
    }
}
