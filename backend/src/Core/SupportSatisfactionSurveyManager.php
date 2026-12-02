<?php

namespace TPT\Core;

/**
 * Support Satisfaction Survey Manager
 * Handles customer satisfaction surveys, feedback collection, and analysis
 */
class SupportSatisfactionSurveyManager
{
    private $db;
    private $logger;

    // Survey types
    const SURVEY_TYPE_POST_RESOLUTION = 'post_resolution';
    const SURVEY_TYPE_PERIODIC = 'periodic';
    const SURVEY_TYPE_TRIGGERED = 'triggered';
    const SURVEY_TYPE_CUSTOM = 'custom';

    // Survey status
    const STATUS_DRAFT = 'draft';
    const STATUS_ACTIVE = 'active';
    const STATUS_INACTIVE = 'inactive';
    const STATUS_ARCHIVED = 'archived';

    // Response status
    const RESPONSE_PENDING = 'pending';
    const RESPONSE_COMPLETED = 'completed';
    const RESPONSE_EXPIRED = 'expired';
    const RESPONSE_DECLINED = 'declined';

    // Rating scales
    const SCALE_1_TO_5 = '1_to_5';
    const SCALE_1_TO_10 = '1_to_10';
    const SCALE_NPS = 'nps'; // Net Promoter Score
    const SCALE_CSAT = 'csat'; // Customer Satisfaction
    const SCALE_CUSTOM = 'custom';

    // Trigger conditions
    const TRIGGER_RESOLUTION = 'ticket_resolved';
    const TRIGGER_TIME_BASED = 'time_based';
    const TRIGGER_MANUAL = 'manual';
    const TRIGGER_SLA_BREACH = 'sla_breach';
    const TRIGGER_ESCALATION = 'escalation';

    public function __construct($db, $logger = null)
    {
        $this->db = $db;
        $this->logger = $logger;
    }

