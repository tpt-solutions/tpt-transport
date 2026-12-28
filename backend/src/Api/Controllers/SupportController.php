<?php

namespace TPT\Api\Controllers;

use TPT\Core\Response;
use TPT\Core\Request;
use TPT\Core\Validator;
use TPT\Core\Database;
use TPT\Core\SupportAssignmentEngine;
use TPT\Core\Logger;
use TPT\Core\FileAttachmentManager;
use TPT\Models\SupportTicket;

/**
 * Support Controller - Handles user-facing support ticket operations
 * Provides endpoints for creating, viewing, and managing support tickets
 */
class SupportController
{
    private $db;
    private $validator;
    private $assignmentEngine;
    private $logger;
    private $response;

    public function __construct()
    {
        $this->db = Database::getInstance();
        $this->validator = new Validator();
        $this->assignmentEngine = new SupportAssignmentEngine($this->db);
        $this->logger = new Logger();
        $this->response = new Response();
    }

    /**
     * Get user's support tickets
     * GET /api/support/tickets
     */
    public function getUserTickets(Request $request)
    {
        try {
            $userId = $request->getUserId();
            $page = (int) ($request->getQuery('page') ?? 1);
            $limit = (int) ($request->getQuery('limit') ?? 20);
            $status = $request->getQuery('status');
            $category = $request->getQuery('category');
            $search = $request->getQuery('search');

            $offset = ($page - 1) * $limit;

            // Build query
            $query = "
                SELECT
                    st.id,
                    st.ticket_number,
                    st.subject,
                    st.description,
                    st.status,
                    st.priority,
                    st.created_at,
                    st.last_activity_at,
                    st.due_date,
                    sc.name as category_name,
                    sc.color as category_color,
                    COALESCE(u.name, 'System') as assigned_agent_name,
                    COUNT(stm.id) as message_count,
                    COUNT(CASE WHEN stm.is_read = false AND stm.user_id != ? THEN 1 END) as unread_messages
                FROM support_tickets st
                LEFT JOIN support_categories sc ON st.category_id = sc.id
                LEFT JOIN users u ON st.assigned_agent_id = u.id
                LEFT JOIN support_ticket_messages stm ON st.id = stm.ticket_id
                WHERE st.user_id = ?
            ";

            $params = [$userId, $userId];

            // Add filters
            if ($status) {
                $query .= " AND st.status = ?";
                $params[] = $status;
            }

            if ($category) {
                $query .= " AND st.category_id = ?";
                $params[] = $category;
            }

            if ($search) {
                $query .= " AND (st.subject ILIKE ? OR st.description ILIKE ?)";
                $params[] = "%{$search}%";
                $params[] = "%{$search}%";
            }

            $query .= "
                GROUP BY st.id, sc.name, sc.color, u.name
                ORDER BY st.last_activity_at DESC
                LIMIT ? OFFSET ?
            ";

            $params[] = $limit;
            $params[] = $offset;

            $stmt = $this->db->prepare($query);
            $stmt->execute($params);
            $tickets = $stmt->fetchAll();

            // Get total count for pagination
            $countQuery = "
                SELECT COUNT(*) as total
                FROM support_tickets st
                WHERE st.user_id = ?
            ";
            $countParams = [$userId];

            if ($status) {
                $countQuery .= " AND st.status = ?";
                $countParams[] = $status;
            }

            if ($category) {
                $countQuery .= " AND st.category_id = ?";
                $countParams[] = $category;
            }

            if ($search) {
                $countQuery .= " AND (st.subject ILIKE ? OR st.description ILIKE ?)";
                $countParams[] = "%{$search}%";
                $countParams[] = "%{$search}%";
            }

            $countStmt = $this->db->prepare($countQuery);
            $countStmt->execute($countParams);
            $total = $countStmt->fetch()['total'];

            return $this->response->success([
                'tickets' => $tickets,
                'pagination' => [
                    'page' => $page,
                    'limit' => $limit,
                    'total' => $total,
                    'pages' => ceil($total / $limit)
                ]
            ]);

        } catch (\Exception $e) {
            $this->logger->error('Failed to get user tickets: ' . $e->getMessage());
            return $this->response->error('Failed to retrieve tickets', 500);
        }
    }

