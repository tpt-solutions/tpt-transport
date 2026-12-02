<?php

namespace TPT\Core;

/**
 * Support Bulk Operations Manager
 * Handles bulk operations and export functionality for support tickets
 */
class SupportBulkOperationsManager
{
    private $db;
    private $logger;
    private $ticketManager;

    // Export formats
    const FORMAT_CSV = 'csv';
    const FORMAT_EXCEL = 'excel';
    const FORMAT_JSON = 'json';
    const FORMAT_PDF = 'pdf';

    // Bulk operation types
    const OPERATION_ASSIGN = 'assign';
    const OPERATION_UPDATE_STATUS = 'update_status';
    const OPERATION_UPDATE_PRIORITY = 'update_priority';
    const OPERATION_ADD_TAGS = 'add_tags';
    const OPERATION_REMOVE_TAGS = 'remove_tags';
    const OPERATION_CLOSE = 'close';
    const OPERATION_DELETE = 'delete';
    const OPERATION_ESCALATE = 'escalate';
    const OPERATION_MERGE = 'merge';

    public function __construct($db, $logger = null)
    {
        $this->db = $db;
        $this->logger = $logger;
        $this->ticketManager = new SupportTicketManager($db, $logger);
    }

    /**
     * Export tickets based on filters
     *
     * @param array $filters Export filters
     * @param string $format Export format
     * @param int $userId User requesting export
     * @return array Export result
     */
    public function exportTickets($filters = [], $format = self::FORMAT_CSV, $userId = null)
    {
        try {
            // Validate user permissions
            if (!$this->canExportTickets($userId)) {
                return ['success' => false, 'message' => 'Permission denied'];
            }

            // Get tickets to export
            $tickets = $this->getTicketsForExport($filters, $userId);

            if (empty($tickets)) {
                return ['success' => false, 'message' => 'No tickets found matching the criteria'];
            }

            // Generate export data
            $exportData = $this->prepareExportData($tickets);

            // Generate file based on format
            $fileContent = $this->generateExportFile($exportData, $format);
            $filename = $this->generateExportFilename($format, $filters);

            // Log export
            $this->logger && $this->logger->info('Tickets exported', [
                'user_id' => $userId,
                'format' => $format,
                'ticket_count' => count($tickets),
                'filename' => $filename
            ]);

            return [
                'success' => true,
                'data' => $fileContent,
                'filename' => $filename,
                'format' => $format,
                'record_count' => count($tickets)
            ];

        } catch (\Exception $e) {
            $this->logger && $this->logger->error('Ticket export failed: ' . $e->getMessage());
            return ['success' => false, 'message' => 'Export failed: ' . $e->getMessage()];
        }
    }

    /**
     * Perform bulk operation on multiple tickets
     *
     * @param array $ticketIds Ticket IDs to operate on
     * @param string $operation Operation type
     * @param array $operationData Operation data
     * @param int $userId User performing operation
     * @return array Operation result
     */
    public function performBulkOperation($ticketIds, $operation, $operationData, $userId)
    {
        try {
            // Validate operation
            if (!$this->isValidOperation($operation)) {
                return ['success' => false, 'message' => 'Invalid operation'];
            }

            // Validate user permissions
            if (!$this->canPerformBulkOperation($userId, $operation)) {
                return ['success' => false, 'message' => 'Permission denied'];
            }

            // Validate ticket IDs
            $validTicketIds = $this->validateTicketIds($ticketIds, $userId);
            if (empty($validTicketIds)) {
                return ['success' => false, 'message' => 'No valid tickets found'];
            }

            // Perform operation
            $result = $this->executeBulkOperation($validTicketIds, $operation, $operationData, $userId);

            // Log bulk operation
            $this->logger && $this->logger->info('Bulk operation performed', [
                'user_id' => $userId,
                'operation' => $operation,
                'ticket_count' => count($validTicketIds),
                'success_count' => $result['success_count'],
                'failure_count' => $result['failure_count']
            ]);

            return $result;

        } catch (\Exception $e) {
            $this->logger && $this->logger->error('Bulk operation failed: ' . $e->getMessage());
            return ['success' => false, 'message' => 'Bulk operation failed: ' . $e->getMessage()];
        }
    }

