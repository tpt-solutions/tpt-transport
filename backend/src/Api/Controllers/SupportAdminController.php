<?php

namespace TPT\Api\Controllers;

use TPT\Core\Response;
use TPT\Core\Request;
use TPT\Core\Validator;
use TPT\Core\Database;
use TPT\Core\SupportAssignmentEngine;
use TPT\Core\Logger;
use TPT\Models\SupportTicket;

/**
 * Support Admin Controller - Handles administrative support operations
 * Provides endpoints for support agents and administrators to manage tickets
 */
class SupportAdminController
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
     * Get all tickets for admin/agent view
     * GET /api/admin/support/tickets
     */
    public function getAllTickets(Request $request)
    {
        try {
            $userId = $request->getUserId();
            $page = (int) ($request->getQuery('page') ?? 1);
            $limit = (int) ($request->getQuery('limit') ?? 20);
            $status = $request->getQuery('status');
            $priority = $request->getQuery('priority');
            $category = $request->getQuery('category');
            $assigned_to = $request->getQuery('assigned_to');
            $search = $request->getQuery('search');
            $sort_by = $request->getQuery('sort_by') ?? 'last_activity_at';
            $sort_order = $request->getQuery('sort_order') ?? 'DESC';

            $offset = ($page - 1) * $limit;

            // Build query
            $query = "
                SELECT
                    st.id,
                    st.ticket_number,
                    st.subject,
                    st.status,
                    st.priority,
                    st.created_at,
                    st.last_activity_at,
                    st.due_date,
                    st.source,
                    sc.name as category_name,
                    sc.color as category_color,
                    u.name as user_name,
                    u.email as user_email,
                    COALESCE(sa.name, 'Unassigned') as assigned_agent_name,
                    COUNT(stm.id) as message_count,
                    COUNT(CASE WHEN stm.is_read = false AND stm.user_id != st.user_id THEN 1 END) as unread_messages,
                    CASE WHEN st.due_date < NOW() AND st.status NOT IN ('resolved', 'closed') THEN true ELSE false END as is_overdue
                FROM support_tickets st
                LEFT JOIN support_categories sc ON st.category_id = sc.id
                LEFT JOIN users u ON st.user_id = u.id
                LEFT JOIN support_agents sag ON st.assigned_agent_id = sag.user_id
                LEFT JOIN users sa ON sag.user_id = sa.id
                LEFT JOIN support_ticket_messages stm ON st.id = stm.ticket_id
            ";

            $params = [];
            $whereConditions = [];

            // Add filters
            if ($status) {
                $whereConditions[] = "st.status = ?";
                $params[] = $status;
            }

            if ($priority) {
                $whereConditions[] = "st.priority = ?";
                $params[] = $priority;
            }

            if ($category) {
                $whereConditions[] = "st.category_id = ?";
                $params[] = $category;
            }

            if ($assigned_to) {
                if ($assigned_to === 'unassigned') {
                    $whereConditions[] = "st.assigned_agent_id IS NULL";
                } else {
                    $whereConditions[] = "st.assigned_agent_id = ?";
                    $params[] = $assigned_to;
                }
            }

            if ($search) {
                $whereConditions[] = "(st.subject ILIKE ? OR st.description ILIKE ? OR u.name ILIKE ? OR u.email ILIKE ?)";
                $params[] = "%{$search}%";
                $params[] = "%{$search}%";
                $params[] = "%{$search}%";
                $params[] = "%{$search}%";
            }

            if (!empty($whereConditions)) {
                $query .= " WHERE " . implode(" AND ", $whereConditions);
            }

            $query .= "
                GROUP BY st.id, sc.name, sc.color, u.name, u.email, sa.name
                ORDER BY {$sort_by} {$sort_order}
                LIMIT ? OFFSET ?
            ";

            $params[] = $limit;
            $params[] = $offset;

            $stmt = $this->db->prepare($query);
            $stmt->execute($params);
            $tickets = $stmt->fetchAll();

            // Get total count for pagination
            $countQuery = "
                SELECT COUNT(DISTINCT st.id) as total
                FROM support_tickets st
                LEFT JOIN support_categories sc ON st.category_id = sc.id
                LEFT JOIN users u ON st.user_id = u.id
            ";

            if (!empty($whereConditions)) {
                $countQuery .= " WHERE " . implode(" AND ", $whereConditions);
            }

            $countStmt = $this->db->prepare($countQuery);
            $countStmt->execute(array_slice($params, 0, -2)); // Remove limit and offset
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
            $this->logger->error('Failed to get all tickets: ' . $e->getMessage());
            return $this->response->error('Failed to retrieve tickets', 500);
        }
    }

    /**
     * Get single ticket details for admin/agent
     * GET /api/admin/support/tickets/{id}
     */
    public function getTicket(Request $request, $ticketId)
    {
        try {
            $stmt = $this->db->prepare("
                SELECT
                    st.*,
                    sc.name as category_name,
                    sc.color as category_color,
                    sc.description as category_description,
                    u.name as user_name,
                    u.email as user_email,
                    COALESCE(sa.name, 'Unassigned') as assigned_agent_name,
                    COALESCE(sa.email, '') as assigned_agent_email,
                    sag.average_response_time,
                    sag.average_resolution_time,
                    CASE WHEN st.due_date < NOW() AND st.status NOT IN ('resolved', 'closed') THEN true ELSE false END as is_overdue
                FROM support_tickets st
                LEFT JOIN support_categories sc ON st.category_id = sc.id
                LEFT JOIN users u ON st.user_id = u.id
                LEFT JOIN support_agents sag ON st.assigned_agent_id = sag.user_id
                LEFT JOIN users sa ON sag.user_id = sa.id
                WHERE st.id = ?
            ");

            $stmt->execute([$ticketId]);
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
                    CASE WHEN stm.user_id = (SELECT st.user_id FROM support_tickets st WHERE st.id = stm.ticket_id)
                         THEN 'user' ELSE 'agent' END as author_type
                FROM support_ticket_messages stm
                LEFT JOIN users u ON stm.user_id = u.id
                WHERE stm.ticket_id = ?
                ORDER BY stm.created_at ASC
            ");

            $messagesStmt->execute([$ticketId]);
            $messages = $messagesStmt->fetchAll();

            // Get ticket tags
            $tagsStmt = $this->db->prepare("
                SELECT st.name, st.color, str.added_by, u.name as added_by_name
                FROM support_ticket_tags st
                JOIN support_ticket_tag_relations str ON st.id = str.tag_id
                LEFT JOIN users u ON str.added_by = u.id
                WHERE str.ticket_id = ?
                ORDER BY st.name
            ");

            $tagsStmt->execute([$ticketId]);
            $tags = $tagsStmt->fetchAll();

            // Get attachments
            $attachmentsStmt = $this->db->prepare("
                SELECT
                    sta.*,
                    COALESCE(u.name, 'System') as uploaded_by_name
                FROM support_ticket_attachments sta
                LEFT JOIN users u ON sta.uploaded_by = u.id
                WHERE sta.ticket_id = ? AND sta.is_deleted = false
                ORDER BY sta.created_at DESC
            ");

            $attachmentsStmt->execute([$ticketId]);
            $attachments = $attachmentsStmt->fetchAll();

            // Get assignment history
            $assignmentStmt = $this->db->prepare("
                SELECT
                    sta.*,
                    COALESCE(u1.name, 'System') as assigned_by_name,
                    COALESCE(u2.name, 'System') as unassigned_by_name
                FROM support_ticket_assignments sta
                LEFT JOIN users u1 ON sta.assigned_by = u1.id
                LEFT JOIN users u2 ON sta.unassigned_by = u2.id
                WHERE sta.ticket_id = ?
                ORDER BY sta.assigned_at DESC
            ");

            $assignmentStmt->execute([$ticketId]);
            $assignmentHistory = $assignmentStmt->fetchAll();

            // Get SLA tracking
            $slaStmt = $this->db->prepare("
                SELECT * FROM support_ticket_sla_tracking
                WHERE ticket_id = ?
                ORDER BY created_at DESC LIMIT 1
            ");

            $slaStmt->execute([$ticketId]);
            $slaTracking = $slaStmt->fetch();

            return $this->response->success([
                'ticket' => $ticket,
                'messages' => $messages,
                'tags' => $tags,
                'attachments' => $attachments,
                'assignment_history' => $assignmentHistory,
                'sla_tracking' => $slaTracking
            ]);

        } catch (\Exception $e) {
            $this->logger->error('Failed to get ticket: ' . $e->getMessage());
            return $this->response->error('Failed to retrieve ticket', 500);
        }
    }

    /**
     * Assign ticket to agent
     * POST /api/admin/support/tickets/{id}/assign
     */
    public function assignTicket(Request $request, $ticketId)
    {
        try {
            $userId = $request->getUserId();
            $data = $request->getBody();

            // Validate input
            $validationRules = [
                'agent_id' => 'required|uuid', // support_agents.user_id is a UUID
                'reason' => 'max:500'
            ];

            $validation = $this->validator->validate($data, $validationRules);
            if (!$validation) {
                return $this->response->error('Validation failed', 400, $this->validator->errors());
            }

            // Verify ticket exists
            $ticketStmt = $this->db->prepare("SELECT id, status FROM support_tickets WHERE id = ?");
            $ticketStmt->execute([$ticketId]);
            $ticket = $ticketStmt->fetch();

            if (!$ticket) {
                return $this->response->error('Ticket not found', 404);
            }

            // Verify agent exists and is active
            $agentStmt = $this->db->prepare("
                SELECT sa.id, sa.user_id, sa.is_active, sa.current_ticket_count, sa.max_concurrent_tickets
                FROM support_agents sa
                WHERE sa.user_id = ? AND sa.is_active = true
            ");
            $agentStmt->execute([$data['agent_id']]);
            $agent = $agentStmt->fetch();

            if (!$agent) {
                return $this->response->error('Agent not found or inactive', 400);
            }

            // Check agent capacity
            if ($agent['current_ticket_count'] >= $agent['max_concurrent_tickets']) {
                return $this->response->error('Agent is at maximum capacity', 400);
            }

            $this->db->beginTransaction();

            // Update ticket assignment
            $updateStmt = $this->db->prepare("
                UPDATE support_tickets
                SET assigned_agent_id = ?, updated_at = NOW()
                WHERE id = ?
            ");
            $updateStmt->execute([$data['agent_id'], $ticketId]);

            // Create assignment record
            $assignmentStmt = $this->db->prepare("
                INSERT INTO support_ticket_assignments
                (ticket_id, agent_id, assigned_by, assignment_reason)
                VALUES (?, ?, ?, ?)
            ");
            $assignmentStmt->execute([
                $ticketId,
                $agent['id'],
                $userId,
                $data['reason'] ?? 'Manually assigned by admin'
            ]);

            // Update agent workload
            $workloadStmt = $this->db->prepare("
                UPDATE support_agents
                SET current_ticket_count = current_ticket_count + 1
                WHERE id = ?
            ");
            $workloadStmt->execute([$agent['id']]);

            // Add system message
            $messageStmt = $this->db->prepare("
                INSERT INTO support_ticket_messages (ticket_id, message, message_type, is_internal)
                VALUES (?, ?, 'system', true)
            ");
            $messageStmt->execute([$ticketId, "Ticket assigned to agent"]);

            $this->db->commit();

            // Log assignment
            $this->logger->info('Ticket manually assigned', [
                'ticket_id' => $ticketId,
                'agent_id' => $data['agent_id'],
                'assigned_by' => $userId
            ]);

            return $this->response->success([
                'message' => 'Ticket assigned successfully'
            ]);

        } catch (\Exception $e) {
            $this->db->rollBack();
            $this->logger->error('Failed to assign ticket: ' . $e->getMessage());
            return $this->response->error('Failed to assign ticket', 500);
        }
    }

    /**
     * Update ticket status
     * PATCH /api/admin/support/tickets/{id}/status
     */
    public function updateTicketStatus(Request $request, $ticketId)
    {
        try {
            $userId = $request->getUserId();
            $data = $request->getBody();

            // Validate input
            $validationRules = [
                'status' => 'required|in:open,in_progress,waiting_for_user,waiting_for_admin,resolved,closed,escalated',
                'resolution' => 'max:1000',
                'internal_notes' => 'max:2000'
            ];

            $validation = $this->validator->validate($data, $validationRules);
            if (!$validation) {
                return $this->response->error('Validation failed', 400, $this->validator->errors());
            }

            // Verify ticket exists
            $ticketStmt = $this->db->prepare("SELECT id, status FROM support_tickets WHERE id = ?");
            $ticketStmt->execute([$ticketId]);
            $ticket = $ticketStmt->fetch();

            if (!$ticket) {
                return $this->response->error('Ticket not found', 404);
            }

            $this->db->beginTransaction();

            $updateData = ['status' => $data['status']];
            $updateFields = ['status = ?'];

            // Handle status-specific logic
            if ($data['status'] === 'resolved') {
                $updateData['resolved_at'] = date('Y-m-d H:i:s');
                $updateFields[] = 'resolved_at = ?';
            } elseif ($data['status'] === 'closed') {
                $updateData['closed_at'] = date('Y-m-d H:i:s');
                $updateFields[] = 'closed_at = ?';
            }

            $updateFields[] = 'updated_at = NOW()';

            // Update ticket
            $updateStmt = $this->db->prepare("
                UPDATE support_tickets
                SET " . implode(', ', $updateFields) . "
                WHERE id = ?
            ");

            $params = array_values($updateData);
            $params[] = $ticketId;
            $updateStmt->execute($params);

            // Add system message for status change
            $statusMessage = "Status changed to: " . $data['status'];
            if (isset($data['resolution'])) {
                $statusMessage .= "\n\nResolution: " . $data['resolution'];
            }

            $messageStmt = $this->db->prepare("
                INSERT INTO support_ticket_messages (ticket_id, user_id, message, message_type, is_internal)
                VALUES (?, ?, ?, 'system', ?)
            ");
            $messageStmt->execute([
                $ticketId,
                $userId,
                $statusMessage,
                isset($data['internal_notes']) ? 't' : 'f'
            ]);

            // Add internal notes if provided
            if (isset($data['internal_notes'])) {
                $notesStmt = $this->db->prepare("
                    INSERT INTO support_ticket_messages (ticket_id, user_id, message, message_type, is_internal)
                    VALUES (?, ?, ?, 'internal_note', true)
                ");
                $notesStmt->execute([$ticketId, $userId, $data['internal_notes']]);
            }

            // Update agent workload if ticket is resolved/closed
            if (in_array($data['status'], ['resolved', 'closed'])) {
                $this->updateAgentWorkloadOnClosure($ticketId);
            }

            $this->db->commit();

            return $this->response->success([
                'message' => 'Ticket status updated successfully'
            ]);

        } catch (\Exception $e) {
            $this->db->rollBack();
            $this->logger->error('Failed to update ticket status: ' . $e->getMessage());
            return $this->response->error('Failed to update ticket status', 500);
        }
    }

    /**
     * Add message to ticket (admin/agent)
     * POST /api/admin/support/tickets/{id}/messages
     */
    public function addMessage(Request $request, $ticketId)
    {
        try {
            $userId = $request->getUserId();
            $data = $request->getBody();

            // Validate input
            $validationRules = [
                'message' => 'required',
                'is_internal' => 'boolean'
            ];

            $validation = $this->validator->validate($data, $validationRules);
            if (!$validation) {
                return $this->response->error('Validation failed', 400, $this->validator->errors());
            }

            // Verify ticket exists
            $ticketStmt = $this->db->prepare("SELECT id, status FROM support_tickets WHERE id = ?");
            $ticketStmt->execute([$ticketId]);
            $ticket = $ticketStmt->fetch();

            if (!$ticket) {
                return $this->response->error('Ticket not found', 404);
            }

            if ($ticket['status'] === 'closed') {
                return $this->response->error('Cannot add messages to closed tickets', 400);
            }

            $this->db->beginTransaction();

            // Add message
            $stmt = $this->db->prepare("
                INSERT INTO support_ticket_messages (ticket_id, user_id, message, message_type, is_internal)
                VALUES (?, ?, ?, 'text', ?)
            ");
            $stmt->execute([
                $ticketId,
                $userId,
                trim($data['message']),
                !empty($data['is_internal']) ? 't' : 'f'
            ]);

            // Update ticket last activity
            $updateStmt = $this->db->prepare("
                UPDATE support_tickets
                SET last_activity_at = NOW(), updated_at = NOW()
                WHERE id = ?
            ");
            $updateStmt->execute([$ticketId]);

            // If message is not internal and ticket is resolved, change status
            if (($data['is_internal'] ?? false) === false && $ticket['status'] === 'resolved') {
                $statusStmt = $this->db->prepare("
                    UPDATE support_tickets
                    SET status = 'waiting_for_user'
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
     * Update ticket priority
     * PATCH /api/admin/support/tickets/{id}/priority
     */
    public function updatePriority(Request $request, $ticketId)
    {
        try {
            $userId = $request->getUserId();
            $data = $request->getBody();

            // Validate input
            $validationRules = [
                'priority' => 'required|in:low,medium,high,urgent'
            ];

            $validation = $this->validator->validate($data, $validationRules);
            if (!$validation) {
                return $this->response->error('Validation failed', 400, $this->validator->errors());
            }

            // Verify ticket exists
            $ticketStmt = $this->db->prepare("SELECT id, priority FROM support_tickets WHERE id = ?");
            $ticketStmt->execute([$ticketId]);
            $ticket = $ticketStmt->fetch();

            if (!$ticket) {
                return $this->response->error('Ticket not found', 404);
            }

            // Update priority
            $stmt = $this->db->prepare("
                UPDATE support_tickets
                SET priority = ?, updated_at = NOW()
                WHERE id = ?
            ");
            $stmt->execute([$data['priority'], $ticketId]);

            // Add system message
            $messageStmt = $this->db->prepare("
                INSERT INTO support_ticket_messages (ticket_id, user_id, message, message_type, is_internal)
                VALUES (?, ?, ?, 'system', true)
            ");
            $messageStmt->execute([
                $ticketId,
                $userId,
                "Priority changed from {$ticket['priority']} to {$data['priority']}"
            ]);

            // Recalculate due date based on new priority
            $this->recalculateDueDate($ticketId, $data['priority']);

            return $this->response->success([
                'message' => 'Priority updated successfully'
            ]);

        } catch (\Exception $e) {
            $this->logger->error('Failed to update priority: ' . $e->getMessage());
            return $this->response->error('Failed to update priority', 500);
        }
    }

    /**
     * Add tags to ticket
     * POST /api/admin/support/tickets/{id}/tags
     */
    public function addTags(Request $request, $ticketId)
    {
        try {
            $userId = $request->getUserId();
            $data = $request->getBody();

            // Validate input
            $validationRules = [
                'tags' => 'required|array'
            ];

            $validation = $this->validator->validate($data, $validationRules);
            if (!$validation) {
                return $this->response->error('Validation failed', 400, $this->validator->errors());
            }

            // Verify ticket exists
            $ticketStmt = $this->db->prepare("SELECT id FROM support_tickets WHERE id = ?");
            $ticketStmt->execute([$ticketId]);
            if (!$ticketStmt->fetch()) {
                return $this->response->error('Ticket not found', 404);
            }

            $this->db->beginTransaction();

            foreach ($data['tags'] as $tagName) {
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

                // Add tag relation (ignore if already exists)
                $relationStmt = $this->db->prepare("
                    INSERT INTO support_ticket_tag_relations (ticket_id, tag_id, added_by)
                    VALUES (?, ?, ?)
                    ON CONFLICT (ticket_id, tag_id) DO NOTHING
                ");
                $relationStmt->execute([$ticketId, $tagId, $userId]);
            }

            $this->db->commit();

            return $this->response->success([
                'message' => 'Tags added successfully'
            ]);

        } catch (\Exception $e) {
            $this->db->rollBack();
            $this->logger->error('Failed to add tags: ' . $e->getMessage());
            return $this->response->error('Failed to add tags', 500);
        }
    }

    /**
     * Open tickets nobody is assigned to, oldest first
     * GET /api/supportadmin/getUnassignedQueue
     */
    public function getUnassignedQueue(Request $request)
    {
        try {
            $tickets = $this->db->fetchAll("
                SELECT t.id, t.subject, t.priority, t.status, t.created_at,
                       COALESCE(c.name, 'Uncategorised') AS category,
                       COALESCE(u.name, u.email) AS customer_name,
                       NULL::uuid AS agent_id
                FROM support_tickets t
                LEFT JOIN support_categories c ON c.id = t.category_id
                LEFT JOIN users u ON u.id = t.user_id
                WHERE t.assigned_agent_id IS NULL
                  AND t.status IN ('open', 'waiting_for_admin', 'escalated')
                ORDER BY CASE t.priority
                    WHEN 'urgent' THEN 1 WHEN 'high' THEN 2 WHEN 'medium' THEN 3 ELSE 4 END,
                    t.created_at
                LIMIT 100
            ");

            return $this->response->success(['tickets' => $tickets]);

        } catch (\Exception $e) {
            $this->logger->error('Failed to get unassigned queue: ' . $e->getMessage());
            return $this->response->error('Failed to retrieve the unassigned queue', 500);
        }
    }

    /**
     * Each active agent with the tickets they hold now. workload is held / max concurrent (0 to 1+).
     * GET /api/supportadmin/getAgentWorkload
     */
    public function getAgentWorkload(Request $request)
    {
        try {
            $agents = $this->db->fetchAll("
                SELECT sa.id, COALESCE(u.name, u.email) AS name,
                       sa.max_concurrent_tickets,
                       COUNT(t.id) FILTER (WHERE t.status NOT IN ('resolved', 'closed')) AS active_tickets
                FROM support_agents sa
                JOIN users u ON u.id = sa.user_id
                LEFT JOIN support_tickets t ON t.assigned_agent_id = sa.user_id
                WHERE sa.is_active = true
                GROUP BY sa.id, u.name, u.email, sa.max_concurrent_tickets
                ORDER BY name
            ");

            foreach ($agents as &$agent) {
                $max = max(1, (int) $agent['max_concurrent_tickets']);
                $agent['active_tickets'] = (int) $agent['active_tickets'];
                $agent['workload'] = round($agent['active_tickets'] / $max, 4);
                $agent['available'] = $agent['active_tickets'] < $max;
            }
            unset($agent);

            return $this->response->success(['agents' => $agents]);

        } catch (\Exception $e) {
            $this->logger->error('Failed to get agent workload: ' . $e->getMessage());
            return $this->response->error('Failed to retrieve agent workload', 500);
        }
    }

    /**
     * Daily SLA compliance over the last 30 days, from the tracked tickets created each day.
     * Only days with tracked tickets appear. overall_trend is the average of the last 7 such
     * days minus the average of the 7 before, in percentage points (null if either side is empty).
     * GET /api/supportadmin/getSlaTrends
     */
    public function getSlaTrends(Request $request)
    {
        try {
            $rows = $this->db->fetchAll("
                SELECT DATE(t.created_at) AS day,
                       COUNT(*) AS total,
                       COUNT(*) FILTER (WHERE NOT (sla.is_response_sla_breached OR sla.is_resolution_sla_breached)) AS met
                FROM support_ticket_sla_tracking sla
                JOIN support_tickets t ON t.id = sla.ticket_id
                WHERE t.created_at >= NOW() - INTERVAL '30 days'
                GROUP BY DATE(t.created_at)
                ORDER BY day
            ");

            $points = [];
            foreach ($rows as $row) {
                $total = (int) $row['total'];
                if ($total === 0) {
                    continue;
                }
                $points[] = [
                    'date' => $row['day'],
                    'compliance' => round(((int) $row['met']) / $total, 4),
                ];
            }

            $values = array_column($points, 'compliance');
            $trend = null;
            if (count($values) >= 2) {
                $recent = array_slice($values, -7);
                // The seven days before the recent seven (fewer if there are not seven)
                $previous = array_slice($values, max(0, count($values) - 14), min(7, count($values) - 7));
                if ($previous) {
                    $trend = round((array_sum($recent) / count($recent) - array_sum($previous) / count($previous)) * 100, 1);
                }
            }

            return $this->response->success([
                'points' => $points,
                'best_day' => $values ? max($values) : null,
                'worst_day' => $values ? min($values) : null,
                'overall_trend' => $trend,
            ]);

        } catch (\Exception $e) {
            $this->logger->error('Failed to get SLA trends: ' . $e->getMessage());
            return $this->response->error('Failed to retrieve SLA trends', 500);
        }
    }

    /**
     * SLA policies: one per category and priority, with their response and resolution targets
     * GET /api/supportadmin/getSlaPolicies
     */
    public function getSlaPolicies(Request $request)
    {
        try {
            $policies = $this->db->fetchAll("
                SELECT p.id, p.name, p.priority, p.response_time_hours, p.resolution_time_hours,
                       p.business_hours_only, p.is_active,
                       COALESCE(c.name, 'All categories') AS category_name
                FROM support_sla_policies p
                LEFT JOIN support_categories c ON c.id = p.category_id
                ORDER BY category_name, CASE p.priority
                    WHEN 'urgent' THEN 1 WHEN 'high' THEN 2 WHEN 'medium' THEN 3 ELSE 4 END
            ");

            return $this->response->success(['policies' => $policies]);

        } catch (\Exception $e) {
            $this->logger->error('Failed to get SLA policies: ' . $e->getMessage());
            return $this->response->error('Failed to retrieve SLA policies', 500);
        }
    }

    /**
     * Change one SLA policy's targets. Needs support.supervisor.manage_sla.
     * PUT /api/supportadmin/updateSlaPolicy/{policyId}
     */
    public function updateSlaPolicy(Request $request, $policyId)
    {
        try {
            $userId = $request->getUserId();
            if ($userId === null || !(new \TPT\Core\RBAC($this->db))->hasPermission($userId, 'support.supervisor.manage_sla')) {
                return $this->response->error('Insufficient permissions', 403);
            }

            $data = $request->getBody() ?? [];
            $validation = $this->validator->validate($data, [
                'response_time_hours' => 'required|integer|min:1|max:720',
                'resolution_time_hours' => 'required|integer|min:1|max:2160',
            ]);
            if (!$validation) {
                return $this->response->error('Validation failed', 422, $this->validator->errors());
            }

            $response = (int) $data['response_time_hours'];
            $resolution = (int) $data['resolution_time_hours'];
            if ($resolution < $response) {
                return $this->response->error('Resolution time cannot be shorter than the response time', 422);
            }

            $exists = $this->db->fetchOne("SELECT id FROM support_sla_policies WHERE id = ?", [$policyId]);
            if (!$exists) {
                return $this->response->error('SLA policy not found', 404);
            }

            $this->db->update('support_sla_policies', [
                'response_time_hours' => $response,
                'resolution_time_hours' => $resolution,
                'updated_at' => date('c'),
            ], 'id = ?', [$policyId]);

            $this->logger->info("SLA policy {$policyId} changed to {$response}h response, {$resolution}h resolution by {$userId}");

            return $this->response->success(['message' => 'SLA policy updated']);

        } catch (\Exception $e) {
            $this->logger->error('Failed to update SLA policy: ' . $e->getMessage());
            return $this->response->error('Failed to update SLA policy', 500);
        }
    }

    /**
     * Team and per-agent performance, all time, from the tickets assigned to each agent.
     * Response times are minutes from ticket creation to first response. Satisfaction is
     * agents' stored rating on a 0 to 5 scale, shown as a fraction of 5. Trends need history the
     * app does not keep, so they are null.
     * GET /api/supportadmin/getTeamPerformance
     */
    public function getTeamPerformance(Request $request)
    {
        try {
            $agents = $this->db->fetchAll("
                SELECT sa.user_id,
                       COALESCE(u.name, u.email) AS name,
                       sa.satisfaction_rating,
                       COUNT(t.id) AS assigned,
                       COUNT(t.id) FILTER (WHERE t.status IN ('resolved', 'closed')) AS resolved,
                       AVG(EXTRACT(EPOCH FROM (t.first_response_at - t.created_at)) / 60)
                           FILTER (WHERE t.first_response_at IS NOT NULL) AS avg_response_minutes
                FROM support_agents sa
                JOIN users u ON u.id = sa.user_id
                LEFT JOIN support_tickets t ON t.assigned_agent_id = sa.user_id
                WHERE sa.is_active = true
                GROUP BY sa.user_id, u.name, u.email, sa.satisfaction_rating
                ORDER BY name
            ");

            if (empty($agents)) {
                return $this->response->success(['performance' => null]);
            }

            $totalAssigned = 0;
            $totalResolved = 0;
            $rated = [];
            $rows = [];
            foreach ($agents as $agent) {
                $assigned = (int) $agent['assigned'];
                $resolved = (int) $agent['resolved'];
                $rating = (float) $agent['satisfaction_rating'];
                $totalAssigned += $assigned;
                $totalResolved += $resolved;
                if ($rating > 0) {
                    $rated[] = $rating;
                }
                $rows[] = [
                    'name' => $agent['name'],
                    'tickets_resolved' => $resolved,
                    'avg_response_time' => $agent['avg_response_minutes'] !== null
                        ? round((float) $agent['avg_response_minutes'], 1) : null,
                    'resolution_rate' => $assigned > 0 ? round($resolved / $assigned, 4) : null,
                    'csat_score' => $rating > 0 ? round($rating / 5, 4) : null,
                    'rating' => (int) round($rating),
                ];
            }

            $teamResponse = $this->db->fetchValue("
                SELECT AVG(EXTRACT(EPOCH FROM (first_response_at - created_at)) / 60)
                FROM support_tickets
                WHERE first_response_at IS NOT NULL AND assigned_agent_id IS NOT NULL
            ");

            return $this->response->success(['performance' => [
                'avg_response_time' => $teamResponse !== null ? round((float) $teamResponse, 1) : null,
                'resolution_rate' => $totalAssigned > 0 ? round($totalResolved / $totalAssigned, 4) : null,
                'csat_score' => $rated ? round(array_sum($rated) / count($rated) / 5, 4) : null,
                'response_trend' => null,
                'resolution_trend' => null,
                'csat_trend' => null,
                'agents' => $rows,
            ]]);

        } catch (\Exception $e) {
            $this->logger->error('Failed to get team performance: ' . $e->getMessage());
            return $this->response->error('Failed to retrieve team performance', 500);
        }
    }

    /**
     * Weekly availability of support agents, one entry per agent per day, with each available
     * period as whole hours. day_of_week follows the table: 0 = Sunday.
     * GET /api/supportadmin/getTeamSchedules
     */
    public function getTeamSchedules(Request $request)
    {
        try {
            $days = ['sun', 'mon', 'tue', 'wed', 'thu', 'fri', 'sat'];

            $rows = $this->db->fetchAll("
                SELECT sas.day_of_week, sas.start_time, sas.end_time,
                       COALESCE(u.name, u.email) AS agent_name
                FROM support_agent_schedules sas
                JOIN support_agents sa ON sa.id = sas.agent_id
                JOIN users u ON u.id = sa.user_id
                WHERE sas.is_available = true AND sa.is_active = true
                ORDER BY agent_name, sas.day_of_week, sas.start_time
            ");

            $schedules = [];
            foreach ($rows as $row) {
                $day = $days[(int) $row['day_of_week']] ?? null;
                if ($day === null) {
                    continue;
                }
                $key = $row['agent_name'] . '|' . $day;
                if (!isset($schedules[$key])) {
                    $schedules[$key] = ['day' => $day, 'agent_name' => $row['agent_name'], 'shifts' => []];
                }
                $schedules[$key]['shifts'][] = [
                    'start_hour' => (int) substr($row['start_time'], 0, 2),
                    'end_hour' => (int) ceil((strtotime($row['end_time']) - strtotime('today')) / 3600),
                    'type' => 'available',
                ];
            }

            return $this->response->success(['schedules' => array_values($schedules)]);

        } catch (\Exception $e) {
            $this->logger->error('Failed to get team schedules: ' . $e->getMessage());
            return $this->response->error('Failed to retrieve team schedules', 500);
        }
    }

    /**
     * Roles the support team is organised around, with their members and permissions
     * GET /api/supportadmin/getTeamRoles
     */
    public function getTeamRoles(Request $request)
    {
        try {
            $roles = $this->db->fetchAll("
                SELECT r.id, r.name, r.description, r.hierarchy_level, r.is_system_role,
                       COUNT(ur.user_id) AS members_count
                FROM roles r
                LEFT JOIN user_roles ur ON ur.role_id = r.id
                WHERE r.name LIKE 'support%'
                GROUP BY r.id, r.name, r.description, r.hierarchy_level, r.is_system_role
                ORDER BY r.hierarchy_level DESC, r.name
            ");

            foreach ($roles as &$role) {
                $role['members'] = array_column($this->db->fetchAll("
                    SELECT COALESCE(u.name, u.email) AS name
                    FROM user_roles ur JOIN users u ON u.id = ur.user_id
                    WHERE ur.role_id = ?
                    ORDER BY name
                    LIMIT 10
                ", [$role['id']]), 'name');

                $role['permissions'] = array_column($this->db->fetchAll("
                    SELECT p.name
                    FROM role_permissions rp JOIN permissions p ON p.id = rp.permission_id
                    WHERE rp.role_id = ?
                    ORDER BY p.name
                ", [$role['id']]), 'name');
            }
            unset($role);

            return $this->response->success(['roles' => $roles]);

        } catch (\Exception $e) {
            $this->logger->error('Failed to get team roles: ' . $e->getMessage());
            return $this->response->error('Failed to retrieve team roles', 500);
        }
    }

    /**
     * Share of SLA-tracked tickets (created in the last 30 days) that met both deadlines,
     * overall and by priority, category and assigned agent. Ratios are 0..1.
     * GET /api/supportadmin/getSlaCompliance
     */
    public function getSlaCompliance(Request $request)
    {
        try {
            $from = "FROM support_ticket_sla_tracking sla JOIN support_tickets t ON t.id = sla.ticket_id";
            $where = "WHERE t.created_at >= NOW() - INTERVAL '30 days'";
            $base = "{$from} {$where}";
            $met = "NOT (sla.is_response_sla_breached OR sla.is_resolution_sla_breached)";

            $overall = $this->db->fetchOne("
                SELECT COUNT(*) AS total,
                       COUNT(*) FILTER (WHERE {$met}) AS met,
                       COUNT(*) FILTER (WHERE NOT sla.is_response_sla_breached) AS first_response_met,
                       COUNT(*) FILTER (WHERE NOT sla.is_resolution_sla_breached) AS resolution_met
                {$base}
            ");
            $total = (int) ($overall['total'] ?? 0);
            $ratio = fn ($met, $total) => $total > 0 ? round($met / $total, 4) : null;

            $byPriority = [];
            foreach ($this->db->fetchAll("
                SELECT t.priority AS key, COUNT(*) AS total, COUNT(*) FILTER (WHERE {$met}) AS met {$base}
                GROUP BY t.priority
            ") as $row) {
                $byPriority[$row['key']] = $ratio((int) $row['met'], (int) $row['total']);
            }

            $byCategory = [];
            foreach ($this->db->fetchAll("
                SELECT COALESCE(c.name, 'Uncategorised') AS key, COUNT(*) AS total,
                       COUNT(*) FILTER (WHERE {$met}) AS met
                {$from}
                LEFT JOIN support_categories c ON c.id = t.category_id
                {$where}
                GROUP BY COALESCE(c.name, 'Uncategorised')
            ") as $row) {
                $byCategory[$row['key']] = $ratio((int) $row['met'], (int) $row['total']);
            }

            $byAgent = [];
            foreach ($this->db->fetchAll("
                SELECT COALESCE(u.name, 'Unassigned') AS key, COUNT(*) AS total,
                       COUNT(*) FILTER (WHERE {$met}) AS met
                {$from}
                LEFT JOIN users u ON u.id = t.assigned_agent_id
                {$where}
                GROUP BY COALESCE(u.name, 'Unassigned')
            ") as $row) {
                $byAgent[$row['key']] = $ratio((int) $row['met'], (int) $row['total']);
            }

            return $this->response->success([
                'overall' => $ratio((int) ($overall['met'] ?? 0), $total),
                'first_response_compliance' => $ratio((int) ($overall['first_response_met'] ?? 0), $total),
                'resolution_compliance' => $ratio((int) ($overall['resolution_met'] ?? 0), $total),
                'tracked_tickets' => $total,
                'by_priority' => $byPriority,
                'by_category' => $byCategory,
                'by_agent' => $byAgent,
            ]);

        } catch (\Exception $e) {
            $this->logger->error('Failed to get SLA compliance: ' . $e->getMessage());
            return $this->response->error('Failed to retrieve SLA compliance', 500);
        }
    }

    /**
     * Tickets that have missed a response or resolution SLA deadline, most overdue first
     * GET /api/supportadmin/getSlaBreaches?limit=50
     */
    public function getSlaBreaches(Request $request)
    {
        try {
            $limit = min(200, max(1, (int) ($request->getQuery('limit') ?? 50)));

            $stmt = $this->db->prepare("
                SELECT
                    sla.ticket_id AS ticket_id,
                    t.ticket_number,
                    t.subject,
                    t.status,
                    t.priority,
                    t.assigned_agent_id,
                    sla.first_response_deadline,
                    sla.resolution_deadline,
                    sla.is_response_sla_breached,
                    sla.is_resolution_sla_breached,
                    sla.response_sla_breached_at,
                    sla.resolution_sla_breached_at,
                    p.name AS policy_name
                FROM support_ticket_sla_tracking sla
                JOIN support_tickets t ON t.id = sla.ticket_id
                LEFT JOIN support_sla_policies p ON p.id = sla.sla_policy_id
                WHERE (sla.is_response_sla_breached = true OR sla.is_resolution_sla_breached = true)
                  AND t.status NOT IN ('resolved', 'closed')
                ORDER BY COALESCE(sla.resolution_sla_breached_at, sla.response_sla_breached_at) ASC
                LIMIT ?
            ");
            $stmt->execute([$limit]);
            $breaches = $stmt->fetchAll(\PDO::FETCH_ASSOC);

            return $this->response->success(['breaches' => $breaches, 'count' => count($breaches)]);

        } catch (\Exception $e) {
            $this->logger->error('Failed to get SLA breaches: ' . $e->getMessage());
            return $this->response->error('Failed to retrieve SLA breaches', 500);
        }
    }

    /**
     * Get support agents
     * GET /api/admin/support/agents
     */
    public function getAgents(Request $request)
    {
        try {
            $stmt = $this->db->prepare("
                SELECT
                    sa.id,
                    sa.user_id,
                    sa.is_active,
                    sa.max_concurrent_tickets,
                    sa.current_ticket_count,
                    sa.total_tickets_handled,
                    sa.average_response_time,
                    sa.average_resolution_time,
                    sa.satisfaction_rating,
                    u.name,
                    u.email,
                    COUNT(st.id) as active_tickets
                FROM support_agents sa
                JOIN users u ON sa.user_id = u.id
                LEFT JOIN support_tickets st ON sa.user_id = st.assigned_agent_id
                    AND st.status NOT IN ('resolved', 'closed')
                GROUP BY sa.id, sa.user_id, sa.is_active, sa.max_concurrent_tickets,
                         sa.current_ticket_count, sa.total_tickets_handled,
                         sa.average_response_time, sa.average_resolution_time,
                         sa.satisfaction_rating, u.name, u.email
                ORDER BY sa.is_active DESC, u.name
            ");

            $stmt->execute();
            $agents = $stmt->fetchAll();

            return $this->response->success(['agents' => $agents]);

        } catch (\Exception $e) {
            $this->logger->error('Failed to get agents: ' . $e->getMessage());
            return $this->response->error('Failed to retrieve agents', 500);
        }
    }

    /**
     * Get support analytics
     * GET /api/admin/support/analytics
     */
    public function getAnalytics(Request $request)
    {
        try {
            $period = $request->getQuery('period') ?? '30'; // days

            // Overall statistics
            $overallStmt = $this->db->prepare("
                SELECT
                    COUNT(*) as total_tickets,
                    COUNT(CASE WHEN status = 'open' THEN 1 END) as open_tickets,
                    COUNT(CASE WHEN status = 'in_progress' THEN 1 END) as in_progress_tickets,
                    COUNT(CASE WHEN status IN ('resolved', 'closed') THEN 1 END) as resolved_tickets,
                    COUNT(CASE WHEN status IN ('resolved', 'closed') AND resolved_at >= CURRENT_DATE THEN 1 END) as resolved_today,
                    AVG(EXTRACT(EPOCH FROM (resolved_at - created_at))/3600) as avg_resolution_time_hours,
                    AVG(EXTRACT(EPOCH FROM (first_response_at - created_at))/3600) as avg_response_time_hours
                FROM support_tickets
                WHERE created_at >= NOW() - INTERVAL '{$period} days'
            ");
            $overallStmt->execute();
            $overall = $overallStmt->fetch();

            // Category breakdown
            $categoryStmt = $this->db->prepare("
                SELECT
                    sc.name as category,
                    COUNT(st.id) as ticket_count,
                    AVG(EXTRACT(EPOCH FROM (st.resolved_at - st.created_at))/3600) as avg_resolution_time
                FROM support_tickets st
                LEFT JOIN support_categories sc ON st.category_id = sc.id
                WHERE st.created_at >= NOW() - INTERVAL '{$period} days'
                GROUP BY sc.name
                ORDER BY ticket_count DESC
            ");
            $categoryStmt->execute();
            $categories = $categoryStmt->fetchAll();

            // Priority breakdown
            $priorityStmt = $this->db->prepare("
                SELECT
                    priority,
                    COUNT(*) as count,
                    AVG(EXTRACT(EPOCH FROM (resolved_at - created_at))/3600) as avg_resolution_time
                FROM support_tickets
                WHERE created_at >= NOW() - INTERVAL '{$period} days'
                GROUP BY priority
                ORDER BY count DESC
            ");
            $priorityStmt->execute();
            $priorities = $priorityStmt->fetchAll();

            // Agent performance
            $agentStmt = $this->db->prepare("
                SELECT
                    u.name as agent_name,
                    COUNT(st.id) as tickets_handled,
                    AVG(EXTRACT(EPOCH FROM (st.resolved_at - st.created_at))/3600) as avg_resolution_time,
                    AVG(stf.rating) as avg_satisfaction
                FROM support_agents sa
                JOIN users u ON sa.user_id = u.id
                LEFT JOIN support_tickets st ON sa.user_id = st.assigned_agent_id
                    AND st.status IN ('resolved', 'closed')
                    AND st.created_at >= NOW() - INTERVAL '{$period} days'
                LEFT JOIN support_ticket_feedback stf ON st.id = stf.ticket_id
                GROUP BY sa.user_id, u.name
                ORDER BY tickets_handled DESC
            ");
            $agentStmt->execute();
            $agents = $agentStmt->fetchAll();

            return $this->response->success([
                'period_days' => $period,
                'overall' => $overall,
                'categories' => $categories,
                'priorities' => $priorities,
                'agents' => $agents
            ]);

        } catch (\Exception $e) {
            $this->logger->error('Failed to get analytics: ' . $e->getMessage());
            return $this->response->error('Failed to retrieve analytics', 500);
        }
    }

    /**
     * Bulk update tickets
     * POST /api/admin/support/tickets/bulk-update
     */
    public function bulkUpdateTickets(Request $request)
    {
        try {
            $userId = $request->getUserId();
            $data = $request->getBody();

            // Validate input
            $validationRules = [
                'ticket_ids' => 'required|array',
                'action' => 'required|in:status_update,priority_update,assign,close',
                'value' => 'required'
            ];

            $validation = $this->validator->validate($data, $validationRules);
            if (!$validation) {
                return $this->response->error('Validation failed', 400, $this->validator->errors());
            }

            $this->db->beginTransaction();

            $updatedCount = 0;
            foreach ($data['ticket_ids'] as $ticketId) {
                // Verify ticket exists
                $ticketStmt = $this->db->prepare("SELECT id FROM support_tickets WHERE id = ?");
                $ticketStmt->execute([$ticketId]);
                if (!$ticketStmt->fetch()) {
                    continue; // Skip non-existent tickets
                }

                switch ($data['action']) {
                    case 'status_update':
                        $stmt = $this->db->prepare("
                            UPDATE support_tickets
                            SET status = ?, updated_at = NOW()
                            WHERE id = ?
                        ");
                        $stmt->execute([$data['value'], $ticketId]);
                        break;

                    case 'priority_update':
                        $stmt = $this->db->prepare("
                            UPDATE support_tickets
                            SET priority = ?, updated_at = NOW()
                            WHERE id = ?
                        ");
                        $stmt->execute([$data['value'], $ticketId]);
                        break;

                    case 'assign':
                        $stmt = $this->db->prepare("
                            UPDATE support_tickets
                            SET assigned_agent_id = ?, updated_at = NOW()
                            WHERE id = ?
                        ");
                        $stmt->execute([$data['value'], $ticketId]);
                        break;

                    case 'close':
                        $stmt = $this->db->prepare("
                            UPDATE support_tickets
                            SET status = 'closed', closed_at = NOW(), updated_at = NOW()
                            WHERE id = ?
                        ");
                        $stmt->execute([$ticketId]);
                        break;
                }

                $updatedCount++;
            }

            $this->db->commit();

            return $this->response->success([
                'message' => "Successfully updated {$updatedCount} tickets"
            ]);

        } catch (\Exception $e) {
            $this->db->rollBack();
            $this->logger->error('Failed to bulk update tickets: ' . $e->getMessage());
            return $this->response->error('Failed to update tickets', 500);
        }
    }

    /**
     * Helper method to update agent workload when ticket is closed
     */
    private function updateAgentWorkloadOnClosure($ticketId)
    {
        $stmt = $this->db->prepare("
            UPDATE support_agents
            SET current_ticket_count = GREATEST(0, current_ticket_count - 1)
            WHERE user_id = (
                SELECT assigned_agent_id FROM support_tickets WHERE id = ?
            )
        ");
        $stmt->execute([$ticketId]);
    }

    /**
     * Helper method to recalculate due date
     */
    private function recalculateDueDate($ticketId, $priority)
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

        if ($sla) {
            $dueDate = new \DateTime();
            $dueDate->modify("+{$sla['resolution_time_hours']} hours");

            $updateStmt = $this->db->prepare("
                UPDATE support_tickets
                SET due_date = ?
                WHERE id = ?
            ");
            $updateStmt->execute([$dueDate->format('Y-m-d H:i:s'), $ticketId]);
        }
    }
}
