<?php

namespace TPT\Core;

/**
 * Support Ticket Search Engine
 * Advanced search and filtering capabilities for support tickets
 */
class SupportSearchEngine
{
    private $db;
    private $logger;

    // Search operators
    const OPERATOR_EQUALS = '=';
    const OPERATOR_NOT_EQUALS = '!=';
    const OPERATOR_LIKE = 'LIKE';
    const OPERATOR_NOT_LIKE = 'NOT LIKE';
    const OPERATOR_IN = 'IN';
    const OPERATOR_NOT_IN = 'NOT IN';
    const OPERATOR_GREATER_THAN = '>';
    const OPERATOR_LESS_THAN = '<';
    const OPERATOR_GREATER_EQUAL = '>=';
    const OPERATOR_LESS_EQUAL = '<=';
    const OPERATOR_BETWEEN = 'BETWEEN';

    // Sort directions
    const SORT_ASC = 'ASC';
    const SORT_DESC = 'DESC';

    // Searchable fields
    private $searchableFields = [
        'id', 'subject', 'description', 'status', 'priority', 'category_id',
        'user_id', 'assigned_agent_id', 'created_at', 'updated_at',
        'resolved_at', 'first_response_at', 'channel', 'tags'
    ];

    public function __construct($db, $logger = null)
    {
        $this->db = $db;
        $this->logger = $logger;
    }

    /**
     * Perform advanced search on support tickets
     *
     * @param array $searchCriteria Search criteria
     * @param array $options Search options (pagination, sorting, etc.)
     * @return array Search results
     */
    public function searchTickets($searchCriteria = [], $options = [])
    {
        try {
            $query = $this->buildSearchQuery($searchCriteria);
            $params = $this->buildSearchParams($searchCriteria);

            // Add sorting
            $sortField = $options['sort_by'] ?? 'created_at';
            $sortDirection = $options['sort_direction'] ?? self::SORT_DESC;
            $query .= " ORDER BY {$sortField} {$sortDirection}";

            // Add pagination
            $limit = $options['limit'] ?? 50;
            $offset = $options['offset'] ?? 0;
            $query .= " LIMIT ? OFFSET ?";
            $params[] = $limit;
            $params[] = $offset;

            $stmt = $this->db->prepare($query);
            $stmt->execute($params);
            $tickets = $stmt->fetchAll();

            // Get total count for pagination
            $countQuery = $this->buildCountQuery($searchCriteria);
            $countParams = $this->buildSearchParams($searchCriteria);
            $countStmt = $this->db->prepare($countQuery);
            $countStmt->execute($countParams);
            $totalCount = $countStmt->fetch()['total'];

            // Enrich results with additional data
            $enrichedTickets = $this->enrichSearchResults($tickets);

            return [
                'success' => true,
                'tickets' => $enrichedTickets,
                'total_count' => $totalCount,
                'limit' => $limit,
                'offset' => $offset,
                'has_more' => ($offset + $limit) < $totalCount
            ];

        } catch (\Exception $e) {
            $this->logger && $this->logger->error('Ticket search failed: ' . $e->getMessage());
            return ['success' => false, 'message' => 'Search failed: ' . $e->getMessage()];
        }
    }

    /**
     * Build the main search query
     */
    private function buildSearchQuery($criteria)
    {
        $query = "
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
        ";

        $whereConditions = [];

        // Add search conditions
        if (!empty($criteria)) {
            $whereConditions = $this->buildWhereConditions($criteria);
        }

        if (!empty($whereConditions)) {
            $query .= " WHERE " . implode(" AND ", $whereConditions);
        }

        $query .= " GROUP BY st.id, sc.name, u.name, u.email, ua.name, ua.email";

        return $query;
    }

