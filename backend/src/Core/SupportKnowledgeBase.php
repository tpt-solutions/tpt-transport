<?php

namespace TPT\Core;

/**
 * Support Knowledge Base
 * Manages knowledge base articles, categories, and search functionality
 */
class SupportKnowledgeBase
{
    private $db;
    private $logger;

    // Article status
    const STATUS_DRAFT = 'draft';
    const STATUS_PUBLISHED = 'published';
    const STATUS_ARCHIVED = 'archived';

    // Article visibility
    const VISIBILITY_PUBLIC = 'public';
    const VISIBILITY_INTERNAL = 'internal';
    const VISIBILITY_PRIVATE = 'private';

    public function __construct($db, $logger = null)
    {
        $this->db = $db;
        $this->logger = $logger;
    }

    /**
     * Create a new knowledge base article
     *
     * @param array $articleData Article data
     * @return array Result of creation
     */
    public function createArticle($articleData)
    {
        try {
            // Validate article data
            $validationRules = [
                'title' => 'required|max:255',
                'content' => 'required',
                'category_id' => 'required|uuid',
                'author_id' => 'required|numeric',
                'status' => 'in:draft,published,archived',
                'visibility' => 'in:public,internal,private',
                'tags' => 'array'
            ];

            $validator = new Validator();
            $validation = $validator->validate($articleData, $validationRules);
            if (!$validation) {
                return ['success' => false, 'message' => 'Validation failed', 'errors' => $validator->errors()];
            }

            $this->db->beginTransaction();

            // Create article
            $stmt = $this->db->prepare("
                INSERT INTO knowledge_base_articles (
                    title, content, category_id, author_id, status, visibility,
                    created_at, updated_at
                ) VALUES (?, ?, ?, ?, ?, ?, NOW(), NOW())
                RETURNING id
            ");

            $stmt->execute([
                $articleData['title'],
                $articleData['content'],
                $articleData['category_id'],
                $articleData['author_id'],
                $articleData['status'] ?? self::STATUS_DRAFT,
                $articleData['visibility'] ?? self::VISIBILITY_PUBLIC
            ]);

            $articleId = $stmt->fetchColumn();

            // Add tags if provided
            if (!empty($articleData['tags'])) {
                $this->addArticleTags($articleId, $articleData['tags']);
            }

            // Create initial revision
            $this->createArticleRevision($articleId, $articleData['author_id'], $articleData['content'], 'Initial creation');

            $this->db->commit();

            // Log article creation
            $this->logger && $this->logger->info('Knowledge base article created', [
                'article_id' => $articleId,
                'title' => $articleData['title'],
                'author_id' => $articleData['author_id']
            ]);

            return [
                'success' => true,
                'message' => 'Article created successfully',
                'article_id' => $articleId
            ];

        } catch (\Exception $e) {
            $this->db->rollBack();
            $this->logger && $this->logger->error('Article creation failed: ' . $e->getMessage());
            return ['success' => false, 'message' => 'Failed to create article: ' . $e->getMessage()];
        }
    }

    /**
     * Update an existing article
     *
     * @param int $articleId Article ID
     * @param array $articleData Updated data
     * @param int $userId User making the update
     * @return array Result of update
     */
    public function updateArticle($articleId, $articleData, $userId)
    {
        try {
            // Get current article
            $currentArticle = $this->getArticle($articleId);
            if (!$currentArticle) {
                return ['success' => false, 'message' => 'Article not found'];
            }

            // Check permissions
            if (!$this->canEditArticle($userId, $currentArticle)) {
                return ['success' => false, 'message' => 'Permission denied'];
            }

            $this->db->beginTransaction();

            // Build update query
            $updateFields = ['updated_at = NOW()'];
            $params = [];

            if (isset($articleData['title'])) {
                $updateFields[] = 'title = ?';
                $params[] = $articleData['title'];
            }

            if (isset($articleData['content'])) {
                $updateFields[] = 'content = ?';
                $params[] = $articleData['content'];
            }

            if (isset($articleData['category_id'])) {
                $updateFields[] = 'category_id = ?';
                $params[] = $articleData['category_id'];
            }

            if (isset($articleData['status'])) {
                $updateFields[] = 'status = ?';
                $params[] = $articleData['status'];
            }

            if (isset($articleData['visibility'])) {
                $updateFields[] = 'visibility = ?';
                $params[] = $articleData['visibility'];
            }

            if (!empty($updateFields)) {
                $stmt = $this->db->prepare("
                    UPDATE knowledge_base_articles
                    SET " . implode(', ', $updateFields) . "
                    WHERE id = ?
                ");
                $params[] = $articleId;
                $stmt->execute($params);

                // Create revision if content changed
                if (isset($articleData['content']) && $articleData['content'] !== $currentArticle['content']) {
                    $this->createArticleRevision($articleId, $userId, $articleData['content'], 'Content updated');
                }
            }

            // Update tags if provided
            if (isset($articleData['tags'])) {
                $this->updateArticleTags($articleId, $articleData['tags']);
            }

            $this->db->commit();

            return [
                'success' => true,
                'message' => 'Article updated successfully'
            ];

        } catch (\Exception $e) {
            $this->db->rollBack();
            $this->logger && $this->logger->error('Article update failed: ' . $e->getMessage());
            return ['success' => false, 'message' => 'Failed to update article: ' . $e->getMessage()];
        }
    }

    /**
     * Get article by ID
     *
     * @param int $articleId Article ID
     * @param int $userId User requesting the article (for permission check)
     * @return array|null Article data or null if not found/not accessible
     */
    public function getArticle($articleId, $userId = null)
    {
        try {
            $stmt = $this->db->prepare("
                SELECT
                    kba.*,
                    kbc.name as category_name,
                    u.name as author_name,
                    u.email as author_email
                FROM knowledge_base_articles kba
                LEFT JOIN knowledge_base_categories kbc ON kba.category_id = kbc.id
                LEFT JOIN users u ON kba.author_id = u.id
                WHERE kba.id = ?
            ");

            $stmt->execute([$articleId]);
            $article = $stmt->fetch();

            if (!$article) {
                return null;
            }

            // Check visibility permissions
            if (!$this->canViewArticle($userId, $article)) {
                return null;
            }

            // Add tags
            $article['tags'] = $this->getArticleTags($articleId);

            // Add metadata
            $article['metadata'] = $this->getArticleMetadata($articleId);

            // Increment view count for public articles
            if ($article['visibility'] === self::VISIBILITY_PUBLIC) {
                $this->incrementViewCount($articleId);
            }

            return $article;

        } catch (\Exception $e) {
            $this->logger && $this->logger->error('Get article failed: ' . $e->getMessage());
            return null;
        }
    }

    /**
     * Search knowledge base articles
     *
     * @param string $query Search query
     * @param array $filters Additional filters
     * @param int $userId User performing the search
     * @return array Search results
     */
    public function searchArticles($query, $filters = [], $userId = null)
    {
        try {
            $whereConditions = [];
            $params = [];

            // Full-text search
            if (!empty($query)) {
                $whereConditions[] = "to_tsvector('english', kba.title || ' ' || kba.content) @@ plainto_tsquery('english', ?)";
                $params[] = $query;
            }

            // Add filters
            if (!empty($filters['category_id'])) {
                $whereConditions[] = "kba.category_id = ?";
                $params[] = $filters['category_id'];
            }

            if (!empty($filters['status'])) {
                $whereConditions[] = "kba.status = ?";
                $params[] = $filters['status'];
            }

            if (!empty($filters['tags'])) {
                $whereConditions[] = "kba.id IN (
                    SELECT abt.article_id
                    FROM knowledge_base_article_tags abt
                    JOIN knowledge_base_tags kbt ON abt.tag_id = kbt.id
                    WHERE kbt.name = ?
                )";
                $params[] = $filters['tags'];
            }

            // Visibility filter based on user permissions
            $visibilityCondition = $this->getVisibilityCondition($userId);
            if ($visibilityCondition) {
                $whereConditions[] = $visibilityCondition;
            }

            $whereClause = !empty($whereConditions) ? "WHERE " . implode(" AND ", $whereConditions) : "";

            // Build search query
            $searchQuery = "
                SELECT
                    kba.*,
                    kbc.name as category_name,
                    u.name as author_name,
                    ts_rank_cd(to_tsvector('english', kba.title || ' ' || kba.content), plainto_tsquery('english', ?)) as relevance_score
                FROM knowledge_base_articles kba
                LEFT JOIN knowledge_base_categories kbc ON kba.category_id = kbc.id
                LEFT JOIN users u ON kba.author_id = u.id
                {$whereClause}
                ORDER BY relevance_score DESC, kba.view_count DESC, kba.created_at DESC
            ";

            // Add query parameter for ranking if we have a search query
            if (!empty($query)) {
                array_unshift($params, $query);
            }

            // Add pagination
            $limit = $filters['limit'] ?? 50;
            $offset = $filters['offset'] ?? 0;
            $searchQuery .= " LIMIT ? OFFSET ?";
            $params[] = $limit;
            $params[] = $offset;

            $stmt = $this->db->prepare($searchQuery);
            $stmt->execute($params);
            $articles = $stmt->fetchAll();

            // Get total count
            $countQuery = "
                SELECT COUNT(*) as total
                FROM knowledge_base_articles kba
                {$whereClause}
            ";

            $countStmt = $this->db->prepare($countQuery);
            $countStmt->execute(array_slice($params, 0, -2)); // Remove limit and offset
            $totalCount = $countStmt->fetch()['total'];

            // Enrich results
            foreach ($articles as &$article) {
                $article['tags'] = $this->getArticleTags($article['id']);
                $article['metadata'] = $this->getArticleMetadata($article['id']);
            }

            return [
                'success' => true,
                'articles' => $articles,
                'total_count' => $totalCount,
                'query' => $query,
                'limit' => $limit,
                'offset' => $offset,
                'has_more' => ($offset + $limit) < $totalCount
            ];

        } catch (\Exception $e) {
            $this->logger && $this->logger->error('Article search failed: ' . $e->getMessage());
            return ['success' => false, 'message' => 'Search failed: ' . $e->getMessage()];
        }
    }

    /**
     * Get articles by category
     *
     * @param int $categoryId Category ID
     * @param int $userId User requesting articles
     * @return array Articles in category
     */
    public function getArticlesByCategory($categoryId, $userId = null)
    {
        try {
            $visibilityCondition = $this->getVisibilityCondition($userId);
            $whereClause = "kba.category_id = ?";
            $params = [$categoryId];

            if ($visibilityCondition) {
                $whereClause .= " AND {$visibilityCondition}";
            }

            $stmt = $this->db->prepare("
                SELECT
                    kba.*,
                    u.name as author_name
                FROM knowledge_base_articles kba
                LEFT JOIN users u ON kba.author_id = u.id
                WHERE {$whereClause} AND kba.status = 'published'
                ORDER BY kba.view_count DESC, kba.created_at DESC
            ");

            $stmt->execute($params);
            $articles = $stmt->fetchAll();

            // Enrich results
            foreach ($articles as &$article) {
                $article['tags'] = $this->getArticleTags($article['id']);
            }

            return [
                'success' => true,
                'articles' => $articles
            ];

        } catch (\Exception $e) {
            $this->logger && $this->logger->error('Get articles by category failed: ' . $e->getMessage());
            return ['success' => false, 'message' => 'Failed to get articles'];
        }
    }

    /**
     * Get popular articles
     *
     * @param int $limit Number of articles to return
     * @param int $userId User requesting articles
     * @return array Popular articles
     */
    public function getPopularArticles($limit = 10, $userId = null)
    {
        try {
            $visibilityCondition = $this->getVisibilityCondition($userId);
            $whereClause = "kba.status = 'published'";
            $params = [];

            if ($visibilityCondition) {
                $whereClause .= " AND {$visibilityCondition}";
            }

            $stmt = $this->db->prepare("
                SELECT
                    kba.*,
                    kbc.name as category_name,
                    u.name as author_name
                FROM knowledge_base_articles kba
                LEFT JOIN knowledge_base_categories kbc ON kba.category_id = kbc.id
                LEFT JOIN users u ON kba.author_id = u.id
                WHERE {$whereClause}
                ORDER BY kba.view_count DESC, kba.helpful_votes DESC
                LIMIT ?
            ");

            $params[] = $limit;
            $stmt->execute($params);
            $articles = $stmt->fetchAll();

            // Enrich results
            foreach ($articles as &$article) {
                $article['tags'] = $this->getArticleTags($article['id']);
            }

            return [
                'success' => true,
                'articles' => $articles
            ];

        } catch (\Exception $e) {
            $this->logger && $this->logger->error('Get popular articles failed: ' . $e->getMessage());
            return ['success' => false, 'message' => 'Failed to get popular articles'];
        }
    }

    /**
     * Vote on article helpfulness
     *
     * @param int $articleId Article ID
     * @param int $userId User voting
     * @param bool $helpful Whether the article was helpful
     * @return array Result of vote
     */
    public function voteArticle($articleId, $userId, $helpful)
    {
        try {
            // Check if user already voted
            $stmt = $this->db->prepare("
                SELECT id FROM knowledge_base_article_votes
                WHERE article_id = ? AND user_id = ?
            ");

            $stmt->execute([$articleId, $userId]);
            $existingVote = $stmt->fetch();

            if ($existingVote) {
                // Update existing vote
                $stmt = $this->db->prepare("
                    UPDATE knowledge_base_article_votes
                    SET helpful = ?, voted_at = NOW()
                    WHERE id = ?
                ");
                $stmt->execute([$helpful, $existingVote['id']]);
            } else {
                // Create new vote
                $stmt = $this->db->prepare("
                    INSERT INTO knowledge_base_article_votes
                    (article_id, user_id, helpful, voted_at)
                    VALUES (?, ?, ?, NOW())
                ");
                $stmt->execute([$articleId, $userId, $helpful]);
            }

            // Update article vote counts
            $this->updateArticleVoteCounts($articleId);

            return [
                'success' => true,
                'message' => 'Vote recorded successfully'
            ];

        } catch (\Exception $e) {
            $this->logger && $this->logger->error('Article vote failed: ' . $e->getMessage());
            return ['success' => false, 'message' => 'Failed to record vote'];
        }
    }

    /**
     * Get related articles
     *
     * @param int $articleId Base article ID
     * @param int $limit Number of related articles
     * @param int $userId User requesting articles
     * @return array Related articles
     */
    public function getRelatedArticles($articleId, $limit = 5, $userId = null)
    {
        try {
            // Get current article's tags
            $currentTags = $this->getArticleTags($articleId);

            if (empty($currentTags)) {
                return ['success' => true, 'articles' => []];
            }

            // Find articles with similar tags
            $tagPlaceholders = str_repeat('?,', count($currentTags) - 1) . '?';
            $visibilityCondition = $this->getVisibilityCondition($userId);
            $whereClause = "kba.id != ? AND kba.status = 'published'";
            $params = [$articleId];

            if ($visibilityCondition) {
                $whereClause .= " AND {$visibilityCondition}";
            }

            $stmt = $this->db->prepare("
                SELECT DISTINCT
                    kba.*,
                    kbc.name as category_name,
                    u.name as author_name,
                    COUNT(abt.tag_id) as matching_tags
                FROM knowledge_base_articles kba
                LEFT JOIN knowledge_base_categories kbc ON kba.category_id = kbc.id
                LEFT JOIN users u ON kba.author_id = u.id
                JOIN knowledge_base_article_tags abt ON kba.id = abt.article_id
                WHERE {$whereClause} AND abt.tag_id IN (
                    SELECT tag_id FROM knowledge_base_article_tags WHERE article_id = ?
                )
                GROUP BY kba.id, kbc.name, u.name
                ORDER BY matching_tags DESC, kba.view_count DESC
                LIMIT ?
            ");

            $params = array_merge($params, $currentTags, [$articleId], [$limit]);
            $stmt->execute($params);
            $articles = $stmt->fetchAll();

            return [
                'success' => true,
                'articles' => $articles
            ];

        } catch (\Exception $e) {
            $this->logger && $this->logger->error('Get related articles failed: ' . $e->getMessage());
            return ['success' => false, 'message' => 'Failed to get related articles'];
        }
    }

    /**
     * Create knowledge base category
     *
     * @param array $categoryData Category data
     * @return array Result of creation
     */
    public function createCategory($categoryData)
    {
        try {
            $validationRules = [
                'name' => 'required|max:100',
                'description' => 'max:500',
                'parent_id' => 'numeric'
            ];

            $validator = new Validator();
            $validation = $validator->validate($categoryData, $validationRules);
            if (!$validation) {
                return ['success' => false, 'message' => 'Validation failed', 'errors' => $validator->errors()];
            }

            $stmt = $this->db->prepare("
                INSERT INTO knowledge_base_categories (
                    name, description, parent_id, created_at
                ) VALUES (?, ?, ?, NOW())
                RETURNING id
            ");

            $stmt->execute([
                $categoryData['name'],
                $categoryData['description'] ?? null,
                $categoryData['parent_id'] ?? null
            ]);

            $categoryId = $stmt->fetchColumn();

            return [
                'success' => true,
                'message' => 'Category created successfully',
                'category_id' => $categoryId
            ];

        } catch (\Exception $e) {
            $this->logger && $this->logger->error('Category creation failed: ' . $e->getMessage());
            return ['success' => false, 'message' => 'Failed to create category'];
        }
    }

    /**
     * Get knowledge base categories
     *
     * @param bool $includeArticleCount Whether to include article count
     * @return array Categories
     */
    public function getCategories($includeArticleCount = false)
    {
        try {
            $query = "
                SELECT kc.*,
                       COALESCE(parent.name, '') as parent_name
                FROM knowledge_base_categories kc
                LEFT JOIN knowledge_base_categories parent ON kc.parent_id = parent.id
                ORDER BY kc.name
            ";

            if ($includeArticleCount) {
                $query = "
                    SELECT kc.*,
                           COALESCE(parent.name, '') as parent_name,
                           COUNT(kba.id) as article_count
                    FROM knowledge_base_categories kc
                    LEFT JOIN knowledge_base_categories parent ON kc.parent_id = parent.id
                    LEFT JOIN knowledge_base_articles kba ON kc.id = kba.category_id AND kba.status = 'published'
                    GROUP BY kc.id, parent.name
                    ORDER BY kc.name
                ";
            }

            $stmt = $this->db->prepare($query);
            $stmt->execute();
            $categories = $stmt->fetchAll();

            return [
                'success' => true,
                'categories' => $categories
            ];

        } catch (\Exception $e) {
            $this->logger && $this->logger->error('Get categories failed: ' . $e->getMessage());
            return ['success' => false, 'message' => 'Failed to get categories'];
        }
    }

    /**
     * Get knowledge base statistics
     *
     * @param string $dateFrom Start date
     * @param string $dateTo End date
     * @return array Statistics
     */
    public function getKnowledgeBaseStats($dateFrom, $dateTo)
    {
        try {
            $stats = [];

            // Total articles
            $stmt = $this->db->prepare("
                SELECT
                    COUNT(*) as total_articles,
                    COUNT(CASE WHEN status = 'published' THEN 1 END) as published_articles,
                    COUNT(CASE WHEN status = 'draft' THEN 1 END) as draft_articles,
                    COUNT(CASE WHEN created_at BETWEEN ? AND ? THEN 1 END) as new_articles_period
                FROM knowledge_base_articles
                WHERE created_at <= ?
            ");

            $stmt->execute([$dateFrom, $dateTo, $dateTo]);
            $stats['articles'] = $stmt->fetch();

            // Categories
            $stmt = $this->db->prepare("SELECT COUNT(*) as total_categories FROM knowledge_base_categories");
            $stmt->execute();
            $stats['categories'] = $stmt->fetch();

            // Popular tags
            $stmt = $this->db->prepare("
                SELECT kbt.name, COUNT(abt.article_id) as usage_count
                FROM knowledge_base_tags kbt
                JOIN knowledge_base_article_tags abt ON kbt.id = abt.tag_id
                JOIN knowledge_base_articles kba ON abt.article_id = kba.id
                WHERE kba.status = 'published'
                GROUP BY kbt.id, kbt.name
                ORDER BY usage_count DESC
                LIMIT 10
            ");

            $stmt->execute();
            $stats['popular_tags'] = $stmt->fetchAll();

            // View statistics
            $stmt = $this->db->prepare("
                SELECT
                    SUM(view_count) as total_views,
                    AVG(view_count) as avg_views_per_article,
                    MAX(view_count) as max_views
                FROM knowledge_base_articles
                WHERE status = 'published'
            ");

            $stmt->execute();
            $stats['views'] = $stmt->fetch();

            // Vote statistics
            $stmt = $this->db->prepare("
                SELECT
                    COUNT(*) as total_votes,
                    COUNT(CASE WHEN helpful = true THEN 1 END) as helpful_votes,
                    ROUND(
                        COUNT(CASE WHEN helpful = true THEN 1 END)::decimal /
                        NULLIF(COUNT(*), 0) * 100, 2
                    ) as helpful_percentage
                FROM knowledge_base_article_votes
            ");

            $stmt->execute();
            $stats['votes'] = $stmt->fetch();

            return [
                'success' => true,
                'period' => ['from' => $dateFrom, 'to' => $dateTo],
                'stats' => $stats
            ];

        } catch (\Exception $e) {
            $this->logger && $this->logger->error('Knowledge base stats failed: ' . $e->getMessage());
            return ['success' => false, 'message' => 'Failed to get knowledge base statistics'];
        }
    }

    // Private helper methods

    private function addArticleTags($articleId, $tags)
    {
        foreach ($tags as $tagName) {
            // Get or create tag
            $tagId = $this->getOrCreateTag($tagName);

            // Link tag to article
            $stmt = $this->db->prepare("
                INSERT INTO knowledge_base_article_tags (article_id, tag_id)
                VALUES (?, ?)
                ON CONFLICT (article_id, tag_id) DO NOTHING
            ");
            $stmt->execute([$articleId, $tagId]);
        }
    }

    private function updateArticleTags($articleId, $tags)
    {
        // Remove existing tags
        $stmt = $this->db->prepare("DELETE FROM knowledge_base_article_tags WHERE article_id = ?");
        $stmt->execute([$articleId]);

        // Add new tags
        if (!empty($tags)) {
            $this->addArticleTags($articleId, $tags);
        }
    }

    private function getArticleTags($articleId)
    {
        $stmt = $this->db->prepare("
            SELECT kbt.name
            FROM knowledge_base_tags kbt
            JOIN knowledge_base_article_tags abt ON kbt.id = abt.tag_id
            WHERE abt.article_id = ?
            ORDER BY kbt.name
        ");

        $stmt->execute([$articleId]);
        return $stmt->fetchAll(\PDO::FETCH_COLUMN);
    }

    private function getOrCreateTag($tagName)
    {
        // Try to find existing tag
        $stmt = $this->db->prepare("SELECT id FROM knowledge_base_tags WHERE name = ?");
        $stmt->execute([$tagName]);
        $tag = $stmt->fetch();

        if ($tag) {
            return $tag['id'];
        }

        // Create new tag
        $stmt = $this->db->prepare("INSERT INTO knowledge_base_tags (name) VALUES (?) RETURNING id");
        $stmt->execute([$tagName]);
        return $stmt->fetchColumn();
    }

    private function createArticleRevision($articleId, $userId, $content, $changeDescription)
    {
        $stmt = $this->db->prepare("
            INSERT INTO knowledge_base_article_revisions (
                article_id, user_id, content, change_description, created_at
            ) VALUES (?, ?, ?, ?, NOW())
        ");

        $stmt->execute([$articleId, $userId, $content, $changeDescription]);
    }

    private function getArticleMetadata($articleId)
    {
        $stmt = $this->db->prepare("
            SELECT
                COUNT(DISTINCT kav.user_id) as unique_voters,
                COUNT(CASE WHEN kav.helpful = true THEN 1 END) as helpful_votes,
                COUNT(CASE WHEN kav.helpful = false THEN 1 END) as not_helpful_votes,
                MAX(kav.voted_at) as last_vote_date
            FROM knowledge_base_article_votes kav
            WHERE kav.article_id = ?
        ");

        $stmt->execute([$articleId]);
        return $stmt->fetch();
    }

    private function incrementViewCount($articleId)
    {
        $stmt = $this->db->prepare("
            UPDATE knowledge_base_articles
            SET view_count = view_count + 1, last_viewed_at = NOW()
            WHERE id = ?
        ");
        $stmt->execute([$articleId]);
    }

    private function updateArticleVoteCounts($articleId)
    {
        $stmt = $this->db->prepare("
            UPDATE knowledge_base_articles
            SET helpful_votes = (
                SELECT COUNT(*) FROM knowledge_base_article_votes
                WHERE article_id = ? AND helpful = true
            ),
            total_votes = (
                SELECT COUNT(*) FROM knowledge_base_article_votes
                WHERE article_id = ?
            ),
            updated_at = NOW()
            WHERE id = ?
        ");
        $stmt->execute([$articleId, $articleId, $articleId]);
    }

    private function canEditArticle($userId, $article)
    {
        // Article author can always edit
        if ($article['author_id'] == $userId) {
            return true;
        }

        // Check if user has admin/support admin permissions
        $stmt = $this->db->prepare("
            SELECT COUNT(*) as count
            FROM user_roles ur
            JOIN roles r ON ur.role_id = r.id
            WHERE ur.user_id = ? AND r.name IN ('admin', 'support_admin', 'support_supervisor')
        ");

        $stmt->execute([$userId]);
        return $stmt->fetch()['count'] > 0;
    }

    private function canViewArticle($userId, $article)
    {
        // Public articles are visible to all
        if ($article['visibility'] === self::VISIBILITY_PUBLIC) {
            return true;
        }

        // Internal articles require login
        if ($article['visibility'] === self::VISIBILITY_INTERNAL && $userId) {
            return true;
        }

        // Private articles require specific permissions
        if ($article['visibility'] === self::VISIBILITY_PRIVATE) {
            return $this->canEditArticle($userId, $article);
        }

        return false;
    }

    private function getVisibilityCondition($userId)
    {
        if (!$userId) {
            // Anonymous users can only see public articles
            return "kba.visibility = '" . self::VISIBILITY_PUBLIC . "'";
        }

        // Check if user has internal access
        $stmt = $this->db->prepare("
            SELECT COUNT(*) as count
            FROM user_roles ur
            JOIN roles r ON ur.role_id = r.id
            WHERE ur.user_id = ? AND r.name IN ('admin', 'support_agent', 'support_supervisor', 'support_admin')
        ");

        $stmt->execute([$userId]);
        $hasInternalAccess = $stmt->fetch()['count'] > 0;

        if ($hasInternalAccess) {
            // Can see public and internal articles
            return "kba.visibility IN ('" . self::VISIBILITY_PUBLIC . "', '" . self::VISIBILITY_INTERNAL . "')";
        } else {
            // Can only see public articles
            return "kba.visibility = '" . self::VISIBILITY_PUBLIC . "'";
        }
    }
}
