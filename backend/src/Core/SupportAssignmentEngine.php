<?php

namespace TPT\Core;

/**
 * Support Ticket Assignment Engine
 *
 * Handles automated assignment of support tickets to agents based on various criteria:
 * - Load balancing
 * - Skill-based matching
 * - Priority-based routing
 * - Agent availability and capacity
 * - SLA requirements
 */
class SupportAssignmentEngine
{
    private $db;
    private $logger;

    public function __construct($db, $logger = null)
    {
        $this->db = $db;
        $this->logger = $logger;
    }

    /**
     * Automatically assign a ticket to the best available agent
     *
     * @param int $ticketId The ticket ID to assign
     * @param int $assignedBy User ID of who is triggering the assignment
     * @return array Assignment result with success status and details
     */
    public function autoAssignTicket($ticketId, $assignedBy = null)
    {
        try {
            // Get ticket details
            $ticket = $this->getTicketDetails($ticketId);
            if (!$ticket) {
                return ['success' => false, 'message' => 'Ticket not found'];
            }

            // Check if ticket is already assigned
            if ($ticket['assigned_agent_id']) {
                return ['success' => false, 'message' => 'Ticket already assigned'];
            }

            // Find best agent for this ticket
            $bestAgent = $this->findBestAgentForTicket($ticket);

            if (!$bestAgent) {
                return ['success' => false, 'message' => 'No suitable agent available'];
            }

            // Assign the ticket
            $assignmentResult = $this->assignTicketToAgent($ticketId, $bestAgent['id'], $assignedBy, 'Auto-assigned by system');

            if ($assignmentResult['success']) {
                // Update agent's current ticket count
                $this->updateAgentWorkload($bestAgent['id'], 1);

                // Log the assignment
                $this->logAssignment($ticketId, $bestAgent['id'], 'auto', 'System auto-assignment');

                return [
                    'success' => true,
                    'agent_id' => $bestAgent['id'],
                    'agent_name' => $bestAgent['name'],
                    'assignment_reason' => 'Auto-assigned based on availability and skills'
                ];
            }

            return $assignmentResult;

        } catch (\Exception $e) {
            $this->logger && $this->logger->error('Auto-assignment failed: ' . $e->getMessage());
            return ['success' => false, 'message' => 'Assignment failed: ' . $e->getMessage()];
        }
    }

    /**
     * Find the best agent for a given ticket
     *
     * @param array $ticket Ticket details
     * @return array|null Best agent data or null if none found
     */
    private function findBestAgentForTicket($ticket)
    {
        $availableAgents = $this->getAvailableAgents();

        if (empty($availableAgents)) {
            return null;
        }

        $scoredAgents = [];

        foreach ($availableAgents as $agent) {
            $score = $this->calculateAgentScore($agent, $ticket);
            $scoredAgents[] = [
                'agent' => $agent,
                'score' => $score
            ];
        }

        // Sort by score (highest first)
        usort($scoredAgents, function($a, $b) {
            return $b['score'] <=> $a['score'];
        });

        // Return the highest scoring agent if score > 0
        return $scoredAgents[0]['score'] > 0 ? $scoredAgents[0]['agent'] : null;
    }

    /**
     * Calculate suitability score for an agent to handle a ticket
     *
     * @param array $agent Agent data
     * @param array $ticket Ticket data
     * @return float Score from 0-100
     */
    private function calculateAgentScore($agent, $ticket)
    {
        $score = 0;

        // Base score for availability
        if ($agent['is_available']) {
            $score += 50;
        } else {
            return 0; // Not available, score 0
        }

        // Capacity check
        $capacityRatio = $agent['current_ticket_count'] / $agent['max_concurrent_tickets'];
        if ($capacityRatio >= 1) {
            return 0; // At capacity
        }
        $score += (1 - $capacityRatio) * 20; // Bonus for lower workload

        // Skill matching
        $skillScore = $this->calculateSkillMatchScore($agent, $ticket);
        $score += $skillScore * 15;

        // Priority handling capability
        $priorityScore = $this->calculatePriorityScore($agent, $ticket['priority']);
        $score += $priorityScore * 10;

        // Category expertise
        $categoryScore = $this->calculateCategoryExpertiseScore($agent, $ticket['category_id']);
        $score += $categoryScore * 5;

        return min(100, $score);
    }

    /**
     * Calculate skill match score
     */
    private function calculateSkillMatchScore($agent, $ticket)
    {
        $agentSkills = json_decode($agent['skills'] ?? '[]', true);
        $requiredSkills = $this->getRequiredSkillsForTicket($ticket);

        if (empty($requiredSkills)) {
            return 1; // No specific skills required
        }

        $matchedSkills = 0;
        foreach ($requiredSkills as $skill) {
            if (in_array($skill, $agentSkills)) {
                $matchedSkills++;
            }
        }

        return $matchedSkills / count($requiredSkills);
    }

