<?php

namespace TPT\Core;

/**
 * Support Team Collaboration Manager
 * Handles team collaboration features like internal notes, mentions, and team workflows
 */
class SupportTeamCollaborationManager
{
    private $db;
    private $logger;

    // Collaboration types
    const TYPE_INTERNAL_NOTE = 'internal_note';
    const TYPE_MENTION = 'mention';
    const TYPE_TEAM_MESSAGE = 'team_message';
    const TYPE_STATUS_UPDATE = 'status_update';
    const TYPE_ASSIGNMENT_CHANGE = 'assignment_change';
    const TYPE_ESCALATION = 'escalation';
    const TYPE_FEEDBACK_REQUEST = 'feedback_request';

    // Visibility levels
    const VISIBILITY_PRIVATE = 'private';
    const VISIBILITY_TEAM = 'team';
    const VISIBILITY_DEPARTMENT = 'department';
    const VISIBILITY_PUBLIC = 'public';

    // Mention types
    const MENTION_USER = 'user';
    const MENTION_ROLE = 'role';
    const MENTION_TEAM = 'team';
    const MENTION_ALL = 'all';

    // Notification types
    const NOTIFICATION_MENTION = 'mention';
    const NOTIFICATION_ASSIGNMENT = 'assignment';
    const NOTIFICATION_ESCALATION = 'escalation';
    const NOTIFICATION_FEEDBACK = 'feedback';
    const NOTIFICATION_STATUS_CHANGE = 'status_change';

    public function __construct($db, $logger = null)
    {
        $this->db = $db;
        $this->logger = $logger;
    }

