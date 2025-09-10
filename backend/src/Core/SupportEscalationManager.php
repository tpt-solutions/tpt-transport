<?php

namespace TPT\Core;

/**
 * Support Ticket Escalation Manager
 * Handles automatic and manual ticket escalation based on rules and SLA breaches
 */
class SupportEscalationManager
{
    private $db;
    private $logger;
    private $ticketManager;

    // Escalation levels
    const ESCALATION_LEVEL_1 = 'level_1';
    const ESCALATION_LEVEL_2 = 'level_2';
    const ESCALATION_LEVEL_3 = 'level_3';
    const ESCALATION_MANAGEMENT = 'management';
    const ESCALATION_AUTO_PRIORITY = 'auto_priority';

    // Escalation triggers
    const TRIGGER_SLA_BREACH = 'sla_breach';
    const TRIGGER_TIME_THRESHOLD = 'time_threshold';
    const TRIGGER_PRIORITY_CHANGE = 'priority_change';
    const TRIGGER_CUSTOMER_REQUEST = 'customer_request';
    const TRIGGER_AGENT_REQUEST = 'agent_request';
    const TRIGGER_SYSTEM_RULE = 'system_rule';

    public function __construct($db, $logger = null)
    {
        $this->db = $db;
        $this->logger = $logger;
        $this->ticketManager = new SupportTicketManager($db, $logger);
    }

    /**
     * Check for tickets that need escalation
     *
     * @return array Results of escalation check
     */
    public function checkForEscalations()
    {
        try {
            $escalatedCount = 0;
            $results = [];

            // Check for SLA breaches
            $slaResults = $this->checkSLABreaches();
            $escalatedCount += $slaResults['escalated_count'];
            $results = array_merge($results, $slaResults['results']);

            // Check for time-based escalations
            $timeResults = $this->checkTimeBasedEscalations();
            $escalatedCount += $timeResults['escalated_count'];
            $results = array_merge($results, $timeResults['results']);

            // Check for priority-based escalations
            $priorityResults = $this->checkPriorityBasedEscalations();
            $escalatedCount += $priorityResults['escalated_count'];
            $results = array_merge($results, $priorityResults['results']);

            return [
                'success' => true,
                'escalated_count' => $escalatedCount,
                'results' => $results
            ];

        } catch (\Exception $e) {
            $this->logger && $this->logger->error('Escalation check failed: ' . $e->getMessage());
            return ['success' => false, 'message' => 'Escalation check failed: ' . $e->getMessage()];
        }
    }

