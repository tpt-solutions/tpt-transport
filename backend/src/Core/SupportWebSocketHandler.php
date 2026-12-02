<?php

namespace TPT\Core;

/**
 * Support WebSocket Handler
 * Manages real-time communication for support tickets
 */
class SupportWebSocketHandler
{
    private $db;
    private $logger;
    private $clients = [];
    private $ticketSubscriptions = [];
    private $userSubscriptions = [];

    // Message types
    const MSG_TICKET_CREATED = 'ticket_created';
    const MSG_TICKET_UPDATED = 'ticket_updated';
    const MSG_TICKET_ASSIGNED = 'ticket_assigned';
    const MSG_MESSAGE_ADDED = 'message_added';
    const MSG_STATUS_CHANGED = 'status_changed';
    const MSG_PRIORITY_CHANGED = 'priority_changed';
    const MSG_ESCALATION_TRIGGERED = 'escalation_triggered';
    const MSG_AGENT_JOINED = 'agent_joined';
    const MSG_AGENT_LEFT = 'agent_left';
    const MSG_TYPING_START = 'typing_start';
    const MSG_TYPING_STOP = 'typing_stop';
    const MSG_PING = 'ping';
    const MSG_PONG = 'pong';

    // Channel types
    const CHANNEL_TICKET = 'ticket';
    const CHANNEL_USER = 'user';
    const CHANNEL_AGENT = 'agent';
    const CHANNEL_ADMIN = 'admin';

    public function __construct($db, $logger = null)
    {
        $this->db = $db;
        $this->logger = $logger;
    }

    /**
     * Handle new WebSocket connection
     */
    public function handleConnection($conn, $userId = null, $userType = 'user')
    {
        $clientId = spl_object_hash($conn);
        $this->clients[$clientId] = [
            'connection' => $conn,
            'user_id' => $userId,
            'user_type' => $userType,
            'connected_at' => time(),
            'subscriptions' => [],
            'last_ping' => time()
        ];

        // Send welcome message
        $this->sendMessage($conn, 'connection_established', [
            'client_id' => $clientId,
            'user_id' => $userId,
            'user_type' => $userType,
            'timestamp' => date('c')
        ]);

        $this->logger && $this->logger->info('WebSocket client connected', [
            'client_id' => $clientId,
            'user_id' => $userId,
            'user_type' => $userType
        ]);

        return $clientId;
    }

    /**
     * Handle WebSocket disconnection
     */
    public function handleDisconnection($conn)
    {
        $clientId = spl_object_hash($conn);

        if (isset($this->clients[$clientId])) {
            $client = $this->clients[$clientId];

            // Clean up subscriptions
            foreach ($client['subscriptions'] as $subscription) {
                $this->unsubscribe($clientId, $subscription['channel'], $subscription['id']);
            }

            // Notify others about agent leaving
            if ($client['user_type'] === 'agent') {
                $this->broadcastToChannel(self::CHANNEL_AGENT, self::MSG_AGENT_LEFT, [
                    'agent_id' => $client['user_id'],
                    'timestamp' => date('c')
                ]);
            }

            unset($this->clients[$clientId]);

            $this->logger && $this->logger->info('WebSocket client disconnected', [
                'client_id' => $clientId,
                'user_id' => $client['user_id']
            ]);
        }
    }

    /**
     * Handle incoming WebSocket message
     */
    public function handleMessage($conn, $message)
    {
        try {
            $data = json_decode($message, true);
            if (!$data || !isset($data['type'])) {
                $this->sendError($conn, 'Invalid message format');
                return;
            }

            $clientId = spl_object_hash($conn);
            $client = $this->clients[$clientId] ?? null;

            if (!$client) {
                $this->sendError($conn, 'Client not found');
                return;
            }

            switch ($data['type']) {
                case 'subscribe':
                    $this->handleSubscribe($client, $data);
                    break;
                case 'unsubscribe':
                    $this->handleUnsubscribe($client, $data);
                    break;
                case 'ping':
                    $this->handlePing($client);
                    break;
                case 'typing_start':
                    $this->handleTypingStart($client, $data);
                    break;
                case 'typing_stop':
                    $this->handleTypingStop($client, $data);
                    break;
                case 'message':
                    $this->handleChatMessage($client, $data);
                    break;
                default:
                    $this->sendError($conn, 'Unknown message type: ' . $data['type']);
            }

        } catch (\Exception $e) {
            $this->sendError($conn, 'Message processing failed: ' . $e->getMessage());
            $this->logger && $this->logger->error('WebSocket message processing failed: ' . $e->getMessage());
        }
    }

