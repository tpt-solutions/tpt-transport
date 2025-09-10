<?php

namespace TPT\Core;

/**
 * Support Audit Logger
 * Handles audit logging and assignment history for support tickets
 */
class SupportAuditLogger
{
    private $db;
    private $logger;

    // Audit event types
    const EVENT_TICKET_CREATED = 'ticket_created';
    const EVENT_TICKET_UPDATED = 'ticket_updated';
    const EVENT_TICKET_ASSIGNED = 'ticket_assigned';
    const EVENT_TICKET_STATUS_CHANGED = 'ticket_status_changed';
    const EVENT_TICKET_PRIORITY_CHANGED = 'ticket_priority_changed';
    const EVENT_MESSAGE_ADDED = 'message_added';
    const EVENT_FILE_ATTACHED = 'file_attached';
    const EVENT_TAG_ADDED = 'tag_added';
    const EVENT_TAG_REMOVED = 'tag_removed';
    const EVENT_ESCALATED = 'escalated';
    const EVENT_CLOSED = 'closed';
    const EVENT_REOPENED = 'reopened';
    const EVENT_VIEWED = 'viewed';
    const EVENT_RESPONSE_USED = 'response_used';
    const EVENT_BULK_OPERATION = 'bulk_operation';

    // Audit levels
    const LEVEL_INFO = 'info';
    const LEVEL_WARNING = 'warning';
    const LEVEL_ERROR = 'error';
    const LEVEL_CRITICAL = 'critical';

    public function __construct($db, $logger = null)
    {
        $this->db = $db;
        $this->logger = $logger;
    }

    /**
     * Log ticket creation
     *
     * @param int $ticketId Ticket ID
     * @param int $userId User who created the ticket
     * @param array $ticketData Ticket data
     * @return bool Success status
     */
    public function logTicketCreation($ticketId, $userId, $ticketData)
    {
        return $this->logEvent(
            $ticketId,
            self::EVENT_TICKET_CREATED,
            self::LEVEL_INFO,
            $userId,
            'Ticket created',
            [
                'subject' => $ticketData['subject'],
                'category_id' => $ticketData['category_id'],
                'priority' => $ticketData['priority']
            ]
        );
    }

    /**
     * Log ticket assignment
     *
     * @param int $ticketId Ticket ID
     * @param int $assignedBy User who assigned the ticket
     * @param int $assignedTo Agent assigned to the ticket
     * @param string $reason Assignment reason
     * @return bool Success status
     */
    public function logTicketAssignment($ticketId, $assignedBy, $assignedTo, $reason = null)
    {
        return $this->logEvent(
            $ticketId,
            self::EVENT_TICKET_ASSIGNED,
            self::LEVEL_INFO,
            $assignedBy,
            'Ticket assigned to agent',
            [
                'assigned_to' => $assignedTo,
                'reason' => $reason
            ]
        );
    }

    /**
     * Log ticket status change
     *
     * @param int $ticketId Ticket ID
     * @param string $oldStatus Old status
     * @param string $newStatus New status
     * @param int $userId User who changed the status
     * @param string $message Optional message
     * @return bool Success status
     */
    public function logStatusChange($ticketId, $oldStatus, $newStatus, $userId, $message = null)
    {
        return $this->logEvent(
            $ticketId,
            self::EVENT_TICKET_STATUS_CHANGED,
            self::LEVEL_INFO,
            $userId,
            'Ticket status changed',
            [
                'old_status' => $oldStatus,
                'new_status' => $newStatus,
                'message' => $message
            ]
        );
    }

    /**
     * Log ticket priority change
     *
     * @param int $ticketId Ticket ID
     * @param string $oldPriority Old priority
     * @param string $newPriority New priority
     * @param int $userId User who changed the priority
     * @param string $reason Optional reason
     * @return bool Success status
     */
    public function logPriorityChange($ticketId, $oldPriority, $newPriority, $userId, $reason = null)
    {
        return $this->logEvent(
            $ticketId,
            self::EVENT_TICKET_PRIORITY_CHANGED,
            self::LEVEL_INFO,
            $userId,
            'Ticket priority changed',
            [
                'old_priority' => $oldPriority,
                'new_priority' => $newPriority,
                'reason' => $reason
            ]
        );
    }

