<?php

namespace TPT\Core;

/**
 * Support Mobile Notifications
 * Handles mobile push notifications for support tickets
 */
class SupportMobileNotifications
{
    private $db;
    private $logger;

    // Notification types
    const NOTIFICATION_TYPE_NEW_TICKET = 'new_ticket';
    const NOTIFICATION_TYPE_NEW_MESSAGE = 'new_message';
    const NOTIFICATION_TYPE_STATUS_UPDATE = 'status_update';
    const NOTIFICATION_TYPE_ASSIGNMENT = 'assignment';
    const NOTIFICATION_TYPE_ESCALATION = 'escalation';
    const NOTIFICATION_TYPE_RESOLUTION = 'resolution';
    const NOTIFICATION_TYPE_FOLLOW_UP = 'follow_up';
    const NOTIFICATION_TYPE_SLA_WARNING = 'sla_warning';
    const NOTIFICATION_TYPE_SLA_BREACH = 'sla_breach';

    // Push providers
    const PROVIDER_FCM = 'fcm';
    const PROVIDER_APNS = 'apns';
    const PROVIDER_ONESIGNAL = 'onesignal';
    const PROVIDER_PUSHER = 'pusher';

    // Priority levels
    const PRIORITY_LOW = 'low';
    const PRIORITY_NORMAL = 'normal';
    const PRIORITY_HIGH = 'high';
    const PRIORITY_URGENT = 'urgent';

    public function __construct($db, $logger = null)
    {
        $this->db = $db;
        $this->logger = $logger;
    }

    /**
     * Send notification for new ticket
     *
     * @param int $ticketId Ticket ID
     * @param int $userId User who created the ticket
     * @return array Result of notification send
     */
    public function notifyNewTicket($ticketId, $userId)
    {
        try {
            $ticket = $this->getTicketDetails($ticketId);
            if (!$ticket) {
                return ['success' => false, 'message' => 'Ticket not found'];
            }

            $title = 'New Support Ticket';
            $message = "New ticket: {$ticket['subject']}";
            $data = [
                'ticket_id' => $ticketId,
                'type' => self::NOTIFICATION_TYPE_NEW_TICKET,
                'priority' => $this->mapPriorityToNotification($ticket['priority'])
            ];

            // Notify support agents
            $agentResult = $this->notifyAgents($title, $message, $data, $ticket['priority']);

            // Notify user (confirmation)
            $userResult = $this->notifyUser($userId, $title, "Your ticket has been submitted successfully. Ticket ID: #{$ticketId}", $data);

            return [
                'success' => $agentResult['success'] || $userResult['success'],
                'agent_notification' => $agentResult,
                'user_notification' => $userResult
            ];

        } catch (\Exception $e) {
            $this->logger && $this->logger->error('New ticket notification failed: ' . $e->getMessage());
            return ['success' => false, 'message' => 'Failed to send new ticket notification'];
        }
    }

