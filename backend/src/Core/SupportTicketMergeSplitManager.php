<?php

namespace TPT\Core;

/**
 * Support Ticket Merge and Split Manager
 * Handles merging and splitting of support tickets
 */
class SupportTicketMergeSplitManager
{
    private $db;
    private $logger;
    private $ticketManager;

    // Merge types
    const MERGE_TYPE_DUPLICATE = 'duplicate';
    const MERGE_TYPE_RELATED = 'related';
    const MERGE_TYPE_FOLLOW_UP = 'follow_up';
    const MERGE_TYPE_CONSOLIDATION = 'consolidation';

    // Split types
    const SPLIT_TYPE_SEPARATE_ISSUES = 'separate_issues';
    const SPLIT_TYPE_DIFFERENT_TOPICS = 'different_topics';
    const SPLIT_TYPE_DIFFERENT_USERS = 'different_users';
    const SPLIT_TYPE_ESCALATION = 'escalation';

    // Merge status
    const MERGE_STATUS_PENDING = 'pending';
    const MERGE_STATUS_COMPLETED = 'completed';
    const MERGE_STATUS_CANCELLED = 'cancelled';
    const MERGE_STATUS_FAILED = 'failed';

    // Split status
    const SPLIT_STATUS_PENDING = 'pending';
    const SPLIT_STATUS_COMPLETED = 'completed';
    const SPLIT_STATUS_CANCELLED = 'cancelled';
    const SPLIT_STATUS_FAILED = 'failed';

    public function __construct($db, $logger = null)
    {
        $this->db = $db;
        $this->logger = $logger;
        $this->ticketManager = new SupportTicketManager($db, $logger);
    }

