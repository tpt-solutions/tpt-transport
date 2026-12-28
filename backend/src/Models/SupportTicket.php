<?php
namespace TPT\Models;

use TPT\Core\Model;

/**
 * Support Ticket Model
 * Handles support ticket data operations
 */
class SupportTicket extends Model
{
    protected $table = 'support_tickets';
    protected $fillable = [
        'ticket_number',
        'user_id',
        'category_id',
        'subject',
        'description',
        'priority',
        'status',
        'assigned_to',
        'tags',
        'metadata',
        'first_response_at',
        'resolved_at',
        'closed_at',
        'sla_deadline',
        'satisfaction_rating',
        'satisfaction_feedback'
    ];
    protected $casts = [
        'tags' => 'array',
        'metadata' => 'json',
        'first_response_at' => 'datetime',
        'resolved_at' => 'datetime',
        'closed_at' => 'datetime',
        'sla_deadline' => 'datetime'
    ];

    /**
     * Generate a unique ticket number
     */
    public static function generateTicketNumber()
    {
        $date = date('Ymd');
        $count = self::countByDate($date) + 1;
        return sprintf('SUP-%s-%04d', $date, $count);
    }

    /**
     * Count tickets created on a specific date
     */
    private static function countByDate($date)
    {
        $instance = new static();
        $result = $instance->db->fetchOne(
            "SELECT COUNT(*) as count FROM support_tickets WHERE DATE(created_at) = ?",
            [$date]
        );
        return $result ? (int)$result['count'] : 0;
    }

    /**
     * Create a new support ticket
     */
    public static function createTicket($userId, $data)
    {
        $data['user_id'] = $userId;
        $data['ticket_number'] = self::generateTicketNumber();
        $data['status'] = $data['status'] ?? 'open';
        $data['priority'] = $data['priority'] ?? 'medium';

        // Set SLA deadline based on priority
        if (!isset($data['sla_deadline'])) {
            $data['sla_deadline'] = self::calculateSLADeadline($data['priority']);
        }

        return self::create($data);
    }

    /**
     * Calculate SLA deadline based on priority
     */
    private static function calculateSLADeadline($priority)
    {
        $hours = match($priority) {
            'urgent' => 2,    // 2 hours for urgent tickets
            'high' => 8,      // 8 hours for high priority
            'medium' => 24,   // 24 hours for medium priority
            'low' => 72,      // 72 hours for low priority
            default => 24
        };

        return date('c', strtotime("+{$hours} hours"));
    }

    /**
     * Assign ticket to an agent
     */
    public function assignTo($agentId, $assignedBy = null)
    {
        $this->update($this->id, [
            'assigned_to' => $agentId,
            'status' => 'in_progress'
        ]);

        // Log assignment
        $this->db->insert('support_ticket_assignments', [
            'ticket_id' => $this->id,
            'assigned_to' => $agentId,
            'assigned_by' => $assignedBy,
            'assignment_method' => $assignedBy ? 'manual' : 'auto'
        ]);

        // Update agent capacity
        $this->updateAgentCapacity($agentId, 1);

        return true;
    }

    /**
     * Update ticket status
     */
    public function updateStatus($status, $userId = null)
    {
        $updateData = ['status' => $status];

        // Set timestamps based on status
        switch ($status) {
            case 'in_progress':
                if (!$this->first_response_at) {
                    $updateData['first_response_at'] = date('c');
                }
                break;
            case 'resolved':
                $updateData['resolved_at'] = date('c');
                break;
            case 'closed':
                $updateData['closed_at'] = date('c');
                break;
        }

        $this->update($this->id, $updateData);

        // Update agent capacity if unassigning
        if (in_array($status, ['resolved', 'closed']) && $this->assigned_to) {
            $this->updateAgentCapacity($this->assigned_to, -1);
        }

        return true;
    }

    /**
     * Add a message to the ticket
     */
    public function addMessage($userId, $message, $isInternal = false, $attachments = null)
    {
        $messageData = [
            'ticket_id' => $this->id,
            'user_id' => $userId,
            'message' => $message,
            'is_internal' => $isInternal,
            'message_type' => 'message'
        ];

        if ($attachments) {
            $messageData['attachments'] = json_encode($attachments);
        }

        $messageId = $this->db->insert('support_ticket_messages', $messageData);

        // Update ticket's updated_at timestamp
        $this->update($this->id, ['updated_at' => date('c')]);

        // If this is the first agent response, update first_response_at
        if (!$isInternal && $this->assigned_to && !$this->first_response_at) {
            $this->update($this->id, ['first_response_at' => date('c')]);
        }

        return $messageId;
    }

