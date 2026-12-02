<?php

namespace TPT\Core;

/**
 * Multi-Channel Support Integration
 * Handles email and chat integration for support tickets
 */
class MultiChannelSupportIntegration
{
    private $db;
    private $logger;
    private $ticketManager;

    // Channel types
    const CHANNEL_EMAIL = 'email';
    const CHANNEL_CHAT = 'chat';
    const CHANNEL_WEB_WIDGET = 'web_widget';
    const CHANNEL_MOBILE_APP = 'mobile_app';
    const CHANNEL_SOCIAL_MEDIA = 'social_media';
    const CHANNEL_PHONE = 'phone';

    // Email providers
    const EMAIL_PROVIDER_SMTP = 'smtp';
    const EMAIL_PROVIDER_SENDGRID = 'sendgrid';
    const EMAIL_PROVIDER_MAILGUN = 'mailgun';
    const EMAIL_PROVIDER_SES = 'ses';

    // Chat providers
    const CHAT_PROVIDER_INTERCOM = 'intercom';
    const CHAT_PROVIDER_ZENDESK = 'zendesk';
    const CHAT_PROVIDER_FRESHCHAT = 'freshchat';
    const CHAT_PROVIDER_CUSTOM = 'custom';

    // Message types
    const MESSAGE_TYPE_INCOMING = 'incoming';
    const MESSAGE_TYPE_OUTGOING = 'outgoing';
    const MESSAGE_TYPE_SYSTEM = 'system';

    public function __construct($db, $logger = null)
    {
        $this->db = $db;
        $this->logger = $logger;
        $this->ticketManager = new SupportTicketManager($db, $logger);
    }

    /**
     * Process incoming email and create/update ticket
     *
     * @param array $emailData Email data
     * @return array Result of processing
     */
    public function processIncomingEmail($emailData)
    {
        try {
            // Validate email data
            $validationRules = [
                'from' => 'required|email',
                'to' => 'required|email',
                'subject' => 'required',
                'body' => 'required',
                'message_id' => 'required',
                'thread_id' => 'string'
            ];

            $validator = new Validator();
            $validation = $validator->validate($emailData, $validationRules);
            if (!$validation) {
                return ['success' => false, 'message' => 'Invalid email data', 'errors' => $validator->errors()];
            }

            $this->db->beginTransaction();

            // Check if this is a reply to an existing ticket
            $existingTicket = $this->findTicketByEmailThread($emailData['thread_id'] ?? $emailData['message_id']);

            if ($existingTicket) {
                // Add message to existing ticket
                $result = $this->addEmailMessageToTicket($existingTicket['id'], $emailData, self::MESSAGE_TYPE_INCOMING);
            } else {
                // Create new ticket from email
                $result = $this->createTicketFromEmail($emailData);
            }

            if ($result['success']) {
                $this->db->commit();

                // Log email processing
                $this->logger && $this->logger->info('Email processed successfully', [
                    'message_id' => $emailData['message_id'],
                    'from' => $emailData['from'],
                    'ticket_id' => $result['ticket_id'] ?? null
                ]);

                return $result;
            } else {
                $this->db->rollBack();
                return $result;
            }

        } catch (\Exception $e) {
            $this->db->rollBack();
            $this->logger && $this->logger->error('Email processing failed: ' . $e->getMessage());
            return ['success' => false, 'message' => 'Failed to process email: ' . $e->getMessage()];
        }
    }