    /**
     * Get tickets for export
     */
    private function getTicketsForExport($filters, $userId)
    {
        $whereConditions = [];
        $params = [];

        // Add date range filter
        if (!empty($filters['date_from'])) {
            $whereConditions[] = "st.created_at >= ?";
            $params[] = $filters['date_from'];
        }

        if (!empty($filters['date_to'])) {
            $whereConditions[] = "st.created_at <= ?";
            $params[] = $filters['date_to'];
        }

        // Add status filter
        if (!empty($filters['status'])) {
            $whereConditions[] = "st.status = ?";
            $params[] = $filters['status'];
        }

        // Add priority filter
        if (!empty($filters['priority'])) {
            $whereConditions[] = "st.priority = ?";
            $params[] = $filters['priority'];
        }

        // Add category filter
        if (!empty($filters['category_id'])) {
            $whereConditions[] = "st.category_id = ?";
            $params[] = $filters['category_id'];
        }

        // Add agent filter
        if (!empty($filters['assigned_agent_id'])) {
            $whereConditions[] = "st.assigned_agent_id = ?";
            $params[] = $filters['assigned_agent_id'];
        }

        // Add user filter (for non-admin users)
        if (!$this->isAdminOrSupervisor($userId)) {
            $whereConditions[] = "st.user_id = ?";
            $params[] = $userId;
        }

        $whereClause = !empty($whereConditions) ? "WHERE " . implode(" AND ", $whereConditions) : "";

        $stmt = $this->db->prepare("
            SELECT
                st.*,
                sc.name as category_name,
                u.name as user_name,
                u.email as user_email,
                COALESCE(ua.name, 'Unassigned') as agent_name,
                COALESCE(ua.email, '') as agent_email,
                COUNT(stm.id) as message_count,
                MAX(stm.created_at) as last_message_at
            FROM support_tickets st
            LEFT JOIN support_categories sc ON st.category_id = sc.id
            LEFT JOIN users u ON st.user_id = u.id
            LEFT JOIN users ua ON st.assigned_agent_id = ua.id
            LEFT JOIN support_ticket_messages stm ON st.id = stm.ticket_id
            {$whereClause}
            GROUP BY st.id, sc.name, u.name, u.email, ua.name, ua.email
            ORDER BY st.created_at DESC
        ");

        $stmt->execute($params);
        return $stmt->fetchAll();
    }

    /**
     * Prepare export data
     */
    private function prepareExportData($tickets)
    {
        $exportData = [];

        foreach ($tickets as $ticket) {
            $exportData[] = [
                'Ticket ID' => $ticket['id'],
                'Subject' => $ticket['subject'],
                'Description' => substr($ticket['description'], 0, 500) . (strlen($ticket['description']) > 500 ? '...' : ''),
                'Status' => $ticket['status'],
                'Priority' => $ticket['priority'],
                'Category' => $ticket['category_name'],
                'User Name' => $ticket['user_name'],
                'User Email' => $ticket['user_email'],
                'Agent Name' => $ticket['agent_name'],
                'Agent Email' => $ticket['agent_email'],
                'Created At' => $ticket['created_at'],
                'Updated At' => $ticket['updated_at'],
                'Resolved At' => $ticket['resolved_at'] ?: '',
                'First Response At' => $ticket['first_response_at'] ?: '',
                'Message Count' => $ticket['message_count'],
                'Last Message At' => $ticket['last_message_at'] ?: '',
                'Tags' => implode(', ', $this->getTicketTags($ticket['id']))
            ];
        }

        return $exportData;
    }

    /**
     * Generate export file
     */
    private function generateExportFile($data, $format)
    {
        switch ($format) {
            case self::FORMAT_CSV:
                return $this->generateCSV($data);
            case self::FORMAT_JSON:
                return $this->generateJSON($data);
            case self::FORMAT_EXCEL:
                return $this->generateExcel($data);
            case self::FORMAT_PDF:
                return $this->generatePDF($data);
            default:
                throw new \Exception('Unsupported export format');
        }
    }

    /**
     * Generate CSV export
     */
    private function generateCSV($data)
    {
        if (empty($data)) {
            return '';
        }

        $output = fopen('php://temp', 'r+');

        // Write headers
        fputcsv($output, array_keys($data[0]));

        // Write data
        foreach ($data as $row) {
            fputcsv($output, $row);
        }

        rewind($output);
        $csv = stream_get_contents($output);
        fclose($output);

        return $csv;
    }

    /**
     * Generate JSON export
     */
    private function generateJSON($data)
    {
        return json_encode($data, JSON_PRETTY_PRINT);
    }

    /**
     * Generate Excel export (simplified)
     */
    private function generateExcel($data)
    {
        // In a real implementation, this would use a library like PhpSpreadsheet
        // For now, return CSV as Excel-compatible format
        return $this->generateCSV($data);
    }

    /**
     * Generate PDF export (simplified)
     */
    private function generatePDF($data)
    {
        // In a real implementation, this would use a library like TCPDF or DomPDF
        // For now, return JSON as a placeholder
        return $this->generateJSON($data);
    }

    /**
     * Generate export filename
     */
    private function generateExportFilename($format, $filters)
    {
        $timestamp = date('Y-m-d_H-i-s');
        $dateRange = '';

        if (!empty($filters['date_from']) && !empty($filters['date_to'])) {
            $dateRange = '_' . $filters['date_from'] . '_to_' . $filters['date_to'];
        }

        return "support_tickets{$dateRange}_{$timestamp}.{$format}";
    }

    /**
     * Execute bulk operation
     */
    private function executeBulkOperation($ticketIds, $operation, $operationData, $userId)
    {
        $successCount = 0;
        $failureCount = 0;
        $results = [];

        foreach ($ticketIds as $ticketId) {
            try {
                $result = $this->executeSingleOperation($ticketId, $operation, $operationData, $userId);

                if ($result['success']) {
                    $successCount++;
                } else {
                    $failureCount++;
                    $results[] = [
                        'ticket_id' => $ticketId,
                        'success' => false,
                        'message' => $result['message']
                    ];
                }
            } catch (\Exception $e) {
                $failureCount++;
                $results[] = [
                    'ticket_id' => $ticketId,
                    'success' => false,
                    'message' => $e->getMessage()
                ];
            }
        }

        return [
            'success' => $successCount > 0,
            'success_count' => $successCount,
            'failure_count' => $failureCount,
            'total_count' => count($ticketIds),
            'results' => $results
        ];
    }

    /**
     * Execute single operation
     */
    private function executeSingleOperation($ticketId, $operation, $operationData, $userId)
    {
        switch ($operation) {
            case self::OPERATION_ASSIGN:
                return $this->assignTicket($ticketId, $operationData['agent_id'], $userId);

            case self::OPERATION_UPDATE_STATUS:
                return $this->updateTicketStatus($ticketId, $operationData['status'], $userId, $operationData['message'] ?? null);

            case self::OPERATION_UPDATE_PRIORITY:
                return $this->updateTicketPriority($ticketId, $operationData['priority'], $userId, $operationData['message'] ?? null);

            case self::OPERATION_ADD_TAGS:
                return $this->addTagsToTicket($ticketId, $operationData['tags'], $userId);

            case self::OPERATION_REMOVE_TAGS:
                return $this->removeTagsFromTicket($ticketId, $operationData['tags'], $userId);

            case self::OPERATION_CLOSE:
                return $this->closeTicket($ticketId, $userId, $operationData['message'] ?? null);

            case self::OPERATION_ESCALATE:
                $escalationManager = new SupportEscalationManager($this->db, $this->logger);
                return $escalationManager->escalateTicket($ticketId, $userId, $operationData);

            default:
                return ['success' => false, 'message' => 'Unsupported operation'];
        }
    }

    /**
     * Assign ticket to agent
     */
    private function assignTicket($ticketId, $agentId, $userId)
    {
        $assignmentEngine = new SupportAssignmentEngine($this->db, $this->logger);
        return $assignmentEngine->assignTicketToAgent($ticketId, $agentId, 'Bulk assignment by user ' . $userId);
    }

    /**
     * Update ticket status
     */
    private function updateTicketStatus($ticketId, $status, $userId, $message = null)
    {
        return $this->ticketManager->updateTicketStatus($ticketId, $status, $userId, $message ? ['message' => $message] : null);
    }

    /**
     * Update ticket priority
     */
    private function updateTicketPriority($ticketId, $priority, $userId, $message = null)
    {
        return $this->ticketManager->updateTicketPriority($ticketId, $priority, $userId, $message ?: 'Bulk priority update');
    }

    /**
     * Add tags to ticket
     */
    private function addTagsToTicket($ticketId, $tags, $userId)
    {
        try {
            foreach ($tags as $tagName) {
                // Get or create tag
                $tagId = $this->getOrCreateTag($tagName);

                // Add tag to ticket
                $stmt = $this->db->prepare("
                    INSERT INTO support_ticket_tag_relations (ticket_id, tag_id)
                    VALUES (?, ?)
                    ON CONFLICT (ticket_id, tag_id) DO NOTHING
                ");
                $stmt->execute([$ticketId, $tagId]);
            }

            return ['success' => true, 'message' => 'Tags added successfully'];
        } catch (\Exception $e) {
            return ['success' => false, 'message' => 'Failed to add tags'];
        }
    }

    /**
     * Remove tags from ticket
     */
    private function removeTagsFromTicket($ticketId, $tags, $userId)
    {
        try {
            $tagIds = [];
            foreach ($tags as $tagName) {
                $tagId = $this->getTagId($tagName);
                if ($tagId) {
                    $tagIds[] = $tagId;
                }
            }

            if (!empty($tagIds)) {
                $placeholders = str_repeat('?,', count($tagIds) - 1) . '?';
                $stmt = $this->db->prepare("
                    DELETE FROM support_ticket_tag_relations
                    WHERE ticket_id = ? AND tag_id IN ({$placeholders})
                ");

                $stmt->execute([$ticketId, ...$tagIds]);
            }

            return ['success' => true, 'message' => 'Tags removed successfully'];
        } catch (\Exception $e) {
            return ['success' => false, 'message' => 'Failed to remove tags'];
        }
    }

    /**
     * Close ticket
     */
    private function closeTicket($ticketId, $userId, $message = null)
    {
        return $this->ticketManager->updateTicketStatus($ticketId, 'closed', $userId, $message ? ['message' => $message] : null);
    }

    /**
     * Validate ticket IDs
     */
    private function validateTicketIds($ticketIds, $userId)
    {
        if (empty($ticketIds)) {
            return [];
        }

        $placeholders = str_repeat('?,', count($ticketIds) - 1) . '?';
        $params = $ticketIds;

        // Add user filter for non-admin users
        $userFilter = '';
        if (!$this->isAdminOrSupervisor($userId)) {
            $userFilter = "AND user_id = ?";
            $params[] = $userId;
        }

        $stmt = $this->db->prepare("
            SELECT id FROM support_tickets
            WHERE id IN ({$placeholders}) {$userFilter}
        ");

        $stmt->execute($params);
        $validTickets = $stmt->fetchAll(\PDO::FETCH_COLUMN);

        return $validTickets;
    }

    /**
     * Get ticket tags
     */
    private function getTicketTags($ticketId)
    {
        $stmt = $this->db->prepare("
            SELECT stt.name
            FROM support_ticket_tags stt
            JOIN support_ticket_tag_relations str ON stt.id = str.tag_id
            WHERE str.ticket_id = ?
            ORDER BY stt.name
        ");

        $stmt->execute([$ticketId]);
        return $stmt->fetchAll(\PDO::FETCH_COLUMN);
    }

    /**
     * Get or create tag
     */
    private function getOrCreateTag($tagName)
    {
        $tagId = $this->getTagId($tagName);

        if (!$tagId) {
            $stmt = $this->db->prepare("INSERT INTO support_ticket_tags (name) VALUES (?) RETURNING id");
            $stmt->execute([$tagName]);
            $tagId = $stmt->fetchColumn();
        }

        return $tagId;
    }

    /**
     * Get tag ID by name
     */
    private function getTagId($tagName)
    {
        $stmt = $this->db->prepare("SELECT id FROM support_ticket_tags WHERE name = ?");
        $stmt->execute([$tagName]);
        $tag = $stmt->fetch();

        return $tag ? $tag['id'] : null;
    }

    /**
     * Check if operation is valid
     */
    private function isValidOperation($operation)
    {
        $validOperations = [
            self::OPERATION_ASSIGN,
            self::OPERATION_UPDATE_STATUS,
            self::OPERATION_UPDATE_PRIORITY,
            self::OPERATION_ADD_TAGS,
            self::OPERATION_REMOVE_TAGS,
            self::OPERATION_CLOSE,
            self::OPERATION_ESCALATE
        ];

        return in_array($operation, $validOperations);
    }

    /**
     * Check if user can export tickets
     */
    private function canExportTickets($userId)
    {
        // Allow all authenticated users to export their own tickets
        // Admin/supervisor can export all tickets
        return $userId !== null;
    }

    /**
     * Check if user can perform bulk operation
     */
    private function canPerformBulkOperation($userId, $operation)
    {
        // Basic permission check - in a real implementation, this would be more sophisticated
        return $this->isAdminOrSupervisor($userId);
    }

    /**
     * Check if user is admin or supervisor
     */
    private function isAdminOrSupervisor($userId)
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
     * Get bulk operation statistics
     */
    public function getBulkOperationStats($dateFrom, $dateTo)
    {
        try {
            $stats = [];

            // Overall bulk operations
            $stmt = $this->db->prepare("
                SELECT
                    COUNT(*) as total_operations,
                    COUNT(DISTINCT user_id) as active_users,
                    AVG(ticket_count) as avg_tickets_per_operation
                FROM bulk_operation_logs
                WHERE created_at BETWEEN ? AND ?
            ");

            $stmt->execute([$dateFrom, $dateTo]);
            $stats['overall'] = $stmt->fetch();

            // Operations by type
            $stmt = $this->db->prepare("
                SELECT
                    operation_type,
                    COUNT(*) as operation_count,
                    SUM(ticket_count) as total_tickets_affected
                FROM bulk_operation_logs
                WHERE created_at BETWEEN ? AND ?
                GROUP BY operation_type
                ORDER BY operation_count DESC
            ");

            $stmt->execute([$dateFrom, $dateTo]);
            $stats['by_operation_type'] = $stmt->fetchAll();

            // Most active users
            $stmt = $this->db->prepare("
                SELECT
                    u.name as user_name,
                    COUNT(*) as operation_count,
                    SUM(bol.ticket_count) as total_tickets_affected
                FROM bulk_operation_logs bol
                JOIN users u ON bol.user_id = u.id
                WHERE bol.created_at BETWEEN ? AND ?
                GROUP BY bol.user_id, u.name
                ORDER BY operation_count DESC
                LIMIT 10
            ");

            $stmt->execute([$dateFrom, $dateTo]);
            $stats['most_active_users'] = $stmt->fetchAll();

            return [
                'success' => true,
                'period' => ['from' => $dateFrom, 'to' => $dateTo],
                'stats' => $stats
            ];

        } catch (\Exception $e) {
            $this->logger && $this->logger->error('Bulk operation stats failed: ' . $e->getMessage());
            return ['success' => false, 'message' => 'Failed to get bulk operation statistics'];
        }
    }

    /**
     * Log bulk operation
     */
    private function logBulkOperation($userId, $operation, $ticketCount, $successCount, $failureCount)
    {
        try {
            $stmt = $this->db->prepare("
                INSERT INTO bulk_operation_logs (
                    user_id, operation_type, ticket_count, success_count, failure_count, created_at
                ) VALUES (?, ?, ?, ?, ?, NOW())
            ");

            $stmt->execute([$userId, $operation, $ticketCount, $successCount, $failureCount]);
        } catch (\Exception $e) {
            // Log failure but don't throw exception
            $this->logger && $this->logger->error('Bulk operation logging failed: ' . $e->getMessage());
        }
    }

    /**
     * Get supported export formats
     */
    public function getSupportedFormats()
    {
        return [
            self::FORMAT_CSV => 'CSV',
            self::FORMAT_EXCEL => 'Excel',
            self::FORMAT_JSON => 'JSON',
            self::FORMAT_PDF => 'PDF'
        ];
    }

    /**
     * Get supported bulk operations
     */
    public function getSupportedOperations()
    {
        return [
            self::OPERATION_ASSIGN => 'Assign to Agent',
            self::OPERATION_UPDATE_STATUS => 'Update Status',
            self::OPERATION_UPDATE_PRIORITY => 'Update Priority',
            self::OPERATION_ADD_TAGS => 'Add Tags',
            self::OPERATION_REMOVE_TAGS => 'Remove Tags',
            self::OPERATION_CLOSE => 'Close Tickets',
            self::OPERATION_ESCALATE => 'Escalate Tickets'
        ];
    }
}