    /**
     * Send notification for new message
     *
     * @param int $ticketId Ticket ID
     * @param int $messageId Message ID
     * @param int $senderId User who sent the message
     * @param bool $isInternal Whether the message is internal
     * @return array Result of notification send
     */
    public function notifyNewMessage($ticketId, $messageId, $senderId, $isInternal = false)
    {
        try {
            $ticket = $this->getTicketDetails($ticketId);
            $message = $this->getMessageDetails($messageId);

            if (!$ticket || !$message) {
                return ['success' => false, 'message' => 'Ticket or message not found'];
            }

            $data = [
                'ticket_id' => $ticketId,
                'message_id' => $messageId,
                'type' => self::NOTIFICATION_TYPE_NEW_MESSAGE,
                'priority' => $this->mapPriorityToNotification($ticket['priority'])
            ];

            if ($isInternal) {
                // Notify assigned agent
                if ($ticket['assigned_agent_id']) {
                    $title = 'New Internal Message';
                    $body = "New internal message in ticket #{$ticketId}";
                    return $this->notifyUser($ticket['assigned_agent_id'], $title, $body, $data);
                }
            } else {
                // Notify assigned agent
                if ($ticket['assigned_agent_id'] && $ticket['assigned_agent_id'] != $senderId) {
                    $title = 'New Customer Message';
                    $body = "New message from customer in ticket #{$ticketId}";
                    $agentResult = $this->notifyUser($ticket['assigned_agent_id'], $title, $body, $data);
                }

                // Notify customer if agent replied
                if ($this->isAgent($senderId) && $ticket['user_id'] != $senderId) {
                    $title = 'Support Response';
                    $body = "You have a new response to your ticket #{$ticketId}";
                    $userResult = $this->notifyUser($ticket['user_id'], $title, $body, $data);
                }

                return [
                    'success' => ($agentResult ?? ['success' => false])['success'] || ($userResult ?? ['success' => false])['success'],
                    'agent_notification' => $agentResult ?? null,
                    'user_notification' => $userResult ?? null
                ];
            }

            return ['success' => false, 'message' => 'No recipients found'];

        } catch (\Exception $e) {
            $this->logger && $this->logger->error('New message notification failed: ' . $e->getMessage());
            return ['success' => false, 'message' => 'Failed to send new message notification'];
        }
    }

    /**
     * Send notification for status update
     *
     * @param int $ticketId Ticket ID
     * @param string $oldStatus Old status
     * @param string $newStatus New status
     * @param int $userId User who updated the status
     * @return array Result of notification send
     */
    public function notifyStatusUpdate($ticketId, $oldStatus, $newStatus, $userId)
    {
        try {
            $ticket = $this->getTicketDetails($ticketId);
            if (!$ticket) {
                return ['success' => false, 'message' => 'Ticket not found'];
            }

            $title = 'Ticket Status Updated';
            $message = "Ticket #{$ticketId} status changed from {$oldStatus} to {$newStatus}";
            $data = [
                'ticket_id' => $ticketId,
                'type' => self::NOTIFICATION_TYPE_STATUS_UPDATE,
                'old_status' => $oldStatus,
                'new_status' => $newStatus,
                'priority' => $this->mapPriorityToNotification($ticket['priority'])
            ];

            // Notify customer
            $userResult = $this->notifyUser($ticket['user_id'], $title, $message, $data);

            // Notify assigned agent if different from updater
            if ($ticket['assigned_agent_id'] && $ticket['assigned_agent_id'] != $userId) {
                $agentResult = $this->notifyUser($ticket['assigned_agent_id'], $title, $message, $data);
            }

            return [
                'success' => $userResult['success'] || ($agentResult ?? ['success' => false])['success'],
                'user_notification' => $userResult,
                'agent_notification' => $agentResult ?? null
            ];

        } catch (\Exception $e) {
            $this->logger && $this->logger->error('Status update notification failed: ' . $e->getMessage());
            return ['success' => false, 'message' => 'Failed to send status update notification'];
        }
    }

    /**
     * Send notification for ticket assignment
     *
     * @param int $ticketId Ticket ID
     * @param int $agentId Agent assigned to the ticket
     * @param int $assignedBy User who made the assignment
     * @return array Result of notification send
     */
    public function notifyAssignment($ticketId, $agentId, $assignedBy)
    {
        try {
            $ticket = $this->getTicketDetails($ticketId);
            if (!$ticket) {
                return ['success' => false, 'message' => 'Ticket not found'];
            }

            $title = 'Ticket Assigned';
            $message = "You have been assigned to ticket #{$ticketId}: {$ticket['subject']}";
            $data = [
                'ticket_id' => $ticketId,
                'type' => self::NOTIFICATION_TYPE_ASSIGNMENT,
                'assigned_by' => $assignedBy,
                'priority' => $this->mapPriorityToNotification($ticket['priority'])
            ];

            return $this->notifyUser($agentId, $title, $message, $data);

        } catch (\Exception $e) {
            $this->logger && $this->logger->error('Assignment notification failed: ' . $e->getMessage());
            return ['success' => false, 'message' => 'Failed to send assignment notification'];
        }
    }