    /**
     * Get ticket messages
     */
    public function getMessages($includeInternal = false)
    {
        $whereClause = "ticket_id = ?";
        $params = [$this->id];

        if (!$includeInternal) {
            $whereClause .= " AND is_internal = false";
        }

        return $this->db->fetchAll(
            "SELECT stm.*, u.first_name, u.last_name, u.email
             FROM support_ticket_messages stm
             JOIN users u ON stm.user_id = u.id
             WHERE {$whereClause}
             ORDER BY stm.created_at ASC",
            $params
        );
    }

    /**
     * Get ticket with full details
     */
    public function getFullDetails()
    {
        $ticket = $this->find($this->id);
        if (!$ticket) return null;

        // Add related data
        $ticket['user'] = $this->db->fetchOne(
            "SELECT id, first_name, last_name, email FROM users WHERE id = ?",
            [$ticket['user_id']]
        );

        if ($ticket['category_id']) {
            $ticket['category'] = $this->db->fetchOne(
                "SELECT id, name, color, icon FROM support_categories WHERE id = ?",
                [$ticket['category_id']]
            );
        }

        if ($ticket['assigned_to']) {
            $ticket['assigned_agent'] = $this->db->fetchOne(
                "SELECT id, first_name, last_name, email FROM users WHERE id = ?",
                [$ticket['assigned_to']]
            );
        }

        $ticket['messages'] = $this->getMessages();
        $ticket['attachments'] = $this->getAttachments();

        return $ticket;
    }

    /**
     * Get ticket attachments
     */
    public function getAttachments()
    {
        return $this->db->fetchAll(
            "SELECT sta.*, u.first_name, u.last_name
             FROM support_ticket_attachments sta
             LEFT JOIN users u ON sta.uploaded_by = u.id
             WHERE sta.ticket_id = ?
             ORDER BY sta.created_at DESC",
            [$this->id]
        );
    }

    /**
     * Update agent capacity
     */
    private function updateAgentCapacity($agentId, $change)
    {
        $this->db->execute(
            "UPDATE support_agent_capacity
             SET current_active_tickets = current_active_tickets + ?,
                 last_assignment_at = ?
             WHERE agent_id = ?",
            [$change, date('c'), $agentId]
        );
    }

    /**
     * Get user's tickets
     */
    public static function getUserTickets($userId, $limit = 50, $offset = 0)
    {
        $instance = new static();
        return $instance->findBy(['user_id' => $userId], ['created_at', 'DESC'], $limit, $offset);
    }

    /**
     * Get tickets assigned to an agent
     */
    public static function getAssignedTickets($agentId, $status = null, $limit = 50, $offset = 0)
    {
        $instance = new static();
        $where = ['assigned_to' => $agentId];

        if ($status) {
            $where['status'] = $status;
        }

        return $instance->findBy($where, ['updated_at', 'DESC'], $limit, $offset);
    }

    /**
     * Get unassigned tickets
     */
    public static function getUnassignedTickets($limit = 50, $offset = 0)
    {
        $instance = new static();
        return $instance->db->fetchAll(
            "SELECT st.*, u.first_name, u.last_name, u.email
             FROM support_tickets st
             JOIN users u ON st.user_id = u.id
             WHERE st.assigned_to IS NULL AND st.status = 'open'
             ORDER BY st.priority DESC, st.created_at ASC
             LIMIT ? OFFSET ?",
            [$limit, $offset]
        );
    }

