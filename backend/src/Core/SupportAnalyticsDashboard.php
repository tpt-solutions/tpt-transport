<?php

namespace TPT\Core;

/**
 * Support Analytics Dashboard
 * Comprehensive analytics and reporting for support system performance
 */
class SupportAnalyticsDashboard
{
    private $db;
    private $logger;

    public function __construct($db, $logger = null)
    {
        $this->db = $db;
        $this->logger = $logger;
    }

    /**
     * Get comprehensive dashboard overview
     *
     * @param array $filters Date range, categories, etc.
     * @return array Dashboard overview data
     */
    public function getDashboardOverview($filters = [])
    {
        try {
            $dateFrom = $filters['date_from'] ?? date('Y-m-d', strtotime('-30 days'));
            $dateTo = $filters['date_to'] ?? date('Y-m-d');
            $categoryId = $filters['category_id'] ?? null;

            $overview = [];

            // Ticket volume metrics
            $overview['ticket_volume'] = $this->getTicketVolumeMetrics($dateFrom, $dateTo, $categoryId);

            // Resolution metrics
            $overview['resolution_metrics'] = $this->getResolutionMetrics($dateFrom, $dateTo, $categoryId);

            // Agent performance
            $overview['agent_performance'] = $this->getAgentPerformanceMetrics($dateFrom, $dateTo);

            // SLA compliance
            $overview['sla_compliance'] = $this->getSLAComplianceMetrics($dateFrom, $dateTo);

            // Customer satisfaction
            $overview['customer_satisfaction'] = $this->getCustomerSatisfactionMetrics($dateFrom, $dateTo);

            // Priority distribution
            $overview['priority_distribution'] = $this->getPriorityDistribution($dateFrom, $dateTo);

            // Channel distribution
            $overview['channel_distribution'] = $this->getChannelDistribution($dateFrom, $dateTo);

            // Time-based trends
            $overview['trends'] = $this->getTimeBasedTrends($dateFrom, $dateTo);

            return [
                'success' => true,
                'period' => ['from' => $dateFrom, 'to' => $dateTo],
                'overview' => $overview
            ];

        } catch (\Exception $e) {
            $this->logger && $this->logger->error('Dashboard overview failed: ' . $e->getMessage());
            return ['success' => false, 'message' => 'Failed to generate dashboard overview'];
        }
    }