    /**
     * Send email response for ticket
     *
     * @param int $ticketId Ticket ID
     * @param string $message Message content
     * @param int $userId User sending the message
     * @param array $options Additional options
     * @return array Result of sending
     */
    public function sendEmailResponse($ticketId, $message, $userId, $options = [])
    {
        try {
            // Get ticket details
            $ticket = $this->getTicketWithEmailDetails($ticketId);
            if (!$ticket) {
                return ['success' => false, 'message' => 'Ticket not found'];
            }

            // Add message to ticket
            $messageResult = $this->ticketManager->addMessage($ticketId, $message, $userId, false, [
                'channel' => self::CHANNEL_EMAIL,
                'message_type' => self::MESSAGE_TYPE_OUTGOING
            ]);

            if (!$messageResult['success']) {
                return $messageResult;
            }

            // Prepare email data
            $emailData = [
                'to' => $ticket['customer_email'],
                'subject' => $this->generateEmailSubject($ticket),
                'body' => $this->formatEmailBody($message, $ticket, $options),
                'from' => $this->getSupportEmailAddress(),
                'reply_to' => $this->generateReplyToAddress($ticketId),
                'thread_id' => $ticket['email_thread_id'] ?? $this->generateThreadId($ticketId),
                'message_id' => $this->generateMessageId($ticketId, $messageResult['message_id'])
            ];

            // Send email
            $sendResult = $this->sendEmail($emailData);

            if ($sendResult['success']) {
                // Update ticket with email thread info
                $this->updateTicketEmailThread($ticketId, $emailData['thread_id']);

                // Log email sent
                $this->logger && $this->logger->info('Email response sent', [
                    'ticket_id' => $ticketId,
                    'to' => $emailData['to'],
                    'message_id' => $emailData['message_id']
                ]);

                return [
                    'success' => true,
                    'message' => 'Email sent successfully',
                    'email_data' => $emailData
                ];
            } else {
                return $sendResult;
            }

        } catch (\Exception $e) {
            $this->logger && $this->logger->error('Email sending failed: ' . $e->getMessage());
            return ['success' => false, 'message' => 'Failed to send email: ' . $e->getMessage()];
        }
    }

    /**
     * Process incoming chat message
     *
     * @param array $chatData Chat message data
     * @return array Result of processing
     */
    public function processIncomingChatMessage($chatData)
    {
        try {
            // Validate chat data
            $validationRules = [
                'visitor_id' => 'required',
                'message' => 'required',
                'channel' => 'required|in:intercom,zendesk,freshchat,custom',
                'conversation_id' => 'required',
                'timestamp' => 'required'
            ];

            $validator = new Validator();
            $validation = $validator->validate($chatData, $validationRules);
            if (!$validation) {
                return ['success' => false, 'message' => 'Invalid chat data', 'errors' => $validator->errors()];
            }

            $this->db->beginTransaction();

            // Check if conversation exists
            $existingTicket = $this->findTicketByConversationId($chatData['conversation_id'], $chatData['channel']);

            if ($existingTicket) {
                // Add message to existing ticket
                $result = $this->addChatMessageToTicket($existingTicket['id'], $chatData, self::MESSAGE_TYPE_INCOMING);
            } else {
                // Create new ticket from chat
                $result = $this->createTicketFromChat($chatData);
            }

            if ($result['success']) {
                $this->db->commit();

                // Log chat message processing
                $this->logger && $this->logger->info('Chat message processed', [
                    'conversation_id' => $chatData['conversation_id'],
                    'channel' => $chatData['channel'],
                    'ticket_id' => $result['ticket_id'] ?? null
                ]);

                return $result;
            } else {
                $this->db->rollBack();
                return $result;
            }

        } catch (\Exception $e) {
            $this->db->rollBack();
            $this->logger && $this->logger->error('Chat message processing failed: ' . $e->getMessage());
            return ['success' => false, 'message' => 'Failed to process chat message: ' . $e->getMessage()];
        }
    }

    /**
     * Send chat response
     *
     * @param int $ticketId Ticket ID
     * @param string $message Message content
     * @param int $userId User sending the message
     * @return array Result of sending
     */
    public function sendChatResponse($ticketId, $message, $userId)
    {
        try {
            // Get ticket details
            $ticket = $this->getTicketWithChatDetails($ticketId);
            if (!$ticket) {
                return ['success' => false, 'message' => 'Ticket not found'];
            }

            // Add message to ticket
            $messageResult = $this->ticketManager->addMessage($ticketId, $message, $userId, false, [
                'channel' => self::CHANNEL_CHAT,
                'message_type' => self::MESSAGE_TYPE_OUTGOING
            ]);

            if (!$messageResult['success']) {
                return $messageResult;
            }

            // Send message via chat provider
            $chatResult = $this->sendChatMessage($ticket, $message);

            if ($chatResult['success']) {
                // Log chat response
                $this->logger && $this->logger->info('Chat response sent', [
                    'ticket_id' => $ticketId,
                    'conversation_id' => $ticket['conversation_id'],
                    'channel' => $ticket['channel']
                ]);

                return [
                    'success' => true,
                    'message' => 'Chat message sent successfully'
                ];
            } else {
                return $chatResult;
            }

        } catch (\Exception $e) {
            $this->logger && $this->logger->error('Chat response failed: ' . $e->getMessage());
            return ['success' => false, 'message' => 'Failed to send chat response: ' . $e->getMessage()];
        }
    }