    /**
     * Manually escalate a ticket
     *
     * @param int $ticketId Ticket ID
     * @param int $userId User requesting escalation
     * @param array $escalationData Escalation details
     * @return array Result of escalation
     */
    public function escalateTicket($ticketId, $userId, $escalationData)
    {
        try {
            // Get ticket details
            $ticket = $this->getTicketDetails($ticketId);
            if (!$ticket) {
                return ['success' => false, 'message' => 'Ticket not found'];
            }

            // Validate escalation data
            $validationRules = [
                'reason' => 'required|max:1000',
                'escalation_level' => 'required|in:level_1,level_2,level_3,management',
                'priority' => 'in:low,medium,high,urgent'
            ];

            $validator = new Validator();
            $validation = $validator->validate($escalationData, $validationRules);
            if (!$validation) {
                return ['success' => false, 'message' => 'Validation failed', 'errors' => $validator->errors()];
            }

            $this->db->beginTransaction();

            // Update ticket priority if specified
            if (isset($escalationData['priority']) && $escalationData['priority'] !== $ticket['priority']) {
                $priorityResult = $this->ticketManager->updateTicketPriority(
                    $ticketId,
                    $escalationData['priority'],
                    $userId,
                    'Escalated to ' . $escalationData['priority'] . ' priority'
                );

                if (!$priorityResult['success']) {
                    throw new \Exception('Failed to update ticket priority: ' . $priorityResult['message']);
                }
            }

            // Create escalation record
            $stmt = $this->db->prepare("
                INSERT INTO support_ticket_escalations (
                    ticket_id, escalated_by, escalation_reason, escalation_level,
                    priority_before, priority_after, escalated_at
                ) VALUES (?, ?, ?, ?, ?, ?, NOW())
            ");

            $stmt->execute([
                $ticketId,
                $userId,
                $escalationData['reason'],
                $escalationData['escalation_level'],
                $ticket['priority'],
                $escalationData['priority'] ?? $ticket['priority'],
                date('Y-m-d H:i:s')
            ]);

            // Update ticket status to escalated
            $statusResult = $this->ticketManager->updateTicketStatus(
                $ticketId,
                SupportTicketManager::STATUS_ESCALATED,
                $userId,
                ['escalation_reason' => $escalationData['reason']]
            );

            if (!$statusResult['success']) {
                throw new \Exception('Failed to update ticket status: ' . $statusResult['message']);
            }

            // Notify supervisors
            $this->notifySupervisors($ticketId, $escalationData);

            // Re-assign to appropriate agent/supervisor
            $this->reassignEscalatedTicket($ticketId, $escalationData['escalation_level']);

            $this->db->commit();

            // Log escalation
            $this->logger && $this->logger->info('Ticket escalated', [
                'ticket_id' => $ticketId,
                'escalation_level' => $escalationData['escalation_level'],
                'reason' => $escalationData['reason'],
                'escalated_by' => $userId
            ]);

            return [
                'success' => true,
                'message' => 'Ticket escalated successfully',
                'escalation_level' => $escalationData['escalation_level']
            ];

        } catch (\Exception $e) {
            $this->db->rollBack();
            $this->logger && $this->logger->error('Ticket escalation failed: ' . $e->getMessage());
            return ['success' => false, 'message' => 'Failed to escalate ticket: ' . $e->getMessage()];
        }
    }

    /**
     * Check for SLA breaches and escalate accordingly
     */
    private function checkSLABreaches()
    {
        $escalatedCount = 0;
        $results = [];

        try {
            // Find tickets with breached SLAs
            $stmt = $this->db->prepare("
                SELECT
                    st.id, st.user_id, st.subject, st.priority, st.created_at,
                    sts.first_response_deadline, sts.resolution_deadline,
                    sts.is_response_sla_breached, sts.is_resolution_sla_breached
                FROM support_tickets st
                JOIN support_ticket_sla_tracking sts ON st.id = sts.ticket_id
                WHERE st.status NOT IN ('resolved', 'closed')
                    AND (sts.is_response_sla_breached = true OR sts.is_resolution_sla_breached = true)
                    AND NOT EXISTS (
                        SELECT 1 FROM support_ticket_escalations ste
                        WHERE ste.ticket_id = st.id
                            AND ste.escalation_reason LIKE '%SLA breach%'
                            AND ste.escalated_at > NOW() - INTERVAL '24 hours'
                    )
            ");

            $stmt->execute();
            $breachedTickets = $stmt->fetchAll();

            foreach ($breachedTickets as $ticket) {
                $escalationReason = $ticket['is_response_sla_breached']
                    ? 'First response SLA breached'
                    : 'Resolution SLA breached';

                $escalationResult = $this->escalateTicket(
                    $ticket['id'],
                    0, // System escalation
                    [
                        'reason' => $escalationReason,
                        'escalation_level' => self::ESCALATION_LEVEL_1,
                        'priority' => $this->getEscalatedPriority($ticket['priority'])
                    ]
                );

                if ($escalationResult['success']) {
                    $escalatedCount++;
                    $results[] = [
                        'ticket_id' => $ticket['id'],
                        'reason' => $escalationReason,
                        'escalation_level' => self::ESCALATION_LEVEL_1
                    ];
                }
            }

        } catch (\Exception $e) {
            $this->logger && $this->logger->error('SLA breach check failed: ' . $e->getMessage());
        }

        return ['escalated_count' => $escalatedCount, 'results' => $results];
    }

    /**
     * Check for time-based escalations
     */
    private function checkTimeBasedEscalations()
    {
        $escalatedCount = 0;
        $results = [];

        try {
            // Find tickets that have been open too long without updates
            $stmt = $this->db->prepare("
                SELECT st.id, st.user_id, st.subject, st.priority, st.created_at, st.last_activity_at
                FROM support_tickets st
                WHERE st.status NOT IN ('resolved', 'closed')
                    AND st.last_activity_at < NOW() - INTERVAL '7 days'
                    AND NOT EXISTS (
                        SELECT 1 FROM support_ticket_escalations ste
                        WHERE ste.ticket_id = st.id
                            AND ste.escalation_reason LIKE '%No activity%'
                            AND ste.escalated_at > NOW() - INTERVAL '24 hours'
                    )
            ");

            $stmt->execute();
            $staleTickets = $stmt->fetchAll();

            foreach ($staleTickets as $ticket) {
                $escalationResult = $this->escalateTicket(
                    $ticket['id'],
                    0, // System escalation
                    [
                        'reason' => 'No activity for 7+ days',
                        'escalation_level' => self::ESCALATION_LEVEL_1,
                        'priority' => $this->getEscalatedPriority($ticket['priority'])
                    ]
                );

                if ($escalationResult['success']) {
                    $escalatedCount++;
                    $results[] = [
                        'ticket_id' => $ticket['id'],
                        'reason' => 'No activity for 7+ days',
                        'escalation_level' => self::ESCALATION_LEVEL_1
                    ];
                }
            }

        } catch (\Exception $e) {
            $this->logger && $this->logger->error('Time-based escalation check failed: ' . $e->getMessage());
        }

        return ['escalated_count' => $escalatedCount, 'results' => $results];
    }

    /**
     * Check for priority-based escalations
     */
    private function checkPriorityBasedEscalations()
    {
        $escalatedCount = 0;
        $results = [];

        try {
            // Find high/urgent priority tickets that need supervisor attention
            $stmt = $this->db->prepare("
                SELECT st.id, st.user_id, st.subject, st.priority, st.created_at
                FROM support_tickets st
                WHERE st.priority IN ('high', 'urgent')
                    AND st.status NOT IN ('resolved', 'closed')
                    AND st.created_at < NOW() - INTERVAL '4 hours'
                    AND NOT EXISTS (
                        SELECT 1 FROM support_ticket_escalations ste
                        WHERE ste.ticket_id = st.id
                            AND ste.escalation_reason LIKE '%High priority%'
                            AND ste.escalated_at > NOW() - INTERVAL '12 hours'
                    )
            ");

            $stmt->execute();
            $priorityTickets = $stmt->fetchAll();

            foreach ($priorityTickets as $ticket) {
                $escalationResult = $this->escalateTicket(
                    $ticket['id'],
                    0, // System escalation
                    [
                        'reason' => 'High priority ticket requires supervisor attention',
                        'escalation_level' => self::ESCALATION_LEVEL_2,
                        'priority' => $ticket['priority'] // Keep existing priority
                    ]
                );

                if ($escalationResult['success']) {
                    $escalatedCount++;
                    $results[] = [
                        'ticket_id' => $ticket['id'],
                        'reason' => 'High priority ticket requires supervisor attention',
                        'escalation_level' => self::ESCALATION_LEVEL_2
                    ];
                }
            }

        } catch (\Exception $e) {
            $this->logger && $this->logger->error('Priority-based escalation check failed: ' . $e->getMessage());
        }

        return ['escalated_count' => $escalatedCount, 'results' => $results];
    }

    /**
     * Get escalated priority level
     */
    private function getEscalatedPriority($currentPriority)
    {
        $escalationMap = [
            'low' => 'medium',
            'medium' => 'high',
            'high' => 'urgent',
            'urgent' => 'urgent' // Cannot escalate further
        ];

        return $escalationMap[$currentPriority] ?? $currentPriority;
    }

    /**
     * Reassign escalated ticket to appropriate agent/supervisor
     */
    private function reassignEscalatedTicket($ticketId, $escalationLevel)
    {
        try {
            // Find appropriate agent/supervisor based on escalation level
            $roleMap = [
                self::ESCALATION_LEVEL_1 => 'support_supervisor',
                self::ESCALATION_LEVEL_2 => 'support_supervisor',
                self::ESCALATION_LEVEL_3 => 'support_admin',
                self::ESCALATION_MANAGEMENT => 'support_admin'
            ];

            $targetRole = $roleMap[$escalationLevel] ?? 'support_supervisor';

            // Find available agents with the target role
            $stmt = $this->db->prepare("
                SELECT sa.user_id
                FROM support_agents sa
                JOIN user_roles ur ON sa.user_id = ur.user_id
                JOIN roles r ON ur.role_id = r.id
                WHERE r.name = ?
                    AND sa.is_active = true
                    AND sa.current_ticket_count < sa.max_concurrent_tickets
                ORDER BY sa.current_ticket_count ASC
                LIMIT 1
            ");

            $stmt->execute([$targetRole]);
            $agent = $stmt->fetch();

            if ($agent) {
                $assignmentEngine = new SupportAssignmentEngine($this->db, $this->logger);
                $assignmentEngine->assignTicketToAgent($ticketId, $agent['user_id'], 'Escalated ticket reassignment');
            }

        } catch (\Exception $e) {
            $this->logger && $this->logger->error('Escalated ticket reassignment failed: ' . $e->getMessage());
        }
    }

    /**
     * Notify supervisors about escalation
     */
    private function notifySupervisors($ticketId, $escalationData)
    {
        try {
            // Get ticket details for notification
            $ticket = $this->getTicketDetails($ticketId);
            if (!$ticket) {
                return;
            }

            // Find supervisors to notify
            $stmt = $this->db->prepare("
                SELECT u.email, u.name
                FROM users u
                JOIN user_roles ur ON u.id = ur.user_id
                JOIN roles r ON ur.role_id = r.id
                WHERE r.name IN ('support_supervisor', 'support_admin')
                    AND u.email IS NOT NULL
            ");

            $stmt->execute();
            $supervisors = $stmt->fetchAll();

            // In a real implementation, this would send emails or notifications
            foreach ($supervisors as $supervisor) {
                $this->logger && $this->logger->info('Escalation notification sent', [
                    'supervisor_email' => $supervisor['email'],
                    'ticket_id' => $ticketId,
                    'escalation_level' => $escalationData['escalation_level'],
                    'reason' => $escalationData['reason']
                ]);
            }

        } catch (\Exception $e) {
            $this->logger && $this->logger->error('Supervisor notification failed: ' . $e->getMessage());
        }
    }

    /**
     * Get escalation statistics
     */
    public function getEscalationStats($days = 30)
    {
        try {
            $stats = [];

            // Overall escalation statistics
            $stmt = $this->db->prepare("
                SELECT
                    COUNT(*) as total_escalations,
                    COUNT(CASE WHEN escalation_level = 'level_1' THEN 1 END) as level_1_escalations,
                    COUNT(CASE WHEN escalation_level = 'level_2' THEN 1 END) as level_2_escalations,
                    COUNT(CASE WHEN escalation_level = 'level_3' THEN 1 END) as level_3_escalations,
                    COUNT(CASE WHEN escalation_level = 'management' THEN 1 END) as management_escalations,
                    COUNT(CASE WHEN escalation_level = 'auto_priority' THEN 1 END) as auto_priority_escalations
                FROM support_ticket_escalations
                WHERE escalated_at >= NOW() - INTERVAL '{$days} days'
            ");

            $stmt->execute();
            $stats['escalation_breakdown'] = $stmt->fetch();

            // Escalation triggers
            $stmt = $this->db->prepare("
                SELECT
                    COUNT(CASE WHEN escalation_reason LIKE '%SLA%' THEN 1 END) as sla_breaches,
                    COUNT(CASE WHEN escalation_reason LIKE '%No activity%' THEN 1 END) as inactivity_escalations,
                    COUNT(CASE WHEN escalation_reason LIKE '%High priority%' THEN 1 END) as priority_escalations,
                    COUNT(CASE WHEN escalation_reason LIKE '%customer%' THEN 1 END) as customer_requests,
                    COUNT(CASE WHEN escalation_reason LIKE '%agent%' THEN 1 END) as agent_requests
                FROM support_ticket_escalations
                WHERE escalated_at >= NOW() - INTERVAL '{$days} days'
            ");

            $stmt->execute();
            $stats['escalation_triggers'] = $stmt->fetch();

            // Resolution time after escalation
            $stmt = $this->db->prepare("
                SELECT
                    AVG(EXTRACT(EPOCH FROM (st.resolved_at - ste.escalated_at))/3600) as avg_resolution_time_after_escalation,
                    COUNT(*) as escalated_and_resolved
                FROM support_ticket_escalations ste
                JOIN support_tickets st ON ste.ticket_id = st.id
                WHERE ste.escalated_at >= NOW() - INTERVAL '{$days} days'
                    AND st.status = 'resolved'
            ");

            $stmt->execute();
            $stats['post_escalation_resolution'] = $stmt->fetch();

            return [
                'success' => true,
                'period_days' => $days,
                'stats' => $stats
            ];

        } catch (\Exception $e) {
            $this->logger && $this->logger->error('Failed to get escalation stats: ' . $e->getMessage());
            return ['success' => false, 'message' => 'Failed to retrieve escalation statistics'];
        }
    }

    /**
     * Get ticket details
     */
    private function getTicketDetails($ticketId)
    {
        $stmt = $this->db->prepare("
            SELECT st.*, sc.name as category_name
            FROM support_tickets st
            LEFT JOIN support_categories sc ON st.category_id = sc.id
            WHERE st.id = ?
        ");
        $stmt->execute([$ticketId]);
        return $stmt->fetch();
    }

    /**
     * Get escalation history for a ticket
     */
    public function getTicketEscalationHistory($ticketId)
    {
        try {
            $stmt = $this->db->prepare("
                SELECT
                    ste.*,
                    COALESCE(u.name, 'System') as escalated_by_name,
                    u.email as escalated_by_email
                FROM support_ticket_escalations ste
                LEFT JOIN users u ON ste.escalated_by = u.id
                WHERE ste.ticket_id = ?
                ORDER BY ste.escalated_at DESC
            ");

            $stmt->execute([$ticketId]);
            $escalations = $stmt->fetchAll();

            return [
                'success' => true,
                'escalations' => $escalations
            ];

        } catch (\Exception $e) {
            $this->logger && $this->logger->error('Failed to get escalation history: ' . $e->getMessage());
            return ['success' => false, 'message' => 'Failed to retrieve escalation history'];
        }
    }

    /**
     * Resolve escalation
     */
    public function resolveEscalation($ticketId, $userId, $resolutionNotes = null)
    {
        try {
            // Update the latest escalation as resolved
            $stmt = $this->db->prepare("
                UPDATE support_ticket_escalations
                SET resolved_at = NOW()
                WHERE ticket_id = ?
                    AND resolved_at IS NULL
                ORDER BY escalated_at DESC
                LIMIT 1
            ");

            $stmt->execute([$ticketId]);

            // Add resolution note if provided
            if ($resolutionNotes) {
                $noteStmt = $this->db->prepare("
                    INSERT INTO support_ticket_messages (ticket_id, user_id, message, message_type, is_internal)
                    VALUES (?, ?, ?, 'system', true)
                ");

                $noteStmt->execute([$ticketId, $userId, 'Escalation resolved: ' . $resolutionNotes]);
            }

            return [
                'success' => true,
                'message' => 'Escalation resolved successfully'
            ];

        } catch (\Exception $e) {
            $this->logger && $this->logger->error('Failed to resolve escalation: ' . $e->getMessage());
            return ['success' => false, 'message' => 'Failed to resolve escalation'];
        }
    }
}