    /**
     * Get ticket volume metrics
     */
    private function getTicketVolumeMetrics($dateFrom, $dateTo, $categoryId = null)
    {
        $categoryFilter = $categoryId ? "AND st.category_id = ?" : "";
        $params = [$dateFrom, $dateTo];
        if ($categoryId) $params[] = $categoryId;

        $stmt = $this->db->prepare("
            SELECT
                COUNT(*) as total_tickets,
                COUNT(CASE WHEN st.status = 'new' THEN 1 END) as new_tickets,
                COUNT(CASE WHEN st.status = 'open' THEN 1 END) as open_tickets,
                COUNT(CASE WHEN st.status = 'pending' THEN 1 END) as pending_tickets,
                COUNT(CASE WHEN st.status = 'resolved' THEN 1 END) as resolved_tickets,
                COUNT(CASE WHEN st.status = 'closed' THEN 1 END) as closed_tickets,
                COUNT(CASE WHEN st.status = 'escalated' THEN 1 END) as escalated_tickets,
                AVG(CASE WHEN st.status IN ('resolved', 'closed') THEN
                    EXTRACT(EPOCH FROM (st.resolved_at - st.created_at))/3600 END) as avg_resolution_time_hours,
                AVG(CASE WHEN st.first_response_at IS NOT NULL THEN
                    EXTRACT(EPOCH FROM (st.first_response_at - st.created_at))/3600 END) as avg_first_response_time_hours
            FROM support_tickets st
            WHERE DATE(st.created_at) BETWEEN ? AND ?
            {$categoryFilter}
        ");

        $stmt->execute($params);
        return $stmt->fetch();
    }

    /**
     * Get resolution metrics
     */
    private function getResolutionMetrics($dateFrom, $dateTo, $categoryId = null)
    {
        $categoryFilter = $categoryId ? "AND st.category_id = ?" : "";
        $params = [$dateFrom, $dateTo];
        if ($categoryId) $params[] = $categoryId;

        $stmt = $this->db->prepare("
            SELECT
                COUNT(CASE WHEN st.status IN ('resolved', 'closed') THEN 1 END) as resolved_tickets,
                COUNT(*) as total_tickets,
                ROUND(
                    COUNT(CASE WHEN st.status IN ('resolved', 'closed') THEN 1 END)::decimal /
                    NULLIF(COUNT(*), 0) * 100, 2
                ) as resolution_rate,
                AVG(EXTRACT(EPOCH FROM (st.resolved_at - st.created_at))/86400) as avg_resolution_days,
                PERCENTILE_CONT(0.5) WITHIN GROUP (
                    ORDER BY EXTRACT(EPOCH FROM (st.resolved_at - st.created_at))/86400
                ) as median_resolution_days,
                MIN(EXTRACT(EPOCH FROM (st.resolved_at - st.created_at))/86400) as fastest_resolution_days,
                MAX(EXTRACT(EPOCH FROM (st.resolved_at - st.created_at))/86400) as slowest_resolution_days
            FROM support_tickets st
            WHERE DATE(st.created_at) BETWEEN ? AND ?
                AND st.status IN ('resolved', 'closed')
            {$categoryFilter}
        ");

        $stmt->execute($params);
        return $stmt->fetch();
    }

    /**
     * Get agent performance metrics
     */
    private function getAgentPerformanceMetrics($dateFrom, $dateTo)
    {
        $stmt = $this->db->prepare("
            SELECT
                sa.user_id,
                u.name as agent_name,
                COUNT(st.id) as tickets_assigned,
                COUNT(CASE WHEN st.status IN ('resolved', 'closed') THEN 1 END) as tickets_resolved,
                ROUND(
                    COUNT(CASE WHEN st.status IN ('resolved', 'closed') THEN 1 END)::decimal /
                    NULLIF(COUNT(st.id), 0) * 100, 2
                ) as resolution_rate,
                AVG(EXTRACT(EPOCH FROM (st.resolved_at - st.created_at))/3600) as avg_resolution_time_hours,
                AVG(EXTRACT(EPOCH FROM (st.first_response_at - st.created_at))/3600) as avg_response_time_hours,
                AVG(COALESCE(s.satisfaction_rating, 0)) as avg_satisfaction_rating
            FROM support_agents sa
            JOIN users u ON sa.user_id = u.id
            LEFT JOIN support_tickets st ON sa.user_id = st.assigned_agent_id
                AND DATE(st.created_at) BETWEEN ? AND ?
            LEFT JOIN support_ticket_satisfaction s ON st.id = s.ticket_id
            WHERE sa.is_active = true
            GROUP BY sa.user_id, u.name
            ORDER BY tickets_assigned DESC
        ");

        $stmt->execute([$dateFrom, $dateTo]);
        return $stmt->fetchAll();
    }

    /**
     * Get SLA compliance metrics
     */
    private function getSLAComplianceMetrics($dateFrom, $dateTo)
    {
        $stmt = $this->db->prepare("
            SELECT
                COUNT(*) as total_tickets_with_sla,
                COUNT(CASE WHEN sts.is_response_sla_breached = false THEN 1 END) as response_sla_met,
                COUNT(CASE WHEN sts.is_resolution_sla_breached = false THEN 1 END) as resolution_sla_met,
                ROUND(
                    COUNT(CASE WHEN sts.is_response_sla_breached = false THEN 1 END)::decimal /
                    NULLIF(COUNT(*), 0) * 100, 2
                ) as response_sla_compliance_rate,
                ROUND(
                    COUNT(CASE WHEN sts.is_resolution_sla_breached = false THEN 1 END)::decimal /
                    NULLIF(COUNT(*), 0) * 100, 2
                ) as resolution_sla_compliance_rate,
                AVG(EXTRACT(EPOCH FROM (sts.first_response_deadline - st.created_at))/3600) as avg_response_sla_hours,
                AVG(EXTRACT(EPOCH FROM (sts.resolution_deadline - st.created_at))/3600) as avg_resolution_sla_hours
            FROM support_tickets st
            JOIN support_ticket_sla_tracking sts ON st.id = sts.ticket_id
            WHERE DATE(st.created_at) BETWEEN ? AND ?
        ");

        $stmt->execute([$dateFrom, $dateTo]);
        return $stmt->fetch();
    }

    /**
     * Get customer satisfaction metrics
     */
    private function getCustomerSatisfactionMetrics($dateFrom, $dateTo)
    {
        $stmt = $this->db->prepare("
            SELECT
                COUNT(*) as total_responses,
                AVG(satisfaction_rating) as avg_rating,
                COUNT(CASE WHEN satisfaction_rating >= 4 THEN 1 END) as satisfied_customers,
                COUNT(CASE WHEN satisfaction_rating <= 2 THEN 1 END) as dissatisfied_customers,
                ROUND(
                    COUNT(CASE WHEN satisfaction_rating >= 4 THEN 1 END)::decimal /
                    NULLIF(COUNT(*), 0) * 100, 2
                ) as satisfaction_rate,
                ROUND(
                    COUNT(CASE WHEN satisfaction_rating <= 2 THEN 1 END)::decimal /
                    NULLIF(COUNT(*), 0) * 100, 2
                ) as dissatisfaction_rate
            FROM support_ticket_satisfaction
            WHERE DATE(created_at) BETWEEN ? AND ?
        ");

        $stmt->execute([$dateFrom, $dateTo]);
        return $stmt->fetch();
    }

    /**
     * Get priority distribution
     */
    private function getPriorityDistribution($dateFrom, $dateTo)
    {
        $stmt = $this->db->prepare("
            SELECT
                priority,
                COUNT(*) as ticket_count,
                ROUND(COUNT(*)::decimal / SUM(COUNT(*)) OVER() * 100, 2) as percentage
            FROM support_tickets
            WHERE DATE(created_at) BETWEEN ? AND ?
            GROUP BY priority
            ORDER BY ticket_count DESC
        ");

        $stmt->execute([$dateFrom, $dateTo]);
        return $stmt->fetchAll();
    }

    /**
     * Get channel distribution
     */
    private function getChannelDistribution($dateFrom, $dateTo)
    {
        $stmt = $this->db->prepare("
            SELECT
                COALESCE(channel, 'web') as channel,
                COUNT(*) as ticket_count,
                ROUND(COUNT(*)::decimal / SUM(COUNT(*)) OVER() * 100, 2) as percentage
            FROM support_tickets
            WHERE DATE(created_at) BETWEEN ? AND ?
            GROUP BY COALESCE(channel, 'web')
            ORDER BY ticket_count DESC
        ");

        $stmt->execute([$dateFrom, $dateTo]);
        return $stmt->fetchAll();
    }

    /**
     * Get time-based trends
     */
    private function getTimeBasedTrends($dateFrom, $dateTo)
    {
        $stmt = $this->db->prepare("
            SELECT
                DATE(created_at) as date,
                COUNT(*) as tickets_created,
                COUNT(CASE WHEN status IN ('resolved', 'closed') THEN 1 END) as tickets_resolved,
                AVG(EXTRACT(EPOCH FROM (resolved_at - created_at))/3600) as avg_resolution_time_hours
            FROM support_tickets
            WHERE DATE(created_at) BETWEEN ? AND ?
            GROUP BY DATE(created_at)
            ORDER BY date
        ");

        $stmt->execute([$dateFrom, $dateTo]);
        return $stmt->fetchAll();
    }

    /**
     * Get category performance metrics
     */
    public function getCategoryPerformance($dateFrom, $dateTo)
    {
        try {
            $stmt = $this->db->prepare("
                SELECT
                    sc.id,
                    sc.name as category_name,
                    COUNT(st.id) as total_tickets,
                    COUNT(CASE WHEN st.status IN ('resolved', 'closed') THEN 1 END) as resolved_tickets,
                    ROUND(
                        COUNT(CASE WHEN st.status IN ('resolved', 'closed') THEN 1 END)::decimal /
                        NULLIF(COUNT(st.id), 0) * 100, 2
                    ) as resolution_rate,
                    AVG(EXTRACT(EPOCH FROM (st.resolved_at - st.created_at))/3600) as avg_resolution_time_hours,
                    AVG(EXTRACT(EPOCH FROM (st.first_response_at - st.created_at))/3600) as avg_response_time_hours
                FROM support_categories sc
                LEFT JOIN support_tickets st ON sc.id = st.category_id
                    AND DATE(st.created_at) BETWEEN ? AND ?
                GROUP BY sc.id, sc.name
                ORDER BY total_tickets DESC
            ");

            $stmt->execute([$dateFrom, $dateTo]);
            return [
                'success' => true,
                'categories' => $stmt->fetchAll()
            ];

        } catch (\Exception $e) {
            $this->logger && $this->logger->error('Category performance failed: ' . $e->getMessage());
            return ['success' => false, 'message' => 'Failed to get category performance'];
        }
    }

    /**
     * Get agent workload analysis
     */
    public function getAgentWorkloadAnalysis($dateFrom, $dateTo)
    {
        try {
            $stmt = $this->db->prepare("
                SELECT
                    sa.user_id,
                    u.name as agent_name,
                    sa.max_concurrent_tickets,
                    COUNT(st.id) as current_tickets,
                    COUNT(CASE WHEN st.status IN ('resolved', 'closed') THEN 1 END) as resolved_today,
                    ROUND(
                        COUNT(st.id)::decimal / NULLIF(sa.max_concurrent_tickets, 0) * 100, 2
                    ) as capacity_utilization,
                    AVG(EXTRACT(EPOCH FROM (st.resolved_at - st.created_at))/3600) as avg_resolution_time,
                    COUNT(CASE WHEN st.priority = 'urgent' THEN 1 END) as urgent_tickets,
                    COUNT(CASE WHEN st.priority = 'high' THEN 1 END) as high_priority_tickets
                FROM support_agents sa
                JOIN users u ON sa.user_id = u.id
                LEFT JOIN support_tickets st ON sa.user_id = st.assigned_agent_id
                    AND DATE(st.created_at) BETWEEN ? AND ?
                WHERE sa.is_active = true
                GROUP BY sa.user_id, sa.max_concurrent_tickets, u.name
                ORDER BY capacity_utilization DESC
            ");

            $stmt->execute([$dateFrom, $dateTo]);
            return [
                'success' => true,
                'workload_analysis' => $stmt->fetchAll()
            ];

        } catch (\Exception $e) {
            $this->logger && $this->logger->error('Workload analysis failed: ' . $e->getMessage());
            return ['success' => false, 'message' => 'Failed to get workload analysis'];
        }
    }

    /**
     * Get escalation analytics
     */
    public function getEscalationAnalytics($dateFrom, $dateTo)
    {
        try {
            $stmt = $this->db->prepare("
                SELECT
                    COUNT(*) as total_escalations,
                    COUNT(DISTINCT ticket_id) as unique_tickets_escalated,
                    AVG(EXTRACT(EPOCH FROM (resolved_at - escalated_at))/3600) as avg_escalation_resolution_time,
                    COUNT(CASE WHEN escalation_level = 'level_1' THEN 1 END) as level_1_escalations,
                    COUNT(CASE WHEN escalation_level = 'level_2' THEN 1 END) as level_2_escalations,
                    COUNT(CASE WHEN escalation_level = 'level_3' THEN 1 END) as level_3_escalations,
                    COUNT(CASE WHEN escalation_level = 'management' THEN 1 END) as management_escalations,
                    COUNT(CASE WHEN escalation_reason LIKE '%SLA%' THEN 1 END) as sla_related_escalations,
                    COUNT(CASE WHEN escalation_reason LIKE '%No activity%' THEN 1 END) as inactivity_escalations
                FROM support_ticket_escalations
                WHERE DATE(escalated_at) BETWEEN ? AND ?
            ");

            $stmt->execute([$dateFrom, $dateTo]);
            $escalationData = $stmt->fetch();

            return [
                'success' => true,
                'escalation_analytics' => $escalationData
            ];

        } catch (\Exception $e) {
            $this->logger && $this->logger->error('Escalation analytics failed: ' . $e->getMessage());
            return ['success' => false, 'message' => 'Failed to get escalation analytics'];
        }
    }

    /**
     * Get response time analytics
     */
    public function getResponseTimeAnalytics($dateFrom, $dateTo)
    {
        try {
            $stmt = $this->db->prepare("
                SELECT
                    DATE(st.created_at) as date,
                    AVG(EXTRACT(EPOCH FROM (st.first_response_at - st.created_at))/60) as avg_first_response_minutes,
                    MIN(EXTRACT(EPOCH FROM (st.first_response_at - st.created_at))/60) as fastest_response_minutes,
                    MAX(EXTRACT(EPOCH FROM (st.first_response_at - st.created_at))/60) as slowest_response_minutes,
                    PERCENTILE_CONT(0.95) WITHIN GROUP (
                        ORDER BY EXTRACT(EPOCH FROM (st.first_response_at - st.created_at))/60
                    ) as p95_response_time_minutes,
                    COUNT(CASE WHEN EXTRACT(EPOCH FROM (st.first_response_at - st.created_at))/60 <= 60 THEN 1 END) as responses_within_1_hour,
                    COUNT(CASE WHEN EXTRACT(EPOCH FROM (st.first_response_at - st.created_at))/60 <= 240 THEN 1 END) as responses_within_4_hours,
                    COUNT(*) as total_responses
                FROM support_tickets st
                WHERE DATE(st.created_at) BETWEEN ? AND ?
                    AND st.first_response_at IS NOT NULL
                GROUP BY DATE(st.created_at)
                ORDER BY date
            ");

            $stmt->execute([$dateFrom, $dateTo]);
            return [
                'success' => true,
                'response_time_analytics' => $stmt->fetchAll()
            ];

        } catch (\Exception $e) {
            $this->logger && $this->logger->error('Response time analytics failed: ' . $e->getMessage());
            return ['success' => false, 'message' => 'Failed to get response time analytics'];
        }
    }

    /**
     * Get customer feedback trends
     */
    public function getCustomerFeedbackTrends($dateFrom, $dateTo)
    {
        try {
            $stmt = $this->db->prepare("
                SELECT
                    DATE(sts.created_at) as date,
                    AVG(sts.satisfaction_rating) as avg_rating,
                    COUNT(CASE WHEN sts.satisfaction_rating >= 4 THEN 1 END) as positive_feedback,
                    COUNT(CASE WHEN sts.satisfaction_rating <= 2 THEN 1 END) as negative_feedback,
                    COUNT(CASE WHEN sts.feedback_text IS NOT NULL THEN 1 END) as feedback_with_comments,
                    ROUND(
                        AVG(sts.satisfaction_rating) OVER (
                            ORDER BY DATE(sts.created_at)
                            ROWS BETWEEN 6 PRECEDING AND CURRENT ROW
                        ), 2
                    ) as rolling_avg_rating
                FROM support_ticket_satisfaction sts
                WHERE DATE(sts.created_at) BETWEEN ? AND ?
                GROUP BY DATE(sts.created_at)
                ORDER BY date
            ");

            $stmt->execute([$dateFrom, $dateTo]);
            return [
                'success' => true,
                'feedback_trends' => $stmt->fetchAll()
            ];

        } catch (\Exception $e) {
            $this->logger && $this->logger->error('Feedback trends failed: ' . $e->getMessage());
            return ['success' => false, 'message' => 'Failed to get feedback trends'];
        }
    }

    /**
     * Generate comprehensive performance report
     */
    public function generatePerformanceReport($dateFrom, $dateTo, $format = 'json')
    {
        try {
            $report = [
                'generated_at' => date('Y-m-d H:i:s'),
                'period' => ['from' => $dateFrom, 'to' => $dateTo],
                'summary' => $this->getDashboardOverview(['date_from' => $dateFrom, 'date_to' => $dateTo]),
                'category_performance' => $this->getCategoryPerformance($dateFrom, $dateTo),
                'agent_workload' => $this->getAgentWorkloadAnalysis($dateFrom, $dateTo),
                'escalation_analytics' => $this->getEscalationAnalytics($dateFrom, $dateTo),
                'response_time_analytics' => $this->getResponseTimeAnalytics($dateFrom, $dateTo),
                'customer_feedback' => $this->getCustomerFeedbackTrends($dateFrom, $dateTo)
            ];

            // Calculate key performance indicators
            $report['kpis'] = $this->calculateKPIs($report);

            return [
                'success' => true,
                'report' => $report
            ];

        } catch (\Exception $e) {
            $this->logger && $this->logger->error('Performance report generation failed: ' . $e->getMessage());
            return ['success' => false, 'message' => 'Failed to generate performance report'];
        }
    }

    /**
     * Calculate key performance indicators
     */
    private function calculateKPIs($report)
    {
        $kpis = [];

        if (isset($report['summary']['overview'])) {
            $overview = $report['summary']['overview'];

            // Ticket Resolution KPI
            if (isset($overview['resolution_metrics'])) {
                $resolution = $overview['resolution_metrics'];
                $kpis['resolution_rate'] = [
                    'value' => $resolution['resolution_rate'] ?? 0,
                    'target' => 90, // 90% target
                    'status' => ($resolution['resolution_rate'] ?? 0) >= 90 ? 'good' : 'needs_improvement'
                ];
            }

            // Response Time KPI
            if (isset($overview['ticket_volume'])) {
                $volume = $overview['ticket_volume'];
                $kpis['avg_response_time'] = [
                    'value' => $volume['avg_first_response_time_hours'] ?? 0,
                    'target' => 4, // 4 hours target
                    'status' => ($volume['avg_first_response_time_hours'] ?? 0) <= 4 ? 'good' : 'needs_improvement'
                ];
            }

            // SLA Compliance KPI
            if (isset($overview['sla_compliance'])) {
                $sla = $overview['sla_compliance'];
                $kpis['sla_compliance'] = [
                    'value' => $sla['response_sla_compliance_rate'] ?? 0,
                    'target' => 95, // 95% target
                    'status' => ($sla['response_sla_compliance_rate'] ?? 0) >= 95 ? 'good' : 'needs_improvement'
                ];
            }

            // Customer Satisfaction KPI
            if (isset($overview['customer_satisfaction'])) {
                $satisfaction = $overview['customer_satisfaction'];
                $kpis['customer_satisfaction'] = [
                    'value' => $satisfaction['satisfaction_rate'] ?? 0,
                    'target' => 85, // 85% target
                    'status' => ($satisfaction['satisfaction_rate'] ?? 0) >= 85 ? 'good' : 'needs_improvement'
                ];
            }
        }

        return $kpis;
    }

    /**
     * Export analytics data
     */
    public function exportAnalyticsData($dateFrom, $dateTo, $format = 'csv')
    {
        try {
            $data = $this->getDashboardOverview(['date_from' => $dateFrom, 'date_to' => $dateTo]);

            if (!$data['success']) {
                return $data;
            }

            $exportData = $this->formatExportData($data['overview'], $format);

            return [
                'success' => true,
                'format' => $format,
                'data' => $exportData,
                'filename' => "support_analytics_{$dateFrom}_to_{$dateTo}.{$format}"
            ];

        } catch (\Exception $e) {
            $this->logger && $this->logger->error('Analytics export failed: ' . $e->getMessage());
            return ['success' => false, 'message' => 'Failed to export analytics data'];
        }
    }

    /**
     * Format data for export
     */
    private function formatExportData($overview, $format)
    {
        // This would format the data according to the specified format (CSV, Excel, etc.)
        // For now, return JSON structure that can be easily converted
        return $overview;
    }
}
