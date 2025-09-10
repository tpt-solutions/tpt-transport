<?php

namespace TPT\Core;

/**
 * Support Auto-Close Manager
 * Handles automatic ticket closure based on configurable rules and conditions
 */
class SupportAutoCloseManager
{
    private $db;
    private $logger;
    private $ticketManager;

    // Auto-close conditions
    const CONDITION_RESOLVED_NO_ACTIVITY = 'resolved_no_activity';
    const CONDITION_CUSTOMER_SATISFIED = 'customer_satisfied';
    const CONDITION_TIME_BASED = 'time_based';
    const CONDITION_MANUAL_TRIGGER = 'manual_trigger';

    // Auto-close rules
    const RULE_INACTIVITY_DAYS = 'inactivity_days';
    const RULE_SATISFACTION_RATING = 'satisfaction_rating';
    const RULE_TIME_ELAPSED = 'time_elapsed';
    const RULE_CUSTOM_CONDITION = 'custom_condition';

    // Status transitions
    const STATUS_AUTO_CLOSED = 'auto_closed';
    const STATUS_RESOLVED = 'resolved';

    public function __construct($db, $logger = null)
    {
        $this->db = $db;
        $this->logger = $logger;
        $this->ticketManager = new SupportTicketManager($db, $logger);
    }

    /**
     * Process auto-close for tickets
     *
     * @param array $filters Optional filters for ticket selection
     * @return array Processing results
     */
    public function processAutoClose($filters = [])
    {
        try {
            $this->db->beginTransaction();

            // Get tickets eligible for auto-close
            $eligibleTickets = $this->getEligibleTickets($filters);

            $processed = 0;
            $closed = 0;
            $skipped = 0;
            $errors = [];

            foreach ($eligibleTickets as $ticket) {
                try {
                    $result = $this->evaluateAndCloseTicket($ticket);

                    if ($result['should_close']) {
                        $closeResult = $this->closeTicket($ticket, $result['reason'], $result['condition']);
                        if ($closeResult['success']) {
                            $closed++;
                        } else {
                            $errors[] = [
                                'ticket_id' => $ticket['id'],
                                'error' => $closeResult['message']
                            ];
                        }
                    } else {
                        $skipped++;
                    }

                    $processed++;

                } catch (\Exception $e) {
                    $errors[] = [
                        'ticket_id' => $ticket['id'],
                        'error' => $e->getMessage()
                    ];
                    $this->logger && $this->logger->error('Auto-close processing error for ticket ' . $ticket['id'] . ': ' . $e->getMessage());
                }
            }

            $this->db->commit();

            // Log auto-close processing
            $this->logger && $this->logger->info('Auto-close processing completed', [
                'processed' => $processed,
                'closed' => $closed,
                'skipped' => $skipped,
                'errors' => count($errors)
            ]);

            return [
                'success' => true,
                'processed' => $processed,
                'closed' => $closed,
                'skipped' => $skipped,
                'errors' => $errors
            ];

        } catch (\Exception $e) {
            $this->db->rollBack();
            $this->logger && $this->logger->error('Auto-close processing failed: ' . $e->getMessage());
            return ['success' => false, 'message' => 'Auto-close processing failed: ' . $e->getMessage()];
        }
    }

    /**
     * Evaluate if a ticket should be auto-closed
     *
     * @param array $ticket Ticket data
     * @return array Evaluation result
     */
    public function evaluateTicketForAutoClose($ticket)
    {
        try {
            $rules = $this->getAutoCloseRules();

            foreach ($rules as $rule) {
                if (!$this->isRuleApplicable($rule, $ticket)) {
                    continue;
                }

                $evaluation = $this->evaluateRule($rule, $ticket);

                if ($evaluation['should_close']) {
                    return [
                        'should_close' => true,
                        'reason' => $evaluation['reason'],
                        'condition' => $rule['condition'],
                        'rule_id' => $rule['id']
                    ];
                }
            }

            return [
                'should_close' => false,
                'reason' => 'No auto-close conditions met'
            ];

        } catch (\Exception $e) {
            $this->logger && $this->logger->error('Ticket evaluation failed: ' . $e->getMessage());
            return [
                'should_close' => false,
                'reason' => 'Evaluation failed: ' . $e->getMessage()
            ];
        }
    }