    /**
     * Handle subscription request
     */
    private function handleSubscribe($client, $data)
    {
        if (!isset($data['channel']) || !isset($data['id'])) {
            $this->sendError($client['connection'], 'Missing channel or id for subscription');
            return;
        }

        $channel = $data['channel'];
        $id = $data['id'];

        // Validate subscription permissions
        if (!$this->canSubscribe($client, $channel, $id)) {
            $this->sendError($client['connection'], 'Subscription not allowed');
            return;
        }

        $this->subscribe($client, $channel, $id);

        $this->sendMessage($client['connection'], 'subscribed', [
            'channel' => $channel,
            'id' => $id,
            'timestamp' => date('c')
        ]);
    }

    /**
     * Handle unsubscription request
     */
    private function handleUnsubscribe($client, $data)
    {
        if (!isset($data['channel']) || !isset($data['id'])) {
            $this->sendError($client['connection'], 'Missing channel or id for unsubscription');
            return;
        }

        $this->unsubscribe(spl_object_hash($client['connection']), $data['channel'], $data['id']);

        $this->sendMessage($client['connection'], 'unsubscribed', [
            'channel' => $data['channel'],
            'id' => $data['id'],
            'timestamp' => date('c')
        ]);
    }

    /**
     * Handle ping message
     */
    private function handlePing($client)
    {
        $clientId = spl_object_hash($client['connection']);
        $this->clients[$clientId]['last_ping'] = time();

        $this->sendMessage($client['connection'], self::MSG_PONG, [
            'timestamp' => date('c')
        ]);
    }

    /**
     * Handle typing start
     */
    private function handleTypingStart($client, $data)
    {
        if (!isset($data['ticket_id'])) {
            return;
        }

        $this->broadcastToTicket($data['ticket_id'], self::MSG_TYPING_START, [
            'user_id' => $client['user_id'],
            'user_type' => $client['user_type'],
            'timestamp' => date('c')
        ], spl_object_hash($client['connection']));
    }

    /**
     * Handle typing stop
     */
    private function handleTypingStop($client, $data)
    {
        if (!isset($data['ticket_id'])) {
            return;
        }

        $this->broadcastToTicket($data['ticket_id'], self::MSG_TYPING_STOP, [
            'user_id' => $client['user_id'],
            'user_type' => $client['user_type'],
            'timestamp' => date('c')
        ], spl_object_hash($client['connection']));
    }

    /**
     * Handle chat message
     */
    private function handleChatMessage($client, $data)
    {
        if (!isset($data['ticket_id']) || !isset($data['message'])) {
            $this->sendError($client['connection'], 'Missing ticket_id or message');
            return;
        }

        // Validate ticket access
        if (!$this->validateTicketAccess($client['user_id'], $data['ticket_id'])) {
            $this->sendError($client['connection'], 'Access denied');
            return;
        }

        // Save message to database
        $messageId = $this->saveMessage($data['ticket_id'], $client['user_id'], $data['message'], $data['is_internal'] ?? false);

        if (!$messageId) {
            $this->sendError($client['connection'], 'Failed to save message');
            return;
        }

        // Broadcast message to ticket subscribers
        $this->broadcastToTicket($data['ticket_id'], self::MSG_MESSAGE_ADDED, [
            'message_id' => $messageId,
            'ticket_id' => $data['ticket_id'],
            'user_id' => $client['user_id'],
            'user_type' => $client['user_type'],
            'message' => $data['message'],
            'is_internal' => $data['is_internal'] ?? false,
            'timestamp' => date('c')
        ]);

        // Update ticket last activity
        $this->updateTicketActivity($data['ticket_id']);
    }

