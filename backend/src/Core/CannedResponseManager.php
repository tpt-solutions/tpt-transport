<?php

namespace TPT\Core;

/**
 * Canned Response Manager
 * Manages pre-built responses and templates for support agents
 */
class CannedResponseManager
{
    private $db;
    private $logger;

    // Response types
    const TYPE_GREETING = 'greeting';
    const TYPE_CLOSING = 'closing';
    const TYPE_COMMON_ISSUE = 'common_issue';
    const TYPE_ESCALATION = 'escalation';
    const TYPE_FOLLOW_UP = 'follow_up';
    const TYPE_APOLOGY = 'apology';
    const TYPE_THANK_YOU = 'thank_you';

    // Response categories
    const CATEGORY_GENERAL = 'general';
    const CATEGORY_TECHNICAL = 'technical';
    const CATEGORY_BILLING = 'billing';
    const CATEGORY_ACCOUNT = 'account';
    const CATEGORY_FEATURE = 'feature';

    public function __construct($db, $logger = null)
    {
        $this->db = $db;
        $this->logger = $logger;
    }

    /**
     * Create a new canned response
     *
     * @param array $responseData Response data
     * @return array Result of creation
     */
    public function createResponse($responseData)
    {
        try {
            // Validate response data
            $validationRules = [
                'title' => 'required|max:255',
                'content' => 'required',
                'type' => 'required|in:greeting,closing,common_issue,escalation,follow_up,apology,thank_you',
                'category' => 'required|in:general,technical,billing,account,feature',
                'author_id' => 'required|numeric',
                'is_active' => 'boolean',
                'tags' => 'array'
            ];

            $validator = new Validator();
            $validation = $validator->validate($responseData, $validationRules);
            if (!$validation) {
                return ['success' => false, 'message' => 'Validation failed', 'errors' => $validator->errors()];
            }

            $this->db->beginTransaction();

            // Create response
            $stmt = $this->db->prepare("
                INSERT INTO canned_responses (
                    title, content, type, category, author_id, is_active,
                    created_at, updated_at
                ) VALUES (?, ?, ?, ?, ?, ?, NOW(), NOW())
                RETURNING id
            ");

            $stmt->execute([
                $responseData['title'],
                $responseData['content'],
                $responseData['type'],
                $responseData['category'],
                $responseData['author_id'],
                $responseData['is_active'] ?? true
            ]);

            $responseId = $stmt->fetchColumn();

            // Add tags if provided
            if (!empty($responseData['tags'])) {
                $this->addResponseTags($responseId, $responseData['tags']);
            }

            // Add usage statistics record
            $stmt = $this->db->prepare("
                INSERT INTO canned_response_usage (response_id, usage_count, created_at)
                VALUES (?, 0, NOW())
            ");
            $stmt->execute([$responseId]);

            $this->db->commit();

            // Log response creation
            $this->logger && $this->logger->info('Canned response created', [
                'response_id' => $responseId,
                'title' => $responseData['title'],
                'author_id' => $responseData['author_id']
            ]);

            return [
                'success' => true,
                'message' => 'Canned response created successfully',
                'response_id' => $responseId
            ];

        } catch (\Exception $e) {
            $this->db->rollBack();
            $this->logger && $this->logger->error('Response creation failed: ' . $e->getMessage());
            return ['success' => false, 'message' => 'Failed to create canned response: ' . $e->getMessage()];
        }
    }

    /**
     * Get canned responses with filtering
     *
     * @param array $filters Filters to apply
     * @param int $userId User requesting responses (for permission check)
     * @return array Filtered responses
     */
    public function getResponses($filters = [], $userId = null)
    {
        try {
            $whereConditions = ['cr.is_active = true'];
            $params = [];

            // Add filters
            if (!empty($filters['type'])) {
                $whereConditions[] = "cr.type = ?";
                $params[] = $filters['type'];
            }

            if (!empty($filters['category'])) {
                $whereConditions[] = "cr.category = ?";
                $params[] = $filters['category'];
            }

            if (!empty($filters['search'])) {
                $whereConditions[] = "(cr.title ILIKE ? OR cr.content ILIKE ?)";
                $params[] = "%{$filters['search']}%";
                $params[] = "%{$filters['search']}%";
            }

            if (!empty($filters['tags'])) {
                $whereConditions[] = "cr.id IN (
                    SELECT crt.response_id
                    FROM canned_response_tags crt
                    JOIN canned_response_tag_relations crtr ON crt.id = crtr.tag_id
                    WHERE crt.name = ?
                )";
                $params[] = $filters['tags'];
            }

            $whereClause = implode(" AND ", $whereConditions);

            // Add ordering
            $orderBy = $filters['order_by'] ?? 'usage_count';
            $orderDirection = $filters['order_direction'] ?? 'DESC';
            $validOrderFields = ['created_at', 'updated_at', 'usage_count', 'title'];

            if (!in_array($orderBy, $validOrderFields)) {
                $orderBy = 'usage_count';
            }

            // Add pagination
            $limit = $filters['limit'] ?? 50;
            $offset = $filters['offset'] ?? 0;

            $stmt = $this->db->prepare("
                SELECT
                    cr.*,
                    u.name as author_name,
                    COALESCE(cru.usage_count, 0) as usage_count,
                    COALESCE(cru.last_used_at, NULL) as last_used_at
                FROM canned_responses cr
                LEFT JOIN users u ON cr.author_id = u.id
                LEFT JOIN canned_response_usage cru ON cr.id = cru.response_id
                WHERE {$whereClause}
                ORDER BY {$orderBy} {$orderDirection}
                LIMIT ? OFFSET ?
            ");

            $params[] = $limit;
            $params[] = $offset;
            $stmt->execute($params);
            $responses = $stmt->fetchAll();

            // Get total count
            $countStmt = $this->db->prepare("
                SELECT COUNT(*) as total
                FROM canned_responses cr
                WHERE {$whereClause}
            ");
            $countStmt->execute(array_slice($params, 0, -2)); // Remove limit and offset
            $totalCount = $countStmt->fetch()['total'];

            // Enrich responses with tags
            foreach ($responses as &$response) {
                $response['tags'] = $this->getResponseTags($response['id']);
            }

            return [
                'success' => true,
                'responses' => $responses,
                'total_count' => $totalCount,
                'limit' => $limit,
                'offset' => $offset,
                'has_more' => ($offset + $limit) < $totalCount
            ];

        } catch (\Exception $e) {
            $this->logger && $this->logger->error('Get responses failed: ' . $e->getMessage());
            return ['success' => false, 'message' => 'Failed to get canned responses'];
        }
    }

    /**
     * Get response by ID
     *
     * @param int $responseId Response ID
     * @param int $userId User requesting response
     * @return array|null Response data or null if not found
     */
    public function getResponse($responseId, $userId = null)
    {
        try {
            $stmt = $this->db->prepare("
                SELECT
                    cr.*,
                    u.name as author_name,
                    u.email as author_email,
                    COALESCE(cru.usage_count, 0) as usage_count,
                    COALESCE(cru.last_used_at, NULL) as last_used_at
                FROM canned_responses cr
                LEFT JOIN users u ON cr.author_id = u.id
                LEFT JOIN canned_response_usage cru ON cr.id = cru.response_id
                WHERE cr.id = ? AND cr.is_active = true
            ");

            $stmt->execute([$responseId]);
            $response = $stmt->fetch();

            if (!$response) {
                return null;
            }

            // Add tags
            $response['tags'] = $this->getResponseTags($responseId);

            return $response;

        } catch (\Exception $e) {
            $this->logger && $this->logger->error('Get response failed: ' . $e->getMessage());
            return null;
        }
    }

    /**
     * Use a canned response (increment usage count)
     *
     * @param int $responseId Response ID
     * @param int $userId User using the response
     * @param int $ticketId Ticket ID (optional)
     * @return array Result of usage
     */
    public function useResponse($responseId, $userId, $ticketId = null)
    {
        try {
            $this->db->beginTransaction();

            // Update usage count
            $stmt = $this->db->prepare("
                INSERT INTO canned_response_usage (response_id, usage_count, last_used_at)
                VALUES (?, 1, NOW())
                ON CONFLICT (response_id) DO UPDATE SET
                    usage_count = canned_response_usage.usage_count + 1,
                    last_used_at = NOW()
            ");
            $stmt->execute([$responseId]);

            // Log usage if ticket ID provided
            if ($ticketId) {
                $stmt = $this->db->prepare("
                    INSERT INTO canned_response_logs (
                        response_id, user_id, ticket_id, used_at
                    ) VALUES (?, ?, ?, NOW())
                ");
                $stmt->execute([$responseId, $userId, $ticketId]);
            }

            $this->db->commit();

            return [
                'success' => true,
                'message' => 'Response usage recorded'
            ];

        } catch (\Exception $e) {
            $this->db->rollBack();
            $this->logger && $this->logger->error('Response usage failed: ' . $e->getMessage());
            return ['success' => false, 'message' => 'Failed to record response usage'];
        }
    }

    /**
     * Get suggested responses for a ticket
     *
     * @param int $ticketId Ticket ID
     * @param int $userId User requesting suggestions
     * @return array Suggested responses
     */
    public function getSuggestedResponses($ticketId, $userId)
    {
        try {
            // Get ticket details
            $stmt = $this->db->prepare("
                SELECT st.category_id, st.priority, st.status, sc.name as category_name
                FROM support_tickets st
                LEFT JOIN support_categories sc ON st.category_id = sc.id
                WHERE st.id = ?
            ");
            $stmt->execute([$ticketId]);
            $ticket = $stmt->fetch();

            if (!$ticket) {
                return ['success' => false, 'message' => 'Ticket not found'];
            }

            // Get responses based on ticket category and type
            $stmt = $this->db->prepare("
                SELECT
                    cr.*,
                    u.name as author_name,
                    COALESCE(cru.usage_count, 0) as usage_count
                FROM canned_responses cr
                LEFT JOIN users u ON cr.author_id = u.id
                LEFT JOIN canned_response_usage cru ON cr.id = cru.response_id
                WHERE cr.is_active = true
                    AND cr.category = ?
                    AND cr.type IN ('common_issue', 'greeting', 'closing')
                ORDER BY cru.usage_count DESC, cr.created_at DESC
                LIMIT 10
            ");

            // Map ticket category to response category
            $categoryMapping = [
                1 => self::CATEGORY_GENERAL,    // General Inquiry
                2 => self::CATEGORY_TECHNICAL,  // Technical Support
                3 => self::CATEGORY_BILLING,    // Billing & Payments
                4 => self::CATEGORY_ACCOUNT,    // Account Issues
                5 => self::CATEGORY_FEATURE,    // Feature Requests
                6 => self::CATEGORY_TECHNICAL,  // Mobile App
                7 => self::CATEGORY_TECHNICAL,  // Web Platform
                8 => self::CATEGORY_TECHNICAL   // API Integration
            ];

            $responseCategory = $categoryMapping[$ticket['category_id']] ?? self::CATEGORY_GENERAL;
            $stmt->execute([$responseCategory]);
            $responses = $stmt->fetchAll();

            // Enrich responses with tags
            foreach ($responses as &$response) {
                $response['tags'] = $this->getResponseTags($response['id']);
            }

            return [
                'success' => true,
                'responses' => $responses,
                'ticket_category' => $ticket['category_name']
            ];

        } catch (\Exception $e) {
            $this->logger && $this->logger->error('Get suggested responses failed: ' . $e->getMessage());
            return ['success' => false, 'message' => 'Failed to get suggested responses'];
        }
    }

    /**
     * Create response templates for common scenarios
     *
     * @return array Result of template creation
     */
    public function createDefaultTemplates()
    {
        try {
            $templates = $this->getDefaultTemplates();
            $created = 0;

            foreach ($templates as $template) {
                $result = $this->createResponse($template);
                if ($result['success']) {
                    $created++;
                }
            }

            return [
                'success' => true,
                'message' => "Created {$created} default templates",
                'templates_created' => $created
            ];

        } catch (\Exception $e) {
            $this->logger && $this->logger->error('Create default templates failed: ' . $e->getMessage());
            return ['success' => false, 'message' => 'Failed to create default templates'];
        }
    }

    /**
     * Get default response templates
     *
     * @return array Default templates
     */
    private function getDefaultTemplates()
    {
        return [
            // Greetings
            [
                'title' => 'Standard Greeting',
                'content' => 'Hello! Thank you for contacting TPT Transport support. I\'m here to help you with your inquiry.',
                'type' => self::TYPE_GREETING,
                'category' => self::CATEGORY_GENERAL,
                'author_id' => 1,
                'tags' => ['greeting', 'standard']
            ],
            [
                'title' => 'Urgent Issue Greeting',
                'content' => 'Hello! I understand this is urgent and I\'ll prioritize helping you right away. Thank you for your patience.',
                'type' => self::TYPE_GREETING,
                'category' => self::CATEGORY_GENERAL,
                'author_id' => 1,
                'tags' => ['greeting', 'urgent']
            ],

            // Technical Support
            [
                'title' => 'App Not Loading',
                'content' => 'I\'m sorry to hear you\'re having trouble with the app. Let\'s try some troubleshooting steps:\n\n1. Please try force closing the app and reopening it\n2. Check your internet connection\n3. Clear the app cache\n4. Try restarting your device\n\nIf these steps don\'t resolve the issue, please let me know what device and operating system you\'re using.',
                'type' => self::TYPE_COMMON_ISSUE,
                'category' => self::CATEGORY_TECHNICAL,
                'author_id' => 1,
                'tags' => ['technical', 'app', 'loading']
            ],
            [
                'title' => 'QR Code Not Scanning',
                'content' => 'I apologize for the inconvenience with QR code scanning. Here are some tips that usually help:\n\n1. Ensure the QR code is well-lit and not blurry\n2. Hold your device steady about 6-8 inches from the code\n3. Clean your camera lens\n4. Try adjusting the angle slightly\n\nIf you\'re still having issues, you can also enter the code manually or contact your driver directly.',
                'type' => self::TYPE_COMMON_ISSUE,
                'category' => self::CATEGORY_TECHNICAL,
                'author_id' => 1,
                'tags' => ['technical', 'qr', 'scanning']
            ],

            // Billing Support
            [
                'title' => 'Payment Not Processed',
                'content' => 'I\'m sorry for the delay in processing your payment. This can sometimes happen due to:\n\n1. Temporary connection issues\n2. Bank processing delays\n3. Card verification requirements\n\nYour payment should process within 24 hours. I\'ll monitor this and follow up if needed. In the meantime, you can continue using your existing balance.',
                'type' => self::TYPE_COMMON_ISSUE,
                'category' => self::CATEGORY_BILLING,
                'author_id' => 1,
                'tags' => ['billing', 'payment', 'processing']
            ],
            [
                'title' => 'Refund Request',
                'content' => 'Thank you for bringing this to our attention. I\'ve initiated a refund for the amount in question. Refunds typically process within 3-5 business days and will appear on your original payment method.\n\nYou\'ll receive a confirmation email once the refund is processed. Please let me know if you have any questions.',
                'type' => self::TYPE_COMMON_ISSUE,
                'category' => self::CATEGORY_BILLING,
                'author_id' => 1,
                'tags' => ['billing', 'refund', 'processing']
            ],

            // Account Support
            [
                'title' => 'Password Reset',
                'content' => 'I\'ve sent a password reset link to your registered email address. Please check your inbox (and spam folder) for an email from TPT Transport.\n\nThe reset link will expire in 24 hours for security reasons. If you don\'t receive the email, please let me know and I can resend it.',
                'type' => self::TYPE_COMMON_ISSUE,
                'category' => self::CATEGORY_ACCOUNT,
                'author_id' => 1,
                'tags' => ['account', 'password', 'reset']
            ],
            [
                'title' => 'Account Verification',
                'content' => 'To verify your account, we need some additional information. This helps us ensure the security of your account and comply with regulations.\n\nPlease provide:\n1. A photo of your ID\n2. Your date of birth\n3. Your residential address\n\nOnce verified, you\'ll have full access to all TPT Transport features.',
                'type' => self::TYPE_COMMON_ISSUE,
                'category' => self::CATEGORY_ACCOUNT,
                'author_id' => 1,
                'tags' => ['account', 'verification', 'security']
            ],

            // Closings
            [
                'title' => 'Standard Closing',
                'content' => 'Thank you for contacting TPT Transport support. If you have any other questions or concerns, please don\'t hesitate to reach out. We\'re here to help!\n\nBest regards,\nTPT Transport Support Team',
                'type' => self::TYPE_CLOSING,
                'category' => self::CATEGORY_GENERAL,
                'author_id' => 1,
                'tags' => ['closing', 'standard']
            ],
            [
                'title' => 'Resolution Closing',
                'content' => 'I\'m glad we were able to resolve your issue! Your feedback helps us improve our service. If you experience any similar issues in the future, please don\'t hesitate to contact us again.\n\nThank you for choosing TPT Transport!\n\nBest regards,\nTPT Transport Support Team',
                'type' => self::TYPE_CLOSING,
                'category' => self::CATEGORY_GENERAL,
                'author_id' => 1,
                'tags' => ['closing', 'resolution']
            ],

            // Escalation
            [
                'title' => 'Escalation Notice',
                'content' => 'I\'ve escalated your ticket to our senior support team for immediate attention. They have more specialized expertise to handle complex issues like yours.\n\nYou should hear back from them within the next 2 hours. I apologize for any inconvenience this may cause and appreciate your patience.',
                'type' => self::TYPE_ESCALATION,
                'category' => self::CATEGORY_GENERAL,
                'author_id' => 1,
                'tags' => ['escalation', 'senior', 'urgent']
            ],

            // Apologies
            [
                'title' => 'Service Interruption Apology',
                'content' => 'I sincerely apologize for the service interruption you experienced. We understand how frustrating this can be, especially when you\'re trying to travel.\n\nOur technical team is working diligently to resolve this issue. We appreciate your patience and understanding during this time.',
                'type' => self::TYPE_APOLOGY,
                'category' => self::CATEGORY_TECHNICAL,
                'author_id' => 1,
                'tags' => ['apology', 'interruption', 'technical']
            ],

            // Thank You
            [
                'title' => 'Feedback Thank You',
                'content' => 'Thank you for taking the time to provide feedback about your experience with TPT Transport. Your input is invaluable in helping us improve our service.\n\nWe read every piece of feedback carefully and use it to make our platform better for everyone.',
                'type' => self::TYPE_THANK_YOU,
                'category' => self::CATEGORY_GENERAL,
                'author_id' => 1,
                'tags' => ['thank_you', 'feedback', 'appreciation']
            ]
        ];
    }

    /**
     * Get response usage statistics
     *
     * @param string $dateFrom Start date
     * @param string $dateTo End date
     * @return array Usage statistics
     */
    public function getUsageStatistics($dateFrom, $dateTo)
    {
        try {
            $stats = [];

            // Overall usage
            $stmt = $this->db->prepare("
                SELECT
                    COUNT(*) as total_usage,
                    COUNT(DISTINCT response_id) as unique_responses_used,
                    COUNT(DISTINCT user_id) as active_users
                FROM canned_response_logs
                WHERE used_at BETWEEN ? AND ?
            ");

            $stmt->execute([$dateFrom, $dateTo]);
            $stats['overall_usage'] = $stmt->fetch();

            // Most used responses
            $stmt = $this->db->prepare("
                SELECT
                    cr.title,
                    cr.type,
                    cr.category,
                    COUNT(crl.id) as usage_count
                FROM canned_responses cr
                JOIN canned_response_logs crl ON cr.id = crl.response_id
                WHERE crl.used_at BETWEEN ? AND ?
                GROUP BY cr.id, cr.title, cr.type, cr.category
                ORDER BY usage_count DESC
                LIMIT 10
            ");

            $stmt->execute([$dateFrom, $dateTo]);
            $stats['most_used_responses'] = $stmt->fetchAll();

            // Usage by category
            $stmt = $this->db->prepare("
                SELECT
                    cr.category,
                    COUNT(crl.id) as usage_count
                FROM canned_responses cr
                JOIN canned_response_logs crl ON cr.id = crl.response_id
                WHERE crl.used_at BETWEEN ? AND ?
                GROUP BY cr.category
                ORDER BY usage_count DESC
            ");

            $stmt->execute([$dateFrom, $dateTo]);
            $stats['usage_by_category'] = $stmt->fetchAll();

            // Usage by type
            $stmt = $this->db->prepare("
                SELECT
                    cr.type,
                    COUNT(crl.id) as usage_count
                FROM canned_responses cr
                JOIN canned_response_logs crl ON cr.id = crl.response_id
                WHERE crl.used_at BETWEEN ? AND ?
                GROUP BY cr.type
                ORDER BY usage_count DESC
            ");

            $stmt->execute([$dateFrom, $dateTo]);
            $stats['usage_by_type'] = $stmt->fetchAll();

            return [
                'success' => true,
                'period' => ['from' => $dateFrom, 'to' => $dateTo],
                'statistics' => $stats
            ];

        } catch (\Exception $e) {
            $this->logger && $this->logger->error('Usage statistics failed: ' . $e->getMessage());
            return ['success' => false, 'message' => 'Failed to get usage statistics'];
        }
    }

    // Private helper methods

    private function addResponseTags($responseId, $tags)
    {
        foreach ($tags as $tagName) {
            // Get or create tag
            $tagId = $this->getOrCreateTag($tagName);

            // Link tag to response
            $stmt = $this->db->prepare("
                INSERT INTO canned_response_tag_relations (response_id, tag_id)
                VALUES (?, ?)
                ON CONFLICT (response_id, tag_id) DO NOTHING
            ");
            $stmt->execute([$responseId, $tagId]);
        }
    }

    private function getResponseTags($responseId)
    {
        $stmt = $this->db->prepare("
            SELECT crt.name
            FROM canned_response_tags crt
            JOIN canned_response_tag_relations crtr ON crt.id = crtr.tag_id
            WHERE crtr.response_id = ?
            ORDER BY crt.name
        ");

        $stmt->execute([$responseId]);
        return $stmt->fetchAll(\PDO::FETCH_COLUMN);
    }

    private function getOrCreateTag($tagName)
    {
        // Try to find existing tag
        $stmt = $this->db->prepare("SELECT id FROM canned_response_tags WHERE name = ?");
        $stmt->execute([$tagName]);
        $tag = $stmt->fetch();

        if ($tag) {
            return $tag['id'];
        }

        // Create new tag
        $stmt = $this->db->prepare("INSERT INTO canned_response_tags (name) VALUES (?) RETURNING id");
        $stmt->execute([$tagName]);
        return $stmt->fetchColumn();
    }
}