    /**
     * Log message addition
     *
     * @param int $ticketId Ticket ID
     * @param int $messageId Message ID
     * @param int $userId User who added the message
     * @param bool $isInternal Whether the message is internal
     * @return bool Success status
     */
    public function logMessageAdded($ticketId, $messageId, $userId, $isInternal = false)
    {
        return $this->logEvent(
            $ticketId,
            self::EVENT_MESSAGE_ADDED,
            self::LEVEL_INFO,
            $userId,
            'Message added to ticket',
            [
                'message_id' => $messageId,
                'is_internal' => $isInternal
            ]
        );
    }

    /**
     * Log file attachment
     *
     * @param int $ticketId Ticket ID
     * @param int $attachmentId Attachment ID
     * @param string $filename Filename
     * @param int $userId User who attached the file
     * @return bool Success status
     */
    public function logFileAttached($ticketId, $attachmentId, $filename, $userId)
    {
        return $this->logEvent(
            $ticketId,
            self::EVENT_FILE_ATTACHED,
            self::LEVEL_INFO,
            $userId,
            'File attached to ticket',
            [
                'attachment_id' => $attachmentId,
                'filename' => $filename
            ]
        );
    }

    /**
     * Log tag addition/removal
     *
     * @param int $ticketId Ticket ID
     * @param string $tagName Tag name
     * @param bool $added Whether tag was added or removed
     * @param int $userId User who performed the action
     * @return bool Success status
     */
    public function logTagChange($ticketId, $tagName, $added, $userId)
    {
        $event = $added ? self::EVENT_TAG_ADDED : self::EVENT_TAG_REMOVED;
        $action = $added ? 'added' : 'removed';

        return $this->logEvent(
            $ticketId,
            $event,
            self::LEVEL_INFO,
            $userId,
            "Tag {$action}",
            [
                'tag_name' => $tagName,
                'action' => $action
            ]
        );
    }

    /**
     * Log ticket escalation
     *
     * @param int $ticketId Ticket ID
     * @param int $userId User who escalated
     * @param string $reason Escalation reason
     * @param string $escalationLevel Escalation level
     * @return bool Success status
     */
    public function logEscalation($ticketId, $userId, $reason, $escalationLevel = null)
    {
        return $this->logEvent(
            $ticketId,
            self::EVENT_ESCALATED,
            self::LEVEL_WARNING,
            $userId,
            'Ticket escalated',
            [
                'reason' => $reason,
                'escalation_level' => $escalationLevel
            ]
        );
    }

    /**
     * Log canned response usage
     *
     * @param int $ticketId Ticket ID
     * @param int $responseId Response ID
     * @param int $userId User who used the response
     * @return bool Success status
     */
    public function logResponseUsage($ticketId, $responseId, $userId)
    {
        return $this->logEvent(
            $ticketId,
            self::EVENT_RESPONSE_USED,
            self::LEVEL_INFO,
            $userId,
            'Canned response used',
            [
                'response_id' => $responseId
            ]
        );
    }

    /**
     * Log bulk operation
     *
     * @param array $ticketIds Ticket IDs affected
     * @param string $operation Operation type
     * @param int $userId User who performed the operation
     * @param array $operationData Operation data
     * @return bool Success status
     */
    public function logBulkOperation($ticketIds, $operation, $userId, $operationData = [])
    {
        // Log for each ticket individually
        $success = true;
        foreach ($ticketIds as $ticketId) {
            $result = $this->logEvent(
                $ticketId,
                self::EVENT_BULK_OPERATION,
                self::LEVEL_INFO,
                $userId,
                'Bulk operation performed',
                [
                    'operation' => $operation,
                    'operation_data' => $operationData
                ]
            );
            if (!$result) {
                $success = false;
            }
        }

        return $success;
    }