    /**
     * Subscribe client to a channel
     */
    private function subscribe($client, $channel, $id)
    {
        $clientId = spl_object_hash($client['connection']);

        // Add to client subscriptions
        $this->clients[$clientId]['subscriptions'][] = [
            'channel' => $channel,
            'id' => $id
        ];

        // Add to channel subscriptions
        switch ($channel) {
            case self::CHANNEL_TICKET:
                if (!isset($this->ticketSubscriptions[$id])) {
                    $this->ticketSubscriptions[$id] = [];
                }
                $this->ticketSubscriptions[$id][] = $clientId;
                break;
            case self::CHANNEL_USER:
                if (!isset($this->userSubscriptions[$id])) {
                    $this->userSubscriptions[$id] = [];
                }
                $this->userSubscriptions[$id][] = $clientId;
                break;
        }
    }

    /**
     * Unsubscribe client from a channel
     */
    private function unsubscribe($clientId, $channel, $id)
    {
        // Remove from client subscriptions
        if (isset($this->clients[$clientId])) {
            $this->clients[$clientId]['subscriptions'] = array_filter(
                $this->clients[$clientId]['subscriptions'],
                function($sub) use ($channel, $id) {
                    return !($sub['channel'] === $channel && $sub['id'] == $id);
                }
            );
        }

        // Remove from channel subscriptions
        switch ($channel) {
            case self::CHANNEL_TICKET:
                if (isset($this->ticketSubscriptions[$id])) {
                    $this->ticketSubscriptions[$id] = array_filter(
                        $this->ticketSubscriptions[$id],
                        function($cid) use ($clientId) {
                            return $cid !== $clientId;
                        }
                    );
                }
                break;
            case self::CHANNEL_USER:
                if (isset($this->userSubscriptions[$id])) {
                    $this->userSubscriptions[$id] = array_filter(
                        $this->userSubscriptions[$id],
                        function($cid) use ($clientId) {
                            return $cid !== $clientId;
                        }
                    );
                }
                break;
        }
    }

    /**
     * Check if client can subscribe to channel
     */
    private function canSubscribe($client, $channel, $id)
    {
        switch ($channel) {
            case self::CHANNEL_TICKET:
                return $this->validateTicketAccess($client['user_id'], $id);
            case self::CHANNEL_USER:
                return $client['user_id'] == $id || $this->isAgentOrAdmin($client['user_id']);
            case self::CHANNEL_AGENT:
                return $client['user_type'] === 'agent' || $client['user_type'] === 'admin';
            case self::CHANNEL_ADMIN:
                return $client['user_type'] === 'admin';
            default:
                return false;
        }
    }

    /**
     * Broadcast message to ticket subscribers
     */
    public function broadcastToTicket($ticketId, $messageType, $data, $excludeClientId = null)
    {
        if (!isset($this->ticketSubscriptions[$ticketId])) {
            return;
        }

        foreach ($this->ticketSubscriptions[$ticketId] as $clientId) {
            if ($clientId === $excludeClientId) {
                continue;
            }

            if (isset($this->clients[$clientId])) {
                $this->sendMessage($this->clients[$clientId]['connection'], $messageType, $data);
            }
        }
    }

    /**
     * Broadcast message to user subscribers
     */
    public function broadcastToUser($userId, $messageType, $data, $excludeClientId = null)
    {
        if (!isset($this->userSubscriptions[$userId])) {
            return;
        }

        foreach ($this->userSubscriptions[$userId] as $clientId) {
            if ($clientId === $excludeClientId) {
                continue;
            }

            if (isset($this->clients[$clientId])) {
                $this->sendMessage($this->clients[$clientId]['connection'], $messageType, $data);
            }
        }
    }

    /**
     * Broadcast message to channel
     */
    public function broadcastToChannel($channel, $messageType, $data, $excludeClientId = null)
    {
        foreach ($this->clients as $clientId => $client) {
            if ($clientId === $excludeClientId) {
                continue;
            }

            if ($this->canSubscribe($client, $channel, null)) {
                $this->sendMessage($client['connection'], $messageType, $data);
            }
        }
    }