    /**
     * Initiate ticket merge
     *
     * @param int $primaryTicketId Primary ticket ID (target)
     * @param array $secondaryTicketIds Array of secondary ticket IDs to merge
     * @param string $mergeType Type of merge
     * @param string $reason Reason for merge
     * @param int $userId User initiating the merge
     * @return array Result of merge initiation
     */
    public function initiateMerge($primaryTicketId, $secondaryTicketIds, $mergeType, $reason, $userId)
    {
        try {
            // Validate tickets
            $validationResult = $this->validateTicketsForMerge($primaryTicketId, $secondaryTicketIds);
            if (!$validationResult['valid']) {
                return ['success' => false, 'message' => $validationResult['message']];
            }

            $this->db->beginTransaction();

            // Create merge request
            $stmt = $this->db->prepare("
                INSERT INTO support_ticket_merges (
                    primary_ticket_id, merge_type, reason, status,
                    initiated_by, initiated_at, created_at
                ) VALUES (?, ?, ?, ?, ?, NOW(), NOW())
                RETURNING id
            ");

            $stmt->execute([
                $primaryTicketId,
                $mergeType,
                $reason,
                self::MERGE_STATUS_PENDING,
                $userId
            ]);

            $mergeId = $stmt->fetchColumn();

            // Add secondary tickets to merge
            foreach ($secondaryTicketIds as $secondaryId) {
                $stmt = $this->db->prepare("
                    INSERT INTO support_merge_secondary_tickets (
                        merge_id, ticket_id, created_at
                    ) VALUES (?, ?, NOW())
                ");

                $stmt->execute([$mergeId, $secondaryId]);
            }

            // Create notifications for affected users
            $this->notifyTicketMerge($mergeId, $userId);

            $this->db->commit();

            // Log merge initiation
            $this->logger && $this->logger->info('Ticket merge initiated', [
                'merge_id' => $mergeId,
                'primary_ticket' => $primaryTicketId,
                'secondary_tickets' => $secondaryTicketIds,
                'merge_type' => $mergeType,
                'user_id' => $userId
            ]);

            return [
                'success' => true,
                'message' => 'Ticket merge initiated successfully',
                'merge_id' => $mergeId
            ];

        } catch (\Exception $e) {
            $this->db->rollBack();
            $this->logger && $this->logger->error('Merge initiation failed: ' . $e->getMessage());
            return ['success' => false, 'message' => 'Failed to initiate ticket merge'];
        }
    }

    /**
     * Execute ticket merge
     *
     * @param int $mergeId Merge request ID
     * @param int $userId User executing the merge
     * @return array Result of merge execution
     */
    public function executeMerge($mergeId, $userId)
    {
        try {
            // Get merge details
            $stmt = $this->db->prepare("
                SELECT * FROM support_ticket_merges WHERE id = ?
            ");

            $stmt->execute([$mergeId]);
            $merge = $stmt->fetch();

            if (!$merge) {
                return ['success' => false, 'message' => 'Merge request not found'];
            }

            if ($merge['status'] !== self::MERGE_STATUS_PENDING) {
                return ['success' => false, 'message' => 'Merge request is not in pending status'];
            }

            // Get secondary tickets
            $stmt = $this->db->prepare("
                SELECT ticket_id FROM support_merge_secondary_tickets
                WHERE merge_id = ?
            ");

            $stmt->execute([$mergeId]);
            $secondaryTickets = array_column($stmt->fetchAll(), 'ticket_id');

            $this->db->beginTransaction();

            // Merge ticket data
            $this->mergeTicketData($merge['primary_ticket_id'], $secondaryTickets, $merge, $userId);

            // Update merge status
            $stmt = $this->db->prepare("
                UPDATE support_ticket_merges
                SET status = ?, executed_by = ?, executed_at = NOW(), updated_at = NOW()
                WHERE id = ?
            ");

            $stmt->execute([self::MERGE_STATUS_COMPLETED, $userId, $mergeId]);

            // Close secondary tickets
            foreach ($secondaryTickets as $ticketId) {
                $this->closeMergedTicket($ticketId, $merge['primary_ticket_id'], $userId);
            }

            $this->db->commit();

            // Log merge execution
            $this->logger && $this->logger->info('Ticket merge executed', [
                'merge_id' => $mergeId,
                'primary_ticket' => $merge['primary_ticket_id'],
                'secondary_tickets' => $secondaryTickets,
                'user_id' => $userId
            ]);

            return [
                'success' => true,
                'message' => 'Ticket merge completed successfully',
                'primary_ticket_id' => $merge['primary_ticket_id'],
                'merged_tickets' => $secondaryTickets
            ];

        } catch (\Exception $e) {
            $this->db->rollBack();
            $this->logger && $this->logger->error('Merge execution failed: ' . $e->getMessage());
            return ['success' => false, 'message' => 'Failed to execute ticket merge'];
        }
    }

    /**
     * Cancel ticket merge
     *
     * @param int $mergeId Merge request ID
     * @param string $reason Reason for cancellation
     * @param int $userId User cancelling the merge
     * @return array Result of cancellation
     */
    public function cancelMerge($mergeId, $reason, $userId)
    {
        try {
            $this->db->beginTransaction();

            // Update merge status
            $stmt = $this->db->prepare("
                UPDATE support_ticket_merges
                SET status = ?, cancellation_reason = ?, cancelled_by = ?,
                    cancelled_at = NOW(), updated_at = NOW()
                WHERE id = ?
            ");

            $stmt->execute([self::MERGE_STATUS_CANCELLED, $reason, $userId, $mergeId]);

            $this->db->commit();

            return [
                'success' => true,
                'message' => 'Ticket merge cancelled successfully'
            ];

        } catch (\Exception $e) {
            $this->db->rollBack();
            $this->logger && $this->logger->error('Merge cancellation failed: ' . $e->getMessage());
            return ['success' => false, 'message' => 'Failed to cancel ticket merge'];
        }
    }

    /**
     * Initiate ticket split
     *
     * @param int $originalTicketId Original ticket ID to split
     * @param array $splitData Array of new ticket data
     * @param string $splitType Type of split
     * @param string $reason Reason for split
     * @param int $userId User initiating the split
     * @return array Result of split initiation
     */
    public function initiateSplit($originalTicketId, $splitData, $splitType, $reason, $userId)
    {
        try {
            // Validate split data
            $validationResult = $this->validateSplitData($originalTicketId, $splitData);
            if (!$validationResult['valid']) {
                return ['success' => false, 'message' => $validationResult['message']];
            }

            $this->db->beginTransaction();

            // Create split request
            $stmt = $this->db->prepare("
                INSERT INTO support_ticket_splits (
                    original_ticket_id, split_type, reason, status,
                    initiated_by, initiated_at, created_at
                ) VALUES (?, ?, ?, ?, ?, NOW(), NOW())
                RETURNING id
            ");

            $stmt->execute([
                $originalTicketId,
                $splitType,
                $reason,
                self::SPLIT_STATUS_PENDING,
                $userId
            ]);

            $splitId = $stmt->fetchColumn();

            // Add split ticket data
            foreach ($splitData as $index => $ticketData) {
                $stmt = $this->db->prepare("
                    INSERT INTO support_split_ticket_data (
                        split_id, ticket_index, subject, description,
                        priority, category_id, created_at
                    ) VALUES (?, ?, ?, ?, ?, ?, NOW())
                ");

                $stmt->execute([
                    $splitId,
                    $index,
                    $ticketData['subject'],
                    $ticketData['description'],
                    $ticketData['priority'] ?? 'normal',
                    $ticketData['category_id'] ?? null
                ]);
            }

            $this->db->commit();

            return [
                'success' => true,
                'message' => 'Ticket split initiated successfully',
                'split_id' => $splitId
            ];

        } catch (\Exception $e) {
            $this->db->rollBack();
            $this->logger && $this->logger->error('Split initiation failed: ' . $e->getMessage());
            return ['success' => false, 'message' => 'Failed to initiate ticket split'];
        }
    }

    /**
     * Execute ticket split
     *
     * @param int $splitId Split request ID
     * @param int $userId User executing the split
     * @return array Result of split execution
     */
    public function executeSplit($splitId, $userId)
    {
        try {
            // Get split details
            $stmt = $this->db->prepare("
                SELECT * FROM support_ticket_splits WHERE id = ?
            ");

            $stmt->execute([$splitId]);
            $split = $stmt->fetch();

            if (!$split) {
                return ['success' => false, 'message' => 'Split request not found'];
            }

            if ($split['status'] !== self::SPLIT_STATUS_PENDING) {
                return ['success' => false, 'message' => 'Split request is not in pending status'];
            }

            // Get split ticket data
            $stmt = $this->db->prepare("
                SELECT * FROM support_split_ticket_data
                WHERE split_id = ? ORDER BY ticket_index
            ");

            $stmt->execute([$splitId]);
            $splitTickets = $stmt->fetchAll();

            $this->db->beginTransaction();

            $newTicketIds = [];

            // Create new tickets
            foreach ($splitTickets as $ticketData) {
                $newTicketId = $this->createSplitTicket($split['original_ticket_id'], $ticketData, $userId);
                $newTicketIds[] = $newTicketId;
            }

            // Update original ticket
            $this->updateOriginalTicketAfterSplit($split['original_ticket_id'], $newTicketIds, $userId);

            // Update split status
            $stmt = $this->db->prepare("
                UPDATE support_ticket_splits
                SET status = ?, executed_by = ?, executed_at = NOW(), updated_at = NOW()
                WHERE id = ?
            ");

            $stmt->execute([self::SPLIT_STATUS_COMPLETED, $userId, $splitId]);

            $this->db->commit();

            // Log split execution
            $this->logger && $this->logger->info('Ticket split executed', [
                'split_id' => $splitId,
                'original_ticket' => $split['original_ticket_id'],
                'new_tickets' => $newTicketIds,
                'user_id' => $userId
            ]);

            return [
                'success' => true,
                'message' => 'Ticket split completed successfully',
                'original_ticket_id' => $split['original_ticket_id'],
                'new_ticket_ids' => $newTicketIds
            ];

        } catch (\Exception $e) {
            $this->db->rollBack();
            $this->logger && $this->logger->error('Split execution failed: ' . $e->getMessage());
            return ['success' => false, 'message' => 'Failed to execute ticket split'];
        }
    }

    /**
     * Get merge/split history for a ticket
     *
     * @param int $ticketId Ticket ID
     * @return array Merge/split history
     */
    public function getTicketHistory($ticketId)
    {
        try {
            $history = [];

            // Get merge history where ticket was primary
            $stmt = $this->db->prepare("
                SELECT
                    stm.*,
                    u.name as initiated_by_name,
                    GROUP_CONCAT(smst.ticket_id) as merged_tickets
                FROM support_ticket_merges stm
                JOIN users u ON stm.initiated_by = u.id
                LEFT JOIN support_merge_secondary_tickets smst ON stm.id = smst.merge_id
                WHERE stm.primary_ticket_id = ?
                GROUP BY stm.id
                ORDER BY stm.created_at DESC
            ");

            $stmt->execute([$ticketId]);
            $merges = $stmt->fetchAll();

            foreach ($merges as $merge) {
                $history[] = [
                    'type' => 'merge_primary',
                    'id' => $merge['id'],
                    'action' => 'Merged tickets into this ticket',
                    'related_tickets' => explode(',', $merge['merged_tickets']),
                    'reason' => $merge['reason'],
                    'status' => $merge['status'],
                    'initiated_by' => $merge['initiated_by_name'],
                    'timestamp' => $merge['initiated_at']
                ];
            }

            // Get merge history where ticket was secondary
            $stmt = $this->db->prepare("
                SELECT
                    stm.*,
                    u.name as initiated_by_name,
                    st.subject as primary_ticket_subject
                FROM support_ticket_merges stm
                JOIN users u ON stm.initiated_by = u.id
                JOIN support_tickets st ON stm.primary_ticket_id = st.id
                JOIN support_merge_secondary_tickets smst ON stm.id = smst.merge_id
                WHERE smst.ticket_id = ?
                ORDER BY stm.created_at DESC
            ");

            $stmt->execute([$ticketId]);
            $secondaryMerges = $stmt->fetchAll();

            foreach ($secondaryMerges as $merge) {
                $history[] = [
                    'type' => 'merge_secondary',
                    'id' => $merge['id'],
                    'action' => 'This ticket was merged into another ticket',
                    'primary_ticket' => $merge['primary_ticket_id'],
                    'primary_subject' => $merge['primary_ticket_subject'],
                    'reason' => $merge['reason'],
                    'status' => $merge['status'],
                    'initiated_by' => $merge['initiated_by_name'],
                    'timestamp' => $merge['initiated_at']
                ];
            }

            // Get split history
            $stmt = $this->db->prepare("
                SELECT
                    sts.*,
                    u.name as initiated_by_name,
                    COUNT(sttd.id) as split_into_count
                FROM support_ticket_splits sts
                JOIN users u ON sts.initiated_by = u.id
                LEFT JOIN support_split_ticket_data sttd ON sts.id = sttd.split_id
                WHERE sts.original_ticket_id = ?
                GROUP BY sts.id
                ORDER BY sts.created_at DESC
            ");

            $stmt->execute([$ticketId]);
            $splits = $stmt->fetchAll();

            foreach ($splits as $split) {
                $history[] = [
                    'type' => 'split',
                    'id' => $split['id'],
                    'action' => 'This ticket was split into ' . $split['split_into_count'] . ' tickets',
                    'reason' => $split['reason'],
                    'status' => $split['status'],
                    'initiated_by' => $split['initiated_by_name'],
                    'timestamp' => $split['initiated_at']
                ];
            }

            // Sort history by timestamp
            usort($history, function($a, $b) {
                return strtotime($b['timestamp']) - strtotime($a['timestamp']);
            });

            return [
                'success' => true,
                'history' => $history,
                'total_events' => count($history)
            ];

        } catch (\Exception $e) {
            $this->logger && $this->logger->error('Get ticket history failed: ' . $e->getMessage());
            return ['success' => false, 'message' => 'Failed to get ticket history'];
        }
    }

    /**
     * Get pending merge/split requests
     *
     * @param int $userId User ID (optional, for filtering by permissions)
     * @return array Pending requests
     */
    public function getPendingRequests($userId = null)
    {
        try {
            $requests = [];

            // Get pending merges
            $stmt = $this->db->prepare("
                SELECT
                    stm.*,
                    u.name as initiated_by_name,
                    st.subject as primary_subject,
                    COUNT(smst.ticket_id) as secondary_count
                FROM support_ticket_merges stm
                JOIN users u ON stm.initiated_by = u.id
                JOIN support_tickets st ON stm.primary_ticket_id = st.id
                LEFT JOIN support_merge_secondary_tickets smst ON stm.id = smst.merge_id
                WHERE stm.status = ?
                GROUP BY stm.id
                ORDER BY stm.created_at DESC
            ");

            $stmt->execute([self::MERGE_STATUS_PENDING]);
            $pendingMerges = $stmt->fetchAll();

            foreach ($pendingMerges as $merge) {
                $requests[] = [
                    'type' => 'merge',
                    'id' => $merge['id'],
                    'action' => 'Merge ' . $merge['secondary_count'] . ' tickets into "' . $merge['primary_subject'] . '"',
                    'reason' => $merge['reason'],
                    'initiated_by' => $merge['initiated_by_name'],
                    'timestamp' => $merge['initiated_at'],
                    'primary_ticket_id' => $merge['primary_ticket_id']
                ];
            }

            // Get pending splits
            $stmt = $this->db->prepare("
                SELECT
                    sts.*,
                    u.name as initiated_by_name,
                    st.subject as original_subject,
                    COUNT(sttd.id) as split_count
                FROM support_ticket_splits sts
                JOIN users u ON sts.initiated_by = u.id
                JOIN support_tickets st ON sts.original_ticket_id = st.id
                LEFT JOIN support_split_ticket_data sttd ON sts.id = sttd.split_id
                WHERE sts.status = ?
                GROUP BY sts.id
                ORDER BY sts.created_at DESC
            ");

            $stmt->execute([self::SPLIT_STATUS_PENDING]);
            $pendingSplits = $stmt->fetchAll();

            foreach ($pendingSplits as $split) {
                $requests[] = [
                    'type' => 'split',
                    'id' => $split['id'],
                    'action' => 'Split "' . $split['original_subject'] . '" into ' . $split['split_count'] . ' tickets',
                    'reason' => $split['reason'],
                    'initiated_by' => $split['initiated_by_name'],
                    'timestamp' => $split['initiated_at'],
                    'original_ticket_id' => $split['original_ticket_id']
                ];
            }

            // Sort by timestamp
            usort($requests, function($a, $b) {
                return strtotime($b['timestamp']) - strtotime($a['timestamp']);
            });

            return [
                'success' => true,
                'requests' => $requests,
                'total_pending' => count($requests)
            ];

        } catch (\Exception $e) {
            $this->logger && $this->logger->error('Get pending requests failed: ' . $e->getMessage());
            return ['success' => false, 'message' => 'Failed to get pending requests'];
        }
    }

    // Private helper methods

    private function validateTicketsForMerge($primaryId, $secondaryIds)
    {
        // Check if primary ticket exists and is not closed
        $stmt = $this->db->prepare("
            SELECT status FROM support_tickets WHERE id = ?
        ");

        $stmt->execute([$primaryId]);
        $primaryTicket = $stmt->fetch();

        if (!$primaryTicket) {
            return ['valid' => false, 'message' => 'Primary ticket not found'];
        }

        if (in_array($primaryTicket['status'], ['closed', 'resolved'])) {
            return ['valid' => false, 'message' => 'Cannot merge into a closed or resolved ticket'];
        }

        // Check secondary tickets
        foreach ($secondaryIds as $secondaryId) {
            if ($secondaryId == $primaryId) {
                return ['valid' => false, 'message' => 'Cannot merge ticket into itself'];
            }

            $stmt->execute([$secondaryId]);
            $secondaryTicket = $stmt->fetch();

            if (!$secondaryTicket) {
                return ['valid' => false, 'message' => 'Secondary ticket not found: ' . $secondaryId];
            }

            if (in_array($secondaryTicket['status'], ['closed', 'resolved'])) {
                return ['valid' => false, 'message' => 'Cannot merge closed or resolved tickets'];
            }
        }

        return ['valid' => true];
    }

    private function validateSplitData($originalTicketId, $splitData)
    {
        if (empty($splitData) || count($splitData) < 2) {
            return ['valid' => false, 'message' => 'At least 2 tickets must be created from split'];
        }

        // Check if original ticket exists
        $stmt = $this->db->prepare("
            SELECT status FROM support_tickets WHERE id = ?
        ");

        $stmt->execute([$originalTicketId]);
        $originalTicket = $stmt->fetch();

        if (!$originalTicket) {
            return ['valid' => false, 'message' => 'Original ticket not found'];
        }

        if (in_array($originalTicket['status'], ['closed', 'resolved'])) {
            return ['valid' => false, 'message' => 'Cannot split a closed or resolved ticket'];
        }

        // Validate split data
        foreach ($splitData as $ticketData) {
            if (empty($ticketData['subject'])) {
                return ['valid' => false, 'message' => 'All split tickets must have a subject'];
            }
        }

        return ['valid' => true];
    }

    private function mergeTicketData($primaryId, $secondaryIds, $merge, $userId)
    {
        // Merge messages
        foreach ($secondaryIds as $secondaryId) {
            $stmt = $this->db->prepare("
                UPDATE support_ticket_messages
                SET ticket_id = ?, updated_at = NOW()
                WHERE ticket_id = ?
            ");

            $stmt->execute([$primaryId, $secondaryId]);
        }

        // Merge attachments
        foreach ($secondaryIds as $secondaryId) {
            $stmt = $this->db->prepare("
                UPDATE support_ticket_attachments
                SET ticket_id = ?, updated_at = NOW()
                WHERE ticket_id = ?
            ");

            $stmt->execute([$primaryId, $secondaryId]);
        }

        // Merge tags
        foreach ($secondaryIds as $secondaryId) {
            $stmt = $this->db->prepare("
                INSERT IGNORE INTO support_ticket_tags (ticket_id, tag_id, added_by, added_at)
                SELECT ?, tag_id, ?, NOW()
                FROM support_ticket_tags
                WHERE ticket_id = ?
            ");

            $stmt->execute([$primaryId, $userId, $secondaryId]);
        }

        // Add merge note to primary ticket
        $mergeNote = "This ticket was created by merging the following tickets: " . implode(', ', $secondaryIds) . "\n\nReason: " . $merge['reason'];
        $this->ticketManager->addMessage($primaryId, $mergeNote, $userId, true);
    }

    private function closeMergedTicket($ticketId, $primaryId, $userId)
    {
        // Update ticket status
        $stmt = $this->db->prepare("
            UPDATE support_tickets
            SET status = 'closed', merged_into = ?, updated_at = NOW()
            WHERE id = ?
        ");

        $stmt->execute([$primaryId, $ticketId]);

        // Add closure message
        $closureMessage = "This ticket has been merged into ticket #{$primaryId}";
        $this->ticketManager->addMessage($ticketId, $closureMessage, $userId, true);
    }

    private function createSplitTicket($originalId, $ticketData, $userId)
    {
        // Get original ticket data
        $stmt = $this->db->prepare("
            SELECT user_id, category_id, priority FROM support_tickets WHERE id = ?
        ");

        $stmt->execute([$originalId]);
        $originalData = $stmt->fetch();

        // Create new ticket
        $stmt = $this->db->prepare("
            INSERT INTO support_tickets (
                user_id, subject, description, status, priority, category_id,
                created_at, updated_at
            ) VALUES (?, ?, ?, 'open', ?, ?, NOW(), NOW())
            RETURNING id
        ");

        $stmt->execute([
            $originalData['user_id'],
            $ticketData['subject'],
            $ticketData['description'],
            $ticketData['priority'] ?? $originalData['priority'],
            $ticketData['category_id'] ?? $originalData['category_id']
        ]);

        $newTicketId = $stmt->fetchColumn();

        // Add split reference
        $stmt = $this->db->prepare("
            UPDATE support_tickets
            SET split_from = ?, updated_at = NOW()
            WHERE id = ?
        ");

        $stmt->execute([$originalId, $newTicketId]);

        return $newTicketId;
    }

    private function updateOriginalTicketAfterSplit($originalId, $newTicketIds, $userId)
    {
        // Update original ticket
        $stmt = $this->db->prepare("
            UPDATE support_tickets
            SET status = 'closed', updated_at = NOW()
            WHERE id = ?
        ");

        $stmt->execute([$originalId]);

        // Add split message
        $splitMessage = "This ticket has been split into the following tickets: " . implode(', ', $newTicketIds);
        $this->ticketManager->addMessage($originalId, $splitMessage, $userId, true);
    }

    private function notifyTicketMerge($mergeId, $userId)
    {
        // Get affected tickets and users
        $stmt = $this->db->prepare("
            SELECT DISTINCT st.user_id
            FROM support_ticket_merges stm
            JOIN support_merge_secondary_tickets smst ON stm.id = smst.merge_id
            JOIN support_tickets st ON smst.ticket_id = st.id
            WHERE stm.id = ? AND st.user_id != ?
        ");

        $stmt->execute([$mergeId, $userId]);
        $affectedUsers = array_column($stmt->fetchAll(), 'user_id');

        // Create notifications
        foreach ($affectedUsers as $affectedUserId) {
            $this->createNotification(
                $affectedUserId,
                $userId,
                'ticket_merge',
                null,
                'Your ticket has been scheduled for merge'
            );
        }
    }

    private function createNotification($recipientId, $senderId, $type, $ticketId, $message)
    {
        $stmt = $this->db->prepare("
            INSERT INTO support_notifications (
                recipient_id, sender_id, type, ticket_id, message, created_at
            ) VALUES (?, ?, ?, ?, ?, NOW())
        ");

        $stmt->execute([$recipientId, $senderId, $type, $ticketId, $message]);
    }

    /**
     * Get supported merge types
     */
    public function getSupportedMergeTypes()
    {
        return [
            self::MERGE_TYPE_DUPLICATE => 'Duplicate Tickets',
            self::MERGE_TYPE_RELATED => 'Related Issues',
            self::MERGE_TYPE_FOLLOW_UP => 'Follow-up Issues',
            self::MERGE_TYPE_CONSOLIDATION => 'Consolidation'
        ];
    }

    /**
     * Get supported split types
     */
    public function getSupportedSplitTypes()
    {
        return [
            self::SPLIT_TYPE_SEPARATE_ISSUES => 'Separate Issues',
            self::SPLIT_TYPE_DIFFERENT_TOPICS => 'Different Topics',
            self::SPLIT_TYPE_DIFFERENT_USERS => 'Different Users',
            self::SPLIT_TYPE_ESCALATION => 'Escalation Required'
        ];
    }
}
