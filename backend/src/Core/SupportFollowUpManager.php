<?php

namespace TPT\Core;

/**
 * Support Follow-Up Manager
 * Handles automated follow-ups, resolution verification, and customer satisfaction tracking
 */
class SupportFollowUpManager
{
    private $db;
    private $logger;

    // Follow-up types
    const FOLLOW_UP_RESOLUTION_VERIFICATION = 'resolution_verification';
    const FOLLOW_UP_SATISFACTION_CHECK = 'satisfaction_check';
    const FOLLOW_UP_ESCALATION_CHECK = 'escalation_check';
    const FOLLOW_UP_REOPEN_CHECK = 'reopen_check';
    const FOLLOW_UP_CUSTOM = 'custom';

    // Follow-up status
    const STATUS_PENDING = 'pending';
    const STATUS_SENT = 'sent';
    const STATUS_COMPLETED = 'completed';
    const STATUS_CANCELLED = 'cancelled';
    const STATUS_EXPIRED = 'expired';

    // Follow-up triggers
    const TRIGGER_RESOLUTION = 'ticket_resolved';
    const TRIGGER_CLOSURE = 'ticket_closed';
    const TRIGGER_TIME_BASED = 'time_based';
    const TRIGGER_MANUAL = 'manual';
    const TRIGGER_SLA_BREACH = 'sla_breach';

    // Response types
    const RESPONSE_POSITIVE = 'positive';
    const RESPONSE_NEGATIVE = 'negative';
    const RESPONSE_NEUTRAL = 'neutral';
    const RESPONSE_NO_RESPONSE = 'no_response';

    public function __construct($db, $logger = null)
    {
        $this->db = $db;
        $this->logger = $logger;
    }