    /**
     * Send message to specific connection
     */
    private function sendMessage($conn, $type, $data)
    {
        $message = json_encode([
            'type' => $type,
            'data' => $data,
            'timestamp' => date('c')
        ]);

        try {
            $conn->send($message);
        } catch (\Exception $e) {
            $this->logger && $this->logger->error('Failed to send WebSocket message: ' . $e->getMessage());
        }
    }

    /**
     * Send error message
     */
    private function sendError($conn, $message)
    {
        $this->sendMessage($conn, 'error', ['message' => $message]);
    }

    /**
     * Notify about ticket creation
     */
    public function notifyTicketCreated($ticketId, $ticketData)
    {
        $this->broadcastToChannel(self::CHANNEL_AGENT, self::MSG_TICKET_CREATED, [
            'ticket_id' => $ticketId,
            'ticket' => $ticketData,
            'timestamp' => date('c')
        ]);

        // Notify ticket creator
        $this->broadcastToUser($ticketData['user_id'], self::MSG_TICKET_CREATED, [
            'ticket_id' => $ticketId,
            'ticket' => $ticketData,
            'timestamp' => date('c')
        ]);
    }

    /**
     * Notify about ticket update
     */
    public function notifyTicketUpdated($ticketId, $changes, $updatedBy)
    {
        $this->broadcastToTicket($ticketId, self::MSG_TICKET_UPDATED, [
            'ticket_id' => $ticketId,
            'changes' => $changes,
            'updated_by' => $updatedBy,
            'timestamp' => date('c')
        ]);
    }

    /**
     * Notify about ticket assignment
     */
    public function notifyTicketAssigned($ticketId, $agentId, $assignedBy)
    {
        $this->broadcastToTicket($ticketId, self::MSG_TICKET_ASSIGNED, [
            'ticket_id' => $ticketId,
            'agent_id' => $agentId,
            'assigned_by' => $assignedBy,
            'timestamp' => date('c')
        ]);

        // Notify agent
        $this->broadcastToUser($agentId, self::MSG_TICKET_ASSIGNED, [
            'ticket_id' => $ticketId,
            'assigned_by' => $assignedBy,
            'timestamp' => date('c')
        ]);
    }

    /**
     * Notify about status change
     */
    public function notifyStatusChanged($ticketId, $oldStatus, $newStatus, $changedBy)
    {
        $this->broadcastToTicket($ticketId, self::MSG_STATUS_CHANGED, [
            'ticket_id' => $ticketId,
            'old_status' => $oldStatus,
            'new_status' => $newStatus,
            'changed_by' => $changedBy,
            'timestamp' => date('c')
        ]);
    }

    /**
     * Notify about priority change
     */
    public function notifyPriorityChanged($ticketId, $oldPriority, $newPriority, $changedBy)
    {
        $this->broadcastToTicket($ticketId, self::MSG_PRIORITY_CHANGED, [
            'ticket_id' => $ticketId,
            'old_priority' => $oldPriority,
            'new_priority' => $newPriority,
            'changed_by' => $changedBy,
            'timestamp' => date('c')
        ]);
    }

    /**
     * Notify about escalation
     */
    public function notifyEscalationTriggered($ticketId, $escalationLevel, $reason)
    {
        $this->broadcastToTicket($ticketId, self::MSG_ESCALATION_TRIGGERED, [
            'ticket_id' => $ticketId,
            'escalation_level' => $escalationLevel,
            'reason' => $reason,
            'timestamp' => date('c')
        ]);

        // Notify supervisors
        $this->broadcastToChannel(self::CHANNEL_AGENT, self::MSG_ESCALATION_TRIGGERED, [
            'ticket_id' => $ticketId,
            'escalation_level' => $escalationLevel,
            'reason' => $reason,
            'timestamp' => date('c')
        ]);
    }