    /**
     * Send notification for ticket escalation
     *
     * @param int $ticketId Ticket ID
     * @param string $reason Escalation reason
     * @param string $escalationLevel Escalation level
     * @return array Result of notification send
     */
    public function notifyEscalation($ticketId, $reason, $escalationLevel = null)
    {
        try {
            $ticket = $this->getTicketDetails($ticketId);
            if (!$ticket) {
                return ['success' => false, 'message' => 'Ticket not found'];
            }

            $title = 'Ticket Escalated';
            $message = "Ticket #{$ticketId} has been escalated: {$reason}";
            $data = [
                'ticket_id' => $ticketId,
                'type' => self::NOTIFICATION_TYPE_ESCALATION,
                'reason' => $reason,
                'escalation_level' => $escalationLevel,
                'priority' => self::PRIORITY_HIGH
            ];

            // Notify supervisors and admins
            return $this->notifySupervisors($title, $message, $data);

        } catch (\Exception $e) {
            $this->logger && $this->logger->error('Escalation notification failed: ' . $e->getMessage());
            return ['success' => false, 'message' => 'Failed to send escalation notification'];
        }
    }

    /**
     * Send notification for SLA warning
     *
     * @param int $ticketId Ticket ID
     * @param string $slaType SLA type (first_response, resolution)
     * @param int $remainingMinutes Minutes remaining
     * @return array Result of notification send
     */
    public function notifySLAWarning($ticketId, $slaType, $remainingMinutes)
    {
        try {
            $ticket = $this->getTicketDetails($ticketId);
            if (!$ticket) {
                return ['success' => false, 'message' => 'Ticket not found'];
            }

            $title = 'SLA Warning';
            $message = "SLA warning for ticket #{$ticketId}: {$remainingMinutes} minutes remaining for {$slaType}";
            $data = [
                'ticket_id' => $ticketId,
                'type' => self::NOTIFICATION_TYPE_SLA_WARNING,
                'sla_type' => $slaType,
                'remaining_minutes' => $remainingMinutes,
                'priority' => self::PRIORITY_HIGH
            ];

            // Notify assigned agent
            if ($ticket['assigned_agent_id']) {
                return $this->notifyUser($ticket['assigned_agent_id'], $title, $message, $data);
            }

            return ['success' => false, 'message' => 'No assigned agent found'];

        } catch (\Exception $e) {
            $this->logger && $this->logger->error('SLA warning notification failed: ' . $e->getMessage());
            return ['success' => false, 'message' => 'Failed to send SLA warning notification'];
        }
    }

    /**
     * Send notification for SLA breach
     *
     * @param int $ticketId Ticket ID
     * @param string $slaType SLA type (first_response, resolution)
     * @return array Result of notification send
     */
    public function notifySLABreach($ticketId, $slaType)
    {
        try {
            $ticket = $this->getTicketDetails($ticketId);
            if (!$ticket) {
                return ['success' => false, 'message' => 'Ticket not found'];
            }

            $title = 'SLA Breach';
            $message = "SLA breached for ticket #{$ticketId}: {$slaType} SLA has been exceeded";
            $data = [
                'ticket_id' => $ticketId,
                'type' => self::NOTIFICATION_TYPE_SLA_BREACH,
                'sla_type' => $slaType,
                'priority' => self::PRIORITY_URGENT
            ];

            // Notify assigned agent and supervisors
            $agentResult = null;
            if ($ticket['assigned_agent_id']) {
                $agentResult = $this->notifyUser($ticket['assigned_agent_id'], $title, $message, $data);
            }

            $supervisorResult = $this->notifySupervisors($title, $message, $data);

            return [
                'success' => ($agentResult ?? ['success' => false])['success'] || $supervisorResult['success'],
                'agent_notification' => $agentResult,
                'supervisor_notification' => $supervisorResult
            ];

        } catch (\Exception $e) {
            $this->logger && $this->logger->error('SLA breach notification failed: ' . $e->getMessage());
            return ['success' => false, 'message' => 'Failed to send SLA breach notification'];
        }
    }

