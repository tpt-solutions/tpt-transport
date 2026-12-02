<?php

namespace TPT\Core;

/**
 * Support Ticket Assignment Rules Configuration
 * Manages configurable rules for automatic ticket assignment
 */
class SupportAssignmentRules
{
    private $db;
    private $logger;

    // Assignment rule types
    const RULE_TYPE_LOAD_BALANCING = 'load_balancing';
    const RULE_TYPE_SKILL_BASED = 'skill_based';
    const RULE_TYPE_PRIORITY_BASED = 'priority_based';
    const RULE_TYPE_CATEGORY_BASED = 'category_based';
    const RULE_TYPE_ROUND_ROBIN = 'round_robin';
    const RULE_TYPE_LEAST_BUSY = 'least_busy';

    // Rule conditions
    const CONDITION_PRIORITY = 'priority';
    const CONDITION_CATEGORY = 'category';
    const CONDITION_TAG = 'tag';
    const CONDITION_USER_TYPE = 'user_type';
    const CONDITION_TIME_OF_DAY = 'time_of_day';
    const CONDITION_WORKLOAD = 'workload';

    public function __construct($db, $logger = null)
    {
        $this->db = $db;
        $this->logger = $logger;
    }

    /**
     * Create a new assignment rule
     *
     * @param array $ruleData Rule configuration data
     * @return array Result with success status
     */
    public function createRule($ruleData)
    {
        try {
            // Validate rule data
            $validationRules = [
                'name' => 'required|max:255',
                'description' => 'max:1000',
                'rule_type' => 'required|in:load_balancing,skill_based,priority_based,category_based,round_robin,least_busy',
                'conditions' => 'array',
                'actions' => 'required|array',
                'is_active' => 'boolean',
                'priority' => 'numeric|min:1|max:100'
            ];

            $validator = new Validator();
            $validation = $validator->validate($ruleData, $validationRules);
            if (!$validation) {
                return ['success' => false, 'message' => 'Validation failed', 'errors' => $validator->errors()];
            }

            $this->db->beginTransaction();

            // Insert rule
            $stmt = $this->db->prepare("
                INSERT INTO support_assignment_rules (
                    name, description, rule_type, conditions, actions,
                    is_active, priority, created_by, updated_at
                ) VALUES (?, ?, ?, ?::jsonb, ?::jsonb, ?, ?, NOW())
                RETURNING id
            ");

            $stmt->execute([
                $ruleData['name'],
                $ruleData['description'] ?? null,
                $ruleData['rule_type'],
                json_encode($ruleData['conditions'] ?? []),
                json_encode($ruleData['actions']),
                $ruleData['is_active'] ?? true,
                $ruleData['priority'] ?? 50,
                $ruleData['created_by'] ?? null
            ]);

            $ruleId = $stmt->fetchColumn();

            $this->db->commit();

            // Log rule creation
            $this->logger && $this->logger->info('Assignment rule created', [
                'rule_id' => $ruleId,
                'rule_name' => $ruleData['name'],
                'rule_type' => $ruleData['rule_type']
            ]);

            return [
                'success' => true,
                'message' => 'Assignment rule created successfully',
                'rule_id' => $ruleId
            ];

        } catch (\Exception $e) {
            $this->db->rollBack();
            $this->logger && $this->logger->error('Rule creation failed: ' . $e->getMessage());
            return ['success' => false, 'message' => 'Failed to create assignment rule: ' . $e->getMessage()];
        }
    }

    /**
     * Update an existing assignment rule
     *
     * @param int $ruleId Rule ID
     * @param array $ruleData Updated rule data
     * @return array Result with success status
     */
    public function updateRule($ruleId, $ruleData)
    {
        try {
            // Check if rule exists
            $stmt = $this->db->prepare("SELECT id FROM support_assignment_rules WHERE id = ?");
            $stmt->execute([$ruleId]);
            if (!$stmt->fetch()) {
                return ['success' => false, 'message' => 'Assignment rule not found'];
            }

            // Validate rule data
            $validationRules = [
                'name' => 'max:255',
                'description' => 'max:1000',
                'rule_type' => 'in:load_balancing,skill_based,priority_based,category_based,round_robin,least_busy',
                'conditions' => 'array',
                'actions' => 'array',
                'is_active' => 'boolean',
                'priority' => 'numeric|min:1|max:100'
            ];

            $validator = new Validator();
            $validation = $validator->validate($ruleData, $validationRules);
            if (!$validation) {
                return ['success' => false, 'message' => 'Validation failed', 'errors' => $validator->errors()];
            }

            // Build update query
            $updateFields = [];
            $params = [];

            if (isset($ruleData['name'])) {
                $updateFields[] = 'name = ?';
                $params[] = $ruleData['name'];
            }

            if (isset($ruleData['description'])) {
                $updateFields[] = 'description = ?';
                $params[] = $ruleData['description'];
            }

            if (isset($ruleData['rule_type'])) {
                $updateFields[] = 'rule_type = ?';
                $params[] = $ruleData['rule_type'];
            }

            if (isset($ruleData['conditions'])) {
                $updateFields[] = 'conditions = ?::jsonb';
                $params[] = json_encode($ruleData['conditions']);
            }

            if (isset($ruleData['actions'])) {
                $updateFields[] = 'actions = ?::jsonb';
                $params[] = json_encode($ruleData['actions']);
            }

            if (isset($ruleData['is_active'])) {
                $updateFields[] = 'is_active = ?';
                $params[] = $ruleData['is_active'];
            }

            if (isset($ruleData['priority'])) {
                $updateFields[] = 'priority = ?';
                $params[] = $ruleData['priority'];
            }

            if (empty($updateFields)) {
                return ['success' => false, 'message' => 'No fields to update'];
            }

            $updateFields[] = 'updated_at = NOW()';

            $stmt = $this->db->prepare("
                UPDATE support_assignment_rules
                SET " . implode(', ', $updateFields) . "
                WHERE id = ?
            ");

            $params[] = $ruleId;
            $stmt->execute($params);

            return [
                'success' => true,
                'message' => 'Assignment rule updated successfully'
            ];

        } catch (\Exception $e) {
            $this->logger && $this->logger->error('Rule update failed: ' . $e->getMessage());
            return ['success' => false, 'message' => 'Failed to update assignment rule: ' . $e->getMessage()];
        }
    }

    /**
     * Delete an assignment rule
     *
     * @param int $ruleId Rule ID
     * @return array Result with success status
     */
    public function deleteRule($ruleId)
    {
        try {
            $stmt = $this->db->prepare("DELETE FROM support_assignment_rules WHERE id = ?");
            $result = $stmt->execute([$ruleId]);

            if ($stmt->rowCount() === 0) {
                return ['success' => false, 'message' => 'Assignment rule not found'];
            }

            return [
                'success' => true,
                'message' => 'Assignment rule deleted successfully'
            ];

        } catch (\Exception $e) {
            $this->logger && $this->logger->error('Rule deletion failed: ' . $e->getMessage());
            return ['success' => false, 'message' => 'Failed to delete assignment rule: ' . $e->getMessage()];
        }
    }

    /**
     * Get all assignment rules
     *
     * @param array $filters Optional filters
     * @return array List of rules
     */
    public function getRules($filters = [])
    {
        try {
            $query = "
                SELECT
                    id, name, description, rule_type, conditions, actions,
                    is_active, priority, created_by, created_at, updated_at
                FROM support_assignment_rules
                WHERE 1=1
            ";

            $params = [];

            if (isset($filters['is_active'])) {
                $query .= " AND is_active = ?";
                $params[] = $filters['is_active'];
            }

            if (isset($filters['rule_type'])) {
                $query .= " AND rule_type = ?";
                $params[] = $filters['rule_type'];
            }

            $query .= " ORDER BY priority DESC, created_at DESC";

            $stmt = $this->db->prepare($query);
            $stmt->execute($params);
            $rules = $stmt->fetchAll();

            // Decode JSON fields
            foreach ($rules as &$rule) {
                $rule['conditions'] = json_decode($rule['conditions'], true);
                $rule['actions'] = json_decode($rule['actions'], true);
            }

            return [
                'success' => true,
                'rules' => $rules
            ];

        } catch (\Exception $e) {
            $this->logger && $this->logger->error('Failed to get rules: ' . $e->getMessage());
            return ['success' => false, 'message' => 'Failed to retrieve assignment rules: ' . $e->getMessage()];
        }
    }

    /**
     * Evaluate assignment rules for a ticket
     *
     * @param array $ticket Ticket data
     * @return array Matching rules with their actions
     */
    public function evaluateRulesForTicket($ticket)
    {
        try {
            $rules = $this->getRules(['is_active' => true]);

            if (!$rules['success']) {
                return [];
            }

            $matchingRules = [];

            foreach ($rules['rules'] as $rule) {
                if ($this->ruleMatchesTicket($rule, $ticket)) {
                    $matchingRules[] = $rule;
                }
            }

            // Sort by priority (highest first)
            usort($matchingRules, function($a, $b) {
                return $b['priority'] <=> $a['priority'];
            });

            return $matchingRules;

        } catch (\Exception $e) {
            $this->logger && $this->logger->error('Rule evaluation failed: ' . $e->getMessage());
            return [];
        }
    }

    /**
     * Check if a rule matches a ticket
     *
     * @param array $rule Rule configuration
     * @param array $ticket Ticket data
     * @return bool Whether the rule matches
     */
    private function ruleMatchesTicket($rule, $ticket)
    {
        $conditions = $rule['conditions'] ?? [];

        foreach ($conditions as $condition) {
            if (!$this->evaluateCondition($condition, $ticket)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Evaluate a single condition
     *
     * @param array $condition Condition configuration
     * @param array $ticket Ticket data
     * @return bool Whether the condition is met
     */
    private function evaluateCondition($condition, $ticket)
    {
        $type = $condition['type'] ?? '';
        $operator = $condition['operator'] ?? 'equals';
        $value = $condition['value'] ?? null;

        switch ($type) {
            case self::CONDITION_PRIORITY:
                return $this->evaluateComparison($ticket['priority'], $operator, $value);

            case self::CONDITION_CATEGORY:
                return $this->evaluateComparison($ticket['category_id'], $operator, $value);

            case self::CONDITION_TAG:
                return $this->ticketHasTag($ticket['id'], $value);

            case self::CONDITION_USER_TYPE:
                return $this->evaluateUserType($ticket['user_id'], $value);

            case self::CONDITION_TIME_OF_DAY:
                return $this->evaluateTimeOfDay($value);

            case self::CONDITION_WORKLOAD:
                return $this->evaluateWorkloadCondition($value);

            default:
                return false;
        }
    }

    /**
     * Evaluate comparison operators
     */
    private function evaluateComparison($actualValue, $operator, $expectedValue)
    {
        switch ($operator) {
            case 'equals':
                return $actualValue == $expectedValue;
            case 'not_equals':
                return $actualValue != $expectedValue;
            case 'greater_than':
                return $actualValue > $expectedValue;
            case 'less_than':
                return $actualValue < $expectedValue;
            case 'in':
                return is_array($expectedValue) && in_array($actualValue, $expectedValue);
            case 'not_in':
                return is_array($expectedValue) && !in_array($actualValue, $expectedValue);
            default:
                return false;
        }
    }

    /**
     * Check if ticket has a specific tag
     */
    private function ticketHasTag($ticketId, $tagName)
    {
        $stmt = $this->db->prepare("
            SELECT COUNT(*) as count
            FROM support_ticket_tag_relations str
            JOIN support_ticket_tags st ON str.tag_id = st.id
            WHERE str.ticket_id = ? AND st.name = ?
        ");

        $stmt->execute([$ticketId, $tagName]);
        $result = $stmt->fetch();

        return $result['count'] > 0;
    }

    /**
     * Evaluate user type condition
     */
    private function evaluateUserType($userId, $userType)
    {
        // This could be enhanced to check user roles, subscription levels, etc.
        // For now, we'll use a simple implementation
        $stmt = $this->db->prepare("
            SELECT user_type FROM users WHERE id = ?
        ");

        $stmt->execute([$userId]);
        $user = $stmt->fetch();

        return $user && $user['user_type'] === $userType;
    }

    /**
     * Evaluate time of day condition
     */
    private function evaluateTimeOfDay($timeRange)
    {
        $currentHour = (int) date('H');
        $currentMinute = (int) date('i');
        $currentTime = $currentHour * 60 + $currentMinute;

        if (!isset($timeRange['start']) || !isset($timeRange['end'])) {
            return false;
        }

        $startTime = strtotime($timeRange['start']);
        $endTime = strtotime($timeRange['end']);

        if ($startTime <= $endTime) {
            // Same day range
            return $currentTime >= $startTime && $currentTime <= $endTime;
        } else {
            // Overnight range
            return $currentTime >= $startTime || $currentTime <= $endTime;
        }
    }

    /**
     * Evaluate workload condition
     */
    private function evaluateWorkloadCondition($workloadThreshold)
    {
        // Get current system workload
        $stmt = $this->db->prepare("
            SELECT
                COUNT(CASE WHEN status NOT IN ('resolved', 'closed') THEN 1 END) as active_tickets,
                COUNT(CASE WHEN priority = 'urgent' AND status NOT IN ('resolved', 'closed') THEN 1 END) as urgent_tickets
            FROM support_tickets
        ");

        $stmt->execute();
        $workload = $stmt->fetch();

        if (isset($workloadThreshold['max_active_tickets'])) {
            if ($workload['active_tickets'] >= $workloadThreshold['max_active_tickets']) {
                return false;
            }
        }

        if (isset($workloadThreshold['max_urgent_tickets'])) {
            if ($workload['urgent_tickets'] >= $workloadThreshold['max_urgent_tickets']) {
                return false;
            }
        }

        return true;
    }

    /**
     * Execute actions for a matching rule
     *
     * @param array $rule Rule configuration
     * @param array $ticket Ticket data
     * @return array Execution results
     */
    public function executeRuleActions($rule, $ticket)
    {
        $actions = $rule['actions'] ?? [];
        $results = [];

        foreach ($actions as $action) {
            $result = $this->executeAction($action, $ticket);
            $results[] = $result;
        }

        return $results;
    }

    /**
     * Execute a single action
     */
    private function executeAction($action, $ticket)
    {
        $type = $action['type'] ?? '';
        $parameters = $action['parameters'] ?? [];

        switch ($type) {
            case 'assign_to_agent':
                return $this->assignToSpecificAgent($ticket['id'], $parameters);

            case 'assign_to_group':
                return $this->assignToAgentGroup($ticket['id'], $parameters);

            case 'set_priority':
                return $this->setTicketPriority($ticket['id'], $parameters);

            case 'add_tags':
                return $this->addTagsToTicket($ticket['id'], $parameters);

            case 'notify_supervisor':
                return $this->notifySupervisor($ticket, $parameters);

            case 'escalate':
                return $this->escalateTicket($ticket['id'], $parameters);

            default:
                return ['success' => false, 'message' => 'Unknown action type: ' . $type];
        }
    }

    /**
     * Assign ticket to specific agent
     */
    private function assignToSpecificAgent($ticketId, $parameters)
    {
        if (!isset($parameters['agent_id'])) {
            return ['success' => false, 'message' => 'Agent ID not specified'];
        }

        $assignmentEngine = new SupportAssignmentEngine($this->db, $this->logger);
        return $assignmentEngine->assignTicketToAgent($ticketId, $parameters['agent_id'], 'Rule-based assignment');
    }

    /**
     * Assign ticket to agent group
     */
    private function assignToAgentGroup($ticketId, $parameters)
    {
        if (!isset($parameters['group_criteria'])) {
            return ['success' => false, 'message' => 'Group criteria not specified'];
        }

        $assignmentEngine = new SupportAssignmentEngine($this->db, $this->logger);
        return $assignmentEngine->autoAssignTicket($ticketId);
    }

    /**
     * Set ticket priority
     */
    private function setTicketPriority($ticketId, $parameters)
    {
        if (!isset($parameters['priority'])) {
            return ['success' => false, 'message' => 'Priority not specified'];
        }

        $ticketManager = new SupportTicketManager($this->db, $this->logger);
        return $ticketManager->updateTicketPriority($ticketId, $parameters['priority'], 0, 'Rule-based priority update');
    }

    /**
     * Add tags to ticket
     */
    private function addTagsToTicket($ticketId, $parameters)
    {
        if (!isset($parameters['tags']) || !is_array($parameters['tags'])) {
            return ['success' => false, 'message' => 'Tags not specified'];
        }

        $adminController = new SupportAdminController();
        return $adminController->addTags($this->createMockRequest(), $ticketId);
    }

    /**
     * Notify supervisor
     */
    private function notifySupervisor($ticket, $parameters)
    {
        // Implementation would send notifications to supervisors
        $this->logger && $this->logger->info('Supervisor notification triggered', [
            'ticket_id' => $ticket['id'],
            'reason' => $parameters['reason'] ?? 'Rule-based notification'
        ]);

        return ['success' => true, 'message' => 'Supervisor notified'];
    }

    /**
     * Escalate ticket
     */
    private function escalateTicket($ticketId, $parameters)
    {
        $ticketManager = new SupportTicketManager($this->db, $this->logger);
        return $ticketManager->updateTicketStatus($ticketId, 'escalated', 0, $parameters);
    }

    /**
     * Create mock request for internal use
     */
    private function createMockRequest()
    {
        return new class {
            public function getUserId() { return 0; }
        };
    }

    /**
     * Get rule statistics
     */
    public function getRuleStats($ruleId = null, $days = 30)
    {
        try {
            if ($ruleId) {
                // Stats for specific rule
                $stmt = $this->db->prepare("
                    SELECT
                        COUNT(*) as executions,
                        AVG(EXTRACT(EPOCH FROM (executed_at - created_at))/3600) as avg_execution_time,
                        COUNT(CASE WHEN success THEN 1 END) as successful_executions
                    FROM support_rule_executions
                    WHERE rule_id = ? AND executed_at >= NOW() - INTERVAL '{$days} days'
                ");

                $stmt->execute([$ruleId]);
                $stats = $stmt->fetch();

                return [
                    'success' => true,
                    'stats' => $stats
                ];
            } else {
                // Overall stats
                $stmt = $this->db->prepare("
                    SELECT
                        COUNT(*) as total_executions,
                        COUNT(DISTINCT rule_id) as active_rules,
                        AVG(EXTRACT(EPOCH FROM (executed_at - created_at))/3600) as avg_execution_time,
                        COUNT(CASE WHEN success THEN 1 END) as successful_executions
                    FROM support_rule_executions
                    WHERE executed_at >= NOW() - INTERVAL '{$days} days'
                ");

                $stmt->execute();
                $stats = $stmt->fetch();

                return [
                    'success' => true,
                    'stats' => $stats
                ];
            }

        } catch (\Exception $e) {
            $this->logger && $this->logger->error('Failed to get rule stats: ' . $e->getMessage());
            return ['success' => false, 'message' => 'Failed to retrieve rule statistics: ' . $e->getMessage()];
        }
    }

    /**
     * Test a rule against sample data
     */
    public function testRule($ruleData, $testTicket)
    {
        try {
            $rule = [
                'conditions' => $ruleData['conditions'] ?? [],
                'actions' => $ruleData['actions'] ?? [],
                'priority' => $ruleData['priority'] ?? 50
            ];

            $matches = $this->ruleMatchesTicket($rule, $testTicket);

            $result = [
                'rule_matches' => $matches,
                'conditions_evaluated' => []
            ];

            // Evaluate each condition
            foreach ($rule['conditions'] as $condition) {
                $conditionResult = $this->evaluateCondition($condition, $testTicket);
                $result['conditions_evaluated'][] = [
                    'condition' => $condition,
                    'result' => $conditionResult
                ];
            }

            return [
                'success' => true,
                'test_result' => $result
            ];

        } catch (\Exception $e) {
            $this->logger && $this->logger->error('Rule test failed: ' . $e->getMessage());
            return ['success' => false, 'message' => 'Failed to test rule: ' . $e->getMessage()];
        }
    }
}
