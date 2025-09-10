<?php

namespace TPT\Core;

/**
 * Support Ticket Manager
 * Handles ticket priority and status management, workflow automation, and business rules
 */
class SupportTicketManager
{
    private $db;
    private $logger;
    private $assignmentEngine;

    // Ticket status constants
    const STATUS_OPEN = 'open';
    const STATUS_IN_PROGRESS = 'in_progress';
    const STATUS_WAITING_FOR_USER = 'waiting_for_user';
    const STATUS_WAITING_FOR_ADMIN = 'waiting_for_admin';
    const STATUS_RESOLVED = 'resolved';
    const STATUS_CLOSED = 'closed';
    const STATUS_ESCALATED = 'escalated';

    // Ticket priority constants
    const PRIORITY_LOW = 'low';
    const PRIORITY_MEDIUM = 'medium';
    const PRIORITY_HIGH = 'high';
    const PRIORITY_URGENT = 'urgent';

    // Status workflow transitions
    private $statusTransitions = [
        self::STATUS_OPEN => [
            self::STATUS_IN_PROGRESS,
            self::STATUS_WAITING_FOR_USER,
            self::STATUS_RESOLVED,
            self::STATUS_CLOSED,
            self::STATUS_ESCALATED
        ],
        self::STATUS_IN_PROGRESS => [
            self::STATUS_WAITING_FOR_USER,
            self::STATUS_WAITING_FOR_ADMIN,
            self::STATUS_RESOLVED,
            self::STATUS_CLOSED,
            self::STATUS_ESCALATED
        ],
        self::STATUS_WAITING_FOR_USER => [
            self::STATUS_IN_PROGRESS,
            self::STATUS_RESOLVED,
            self::STATUS_CLOSED,
            self::STATUS_ESCALATED
        ],
        self::STATUS_WAITING_FOR_ADMIN => [
            self::STATUS_IN_PROGRESS,
            self::STATUS_RESOLVED,
            self::STATUS_CLOSED,
            self::STATUS_ESCALATED
        ],
        self::STATUS_RESOLVED => [
            self::STATUS_CLOSED,
            self::STATUS_IN_PROGRESS, // Reopen if user responds
            self::STATUS_ESCALATED
        ],
        self::STATUS_ESCALATED => [
            self::STATUS_IN_PROGRESS,
            self::STATUS_RESOLVED,
            self::STATUS_CLOSED
        ]
    ];

    // Priority escalation rules
    private $priorityEscalationRules = [
        self::PRIORITY_LOW => [
            'auto_escalate_hours' => 48,
            'escalate_to' => self::PRIORITY_MEDIUM
        ],
        self::PRIORITY_MEDIUM => [
            'auto_escalate_hours' => 24,
            'escalate_to' => self::PRIORITY_HIGH
        ],
        self::PRIORITY_HIGH => [
            'auto_escalate_hours' => 8,
            'escalate_to' => self::PRIORITY_URGENT
        ],
        self::PRIORITY_URGENT => [
            'auto_escalate_hours' => null, // No further escalation
            'escalate_to' => null
        ]
    ];

    // Auto-close rules
    private $autoCloseRules = [
        self::STATUS_RESOLVED => [
            'days' => 7,
            'conditions' => ['no_user_response' => true]
        ]
    ];

    public function __construct($db, $logger = null)
    {
        $this->db = $db;
        $this->logger = $logger;
        $this->assignmentEngine = new SupportAssignmentEngine($db, $logger);
    }

