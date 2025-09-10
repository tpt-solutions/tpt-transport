<?php

namespace TPT\Core;

/**
 * Enhanced Assignment Engine
 * Advanced algorithms for intelligent ticket assignment with machine learning insights
 */
class EnhancedAssignmentEngine
{
    private $db;
    private $logger;
    private $baseEngine;

    // Assignment algorithms
    const ALGORITHM_LOAD_BALANCING = 'load_balancing';
    const ALGORITHM_SKILL_BASED = 'skill_based';
    const ALGORITHM_PERFORMANCE_BASED = 'performance_based';
    const ALGORITHM_HYBRID = 'hybrid';
    const ALGORITHM_ML_PREDICTIVE = 'ml_predictive';

    // Scoring weights
    private $scoringWeights = [
        'skill_match' => 0.35,
        'workload_balance' => 0.25,
        'performance_history' => 0.20,
        'availability' => 0.10,
        'specialization' => 0.10
    ];

    public function __construct($db, $logger = null)
    {
        $this->db = $db;
        $this->logger = $logger;
        $this->baseEngine = new SupportAssignmentEngine($db, $logger);
    }

    /**
     * Enhanced auto-assignment with multiple algorithms
     *
     * @param int $ticketId Ticket ID
     * @param string $algorithm Algorithm to use
     * @return array Assignment result
     */
    public function enhancedAutoAssign($ticketId, $algorithm = self::ALGORITHM_HYBRID)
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

            // Get available agents with enhanced data
            $agents = $this->getEnhancedAgentData();

            if (empty($agents)) {
                return ['success' => false, 'message' => 'No available agents'];
            }

            // Apply selected algorithm
            $bestAgent = null;
            switch ($algorithm) {
                case self::ALGORITHM_LOAD_BALANCING:
                    $bestAgent = $this->loadBalancingAlgorithm($agents, $ticket);
                    break;
                case self::ALGORITHM_SKILL_BASED:
                    $bestAgent = $this->skillBasedAlgorithm($agents, $ticket);
                    break;
                case self::ALGORITHM_PERFORMANCE_BASED:
                    $bestAgent = $this->performanceBasedAlgorithm($agents, $ticket);
                    break;
                case self::ALGORITHM_ML_PREDICTIVE:
                    $bestAgent = $this->mlPredictiveAlgorithm($agents, $ticket);
                    break;
                case self::ALGORITHM_HYBRID:
                default:
                    $bestAgent = $this->hybridAlgorithm($agents, $ticket);
                    break;
            }

            if (!$bestAgent) {
                return ['success' => false, 'message' => 'No suitable agent found'];
            }