    /**
     * Add internal note to a ticket
     *
     * @param int $ticketId Ticket ID
     * @param string $note Note content
     * @param int $userId User adding the note
     * @param string $visibility Visibility level
     * @param array $mentions Array of user mentions
     * @return array Result of adding note
     */
    public function addInternalNote($ticketId, $note, $userId, $visibility = self::VISIBILITY_TEAM, $mentions = [])
    {
        try {
            $this->db->beginTransaction();

            // Add the internal note
            $stmt = $this->db->prepare("
                INSERT INTO support_internal_notes (
                    ticket_id, user_id, note, visibility, created_at
                ) VALUES (?, ?, ?, ?, NOW())
                RETURNING id
            ");

            $stmt->execute([$ticketId, $userId, $note, $visibility]);
            $noteId = $stmt->fetchColumn();

            // Process mentions
            if (!empty($mentions)) {
                $this->processMentions($ticketId, $noteId, $mentions, $userId);
            }

            // Log activity
            $auditLogger = new SupportAuditLogger($this->db, $this->logger);
            $auditLogger->logTicketUpdate(
                $ticketId,
                null,
                ['internal_note' => $noteId],
                $userId,
                "Internal note added: " . substr($note, 0, 50) . "..."
            );

            $this->db->commit();

            return [
                'success' => true,
                'message' => 'Internal note added successfully',
                'note_id' => $noteId
            ];

        } catch (\Exception $e) {
            $this->db->rollBack();
            $this->logger && $this->logger->error('Add internal note failed: ' . $e->getMessage());
            return ['success' => false, 'message' => 'Failed to add internal note'];
        }
    }

    /**
     * Get internal notes for a ticket
     *
     * @param int $ticketId Ticket ID
     * @param int $userId User requesting notes
     * @param string $minVisibility Minimum visibility level
     * @return array Internal notes
     */
    public function getInternalNotes($ticketId, $userId, $minVisibility = self::VISIBILITY_TEAM)
    {
        try {
            // Get user's role to determine visibility permissions
            $userRole = $this->getUserSupportRole($userId);
            $visibilityLevels = $this->getAllowedVisibilityLevels($userRole);

            $stmt = $this->db->prepare("
                SELECT
                    sin.*,
                    u.name as user_name,
                    u.email as user_email,
                    GROUP_CONCAT(
                        CONCAT(mu.name, ' (', sm.mention_type, ')')
                        SEPARATOR ', '
                    ) as mentions
                FROM support_internal_notes sin
                JOIN users u ON sin.user_id = u.id
                LEFT JOIN support_mentions sm ON sin.id = sm.note_id
                LEFT JOIN users mu ON sm.mentioned_user_id = mu.id
                WHERE sin.ticket_id = ? AND sin.visibility IN (" . str_repeat('?,', count($visibilityLevels) - 1) . "?)
                GROUP BY sin.id
                ORDER BY sin.created_at DESC
            ");

            $params = array_merge([$ticketId], $visibilityLevels);
            $stmt->execute($params);
            $notes = $stmt->fetchAll();

            // Decode mentions
            foreach ($notes as &$note) {
                if ($note['mentions']) {
                    $note['mentions_list'] = explode(', ', $note['mentions']);
                } else {
                    $note['mentions_list'] = [];
                }
                unset($note['mentions']);
            }

            return [
                'success' => true,
                'notes' => $notes,
                'total_notes' => count($notes)
            ];

        } catch (\Exception $e) {
            $this->logger && $this->logger->error('Get internal notes failed: ' . $e->getMessage());
            return ['success' => false, 'message' => 'Failed to get internal notes'];
        }
    }

    /**
     * Create team message
     *
     * @param string $message Message content
     * @param int $senderId Sender user ID
     * @param string $messageType Message type
     * @param array $recipients Array of recipient user IDs
     * @param int $ticketId Optional associated ticket ID
     * @return array Result of creating message
     */
    public function createTeamMessage($message, $senderId, $messageType = self::TYPE_TEAM_MESSAGE, $recipients = [], $ticketId = null)
    {
        try {
            $this->db->beginTransaction();

            // Create the message
            $stmt = $this->db->prepare("
                INSERT INTO support_team_messages (
                    sender_id, message, message_type, ticket_id, created_at
                ) VALUES (?, ?, ?, ?, NOW())
                RETURNING id
            ");

            $stmt->execute([$senderId, $message, $messageType, $ticketId]);
            $messageId = $stmt->fetchColumn();

            // Add recipients
            if (!empty($recipients)) {
                $this->addMessageRecipients($messageId, $recipients);
            } elseif ($messageType === self::TYPE_TEAM_MESSAGE) {
                // If no specific recipients and it's a team message, send to all support agents
                $this->addAllSupportAgentsAsRecipients($messageId, $senderId);
            }

            // Process mentions in message
            $mentions = $this->extractMentionsFromMessage($message);
            if (!empty($mentions)) {
                $this->processMessageMentions($messageId, $mentions, $senderId);
            }

            $this->db->commit();

            // Send notifications
            $this->sendMessageNotifications($messageId, $senderId);

            return [
                'success' => true,
                'message' => 'Team message sent successfully',
                'message_id' => $messageId
            ];

        } catch (\Exception $e) {
            $this->db->rollBack();
            $this->logger && $this->logger->error('Create team message failed: ' . $e->getMessage());
            return ['success' => false, 'message' => 'Failed to create team message'];
        }
    }

    /**
     * Get team messages for user
     *
     * @param int $userId User ID
     * @param int $limit Number of messages to return
     * @param int $offset Offset for pagination
     * @return array Team messages
     */
    public function getTeamMessages($userId, $limit = 50, $offset = 0)
    {
        try {
            $stmt = $this->db->prepare("
                SELECT
                    stm.*,
                    u.name as sender_name,
                    u.email as sender_email,
                    st.subject as ticket_subject,
                    CASE WHEN stm.sender_id = ? THEN 1 ELSE 0 END as is_sender,
                    GROUP_CONCAT(mu.name SEPARATOR ', ') as mentioned_users
                FROM support_team_messages stm
                JOIN users u ON stm.sender_id = u.id
                LEFT JOIN support_tickets st ON stm.ticket_id = st.id
                LEFT JOIN support_message_recipients smr ON stm.id = smr.message_id
                LEFT JOIN support_message_mentions smm ON stm.id = smm.message_id
                LEFT JOIN users mu ON smm.mentioned_user_id = mu.id
                WHERE stm.sender_id = ? OR smr.recipient_id = ?
                GROUP BY stm.id
                ORDER BY stm.created_at DESC
                LIMIT ? OFFSET ?
            ");

            $stmt->execute([$userId, $userId, $userId, $limit, $offset]);
            $messages = $stmt->fetchAll();

            // Process mentions
            foreach ($messages as &$message) {
                $message['mentioned_users_list'] = $message['mentioned_users'] ?
                    explode(', ', $message['mentioned_users']) : [];
                unset($message['mentioned_users']);
            }

            return [
                'success' => true,
                'messages' => $messages,
                'total_messages' => count($messages)
            ];

        } catch (\Exception $e) {
            $this->logger && $this->logger->error('Get team messages failed: ' . $e->getMessage());
            return ['success' => false, 'message' => 'Failed to get team messages'];
        }
    }

    /**
     * Create feedback request
     *
     * @param int $ticketId Ticket ID
     * @param int $requestorId User requesting feedback
     * @param array $reviewers Array of reviewer user IDs
     * @param string $feedbackType Type of feedback requested
     * @param string $description Description of what feedback is needed
     * @param string $deadline Optional deadline
     * @return array Result of creating feedback request
     */
    public function createFeedbackRequest($ticketId, $requestorId, $reviewers, $feedbackType, $description, $deadline = null)
    {
        try {
            $this->db->beginTransaction();

            // Create feedback request
            $stmt = $this->db->prepare("
                INSERT INTO support_feedback_requests (
                    ticket_id, requestor_id, feedback_type, description, deadline, status, created_at
                ) VALUES (?, ?, ?, ?, ?, 'pending', NOW())
                RETURNING id
            ");

            $stmt->execute([$ticketId, $requestorId, $feedbackType, $description, $deadline]);
            $requestId = $stmt->fetchColumn();

            // Add reviewers
            foreach ($reviewers as $reviewerId) {
                $stmt = $this->db->prepare("
                    INSERT INTO support_feedback_request_reviewers (
                        request_id, reviewer_id, status, created_at
                    ) VALUES (?, ?, 'pending', NOW())
                ");

                $stmt->execute([$requestId, $reviewerId]);
            }

            // Send notifications to reviewers
            $this->notifyFeedbackRequest($requestId, $requestorId, $reviewers);

            $this->db->commit();

            return [
                'success' => true,
                'message' => 'Feedback request created successfully',
                'request_id' => $requestId
            ];

        } catch (\Exception $e) {
            $this->db->rollBack();
            $this->logger && $this->logger->error('Create feedback request failed: ' . $e->getMessage());
            return ['success' => false, 'message' => 'Failed to create feedback request'];
        }
    }

    /**
     * Submit feedback response
     *
     * @param int $requestId Feedback request ID
     * @param int $reviewerId Reviewer user ID
     * @param string $feedback Feedback content
     * @param array $rating Optional rating data
     * @return array Result of submitting feedback
     */
    public function submitFeedbackResponse($requestId, $reviewerId, $feedback, $rating = [])
    {
        try {
            $this->db->beginTransaction();

            // Update reviewer status
            $stmt = $this->db->prepare("
                UPDATE support_feedback_request_reviewers
                SET status = 'completed', completed_at = NOW()
                WHERE request_id = ? AND reviewer_id = ?
            ");

            $stmt->execute([$requestId, $reviewerId]);

            // Add feedback response
            $stmt = $this->db->prepare("
                INSERT INTO support_feedback_responses (
                    request_id, reviewer_id, feedback, rating, created_at
                ) VALUES (?, ?, ?, ?, NOW())
            ");

            $stmt->execute([$requestId, $reviewerId, $feedback, json_encode($rating)]);

            // Check if all reviewers have responded
            $stmt = $this->db->prepare("
                SELECT COUNT(*) as total_reviewers,
                       COUNT(CASE WHEN status = 'completed' THEN 1 END) as completed_reviewers
                FROM support_feedback_request_reviewers
                WHERE request_id = ?
            ");

            $stmt->execute([$requestId]);
            $reviewerStats = $stmt->fetch();

            if ($reviewerStats['total_reviewers'] === $reviewerStats['completed_reviewers']) {
                // All reviewers have responded, mark request as completed
                $stmt = $this->db->prepare("
                    UPDATE support_feedback_requests
                    SET status = 'completed', completed_at = NOW()
                    WHERE id = ?
                ");

                $stmt->execute([$requestId]);
            }

            $this->db->commit();

            return [
                'success' => true,
                'message' => 'Feedback submitted successfully'
            ];

        } catch (\Exception $e) {
            $this->db->rollBack();
            $this->logger && $this->logger->error('Submit feedback response failed: ' . $e->getMessage());
            return ['success' => false, 'message' => 'Failed to submit feedback response'];
        }
    }

    /**
     * Get collaboration activity for a ticket
     *
     * @param int $ticketId Ticket ID
     * @param int $userId User requesting activity
     * @return array Collaboration activity
     */
    public function getCollaborationActivity($ticketId, $userId)
    {
        try {
            $activity = [];

            // Get internal notes
            $notesResult = $this->getInternalNotes($ticketId, $userId);
            if ($notesResult['success']) {
                foreach ($notesResult['notes'] as $note) {
                    $activity[] = [
                        'type' => 'internal_note',
                        'id' => $note['id'],
                        'user_id' => $note['user_id'],
                        'user_name' => $note['user_name'],
                        'content' => $note['note'],
                        'timestamp' => $note['created_at'],
                        'visibility' => $note['visibility'],
                        'mentions' => $note['mentions_list']
                    ];
                }
            }

            // Get team messages related to this ticket
            $stmt = $this->db->prepare("
                SELECT
                    stm.*,
                    u.name as sender_name,
                    GROUP_CONCAT(mu.name SEPARATOR ', ') as mentioned_users
                FROM support_team_messages stm
                JOIN users u ON stm.sender_id = u.id
                LEFT JOIN support_message_mentions smm ON stm.id = smm.message_id
                LEFT JOIN users mu ON smm.mentioned_user_id = mu.id
                WHERE stm.ticket_id = ?
                GROUP BY stm.id
                ORDER BY stm.created_at DESC
            ");

            $stmt->execute([$ticketId]);
            $messages = $stmt->fetchAll();

            foreach ($messages as $message) {
                $activity[] = [
                    'type' => 'team_message',
                    'id' => $message['id'],
                    'user_id' => $message['sender_id'],
                    'user_name' => $message['sender_name'],
                    'content' => $message['message'],
                    'timestamp' => $message['created_at'],
                    'message_type' => $message['message_type'],
                    'mentions' => $message['mentioned_users'] ? explode(', ', $message['mentioned_users']) : []
                ];
            }

            // Get feedback requests
            $stmt = $this->db->prepare("
                SELECT
                    sfr.*,
                    u.name as requestor_name,
                    COUNT(sfrr.id) as total_reviewers,
                    COUNT(CASE WHEN sfrr.status = 'completed' THEN 1 END) as completed_reviewers
                FROM support_feedback_requests sfr
                JOIN users u ON sfr.requestor_id = u.id
                LEFT JOIN support_feedback_request_reviewers sfrr ON sfr.id = sfrr.request_id
                WHERE sfr.ticket_id = ?
                GROUP BY sfr.id
                ORDER BY sfr.created_at DESC
            ");

            $stmt->execute([$ticketId]);
            $feedbackRequests = $stmt->fetchAll();

            foreach ($feedbackRequests as $request) {
                $activity[] = [
                    'type' => 'feedback_request',
                    'id' => $request['id'],
                    'user_id' => $request['requestor_id'],
                    'user_name' => $request['requestor_name'],
                    'content' => $request['description'],
                    'timestamp' => $request['created_at'],
                    'feedback_type' => $request['feedback_type'],
                    'status' => $request['status'],
                    'progress' => [
                        'total' => $request['total_reviewers'],
                        'completed' => $request['completed_reviewers']
                    ]
                ];
            }

            // Sort activity by timestamp
            usort($activity, function($a, $b) {
                return strtotime($b['timestamp']) - strtotime($a['timestamp']);
            });

            return [
                'success' => true,
                'activity' => $activity,
                'total_activities' => count($activity)
            ];

        } catch (\Exception $e) {
            $this->logger && $this->logger->error('Get collaboration activity failed: ' . $e->getMessage());
            return ['success' => false, 'message' => 'Failed to get collaboration activity'];
        }
    }

    /**
     * Get user notifications
     *
     * @param int $userId User ID
     * @param bool $unreadOnly Get only unread notifications
     * @param int $limit Number of notifications to return
     * @return array User notifications
     */
    public function getUserNotifications($userId, $unreadOnly = false, $limit = 50)
    {
        try {
            $whereClause = "WHERE recipient_id = ?";
            $params = [$userId];

            if ($unreadOnly) {
                $whereClause .= " AND is_read = false";
            }

            $stmt = $this->db->prepare("
                SELECT
                    sn.*,
                    u.name as sender_name,
                    st.subject as ticket_subject
                FROM support_notifications sn
                LEFT JOIN users u ON sn.sender_id = u.id
                LEFT JOIN support_tickets st ON sn.ticket_id = st.id
                {$whereClause}
                ORDER BY sn.created_at DESC
                LIMIT ?
            ");

            $params[] = $limit;
            $stmt->execute($params);
            $notifications = $stmt->fetchAll();

            return [
                'success' => true,
                'notifications' => $notifications,
                'total_notifications' => count($notifications)
            ];

        } catch (\Exception $e) {
            $this->logger && $this->logger->error('Get user notifications failed: ' . $e->getMessage());
            return ['success' => false, 'message' => 'Failed to get user notifications'];
        }
    }

    /**
     * Mark notifications as read
     *
     * @param array $notificationIds Array of notification IDs
     * @param int $userId User ID
     * @return array Result of marking as read
     */
    public function markNotificationsAsRead($notificationIds, $userId)
    {
        try {
            $placeholders = str_repeat('?,', count($notificationIds) - 1) . '?';
            $params = array_merge($notificationIds, [$userId]);

            $stmt = $this->db->prepare("
                UPDATE support_notifications
                SET is_read = true, read_at = NOW()
                WHERE id IN ({$placeholders}) AND recipient_id = ?
            ");

            $stmt->execute($params);
            $updatedCount = $stmt->rowCount();

            return [
                'success' => true,
                'message' => "Marked {$updatedCount} notifications as read",
                'updated_count' => $updatedCount
            ];

        } catch (\Exception $e) {
            $this->logger && $this->logger->error('Mark notifications as read failed: ' . $e->getMessage());
            return ['success' => false, 'message' => 'Failed to mark notifications as read'];
        }
    }

    // Private helper methods

    private function processMentions($ticketId, $noteId, $mentions, $userId)
    {
        foreach ($mentions as $mention) {
            $mentionedUserIds = $this->resolveMention($mention);

            foreach ($mentionedUserIds as $mentionedUserId) {
                $stmt = $this->db->prepare("
                    INSERT INTO support_mentions (
                        ticket_id, note_id, mentioned_user_id, mention_type, created_at
                    ) VALUES (?, ?, ?, ?, NOW())
                ");

                $stmt->execute([$ticketId, $noteId, $mentionedUserId, $mention['type']]);

                // Create notification
                $this->createNotification(
                    $mentionedUserId,
                    $userId,
                    self::NOTIFICATION_MENTION,
                    $ticketId,
                    "You were mentioned in a note on ticket #{$ticketId}"
                );
            }
        }
    }

    private function resolveMention($mention)
    {
        switch ($mention['type']) {
            case self::MENTION_USER:
                return [$mention['user_id']];

            case self::MENTION_ROLE:
                return $this->getUsersByRole($mention['role_name']);

            case self::MENTION_TEAM:
                return $this->getUsersByTeam($mention['team_id']);

            case self::MENTION_ALL:
                return $this->getAllSupportUsers();

            default:
                return [];
        }
    }

    private function addMessageRecipients($messageId, $recipients)
    {
        foreach ($recipients as $recipientId) {
            $stmt = $this->db->prepare("
                INSERT INTO support_message_recipients (
                    message_id, recipient_id, created_at
                ) VALUES (?, ?, NOW())
            ");

            $stmt->execute([$messageId, $recipientId]);
        }
    }

    private function addAllSupportAgentsAsRecipients($messageId, $senderId)
    {
        $stmt = $this->db->prepare("
            INSERT INTO support_message_recipients (message_id, recipient_id, created_at)
            SELECT ?, u.id, NOW()
            FROM users u
            WHERE u.id IN (
                SELECT ur.user_id FROM user_roles ur
                JOIN roles r ON ur.role_id = r.id
                WHERE r.name LIKE 'support_%'
            ) AND u.id != ?
        ");

        $stmt->execute([$messageId, $senderId]);
    }

    private function extractMentionsFromMessage($message)
    {
        // Simple mention extraction - can be enhanced with regex patterns
        $mentions = [];

        // Look for @username patterns
        if (preg_match_all('/@(\w+)/', $message, $matches)) {
            foreach ($matches[1] as $username) {
                $userId = $this->getUserIdByUsername($username);
                if ($userId) {
                    $mentions[] = [
                        'type' => self::MENTION_USER,
                        'user_id' => $userId,
                        'username' => $username
                    ];
                }
            }
        }

        return $mentions;
    }

    private function processMessageMentions($messageId, $mentions, $senderId)
    {
        foreach ($mentions as $mention) {
            $stmt = $this->db->prepare("
                INSERT INTO support_message_mentions (
                    message_id, mentioned_user_id, mention_type, created_at
                ) VALUES (?, ?, ?, NOW())
            ");

            $stmt->execute([$messageId, $mention['user_id'], $mention['type']]);

            // Create notification
            $this->createNotification(
                $mention['user_id'],
                $senderId,
                self::NOTIFICATION_MENTION,
                null,
                "You were mentioned in a team message"
            );
        }
    }

    private function sendMessageNotifications($messageId, $senderId)
    {
        $stmt = $this->db->prepare("
            SELECT recipient_id FROM support_message_recipients
            WHERE message_id = ?
        ");

        $stmt->execute([$messageId]);
        $recipients = $stmt->fetchAll();

        foreach ($recipients as $recipient) {
            $this->createNotification(
                $recipient['recipient_id'],
                $senderId,
                'team_message',
                null,
                "You have a new team message"
            );
        }
    }

    private function notifyFeedbackRequest($requestId, $requestorId, $reviewers)
    {
        foreach ($reviewers as $reviewerId) {
            $this->createNotification(
                $reviewerId,
                $requestorId,
                self::NOTIFICATION_FEEDBACK,
                null,
                "You have been requested to provide feedback"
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

    private function getUserSupportRole($userId)
    {
        $stmt = $this->db->prepare("
            SELECT r.name
            FROM user_roles ur
            JOIN roles r ON ur.role_id = r.id
            WHERE ur.user_id = ? AND r.name LIKE 'support_%'
            ORDER BY r.name
            LIMIT 1
        ");

        $stmt->execute([$userId]);
        $role = $stmt->fetch();

        return $role ? $role['name'] : null;
    }

    private function getAllowedVisibilityLevels($userRole)
    {
        // Define visibility permissions based on role
        $permissions = [
            'support_agent' => [self::VISIBILITY_PUBLIC, self::VISIBILITY_TEAM],
            'support_supervisor' => [self::VISIBILITY_PUBLIC, self::VISIBILITY_TEAM, self::VISIBILITY_DEPARTMENT],
            'support_admin' => [self::VISIBILITY_PRIVATE, self::VISIBILITY_PUBLIC, self::VISIBILITY_TEAM, self::VISIBILITY_DEPARTMENT]
        ];

        return $permissions[$userRole] ?? [self::VISIBILITY_PUBLIC];
    }

    private function getUsersByRole($roleName)
    {
        $stmt = $this->db->prepare("
            SELECT ur.user_id
            FROM user_roles ur
            JOIN roles r ON ur.role_id = r.id
            WHERE r.name = ?
        ");

        $stmt->execute([$roleName]);
        return array_column($stmt->fetchAll(), 'user_id');
    }

    private function getUsersByTeam($teamId)
    {
        // Assuming teams are implemented - placeholder for now
        return [];
    }

    private function getAllSupportUsers()
    {
        $stmt = $this->db->prepare("
            SELECT ur.user_id
            FROM user_roles ur
            JOIN roles r ON ur.role_id = r.id
            WHERE r.name LIKE 'support_%'
        ");

        $stmt->execute();
        return array_column($stmt->fetchAll(), 'user_id');
    }

    private function getUserIdByUsername($username)
    {
        $stmt = $this->db->prepare("SELECT id FROM users WHERE name = ?");
        $stmt->execute([$username]);
        $user = $stmt->fetch();

        return $user ? $user['id'] : null;
    }

    /**
     * Get supported collaboration types
     */
    public function getSupportedCollaborationTypes()
    {
        return [
            self::TYPE_INTERNAL_NOTE => 'Internal Note',
            self::TYPE_MENTION => 'Mention',
            self::TYPE_TEAM_MESSAGE => 'Team Message',
            self::TYPE_STATUS_UPDATE => 'Status Update',
            self::TYPE_ASSIGNMENT_CHANGE => 'Assignment Change',
            self::TYPE_ESCALATION => 'Escalation',
            self::TYPE_FEEDBACK_REQUEST => 'Feedback Request'
        ];
    }

    /**
     * Get supported visibility levels
     */
    public function getSupportedVisibilityLevels()
    {
        return [
            self::VISIBILITY_PRIVATE => 'Private',
            self::VISIBILITY_TEAM => 'Team',
            self::VISIBILITY_DEPARTMENT => 'Department',
            self::VISIBILITY_PUBLIC => 'Public'
        ];
    }

    /**
     * Get supported mention types
     */
    public function getSupportedMentionTypes()
    {
        return [
            self::MENTION_USER => 'User',
            self::MENTION_ROLE => 'Role',
            self::MENTION_TEAM => 'Team',
            self::MENTION_ALL => 'All'
        ];
    }
}