    /**
     * Update ticket status with validation and workflow enforcement
     *
     * @param int $ticketId Ticket ID
     * @param string $newStatus New status
     * @param int $userId User making the change
     * @param array $additionalData Additional data (resolution, notes, etc.)
     * @return array Result with success status and details
     */
    public function updateTicketStatus($ticketId, $newStatus, $userId, $additionalData = [])
    {
        try {
            // Get current ticket status
            $currentTicket = $this->getTicketStatus($ticketId);
            if (!$currentTicket) {
                return ['success' => false, 'message' => 'Ticket not found'];
            }

            $currentStatus = $currentTicket['status'];

            // Validate status transition
            if (!$this->isValidStatusTransition($currentStatus, $newStatus)) {
                return [
                    'success' => false,
                    'message' => "Invalid status transition from {$currentStatus} to {$newStatus}"
                ];
            }

            // Check permissions
            if (!$this->canUserChangeStatus($userId, $ticketId, $newStatus)) {
                return ['success' => false, 'message' => 'Insufficient permissions to change ticket status'];
            }

            $this->db->beginTransaction();

            // Update ticket status
            $updateData = ['status' => $newStatus, 'updated_at' => date('Y-m-d H:i:s')];
            $updateFields = ['status = ?', 'updated_at = ?'];
            $params = [$newStatus, date('Y-m-d H:i:s')];

            // Handle status-specific logic
            if ($newStatus === self::STATUS_RESOLVED) {
                $updateData['resolved_at'] = date('Y-m-d H:i:s');
                $updateFields[] = 'resolved_at = ?';
                $params[] = date('Y-m-d H:i:s');
            } elseif ($newStatus === self::STATUS_CLOSED) {
                $updateData['closed_at'] = date('Y-m-d H:i:s');
                $updateFields[] = 'closed_at = ?';
                $params[] = date('Y-m-d H:i:s');
            }

            // Update ticket
            $stmt = $this->db->prepare("
                UPDATE support_tickets
                SET " . implode(', ', $updateFields) . "
                WHERE id = ?
            ");
            $params[] = $ticketId;
            $stmt->execute($params);

            // Add system message for status change
            $this->addStatusChangeMessage($ticketId, $userId, $currentStatus, $newStatus, $additionalData);

            // Handle status-specific actions
            $this->handleStatusSpecificActions($ticketId, $newStatus, $userId, $additionalData);

            // Update agent workload if needed
            if (in_array($newStatus, [self::STATUS_RESOLVED, self::STATUS_CLOSED])) {
                $this->updateAgentWorkloadOnClosure($ticketId);
            }

            $this->db->commit();

            // Log status change
            $this->logger && $this->logger->info('Ticket status updated', [
                'ticket_id' => $ticketId,
                'old_status' => $currentStatus,
                'new_status' => $newStatus,
                'user_id' => $userId
            ]);

            return [
                'success' => true,
                'message' => 'Ticket status updated successfully',
                'old_status' => $currentStatus,
                'new_status' => $newStatus
            ];

        } catch (\Exception $e) {
            $this->db->rollBack();
            $this->logger && $this->logger->error('Status update failed: ' . $e->getMessage());
            return ['success' => false, 'message' => 'Failed to update ticket status: ' . $e->getMessage()];
        }
    }

    /**
     * Update ticket priority with validation and escalation rules
     *
     * @param int $ticketId Ticket ID
     * @param string $newPriority New priority
     * @param int $userId User making the change
     * @param string $reason Reason for priority change
     * @return array Result with success status and details
     */
    public function updateTicketPriority($ticketId, $newPriority, $userId, $reason = null)
    {
        try {
            // Validate priority
            if (!in_array($newPriority, [self::PRIORITY_LOW, self::PRIORITY_MEDIUM, self::PRIORITY_HIGH, self::PRIORITY_URGENT])) {
                return ['success' => false, 'message' => 'Invalid priority level'];
            }

            // Get current ticket
            $ticket = $this->getTicketBasicInfo($ticketId);
            if (!$ticket) {
                return ['success' => false, 'message' => 'Ticket not found'];
            }

            // Check permissions
            if (!$this->canUserChangePriority($userId, $ticketId)) {
                return ['success' => false, 'message' => 'Insufficient permissions to change ticket priority'];
            }

            $this->db->beginTransaction();

            // Update priority
            $stmt = $this->db->prepare("
                UPDATE support_tickets
                SET priority = ?, updated_at = NOW()
                WHERE id = ?
            ");
            $stmt->execute([$newPriority, $ticketId]);

            // Recalculate due date based on new priority
            $this->recalculateDueDate($ticketId, $newPriority);

            // Add system message for priority change
            $this->addPriorityChangeMessage($ticketId, $userId, $ticket['priority'], $newPriority, $reason);

            // If escalating to urgent, consider auto-assignment to senior agent
            if ($newPriority === self::PRIORITY_URGENT && $ticket['priority'] !== self::PRIORITY_URGENT) {
                $this->handleUrgentPriorityEscalation($ticketId);
            }

            $this->db->commit();

            // Log priority change
            $this->logger && $this->logger->info('Ticket priority updated', [
                'ticket_id' => $ticketId,
                'old_priority' => $ticket['priority'],
                'new_priority' => $newPriority,
                'user_id' => $userId,
                'reason' => $reason
            ]);

            return [
                'success' => true,
                'message' => 'Ticket priority updated successfully',
                'old_priority' => $ticket['priority'],
                'new_priority' => $newPriority
            ];

        } catch (\Exception $e) {
            $this->db->rollBack();
            $this->logger && $this->logger->error('Priority update failed: ' . $e->getMessage());
            return ['success' => false, 'message' => 'Failed to update ticket priority: ' . $e->getMessage()];
        }
    }

    /**
     * Auto-escalate tickets based on priority rules and time thresholds
     *
     * @return array Results of escalation process
     */
    public function autoEscalateTickets()
    {
        try {
            $escalatedCount = 0;
            $results = [];

            foreach ($this->priorityEscalationRules as $currentPriority => $rules) {
                if (!$rules['auto_escalate_hours'] || !$rules['escalate_to']) {
                    continue;
                }

                // Find tickets that need escalation
                $stmt = $this->db->prepare("
                    SELECT st.id, st.user_id, st.subject, st.created_at
                    FROM support_tickets st
                    WHERE st.priority = ?
                        AND st.status NOT IN ('resolved', 'closed')
                        AND st.created_at < NOW() - INTERVAL '{$rules['auto_escalate_hours']} hours'
                        AND NOT EXISTS (
                            SELECT 1 FROM support_ticket_escalations ste
                            WHERE ste.ticket_id = st.id
                                AND ste.escalation_level = 'auto_priority'
                                AND ste.escalated_at > NOW() - INTERVAL '24 hours'
                        )
                ");

                $stmt->execute([$currentPriority]);
                $ticketsToEscalate = $stmt->fetchAll();

                foreach ($ticketsToEscalate as $ticket) {
                    $result = $this->escalateTicketPriority($ticket['id'], $rules['escalate_to'], 'System auto-escalation due to time threshold');

                    if ($result['success']) {
                        $escalatedCount++;
                        $results[] = [
                            'ticket_id' => $ticket['id'],
                            'old_priority' => $currentPriority,
                            'new_priority' => $rules['escalate_to'],
                            'reason' => 'Auto-escalation due to time threshold'
                        ];
                    }
                }
            }

            return [
                'success' => true,
                'escalated_count' => $escalatedCount,
                'results' => $results
            ];

        } catch (\Exception $e) {
            $this->logger && $this->logger->error('Auto-escalation failed: ' . $e->getMessage());
            return ['success' => false, 'message' => 'Auto-escalation process failed: ' . $e->getMessage()];
        }
    }

    /**
     * Auto-close resolved tickets based on rules
     *
     * @return array Results of auto-close process
     */
    public function autoCloseTickets()
    {
        try {
            $closedCount = 0;
            $results = [];

            foreach ($this->autoCloseRules as $status => $rules) {
                $stmt = $this->db->prepare("
                    SELECT st.id, st.user_id, st.subject, st.resolved_at
                    FROM support_tickets st
                    WHERE st.status = ?
                        AND st.resolved_at < NOW() - INTERVAL '{$rules['days']} days'
                        AND NOT EXISTS (
                            SELECT 1 FROM support_ticket_messages stm
                            WHERE stm.ticket_id = st.id
                                AND stm.user_id = st.user_id
                                AND stm.created_at > st.resolved_at
                        )
                ");

                $stmt->execute([$status]);
                $ticketsToClose = $stmt->fetchAll();

                foreach ($ticketsToClose as $ticket) {
                    $result = $this->updateTicketStatus(
                        $ticket['id'],
                        self::STATUS_CLOSED,
                        0, // System user
                        ['reason' => 'Auto-closed due to inactivity after resolution']
                    );

                    if ($result['success']) {
                        $closedCount++;
                        $results[] = [
                            'ticket_id' => $ticket['id'],
                            'reason' => 'Auto-closed due to inactivity after resolution'
                        ];
                    }
                }
            }

            return [
                'success' => true,
                'closed_count' => $closedCount,
                'results' => $results
            ];

        } catch (\Exception $e) {
            $this->logger && $this->logger->error('Auto-close failed: ' . $e->getMessage());
            return ['success' => false, 'message' => 'Auto-close process failed: ' . $e->getMessage()];
        }
    }

    /**
     * Get ticket workflow statistics
     *
     * @param int $days Number of days to look back
     * @return array Workflow statistics
     */
    public function getWorkflowStats($days = 30)
    {
        try {
            $stats = [];

            // Status distribution
            $stmt = $this->db->prepare("
                SELECT status, COUNT(*) as count
                FROM support_tickets
                WHERE created_at >= NOW() - INTERVAL '{$days} days'
                GROUP BY status
                ORDER BY count DESC
            ");
            $stmt->execute();
            $stats['status_distribution'] = $stmt->fetchAll();

            // Priority distribution
            $stmt = $this->db->prepare("
                SELECT priority, COUNT(*) as count
                FROM support_tickets
                WHERE created_at >= NOW() - INTERVAL '{$days} days'
                GROUP BY priority
                ORDER BY count DESC
            ");
            $stmt->execute();
            $stats['priority_distribution'] = $stmt->fetchAll();

            // Average resolution times by priority
            $stmt = $this->db->prepare("
                SELECT
                    priority,
                    AVG(EXTRACT(EPOCH FROM (resolved_at - created_at))/3600) as avg_resolution_hours,
                    COUNT(*) as resolved_count
                FROM support_tickets
                WHERE status IN ('resolved', 'closed')
                    AND created_at >= NOW() - INTERVAL '{$days} days'
                GROUP BY priority
                ORDER BY avg_resolution_hours DESC
            ");
            $stmt->execute();
            $stats['resolution_times'] = $stmt->fetchAll();

            // Escalation statistics
            $stmt = $this->db->prepare("
                SELECT
                    COUNT(*) as total_escalations,
                    COUNT(CASE WHEN escalation_level = 'auto_priority' THEN 1 END) as auto_escalations,
                    COUNT(CASE WHEN escalation_level = 'manual' THEN 1 END) as manual_escalations
                FROM support_ticket_escalations
                WHERE escalated_at >= NOW() - INTERVAL '{$days} days'
            ");
            $stmt->execute();
            $stats['escalation_stats'] = $stmt->fetch();

            return [
                'success' => true,
                'period_days' => $days,
                'stats' => $stats
            ];

        } catch (\Exception $e) {
            $this->logger && $this->logger->error('Workflow stats failed: ' . $e->getMessage());
            return ['success' => false, 'message' => 'Failed to retrieve workflow statistics: ' . $e->getMessage()];
        }
    }

    /**
     * Validate status transition
     */
    private function isValidStatusTransition($currentStatus, $newStatus)
    {
        return isset($this->statusTransitions[$currentStatus]) &&
               in_array($newStatus, $this->statusTransitions[$currentStatus]);
    }

    /**
     * Check if user can change ticket status
     */
    private function canUserChangeStatus($userId, $ticketId, $newStatus)
    {
        // Get user's roles and ticket ownership
        $stmt = $this->db->prepare("
            SELECT
                CASE WHEN st.user_id = ? THEN 'owner' ELSE 'not_owner' END as ownership,
                ARRAY_AGG(r.name) as roles
            FROM support_tickets st
            CROSS JOIN user_roles ur
            JOIN roles r ON ur.role_id = r.id
            WHERE st.id = ? AND ur.user_id = ?
            GROUP BY st.user_id
        ");

        $stmt->execute([$userId, $ticketId, $userId]);
        $userInfo = $stmt->fetch();

        if (!$userInfo) {
            return false;
        }

        $roles = $userInfo['roles'] ?? [];
        $isOwner = $userInfo['ownership'] === 'owner';

        // Define status change permissions
        $ownerAllowedStatuses = [self::STATUS_WAITING_FOR_USER, self::STATUS_RESOLVED];
        $agentAllowedStatuses = [
            self::STATUS_OPEN,
            self::STATUS_IN_PROGRESS,
            self::STATUS_WAITING_FOR_USER,
            self::STATUS_WAITING_FOR_ADMIN,
            self::STATUS_RESOLVED,
            self::STATUS_CLOSED,
            self::STATUS_ESCALATED
        ];

        // Check permissions based on role and ownership
        if ($isOwner && in_array($newStatus, $ownerAllowedStatuses)) {
            return true;
        }

        if (array_intersect($roles, ['support_agent', 'support_supervisor', 'support_admin'])) {
            return in_array($newStatus, $agentAllowedStatuses);
        }

        return false;
    }

    /**
     * Check if user can change ticket priority
     */
    private function canUserChangePriority($userId, $ticketId)
    {
        // Get user's roles
        $stmt = $this->db->prepare("
            SELECT ARRAY_AGG(r.name) as roles
            FROM user_roles ur
            JOIN roles r ON ur.role_id = r.id
            WHERE ur.user_id = ?
        ");

        $stmt->execute([$userId]);
        $userInfo = $stmt->fetch();

        if (!$userInfo) {
            return false;
        }

        $roles = $userInfo['roles'] ?? [];

        // Only agents, supervisors, and admins can change priority
        return !empty(array_intersect($roles, [
            'support_agent',
            'support_agent_senior',
            'support_agent_specialist',
            'support_supervisor',
            'support_admin'
        ]));
    }

    /**
     * Get ticket status
     */
    private function getTicketStatus($ticketId)
    {
        $stmt = $this->db->prepare("SELECT id, status FROM support_tickets WHERE id = ?");
        $stmt->execute([$ticketId]);
        return $stmt->fetch();
    }

    /**
     * Get basic ticket info
     */
    private function getTicketBasicInfo($ticketId)
    {
        $stmt = $this->db->prepare("SELECT id, priority, user_id FROM support_tickets WHERE id = ?");
        $stmt->execute([$ticketId]);
        return $stmt->fetch();
    }

    /**
     * Add status change message
     */
    private function addStatusChangeMessage($ticketId, $userId, $oldStatus, $newStatus, $additionalData)
    {
        $message = "Status changed from {$oldStatus} to {$newStatus}";

        if (isset($additionalData['resolution'])) {
            $message .= "\n\nResolution: " . $additionalData['resolution'];
        }

        $stmt = $this->db->prepare("
            INSERT INTO support_ticket_messages (ticket_id, user_id, message, message_type, is_internal)
            VALUES (?, ?, ?, 'system', ?)
        ");

        $stmt->execute([
            $ticketId,
            $userId,
            $message,
            isset($additionalData['internal_notes']) ? true : false
        ]);
    }

    /**
     * Add priority change message
     */
    private function addPriorityChangeMessage($ticketId, $userId, $oldPriority, $newPriority, $reason)
    {
        $message = "Priority changed from {$oldPriority} to {$newPriority}";

        if ($reason) {
            $message .= "\n\nReason: " . $reason;
        }

        $stmt = $this->db->prepare("
            INSERT INTO support_ticket_messages (ticket_id, user_id, message, message_type, is_internal)
            VALUES (?, ?, ?, 'system', true)
        ");

        $stmt->execute([$ticketId, $userId, $message]);
    }

    /**
     * Handle status-specific actions
     */
    private function handleStatusSpecificActions($ticketId, $newStatus, $userId, $additionalData)
    {
        switch ($newStatus) {
            case self::STATUS_RESOLVED:
                // Schedule auto-close if no response from user
                $this->scheduleAutoClose($ticketId);
                break;

            case self::STATUS_ESCALATED:
                // Notify supervisors
                $this->notifySupervisors($ticketId, $additionalData['escalation_reason'] ?? 'Ticket escalated');
                break;

            case self::STATUS_IN_PROGRESS:
                // Update agent workload
                $this->updateAgentWorkloadOnAssignment($ticketId);
                break;
        }
    }

    /**
     * Update agent workload when ticket is closed
     */
    private function updateAgentWorkloadOnClosure($ticketId)
    {
        $stmt = $this->db->prepare("
            UPDATE support_agents
            SET current_ticket_count = GREATEST(0, current_ticket_count - 1)
            WHERE user_id = (
                SELECT assigned_agent_id FROM support_tickets WHERE id = ?
            )
        ");
        $stmt->execute([$ticketId]);
    }

    /**
     * Update agent workload when ticket is assigned
     */
    private function updateAgentWorkloadOnAssignment($ticketId)
    {
        $stmt = $this->db->prepare("
            UPDATE support_agents
            SET current_ticket_count = current_ticket_count + 1
            WHERE user_id = (
                SELECT assigned_agent_id FROM support_tickets WHERE id = ?
            )
        ");
        $stmt->execute([$ticketId]);
    }

    /**
     * Recalculate due date based on priority
     */
    private function recalculateDueDate($ticketId, $priority)
    {
        // Get SLA policy for this priority
        $stmt = $this->db->prepare("
            SELECT response_time_hours, resolution_time_hours
            FROM support_sla_policies
            WHERE priority = ? AND is_active = true
            ORDER BY id DESC LIMIT 1
        ");
        $stmt->execute([$priority]);
        $sla = $stmt->fetch();

        if ($sla) {
            $dueDate = new \DateTime();
            $dueDate->modify("+{$sla['resolution_time_hours']} hours");

            $updateStmt = $this->db->prepare("
                UPDATE support_tickets
                SET due_date = ?
                WHERE id = ?
            ");
            $updateStmt->execute([$dueDate->format('Y-m-d H:i:s'), $ticketId]);
        }
    }

    /**
     * Handle urgent priority escalation
     */
    private function handleUrgentPriorityEscalation($ticketId)
    {
        // Try to assign to senior agent or supervisor
        $result = $this->assignmentEngine->autoAssignTicket($ticketId);

        if (!$result['success']) {
            // If auto-assignment fails, notify supervisors
            $this->notifySupervisors($ticketId, 'Urgent priority ticket requires immediate attention');
        }
    }

    /**
     * Escalate ticket priority
     */
    private function escalateTicketPriority($ticketId, $newPriority, $reason)
    {
        return $this->updateTicketPriority($ticketId, $newPriority, 0, $reason);
    }

    /**
     * Schedule auto-close for resolved ticket
     */
    private function scheduleAutoClose($ticketId)
    {
        // This would typically integrate with a job queue system
        // For now, we'll just log it
        $this->logger && $this->logger->info('Auto-close scheduled', [
            'ticket_id' => $ticketId,
            'scheduled_for' => date('Y-m-d H:i:s', strtotime('+7 days'))
        ]);
    }

    /**
     * Notify supervisors about escalated ticket
     */
    private function notifySupervisors($ticketId, $reason)
    {
        // This would typically send notifications via email/WebSocket
        // For now, we'll just log it
        $this->logger && $this->logger->info('Supervisor notification', [
            'ticket_id' => $ticketId,
            'reason' => $reason,
            'notification_type' => 'escalation'
        ]);
    }

    /**
     * Get valid status transitions for a ticket
     */
    public function getValidStatusTransitions($ticketId)
    {
        $ticket = $this->getTicketStatus($ticketId);
        if (!$ticket) {
            return [];
        }

        return $this->statusTransitions[$ticket['status']] ?? [];
    }

    /**
     * Get ticket priority escalation info
     */
    public function getPriorityEscalationInfo($priority)
    {
        return $this->priorityEscalationRules[$priority] ?? null;
    }

    /**
     * Bulk update ticket statuses
     */
    public function bulkUpdateStatuses($ticketIds, $newStatus, $userId, $reason = null)
    {
        $results = [];
        $successCount = 0;

        foreach ($ticketIds as $ticketId) {
            $result = $this->updateTicketStatus($ticketId, $newStatus, $userId, ['reason' => $reason]);
            $results[] = [
                'ticket_id' => $ticketId,
                'success' => $result['success'],
                'message' => $result['message']
            ];

            if ($result['success']) {
                $successCount++;
            }
        }

        return [
            'success' => true,
            'total_processed' => count($ticketIds),
            'success_count' => $successCount,
            'results' => $results
        ];
    }

    /**
     * Bulk update ticket priorities
     */
    public function bulkUpdatePriorities($ticketIds, $newPriority, $userId, $reason = null)
    {
        $results = [];
        $successCount = 0;

        foreach ($ticketIds as $ticketId) {
            $result = $this->updateTicketPriority($ticketId, $newPriority, $userId, $reason);
            $results[] = [
                'ticket_id' => $ticketId,
                'success' => $result['success'],
                'message' => $result['message']
            ];

            if ($result['success']) {
                $successCount++;
            }
        }

        return [
            'success' => true,
            'total_processed' => count($ticketIds),
            'success_count' => $successCount,
            'results' => $results
        ];
    }
}