    /**
     * Configure auto-close rules
     *
     * @param array $rulesConfiguration Rules configuration
     * @return array Configuration result
     */
    public function configureAutoCloseRules($rulesConfiguration)
    {
        try {
            $this->db->beginTransaction();

            // Clear existing rules
            $stmt = $this->db->prepare("DELETE FROM support_auto_close_rules");
            $stmt->execute();

            // Insert new rules
            $stmt = $this->db->prepare("
                INSERT INTO support_auto_close_rules (
                    name, condition_type, rule_type, rule_value, is_active,
                    created_at, updated_at
                ) VALUES (?, ?, ?, ?, ?, NOW(), NOW())
            ");

            $configured = 0;
            foreach ($rulesConfiguration as $rule) {
                $stmt->execute([
                    $rule['name'],
                    $rule['condition_type'],
                    $rule['rule_type'],
                    json_encode($rule['rule_value']),
                    $rule['is_active'] ?? true
                ]);
                $configured++;
            }

            $this->db->commit();

            // Log configuration change
            $this->logger && $this->logger->info('Auto-close rules configured', [
                'rules_count' => $configured
            ]);

            return [
                'success' => true,
                'message' => "Configured {$configured} auto-close rules",
                'rules_configured' => $configured
            ];

        } catch (\Exception $e) {
            $this->db->rollBack();
            $this->logger && $this->logger->error('Auto-close rules configuration failed: ' . $e->getMessage());
            return ['success' => false, 'message' => 'Failed to configure auto-close rules'];
        }
    }

    /**
     * Get auto-close rules
     *
     * @return array Auto-close rules
     */
    public function getAutoCloseRules()
    {
        try {
            $stmt = $this->db->prepare("
                SELECT * FROM support_auto_close_rules
                WHERE is_active = true
                ORDER BY created_at
            ");

            $stmt->execute();
            $rules = $stmt->fetchAll();

            // Decode rule values
            foreach ($rules as &$rule) {
                $rule['rule_value'] = json_decode($rule['rule_value'], true);
            }

            return $rules;

        } catch (\Exception $e) {
            $this->logger && $this->logger->error('Get auto-close rules failed: ' . $e->getMessage());
            return [];
        }
    }

    /**
     * Preview auto-close candidates
     *
     * @param array $filters Optional filters
     * @return array Preview results
     */
    public function previewAutoCloseCandidates($filters = [])
    {
        try {
            $eligibleTickets = $this->getEligibleTickets($filters);

            $candidates = [];
            foreach ($eligibleTickets as $ticket) {
                $evaluation = $this->evaluateTicketForAutoClose($ticket);

                if ($evaluation['should_close']) {
                    $candidates[] = [
                        'ticket_id' => $ticket['id'],
                        'subject' => $ticket['subject'],
                        'status' => $ticket['status'],
                        'priority' => $ticket['priority'],
                        'last_activity' => $ticket['updated_at'],
                        'reason' => $evaluation['reason'],
                        'condition' => $evaluation['condition']
                    ];
                }
            }

            return [
                'success' => true,
                'candidates' => $candidates,
                'total_candidates' => count($candidates)
            ];

        } catch (\Exception $e) {
            $this->logger && $this->logger->error('Preview auto-close candidates failed: ' . $e->getMessage());
            return ['success' => false, 'message' => 'Failed to preview auto-close candidates'];
        }
    }

    /**
     * Manually trigger auto-close for specific tickets
     *
     * @param array $ticketIds Ticket IDs to auto-close
     * @param string $reason Reason for manual auto-close
     * @param int $userId User triggering the auto-close
     * @return array Manual auto-close result
     */
    public function manualAutoClose($ticketIds, $reason, $userId)
    {
        try {
            $this->db->beginTransaction();

            $processed = 0;
            $closed = 0;
            $errors = [];

            foreach ($ticketIds as $ticketId) {
                try {
                    $ticket = $this->getTicketDetails($ticketId);
                    if (!$ticket) {
                        $errors[] = ['ticket_id' => $ticketId, 'error' => 'Ticket not found'];
                        continue;
                    }

                    // Check if ticket is eligible for auto-close
                    if (!$this->isTicketEligibleForAutoClose($ticket)) {
                        $errors[] = ['ticket_id' => $ticketId, 'error' => 'Ticket not eligible for auto-close'];
                        continue;
                    }

                    $closeResult = $this->closeTicket($ticket, $reason, self::CONDITION_MANUAL_TRIGGER);
                    if ($closeResult['success']) {
                        $closed++;
                    } else {
                        $errors[] = ['ticket_id' => $ticketId, 'error' => $closeResult['message']];
                    }

                    $processed++;

                } catch (\Exception $e) {
                    $errors[] = ['ticket_id' => $ticketId, 'error' => $e->getMessage()];
                }
            }

            $this->db->commit();

            // Log manual auto-close
            $this->logger && $this->logger->info('Manual auto-close completed', [
                'user_id' => $userId,
                'processed' => $processed,
                'closed' => $closed,
                'errors' => count($errors)
            ]);

            return [
                'success' => true,
                'processed' => $processed,
                'closed' => $closed,
                'errors' => $errors
            ];

        } catch (\Exception $e) {
            $this->db->rollBack();
            $this->logger && $this->logger->error('Manual auto-close failed: ' . $e->getMessage());
            return ['success' => false, 'message' => 'Manual auto-close failed: ' . $e->getMessage()];
        }
    }

    /**
     * Get auto-close statistics
     *
     * @param string $dateFrom Start date
     * @param string $dateTo End date
     * @return array Auto-close statistics
     */
    public function getAutoCloseStatistics($dateFrom, $dateTo)
    {
        try {
            $stats = [];

            // Overall auto-close statistics
            $stmt = $this->db->prepare("
                SELECT
                    COUNT(*) as total_auto_closed,
                    COUNT(CASE WHEN auto_close_condition = 'resolved_no_activity' THEN 1 END) as closed_no_activity,
                    COUNT(CASE WHEN auto_close_condition = 'customer_satisfied' THEN 1 END) as closed_satisfied,
                    COUNT(CASE WHEN auto_close_condition = 'time_based' THEN 1 END) as closed_time_based,
                    COUNT(CASE WHEN auto_close_condition = 'manual_trigger' THEN 1 END) as closed_manual
                FROM support_tickets
                WHERE status = ? AND auto_closed_at BETWEEN ? AND ?
            ");

            $stmt->execute([self::STATUS_AUTO_CLOSED, $dateFrom, $dateTo]);
            $stats['auto_close_summary'] = $stmt->fetch();

            // Auto-close by category
            $stmt = $this->db->prepare("
                SELECT
                    sc.name as category_name,
                    COUNT(*) as auto_closed_count
                FROM support_tickets st
                JOIN support_categories sc ON st.category_id = sc.id
                WHERE st.status = ? AND st.auto_closed_at BETWEEN ? AND ?
                GROUP BY sc.id, sc.name
                ORDER BY auto_closed_count DESC
            ");

            $stmt->execute([self::STATUS_AUTO_CLOSED, $dateFrom, $dateTo]);
            $stats['by_category'] = $stmt->fetchAll();

            // Average time to auto-close
            $stmt = $this->db->prepare("
                SELECT
                    AVG(EXTRACT(EPOCH FROM (auto_closed_at - resolved_at))/86400) as avg_days_to_auto_close
                FROM support_tickets
                WHERE status = ? AND auto_closed_at IS NOT NULL AND resolved_at IS NOT NULL
                    AND auto_closed_at BETWEEN ? AND ?
            ");

            $stmt->execute([self::STATUS_AUTO_CLOSED, $dateFrom, $dateTo]);
            $stats['timing'] = $stmt->fetch();

            return [
                'success' => true,
                'period' => ['from' => $dateFrom, 'to' => $dateTo],
                'statistics' => $stats
            ];

        } catch (\Exception $e) {
            $this->logger && $this->logger->error('Auto-close statistics failed: ' . $e->getMessage());
            return ['success' => false, 'message' => 'Failed to get auto-close statistics'];
        }
    }

    // Private helper methods

    private function getEligibleTickets($filters = [])
    {
        $whereConditions = [
            "st.status IN ('resolved', 'pending')",
            "st.auto_close_eligible = true"
        ];
        $params = [];

        // Add date filters
        if (!empty($filters['date_from'])) {
            $whereConditions[] = "st.updated_at >= ?";
            $params[] = $filters['date_from'];
        }

        if (!empty($filters['date_to'])) {
            $whereConditions[] = "st.updated_at <= ?";
            $params[] = $filters['date_to'];
        }

        // Add category filter
        if (!empty($filters['category_id'])) {
            $whereConditions[] = "st.category_id = ?";
            $params[] = $filters['category_id'];
        }

        // Add priority filter
        if (!empty($filters['priority'])) {
            $whereConditions[] = "st.priority = ?";
            $params[] = $filters['priority'];
        }

        $whereClause = implode(" AND ", $whereConditions);

        $stmt = $this->db->prepare("
            SELECT
                st.*,
                sc.name as category_name,
                u.name as user_name,
                ua.name as agent_name
            FROM support_tickets st
            LEFT JOIN support_categories sc ON st.category_id = sc.id
            LEFT JOIN users u ON st.user_id = u.id
            LEFT JOIN users ua ON st.assigned_agent_id = ua.id
            WHERE {$whereClause}
            ORDER BY st.updated_at ASC
        ");

        $stmt->execute($params);
        return $stmt->fetchAll();
    }

    private function evaluateAndCloseTicket($ticket)
    {
        $evaluation = $this->evaluateTicketForAutoClose($ticket);

        if ($evaluation['should_close']) {
            return $this->closeTicket($ticket, $evaluation['reason'], $evaluation['condition']);
        }

        return ['success' => false, 'message' => 'Ticket not eligible for auto-close'];
    }

    private function isRuleApplicable($rule, $ticket)
    {
        // Check if rule applies to ticket's current state
        switch ($rule['condition_type']) {
            case self::CONDITION_RESOLVED_NO_ACTIVITY:
                return $ticket['status'] === 'resolved';
            case self::CONDITION_CUSTOMER_SATISFIED:
                return $this->hasPositiveCustomerRating($ticket['id']);
            case self::CONDITION_TIME_BASED:
                return $this->hasExceededTimeThreshold($ticket, $rule);
            default:
                return true;
        }
    }

    private function evaluateRule($rule, $ticket)
    {
        switch ($rule['rule_type']) {
            case self::RULE_INACTIVITY_DAYS:
                return $this->evaluateInactivityRule($rule, $ticket);
            case self::RULE_SATISFACTION_RATING:
                return $this->evaluateSatisfactionRule($rule, $ticket);
            case self::RULE_TIME_ELAPSED:
                return $this->evaluateTimeRule($rule, $ticket);
            default:
                return ['should_close' => false, 'reason' => 'Unknown rule type'];
        }
    }

    private function evaluateInactivityRule($rule, $ticket)
    {
        $inactivityDays = $rule['rule_value']['days'] ?? 7;
        $lastActivity = strtotime($ticket['updated_at']);
        $daysSinceActivity = (time() - $lastActivity) / (60 * 60 * 24);

        if ($daysSinceActivity >= $inactivityDays) {
            return [
                'should_close' => true,
                'reason' => "No activity for {$daysSinceActivity} days (threshold: {$inactivityDays} days)"
            ];
        }

        return [
            'should_close' => false,
            'reason' => "Activity within threshold: {$daysSinceActivity} days"
        ];
    }

    private function evaluateSatisfactionRule($rule, $ticket)
    {
        $minRating = $rule['rule_value']['min_rating'] ?? 4;
        $rating = $this->getLatestCustomerRating($ticket['id']);

        if ($rating >= $minRating) {
            return [
                'should_close' => true,
                'reason' => "Customer satisfaction rating: {$rating} (threshold: {$minRating})"
            ];
        }

        return [
            'should_close' => false,
            'reason' => "Customer satisfaction below threshold: {$rating}"
        ];
    }

    private function evaluateTimeRule($rule, $ticket)
    {
        $maxDays = $rule['rule_value']['max_days'] ?? 30;
        $resolvedAt = strtotime($ticket['resolved_at']);
        $daysSinceResolution = (time() - $resolvedAt) / (60 * 60 * 24);

        if ($daysSinceResolution >= $maxDays) {
            return [
                'should_close' => true,
                'reason' => "Resolved {$daysSinceResolution} days ago (threshold: {$maxDays} days)"
            ];
        }

        return [
            'should_close' => false,
            'reason' => "Within time threshold: {$daysSinceResolution} days"
        ];
    }

    private function closeTicket($ticket, $reason, $condition)
    {
        try {
            // Update ticket status
            $stmt = $this->db->prepare("
                UPDATE support_tickets
                SET
                    status = ?,
                    auto_closed_at = NOW(),
                    auto_close_reason = ?,
                    auto_close_condition = ?,
                    updated_at = NOW()
                WHERE id = ?
            ");

            $stmt->execute([
                self::STATUS_AUTO_CLOSED,
                $reason,
                $condition,
                $ticket['id']
            ]);

            // Add system message about auto-close
            $this->ticketManager->addMessage(
                $ticket['id'],
                "This ticket has been automatically closed.\n\nReason: {$reason}",
                null,
                true,
                ['message_type' => 'system']
            );

            // Log auto-close
            $auditLogger = new SupportAuditLogger($this->db, $this->logger);
            $auditLogger->logStatusChange(
                $ticket['id'],
                $ticket['status'],
                self::STATUS_AUTO_CLOSED,
                null,
                "Auto-closed: {$reason}"
            );

            return [
                'success' => true,
                'message' => 'Ticket auto-closed successfully'
            ];

        } catch (\Exception $e) {
            return [
                'success' => false,
                'message' => 'Failed to close ticket: ' . $e->getMessage()
            ];
        }
    }

    private function hasPositiveCustomerRating($ticketId)
    {
        $stmt = $this->db->prepare("
            SELECT rating FROM support_ticket_ratings
            WHERE ticket_id = ? AND rating >= 4
            ORDER BY created_at DESC
            LIMIT 1
        ");

        $stmt->execute([$ticketId]);
        $rating = $stmt->fetch();

        return $rating !== false;
    }

    private function getLatestCustomerRating($ticketId)
    {
        $stmt = $this->db->prepare("
            SELECT rating FROM support_ticket_ratings
            WHERE ticket_id = ?
            ORDER BY created_at DESC
            LIMIT 1
        ");

        $stmt->execute([$ticketId]);
        $rating = $stmt->fetch();

        return $rating ? (int)$rating['rating'] : 0;
    }

    private function hasExceededTimeThreshold($ticket, $rule)
    {
        $thresholdDays = $rule['rule_value']['days'] ?? 7;
        $lastActivity = strtotime($ticket['updated_at']);
        $daysSinceActivity = (time() - $lastActivity) / (60 * 60 * 24);

        return $daysSinceActivity >= $thresholdDays;
    }

    private function isTicketEligibleForAutoClose($ticket)
    {
        // Check if ticket is in eligible status
        $eligibleStatuses = ['resolved', 'pending'];
        if (!in_array($ticket['status'], $eligibleStatuses)) {
            return false;
        }

        // Check if auto-close is enabled for this ticket
        return $ticket['auto_close_eligible'] ?? true;
    }

    private function getTicketDetails($ticketId)
    {
        $stmt = $this->db->prepare("
            SELECT st.*, u.email as customer_email
            FROM support_tickets st
            LEFT JOIN users u ON st.user_id = u.id
            WHERE st.id = ?
        ");

        $stmt->execute([$ticketId]);
        return $stmt->fetch();
    }

    /**
     * Get default auto-close rules
     */
    public function getDefaultRules()
    {
        return [
            [
                'name' => 'Auto-close resolved tickets after 7 days of inactivity',
                'condition_type' => self::CONDITION_RESOLVED_NO_ACTIVITY,
                'rule_type' => self::RULE_INACTIVITY_DAYS,
                'rule_value' => ['days' => 7],
                'is_active' => true
            ],
            [
                'name' => 'Auto-close tickets with high customer satisfaction after 3 days',
                'condition_type' => self::CONDITION_CUSTOMER_SATISFIED,
                'rule_type' => self::RULE_SATISFACTION_RATING,
                'rule_value' => ['min_rating' => 4],
                'is_active' => true
            ],
            [
                'name' => 'Auto-close resolved tickets after 30 days',
                'condition_type' => self::CONDITION_TIME_BASED,
                'rule_type' => self::RULE_TIME_ELAPSED,
                'rule_value' => ['max_days' => 30],
                'is_active' => true
            ]
        ];
    }

    /**
     * Get supported conditions
     */
    public function getSupportedConditions()
    {
        return [
            self::CONDITION_RESOLVED_NO_ACTIVITY => 'Resolved with no activity',
            self::CONDITION_CUSTOMER_SATISFIED => 'Customer satisfied',
            self::CONDITION_TIME_BASED => 'Time-based',
            self::CONDITION_MANUAL_TRIGGER => 'Manual trigger'
        ];
    }

    /**
     * Get supported rules
     */
    public function getSupportedRules()
    {
        return [
            self::RULE_INACTIVITY_DAYS => 'Inactivity days',
            self::RULE_SATISFACTION_RATING => 'Satisfaction rating',
            self::RULE_TIME_ELAPSED => 'Time elapsed',
            self::RULE_CUSTOM_CONDITION => 'Custom condition'
        ];
    }
}