    /**
     * Create a new survey
     *
     * @param array $surveyData Survey data
     * @return array Result of creation
     */
    public function createSurvey($surveyData)
    {
        try {
            // Validate survey data
            $validationRules = [
                'title' => 'required|string|max:200',
                'description' => 'string|max:1000',
                'survey_type' => 'required|in:post_resolution,periodic,triggered,custom',
                'rating_scale' => 'required|in:1_to_5,1_to_10,nps,csat,custom',
                'questions' => 'required|array',
                'trigger_conditions' => 'array',
                'target_audience' => 'array',
                'is_active' => 'boolean',
                'valid_days' => 'numeric|min:1|max:365'
            ];

            $validator = new Validator();
            $validation = $validator->validate($surveyData, $validationRules);
            if (!$validation) {
                return ['success' => false, 'message' => 'Validation failed', 'errors' => $validator->errors()];
            }

            $this->db->beginTransaction();

            // Create survey
            $stmt = $this->db->prepare("
                INSERT INTO support_satisfaction_surveys (
                    title, description, survey_type, rating_scale, questions,
                    trigger_conditions, target_audience, is_active, valid_days,
                    created_at, updated_at
                ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, NOW(), NOW())
                RETURNING id
            ");

            $stmt->execute([
                $surveyData['title'],
                $surveyData['description'] ?? null,
                $surveyData['survey_type'],
                $surveyData['rating_scale'],
                json_encode($surveyData['questions']),
                json_encode($surveyData['trigger_conditions'] ?? []),
                json_encode($surveyData['target_audience'] ?? []),
                $surveyData['is_active'] ?? true,
                $surveyData['valid_days'] ?? 7
            ]);

            $surveyId = $stmt->fetchColumn();

            $this->db->commit();

            // Log survey creation
            $this->logger && $this->logger->info('Satisfaction survey created', [
                'survey_id' => $surveyId,
                'title' => $surveyData['title'],
                'type' => $surveyData['survey_type']
            ]);

            return [
                'success' => true,
                'message' => 'Survey created successfully',
                'survey_id' => $surveyId
            ];

        } catch (\Exception $e) {
            $this->db->rollBack();
            $this->logger && $this->logger->error('Survey creation failed: ' . $e->getMessage());
            return ['success' => false, 'message' => 'Failed to create survey: ' . $e->getMessage()];
        }
    }

    /**
     * Trigger survey for a ticket
     *
     * @param int $ticketId Ticket ID
     * @param string $triggerType Trigger type
     * @param array $context Additional context
     * @return array Result of triggering
     */
    public function triggerSurvey($ticketId, $triggerType = self::TRIGGER_RESOLUTION, $context = [])
    {
        try {
            // Get ticket details
            $stmt = $this->db->prepare("
                SELECT st.*, u.email as user_email, u.name as user_name
                FROM support_tickets st
                JOIN users u ON st.user_id = u.id
                WHERE st.id = ?
            ");

            $stmt->execute([$ticketId]);
            $ticket = $stmt->fetch();

            if (!$ticket) {
                return ['success' => false, 'message' => 'Ticket not found'];
            }

            // Find applicable surveys
            $applicableSurveys = $this->findApplicableSurveys($ticket, $triggerType, $context);

            if (empty($applicableSurveys)) {
                return [
                    'success' => true,
                    'message' => 'No applicable surveys found',
                    'surveys_triggered' => 0
                ];
            }

            $this->db->beginTransaction();

            $surveysTriggered = 0;
            foreach ($applicableSurveys as $survey) {
                // Check if survey already triggered for this ticket
                $stmt = $this->db->prepare("
                    SELECT id FROM support_survey_responses
                    WHERE ticket_id = ? AND survey_id = ?
                ");

                $stmt->execute([$ticketId, $survey['id']]);
                if ($stmt->fetch()) {
                    continue; // Survey already triggered
                }

                // Create survey response record
                $stmt = $this->db->prepare("
                    INSERT INTO support_survey_responses (
                        ticket_id, survey_id, user_id, status, trigger_type,
                        context, expires_at, created_at
                    ) VALUES (?, ?, ?, ?, ?, ?, ?, NOW())
                ");

                $expiresAt = date('Y-m-d H:i:s', strtotime("+{$survey['valid_days']} days"));

                $stmt->execute([
                    $ticketId,
                    $survey['id'],
                    $ticket['user_id'],
                    self::RESPONSE_PENDING,
                    $triggerType,
                    json_encode($context),
                    $expiresAt
                ]);

                $surveysTriggered++;

                // Send survey invitation
                $this->sendSurveyInvitation($ticket, $survey, $context);
            }

            $this->db->commit();

            return [
                'success' => true,
                'message' => "Triggered {$surveysTriggered} survey(s)",
                'surveys_triggered' => $surveysTriggered
            ];

        } catch (\Exception $e) {
            $this->db->rollBack();
            $this->logger && $this->logger->error('Survey trigger failed: ' . $e->getMessage());
            return ['success' => false, 'message' => 'Failed to trigger survey'];
        }
    }

    /**
     * Submit survey response
     *
     * @param int $responseId Response ID
     * @param array $responseData Response data
     * @param int $userId User submitting response
     * @return array Result of submission
     */
    public function submitSurveyResponse($responseId, $responseData, $userId)
    {
        try {
            $this->db->beginTransaction();

            // Get response record
            $stmt = $this->db->prepare("
                SELECT * FROM support_survey_responses
                WHERE id = ? AND user_id = ?
            ");

            $stmt->execute([$responseId, $userId]);
            $response = $stmt->fetch();

            if (!$response) {
                return ['success' => false, 'message' => 'Survey response not found'];
            }

            if ($response['status'] !== self::RESPONSE_PENDING) {
                return ['success' => false, 'message' => 'Survey response already submitted'];
            }

            // Validate response data
            $validationResult = $this->validateSurveyResponse($response['survey_id'], $responseData);
            if (!$validationResult['valid']) {
                return ['success' => false, 'message' => 'Invalid response data', 'errors' => $validationResult['errors']];
            }

            // Update response
            $stmt = $this->db->prepare("
                UPDATE support_survey_responses
                SET
                    responses = ?,
                    status = ?,
                    submitted_at = NOW(),
                    updated_at = NOW()
                WHERE id = ?
            ");

            $stmt->execute([
                json_encode($responseData),
                self::RESPONSE_COMPLETED,
                $responseId
            ]);

            // Update ticket satisfaction rating if applicable
            if (isset($responseData['overall_rating'])) {
                $this->updateTicketSatisfactionRating($response['ticket_id'], $responseData['overall_rating']);
            }

            $this->db->commit();

            // Log survey completion
            $this->logger && $this->logger->info('Survey response submitted', [
                'response_id' => $responseId,
                'ticket_id' => $response['ticket_id'],
                'user_id' => $userId
            ]);

            return [
                'success' => true,
                'message' => 'Survey response submitted successfully'
            ];

        } catch (\Exception $e) {
            $this->db->rollBack();
            $this->logger && $this->logger->error('Survey submission failed: ' . $e->getMessage());
            return ['success' => false, 'message' => 'Failed to submit survey response'];
        }
    }

    /**
     * Get survey statistics
     *
     * @param int $surveyId Survey ID (optional)
     * @param string $dateFrom Start date
     * @param string $dateTo End date
     * @return array Survey statistics
     */
    public function getSurveyStatistics($surveyId = null, $dateFrom = null, $dateTo = null)
    {
        try {
            $whereConditions = ["ssr.submitted_at BETWEEN ? AND ?"];
            $params = [$dateFrom, $dateTo];

            if ($surveyId) {
                $whereConditions[] = "ssr.survey_id = ?";
                $params[] = $surveyId;
            }

            $whereClause = implode(" AND ", $whereConditions);

            // Get response statistics
            $stmt = $this->db->prepare("
                SELECT
                    COUNT(*) as total_responses,
                    AVG(CAST(JSON_EXTRACT(ssr.responses, '$.overall_rating') AS DECIMAL)) as avg_rating,
                    COUNT(CASE WHEN JSON_EXTRACT(ssr.responses, '$.would_recommend') = 'true' THEN 1 END) as promoters,
                    COUNT(CASE WHEN JSON_EXTRACT(ssr.responses, '$.would_recommend') = 'false' THEN 1 END) as detractors
                FROM support_survey_responses ssr
                WHERE {$whereClause} AND ssr.status = ?
            ");

            $params[] = self::RESPONSE_COMPLETED;
            $stmt->execute($params);
            $stats = $stmt->fetch();

            // Calculate NPS if applicable
            if ($stats['promoters'] !== null && $stats['detractors'] !== null) {
                $total = $stats['promoters'] + $stats['detractors'];
                if ($total > 0) {
                    $stats['nps'] = round((($stats['promoters'] - $stats['detractors']) / $total) * 100, 2);
                }
            }

            // Get response rate
            $stmt = $this->db->prepare("
                SELECT
                    COUNT(CASE WHEN status = ? THEN 1 END) as completed,
                    COUNT(*) as total_sent
                FROM support_survey_responses
                WHERE {$whereClause}
            ");

            $stmt->execute(array_slice($params, 0, -1)); // Remove the status parameter
            $responseRate = $stmt->fetch();

            if ($responseRate['total_sent'] > 0) {
                $stats['response_rate'] = round(($responseRate['completed'] / $responseRate['total_sent']) * 100, 2);
            }

            // Get category breakdown
            $stmt = $this->db->prepare("
                SELECT
                    sc.name as category_name,
                    COUNT(*) as responses,
                    AVG(CAST(JSON_EXTRACT(ssr.responses, '$.overall_rating') AS DECIMAL)) as avg_rating
                FROM support_survey_responses ssr
                JOIN support_tickets st ON ssr.ticket_id = st.id
                LEFT JOIN support_categories sc ON st.category_id = sc.id
                WHERE {$whereClause} AND ssr.status = ?
                GROUP BY sc.id, sc.name
                ORDER BY responses DESC
            ");

            $stmt->execute($params);
            $stats['category_breakdown'] = $stmt->fetchAll();

            return [
                'success' => true,
                'statistics' => $stats,
                'period' => ['from' => $dateFrom, 'to' => $dateTo]
            ];

        } catch (\Exception $e) {
            $this->logger && $this->logger->error('Survey statistics failed: ' . $e->getMessage());
            return ['success' => false, 'message' => 'Failed to get survey statistics'];
        }
    }

    /**
     * Get pending surveys for user
     *
     * @param int $userId User ID
     * @return array Pending surveys
     */
    public function getPendingSurveys($userId)
    {
        try {
            $stmt = $this->db->prepare("
                SELECT
                    ssr.id,
                    ssr.ticket_id,
                    ssr.survey_id,
                    ssr.expires_at,
                    sss.title,
                    sss.description,
                    sss.questions,
                    sss.rating_scale,
                    st.subject as ticket_subject
                FROM support_survey_responses ssr
                JOIN support_satisfaction_surveys sss ON ssr.survey_id = sss.id
                JOIN support_tickets st ON ssr.ticket_id = st.id
                WHERE ssr.user_id = ? AND ssr.status = ? AND ssr.expires_at > NOW()
                ORDER BY ssr.created_at DESC
            ");

            $stmt->execute([$userId, self::RESPONSE_PENDING]);
            $surveys = $stmt->fetchAll();

            // Decode JSON fields
            foreach ($surveys as &$survey) {
                $survey['questions'] = json_decode($survey['questions'], true);
            }

            return [
                'success' => true,
                'surveys' => $surveys,
                'total_pending' => count($surveys)
            ];

        } catch (\Exception $e) {
            $this->logger && $this->logger->error('Get pending surveys failed: ' . $e->getMessage());
            return ['success' => false, 'message' => 'Failed to get pending surveys'];
        }
    }

    /**
     * Process expired surveys
     *
     * @return array Processing results
     */
    public function processExpiredSurveys()
    {
        try {
            $this->db->beginTransaction();

            // Mark expired surveys
            $stmt = $this->db->prepare("
                UPDATE support_survey_responses
                SET status = ?, updated_at = NOW()
                WHERE status = ? AND expires_at < NOW()
            ");

            $stmt->execute([self::RESPONSE_EXPIRED, self::RESPONSE_PENDING]);

            $expiredCount = $stmt->rowCount();

            $this->db->commit();

            // Log expired surveys processing
            $this->logger && $this->logger->info('Expired surveys processed', [
                'expired_count' => $expiredCount
            ]);

            return [
                'success' => true,
                'message' => "Processed {$expiredCount} expired surveys",
                'expired_count' => $expiredCount
            ];

        } catch (\Exception $e) {
            $this->db->rollBack();
            $this->logger && $this->logger->error('Process expired surveys failed: ' . $e->getMessage());
            return ['success' => false, 'message' => 'Failed to process expired surveys'];
        }
    }

    /**
     * Get survey feedback analysis
     *
     * @param int $surveyId Survey ID
     * @param string $dateFrom Start date
     * @param string $dateTo End date
     * @return array Feedback analysis
     */
    public function getSurveyFeedbackAnalysis($surveyId, $dateFrom, $dateTo)
    {
        try {
            // Get all responses for the survey
            $stmt = $this->db->prepare("
                SELECT responses FROM support_survey_responses
                WHERE survey_id = ? AND submitted_at BETWEEN ? AND ?
                    AND status = ?
            ");

            $stmt->execute([$surveyId, $dateFrom, $dateTo, self::RESPONSE_COMPLETED]);
            $responses = $stmt->fetchAll();

            $analysis = [
                'total_responses' => count($responses),
                'rating_distribution' => [],
                'common_feedback' => [],
                'sentiment_analysis' => [],
                'trends' => []
            ];

            $ratings = [];
            $feedbackTexts = [];

            foreach ($responses as $response) {
                $responseData = json_decode($response['responses'], true);

                // Collect ratings
                if (isset($responseData['overall_rating'])) {
                    $rating = (int)$responseData['overall_rating'];
                    $ratings[] = $rating;

                    if (!isset($analysis['rating_distribution'][$rating])) {
                        $analysis['rating_distribution'][$rating] = 0;
                    }
                    $analysis['rating_distribution'][$rating]++;
                }

                // Collect feedback text
                if (isset($responseData['feedback_text'])) {
                    $feedbackTexts[] = $responseData['feedback_text'];
                }
            }

            // Calculate rating statistics
            if (!empty($ratings)) {
                $analysis['rating_stats'] = [
                    'average' => round(array_sum($ratings) / count($ratings), 2),
                    'median' => $this->calculateMedian($ratings),
                    'mode' => $this->calculateMode($ratings),
                    'min' => min($ratings),
                    'max' => max($ratings)
                ];
            }

            // Basic text analysis (can be enhanced with NLP)
            if (!empty($feedbackTexts)) {
                $analysis['feedback_analysis'] = $this->analyzeFeedbackText($feedbackTexts);
            }

            return [
                'success' => true,
                'analysis' => $analysis,
                'period' => ['from' => $dateFrom, 'to' => $dateTo]
            ];

        } catch (\Exception $e) {
            $this->logger && $this->logger->error('Feedback analysis failed: ' . $e->getMessage());
            return ['success' => false, 'message' => 'Failed to analyze feedback'];
        }
    }

    // Private helper methods

    private function findApplicableSurveys($ticket, $triggerType, $context)
    {
        $stmt = $this->db->prepare("
            SELECT * FROM support_satisfaction_surveys
            WHERE is_active = true AND survey_type IN (?, 'custom')
            ORDER BY created_at DESC
        ");

        $stmt->execute([$triggerType]);
        $surveys = $stmt->fetchAll();

        $applicableSurveys = [];

        foreach ($surveys as $survey) {
            $triggerConditions = json_decode($survey['trigger_conditions'], true);
            $targetAudience = json_decode($survey['target_audience'], true);

            if ($this->isSurveyApplicable($ticket, $triggerType, $triggerConditions, $targetAudience, $context)) {
                $applicableSurveys[] = $survey;
            }
        }

        return $applicableSurveys;
    }

    private function isSurveyApplicable($ticket, $triggerType, $triggerConditions, $targetAudience, $context)
    {
        // Check trigger conditions
        if (!empty($triggerConditions)) {
            $triggerMatch = false;
            foreach ($triggerConditions as $condition) {
                if ($this->evaluateTriggerCondition($ticket, $triggerType, $condition, $context)) {
                    $triggerMatch = true;
                    break;
                }
            }

            if (!$triggerMatch) {
                return false;
            }
        }

        // Check target audience
        if (!empty($targetAudience)) {
            return $this->isInTargetAudience($ticket, $targetAudience);
        }

        return true;
    }

    private function evaluateTriggerCondition($ticket, $triggerType, $condition, $context)
    {
        switch ($condition['type']) {
            case 'ticket_status':
                return $ticket['status'] === $condition['value'];
            case 'ticket_priority':
                return $ticket['priority'] === $condition['value'];
            case 'ticket_category':
                return $ticket['category_id'] == $condition['value'];
            case 'resolution_time':
                return $this->checkResolutionTime($ticket, $condition);
            case 'agent_id':
                return $ticket['assigned_agent_id'] == $condition['value'];
            default:
                return true;
        }
    }

    private function isInTargetAudience($ticket, $targetAudience)
    {
        // Check user-based targeting
        if (isset($targetAudience['user_ids']) && !empty($targetAudience['user_ids'])) {
            if (!in_array($ticket['user_id'], $targetAudience['user_ids'])) {
                return false;
            }
        }

        // Check role-based targeting
        if (isset($targetAudience['user_roles']) && !empty($targetAudience['user_roles'])) {
            $userRoles = $this->getUserRoles($ticket['user_id']);
            if (empty(array_intersect($userRoles, $targetAudience['user_roles']))) {
                return false;
            }
        }

        return true;
    }

    private function sendSurveyInvitation($ticket, $survey, $context)
    {
        $link = rtrim(APP_URL, '/') . '/support/surveys/' . urlencode($survey['id']) . '?ticket=' . urlencode($ticket['id']);
        $body = "Thanks for contacting TPT Transport support. We would value your feedback on how your ticket was handled.

"
              . "Take the short survey: $link
";

        $sent = (new \TPT\Core\Mailer())->send($ticket['user_email'], 'How did we do? Support satisfaction survey', $body);

        $this->logger && $this->logger->info('Survey invitation ' . ($sent ? 'sent' : 'not delivered'), [
            'ticket_id' => $ticket['id'],
            'survey_id' => $survey['id']
        ]);
    }

    private function validateSurveyResponse($surveyId, $responseData)
    {
        // Get survey questions
        $stmt = $this->db->prepare("SELECT questions, rating_scale FROM support_satisfaction_surveys WHERE id = ?");
        $stmt->execute([$surveyId]);
        $survey = $stmt->fetch();

        if (!$survey) {
            return ['valid' => false, 'errors' => ['Survey not found']];
        }

        $questions = json_decode($survey['questions'], true);
        $errors = [];

        foreach ($questions as $question) {
            $fieldName = 'question_' . $question['id'];

            if ($question['required'] && (!isset($responseData[$fieldName]) || empty($responseData[$fieldName]))) {
                $errors[] = "Question '{$question['text']}' is required";
            }

            // Validate rating scale
            if ($question['type'] === 'rating' && isset($responseData[$fieldName])) {
                $rating = (int)$responseData[$fieldName];
                $validRange = $this->getRatingScaleRange($survey['rating_scale']);

                if ($rating < $validRange['min'] || $rating > $validRange['max']) {
                    $errors[] = "Rating for '{$question['text']}' must be between {$validRange['min']} and {$validRange['max']}";
                }
            }
        }

        return [
            'valid' => empty($errors),
            'errors' => $errors
        ];
    }

    private function getRatingScaleRange($scale)
    {
        switch ($scale) {
            case self::SCALE_1_TO_5:
                return ['min' => 1, 'max' => 5];
            case self::SCALE_1_TO_10:
                return ['min' => 1, 'max' => 10];
            case self::SCALE_NPS:
                return ['min' => 0, 'max' => 10];
            case self::SCALE_CSAT:
                return ['min' => 1, 'max' => 5];
            default:
                return ['min' => 1, 'max' => 5];
        }
    }

    private function updateTicketSatisfactionRating($ticketId, $rating)
    {
        $stmt = $this->db->prepare("
            UPDATE support_tickets
            SET satisfaction_rating = ?, satisfaction_rated_at = NOW()
            WHERE id = ?
        ");

        $stmt->execute([$rating, $ticketId]);
    }

    private function getUserRoles($userId)
    {
        $stmt = $this->db->prepare("
            SELECT r.name
            FROM user_roles ur
            JOIN roles r ON ur.role_id = r.id
            WHERE ur.user_id = ?
        ");

        $stmt->execute([$userId]);
        return array_column($stmt->fetchAll(), 'name');
    }

    private function checkResolutionTime($ticket, $condition)
    {
        if (!$ticket['resolved_at'] || !$ticket['created_at']) {
            return false;
        }

        $resolutionTime = strtotime($ticket['resolved_at']) - strtotime($ticket['created_at']);
        $conditionTime = $this->parseTimeCondition($condition['value']);

        switch ($condition['operator']) {
            case 'less_than':
                return $resolutionTime < $conditionTime;
            case 'greater_than':
                return $resolutionTime > $conditionTime;
            case 'equals':
                return abs($resolutionTime - $conditionTime) < 3600; // Within 1 hour
            default:
                return false;
        }
    }

    private function parseTimeCondition($timeString)
    {
        // Parse time strings like "2 hours", "30 minutes", "1 day"
        if (preg_match('/(\d+)\s*(hour|minute|day|week)s?/', $timeString, $matches)) {
            $value = (int)$matches[1];
            $unit = $matches[2];

            switch ($unit) {
                case 'minute':
                    return $value * 60;
                case 'hour':
                    return $value * 3600;
                case 'day':
                    return $value * 86400;
                case 'week':
                    return $value * 604800;
                default:
                    return $value * 3600; // Default to hours
            }
        }

        return 3600; // Default to 1 hour
    }

    private function calculateMedian($numbers)
    {
        sort($numbers);
        $count = count($numbers);
        $middle = floor($count / 2);

        if ($count % 2 == 0) {
            return ($numbers[$middle - 1] + $numbers[$middle]) / 2;
        } else {
            return $numbers[$middle];
        }
    }

    private function calculateMode($numbers)
    {
        $values = array_count_values($numbers);
        arsort($values);
        return array_key_first($values);
    }

    private function analyzeFeedbackText($feedbackTexts)
    {
        // Basic text analysis - can be enhanced with NLP libraries
        $analysis = [
            'total_feedback' => count($feedbackTexts),
            'average_length' => 0,
            'common_words' => [],
            'sentiment_indicators' => []
        ];

        $totalLength = 0;
        $wordCount = [];

        foreach ($feedbackTexts as $text) {
            $totalLength += strlen($text);
            $words = str_word_count(strtolower($text), 1);

            foreach ($words as $word) {
                if (strlen($word) > 3) { // Skip short words
                    if (!isset($wordCount[$word])) {
                        $wordCount[$word] = 0;
                    }
                    $wordCount[$word]++;
                }
            }
        }

        $analysis['average_length'] = round($totalLength / count($feedbackTexts), 2);

        // Get top 10 most common words
        arsort($wordCount);
        $analysis['common_words'] = array_slice($wordCount, 0, 10, true);

        return $analysis;
    }

    /**
     * Get supported survey types
     */
    public function getSupportedSurveyTypes()
    {
        return [
            self::SURVEY_TYPE_POST_RESOLUTION => 'Post Resolution',
            self::SURVEY_TYPE_PERIODIC => 'Periodic',
            self::SURVEY_TYPE_TRIGGERED => 'Triggered',
            self::SURVEY_TYPE_CUSTOM => 'Custom'
        ];
    }

    /**
     * Get supported rating scales
     */
    public function getSupportedRatingScales()
    {
        return [
            self::SCALE_1_TO_5 => '1 to 5 Scale',
            self::SCALE_1_TO_10 => '1 to 10 Scale',
            self::SCALE_NPS => 'Net Promoter Score (0-10)',
            self::SCALE_CSAT => 'Customer Satisfaction (1-5)',
            self::SCALE_CUSTOM => 'Custom Scale'
        ];
    }

    /**
     * Get supported trigger types
     */
    public function getSupportedTriggerTypes()
    {
        return [
            self::TRIGGER_RESOLUTION => 'Ticket Resolution',
            self::TRIGGER_TIME_BASED => 'Time Based',
            self::TRIGGER_MANUAL => 'Manual',
            self::TRIGGER_SLA_BREACH => 'SLA Breach',
            self::TRIGGER_ESCALATION => 'Escalation'
        ];
    }
}