            // Assign the ticket
            return $this->assignTicketToAgent($ticketId, $bestAgent['id'], $algorithm);

        } catch (\Exception $e) {
            $this->logger && $this->logger->error('Enhanced auto-assignment failed: ' . $e->getMessage());
            return ['success' => false, 'message' => 'Assignment failed: ' . $e->getMessage()];
        }
    }

    /**
     * Load balancing algorithm - distributes tickets evenly
     */
    private function loadBalancingAlgorithm($agents, $ticket)
    {
        // Score agents based on current workload
        $scoredAgents = [];
        foreach ($agents as $agent) {
            $workloadScore = $this->calculateWorkloadScore($agent);
            $scoredAgents[] = [
                'agent' => $agent,
                'score' => $workloadScore,
                'workload_ratio' => $agent['current_ticket_count'] / max(1, $agent['max_concurrent_tickets'])
            ];
        }

        // Sort by workload (lowest first) then by score
        usort($scoredAgents, function($a, $b) {
            if ($a['workload_ratio'] === $b['workload_ratio']) {
                return $b['score'] <=> $a['score'];
            }
            return $a['workload_ratio'] <=> $b['workload_ratio'];
        });

        return $scoredAgents[0]['agent'] ?? null;
    }

    /**
     * Skill-based algorithm - matches agent skills to ticket requirements
     */
    private function skillBasedAlgorithm($agents, $ticket)
    {
        $requiredSkills = $this->getRequiredSkillsForTicket($ticket);

        $scoredAgents = [];
        foreach ($agents as $agent) {
            $skillScore = $this->calculateSkillMatchScore($agent, $requiredSkills);
            $workloadPenalty = $this->calculateWorkloadPenalty($agent);

            $totalScore = $skillScore - $workloadPenalty;

            $scoredAgents[] = [
                'agent' => $agent,
                'score' => $totalScore,
                'skill_score' => $skillScore,
                'workload_penalty' => $workloadPenalty
            ];
        }

        // Sort by total score (highest first)
        usort($scoredAgents, function($a, $b) {
            return $b['score'] <=> $a['score'];
        });

        // Return agent with highest score if above threshold
        return ($scoredAgents[0]['score'] > 0.3) ? $scoredAgents[0]['agent'] : null;
    }

    /**
     * Performance-based algorithm - assigns to highest performing agents
     */
    private function performanceBasedAlgorithm($agents, $ticket)
    {
        $scoredAgents = [];
        foreach ($agents as $agent) {
            $performanceScore = $this->calculatePerformanceScore($agent, $ticket);
            $workloadPenalty = $this->calculateWorkloadPenalty($agent);

            $totalScore = $performanceScore - $workloadPenalty;

            $scoredAgents[] = [
                'agent' => $agent,
                'score' => $totalScore,
                'performance_score' => $performanceScore,
                'workload_penalty' => $workloadPenalty
            ];
        }

        // Sort by total score (highest first)
        usort($scoredAgents, function($a, $b) {
            return $b['score'] <=> $a['score'];
        });

        return $scoredAgents[0]['agent'] ?? null;
    }

    /**
     * ML Predictive algorithm - uses historical data for predictions
     */
    private function mlPredictiveAlgorithm($agents, $ticket)
    {
        $scoredAgents = [];
        foreach ($agents as $agent) {
            $predictiveScore = $this->calculatePredictiveScore($agent, $ticket);
            $workloadPenalty = $this->calculateWorkloadPenalty($agent);

            $totalScore = $predictiveScore - $workloadPenalty;

            $scoredAgents[] = [
                'agent' => $agent,
                'score' => $totalScore,
                'predictive_score' => $predictiveScore,
                'workload_penalty' => $workloadPenalty
            ];
        }

        // Sort by total score (highest first)
        usort($scoredAgents, function($a, $b) {
            return $b['score'] <=> $a['score'];
        });

        return $scoredAgents[0]['agent'] ?? null;
    }

    /**
     * Hybrid algorithm - combines multiple factors with weighted scoring
     */
    private function hybridAlgorithm($agents, $ticket)
    {
        $requiredSkills = $this->getRequiredSkillsForTicket($ticket);

        $scoredAgents = [];
        foreach ($agents as $agent) {
            // Calculate individual scores
            $skillScore = $this->calculateSkillMatchScore($agent, $requiredSkills);
            $workloadScore = $this->calculateWorkloadScore($agent);
            $performanceScore = $this->calculatePerformanceScore($agent, $ticket);
            $availabilityScore = $this->calculateAvailabilityScore($agent);
            $specializationScore = $this->calculateSpecializationScore($agent, $ticket);

            // Apply weights
            $totalScore = (
                $skillScore * $this->scoringWeights['skill_match'] +
                $workloadScore * $this->scoringWeights['workload_balance'] +
                $performanceScore * $this->scoringWeights['performance_history'] +
                $availabilityScore * $this->scoringWeights['availability'] +
                $specializationScore * $this->scoringWeights['specialization']
            );

            $scoredAgents[] = [
                'agent' => $agent,
                'score' => $totalScore,
                'breakdown' => [
                    'skill_match' => $skillScore,
                    'workload_balance' => $workloadScore,
                    'performance_history' => $performanceScore,
                    'availability' => $availabilityScore,
                    'specialization' => $specializationScore
                ]
            ];
        }

        // Sort by total score (highest first)
        usort($scoredAgents, function($a, $b) {
            return $b['score'] <=> $a['score'];
        });

        return $scoredAgents[0]['agent'] ?? null;
    }

    /**
     * Calculate workload score (higher is better for load balancing)
     */
    private function calculateWorkloadScore($agent)
    {
        $capacityRatio = $agent['current_ticket_count'] / max(1, $agent['max_concurrent_tickets']);

        // Lower workload = higher score
        return max(0, 1 - $capacityRatio);
    }

    /**
     * Calculate skill match score
     */
    private function calculateSkillMatchScore($agent, $requiredSkills)
    {
        if (empty($requiredSkills)) {
            return 0.5; // Neutral score
        }

        $agentSkills = json_decode($agent['skills'] ?? '[]', true);
        $matchedSkills = 0;

        foreach ($requiredSkills as $skill) {
            if (in_array($skill, $agentSkills)) {
                $matchedSkills++;
            }
        }

        return $matchedSkills / count($requiredSkills);
    }

    /**
     * Calculate workload penalty
     */
    private function calculateWorkloadPenalty($agent)
    {
        $capacityRatio = $agent['current_ticket_count'] / max(1, $agent['max_concurrent_tickets']);

        // Higher workload = higher penalty
        return min(0.5, $capacityRatio * 0.5);
    }

    /**
     * Calculate performance score based on historical data
     */
    private function calculatePerformanceScore($agent, $ticket)
    {
        // Get agent's performance metrics for similar tickets
        $stmt = $this->db->prepare("
            SELECT
                AVG(CASE WHEN status IN ('resolved', 'closed') THEN 1 ELSE 0 END) as resolution_rate,
                AVG(EXTRACT(EPOCH FROM (resolved_at - created_at))/3600) as avg_resolution_time,
                COUNT(*) as total_tickets
            FROM support_tickets st
            WHERE st.assigned_agent_id = ? AND st.category_id = ?
            AND st.created_at >= NOW() - INTERVAL '30 days'
        ");

        $stmt->execute([$agent['id'], $ticket['category_id']]);
        $performance = $stmt->fetch();

        if (!$performance || $performance['total_tickets'] == 0) {
            return 0.5; // Neutral score for new agents or no data
        }

        // Calculate performance score (0-1)
        $resolutionScore = $performance['resolution_rate'];
        $timeScore = max(0, 1 - ($performance['avg_resolution_time'] / 24)); // Better if resolved within 24 hours

        return ($resolutionScore + $timeScore) / 2;
    }

    /**
     * Calculate predictive score using historical patterns
     */
    private function calculatePredictiveScore($agent, $ticket)
    {
        // This would integrate with a machine learning model
        // For now, use enhanced historical analysis

        $stmt = $this->db->prepare("
            SELECT
                COUNT(*) as total_assigned,
                AVG(CASE WHEN status IN ('resolved', 'closed') THEN 1 ELSE 0 END) as success_rate,
                AVG(EXTRACT(EPOCH FROM (resolved_at - assigned_at))/3600) as avg_handling_time
            FROM support_tickets st
            JOIN support_ticket_assignments sta ON st.id = sta.ticket_id
            WHERE sta.agent_id = ?
                AND st.priority = ?
                AND st.category_id = ?
                AND st.created_at >= NOW() - INTERVAL '90 days'
        ");

        $stmt->execute([$agent['id'], $ticket['priority'], $ticket['category_id']]);
        $prediction = $stmt->fetch();

        if (!$prediction || $prediction['total_assigned'] == 0) {
            return $this->calculatePerformanceScore($agent, $ticket);
        }

        // Predictive scoring based on historical success with similar tickets
        $successWeight = 0.7;
        $timeWeight = 0.3;

        $successScore = $prediction['success_rate'];
        $timeScore = max(0, 1 - ($prediction['avg_handling_time'] / 48)); // Better if handled within 48 hours

        return ($successScore * $successWeight) + ($timeScore * $timeWeight);
    }

    /**
     * Calculate availability score
     */
    private function calculateAvailabilityScore($agent)
    {
        // Check if agent is within working hours
        $currentTime = date('H:i');
        $currentDay = strtolower(date('l'));

        $workingHours = json_decode($agent['working_hours'] ?? '{}', true);

        if (isset($workingHours[$currentDay])) {
            $daySchedule = $workingHours[$currentDay];
            if ($currentTime >= $daySchedule['start'] && $currentTime <= $daySchedule['end']) {
                return 1.0; // Fully available
            }
        }

        return 0.3; // Outside working hours
    }

    /**
     * Calculate specialization score
     */
    private function calculateSpecializationScore($agent, $ticket)
    {
        // Check agent's specialization in this category
        $stmt = $this->db->prepare("
            SELECT COUNT(*) as specialized_tickets
            FROM support_tickets st
            WHERE st.assigned_agent_id = ?
                AND st.category_id = ?
                AND st.created_at >= NOW() - INTERVAL '60 days'
        ");

        $stmt->execute([$agent['id'], $ticket['category_id']]);
        $specialization = $stmt->fetch();

        // More experience = higher score
        $experienceScore = min(1.0, $specialization['specialized_tickets'] / 50);

        return $experienceScore;
    }

    /**
     * Get required skills for ticket
     */
    private function getRequiredSkillsForTicket($ticket)
    {
        $skills = [];

        // Skills based on category
        if ($ticket['category_id']) {
            $categorySkills = $this->getCategorySkills($ticket['category_id']);
            $skills = array_merge($skills, $categorySkills);
        }

        // Skills based on priority
        $prioritySkills = $this->getPrioritySkills($ticket['priority']);
        $skills = array_merge($skills, $prioritySkills);

        // Skills based on tags
        $tagSkills = $this->getTicketTagSkills($ticket['id']);
        $skills = array_merge($skills, $tagSkills);

        return array_unique($skills);
    }

    /**
     * Get category-specific skills
     */
    private function getCategorySkills($categoryId)
    {
        $categorySkills = [
            1 => ['general', 'communication'], // General Inquiry
            2 => ['technical', 'troubleshooting', 'debugging'], // Technical Support
            3 => ['billing', 'payments', 'finance'], // Billing & Payments
            4 => ['accounts', 'security', 'authentication'], // Account Issues
            5 => ['product', 'features', 'analysis'], // Feature Requests
            6 => ['mobile', 'technical', 'ui/ux'], // Mobile App
            7 => ['web', 'technical', 'frontend'], // Web Platform
            8 => ['api', 'integration', 'technical'] // API Integration
        ];

        return $categorySkills[$categoryId] ?? [];
    }

    /**
     * Get priority-specific skills
     */
    private function getPrioritySkills($priority)
    {
        $prioritySkills = [
            'urgent' => ['crisis_management', 'priority_handling'],
            'high' => ['priority_handling'],
            'medium' => [],
            'low' => []
        ];

        return $prioritySkills[$priority] ?? [];
    }

    /**
     * Get skills based on ticket tags
     */
    private function getTicketTagSkills($ticketId)
    {
        $stmt = $this->db->prepare("
            SELECT st.name
            FROM support_ticket_tags st
            JOIN support_ticket_tag_relations str ON st.id = str.tag_id
            WHERE str.ticket_id = ?
        ");

        $stmt->execute([$ticketId]);
        $tags = $stmt->fetchAll(\PDO::FETCH_COLUMN);

        $tagSkills = [
            'urgent' => ['crisis_management', 'priority_handling'],
            'bug' => ['debugging', 'technical'],
            'feature' => ['product', 'analysis'],
            'refund' => ['billing', 'finance'],
            'account' => ['accounts', 'security'],
            'payment' => ['billing', 'payments'],
            'mobile' => ['mobile', 'technical'],
            'web' => ['web', 'technical']
        ];

        $skills = [];
        foreach ($tags as $tag) {
            if (isset($tagSkills[$tag])) {
                $skills = array_merge($skills, $tagSkills[$tag]);
            }
        }

        return array_unique($skills);
    }

    /**
     * Get enhanced agent data with performance metrics
     */
    private function getEnhancedAgentData()
    {
        $stmt = $this->db->prepare("
            SELECT
                sa.*,
                u.name,
                u.email,
                COUNT(st.id) as current_ticket_count,
                COALESCE(sa.total_tickets_handled, 0) as total_tickets_handled,
                COALESCE(sa.average_response_time, 0) as average_response_time,
                COALESCE(sa.average_resolution_time, 0) as average_resolution_time,
                COALESCE(sa.satisfaction_rating, 0) as satisfaction_rating
            FROM support_agents sa
            JOIN users u ON sa.user_id = u.id
            LEFT JOIN support_tickets st ON sa.user_id = st.assigned_agent_id
                AND st.status NOT IN ('resolved', 'closed')
            WHERE sa.is_active = true
                AND sa.auto_assignment_enabled = true
            GROUP BY sa.id, sa.user_id, sa.is_active, sa.max_concurrent_tickets,
                     sa.current_ticket_count, sa.total_tickets_handled,
                     sa.average_response_time, sa.average_resolution_time,
                     sa.satisfaction_rating, u.name, u.email
            HAVING COUNT(st.id) < sa.max_concurrent_tickets
        ");

        $stmt->execute();
        return $stmt->fetchAll();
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
     * Assign ticket to agent with enhanced tracking
     */
    private function assignTicketToAgent($ticketId, $agentId, $algorithm)
    {
        try {
            $this->db->beginTransaction();

            // Update ticket assignment
            $stmt = $this->db->prepare("
                UPDATE support_tickets
                SET assigned_agent_id = ?, updated_at = NOW()
                WHERE id = ?
            ");
            $stmt->execute([$agentId, $ticketId]);

            // Create assignment record with algorithm info
            $stmt = $this->db->prepare("
                INSERT INTO support_ticket_assignments
                (ticket_id, agent_id, assigned_by, assignment_reason)
                VALUES (?, ?, 0, ?)
            ");
            $stmt->execute([$ticketId, $agentId, "Auto-assigned using {$algorithm} algorithm"]);

            // Update agent workload
            $stmt = $this->db->prepare("
                UPDATE support_agents
                SET current_ticket_count = current_ticket_count + 1
                WHERE user_id = ?
            ");
            $stmt->execute([$agentId]);

            // Log assignment
            $this->logger && $this->logger->info('Enhanced ticket assignment', [
                'ticket_id' => $ticketId,
                'agent_id' => $agentId,
                'algorithm' => $algorithm,
                'timestamp' => date('Y-m-d H:i:s')
            ]);

            $this->db->commit();

            return [
                'success' => true,
                'agent_id' => $agentId,
                'algorithm' => $algorithm,
                'message' => 'Ticket assigned successfully'
            ];

        } catch (\Exception $e) {
            $this->db->rollBack();
            throw $e;
        }
    }

    /**
     * Get assignment algorithm statistics
     */
    public function getAlgorithmStats($days = 30)
    {
        try {
            $stats = [];

            // Algorithm usage statistics
            $stmt = $this->db->prepare("
                SELECT
                    COUNT(*) as total_assignments,
                    COUNT(CASE WHEN assignment_reason LIKE '%load_balancing%' THEN 1 END) as load_balancing_count,
                    COUNT(CASE WHEN assignment_reason LIKE '%skill_based%' THEN 1 END) as skill_based_count,
                    COUNT(CASE WHEN assignment_reason LIKE '%performance_based%' THEN 1 END) as performance_based_count,
                    COUNT(CASE WHEN assignment_reason LIKE '%hybrid%' THEN 1 END) as hybrid_count,
                    COUNT(CASE WHEN assignment_reason LIKE '%ml_predictive%' THEN 1 END) as ml_predictive_count
                FROM support_ticket_assignments
                WHERE assigned_at >= NOW() - INTERVAL '{$days} days'
                    AND assignment_reason LIKE 'Auto-assigned using%'
            ");

            $stmt->execute();
            $stats['algorithm_usage'] = $stmt->fetch();

            // Success rates by algorithm
            $stmt = $this->db->prepare("
                SELECT
                    CASE
                        WHEN assignment_reason LIKE '%load_balancing%' THEN 'load_balancing'
                        WHEN assignment_reason LIKE '%skill_based%' THEN 'skill_based'
                        WHEN assignment_reason LIKE '%performance_based%' THEN 'performance_based'
                        WHEN assignment_reason LIKE '%hybrid%' THEN 'hybrid'
                        WHEN assignment_reason LIKE '%ml_predictive%' THEN 'ml_predictive'
                        ELSE 'manual'
                    END as algorithm,
                    COUNT(*) as total_assigned,
                    AVG(CASE WHEN st.status IN ('resolved', 'closed') THEN 1 ELSE 0 END) as resolution_rate,
                    AVG(EXTRACT(EPOCH FROM (st.resolved_at - sta.assigned_at))/3600) as avg_resolution_time
                FROM support_ticket_assignments sta
                JOIN support_tickets st ON sta.ticket_id = st.id
                WHERE sta.assigned_at >= NOW() - INTERVAL '{$days} days'
                GROUP BY
                    CASE
                        WHEN assignment_reason LIKE '%load_balancing%' THEN 'load_balancing'
                        WHEN assignment_reason LIKE '%skill_based%' THEN 'skill_based'
                        WHEN assignment_reason LIKE '%performance_based%' THEN 'performance_based'
                        WHEN assignment_reason LIKE '%hybrid%' THEN 'hybrid'
                        WHEN assignment_reason LIKE '%ml_predictive%' THEN 'ml_predictive'
                        ELSE 'manual'
                    END
            ");

            $stmt->execute();
            $stats['algorithm_performance'] = $stmt->fetchAll();

            return [
                'success' => true,
                'period_days' => $days,
                'stats' => $stats
            ];

        } catch (\Exception $e) {
            $this->logger && $this->logger->error('Failed to get algorithm stats: ' . $e->getMessage());
            return ['success' => false, 'message' => 'Failed to retrieve algorithm statistics'];
        }
    }

    /**
     * Optimize algorithm weights based on performance data
     */
    public function optimizeAlgorithmWeights()
    {
        try {
            // Get recent performance data
            $stmt = $this->db->prepare("
                SELECT
                    CASE
                        WHEN assignment_reason LIKE '%hybrid%' THEN 'hybrid'
                        ELSE 'other'
                    END as algorithm_type,
                    AVG(CASE WHEN st.status IN ('resolved', 'closed') THEN 1 ELSE 0 END) as resolution_rate,
                    AVG(EXTRACT(EPOCH FROM (st.resolved_at - sta.assigned_at))/3600) as avg_resolution_time,
                    COUNT(*) as sample_size
                FROM support_ticket_assignments sta
                JOIN support_tickets st ON sta.ticket_id = st.id
                WHERE sta.assigned_at >= NOW() - INTERVAL '30 days'
                    AND assignment_reason LIKE 'Auto-assigned using%'
                GROUP BY
                    CASE
                        WHEN assignment_reason LIKE '%hybrid%' THEN 'hybrid'
                        ELSE 'other'
                    END
            ");

            $stmt->execute();
            $performanceData = $stmt->fetchAll();

            // Simple optimization based on performance
            foreach ($performanceData as $data) {
                if ($data['algorithm_type'] === 'hybrid' && $data['sample_size'] > 10) {
                    // Adjust weights based on performance
                    if ($data['resolution_rate'] > 0.8) {
                        // Good performance, maintain weights
                        $this->logger && $this->logger->info('Hybrid algorithm performing well, maintaining weights');
                    } elseif ($data['resolution_rate'] < 0.6) {
                        // Poor performance, adjust weights
                        $this->scoringWeights['skill_match'] += 0.05;
                        $this->scoringWeights['performance_history'] += 0.05;
                        $this->scoringWeights['workload_balance'] -= 0.05;
                        $this->scoringWeights['availability'] -= 0.05;

                        $this->logger && $this->logger->info('Adjusted algorithm weights based on performance data');
                    }
                }
            }

            return [
                'success' => true,
                'message' => 'Algorithm weights optimized',
                'new_weights' => $this->scoringWeights
            ];

        } catch (\Exception $e) {
            $this->logger && $this->logger->error('Failed to optimize weights: ' . $e->getMessage());
            return ['success' => false, 'message' => 'Failed to optimize algorithm weights'];
        }
    }

    /**
     * Get scoring weights
     */
    public function getScoringWeights()
    {
        return $this->scoringWeights;
    }

    /**
     * Update scoring weights
     */
    public function updateScoringWeights($newWeights)
    {
        // Validate weights sum to 1.0
        $total = array_sum($newWeights);
        if (abs($total - 1.0) > 0.01) {
            return ['success' => false, 'message' => 'Weights must sum to 1.0'];
        }

        $this->scoringWeights = $newWeights;

        return [
            'success' => true,
            'message' => 'Scoring weights updated',
            'weights' => $this->scoringWeights
        ];
    }
}