    /**
     * Calculate priority handling score
     */
    private function calculatePriorityScore($agent, $ticketPriority)
    {
        // Agents with better performance on high priority tickets get higher scores
        $priorityWeights = [
            'low' => 1,
            'medium' => 2,
            'high' => 3,
            'urgent' => 4
        ];

        $ticketWeight = $priorityWeights[$ticketPriority] ?? 1;

        // This could be enhanced with historical performance data
        return min(1, $ticketWeight / 4);
    }

    /**
     * Calculate category expertise score
     */
    private function calculateCategoryExpertiseScore($agent, $categoryId)
    {
        if (!$categoryId) {
            return 0.5; // Neutral score
        }

        // Check agent's historical performance with this category
        $stmt = $this->db->prepare("
            SELECT COUNT(*) as total_tickets,
                   AVG(CASE WHEN status IN ('resolved', 'closed') THEN 1 ELSE 0 END) as resolution_rate
            FROM support_tickets st
            JOIN support_ticket_assignments sta ON st.id = sta.ticket_id
            WHERE sta.agent_id = ? AND st.category_id = ?
            AND st.created_at >= NOW() - INTERVAL '30 days'
        ");

        $stmt->execute([$agent['id'], $categoryId]);
        $stats = $stmt->fetch();

        if ($stats && $stats['total_tickets'] > 0) {
            return $stats['resolution_rate'];
        }

        return 0.5; // Default neutral score
    }

    /**
     * Get required skills for a ticket based on category and tags
     */
    private function getRequiredSkillsForTicket($ticket)
    {
        $skills = [];

        // Skills based on category
        if ($ticket['category_id']) {
            $categorySkills = $this->getCategoryRequiredSkills($ticket['category_id']);
            $skills = array_merge($skills, $categorySkills);
        }

        // Skills based on tags
        $ticketTags = $this->getTicketTags($ticket['id']);
        foreach ($ticketTags as $tag) {
            $tagSkills = $this->getTagRequiredSkills($tag);
            $skills = array_merge($skills, $tagSkills);
        }

        return array_unique($skills);
    }

    /**
     * Get available agents
     */
    private function getAvailableAgents()
    {
        $stmt = $this->db->prepare("
            SELECT sa.*,
                   u.name,
                   COUNT(st.id) as current_ticket_count
            FROM support_agents sa
            JOIN users u ON sa.user_id = u.id
            LEFT JOIN support_tickets st ON sa.id = st.assigned_agent_id
                AND st.status NOT IN ('resolved', 'closed')
            WHERE sa.is_active = true
                AND sa.auto_assignment_enabled = true
                AND sa.current_ticket_count < sa.max_concurrent_tickets
            GROUP BY sa.id, u.name
            HAVING COUNT(st.id) < sa.max_concurrent_tickets
        ");

        $stmt->execute();
        return $stmt->fetchAll();
    }

    /**
     * Assign ticket to agent
     */
    private function assignTicketToAgent($ticketId, $agentId, $assignedBy, $reason)
    {
        try {
            $this->db->beginTransaction();

            // Update ticket
            $stmt = $this->db->prepare("
                UPDATE support_tickets
                SET assigned_agent_id = ?, updated_at = NOW()
                WHERE id = ?
            ");
            $stmt->execute([$agentId, $ticketId]);

            // Create assignment record
            $stmt = $this->db->prepare("
                INSERT INTO support_ticket_assignments
                (ticket_id, agent_id, assigned_by, assignment_reason)
                VALUES (?, ?, ?, ?)
            ");
            $stmt->execute([$ticketId, $agentId, $assignedBy, $reason]);

            $this->db->commit();

            return ['success' => true];

        } catch (\Exception $e) {
            $this->db->rollBack();
            return ['success' => false, 'message' => $e->getMessage()];
        }
    }

    /**
     * Update agent's workload
     */
    private function updateAgentWorkload($agentId, $increment)
    {
        $stmt = $this->db->prepare("
            UPDATE support_agents
            SET current_ticket_count = current_ticket_count + ?
            WHERE id = ?
        ");
        $stmt->execute([$increment, $agentId]);
    }

    /**
     * Get ticket details
     */
    private function getTicketDetails($ticketId)
    {
        $stmt = $this->db->prepare("
            SELECT st.*, sc.name as category_name
            FROM support_tickets st
            LEFT JOIN support_categories sc ON st.category_id = sc.id
            WHERE st.id = ?
        ");
        $stmt->execute([$ticketId]);
        return $stmt->fetch();
    }

    /**
     * Get ticket tags
     */
    private function getTicketTags($ticketId)
    {
        $stmt = $this->db->prepare("
            SELECT st.name
            FROM support_ticket_tags st
            JOIN support_ticket_tag_relations str ON st.id = str.tag_id
            WHERE str.ticket_id = ?
        ");
        $stmt->execute([$ticketId]);
        return $stmt->fetchAll(\PDO::FETCH_COLUMN);
    }

    /**
     * Get category required skills
     */
    private function getCategoryRequiredSkills($categoryId)
    {
        // This could be enhanced with a category_skills table
        $categorySkills = [
            1 => ['general'], // General Inquiry
            2 => ['technical', 'troubleshooting'], // Technical Support
            3 => ['billing', 'payments'], // Billing & Payments
            4 => ['accounts', 'security'], // Account Issues
            5 => ['product', 'features'], // Feature Requests
            6 => ['mobile', 'technical'], // Mobile App
            7 => ['web', 'technical'], // Web Platform
            8 => ['api', 'integration', 'technical'] // API Integration
        ];

        return $categorySkills[$categoryId] ?? [];
    }

    /**
     * Get tag required skills
     */
    private function getTagRequiredSkills($tagName)
    {
        $tagSkills = [
            'urgent' => ['priority_handling'],
            'bug' => ['debugging', 'technical'],
            'feature' => ['product', 'analysis'],
            'refund' => ['billing', 'finance'],
            'account' => ['accounts', 'security'],
            'payment' => ['billing', 'payments'],
            'mobile' => ['mobile', 'technical'],
            'web' => ['web', 'technical']
        ];

        return $tagSkills[$tagName] ?? [];
    }

    /**
     * Log assignment for analytics
     */
    private function logAssignment($ticketId, $agentId, $assignmentType, $reason)
    {
        if ($this->logger) {
            $this->logger->info('Ticket assignment', [
                'ticket_id' => $ticketId,
                'agent_id' => $agentId,
                'type' => $assignmentType,
                'reason' => $reason,
                'timestamp' => date('Y-m-d H:i:s')
            ]);
        }
    }

    /**
     * Rebalance tickets when agent capacity changes
     */
    public function rebalanceTickets()
    {
        try {
            // Find agents at or near capacity
            $overloadedAgents = $this->getOverloadedAgents();

            foreach ($overloadedAgents as $agent) {
                $ticketsToReassign = $this->getTicketsForReassignment($agent['id']);

                foreach ($ticketsToReassign as $ticket) {
                    $this->autoAssignTicket($ticket['id']);
                }
            }

            return ['success' => true, 'message' => 'Rebalancing completed'];

        } catch (\Exception $e) {
            $this->logger && $this->logger->error('Rebalancing failed: ' . $e->getMessage());
            return ['success' => false, 'message' => $e->getMessage()];
        }
    }

    /**
     * Get overloaded agents
     */
    private function getOverloadedAgents()
    {
        $stmt = $this->db->prepare("
            SELECT sa.*, COUNT(st.id) as active_tickets
            FROM support_agents sa
            LEFT JOIN support_tickets st ON sa.id = st.assigned_agent_id
                AND st.status NOT IN ('resolved', 'closed')
            WHERE sa.is_active = true
            GROUP BY sa.id
            HAVING COUNT(st.id) >= sa.max_concurrent_tickets * 0.9
        ");

        $stmt->execute();
        return $stmt->fetchAll();
    }

    /**
     * Get tickets for reassignment
     */
    private function getTicketsForReassignment($agentId)
    {
        $stmt = $this->db->prepare("
            SELECT st.id, st.priority, st.created_at
            FROM support_tickets st
            WHERE st.assigned_agent_id = ?
                AND st.status NOT IN ('resolved', 'closed')
            ORDER BY
                CASE st.priority
                    WHEN 'urgent' THEN 1
                    WHEN 'high' THEN 2
                    WHEN 'medium' THEN 3
                    WHEN 'low' THEN 4
                END,
                st.created_at ASC
            LIMIT 5
        ");

        $stmt->execute([$agentId]);
        return $stmt->fetchAll();
    }

    /**
     * Get assignment statistics
     */
    public function getAssignmentStats()
    {
        $stats = [];

        // Overall assignment stats
        $stmt = $this->db->prepare("
            SELECT
                COUNT(*) as total_tickets,
                COUNT(CASE WHEN assigned_agent_id IS NOT NULL THEN 1 END) as assigned_tickets,
                AVG(EXTRACT(EPOCH FROM (sta.assigned_at - st.created_at))/3600) as avg_assignment_time_hours
            FROM support_tickets st
            LEFT JOIN support_ticket_assignments sta ON st.id = sta.ticket_id
                AND sta.unassigned_at IS NULL
            WHERE st.created_at >= NOW() - INTERVAL '30 days'
        ");
        $stmt->execute();
        $stats['overall'] = $stmt->fetch();

        // Agent workload stats
        $stmt = $this->db->prepare("
            SELECT
                sa.id,
                u.name,
                sa.current_ticket_count,
                sa.max_concurrent_tickets,
                sa.total_tickets_handled,
                sa.average_response_time,
                sa.average_resolution_time
            FROM support_agents sa
            JOIN users u ON sa.user_id = u.id
            WHERE sa.is_active = true
        ");
        $stmt->execute();
        $stats['agents'] = $stmt->fetchAll();

        return $stats;
    }
}