    /**
     * Save message to database
     */
    private function saveMessage($ticketId, $userId, $message, $isInternal = false)
    {
        try {
            $stmt = $this->db->prepare("
                INSERT INTO support_ticket_messages (
                    ticket_id, user_id, message, message_type, is_internal, created_at
                ) VALUES (?, ?, ?, 'message', ?, NOW())
                RETURNING id
            ");

            $stmt->execute([$ticketId, $userId, $message, $isInternal]);
            return $stmt->fetchColumn();

        } catch (\Exception $e) {
            $this->logger && $this->logger->error('Failed to save message: ' . $e->getMessage());
            return false;
        }
    }

    /**
     * Update ticket last activity
     */
    private function updateTicketActivity($ticketId)
    {
        try {
            $stmt = $this->db->prepare("
                UPDATE support_tickets
                SET last_activity_at = NOW(), updated_at = NOW()
                WHERE id = ?
            ");
            $stmt->execute([$ticketId]);
        } catch (\Exception $e) {
            $this->logger && $this->logger->error('Failed to update ticket activity: ' . $e->getMessage());
        }
    }

    /**
     * Validate ticket access
     */
    private function validateTicketAccess($userId, $ticketId)
    {
        try {
            $stmt = $this->db->prepare("
                SELECT user_id, assigned_agent_id
                FROM support_tickets
                WHERE id = ?
            ");
            $stmt->execute([$ticketId]);
            $ticket = $stmt->fetch();

            if (!$ticket) {
                return false;
            }

            // User owns ticket, is assigned agent, or is admin/agent
            return $ticket['user_id'] == $userId ||
                   $ticket['assigned_agent_id'] == $userId ||
                   $this->isAgentOrAdmin($userId);

        } catch (\Exception $e) {
            return false;
        }
    }

    /**
     * Check if user is agent or admin
     */
    private function isAgentOrAdmin($userId)
    {
        try {
            $stmt = $this->db->prepare("
                SELECT COUNT(*) as count
                FROM user_roles ur
                JOIN roles r ON ur.role_id = r.id
                WHERE ur.user_id = ? AND r.name IN ('support_agent', 'support_supervisor', 'support_admin', 'admin')
            ");
            $stmt->execute([$userId]);
            return $stmt->fetch()['count'] > 0;
        } catch (\Exception $e) {
            return false;
        }
    }

    /**
     * Clean up inactive connections
     */
    public function cleanupInactiveConnections($maxIdleTime = 300)
    {
        $now = time();
        $removed = 0;

        foreach ($this->clients as $clientId => $client) {
            if (($now - $client['last_ping']) > $maxIdleTime) {
                $this->handleDisconnection($client['connection']);
                $removed++;
            }
        }

        if ($removed > 0) {
            $this->logger && $this->logger->info('Cleaned up inactive connections', ['removed' => $removed]);
        }

        return $removed;
    }

    /**
     * Get connection statistics
     */
    public function getConnectionStats()
    {
        $stats = [
            'total_connections' => count($this->clients),
            'agent_connections' => 0,
            'user_connections' => 0,
            'admin_connections' => 0,
            'ticket_subscriptions' => count($this->ticketSubscriptions),
            'user_subscriptions' => count($this->userSubscriptions)
        ];

        foreach ($this->clients as $client) {
            switch ($client['user_type']) {
                case 'agent':
                    $stats['agent_connections']++;
                    break;
                case 'admin':
                    $stats['admin_connections']++;
                    break;
                default:
                    $stats['user_connections']++;
            }
        }

        return $stats;
    }

    /**
     * Broadcast system message
     */
    public function broadcastSystemMessage($message, $target = 'all')
    {
        switch ($target) {
            case 'agents':
                $this->broadcastToChannel(self::CHANNEL_AGENT, 'system_message', ['message' => $message]);
                break;
            case 'admins':
                $this->broadcastToChannel(self::CHANNEL_ADMIN, 'system_message', ['message' => $message]);
                break;
            case 'all':
            default:
                foreach ($this->clients as $client) {
                    $this->sendMessage($client['connection'], 'system_message', ['message' => $message]);
                }
                break;
        }
    }

    /**
     * Get client information
     */
    public function getClientInfo($clientId)
    {
        return $this->clients[$clientId] ?? null;
    }

    /**
     * Get all clients
     */
    public function getAllClients()
    {
        return $this->clients;
    }

    /**
     * Get ticket subscribers
     */
    public function getTicketSubscribers($ticketId)
    {
        return $this->ticketSubscriptions[$ticketId] ?? [];
    }

    /**
     * Get user subscribers
     */
    public function getUserSubscribers($userId)
    {
        return $this->userSubscriptions[$userId] ?? [];
    }
}