    /**
     * Create a follow-up rule
     *
     * @param array $ruleData Follow-up rule data
     * @return array Result of creation
     */
    public function createFollowUpRule($ruleData)
    {
        try {
            // Validate rule data
            $validationRules = [
                'name' => 'required|string|max:200',
                'description' => 'string|max:500',
                'follow_up_type' => 'required|in:resolution_verification,satisfaction_check,escalation_check,reopen_check,custom',
                'trigger_type' => 'required|in:ticket_resolved,ticket_closed,time_based,manual,sla_breach',
                'delay_hours' => 'numeric|min:0|max:720', // Max 30 days
                'max_attempts' => 'numeric|min:1|max:5',
                'is_active' => 'boolean',
                'conditions' => 'array',
                'template' => 'array'
            ];

            $validator = new Validator();
            $validation = $validator->validate($ruleData, $validationRules);
            if (!$validation) {
                return ['success' => false, 'message' => 'Validation failed', 'errors' => $validator->errors()];
            }

            $this->db->beginTransaction();

            // Create follow-up rule
            $stmt = $this->db->prepare("
                INSERT INTO support_follow_up_rules (
                    name, description, follow_up_type, trigger_type,
                    delay_hours, max_attempts, is_active, conditions, template,
                    created_at, updated_at
                ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, NOW(), NOW())
                RETURNING id
            ");

            $stmt->execute([
                $ruleData['name'],
                $ruleData['description'] ?? null,
                $ruleData['follow_up_type'],
                $ruleData['trigger_type'],
                $ruleData['delay_hours'] ?? 24,
                $ruleData['max_attempts'] ?? 1,
                $ruleData['is_active'] ?? true,
                json_encode($ruleData['conditions'] ?? []),
                json_encode($ruleData['template'] ?? [])
            ]);

            $ruleId = $stmt->fetchColumn();

            $this->db->commit();

            // Log rule creation
            $this->logger && $this->logger->info('Follow-up rule created', [
                'rule_id' => $ruleId,
                'name' => $ruleData['name'],
                'type' => $ruleData['follow_up_type']
            ]);

            return [
                'success' => true,
                'message' => 'Follow-up rule created successfully',
                'rule_id' => $ruleId
            ];

        } catch (\Exception $e) {
            $this->db->rollBack();
            $this->logger && $this->logger->error('Follow-up rule creation failed: ' . $e->getMessage());
            return ['success' => false, 'message' => 'Failed to create follow-up rule'];
        }
    }

    /**
     * Trigger follow-up for a ticket
     *
     * @param int $ticketId Ticket ID
     * @param string $triggerType Trigger type
     * @param array $context Additional context
     * @return array Result of triggering
     */
    public function triggerFollowUp($ticketId, $triggerType, $context = [])
    {
        try {
            // Get applicable follow-up rules
            $rules = $this->getApplicableFollowUpRules($triggerType);

            if (empty($rules)) {
                return [
                    'success' => true,
                    'message' => 'No applicable follow-up rules found',
                    'follow_ups_created' => 0
                ];
            }

            $this->db->beginTransaction();

            $followUpsCreated = 0;
            foreach ($rules as $rule) {
                // Check if follow-up already exists for this ticket and rule
                $stmt = $this->db->prepare("
                    SELECT id FROM support_follow_ups
                    WHERE ticket_id = ? AND rule_id = ? AND status IN (?, ?)
                ");

                $stmt->execute([$ticketId, $rule['id'], self::STATUS_PENDING, self::STATUS_SENT]);
                if ($stmt->fetch()) {
                    continue; // Follow-up already exists
                }

                // Calculate scheduled time
                $scheduledTime = date('Y-m-d H:i:s', strtotime("+{$rule['delay_hours']} hours"));

                // Create follow-up
                $stmt = $this->db->prepare("
                    INSERT INTO support_follow_ups (
                        ticket_id, rule_id, status, scheduled_time,
                        attempt_count, max_attempts, context, created_at
                    ) VALUES (?, ?, ?, ?, ?, ?, ?, NOW())
                ");

                $stmt->execute([
                    $ticketId,
                    $rule['id'],
                    self::STATUS_PENDING,
                    $scheduledTime,
                    0,
                    $rule['max_attempts'],
                    json_encode($context)
                ]);

                $followUpsCreated++;

                // Log follow-up creation
                $this->logger && $this->logger->info('Follow-up scheduled', [
                    'ticket_id' => $ticketId,
                    'rule_id' => $rule['id'],
                    'scheduled_time' => $scheduledTime
                ]);
            }

            $this->db->commit();

            return [
                'success' => true,
                'message' => "Created {$followUpsCreated} follow-up(s)",
                'follow_ups_created' => $followUpsCreated
            ];

        } catch (\Exception $e) {
            $this->db->rollBack();
            $this->logger && $this->logger->error('Follow-up trigger failed: ' . $e->getMessage());
            return ['success' => false, 'message' => 'Failed to trigger follow-up'];
        }
    }

    /**
     * Process pending follow-ups
     *
     * @return array Processing results
     */
    public function processPendingFollowUps()
    {
        try {
            // Get pending follow-ups that are due
            $stmt = $this->db->prepare("
                SELECT sf.*, sfr.template, st.subject as ticket_subject, u.email as user_email
                FROM support_follow_ups sf
                JOIN support_follow_up_rules sfr ON sf.rule_id = sfr.id
                JOIN support_tickets st ON sf.ticket_id = st.id
                JOIN users u ON st.user_id = u.id
                WHERE sf.status = ? AND sf.scheduled_time <= NOW()
                    AND sf.attempt_count < sf.max_attempts
                    AND sfr.is_active = true
                ORDER BY sf.scheduled_time ASC
                LIMIT 50
            ");

            $stmt->execute([self::STATUS_PENDING]);
            $pendingFollowUps = $stmt->fetchAll();

            $this->db->beginTransaction();

            $processed = 0;
            $sent = 0;
            $failed = 0;

            foreach ($pendingFollowUps as $followUp) {
                try {
                    $result = $this->sendFollowUp($followUp);

                    if ($result['success']) {
                        // Update follow-up status
                        $stmt = $this->db->prepare("
                            UPDATE support_follow_ups
                            SET status = ?, attempt_count = attempt_count + 1,
                                last_attempt_at = NOW(), updated_at = NOW()
                            WHERE id = ?
                        ");

                        $stmt->execute([self::STATUS_SENT, $followUp['id']]);
                        $sent++;
                    } else {
                        // Increment attempt count
                        $stmt = $this->db->prepare("
                            UPDATE support_follow_ups
                            SET attempt_count = attempt_count + 1,
                                last_attempt_at = NOW(), updated_at = NOW()
                            WHERE id = ?
                        ");

                        $stmt->execute([$followUp['id']]);
                        $failed++;
                    }

                    $processed++;

                } catch (\Exception $e) {
                    $this->logger && $this->logger->error('Follow-up processing error for ID ' . $followUp['id'] . ': ' . $e->getMessage());
                    $failed++;
                }
            }

            $this->db->commit();

            // Log processing results
            $this->logger && $this->logger->info('Follow-up processing completed', [
                'processed' => $processed,
                'sent' => $sent,
                'failed' => $failed
            ]);

            return [
                'success' => true,
                'processed' => $processed,
                'sent' => $sent,
                'failed' => $failed
            ];

        } catch (\Exception $e) {
            $this->db->rollBack();
            $this->logger && $this->logger->error('Process pending follow-ups failed: ' . $e->getMessage());
            return ['success' => false, 'message' => 'Failed to process pending follow-ups'];
        }
    }

    /**
     * Record follow-up response
     *
     * @param int $followUpId Follow-up ID
     * @param string $responseType Response type
     * @param array $responseData Additional response data
     * @param int $userId User providing response
     * @return array Result of recording response
     */
    public function recordFollowUpResponse($followUpId, $responseType, $responseData = [], $userId = null)
    {
        try {
            $this->db->beginTransaction();

            // Update follow-up with response
            $stmt = $this->db->prepare("
                UPDATE support_follow_ups
                SET status = ?, response_type = ?, response_data = ?,
                    responded_at = NOW(), responded_by = ?, updated_at = NOW()
                WHERE id = ?
            ");

            $stmt->execute([
                self::STATUS_COMPLETED,
                $responseType,
                json_encode($responseData),
                $userId,
                $followUpId
            ]);

            // Get follow-up details for additional processing
            $stmt = $this->db->prepare("
                SELECT sf.*, sfr.follow_up_type
                FROM support_follow_ups sf
                JOIN support_follow_up_rules sfr ON sf.rule_id = sfr.id
                WHERE sf.id = ?
            ");

            $stmt->execute([$followUpId]);
            $followUp = $stmt->fetch();

            // Process response based on type
            $this->processFollowUpResponse($followUp, $responseType, $responseData);

            $this->db->commit();

            // Log response
            $this->logger && $this->logger->info('Follow-up response recorded', [
                'follow_up_id' => $followUpId,
                'response_type' => $responseType,
                'user_id' => $userId
            ]);

            return [
                'success' => true,
                'message' => 'Follow-up response recorded successfully'
            ];

        } catch (\Exception $e) {
            $this->db->rollBack();
            $this->logger && $this->logger->error('Record follow-up response failed: ' . $e->getMessage());
            return ['success' => false, 'message' => 'Failed to record follow-up response'];
        }
    }

    /**
     * Get follow-up analytics
     *
     * @param string $dateFrom Start date
     * @param string $dateTo End date
     * @param array $filters Additional filters
     * @return array Follow-up analytics
     */
    public function getFollowUpAnalytics($dateFrom, $dateTo, $filters = [])
    {
        try {
            $whereConditions = ["sf.created_at BETWEEN ? AND ?"];
            $params = [$dateFrom, $dateTo];

            // Add filters
            if (!empty($filters['follow_up_type'])) {
                $whereConditions[] = "sfr.follow_up_type = ?";
                $params[] = $filters['follow_up_type'];
            }

            if (!empty($filters['response_type'])) {
                $whereConditions[] = "sf.response_type = ?";
                $params[] = $filters['response_type'];
            }

            $whereClause = implode(" AND ", $whereConditions);

            // Get follow-up statistics
            $stmt = $this->db->prepare("
                SELECT
                    COUNT(*) as total_follow_ups,
                    COUNT(CASE WHEN sf.status = ? THEN 1 END) as completed_follow_ups,
                    COUNT(CASE WHEN sf.status = ? THEN 1 END) as sent_follow_ups,
                    COUNT(CASE WHEN sf.response_type = ? THEN 1 END) as positive_responses,
                    COUNT(CASE WHEN sf.response_type = ? THEN 1 END) as negative_responses,
                    AVG(EXTRACT(EPOCH FROM (sf.responded_at - sf.scheduled_time))/3600) as avg_response_time_hours,
                    AVG(sf.attempt_count) as avg_attempts
                FROM support_follow_ups sf
                JOIN support_follow_up_rules sfr ON sf.rule_id = sfr.id
                WHERE {$whereClause}
            ");

            $paramsExtended = array_merge($params, [
                self::STATUS_COMPLETED,
                self::STATUS_SENT,
                self::RESPONSE_POSITIVE,
                self::RESPONSE_NEGATIVE
            ]);

            $stmt->execute($paramsExtended);
            $stats = $stmt->fetch();

            // Calculate response rate
            $totalSent = $stats['sent_follow_ups'];
            $totalCompleted = $stats['completed_follow_ups'];
            $responseRate = $totalSent > 0 ? round(($totalCompleted / $totalSent) * 100, 2) : 0;

            // Get follow-up effectiveness by type
            $stmt = $this->db->prepare("
                SELECT
                    sfr.follow_up_type,
                    COUNT(*) as total_sent,
                    COUNT(CASE WHEN sf.status = ? THEN 1 END) as completed,
                    COUNT(CASE WHEN sf.response_type = ? THEN 1 END) as positive,
                    COUNT(CASE WHEN sf.response_type = ? THEN 1 END) as negative
                FROM support_follow_ups sf
                JOIN support_follow_up_rules sfr ON sf.rule_id = sfr.id
                WHERE {$whereClause}
                GROUP BY sfr.follow_up_type
                ORDER BY total_sent DESC
            ");

            $stmt->execute(array_merge($params, [
                self::STATUS_COMPLETED,
                self::RESPONSE_POSITIVE,
                self::RESPONSE_NEGATIVE
            ]));

            $effectivenessByType = $stmt->fetchAll();

            return [
                'success' => true,
                'analytics' => [
                    'summary' => [
                        'total_follow_ups' => (int)$stats['total_follow_ups'],
                        'completed_follow_ups' => (int)$stats['completed_follow_ups'],
                        'response_rate' => $responseRate,
                        'positive_responses' => (int)$stats['positive_responses'],
                        'negative_responses' => (int)$stats['negative_responses'],
                        'average_response_time' => round($stats['avg_response_time_hours'], 2),
                        'average_attempts' => round($stats['avg_attempts'], 2)
                    ],
                    'effectiveness_by_type' => $effectivenessByType
                ],
                'period' => ['from' => $dateFrom, 'to' => $dateTo]
            ];

        } catch (\Exception $e) {
            $this->logger && $this->logger->error('Follow-up analytics failed: ' . $e->getMessage());
            return ['success' => false, 'message' => 'Failed to get follow-up analytics'];
        }
    }

    /**
     * Get pending follow-ups for user
     *
     * @param int $userId User ID
     * @return array Pending follow-ups
     */
    public function getPendingFollowUpsForUser($userId)
    {
        try {
            $stmt = $this->db->prepare("
                SELECT
                    sf.id,
                    sf.ticket_id,
                    sf.scheduled_time,
                    sfr.name as rule_name,
                    sfr.follow_up_type,
                    sfr.template,
                    st.subject as ticket_subject
                FROM support_follow_ups sf
                JOIN support_follow_up_rules sfr ON sf.rule_id = sfr.id
                JOIN support_tickets st ON sf.ticket_id = st.id
                WHERE st.user_id = ? AND sf.status = ?
                    AND sf.scheduled_time <= NOW()
                    AND sf.attempt_count < sf.max_attempts
                ORDER BY sf.scheduled_time ASC
            ");

            $stmt->execute([$userId, self::STATUS_PENDING]);
            $followUps = $stmt->fetchAll();

            // Decode templates
            foreach ($followUps as &$followUp) {
                $followUp['template'] = json_decode($followUp['template'], true);
            }

            return [
                'success' => true,
                'follow_ups' => $followUps,
                'total_pending' => count($followUps)
            ];

        } catch (\Exception $e) {
            $this->logger && $this->logger->error('Get pending follow-ups failed: ' . $e->getMessage());
            return ['success' => false, 'message' => 'Failed to get pending follow-ups'];
        }
    }

    /**
     * Cancel follow-up
     *
     * @param int $followUpId Follow-up ID
     * @param string $reason Cancellation reason
     * @param int $cancelledBy User cancelling
     * @return array Result of cancellation
     */
    public function cancelFollowUp($followUpId, $reason, $cancelledBy)
    {
        try {
            $stmt = $this->db->prepare("
                UPDATE support_follow_ups
                SET status = ?, cancellation_reason = ?, cancelled_by = ?,
                    cancelled_at = NOW(), updated_at = NOW()
                WHERE id = ?
            ");

            $stmt->execute([self::STATUS_CANCELLED, $reason, $cancelledBy, $followUpId]);

            return [
                'success' => true,
                'message' => 'Follow-up cancelled successfully'
            ];

        } catch (\Exception $e) {
            $this->logger && $this->logger->error('Cancel follow-up failed: ' . $e->getMessage());
            return ['success' => false, 'message' => 'Failed to cancel follow-up'];
        }
    }

    // Private helper methods

    private function getApplicableFollowUpRules($triggerType)
    {
        $stmt = $this->db->prepare("
            SELECT * FROM support_follow_up_rules
            WHERE trigger_type = ? AND is_active = true
            ORDER BY created_at DESC
        ");

        $stmt->execute([$triggerType]);
        return $stmt->fetchAll();
    }

    private function sendFollowUp($followUp)
    {
        try {
            $template = json_decode($followUp['template'], true);

            // Prepare follow-up content
            $content = $this->prepareFollowUpContent($followUp, $template);

            // Send follow-up (email, SMS, in-app notification, etc.)
            // This would integrate with your notification system
            $this->logger && $this->logger->info('Follow-up sent', [
                'follow_up_id' => $followUp['id'],
                'ticket_id' => $followUp['ticket_id'],
                'user_email' => $followUp['user_email'],
                'type' => $followUp['follow_up_type']
            ]);

            // For now, we'll simulate successful sending
            return ['success' => true, 'message' => 'Follow-up sent successfully'];

        } catch (\Exception $e) {
            $this->logger && $this->logger->error('Send follow-up failed: ' . $e->getMessage());
            return ['success' => false, 'message' => 'Failed to send follow-up'];
        }
    }

    private function prepareFollowUpContent($followUp, $template)
    {
        // Replace placeholders in template
        $content = $template['content'] ?? '';

        $replacements = [
            '{{ticket_subject}}' => $followUp['ticket_subject'],
            '{{ticket_id}}' => $followUp['ticket_id'],
            '{{follow_up_type}}' => $followUp['follow_up_type'],
            '{{scheduled_time}}' => $followUp['scheduled_time']
        ];

        return str_replace(array_keys($replacements), array_values($replacements), $content);
    }

    private function processFollowUpResponse($followUp, $responseType, $responseData)
    {
        // Process response based on follow-up type
        switch ($followUp['follow_up_type']) {
            case self::FOLLOW_UP_RESOLUTION_VERIFICATION:
                $this->processResolutionVerificationResponse($followUp, $responseType, $responseData);
                break;

            case self::FOLLOW_UP_SATISFACTION_CHECK:
                $this->processSatisfactionResponse($followUp, $responseType, $responseData);
                break;

            case self::FOLLOW_UP_ESCALATION_CHECK:
                $this->processEscalationCheckResponse($followUp, $responseType, $responseData);
                break;

            case self::FOLLOW_UP_REOPEN_CHECK:
                $this->processReopenCheckResponse($followUp, $responseType, $responseData);
                break;
        }
    }

    private function processResolutionVerificationResponse($followUp, $responseType, $responseData)
    {
        if ($responseType === self::RESPONSE_NEGATIVE) {
            // Reopen the ticket
            $stmt = $this->db->prepare("
                UPDATE support_tickets
                SET status = 'reopened', updated_at = NOW()
                WHERE id = ?
            ");

            $stmt->execute([$followUp['ticket_id']]);

            // Add system message
            $ticketManager = new SupportTicketManager($this->db, $this->logger);
            $ticketManager->addMessage(
                $followUp['ticket_id'],
                'Ticket reopened based on follow-up response: ' . ($responseData['reason'] ?? 'Issue not resolved'),
                null,
                true
            );
        }
    }

    private function processSatisfactionResponse($followUp, $responseType, $responseData)
    {
        // Update ticket satisfaction rating
        if (isset($responseData['rating'])) {
            $stmt = $this->db->prepare("
                UPDATE support_tickets
                SET satisfaction_rating = ?, satisfaction_rated_at = NOW()
                WHERE id = ?
            ");

            $stmt->execute([$responseData['rating'], $followUp['ticket_id']]);
        }

        // If very dissatisfied, consider escalation
        if ($responseType === self::RESPONSE_NEGATIVE && isset($responseData['rating']) && $responseData['rating'] <= 2) {
            $this->triggerEscalation($followUp['ticket_id'], 'Low satisfaction rating from follow-up');
        }
    }

    private function processEscalationCheckResponse($followUp, $responseType, $responseData)
    {
        if ($responseType === self::RESPONSE_NEGATIVE) {
            $this->triggerEscalation($followUp['ticket_id'], 'Escalation requested in follow-up');
        }
    }

    private function processReopenCheckResponse($followUp, $responseType, $responseData)
    {
        if ($responseType === self::RESPONSE_NEGATIVE) {
            // Reopen the ticket
            $stmt = $this->db->prepare("
                UPDATE support_tickets
                SET status = 'reopened', updated_at = NOW()
                WHERE id = ?
            ");

            $stmt->execute([$followUp['ticket_id']]);
        }
    }

    private function triggerEscalation($ticketId, $reason)
    {
        $escalationManager = new SupportEscalationManager($this->db, $this->logger);
        $escalationManager->escalateTicket($ticketId, 'follow_up', $reason);
    }

    /**
     * Get supported follow-up types
     */
    public function getSupportedFollowUpTypes()
    {
        return [
            self::FOLLOW_UP_RESOLUTION_VERIFICATION => 'Resolution Verification',
            self::FOLLOW_UP_SATISFACTION_CHECK => 'Satisfaction Check',
            self::FOLLOW_UP_ESCALATION_CHECK => 'Escalation Check',
            self::FOLLOW_UP_REOPEN_CHECK => 'Reopen Check',
            self::FOLLOW_UP_CUSTOM => 'Custom'
        ];
    }

    /**
     * Get supported trigger types
     */
    public function getSupportedTriggerTypes()
    {
        return [
            self::TRIGGER_RESOLUTION => 'Ticket Resolution',
            self::TRIGGER_CLOSURE => 'Ticket Closure',
            self::TRIGGER_TIME_BASED => 'Time Based',
            self::TRIGGER_MANUAL => 'Manual',
            self::TRIGGER_SLA_BREACH => 'SLA Breach'
        ];
    }

    /**
     * Get supported response types
     */
    public function getSupportedResponseTypes()
    {
        return [
            self::RESPONSE_POSITIVE => 'Positive',
            self::RESPONSE_NEGATIVE => 'Negative',
            self::RESPONSE_NEUTRAL => 'Neutral',
            self::RESPONSE_NO_RESPONSE => 'No Response'
        ];
    }
}