    /**
     * Log ticket view
     *
     * @param int $ticketId Ticket ID
     * @param int $userId User who viewed the ticket
     * @return bool Success status
     */
    public function logTicketView($ticketId, $userId)
    {
        return $this->logEvent(
            $ticketId,
            self::EVENT_VIEWED,
            self::LEVEL_INFO,
            $userId,
            'Ticket viewed',
            []
        );
    }

    /**
     * Get audit trail for a ticket
     *
     * @param int $ticketId Ticket ID
     * @param int $userId User requesting the audit trail (for permission check)
     * @param array $filters Additional filters
     * @return array Audit trail
     */
    public function getAuditTrail($ticketId, $userId, $filters = [])
    {
        try {
            // Check permissions
            if (!$this->canViewAuditTrail($userId, $ticketId)) {
                return ['success' => false, 'message' => 'Permission denied'];
            }

            $whereConditions = ['sa.ticket_id = ?'];
            $params = [$ticketId];

            // Add date filters
            if (!empty($filters['date_from'])) {
                $whereConditions[] = "sa.created_at >= ?";
                $params[] = $filters['date_from'];
            }

            if (!empty($filters['date_to'])) {
                $whereConditions[] = "sa.created_at <= ?";
                $params[] = $filters['date_to'];
            }

            // Add event type filter
            if (!empty($filters['event_type'])) {
                $whereConditions[] = "sa.event_type = ?";
                $params[] = $filters['event_type'];
            }

            // Add user filter
            if (!empty($filters['user_id'])) {
                $whereConditions[] = "sa.user_id = ?";
                $params[] = $filters['user_id'];
            }

            $whereClause = implode(" AND ", $whereConditions);

            // Add ordering
            $orderBy = $filters['order_by'] ?? 'created_at';
            $orderDirection = $filters['order_direction'] ?? 'DESC';
            $validOrderFields = ['created_at', 'event_type', 'user_id'];

            if (!in_array($orderBy, $validOrderFields)) {
                $orderBy = 'created_at';
            }

            // Add pagination
            $limit = $filters['limit'] ?? 100;
            $offset = $filters['offset'] ?? 0;

            $stmt = $this->db->prepare("
                SELECT
                    sa.*,
                    u.name as user_name,
                    u.email as user_email
                FROM support_audit_log sa
                LEFT JOIN users u ON sa.user_id = u.id
                WHERE {$whereClause}
                ORDER BY {$orderBy} {$orderDirection}
                LIMIT ? OFFSET ?
            ");

            $params[] = $limit;
            $params[] = $offset;
            $stmt->execute($params);
            $auditEntries = $stmt->fetchAll();

            // Get total count
            $countStmt = $this->db->prepare("
                SELECT COUNT(*) as total
                FROM support_audit_log sa
                WHERE {$whereClause}
            ");
            $countStmt->execute(array_slice($params, 0, -2)); // Remove limit and offset
            $totalCount = $countStmt->fetch()['total'];

            return [
                'success' => true,
                'audit_trail' => $auditEntries,
                'total_count' => $totalCount,
                'limit' => $limit,
                'offset' => $offset,
                'has_more' => ($offset + $limit) < $totalCount
            ];

        } catch (\Exception $e) {
            $this->logger && $this->logger->error('Get audit trail failed: ' . $e->getMessage());
            return ['success' => false, 'message' => 'Failed to get audit trail'];
        }
    }

    /**
     * Get assignment history for a ticket
     *
     * @param int $ticketId Ticket ID
     * @param int $userId User requesting the history
     * @return array Assignment history
     */
    public function getAssignmentHistory($ticketId, $userId)
    {
        try {
            // Check permissions
            if (!$this->canViewAuditTrail($userId, $ticketId)) {
                return ['success' => false, 'message' => 'Permission denied'];
            }

            $stmt = $this->db->prepare("
                SELECT
                    sa.created_at,
                    sa.user_id,
                    u.name as assigned_by_name,
                    JSON_EXTRACT(sa.details, '$.assigned_to') as assigned_to,
                    ua.name as assigned_to_name,
                    JSON_EXTRACT(sa.details, '$.reason') as reason
                FROM support_audit_log sa
                LEFT JOIN users u ON sa.user_id = u.id
                LEFT JOIN users ua ON JSON_EXTRACT(sa.details, '$.assigned_to') = ua.id
                WHERE sa.ticket_id = ? AND sa.event_type = ?
                ORDER BY sa.created_at DESC
            ");

            $stmt->execute([$ticketId, self::EVENT_TICKET_ASSIGNED]);
            $assignmentHistory = $stmt->fetchAll();

            return [
                'success' => true,
                'assignment_history' => $assignmentHistory
            ];

        } catch (\Exception $e) {
            $this->logger && $this->logger->error('Get assignment history failed: ' . $e->getMessage());
            return ['success' => false, 'message' => 'Failed to get assignment history'];
        }
    }

    /**
     * Get audit statistics
     *
     * @param string $dateFrom Start date
     * @param string $dateTo End date
     * @param int $userId User requesting statistics
     * @return array Audit statistics
     */
    public function getAuditStatistics($dateFrom, $dateTo, $userId = null)
    {
        try {
            $whereConditions = ["sa.created_at BETWEEN ? AND ?"];
            $params = [$dateFrom, $dateTo];

            // Add user filter if specified
            if ($userId) {
                $whereConditions[] = "sa.user_id = ?";
                $params[] = $userId;
            }

            $whereClause = implode(" AND ", $whereConditions);

            $stats = [];

            // Overall audit activity
            $stmt = $this->db->prepare("
                SELECT
                    COUNT(*) as total_events,
                    COUNT(DISTINCT ticket_id) as tickets_affected,
                    COUNT(DISTINCT user_id) as active_users
                FROM support_audit_log sa
                WHERE {$whereClause}
            ");

            $stmt->execute($params);
            $stats['overall'] = $stmt->fetch();

            // Events by type
            $stmt = $this->db->prepare("
                SELECT
                    event_type,
                    COUNT(*) as event_count
                FROM support_audit_log sa
                WHERE {$whereClause}
                GROUP BY event_type
                ORDER BY event_count DESC
            ");

            $stmt->execute($params);
            $stats['events_by_type'] = $stmt->fetchAll();

            // Events by level
            $stmt = $this->db->prepare("
                SELECT
                    level,
                    COUNT(*) as event_count
                FROM support_audit_log sa
                WHERE {$whereClause}
                GROUP BY level
                ORDER BY event_count DESC
            ");

            $stmt->execute($params);
            $stats['events_by_level'] = $stmt->fetchAll();

            // Most active users
            $stmt = $this->db->prepare("
                SELECT
                    u.name as user_name,
                    u.email as user_email,
                    COUNT(*) as event_count
                FROM support_audit_log sa
                JOIN users u ON sa.user_id = u.id
                WHERE {$whereClause}
                GROUP BY sa.user_id, u.name, u.email
                ORDER BY event_count DESC
                LIMIT 10
            ");

            $stmt->execute($params);
            $stats['most_active_users'] = $stmt->fetchAll();

            // Events by hour of day
            $stmt = $this->db->prepare("
                SELECT
                    EXTRACT(HOUR FROM sa.created_at) as hour,
                    COUNT(*) as event_count
                FROM support_audit_log sa
                WHERE {$whereClause}
                GROUP BY EXTRACT(HOUR FROM sa.created_at)
                ORDER BY hour
            ");

            $stmt->execute($params);
            $stats['events_by_hour'] = $stmt->fetchAll();

            return [
                'success' => true,
                'period' => ['from' => $dateFrom, 'to' => $dateTo],
                'statistics' => $stats
            ];

        } catch (\Exception $e) {
            $this->logger && $this->logger->error('Get audit statistics failed: ' . $e->getMessage());
            return ['success' => false, 'message' => 'Failed to get audit statistics'];
        }
    }

    /**
     * Search audit logs
     *
     * @param array $filters Search filters
     * @param int $userId User performing the search
     * @return array Search results
     */
    public function searchAuditLogs($filters, $userId)
    {
        try {
            // Check if user has permission to search audit logs
            if (!$this->canSearchAuditLogs($userId)) {
                return ['success' => false, 'message' => 'Permission denied'];
            }

            $whereConditions = [];
            $params = [];

            // Add date range
            if (!empty($filters['date_from'])) {
                $whereConditions[] = "sa.created_at >= ?";
                $params[] = $filters['date_from'];
            }

            if (!empty($filters['date_to'])) {
                $whereConditions[] = "sa.created_at <= ?";
                $params[] = $filters['date_to'];
            }

            // Add ticket ID filter
            if (!empty($filters['ticket_id'])) {
                $whereConditions[] = "sa.ticket_id = ?";
                $params[] = $filters['ticket_id'];
            }

            // Add user ID filter
            if (!empty($filters['user_id'])) {
                $whereConditions[] = "sa.user_id = ?";
                $params[] = $filters['user_id'];
            }

            // Add event type filter
            if (!empty($filters['event_type'])) {
                $whereConditions[] = "sa.event_type = ?";
                $params[] = $filters['event_type'];
            }

            // Add level filter
            if (!empty($filters['level'])) {
                $whereConditions[] = "sa.level = ?";
                $params[] = $filters['level'];
            }

            // Add search query
            if (!empty($filters['query'])) {
                $whereConditions[] = "(sa.description ILIKE ? OR sa.details::text ILIKE ?)";
                $params[] = "%{$filters['query']}%";
                $params[] = "%{$filters['query']}%";
            }

            $whereClause = !empty($whereConditions) ? "WHERE " . implode(" AND ", $whereConditions) : "";

            // Add pagination
            $limit = $filters['limit'] ?? 50;
            $offset = $filters['offset'] ?? 0;

            $stmt = $this->db->prepare("
                SELECT
                    sa.*,
                    u.name as user_name,
                    u.email as user_email,
                    st.subject as ticket_subject
                FROM support_audit_log sa
                LEFT JOIN users u ON sa.user_id = u.id
                LEFT JOIN support_tickets st ON sa.ticket_id = st.id
                {$whereClause}
                ORDER BY sa.created_at DESC
                LIMIT ? OFFSET ?
            ");

            $params[] = $limit;
            $params[] = $offset;
            $stmt->execute($params);
            $auditLogs = $stmt->fetchAll();

            // Get total count
            $countStmt = $this->db->prepare("
                SELECT COUNT(*) as total
                FROM support_audit_log sa
                {$whereClause}
            ");
            $countStmt->execute(array_slice($params, 0, -2)); // Remove limit and offset
            $totalCount = $countStmt->fetch()['total'];

            return [
                'success' => true,
                'audit_logs' => $auditLogs,
                'total_count' => $totalCount,
                'limit' => $limit,
                'offset' => $offset,
                'has_more' => ($offset + $limit) < $totalCount
            ];

        } catch (\Exception $e) {
            $this->logger && $this->logger->error('Search audit logs failed: ' . $e->getMessage());
            return ['success' => false, 'message' => 'Failed to search audit logs'];
        }
    }

    /**
     * Clean up old audit logs
     *
     * @param int $daysOld Number of days to keep
     * @return array Cleanup result
     */
    public function cleanupOldLogs($daysOld = 365)
    {
        try {
            $cutoffDate = date('Y-m-d H:i:s', strtotime("-{$daysOld} days"));

            $stmt = $this->db->prepare("
                DELETE FROM support_audit_log
                WHERE created_at < ?
            ");

            $stmt->execute([$cutoffDate]);
            $deletedCount = $stmt->rowCount();

            // Log the cleanup
            $this->logger && $this->logger->info('Audit logs cleaned up', [
                'deleted_count' => $deletedCount,
                'cutoff_date' => $cutoffDate
            ]);

            return [
                'success' => true,
                'message' => "Deleted {$deletedCount} old audit log entries",
                'deleted_count' => $deletedCount
            ];

        } catch (\Exception $e) {
            $this->logger && $this->logger->error('Cleanup old logs failed: ' . $e->getMessage());
            return ['success' => false, 'message' => 'Failed to cleanup old logs'];
        }
    }

    // Private helper methods

    /**
     * Log an audit event
     */
    private function logEvent($ticketId, $eventType, $level, $userId, $description, $details = [])
    {
        try {
            $stmt = $this->db->prepare("
                INSERT INTO support_audit_log (
                    ticket_id, event_type, level, user_id, description, details, created_at
                ) VALUES (?, ?, ?, ?, ?, ?, NOW())
            ");

            $stmt->execute([
                $ticketId,
                $eventType,
                $level,
                $userId,
                $description,
                json_encode($details)
            ]);

            return true;

        } catch (\Exception $e) {
            $this->logger && $this->logger->error('Log event failed: ' . $e->getMessage());
            return false;
        }
    }

    /**
     * Check if user can view audit trail
     */
    private function canViewAuditTrail($userId, $ticketId)
    {
        if (!$userId) {
            return false;
        }

        try {
            // Check if user is admin/supervisor or ticket owner/agent
            $stmt = $this->db->prepare("
                SELECT COUNT(*) as count
                FROM users u
                LEFT JOIN user_roles ur ON u.id = ur.user_id
                LEFT JOIN roles r ON ur.role_id = r.id
                LEFT JOIN support_tickets st ON st.id = ?
                WHERE u.id = ? AND (
                    r.name IN ('admin', 'support_supervisor', 'support_admin') OR
                    st.user_id = ? OR
                    st.assigned_agent_id = ?
                )
            ");

            $stmt->execute([$ticketId, $userId, $userId, $userId]);
            return $stmt->fetch()['count'] > 0;

        } catch (\Exception $e) {
            return false;
        }
    }

    /**
     * Check if user can search audit logs
     */
    private function canSearchAuditLogs($userId)
    {
        if (!$userId) {
            return false;
        }

        try {
            $stmt = $this->db->prepare("
                SELECT COUNT(*) as count
                FROM user_roles ur
                JOIN roles r ON ur.role_id = r.id
                WHERE ur.user_id = ? AND r.name IN ('admin', 'support_supervisor', 'support_admin')
            ");

            $stmt->execute([$userId]);
            return $stmt->fetch()['count'] > 0;

        } catch (\Exception $e) {
            return false;
        }
    }

    /**
     * Get supported event types
     */
    public function getSupportedEventTypes()
    {
        return [
            self::EVENT_TICKET_CREATED => 'Ticket Created',
            self::EVENT_TICKET_UPDATED => 'Ticket Updated',
            self::EVENT_TICKET_ASSIGNED => 'Ticket Assigned',
            self::EVENT_TICKET_STATUS_CHANGED => 'Status Changed',
            self::EVENT_TICKET_PRIORITY_CHANGED => 'Priority Changed',
            self::EVENT_MESSAGE_ADDED => 'Message Added',
            self::EVENT_FILE_ATTACHED => 'File Attached',
            self::EVENT_TAG_ADDED => 'Tag Added',
            self::EVENT_TAG_REMOVED => 'Tag Removed',
            self::EVENT_ESCALATED => 'Escalated',
            self::EVENT_CLOSED => 'Closed',
            self::EVENT_REOPENED => 'Reopened',
            self::EVENT_VIEWED => 'Viewed',
            self::EVENT_RESPONSE_USED => 'Response Used',
            self::EVENT_BULK_OPERATION => 'Bulk Operation'
        ];
    }

    /**
     * Get supported audit levels
     */
    public function getSupportedLevels()
    {
        return [
            self::LEVEL_INFO => 'Info',
            self::LEVEL_WARNING => 'Warning',
            self::LEVEL_ERROR => 'Error',
            self::LEVEL_CRITICAL => 'Critical'
        ];
    }
}