    /**
     * Build count query for pagination
     */
    private function buildCountQuery($criteria)
    {
        $query = "SELECT COUNT(DISTINCT st.id) as total FROM support_tickets st";

        $whereConditions = [];

        // Add search conditions
        if (!empty($criteria)) {
            $whereConditions = $this->buildWhereConditions($criteria);
        }

        if (!empty($whereConditions)) {
            $query .= " WHERE " . implode(" AND ", $whereConditions);
        }

        return $query;
    }

    /**
     * Build WHERE conditions from search criteria
     */
    private function buildWhereConditions($criteria)
    {
        $conditions = [];

        foreach ($criteria as $field => $condition) {
            if (!in_array($field, $this->searchableFields)) {
                continue;
            }

            if (is_array($condition)) {
                $operator = $condition['operator'] ?? self::OPERATOR_EQUALS;
                $value = $condition['value'] ?? null;
            } else {
                $operator = self::OPERATOR_EQUALS;
                $value = $condition;
            }

            $conditionSql = $this->buildFieldCondition($field, $operator, $value);
            if ($conditionSql) {
                $conditions[] = $conditionSql;
            }
        }

        return $conditions;
    }

    /**
     * Build condition for a specific field
     */
    private function buildFieldCondition($field, $operator, $value)
    {
        if ($value === null || $value === '') {
            return null;
        }

        switch ($field) {
            case 'subject':
            case 'description':
                return $this->buildTextCondition($field, $operator, $value);

            case 'tags':
                return $this->buildTagCondition($value);

            case 'created_at':
            case 'updated_at':
            case 'resolved_at':
            case 'first_response_at':
                return $this->buildDateCondition($field, $operator, $value);

            case 'status':
            case 'priority':
            case 'channel':
                return $this->buildEnumCondition($field, $operator, $value);

            case 'category_id':
            case 'user_id':
            case 'assigned_agent_id':
                return $this->buildNumericCondition($field, $operator, $value);

            default:
                return $this->buildDefaultCondition($field, $operator, $value);
        }
    }

    /**
     * Build text search condition
     */
    private function buildTextCondition($field, $operator, $value)
    {
        $searchValue = "%{$value}%";

        switch ($operator) {
            case self::OPERATOR_LIKE:
                return "st.{$field} LIKE ?";
            case self::OPERATOR_NOT_LIKE:
                return "st.{$field} NOT LIKE ?";
            default:
                return "st.{$field} LIKE ?";
        }
    }

