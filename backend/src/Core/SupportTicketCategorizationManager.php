<?php

namespace TPT\Core;

/**
 * Support Ticket Categorization Manager
 * Handles ticket categorization, tagging, and organization features
 */
class SupportTicketCategorizationManager
{
    private $db;
    private $logger;

    // Categorization types
    const CATEGORY_TYPE_PRIMARY = 'primary';
    const CATEGORY_TYPE_SECONDARY = 'secondary';
    const CATEGORY_TYPE_AUTO = 'auto';

    // Tag types
    const TAG_TYPE_SYSTEM = 'system';
    const TAG_TYPE_USER = 'user';
    const TAG_TYPE_AUTO = 'auto';

    // Auto-categorization rules
    const RULE_KEYWORD_MATCH = 'keyword_match';
    const RULE_PATTERN_MATCH = 'pattern_match';
    const RULE_PRIORITY_BASED = 'priority_based';
    const RULE_USER_BASED = 'user_based';
    const RULE_CONTENT_ANALYSIS = 'content_analysis';

    public function __construct($db, $logger = null)
    {
        $this->db = $db;
        $this->logger = $logger;
    }

    /**
     * Create a new category
     *
     * @param array $categoryData Category data
     * @return array Result of creation
     */
    public function createCategory($categoryData)
    {
        try {
            // Validate category data
            $validationRules = [
                'name' => 'required|string|max:100',
                'description' => 'string|max:500',
                'parent_id' => 'numeric|nullable',
                'color' => 'string|regex:/^#[a-fA-F0-9]{6}$/',
                'icon' => 'string|max:50',
                'is_active' => 'boolean',
                'sort_order' => 'numeric',
                'auto_assign_rules' => 'array'
            ];

            $validator = new Validator();
            $validation = $validator->validate($categoryData, $validationRules);
            if (!$validation) {
                return ['success' => false, 'message' => 'Validation failed', 'errors' => $validator->errors()];
            }

            $this->db->beginTransaction();

            // Create category
            $stmt = $this->db->prepare("
                INSERT INTO support_categories (
                    name, description, parent_id, color, icon,
                    is_active, sort_order, auto_assign_rules, created_at, updated_at
                ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, NOW(), NOW())
                RETURNING id
            ");

            $stmt->execute([
                $categoryData['name'],
                $categoryData['description'] ?? null,
                $categoryData['parent_id'] ?? null,
                $categoryData['color'] ?? '#007bff',
                $categoryData['icon'] ?? null,
                $categoryData['is_active'] ?? true,
                $categoryData['sort_order'] ?? 0,
                json_encode($categoryData['auto_assign_rules'] ?? [])
            ]);

            $categoryId = $stmt->fetchColumn();

            $this->db->commit();

            // Log category creation
            $this->logger && $this->logger->info('Support category created', [
                'category_id' => $categoryId,
                'name' => $categoryData['name']
            ]);

            return [
                'success' => true,
                'message' => 'Category created successfully',
                'category_id' => $categoryId
            ];

        } catch (\Exception $e) {
            $this->db->rollBack();
            $this->logger && $this->logger->error('Category creation failed: ' . $e->getMessage());
            return ['success' => false, 'message' => 'Failed to create category: ' . $e->getMessage()];
        }
    }

    /**
     * Create a new tag
     *
     * @param array $tagData Tag data
     * @return array Result of creation
     */
    public function createTag($tagData)
    {
        try {
            // Validate tag data
            $validationRules = [
                'name' => 'required|string|max:50',
                'description' => 'string|max:200',
                'color' => 'string|regex:/^#[a-fA-F0-9]{6}$/',
                'tag_type' => 'required|in:system,user,auto',
                'is_active' => 'boolean',
                'usage_count' => 'numeric'
            ];

            $validator = new Validator();
            $validation = $validator->validate($tagData, $validationRules);
            if (!$validation) {
                return ['success' => false, 'message' => 'Validation failed', 'errors' => $validator->errors()];
            }

            $stmt = $this->db->prepare("
                INSERT INTO support_tags (
                    name, description, color, tag_type, is_active, usage_count, created_at
                ) VALUES (?, ?, ?, ?, ?, ?, NOW())
                ON CONFLICT (name) DO UPDATE SET
                    description = EXCLUDED.description,
                    color = EXCLUDED.color,
                    is_active = EXCLUDED.is_active
                RETURNING id
            ");

            $stmt->execute([
                $tagData['name'],
                $tagData['description'] ?? null,
                $tagData['color'] ?? '#6c757d',
                $tagData['tag_type'],
                $tagData['is_active'] ?? true,
                $tagData['usage_count'] ?? 0
            ]);

            $tagId = $stmt->fetchColumn();

            return [
                'success' => true,
                'message' => 'Tag created successfully',
                'tag_id' => $tagId
            ];

        } catch (\Exception $e) {
            $this->logger && $this->logger->error('Tag creation failed: ' . $e->getMessage());
            return ['success' => false, 'message' => 'Failed to create tag: ' . $e->getMessage()];
        }
    }

    /**
     * Categorize a ticket
     *
     * @param int $ticketId Ticket ID
     * @param int $categoryId Category ID
     * @param string $categorizationType Type of categorization
     * @param int $userId User performing categorization
     * @return array Result of categorization
     */
    public function categorizeTicket($ticketId, $categoryId, $categorizationType = self::CATEGORY_TYPE_USER, $userId = null)
    {
        try {
            $this->db->beginTransaction();

            // Update ticket category
            $stmt = $this->db->prepare("
                UPDATE support_tickets
                SET category_id = ?, categorization_type = ?, categorized_at = NOW(), categorized_by = ?
                WHERE id = ?
            ");

            $stmt->execute([$categoryId, $categorizationType, $userId, $ticketId]);

            // Log categorization
            $auditLogger = new SupportAuditLogger($this->db, $this->logger);
            $auditLogger->logTicketUpdate(
                $ticketId,
                ['category_id' => null],
                ['category_id' => $categoryId],
                $userId,
                "Ticket categorized (type: {$categorizationType})"
            );

            $this->db->commit();

            return [
                'success' => true,
                'message' => 'Ticket categorized successfully'
            ];

        } catch (\Exception $e) {
            $this->db->rollBack();
            $this->logger && $this->logger->error('Ticket categorization failed: ' . $e->getMessage());
            return ['success' => false, 'message' => 'Failed to categorize ticket'];
        }
    }

    /**
     * Add tags to a ticket
     *
     * @param int $ticketId Ticket ID
     * @param array $tagIds Array of tag IDs
     * @param int $userId User adding tags
     * @return array Result of tagging
     */
    public function addTagsToTicket($ticketId, $tagIds, $userId = null)
    {
        try {
            $this->db->beginTransaction();

            $addedTags = 0;
            foreach ($tagIds as $tagId) {
                // Check if tag is already assigned
                $stmt = $this->db->prepare("
                    SELECT id FROM support_ticket_tags
                    WHERE ticket_id = ? AND tag_id = ?
                ");

                $stmt->execute([$ticketId, $tagId]);
                if ($stmt->fetch()) {
                    continue; // Tag already assigned
                }

                // Add tag
                $stmt = $this->db->prepare("
                    INSERT INTO support_ticket_tags (
                        ticket_id, tag_id, added_by, added_at
                    ) VALUES (?, ?, ?, NOW())
                ");

                $stmt->execute([$ticketId, $tagId, $userId]);

                // Update tag usage count
                $stmt = $this->db->prepare("
                    UPDATE support_tags
                    SET usage_count = usage_count + 1
                    WHERE id = ?
                ");

                $stmt->execute([$tagId]);
                $addedTags++;
            }

            $this->db->commit();

            // Log tagging
            if ($addedTags > 0) {
                $this->logger && $this->logger->info('Tags added to ticket', [
                    'ticket_id' => $ticketId,
                    'tags_added' => $addedTags,
                    'user_id' => $userId
                ]);
            }

            return [
                'success' => true,
                'message' => "Added {$addedTags} tag(s) to ticket",
                'tags_added' => $addedTags
            ];

        } catch (\Exception $e) {
            $this->db->rollBack();
            $this->logger && $this->logger->error('Tag addition failed: ' . $e->getMessage());
            return ['success' => false, 'message' => 'Failed to add tags to ticket'];
        }
    }

    /**
     * Remove tags from a ticket
     *
     * @param int $ticketId Ticket ID
     * @param array $tagIds Array of tag IDs to remove
     * @param int $userId User removing tags
     * @return array Result of tag removal
     */
    public function removeTagsFromTicket($ticketId, $tagIds, $userId = null)
    {
        try {
            $this->db->beginTransaction();

            $removedTags = 0;
            foreach ($tagIds as $tagId) {
                // Remove tag
                $stmt = $this->db->prepare("
                    DELETE FROM support_ticket_tags
                    WHERE ticket_id = ? AND tag_id = ?
                ");

                $stmt->execute([$ticketId, $tagId]);

                if ($stmt->rowCount() > 0) {
                    // Update tag usage count
                    $stmt = $this->db->prepare("
                        UPDATE support_tags
                        SET usage_count = GREATEST(usage_count - 1, 0)
                        WHERE id = ?
                    ");

                    $stmt->execute([$tagId]);
                    $removedTags++;
                }
            }

            $this->db->commit();

            return [
                'success' => true,
                'message' => "Removed {$removedTags} tag(s) from ticket",
                'tags_removed' => $removedTags
            ];

        } catch (\Exception $e) {
            $this->db->rollBack();
            $this->logger && $this->logger->error('Tag removal failed: ' . $e->getMessage());
            return ['success' => false, 'message' => 'Failed to remove tags from ticket'];
        }
    }

    /**
     * Auto-categorize ticket based on rules
     *
     * @param int $ticketId Ticket ID
     * @return array Auto-categorization result
     */
    public function autoCategorizeTicket($ticketId)
    {
        try {
            // Get ticket details
            $stmt = $this->db->prepare("
                SELECT st.*, u.email as user_email
                FROM support_tickets st
                LEFT JOIN users u ON st.user_id = u.id
                WHERE st.id = ?
            ");

            $stmt->execute([$ticketId]);
            $ticket = $stmt->fetch();

            if (!$ticket) {
                return ['success' => false, 'message' => 'Ticket not found'];
            }

            // Get all active categories with auto-assign rules
            $stmt = $this->db->prepare("
                SELECT * FROM support_categories
                WHERE is_active = true AND auto_assign_rules != '[]'
                ORDER BY sort_order
            ");

            $stmt->execute();
            $categories = $stmt->fetchAll();

            $matchedCategory = null;
            $matchReason = '';

            foreach ($categories as $category) {
                $rules = json_decode($category['auto_assign_rules'], true);

                if ($this->evaluateAutoCategorizationRules($ticket, $rules)) {
                    $matchedCategory = $category;
                    $matchReason = 'Auto-categorization rules matched';
                    break;
                }
            }

            if ($matchedCategory) {
                $result = $this->categorizeTicket(
                    $ticketId,
                    $matchedCategory['id'],
                    self::CATEGORY_TYPE_AUTO
                );

                if ($result['success']) {
                    // Auto-tag based on category
                    $this->autoTagTicket($ticketId, $matchedCategory);

                    return [
                        'success' => true,
                        'message' => 'Ticket auto-categorized successfully',
                        'category_id' => $matchedCategory['id'],
                        'category_name' => $matchedCategory['name'],
                        'match_reason' => $matchReason
                    ];
                }
            }

            return [
                'success' => false,
                'message' => 'No auto-categorization rules matched'
            ];

        } catch (\Exception $e) {
            $this->logger && $this->logger->error('Auto-categorization failed: ' . $e->getMessage());
            return ['success' => false, 'message' => 'Auto-categorization failed'];
        }
    }

    /**
     * Auto-tag ticket based on content analysis
     *
     * @param int $ticketId Ticket ID
     * @return array Auto-tagging result
     */
    public function autoTagTicket($ticketId, $category = null)
    {
        try {
            // Get ticket content
            $stmt = $this->db->prepare("
                SELECT st.subject, st.description,
                       GROUP_CONCAT(stm.message SEPARATOR ' ') as all_messages
                FROM support_tickets st
                LEFT JOIN support_ticket_messages stm ON st.id = stm.ticket_id
                WHERE st.id = ?
                GROUP BY st.id, st.subject, st.description
            ");

            $stmt->execute([$ticketId]);
            $ticket = $stmt->fetch();

            if (!$ticket) {
                return ['success' => false, 'message' => 'Ticket not found'];
            }

            $content = $ticket['subject'] . ' ' . $ticket['description'] . ' ' . ($ticket['all_messages'] ?? '');

            // Get all active auto-tags
            $stmt = $this->db->prepare("
                SELECT * FROM support_tags
                WHERE is_active = true AND tag_type = ?
            ");

            $stmt->execute([self::TAG_TYPE_AUTO]);
            $autoTags = $stmt->fetchAll();

            $tagsToAdd = [];

            foreach ($autoTags as $tag) {
                if ($this->contentMatchesTag($content, $tag)) {
                    $tagsToAdd[] = $tag['id'];
                }
            }

            if (!empty($tagsToAdd)) {
                $result = $this->addTagsToTicket($ticketId, $tagsToAdd, null);

                return [
                    'success' => true,
                    'message' => 'Auto-tagging completed',
                    'tags_added' => $result['tags_added'] ?? 0
                ];
            }

            return [
                'success' => true,
                'message' => 'No auto-tags matched',
                'tags_added' => 0
            ];

        } catch (\Exception $e) {
            $this->logger && $this->logger->error('Auto-tagging failed: ' . $e->getMessage());
            return ['success' => false, 'message' => 'Auto-tagging failed'];
        }
    }

    /**
     * Get ticket categories with hierarchy
     *
     * @param bool $includeInactive Include inactive categories
     * @return array Categories hierarchy
     */
    public function getCategoriesHierarchy($includeInactive = false)
    {
        try {
            $whereClause = $includeInactive ? "" : "WHERE is_active = true";

            $stmt = $this->db->prepare("
                SELECT * FROM support_categories
                {$whereClause}
                ORDER BY sort_order, name
            ");

            $stmt->execute();
            $categories = $stmt->fetchAll();

            // Build hierarchy
            $hierarchy = [];
            $categoryMap = [];

            foreach ($categories as $category) {
                $categoryMap[$category['id']] = $category;
                $categoryMap[$category['id']]['children'] = [];
            }

            foreach ($categories as $category) {
                if ($category['parent_id']) {
                    if (isset($categoryMap[$category['parent_id']])) {
                        $categoryMap[$category['parent_id']]['children'][] = &$categoryMap[$category['id']];
                    }
                } else {
                    $hierarchy[] = &$categoryMap[$category['id']];
                }
            }

            return [
                'success' => true,
                'categories' => $hierarchy,
                'total_categories' => count($categories)
            ];

        } catch (\Exception $e) {
            $this->logger && $this->logger->error('Get categories hierarchy failed: ' . $e->getMessage());
            return ['success' => false, 'message' => 'Failed to get categories hierarchy'];
        }
    }

    /**
     * Get popular tags
     *
     * @param int $limit Number of tags to return
     * @return array Popular tags
     */
    public function getPopularTags($limit = 20)
    {
        try {
            $stmt = $this->db->prepare("
                SELECT st.*, COUNT(stt.ticket_id) as current_usage
                FROM support_tags st
                LEFT JOIN support_ticket_tags stt ON st.id = stt.tag_id
                WHERE st.is_active = true
                GROUP BY st.id
                ORDER BY st.usage_count DESC, current_usage DESC
                LIMIT ?
            ");

            $stmt->execute([$limit]);
            $tags = $stmt->fetchAll();

            return [
                'success' => true,
                'tags' => $tags,
                'total_tags' => count($tags)
            ];

        } catch (\Exception $e) {
            $this->logger && $this->logger->error('Get popular tags failed: ' . $e->getMessage());
            return ['success' => false, 'message' => 'Failed to get popular tags'];
        }
    }

    /**
     * Get tickets by category with statistics
     *
     * @param string $dateFrom Start date
     * @param string $dateTo End date
     * @return array Category statistics
     */
    public function getCategoryStatistics($dateFrom, $dateTo)
    {
        try {
            $stmt = $this->db->prepare("
                SELECT
                    sc.id,
                    sc.name,
                    sc.color,
                    COUNT(st.id) as total_tickets,
                    COUNT(CASE WHEN st.status = 'resolved' THEN 1 END) as resolved_tickets,
                    COUNT(CASE WHEN st.status = 'open' THEN 1 END) as open_tickets,
                    AVG(EXTRACT(EPOCH FROM (st.resolved_at - st.created_at))/3600) as avg_resolution_hours,
                    AVG(EXTRACT(EPOCH FROM (st.first_response_at - st.created_at))/60) as avg_response_minutes
                FROM support_categories sc
                LEFT JOIN support_tickets st ON sc.id = st.category_id
                    AND st.created_at BETWEEN ? AND ?
                WHERE sc.is_active = true
                GROUP BY sc.id, sc.name, sc.color
                ORDER BY total_tickets DESC
            ");

            $stmt->execute([$dateFrom, $dateTo]);
            $stats = $stmt->fetchAll();

            return [
                'success' => true,
                'statistics' => $stats,
                'period' => ['from' => $dateFrom, 'to' => $dateTo],
                'total_categories' => count($stats)
            ];

        } catch (\Exception $e) {
            $this->logger && $this->logger->error('Get category statistics failed: ' . $e->getMessage());
            return ['success' => false, 'message' => 'Failed to get category statistics'];
        }
    }

    /**
     * Search tickets by tags and categories
     *
     * @param array $filters Search filters
     * @return array Search results
     */
    public function searchByTagsAndCategories($filters = [])
    {
        try {
            $whereConditions = [];
            $params = [];

            // Category filter
            if (!empty($filters['category_ids'])) {
                $placeholders = str_repeat('?,', count($filters['category_ids']) - 1) . '?';
                $whereConditions[] = "st.category_id IN ({$placeholders})";
                $params = array_merge($params, $filters['category_ids']);
            }

            // Tag filter
            if (!empty($filters['tag_ids'])) {
                $placeholders = str_repeat('?,', count($filters['tag_ids']) - 1) . '?';
                $whereConditions[] = "st.id IN (
                    SELECT stt.ticket_id FROM support_ticket_tags stt
                    WHERE stt.tag_id IN ({$placeholders})
                )";
                $params = array_merge($params, $filters['tag_ids']);
            }

            // Status filter
            if (!empty($filters['status'])) {
                $whereConditions[] = "st.status = ?";
                $params[] = $filters['status'];
            }

            // Date range filter
            if (!empty($filters['date_from'])) {
                $whereConditions[] = "st.created_at >= ?";
                $params[] = $filters['date_from'];
            }

            if (!empty($filters['date_to'])) {
                $whereConditions[] = "st.created_at <= ?";
                $params[] = $filters['date_to'];
            }

            $whereClause = !empty($whereConditions) ? "WHERE " . implode(" AND ", $whereConditions) : "";

            $stmt = $this->db->prepare("
                SELECT
                    st.*,
                    sc.name as category_name,
                    sc.color as category_color,
                    u.name as user_name,
                    ua.name as agent_name,
                    GROUP_CONCAT(stg.name) as tag_names
                FROM support_tickets st
                LEFT JOIN support_categories sc ON st.category_id = sc.id
                LEFT JOIN users u ON st.user_id = u.id
                LEFT JOIN users ua ON st.assigned_agent_id = ua.id
                LEFT JOIN support_ticket_tags stt ON st.id = stt.ticket_id
                LEFT JOIN support_tags stg ON stt.tag_id = stg.id
                {$whereClause}
                GROUP BY st.id
                ORDER BY st.created_at DESC
                LIMIT ?
            ");

            $params[] = $filters['limit'] ?? 50;
            $stmt->execute($params);
            $tickets = $stmt->fetchAll();

            // Process tag names
            foreach ($tickets as &$ticket) {
                $ticket['tags'] = $ticket['tag_names'] ? explode(',', $ticket['tag_names']) : [];
                unset($ticket['tag_names']);
            }

            return [
                'success' => true,
                'tickets' => $tickets,
                'total_results' => count($tickets)
            ];

        } catch (\Exception $e) {
            $this->logger && $this->logger->error('Search by tags and categories failed: ' . $e->getMessage());
            return ['success' => false, 'message' => 'Search failed'];
        }
    }

    // Private helper methods

    private function evaluateAutoCategorizationRules($ticket, $rules)
    {
        foreach ($rules as $rule) {
            $ruleType = $rule['type'];
            $ruleConfig = $rule['config'];

            switch ($ruleType) {
                case self::RULE_KEYWORD_MATCH:
                    if ($this->evaluateKeywordMatch($ticket, $ruleConfig)) {
                        return true;
                    }
                    break;

                case self::RULE_PATTERN_MATCH:
                    if ($this->evaluatePatternMatch($ticket, $ruleConfig)) {
                        return true;
                    }
                    break;

                case self::RULE_PRIORITY_BASED:
                    if ($this->evaluatePriorityMatch($ticket, $ruleConfig)) {
                        return true;
                    }
                    break;

                case self::RULE_USER_BASED:
                    if ($this->evaluateUserMatch($ticket, $ruleConfig)) {
                        return true;
                    }
                    break;
            }
        }

        return false;
    }

    private function evaluateKeywordMatch($ticket, $config)
    {
        $content = strtolower($ticket['subject'] . ' ' . $ticket['description']);
        $keywords = array_map('strtolower', $config['keywords'] ?? []);

        foreach ($keywords as $keyword) {
            if (strpos($content, $keyword) !== false) {
                return true;
            }
        }

        return false;
    }

    private function evaluatePatternMatch($ticket, $config)
    {
        $content = $ticket['subject'] . ' ' . $ticket['description'];
        $patterns = $config['patterns'] ?? [];

        foreach ($patterns as $pattern) {
            if (preg_match($pattern, $content)) {
                return true;
            }
        }

        return false;
    }

    private function evaluatePriorityMatch($ticket, $config)
    {
        return in_array($ticket['priority'], $config['priorities'] ?? []);
    }

    private function evaluateUserMatch($ticket, $config)
    {
        return in_array($ticket['user_id'], $config['user_ids'] ?? []);
    }

    private function contentMatchesTag($content, $tag)
    {
        $content = strtolower($content);
        $tagName = strtolower($tag['name']);

        // Simple keyword matching - can be enhanced with NLP
        return strpos($content, $tagName) !== false;
    }

    /**
     * Get supported categorization types
     */
    public function getSupportedCategorizationTypes()
    {
        return [
            self::CATEGORY_TYPE_PRIMARY => 'Primary Category',
            self::CATEGORY_TYPE_SECONDARY => 'Secondary Category',
            self::CATEGORY_TYPE_AUTO => 'Auto-Categorized'
        ];
    }

    /**
     * Get supported tag types
     */
    public function getSupportedTagTypes()
    {
        return [
            self::TAG_TYPE_SYSTEM => 'System Tag',
            self::TAG_TYPE_USER => 'User Tag',
            self::TAG_TYPE_AUTO => 'Auto Tag'
        ];
    }

    /**
     * Get supported auto-categorization rules
     */
    public function getSupportedAutoCategorizationRules()
    {
        return [
            self::RULE_KEYWORD_MATCH => 'Keyword Match',
            self::RULE_PATTERN_MATCH => 'Pattern Match',
            self::RULE_PRIORITY_BASED => 'Priority Based',
            self::RULE_USER_BASED => 'User Based',
            self::RULE_CONTENT_ANALYSIS => 'Content Analysis'
        ];
    }
}