    /**
     * Configure email provider settings
     *
     * @param array $config Configuration data
     * @return array Result of configuration
     */
    public function configureEmailProvider($config)
    {
        try {
            $validationRules = [
                'provider' => 'required|in:smtp,sendgrid,mailgun,ses',
                'settings' => 'required|array'
            ];

            $validator = new Validator();
            $validation = $validator->validate($config, $validationRules);
            if (!$validation) {
                return ['success' => false, 'message' => 'Invalid configuration', 'errors' => $validator->errors()];
            }

            // Validate provider-specific settings
            $providerValidation = $this->validateProviderSettings($config['provider'], $config['settings']);
            if (!$providerValidation['valid']) {
                return ['success' => false, 'message' => $providerValidation['message']];
            }

            // Save configuration
            $stmt = $this->db->prepare("
                INSERT INTO support_channel_config (channel_type, provider, settings, updated_at)
                VALUES (?, ?, ?, NOW())
                ON CONFLICT (channel_type) DO UPDATE SET
                    provider = EXCLUDED.provider,
                    settings = EXCLUDED.settings,
                    updated_at = NOW()
            ");

            $stmt->execute([
                self::CHANNEL_EMAIL,
                $config['provider'],
                json_encode($config['settings'])
            ]);

            // Log configuration change
            $this->logger && $this->logger->info('Email provider configured', [
                'provider' => $config['provider']
            ]);

            return [
                'success' => true,
                'message' => 'Email provider configured successfully'
            ];

        } catch (\Exception $e) {
            $this->logger && $this->logger->error('Email provider configuration failed: ' . $e->getMessage());
            return ['success' => false, 'message' => 'Failed to configure email provider'];
        }
    }

    /**
     * Configure chat provider settings
     *
     * @param array $config Configuration data
     * @return array Result of configuration
     */
    public function configureChatProvider($config)
    {
        try {
            $validationRules = [
                'provider' => 'required|in:intercom,zendesk,freshchat,custom',
                'settings' => 'required|array'
            ];

            $validator = new Validator();
            $validation = $validator->validate($config, $validationRules);
            if (!$validation) {
                return ['success' => false, 'message' => 'Invalid configuration', 'errors' => $validator->errors()];
            }

            // Save configuration
            $stmt = $this->db->prepare("
                INSERT INTO support_channel_config (channel_type, provider, settings, updated_at)
                VALUES (?, ?, ?, NOW())
                ON CONFLICT (channel_type) DO UPDATE SET
                    provider = EXCLUDED.provider,
                    settings = EXCLUDED.settings,
                    updated_at = NOW()
            ");

            $stmt->execute([
                self::CHANNEL_CHAT,
                $config['provider'],
                json_encode($config['settings'])
            ]);

            // Log configuration change
            $this->logger && $this->logger->info('Chat provider configured', [
                'provider' => $config['provider']
            ]);

            return [
                'success' => true,
                'message' => 'Chat provider configured successfully'
            ];

        } catch (\Exception $e) {
            $this->logger && $this->logger->error('Chat provider configuration failed: ' . $e->getMessage());
            return ['success' => false, 'message' => 'Failed to configure chat provider'];
        }
    }

    /**
     * Get channel configuration
     *
     * @param string $channelType Channel type
     * @return array Configuration data
     */
    public function getChannelConfig($channelType)
    {
        try {
            $stmt = $this->db->prepare("
                SELECT * FROM support_channel_config
                WHERE channel_type = ?
            ");

            $stmt->execute([$channelType]);
            $config = $stmt->fetch();

            if ($config) {
                $config['settings'] = json_decode($config['settings'], true);
                return [
                    'success' => true,
                    'config' => $config
                ];
            } else {
                return [
                    'success' => false,
                    'message' => 'Configuration not found'
                ];
            }

        } catch (\Exception $e) {
            $this->logger && $this->logger->error('Get channel config failed: ' . $e->getMessage());
            return ['success' => false, 'message' => 'Failed to get channel configuration'];
        }
    }

    /**
     * Get channel statistics
     *
     * @param string $channelType Channel type
     * @param string $dateFrom Start date
     * @param string $dateTo End date
     * @return array Channel statistics
     */
    public function getChannelStatistics($channelType, $dateFrom, $dateTo)
    {
        try {
            $stats = [];

            // Messages by channel
            $stmt = $this->db->prepare("
                SELECT
                    COUNT(*) as total_messages,
                    COUNT(CASE WHEN message_type = 'incoming' THEN 1 END) as incoming_messages,
                    COUNT(CASE WHEN message_type = 'outgoing' THEN 1 END) as outgoing_messages
                FROM support_ticket_messages stm
                JOIN support_tickets st ON stm.ticket_id = st.id
                WHERE st.channel = ? AND stm.created_at BETWEEN ? AND ?
            ");

            $stmt->execute([$channelType, $dateFrom, $dateTo]);
            $stats['messages'] = $stmt->fetch();

            // Tickets by channel
            $stmt = $this->db->prepare("
                SELECT
                    COUNT(*) as total_tickets,
                    COUNT(CASE WHEN status = 'resolved' THEN 1 END) as resolved_tickets,
                    COUNT(CASE WHEN status = 'closed' THEN 1 END) as closed_tickets
                FROM support_tickets
                WHERE channel = ? AND created_at BETWEEN ? AND ?
            ");

            $stmt->execute([$channelType, $dateFrom, $dateTo]);
            $stats['tickets'] = $stmt->fetch();

            // Response times
            $stmt = $this->db->prepare("
                SELECT
                    AVG(EXTRACT(EPOCH FROM (first_response_at - st.created_at))/60) as avg_response_time_minutes,
                    MIN(EXTRACT(EPOCH FROM (first_response_at - st.created_at))/60) as min_response_time_minutes,
                    MAX(EXTRACT(EPOCH FROM (first_response_at - st.created_at))/60) as max_response_time_minutes
                FROM support_tickets st
                WHERE st.channel = ? AND st.first_response_at IS NOT NULL
                    AND st.created_at BETWEEN ? AND ?
            ");

            $stmt->execute([$channelType, $dateFrom, $dateTo]);
            $stats['response_times'] = $stmt->fetch();

            return [
                'success' => true,
                'period' => ['from' => $dateFrom, 'to' => $dateTo],
                'channel' => $channelType,
                'statistics' => $stats
            ];

        } catch (\Exception $e) {
            $this->logger && $this->logger->error('Channel statistics failed: ' . $e->getMessage());
            return ['success' => false, 'message' => 'Failed to get channel statistics'];
        }
    }

    // Private helper methods

    private function findTicketByEmailThread($threadId)
    {
        if (!$threadId) {
            return null;
        }

        $stmt = $this->db->prepare("
            SELECT st.* FROM support_tickets st
            WHERE st.email_thread_id = ? OR st.email_message_id = ?
            ORDER BY st.created_at DESC
            LIMIT 1
        ");

        $stmt->execute([$threadId, $threadId]);
        return $stmt->fetch();
    }

    private function findTicketByConversationId($conversationId, $channel)
    {
        $stmt = $this->db->prepare("
            SELECT st.* FROM support_tickets st
            WHERE st.conversation_id = ? AND st.channel = ?
            ORDER BY st.created_at DESC
            LIMIT 1
        ");

        $stmt->execute([$conversationId, $channel]);
        return $stmt->fetch();
    }

    private function createTicketFromEmail($emailData)
    {
        // Find or create user
        $userId = $this->findOrCreateUserFromEmail($emailData['from']);

        // Determine category based on email content
        $categoryId = $this->determineCategoryFromEmail($emailData);

        // Create ticket
        $ticketData = [
            'user_id' => $userId,
            'subject' => $emailData['subject'],
            'description' => $emailData['body'],
            'category_id' => $categoryId,
            'priority' => $this->determinePriorityFromEmail($emailData),
            'channel' => self::CHANNEL_EMAIL,
            'email_from' => $emailData['from'],
            'email_thread_id' => $emailData['thread_id'] ?? $emailData['message_id'],
            'email_message_id' => $emailData['message_id']
        ];

        $result = $this->ticketManager->createTicket($ticketData);

        if ($result['success']) {
            // Add initial message
            $this->addEmailMessageToTicket($result['ticket_id'], $emailData, self::MESSAGE_TYPE_INCOMING);
        }

        return $result;
    }

    private function createTicketFromChat($chatData)
    {
        // Find or create user
        $userId = $this->findOrCreateUserFromChat($chatData);

        // Create ticket
        $ticketData = [
            'user_id' => $userId,
            'subject' => $this->extractSubjectFromChat($chatData),
            'description' => $chatData['message'],
            'category_id' => 1, // Default category
            'priority' => 'normal',
            'channel' => self::CHANNEL_CHAT,
            'conversation_id' => $chatData['conversation_id'],
            'chat_provider' => $chatData['channel']
        ];

        $result = $this->ticketManager->createTicket($ticketData);

        if ($result['success']) {
            // Add initial message
            $this->addChatMessageToTicket($result['ticket_id'], $chatData, self::MESSAGE_TYPE_INCOMING);
        }

        return $result;
    }

    private function addEmailMessageToTicket($ticketId, $emailData, $messageType)
    {
        return $this->ticketManager->addMessage($ticketId, $emailData['body'], null, false, [
            'channel' => self::CHANNEL_EMAIL,
            'message_type' => $messageType,
            'email_from' => $emailData['from'],
            'email_message_id' => $emailData['message_id']
        ]);
    }

    private function addChatMessageToTicket($ticketId, $chatData, $messageType)
    {
        return $this->ticketManager->addMessage($ticketId, $chatData['message'], null, false, [
            'channel' => self::CHANNEL_CHAT,
            'message_type' => $messageType,
            'conversation_id' => $chatData['conversation_id'],
            'visitor_id' => $chatData['visitor_id']
        ]);
    }

    private function findOrCreateUserFromEmail($email)
    {
        // Check if user exists
        $stmt = $this->db->prepare("SELECT id FROM users WHERE email = ?");
        $stmt->execute([$email]);
        $user = $stmt->fetch();

        if ($user) {
            return $user['id'];
        }

        // Create new user
        $stmt = $this->db->prepare("
            INSERT INTO users (email, name, created_at, updated_at)
            VALUES (?, ?, NOW(), NOW())
            RETURNING id
        ");

        $name = $this->extractNameFromEmail($email);
        $stmt->execute([$email, $name]);

        return $stmt->fetchColumn();
    }

    private function findOrCreateUserFromChat($chatData)
    {
        // This would integrate with chat provider to get user details
        // For now, create anonymous user
        $stmt = $this->db->prepare("
            INSERT INTO users (name, created_at, updated_at)
            VALUES (?, NOW(), NOW())
            RETURNING id
        ");

        $name = 'Chat User ' . $chatData['visitor_id'];
        $stmt->execute([$name]);

        return $stmt->fetchColumn();
    }

    private function sendEmail($emailData)
    {
        // Get email configuration
        $config = $this->getChannelConfig(self::CHANNEL_EMAIL);

        if (!$config['success']) {
            return ['success' => false, 'message' => 'Email provider not configured'];
        }

        // Send email based on provider
        switch ($config['config']['provider']) {
            case self::EMAIL_PROVIDER_SMTP:
                return $this->sendViaSMTP($emailData, $config['config']['settings']);
            case self::EMAIL_PROVIDER_SENDGRID:
                return $this->sendViaSendGrid($emailData, $config['config']['settings']);
            case self::EMAIL_PROVIDER_MAILGUN:
                return $this->sendViaMailgun($emailData, $config['config']['settings']);
            case self::EMAIL_PROVIDER_SES:
                return $this->sendViaSES($emailData, $config['config']['settings']);
            default:
                return ['success' => false, 'message' => 'Unsupported email provider'];
        }
    }

    private function sendChatMessage($ticket, $message)
    {
        // Get chat configuration
        $config = $this->getChannelConfig(self::CHANNEL_CHAT);

        if (!$config['success']) {
            return ['success' => false, 'message' => 'Chat provider not configured'];
        }

        // Send message based on provider
        switch ($config['config']['provider']) {
            case self::CHAT_PROVIDER_INTERCOM:
                return $this->sendViaIntercom($ticket, $message, $config['config']['settings']);
            case self::CHAT_PROVIDER_ZENDESK:
                return $this->sendViaZendesk($ticket, $message, $config['config']['settings']);
            case self::CHAT_PROVIDER_FRESHCHAT:
                return $this->sendViaFreshchat($ticket, $message, $config['config']['settings']);
            default:
                return ['success' => false, 'message' => 'Unsupported chat provider'];
        }
    }

    // Placeholder methods for email providers
    private function sendViaSMTP($emailData, $settings) {
        // Implement SMTP sending logic
        return ['success' => true, 'message' => 'Email sent via SMTP'];
    }

    private function sendViaSendGrid($emailData, $settings) {
        // Implement SendGrid API logic
        return ['success' => true, 'message' => 'Email sent via SendGrid'];
    }

    private function sendViaMailgun($emailData, $settings) {
        // Implement Mailgun API logic
        return ['success' => true, 'message' => 'Email sent via Mailgun'];
    }

    private function sendViaSES($emailData, $settings) {
        // Implement AWS SES logic
        return ['success' => true, 'message' => 'Email sent via SES'];
    }

    // Placeholder methods for chat providers
    private function sendViaIntercom($ticket, $message, $settings) {
        // Implement Intercom API logic
        return ['success' => true, 'message' => 'Message sent via Intercom'];
    }

    private function sendViaZendesk($ticket, $message, $settings) {
        // Implement Zendesk API logic
        return ['success' => true, 'message' => 'Message sent via Zendesk'];
    }

    private function sendViaFreshchat($ticket, $message, $settings) {
        // Implement Freshchat API logic
        return ['success' => true, 'message' => 'Message sent via Freshchat'];
    }

    private function validateProviderSettings($provider, $settings)
    {
        // Basic validation - in real implementation, this would be more comprehensive
        switch ($provider) {
            case self::EMAIL_PROVIDER_SMTP:
                return isset($settings['host'], $settings['username'], $settings['password']) ?
                    ['valid' => true] : ['valid' => false, 'message' => 'SMTP settings incomplete'];
            case self::EMAIL_PROVIDER_SENDGRID:
                return isset($settings['api_key']) ?
                    ['valid' => true] : ['valid' => false, 'message' => 'SendGrid API key missing'];
            default:
                return ['valid' => true];
        }
    }

    private function generateEmailSubject($ticket)
    {
        return "Re: [Ticket #{$ticket['id']}] {$ticket['subject']}";
    }

    private function formatEmailBody($message, $ticket, $options)
    {
        $template = $options['template'] ?? 'default';

        switch ($template) {
            case 'resolution':
                return $this->formatResolutionEmail($message, $ticket);
            case 'follow_up':
                return $this->formatFollowUpEmail($message, $ticket);
            default:
                return $this->formatDefaultEmail($message, $ticket);
        }
    }

    private function formatDefaultEmail($message, $ticket)
    {
        return "
Dear Customer,

{$message}

Best regards,
TPT Transport Support Team

---
Ticket ID: {$ticket['id']}
Subject: {$ticket['subject']}
";
    }

    private function formatResolutionEmail($message, $ticket)
    {
        return "
Dear Customer,

We're pleased to inform you that your ticket has been resolved.

{$message}

If you have any further questions or concerns, please don't hesitate to contact us.

Best regards,
TPT Transport Support Team

---
Ticket ID: {$ticket['id']}
Status: Resolved
";
    }

    private function formatFollowUpEmail($message, $ticket)
    {
        return "
Dear Customer,

We're following up on your support ticket.

{$message}

Best regards,
TPT Transport Support Team

---
Ticket ID: {$ticket['id']}
";
    }

    private function getSupportEmailAddress()
    {
        return 'support@tpt-transport.com';
    }

    private function generateReplyToAddress($ticketId)
    {
        return "ticket+{$ticketId}@tpt-transport.com";
    }

    private function generateThreadId($ticketId)
    {
        return "ticket-{$ticketId}@tpt-transport.com";
    }

    private function generateMessageId($ticketId, $messageId)
    {
        return "msg-{$messageId}@ticket-{$ticketId}@tpt-transport.com";
    }

    private function updateTicketEmailThread($ticketId, $threadId)
    {
        $stmt = $this->db->prepare("
            UPDATE support_tickets
            SET email_thread_id = ?, updated_at = NOW()
            WHERE id = ?
        ");

        $stmt->execute([$threadId, $ticketId]);
    }

    private function getTicketWithEmailDetails($ticketId)
    {
        $stmt = $this->db->prepare("
            SELECT st.*, u.email as customer_email
            FROM support_tickets st
            LEFT JOIN users u ON st.user_id = u.id
            WHERE st.id = ?
        ");

        $stmt->execute([$ticketId]);
        return $stmt->fetch();
    }

    private function getTicketWithChatDetails($ticketId)
    {
        $stmt = $this->db->prepare("
            SELECT st.*, st.conversation_id, st.channel
            FROM support_tickets st
            WHERE st.id = ?
        ");

        $stmt->execute([$ticketId]);
        return $stmt->fetch();
    }

    private function extractNameFromEmail($email)
    {
        $name = strstr($email, '@', true);
        return ucwords(str_replace(['.', '_', '-'], ' ', $name));
    }

    private function extractSubjectFromChat($chatData)
    {
        // Extract first few words from message as subject
        $words = explode(' ', $chatData['message']);
        $subject = implode(' ', array_slice($words, 0, 5));
        return strlen($subject) > 50 ? substr($subject, 0, 47) . '...' : $subject;
    }

    private function determineCategoryFromEmail($emailData)
    {
        // Simple keyword-based categorization
        $content = strtolower($emailData['subject'] . ' ' . $emailData['body']);

        if (strpos($content, 'payment') !== false || strpos($content, 'billing') !== false) {
            return 3; // Billing & Payments
        } elseif (strpos($content, 'login') !== false || strpos($content, 'password') !== false) {
            return 4; // Account Issues
        } elseif (strpos($content, 'app') !== false || strpos($content, 'mobile') !== false) {
            return 6; // Mobile App
        }

        return 1; // General Inquiry
    }

    private function determinePriorityFromEmail($emailData)
    {
        $content = strtolower($emailData['subject'] . ' ' . $emailData['body']);

        if (strpos($content, 'urgent') !== false || strpos($content, 'emergency') !== false) {
            return 'urgent';
        } elseif (strpos($content, 'important') !== false || strpos($content, 'asap') !== false) {
            return 'high';
        }

        return 'normal';
    }

    /**
     * Get supported channel types
     */
    public function getSupportedChannels()
    {
        return [
            self::CHANNEL_EMAIL => 'Email',
            self::CHANNEL_CHAT => 'Chat',
            self::CHANNEL_WEB_WIDGET => 'Web Widget',
            self::CHANNEL_MOBILE_APP => 'Mobile App',
            self::CHANNEL_SOCIAL_MEDIA => 'Social Media',
            self::CHANNEL_PHONE => 'Phone'
        ];
    }

    /**
     * Get supported email providers
     */
    public function getSupportedEmailProviders()
    {
        return [
            self::EMAIL_PROVIDER_SMTP => 'SMTP',
            self::EMAIL_PROVIDER_SENDGRID => 'SendGrid',
            self::EMAIL_PROVIDER_MAILGUN => 'Mailgun',
            self::EMAIL_PROVIDER_SES => 'Amazon SES'
        ];
    }

    /**
     * Get supported chat providers
     */
    public function getSupportedChatProviders()
    {
        return [
            self::CHAT_PROVIDER_INTERCOM => 'Intercom',
            self::CHAT_PROVIDER_ZENDESK => 'Zendesk',
            self::CHAT_PROVIDER_FRESHCHAT => 'Freshchat',
            self::CHAT_PROVIDER_CUSTOM => 'Custom'
        ];
    }
}