    /**
     * Build tag search condition
     */
    private function buildTagCondition($value)
    {
        if (is_array($value)) {
            $placeholders = str_repeat('?,', count($value) - 1) . '?';
            return "st.id IN (
                SELECT str.ticket_id
                FROM support_ticket_tag_relations str
                JOIN support_ticket_tags stt ON str.tag_id = stt.id
                WHERE stt.name IN ({$placeholders})
            )";
        } else {
            return "st.id IN (
                SELECT str.ticket_id
                FROM support_ticket_tag_relations str
                JOIN support_ticket_tags stt ON str.tag_id = stt.id
                WHERE stt.name = ?
            )";
        }
    }

    /**
     * Build date condition
     */
    private function buildDateCondition($field, $operator, $value)
    {
        if (is_array($value) && $operator === self::OPERATOR_BETWEEN) {
            return "st.{$field} BETWEEN ? AND ?";
        } else {
            return "st.{$field} {$operator} ?";
        }
    }

    /**
     * Build enum condition
     */
    private function buildEnumCondition($field, $operator, $value)
    {
        if (is_array($value)) {
            $placeholders = str_repeat('?,', count($value) - 1) . '?';
            return "st.{$field} IN ({$placeholders})";
        } else {
            return "st.{$field} {$operator} ?";
        }
    }

    /**
     * Build numeric condition
     */
    private function buildNumericCondition($field, $operator, $value)
    {
        if (is_array($value)) {
            $placeholders = str_repeat('?,', count($value) - 1) . '?';
            return "st.{$field} IN ({$placeholders})";
        } else {
            return "st.{$field} {$operator} ?";
        }
    }

    /**
     * Build default condition
     */
    private function buildDefaultCondition($field, $operator, $value)
    {
        return "st.{$field} {$operator} ?";
    }

    /**
     * Build search parameters array
     */
    private function buildSearchParams($criteria)
    {
        $params = [];

        foreach ($criteria as $field => $condition) {
            if (!in_array($field, $this->searchableFields)) {
                continue;
            }

            if (is_array($condition)) {
                $value = $condition['value'] ?? null;
            } else {
                $value = $condition;
            }

            if ($value === null || $value === '') {
                continue;
            }

            // Handle different value types
            if (is_array($value)) {
                $params = array_merge($params, $value);
            } elseif ($field === 'tags') {
                if (is_array($value)) {
                    $params = array_merge($params, $value);
                } else {
                    $params[] = $value;
                }
            } elseif (in_array($field, ['subject', 'description'])) {
                $params[] = "%{$value}%";
            } elseif (in_array($field, ['created_at', 'updated_at', 'resolved_at', 'first_response_at'])) {
                if (is_array($value)) {
                    $params = array_merge($params, $value);
                } else {
                    $params[] = $value;
                }
            } else {
                $params[] = $value;
            }
        }

        return $params;
    }

    /**
     * Enrich search results with additional data
     */
    private function enrichSearchResults($tickets)
    {
        foreach ($tickets as &$ticket) {
            // Add tags
            $ticket['tags'] = $this->getTicketTags($ticket['id']);

            // Add SLA status
            $ticket['sla_status'] = $this->getTicketSLAStatus($ticket['id']);

            // Add time metrics
            $ticket['time_metrics'] = $this->calculateTimeMetrics($ticket);

            // Format dates
            $ticket['created_at_formatted'] = date('M j, Y g:i A', strtotime($ticket['created_at']));
            $ticket['updated_at_formatted'] = date('M j, Y g:i A', strtotime($ticket['updated_at']));

            if ($ticket['resolved_at']) {
                $ticket['resolved_at_formatted'] = date('M j, Y g:i A', strtotime($ticket['resolved_at']));
            }
        }

        return $tickets;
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
     * Get ticket SLA status
     */
    private function getTicketSLAStatus($ticketId)
    {
        $stmt = $this->db->prepare("
            SELECT is_response_sla_breached, is_resolution_sla_breached,
                   first_response_deadline, resolution_deadline
            FROM support_ticket_sla_tracking
            WHERE ticket_id = ?
        ");

        $stmt->execute([$ticketId]);
        $sla = $stmt->fetch();

        if (!$sla) {
            return ['status' => 'unknown'];
        }

        return [
            'response_breached' => $sla['is_response_sla_breached'],
            'resolution_breached' => $sla['is_resolution_sla_breached'],
            'first_response_deadline' => $sla['first_response_deadline'],
            'resolution_deadline' => $sla['resolution_deadline'],
            'status' => ($sla['is_response_sla_breached'] || $sla['is_resolution_sla_breached']) ? 'breached' : 'compliant'
        ];
    }

    /**
     * Calculate time metrics for ticket
     */
    private function calculateTimeMetrics($ticket)
    {
        $metrics = [
            'age_hours' => null,
            'time_to_first_response' => null,
            'time_to_resolution' => null,
            'last_activity_age' => null
        ];

        $now = time();
        $createdAt = strtotime($ticket['created_at']);

        // Age in hours
        $metrics['age_hours'] = round(($now - $createdAt) / 3600, 1);

        // Time to first response
        if ($ticket['first_response_at']) {
            $firstResponseAt = strtotime($ticket['first_response_at']);
            $metrics['time_to_first_response'] = round(($firstResponseAt - $createdAt) / 3600, 1);
        }

        // Time to resolution
        if ($ticket['resolved_at']) {
            $resolvedAt = strtotime($ticket['resolved_at']);
            $metrics['time_to_resolution'] = round(($resolvedAt - $createdAt) / 3600, 1);
        }

        // Last activity age
        if ($ticket['last_activity_at']) {
            $lastActivityAt = strtotime($ticket['last_activity_at']);
            $metrics['last_activity_age'] = round(($now - $lastActivityAt) / 3600, 1);
        }

        return $metrics;
    }

    /**
     * Perform full-text search across multiple fields
     */
    public function fullTextSearch($query, $options = [])
    {
        try {
            $searchTerm = "%{$query}%";
            $limit = $options['limit'] ?? 50;
            $offset = $options['offset'] ?? 0;

            $stmt = $this->db->prepare("
                SELECT
                    st.*,
                    sc.name as category_name,
                    u.name as user_name,
                    u.email as user_email,
                    COALESCE(ua.name, 'Unassigned') as agent_name,
                    ts_rank_cd(to_tsvector('english', st.subject || ' ' || COALESCE(st.description, '')), plainto_tsquery('english', ?)) as relevance_score
                FROM support_tickets st
                LEFT JOIN support_categories sc ON st.category_id = sc.id
                LEFT JOIN users u ON st.user_id = u.id
                LEFT JOIN users ua ON st.assigned_agent_id = ua.id
                WHERE to_tsvector('english', st.subject || ' ' || COALESCE(st.description, '')) @@ plainto_tsquery('english', ?)
                   OR st.subject ILIKE ?
                   OR st.description ILIKE ?
                ORDER BY relevance_score DESC, st.created_at DESC
                LIMIT ? OFFSET ?
            ");

            $stmt->execute([$query, $query, $searchTerm, $searchTerm, $limit, $offset]);
            $tickets = $stmt->fetchAll();

            // Get total count
            $countStmt = $this->db->prepare("
                SELECT COUNT(*) as total
                FROM support_tickets st
                WHERE to_tsvector('english', st.subject || ' ' || COALESCE(st.description, '')) @@ plainto_tsquery('english', ?)
                   OR st.subject ILIKE ?
                   OR st.description ILIKE ?
            ");

            $countStmt->execute([$query, $searchTerm, $searchTerm]);
            $totalCount = $countStmt->fetch()['total'];

            // Enrich results
            $enrichedTickets = $this->enrichSearchResults($tickets);

            return [
                'success' => true,
                'tickets' => $enrichedTickets,
                'total_count' => $totalCount,
                'query' => $query,
                'limit' => $limit,
                'offset' => $offset,
                'has_more' => ($offset + $limit) < $totalCount
            ];

        } catch (\Exception $e) {
            $this->logger && $this->logger->error('Full-text search failed: ' . $e->getMessage());
            return ['success' => false, 'message' => 'Search failed: ' . $e->getMessage()];
        }
    }

    /**
     * Get search suggestions based on partial input
     */
    public function getSearchSuggestions($partialQuery, $limit = 10)
    {
        try {
            $searchTerm = "{$partialQuery}%";

            $stmt = $this->db->prepare("
                SELECT DISTINCT subject as suggestion, 'subject' as type, COUNT(*) as frequency
                FROM support_tickets
                WHERE subject ILIKE ?
                GROUP BY subject
                ORDER BY frequency DESC, subject
                LIMIT ?
            ");

            $stmt->execute([$searchTerm, $limit]);
            $subjectSuggestions = $stmt->fetchAll();

            // Get category suggestions
            $categoryStmt = $this->db->prepare("
                SELECT DISTINCT sc.name as suggestion, 'category' as type, COUNT(*) as frequency
                FROM support_categories sc
                JOIN support_tickets st ON sc.id = st.category_id
                WHERE sc.name ILIKE ?
                GROUP BY sc.name
                ORDER BY frequency DESC, sc.name
                LIMIT ?
            ");

            $categoryStmt->execute([$searchTerm, $limit]);
            $categorySuggestions = $categoryStmt->fetchAll();

            // Get tag suggestions
            $tagStmt = $this->db->prepare("
                SELECT DISTINCT stt.name as suggestion, 'tag' as type, COUNT(*) as frequency
                FROM support_ticket_tags stt
                JOIN support_ticket_tag_relations str ON stt.id = str.tag_id
                WHERE stt.name ILIKE ?
                GROUP BY stt.name
                ORDER BY frequency DESC, stt.name
                LIMIT ?
            ");

            $tagStmt->execute([$searchTerm, $limit]);
            $tagSuggestions = $tagStmt->fetchAll();

            $allSuggestions = array_merge($subjectSuggestions, $categorySuggestions, $tagSuggestions);

            // Sort by frequency and limit
            usort($allSuggestions, function($a, $b) {
                return $b['frequency'] <=> $a['frequency'];
            });

            return [
                'success' => true,
                'suggestions' => array_slice($allSuggestions, 0, $limit),
                'partial_query' => $partialQuery
            ];

        } catch (\Exception $e) {
            $this->logger && $this->logger->error('Search suggestions failed: ' . $e->getMessage());
            return ['success' => false, 'message' => 'Failed to get suggestions'];
        }
    }

    /**
     * Get advanced filters options
     */
    public function getFilterOptions()
    {
        try {
            $options = [];

            // Status options
            $options['statuses'] = ['new', 'open', 'pending', 'resolved', 'closed', 'escalated'];

            // Priority options
            $options['priorities'] = ['low', 'medium', 'high', 'urgent'];

            // Channel options
            $stmt = $this->db->prepare("SELECT DISTINCT channel FROM support_tickets WHERE channel IS NOT NULL ORDER BY channel");
            $stmt->execute();
            $options['channels'] = $stmt->fetchAll(\PDO::FETCH_COLUMN);

            // Category options
            $stmt = $this->db->prepare("SELECT id, name FROM support_categories ORDER BY name");
            $stmt->execute();
            $options['categories'] = $stmt->fetchAll();

            // Agent options
            $stmt = $this->db->prepare("
                SELECT sa.user_id, u.name
                FROM support_agents sa
                JOIN users u ON sa.user_id = u.id
                WHERE sa.is_active = true
                ORDER BY u.name
            ");
            $stmt->execute();
            $options['agents'] = $stmt->fetchAll();

            // Tag options
            $stmt = $this->db->prepare("SELECT name FROM support_ticket_tags ORDER BY name");
            $stmt->execute();
            $options['tags'] = $stmt->fetchAll(\PDO::FETCH_COLUMN);

            return [
                'success' => true,
                'filter_options' => $options
            ];

        } catch (\Exception $e) {
            $this->logger && $this->logger->error('Filter options failed: ' . $e->getMessage());
            return ['success' => false, 'message' => 'Failed to get filter options'];
        }
    }

    /**
     * Save search query for reuse
     */
    public function saveSearchQuery($userId, $name, $criteria, $options = [])
    {
        try {
            $stmt = $this->db->prepare("
                INSERT INTO saved_search_queries (
                    user_id, name, criteria, options, created_at
                ) VALUES (?, ?, ?, ?, NOW())
            ");

            $stmt->execute([
                $userId,
                $name,
                json_encode($criteria),
                json_encode($options)
            ]);

            return [
                'success' => true,
                'message' => 'Search query saved successfully'
            ];

        } catch (\Exception $e) {
            $this->logger && $this->logger->error('Save search query failed: ' . $e->getMessage());
            return ['success' => false, 'message' => 'Failed to save search query'];
        }
    }

    /**
     * Get saved search queries for user
     */
    public function getSavedSearchQueries($userId)
    {
        try {
            $stmt = $this->db->prepare("
                SELECT id, name, criteria, options, created_at
                FROM saved_search_queries
                WHERE user_id = ?
                ORDER BY created_at DESC
            ");

            $stmt->execute([$userId]);
            $queries = $stmt->fetchAll();

            // Decode JSON fields
            foreach ($queries as &$query) {
                $query['criteria'] = json_decode($query['criteria'], true);
                $query['options'] = json_decode($query['options'], true);
            }

            return [
                'success' => true,
                'saved_queries' => $queries
            ];

        } catch (\Exception $e) {
            $this->logger && $this->logger->error('Get saved queries failed: ' . $e->getMessage());
            return ['success' => false, 'message' => 'Failed to get saved queries'];
        }
    }

    /**
     * Execute saved search query
     */
    public function executeSavedSearch($userId, $queryId, $options = [])
    {
        try {
            $stmt = $this->db->prepare("
                SELECT name, criteria, options as default_options
                FROM saved_search_queries
                WHERE id = ? AND user_id = ?
            ");

            $stmt->execute([$queryId, $userId]);
            $savedQuery = $stmt->fetch();

            if (!$savedQuery) {
                return ['success' => false, 'message' => 'Saved search query not found'];
            }

            $criteria = json_decode($savedQuery['criteria'], true);
            $defaultOptions = json_decode($savedQuery['default_options'], true);

            // Merge options
            $searchOptions = array_merge($defaultOptions, $options);

            return $this->searchTickets($criteria, $searchOptions);

        } catch (\Exception $e) {
            $this->logger && $this->logger->error('Execute saved search failed: ' . $e->getMessage());
            return ['success' => false, 'message' => 'Failed to execute saved search'];
        }
    }

    /**
     * Get search statistics
     */
    public function getSearchStatistics($dateFrom, $dateTo)
    {
        try {
            $stats = [];

            // Most searched terms
            $stmt = $this->db->prepare("
                SELECT search_term, COUNT(*) as search_count
                FROM support_search_logs
                WHERE searched_at BETWEEN ? AND ?
                GROUP BY search_term
                ORDER BY search_count DESC
                LIMIT 20
            ");

            $stmt->execute([$dateFrom, $dateTo]);
            $stats['popular_search_terms'] = $stmt->fetchAll();

            // Search activity by day
            $stmt = $this->db->prepare("
                SELECT DATE(searched_at) as date, COUNT(*) as searches
                FROM support_search_logs
                WHERE searched_at BETWEEN ? AND ?
                GROUP BY DATE(searched_at)
                ORDER BY date
            ");

            $stmt->execute([$dateFrom, $dateTo]);
            $stats['search_activity'] = $stmt->fetchAll();

            // Search result effectiveness
            $stmt = $this->db->prepare("
                SELECT
                    AVG(result_count) as avg_results,
                    AVG(CASE WHEN result_count > 0 THEN 1 ELSE 0 END) as success_rate
                FROM support_search_logs
                WHERE searched_at BETWEEN ? AND ?
            ");

            $stmt->execute([$dateFrom, $dateTo]);
            $stats['search_effectiveness'] = $stmt->fetch();

            return [
                'success' => true,
                'period' => ['from' => $dateFrom, 'to' => $dateTo],
                'statistics' => $stats
            ];

        } catch (\Exception $e) {
            $this->logger && $this->logger->error('Search statistics failed: ' . $e->getMessage());
            return ['success' => false, 'message' => 'Failed to get search statistics'];
        }
    }

    /**
     * Log search activity
     */
    public function logSearchActivity($userId, $searchTerm, $resultCount, $criteria = [])
    {
        try {
            $stmt = $this->db->prepare("
                INSERT INTO support_search_logs (
                    user_id, search_term, result_count, criteria, searched_at
                ) VALUES (?, ?, ?, ?, NOW())
            ");

            $stmt->execute([
                $userId,
                $searchTerm,
                $resultCount,
                json_encode($criteria)
            ]);

        } catch (\Exception $e) {
            // Log failure but don't throw exception
            $this->logger && $this->logger->error('Search logging failed: ' . $e->getMessage());
        }
    }
}