    /**
     * Get single ticket details
     * GET /api/support/tickets/{id}
     */
    public function getTicket(Request $request, $ticketId)
    {
        try {
            $userId = $request->getUserId();

            // Get ticket details
            $stmt = $this->db->prepare("
                SELECT
                    st.*,
                    sc.name as category_name,
                    sc.color as category_color,
                    sc.description as category_description,
                    COALESCE(u.name, 'Unassigned') as assigned_agent_name,
                    COALESCE(u.email, '') as assigned_agent_email,
                    sa.average_response_time,
                    sa.average_resolution_time
                FROM support_tickets st
                LEFT JOIN support_categories sc ON st.category_id = sc.id
                LEFT JOIN users u ON st.assigned_agent_id = u.id
                LEFT JOIN support_agents sa ON st.assigned_agent_id = sa.user_id
                WHERE st.id = ? AND st.user_id = ?
            ");

            $stmt->execute([$ticketId, $userId]);
            $ticket = $stmt->fetch();

            if (!$ticket) {
                return $this->response->error('Ticket not found', 404);
            }

            // Get ticket messages
            $messagesStmt = $this->db->prepare("
                SELECT
                    stm.*,
                    COALESCE(u.name, 'System') as author_name,
                    u.email as author_email,
                    CASE WHEN stm.user_id = ? THEN true ELSE false END as is_mine
                FROM support_ticket_messages stm
                LEFT JOIN users u ON stm.user_id = u.id
                WHERE stm.ticket_id = ?
                ORDER BY stm.created_at ASC
            ");

            $messagesStmt->execute([$userId, $ticketId]);
            $messages = $messagesStmt->fetchAll();

            // Get ticket tags
            $tagsStmt = $this->db->prepare("
                SELECT st.name, st.color
                FROM support_ticket_tags st
                JOIN support_ticket_tag_relations str ON st.id = str.tag_id
                WHERE str.ticket_id = ?
                ORDER BY st.name
            ");

            $tagsStmt->execute([$ticketId]);
            $tags = $tagsStmt->fetchAll();

            // Get attachments
            $attachmentsStmt = $this->db->prepare("
                SELECT
                    COALESCE(sta.stored_filename, sta.filename) AS filename,
                    sta.original_filename,
                    sta.file_size,
                    sta.mime_type,
                    sta.created_at,
                    COALESCE(u.name, 'System') as uploaded_by_name
                FROM support_ticket_attachments sta
                LEFT JOIN users u ON sta.uploaded_by = u.id
                WHERE sta.ticket_id = ? AND sta.is_deleted = false
                ORDER BY sta.created_at DESC
            ");

            $attachmentsStmt->execute([$ticketId]);
            $attachments = $attachmentsStmt->fetchAll();

            // Mark messages as read
            $this->markMessagesAsRead($ticketId, $userId);

            return $this->response->success([
                'ticket' => $ticket,
                'messages' => $messages,
                'tags' => $tags,
                'attachments' => $attachments
            ]);

        } catch (\Exception $e) {
            $this->logger->error('Failed to get ticket: ' . $e->getMessage());
            return $this->response->error('Failed to retrieve ticket', 500);
        }
    }

    /**
     * Create new support ticket
     * POST /api/support/tickets
     */
    public function createTicket(Request $request)
    {
        try {
            $userId = $request->getUserId();
            $data = $request->getBody();

            // Validate input
            $validationRules = [
                'subject' => 'required|max:255',
                'description' => 'required',
                'category_id' => 'required|uuid', // support_categories.id is a UUID
                'priority' => 'in:low,medium,high,urgent'
            ];

            $validation = $this->validator->validate($data, $validationRules);
            if (!$validation) {
                return $this->response->error('Validation failed', 400, $this->validator->errors());
            }

            // Verify category exists and is active
            $categoryStmt = $this->db->prepare("
                SELECT id, default_priority, sla_hours
                FROM support_categories
                WHERE id = ? AND is_active = true
            ");
            $categoryStmt->execute([$data['category_id']]);
            $category = $categoryStmt->fetch();

            if (!$category) {
                return $this->response->error('Invalid category', 400);
            }

            // Generate ticket number
            $ticketNumber = $this->generateTicketNumber();

            // Set priority (use category default if not specified)
            $priority = $data['priority'] ?? $category['default_priority'];

            // Calculate due date based on SLA
            $dueDate = $this->calculateDueDate($priority, $category['sla_hours']);

            $this->db->beginTransaction();

            // Create ticket
            $stmt = $this->db->prepare("
                INSERT INTO support_tickets (
                    ticket_number, user_id, category_id, subject, description,
                    status, priority, created_by, due_date, source, device_info
                ) VALUES (?, ?, ?, ?, ?, 'open', ?, ?, ?, 'api', ?::jsonb)
                RETURNING id
            ");

            $deviceInfo = [
                'user_agent' => $_SERVER['HTTP_USER_AGENT'] ?? '',
                'ip_address' => $request->getClientIp(),
                'platform' => $data['platform'] ?? 'web'
            ];

            $stmt->execute([
                $ticketNumber,
                $userId,
                $data['category_id'],
                trim($data['subject']),
                trim($data['description']),
                $priority,
                $userId,
                $dueDate,
                json_encode($deviceInfo)
            ]);

            // UUID key: RETURNING, not lastInsertId() (PDO needs a sequence name on PostgreSQL)
            $ticketId = $stmt->fetchColumn();

            // Create initial message
            $messageStmt = $this->db->prepare("
                INSERT INTO support_ticket_messages (ticket_id, user_id, message, message_type)
                VALUES (?, ?, ?, 'text')
            ");
            $messageStmt->execute([$ticketId, $userId, trim($data['description'])]);

            // Add tags if provided
            if (isset($data['tags']) && is_array($data['tags'])) {
                $this->addTagsToTicket($ticketId, $data['tags'], $userId);
            }

            // Auto-assign ticket
            $assignmentResult = $this->assignmentEngine->autoAssignTicket($ticketId, $userId);

            $this->db->commit();

            // Log ticket creation
            $this->logger->info('Support ticket created', [
                'ticket_id' => $ticketId,
                'ticket_number' => $ticketNumber,
                'user_id' => $userId,
                'category_id' => $data['category_id'],
                'priority' => $priority
            ]);

            return $this->response->success([
                'ticket_id' => $ticketId,
                'ticket_number' => $ticketNumber,
                'status' => 'open',
                'priority' => $priority,
                'due_date' => $dueDate,
                'assignment' => $assignmentResult
            ], 'Ticket created successfully', 201);

        } catch (\Exception $e) {
            $this->db->rollBack();
            $this->logger->error('Failed to create ticket: ' . $e->getMessage());
            return $this->response->error('Failed to create ticket', 500);
        }
    }

    /**
     * Add message to ticket
     * POST /api/support/tickets/{id}/messages
     */
    public function addMessage(Request $request, $ticketId)
    {
        try {
            $userId = $request->getUserId();
            $data = $request->getBody();

            // Verify ticket ownership
            $ticketStmt = $this->db->prepare("
                SELECT id, status FROM support_tickets
                WHERE id = ? AND user_id = ?
            ");
            $ticketStmt->execute([$ticketId, $userId]);
            $ticket = $ticketStmt->fetch();

            if (!$ticket) {
                return $this->response->error('Ticket not found', 404);
            }

            if ($ticket['status'] === 'closed') {
                return $this->response->error('Cannot add messages to closed tickets', 400);
            }

            // Validate message
            $validationRules = [
                'message' => 'required'
            ];

            $validation = $this->validator->validate($data, $validationRules);
            if (!$validation) {
                return $this->response->error('Validation failed', 400, $this->validator->errors());
            }

            $this->db->beginTransaction();

            // Add message
            $stmt = $this->db->prepare("
                INSERT INTO support_ticket_messages (ticket_id, user_id, message, message_type)
                VALUES (?, ?, ?, 'text')
            ");
            $stmt->execute([$ticketId, $userId, trim($data['message'])]);

            // Update ticket last activity
            $updateStmt = $this->db->prepare("
                UPDATE support_tickets
                SET last_activity_at = NOW(), updated_at = NOW()
                WHERE id = ?
            ");
            $updateStmt->execute([$ticketId]);

            // If ticket is resolved, change status to waiting for admin
            if ($ticket['status'] === 'resolved') {
                $statusStmt = $this->db->prepare("
                    UPDATE support_tickets
                    SET status = 'waiting_for_admin'
                    WHERE id = ?
                ");
                $statusStmt->execute([$ticketId]);
            }

            $this->db->commit();

            return $this->response->success([
                'message' => 'Message added successfully'
            ]);

        } catch (\Exception $e) {
            $this->db->rollBack();
            $this->logger->error('Failed to add message: ' . $e->getMessage());
            return $this->response->error('Failed to add message', 500);
        }
    }

    /**
     * Attach a file to a ticket. The body is JSON: file_name, file_content (base64), file_type, file_size.
     * The stored MIME type is detected from the content; the claimed file_type is not trusted.
     * POST /api/support/uploadAttachment/{ticketId}
     */
    public function uploadAttachment(Request $request, $ticketId)
    {
        $data = $request->getBody();
        if (!is_array($data) || empty($data['file_name']) || !isset($data['file_content'])) {
            return $this->response->error('file_name and file_content are required', 400);
        }

        $content = base64_decode((string) $data['file_content'], true);
        if ($content === false) {
            return $this->response->error('file_content must be valid base64', 400);
        }

        if (strlen($content) > FileAttachmentManager::MAX_FILE_SIZE_GENERAL) {
            return $this->response->error('File size exceeds limit', 413);
        }

        $tmpPath = tempnam(sys_get_temp_dir(), 'tptatt');
        if ($tmpPath === false || file_put_contents($tmpPath, $content) === false) {
            return $this->response->error('Failed to store upload', 500);
        }

        try {
            $manager = new FileAttachmentManager($this->db, $this->logger);
            $result = $manager->uploadFiles($ticketId, $request->getUserId(), [[
                'name' => basename((string) $data['file_name']),
                'tmp_name' => $tmpPath,
                'error' => UPLOAD_ERR_OK,
                'size' => strlen($content),
            ]]);
        } finally {
            // The manager renames the file into storage on success; remove it only if it is still here
            if (file_exists($tmpPath)) {
                unlink($tmpPath);
            }
        }

        if (!$result['success']) {
            $message = $result['message'] ?? ($result['errors'][0] ?? 'Upload failed');

            // Same answer for "no such ticket" and "not yours", so ticket IDs cannot be probed
            if (str_contains($message, 'Access denied')) {
                return $this->response->error('Ticket not found', 404);
            }
            $status = str_contains($message, 'size exceeds') ? 413 : 400;
            return $this->response->error($message, $status);
        }

        return $this->response->created([
            'uploaded_files' => $result['uploaded_files'],
            'total_uploaded' => $result['total_uploaded']
        ], 'File attached');
    }

    /**
     * Update ticket status
     * PATCH /api/support/tickets/{id}/status
     */
    public function updateTicketStatus(Request $request, $ticketId)
    {
        try {
            $userId = $request->getUserId();
            $data = $request->getBody();

            // Verify ticket ownership
            $ticketStmt = $this->db->prepare("
                SELECT id, status FROM support_tickets
                WHERE id = ? AND user_id = ?
            ");
            $ticketStmt->execute([$ticketId, $userId]);
            $ticket = $ticketStmt->fetch();

            if (!$ticket) {
                return $this->response->error('Ticket not found', 404);
            }

            // Validate status
            $allowedStatuses = ['open', 'waiting_for_user', 'resolved'];
            if (!in_array($data['status'], $allowedStatuses)) {
                return $this->response->error('Invalid status', 400);
            }

            // Update status
            $stmt = $this->db->prepare("
                UPDATE support_tickets
                SET status = ?, updated_at = NOW()
                WHERE id = ?
            ");
            $stmt->execute([$data['status'], $ticketId]);

            // Add system message for status change
            $statusMessage = "User changed ticket status to: " . $data['status'];
            $messageStmt = $this->db->prepare("
                INSERT INTO support_ticket_messages (ticket_id, message, message_type, is_internal)
                VALUES (?, ?, 'system', true)
            ");
            $messageStmt->execute([$ticketId, $statusMessage]);

            return $this->response->success([
                'message' => 'Ticket status updated successfully'
            ]);

        } catch (\Exception $e) {
            $this->logger->error('Failed to update ticket status: ' . $e->getMessage());
            return $this->response->error('Failed to update ticket status', 500);
        }
    }

    /**
     * Get support categories
     * GET /api/support/categories
     */
    public function getCategories(Request $request)
    {
        try {
            $stmt = $this->db->prepare("
                SELECT
                    id,
                    name,
                    description,
                    icon,
                    color,
                    display_order,
                    default_priority,
                    sla_hours
                FROM support_categories
                WHERE is_active = true
                ORDER BY display_order, name
            ");

            $stmt->execute();
            $categories = $stmt->fetchAll();

            return $this->response->success(['categories' => $categories]);

        } catch (\Exception $e) {
            $this->logger->error('Failed to get categories: ' . $e->getMessage());
            return $this->response->error('Failed to retrieve categories', 500);
        }
    }

    /**
     * Submit ticket feedback
     * POST /api/support/tickets/{id}/feedback
     */
    public function submitFeedback(Request $request, $ticketId)
    {
        try {
            $userId = $request->getUserId();
            $data = $request->getBody();

            // Verify ticket ownership and status
            $ticketStmt = $this->db->prepare("
                SELECT id, status FROM support_tickets
                WHERE id = ? AND user_id = ? AND status = 'resolved'
            ");
            $ticketStmt->execute([$ticketId, $userId]);
            $ticket = $ticketStmt->fetch();

            if (!$ticket) {
                return $this->response->error('Ticket not found or not eligible for feedback', 404);
            }

            // Check if feedback already exists
            $feedbackCheckStmt = $this->db->prepare("
                SELECT id FROM support_ticket_feedback
                WHERE ticket_id = ? AND user_id = ?
            ");
            $feedbackCheckStmt->execute([$ticketId, $userId]);
            if ($feedbackCheckStmt->fetch()) {
                return $this->response->error('Feedback already submitted for this ticket', 400);
            }

            // Validate feedback
            $validationRules = [
                'rating' => 'required|numeric|min:1|max:5',
                'would_recommend' => 'boolean',
                'resolution_satisfaction' => 'in:very_satisfied,satisfied,neutral,dissatisfied,very_dissatisfied',
                'response_time_satisfaction' => 'in:very_satisfied,satisfied,neutral,dissatisfied,very_dissatisfied'
            ];

            $validation = $this->validator->validate($data, $validationRules);
            if (!$validation) {
                return $this->response->error('Validation failed', 400, $this->validator->errors());
            }

            // Insert feedback
            $stmt = $this->db->prepare("
                INSERT INTO support_ticket_feedback (
                    ticket_id, user_id, rating, feedback, would_recommend,
                    resolution_satisfaction, response_time_satisfaction,
                    additional_comments
                ) VALUES (?, ?, ?, ?, ?, ?, ?, ?)
            ");

            $stmt->execute([
                $ticketId,
                $userId,
                $data['rating'],
                $data['feedback'] ?? null,
                $data['would_recommend'] ?? null,
                $data['resolution_satisfaction'] ?? null,
                $data['response_time_satisfaction'] ?? null,
                $data['additional_comments'] ?? null
            ]);

            return $this->response->success([
                'message' => 'Feedback submitted successfully'
            ]);

        } catch (\Exception $e) {
            $this->logger->error('Failed to submit feedback: ' . $e->getMessage());
            return $this->response->error('Failed to submit feedback', 500);
        }
    }

    /**
     * Get knowledge base articles
     * GET /api/support/knowledge-base
     */
    public function getKnowledgeBase(Request $request)
    {
        try {
            $category = $request->getQuery('category');
            $search = $request->getQuery('search');
            $limit = (int) ($request->getQuery('limit') ?? 20);

            $query = "
                SELECT
                    kb.id,
                    kb.title,
                    kb.content,
                    kb.view_count,
                    kb.helpful_count,
                    kb.created_at,
                    sc.name as category_name,
                    u.name as author_name
                FROM support_knowledge_base kb
                LEFT JOIN support_categories sc ON kb.category_id = sc.id
                LEFT JOIN users u ON kb.created_by = u.id
                WHERE kb.is_published = true
            ";

            $params = [];

            if ($category) {
                $query .= " AND kb.category_id = ?";
                $params[] = $category;
            }

            if ($search) {
                $query .= " AND (kb.title ILIKE ? OR kb.content ILIKE ?)";
                $params[] = "%{$search}%";
                $params[] = "%{$search}%";
            }

            $query .= " ORDER BY kb.view_count DESC, kb.created_at DESC LIMIT ?";
            $params[] = $limit;

            $stmt = $this->db->prepare($query);
            $stmt->execute($params);
            $articles = $stmt->fetchAll();

            return $this->response->success(['articles' => $articles]);

        } catch (\Exception $e) {
            $this->logger->error('Failed to get knowledge base: ' . $e->getMessage());
            return $this->response->error('Failed to retrieve knowledge base', 500);
        }
    }

    /**
     * Mark ticket messages as read
     */
    private function markMessagesAsRead($ticketId, $userId)
    {
        $stmt = $this->db->prepare("
            UPDATE support_ticket_messages
            SET is_read = true, read_at = NOW()
            WHERE ticket_id = ? AND user_id != ? AND is_read = false
        ");
        $stmt->execute([$ticketId, $userId]);
    }

    /**
     * Generate unique ticket number
     */
    private function generateTicketNumber()
    {
        do {
            $ticketNumber = 'TKT-' . date('Y') . '-' . strtoupper(substr(md5(uniqid()), 0, 8));
            $stmt = $this->db->prepare("SELECT id FROM support_tickets WHERE ticket_number = ?");
            $stmt->execute([$ticketNumber]);
        } while ($stmt->fetch());

        return $ticketNumber;
    }

    /**
     * Calculate due date based on priority and SLA
     */
    private function calculateDueDate($priority, $slaHours)
    {
        // Get SLA policy for this priority
        $stmt = $this->db->prepare("
            SELECT response_time_hours, resolution_time_hours
            FROM support_sla_policies
            WHERE priority = ? AND is_active = true
            ORDER BY id DESC LIMIT 1
        ");
        $stmt->execute([$priority]);
        $sla = $stmt->fetch();

        $resolutionHours = $sla ? $sla['resolution_time_hours'] : $slaHours;

        // Calculate due date (considering business hours if needed)
        $dueDate = new \DateTime();
        $dueDate->modify("+{$resolutionHours} hours");

        return $dueDate->format('Y-m-d H:i:s');
    }

    /**
     * Add tags to ticket
     */
    private function addTagsToTicket($ticketId, $tagNames, $userId)
    {
        foreach ($tagNames as $tagName) {
            // Get or create tag
            $tagStmt = $this->db->prepare("
                SELECT id FROM support_ticket_tags WHERE name = ?
            ");
            $tagStmt->execute([$tagName]);
            $tag = $tagStmt->fetch();

            if (!$tag) {
                // Create new tag
                $insertTagStmt = $this->db->prepare("
                    INSERT INTO support_ticket_tags (name) VALUES (?)
                    RETURNING id
                ");
                $insertTagStmt->execute([$tagName]);
                $tagId = $insertTagStmt->fetchColumn();
            } else {
                $tagId = $tag['id'];
            }

            // Add tag relation
            $relationStmt = $this->db->prepare("
                INSERT INTO support_ticket_tag_relations (ticket_id, tag_id, added_by)
                VALUES (?, ?, ?)
                ON CONFLICT (ticket_id, tag_id) DO NOTHING
            ");
            $relationStmt->execute([$ticketId, $tagId, $userId]);
        }
    }
}