    /**
     * Search tickets
     */
    public static function searchTickets($query, $filters = [], $limit = 50, $offset = 0)
    {
        $instance = new static();
        $whereClause = "1=1";
        $params = [];

        // Text search
        if (!empty($query)) {
            $whereClause .= " AND (st.subject ILIKE ? OR st.description ILIKE ? OR st.ticket_number ILIKE ?)";
            $searchTerm = "%{$query}%";
            $params[] = $searchTerm;
            $params[] = $searchTerm;
            $params[] = $searchTerm;
        }

        // Apply filters
        if (!empty($filters['status'])) {
            $whereClause .= " AND st.status = ?";
            $params[] = $filters['status'];
        }

        if (!empty($filters['priority'])) {
            $whereClause .= " AND st.priority = ?";
            $params[] = $filters['priority'];
        }

        if (!empty($filters['category_id'])) {
            $whereClause .= " AND st.category_id = ?";
            $params[] = $filters['category_id'];
        }

        if (!empty($filters['assigned_to'])) {
            $whereClause .= " AND st.assigned_to = ?";
            $params[] = $filters['assigned_to'];
        }

        if (!empty($filters['user_id'])) {
            $whereClause .= " AND st.user_id = ?";
            $params[] = $filters['user_id'];
        }

        $sql = "SELECT st.*, u.first_name, u.last_name, u.email,
                       cat.name as category_name, cat.color as category_color,
                       agent.first_name as agent_first_name, agent.last_name as agent_last_name
                FROM support_tickets st
                JOIN users u ON st.user_id = u.id
                LEFT JOIN support_categories cat ON st.category_id = cat.id
                LEFT JOIN users agent ON st.assigned_to = agent.id
                WHERE {$whereClause}
                ORDER BY st.created_at DESC
                LIMIT ? OFFSET ?";

        $params[] = $limit;
        $params[] = $offset;

        return $instance->db->fetchAll($sql, $params);
    }

    /**
     * Get ticket statistics
     */
    public static function getTicketStats($dateFrom = null, $dateTo = null)
    {
        $instance = new static();
        $whereClause = "1=1";
        $params = [];

        if ($dateFrom) {
            $whereClause .= " AND created_at >= ?";
            $params[] = $dateFrom;
        }

        if ($dateTo) {
            $whereClause .= " AND created_at <= ?";
            $params[] = $dateTo;
        }

        $stats = $instance->db->fetchOne("
            SELECT
                COUNT(*) as total_tickets,
                COUNT(CASE WHEN status = 'open' THEN 1 END) as open_tickets,
                COUNT(CASE WHEN status = 'in_progress' THEN 1 END) as in_progress_tickets,
                COUNT(CASE WHEN status = 'resolved' THEN 1 END) as resolved_tickets,
                COUNT(CASE WHEN status = 'closed' THEN 1 END) as closed_tickets,
                COUNT(CASE WHEN priority = 'urgent' THEN 1 END) as urgent_tickets,
                COUNT(CASE WHEN priority = 'high' THEN 1 END) as high_priority_tickets,
                AVG(EXTRACT(EPOCH FROM (first_response_at - created_at))/3600) as avg_first_response_hours,
                AVG(EXTRACT(EPOCH FROM (resolved_at - created_at))/3600) as avg_resolution_hours,
                COUNT(CASE WHEN satisfaction_rating IS NOT NULL THEN 1 END) as rated_tickets,
                AVG(satisfaction_rating) as avg_satisfaction
            FROM support_tickets
            WHERE {$whereClause}
        ", $params);

        return $stats ?: [
            'total_tickets' => 0,
            'open_tickets' => 0,
            'in_progress_tickets' => 0,
            'resolved_tickets' => 0,
            'closed_tickets' => 0,
            'urgent_tickets' => 0,
            'high_priority_tickets' => 0,
            'avg_first_response_hours' => 0,
            'avg_resolution_hours' => 0,
            'rated_tickets' => 0,
            'avg_satisfaction' => 0
        ];
    }

    /**
     * Check if ticket is overdue
     */
    public function isOverdue()
    {
        if (!$this->sla_deadline) return false;

        return strtotime($this->sla_deadline) < time();
    }

    /**
     * Get overdue tickets
     */
    public static function getOverdueTickets()
    {
        $instance = new static();
        return $instance->db->fetchAll(
            "SELECT st.*, u.first_name, u.last_name, u.email
             FROM support_tickets st
             JOIN users u ON st.user_id = u.id
             WHERE st.sla_deadline < NOW()
             AND st.status NOT IN ('resolved', 'closed')
             ORDER BY st.sla_deadline ASC"
        );
    }
}
?>