    /**
     * Send bulk notifications
     *
     * @param array $userIds User IDs to notify
     * @param string $title Notification title
     * @param string $message Notification message
     * @param array $data Additional data
     * @return array Result of bulk notification
     */
    public function sendBulkNotifications($userIds, $title, $message, $data = [])
    {
        try {
            $successCount = 0;
            $failureCount = 0;
            $results = [];

            foreach ($userIds as $userId) {
                $result = $this->notifyUser($userId, $title, $message, $data);
                if ($result['success']) {
                    $successCount++;
                } else {
                    $failureCount++;
                    $results[] = ['user_id' => $userId, 'error' => $result['message']];
                }
            }

            return [
                'success' => $successCount > 0,
                'success_count' => $successCount,
                'failure_count' => $failureCount,
                'total_count' => count($userIds),
                'results' => $results
            ];

        } catch (\Exception $e) {
            $this->logger && $this->logger->error('Bulk notification failed: ' . $e->getMessage());
            return ['success' => false, 'message' => 'Failed to send bulk notifications'];
        }
    }

    /**
     * Register device token for push notifications
     *
     * @param int $userId User ID
     * @param string $deviceToken Device token
     * @param string $platform Platform (ios, android)
     * @param array $metadata Additional metadata
     * @return array Result of registration
     */
    public function registerDeviceToken($userId, $deviceToken, $platform, $metadata = [])
    {
        try {
            // Check if token already exists
            $stmt = $this->db->prepare("
                SELECT id FROM user_device_tokens
                WHERE user_id = ? AND device_token = ?
            ");

            $stmt->execute([$userId, $deviceToken]);
            $existing = $stmt->fetch();

            if ($existing) {
                // Update existing token
                $stmt = $this->db->prepare("
                    UPDATE user_device_tokens
                    SET platform = ?, metadata = ?, updated_at = NOW()
                    WHERE id = ?
                ");

                $stmt->execute([$platform, json_encode($metadata), $existing['id']]);
            } else {
                // Insert new token
                $stmt = $this->db->prepare("
                    INSERT INTO user_device_tokens (
                        user_id, device_token, platform, metadata, created_at, updated_at
                    ) VALUES (?, ?, ?, ?, NOW(), NOW())
                ");

                $stmt->execute([$userId, $deviceToken, $platform, json_encode($metadata)]);
            }

            return [
                'success' => true,
                'message' => 'Device token registered successfully'
            ];

        } catch (\Exception $e) {
            $this->logger && $this->logger->error('Device token registration failed: ' . $e->getMessage());
            return ['success' => false, 'message' => 'Failed to register device token'];
        }
    }

    /**
     * Unregister device token
     *
     * @param int $userId User ID
     * @param string $deviceToken Device token
     * @return array Result of unregistration
     */
    public function unregisterDeviceToken($userId, $deviceToken)
    {
        try {
            $stmt = $this->db->prepare("
                DELETE FROM user_device_tokens
                WHERE user_id = ? AND device_token = ?
            ");

            $stmt->execute([$userId, $deviceToken]);

            return [
                'success' => true,
                'message' => 'Device token unregistered successfully'
            ];

        } catch (\Exception $e) {
            $this->logger && $this->logger->error('Device token unregistration failed: ' . $e->getMessage());
            return ['success' => false, 'message' => 'Failed to unregister device token'];
        }
    }

    /**
     * Configure push notification provider
     *
     * @param array $config Configuration data
     * @return array Result of configuration
     */
    public function configureProvider($config)
    {
        try {
            $validationRules = [
                'provider' => 'required|in:fcm,apns,onesignal,pusher',
                'settings' => 'required|array'
            ];

            $validator = new Validator();
            $validation = $validator->validate($config, $validationRules);
            if (!$validation) {
                return ['success' => false, 'message' => 'Invalid configuration', 'errors' => $validator->errors()];
            }

            // Save configuration
            $stmt = $this->db->prepare("
                INSERT INTO notification_provider_config (provider, settings, updated_at)
                VALUES (?, ?, NOW())
                ON CONFLICT (provider) DO UPDATE SET
                    settings = EXCLUDED.settings,
                    updated_at = NOW()
            ");

            $stmt->execute([$config['provider'], json_encode($config['settings'])]);

            return [
                'success' => true,
                'message' => 'Notification provider configured successfully'
            ];

        } catch (\Exception $e) {
            $this->logger && $this->logger->error('Provider configuration failed: ' . $e->getMessage());
            return ['success' => false, 'message' => 'Failed to configure notification provider'];
        }
    }

    /**
     * Get notification statistics
     *
     * @param string $dateFrom Start date
     * @param string $dateTo End date
     * @return array Notification statistics
     */
    public function getNotificationStatistics($dateFrom, $dateTo)
    {
        try {
            $stats = [];

            // Overall notifications sent
            $stmt = $this->db->prepare("
                SELECT
                    COUNT(*) as total_notifications,
                    COUNT(DISTINCT user_id) as unique_users_notified
                FROM notification_logs
                WHERE sent_at BETWEEN ? AND ?
            ");

            $stmt->execute([$dateFrom, $dateTo]);
            $stats['overall'] = $stmt->fetch();

            // Notifications by type
            $stmt = $this->db->prepare("
                SELECT
                    notification_type,
                    COUNT(*) as count
                FROM notification_logs
                WHERE sent_at BETWEEN ? AND ?
                GROUP BY notification_type
                ORDER BY count DESC
            ");

            $stmt->execute([$dateFrom, $dateTo]);
            $stats['by_type'] = $stmt->fetchAll();

            // Delivery success rate
            $stmt = $this->db->prepare("
                SELECT
                    COUNT(CASE WHEN delivered = true THEN 1 END) * 100.0 / COUNT(*) as delivery_rate
                FROM notification_logs
                WHERE sent_at BETWEEN ? AND ?
            ");

            $stmt->execute([$dateFrom, $dateTo]);
            $stats['delivery_rate'] = $stmt->fetch()['delivery_rate'];

            return [
                'success' => true,
                'period' => ['from' => $dateFrom, 'to' => $dateTo],
                'statistics' => $stats
            ];

        } catch (\Exception $e) {
            $this->logger && $this->logger->error('Notification statistics failed: ' . $e->getMessage());
            return ['success' => false, 'message' => 'Failed to get notification statistics'];
        }
    }

    // Private helper methods

    private function notifyUser($userId, $title, $message, $data = [])
    {
        try {
            // Get user's device tokens
            $tokens = $this->getUserDeviceTokens($userId);
            if (empty($tokens)) {
                return ['success' => false, 'message' => 'No device tokens found for user'];
            }

            $successCount = 0;
            $results = [];

            foreach ($tokens as $token) {
                $result = $this->sendPushNotification($token, $title, $message, $data);
                if ($result['success']) {
                    $successCount++;
                }
                $results[] = $result;
            }

            // Log notification
            $this->logNotification($userId, $data['type'] ?? 'general', $title, $message, $successCount > 0);

            return [
                'success' => $successCount > 0,
                'tokens_notified' => $successCount,
                'total_tokens' => count($tokens),
                'results' => $results
            ];

        } catch (\Exception $e) {
            return ['success' => false, 'message' => $e->getMessage()];
        }
    }

    private function notifyAgents($title, $message, $data = [], $priority = 'normal')
    {
        try {
            // Get all support agents
            $agents = $this->getSupportAgents();
            if (empty($agents)) {
                return ['success' => false, 'message' => 'No support agents found'];
            }

            $successCount = 0;
            $results = [];

            foreach ($agents as $agent) {
                $result = $this->notifyUser($agent['id'], $title, $message, $data);
                if ($result['success']) {
                    $successCount++;
                }
                $results[] = ['agent_id' => $agent['id'], 'result' => $result];
            }

            return [
                'success' => $successCount > 0,
                'agents_notified' => $successCount,
                'total_agents' => count($agents),
                'results' => $results
            ];

        } catch (\Exception $e) {
            return ['success' => false, 'message' => $e->getMessage()];
        }
    }

    private function notifySupervisors($title, $message, $data = [])
    {
        try {
            // Get all supervisors and admins
            $supervisors = $this->getSupervisorsAndAdmins();
            if (empty($supervisors)) {
                return ['success' => false, 'message' => 'No supervisors found'];
            }

            $successCount = 0;
            $results = [];

            foreach ($supervisors as $supervisor) {
                $result = $this->notifyUser($supervisor['id'], $title, $message, $data);
                if ($result['success']) {
                    $successCount++;
                }
                $results[] = ['supervisor_id' => $supervisor['id'], 'result' => $result];
            }

            return [
                'success' => $successCount > 0,
                'supervisors_notified' => $successCount,
                'total_supervisors' => count($supervisors),
                'results' => $results
            ];

        } catch (\Exception $e) {
            return ['success' => false, 'message' => $e->getMessage()];
        }
    }

    private function sendPushNotification($deviceToken, $title, $message, $data = [])
    {
        try {
            // Get provider configuration
            $config = $this->getProviderConfig();
            if (!$config['success']) {
                return ['success' => false, 'message' => 'Notification provider not configured'];
            }

            // Send based on provider
            switch ($config['config']['provider']) {
                case self::PROVIDER_FCM:
                    return $this->sendViaFCM($deviceToken, $title, $message, $data, $config['config']['settings']);
                case self::PROVIDER_APNS:
                    return $this->sendViaAPNS($deviceToken, $title, $message, $data, $config['config']['settings']);
                case self::PROVIDER_ONESIGNAL:
                    return $this->sendViaOneSignal($deviceToken, $title, $message, $data, $config['config']['settings']);
                case self::PROVIDER_PUSHER:
                    return $this->sendViaPusher($deviceToken, $title, $message, $data, $config['config']['settings']);
                default:
                    return ['success' => false, 'message' => 'Unsupported notification provider'];
            }

        } catch (\Exception $e) {
            return ['success' => false, 'message' => $e->getMessage()];
        }
    }

    // Placeholder methods for push providers
    private function sendViaFCM($token, $title, $message, $data, $settings) {
        // Implement FCM sending logic
        return ['success' => true, 'message' => 'Notification sent via FCM'];
    }

    private function sendViaAPNS($token, $title, $message, $data, $settings) {
        // Implement APNS sending logic
        return ['success' => true, 'message' => 'Notification sent via APNS'];
    }

    private function sendViaOneSignal($token, $title, $message, $data, $settings) {
        // Implement OneSignal sending logic
        return ['success' => true, 'message' => 'Notification sent via OneSignal'];
    }

    private function sendViaPusher($token, $title, $message, $data, $settings) {
        // Implement Pusher sending logic
        return ['success' => true, 'message' => 'Notification sent via Pusher'];
    }

    private function getUserDeviceTokens($userId)
    {
        $stmt = $this->db->prepare("
            SELECT * FROM user_device_tokens
            WHERE user_id = ? AND active = true
        ");

        $stmt->execute([$userId]);
        return $stmt->fetchAll();
    }

    private function getSupportAgents()
    {
        $stmt = $this->db->prepare("
            SELECT u.id, u.name
            FROM users u
            JOIN user_roles ur ON u.id = ur.user_id
            JOIN roles r ON ur.role_id = r.id
            WHERE r.name IN ('support_agent', 'support_supervisor', 'support_admin')
        ");

        $stmt->execute();
        return $stmt->fetchAll();
    }

    private function getSupervisorsAndAdmins()
    {
        $stmt = $this->db->prepare("
            SELECT u.id, u.name
            FROM users u
            JOIN user_roles ur ON u.id = ur.user_id
            JOIN roles r ON ur.role_id = r.id
            WHERE r.name IN ('support_supervisor', 'support_admin', 'admin')
        ");

        $stmt->execute();
        return $stmt->fetchAll();
    }

    private function getTicketDetails($ticketId)
    {
        $stmt = $this->db->prepare("
            SELECT st.*, u.name as user_name
            FROM support_tickets st
            LEFT JOIN users u ON st.user_id = u.id
            WHERE st.id = ?
        ");

        $stmt->execute([$ticketId]);
        return $stmt->fetch();
    }

    private function getMessageDetails($messageId)
    {
        $stmt = $this->db->prepare("
            SELECT * FROM support_ticket_messages
            WHERE id = ?
        ");

        $stmt->execute([$messageId]);
        return $stmt->fetch();
    }

    private function getProviderConfig()
    {
        $stmt = $this->db->prepare("
            SELECT * FROM notification_provider_config
            ORDER BY updated_at DESC
            LIMIT 1
        ");

        $stmt->execute();
        $config = $stmt->fetch();

        if ($config) {
            $config['settings'] = json_decode($config['settings'], true);
            return ['success' => true, 'config' => $config];
        } else {
            return ['success' => false, 'message' => 'No provider configuration found'];
        }
    }

    private function isAgent($userId)
    {
        $stmt = $this->db->prepare("
            SELECT COUNT(*) as count
            FROM user_roles ur
            JOIN roles r ON ur.role_id = r.id
            WHERE ur.user_id = ? AND r.name LIKE 'support_%'
        ");

        $stmt->execute([$userId]);
        return $stmt->fetch()['count'] > 0;
    }

    private function mapPriorityToNotification($ticketPriority)
    {
        switch ($ticketPriority) {
            case 'urgent':
                return self::PRIORITY_URGENT;
            case 'high':
                return self::PRIORITY_HIGH;
            case 'low':
                return self::PRIORITY_LOW;
            default:
                return self::PRIORITY_NORMAL;
        }
    }

    private function logNotification($userId, $type, $title, $message, $delivered)
    {
        try {
            $stmt = $this->db->prepare("
                INSERT INTO notification_logs (
                    user_id, notification_type, title, message, delivered, sent_at
                ) VALUES (?, ?, ?, ?, ?, NOW())
            ");

            $stmt->execute([$userId, $type, $title, $message, $delivered]);
        } catch (\Exception $e) {
            // Log failure but don't throw exception
            $this->logger && $this->logger->error('Notification logging failed: ' . $e->getMessage());
        }
    }

    /**
     * Get supported notification types
     */
    public function getSupportedNotificationTypes()
    {
        return [
            self::NOTIFICATION_TYPE_NEW_TICKET => 'New Ticket',
            self::NOTIFICATION_TYPE_NEW_MESSAGE => 'New Message',
            self::NOTIFICATION_TYPE_STATUS_UPDATE => 'Status Update',
            self::NOTIFICATION_TYPE_ASSIGNMENT => 'Assignment',
            self::NOTIFICATION_TYPE_ESCALATION => 'Escalation',
            self::NOTIFICATION_TYPE_RESOLUTION => 'Resolution',
            self::NOTIFICATION_TYPE_FOLLOW_UP => 'Follow Up',
            self::NOTIFICATION_TYPE_SLA_WARNING => 'SLA Warning',
            self::NOTIFICATION_TYPE_SLA_BREACH => 'SLA Breach'
        ];
    }

    /**
     * Get supported push providers
     */
    public function getSupportedProviders()
    {
        return [
            self::PROVIDER_FCM => 'Firebase Cloud Messaging',
            self::PROVIDER_APNS => 'Apple Push Notification Service',
            self::PROVIDER_ONESIGNAL => 'OneSignal',
            self::PROVIDER_PUSHER => 'Pusher'
        ];
    }

    /**
     * Get supported priority levels
     */
    public function getSupportedPriorities()
    {
        return [
            self::PRIORITY_LOW => 'Low',
            self::PRIORITY_NORMAL => 'Normal',
            self::PRIORITY_HIGH => 'High',
            self::PRIORITY_URGENT => 'Urgent'
        ];
    }
}
