<?php

namespace TPT\Core;

/**
 * Support Agent Training and Onboarding Manager
 * Handles training materials, onboarding processes, and agent skill development
 */
class SupportAgentTrainingManager
{
    private $db;
    private $logger;

    // Training types
    const TRAINING_TYPE_ONBOARDING = 'onboarding';
    const TRAINING_TYPE_PRODUCT_KNOWLEDGE = 'product_knowledge';
    const TRAINING_TYPE_PROCEDURE = 'procedure';
    const TRAINING_TYPE_COMPLIANCE = 'compliance';
    const TRAINING_TYPE_SKILL_DEVELOPMENT = 'skill_development';
    const TRAINING_TYPE_CERTIFICATION = 'certification';

    // Training status
    const STATUS_NOT_STARTED = 'not_started';
    const STATUS_IN_PROGRESS = 'in_progress';
    const STATUS_COMPLETED = 'completed';
    const STATUS_FAILED = 'failed';
    const STATUS_EXPIRED = 'expired';

    // Content types
    const CONTENT_TYPE_VIDEO = 'video';
    const CONTENT_TYPE_DOCUMENT = 'document';
    const CONTENT_TYPE_QUIZ = 'quiz';
    const CONTENT_TYPE_INTERACTIVE = 'interactive';
    const CONTENT_TYPE_WEBINAR = 'webinar';
    const CONTENT_TYPE_ASSIGNMENT = 'assignment';

    // Assessment types
    const ASSESSMENT_TYPE_QUIZ = 'quiz';
    const ASSESSMENT_TYPE_ASSIGNMENT = 'assignment';
    const ASSESSMENT_TYPE_PRACTICAL = 'practical';
    const ASSESSMENT_TYPE_PEER_REVIEW = 'peer_review';

    public function __construct($db, $logger = null)
    {
        $this->db = $db;
        $this->logger = $logger;
    }

    /**
     * Create a training module
     *
     * @param array $moduleData Training module data
     * @return array Result of creation
     */
    public function createTrainingModule($moduleData)
    {
        try {
            // Validate module data
            $validationRules = [
                'title' => 'required|string|max:200',
                'description' => 'string|max:1000',
                'training_type' => 'required|in:onboarding,product_knowledge,procedure,compliance,skill_development,certification',
                'difficulty_level' => 'required|in:beginner,intermediate,advanced,expert',
                'estimated_duration' => 'numeric|min:1|max:480', // Max 8 hours
                'is_mandatory' => 'boolean',
                'prerequisites' => 'array',
                'learning_objectives' => 'array',
                'target_audience' => 'array',
                'is_active' => 'boolean'
            ];

            $validator = new Validator();
            $validation = $validator->validate($moduleData, $validationRules);
            if (!$validation) {
                return ['success' => false, 'message' => 'Validation failed', 'errors' => $validator->errors()];
            }

            $this->db->beginTransaction();

            // Create training module
            $stmt = $this->db->prepare("
                INSERT INTO support_training_modules (
                    title, description, training_type, difficulty_level,
                    estimated_duration, is_mandatory, prerequisites,
                    learning_objectives, target_audience, is_active,
                    created_at, updated_at
                ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW(), NOW())
                RETURNING id
            ");

            $stmt->execute([
                $moduleData['title'],
                $moduleData['description'] ?? null,
                $moduleData['training_type'],
                $moduleData['difficulty_level'],
                $moduleData['estimated_duration'],
                $moduleData['is_mandatory'] ?? false,
                json_encode($moduleData['prerequisites'] ?? []),
                json_encode($moduleData['learning_objectives'] ?? []),
                json_encode($moduleData['target_audience'] ?? []),
                $moduleData['is_active'] ?? true
            ]);

            $moduleId = $stmt->fetchColumn();

            $this->db->commit();

            // Log module creation
            $this->logger && $this->logger->info('Training module created', [
                'module_id' => $moduleId,
                'title' => $moduleData['title'],
                'type' => $moduleData['training_type']
            ]);

            return [
                'success' => true,
                'message' => 'Training module created successfully',
                'module_id' => $moduleId
            ];

        } catch (\Exception $e) {
            $this->db->rollBack();
            $this->logger && $this->logger->error('Training module creation failed: ' . $e->getMessage());
            return ['success' => false, 'message' => 'Failed to create training module'];
        }
    }

    /**
     * Add content to a training module
     *
     * @param int $moduleId Training module ID
     * @param array $contentData Content data
     * @return array Result of addition
     */
    public function addModuleContent($moduleId, $contentData)
    {
        try {
            // Validate content data
            $validationRules = [
                'title' => 'required|string|max:200',
                'content_type' => 'required|in:video,document,quiz,interactive,webinar,assignment',
                'content_url' => 'url',
                'content_data' => 'array',
                'duration_minutes' => 'numeric|min:1|max:480',
                'order_index' => 'numeric|min:0',
                'is_required' => 'boolean'
            ];

            $validator = new Validator();
            $validation = $validator->validate($contentData, $validationRules);
            if (!$validation) {
                return ['success' => false, 'message' => 'Validation failed', 'errors' => $validator->errors()];
            }

            $this->db->beginTransaction();

            // Add content to module
            $stmt = $this->db->prepare("
                INSERT INTO support_training_content (
                    module_id, title, content_type, content_url,
                    content_data, duration_minutes, order_index,
                    is_required, created_at
                ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, NOW())
                RETURNING id
            ");

            $stmt->execute([
                $moduleId,
                $contentData['title'],
                $contentData['content_type'],
                $contentData['content_url'] ?? null,
                json_encode($contentData['content_data'] ?? []),
                $contentData['duration_minutes'] ?? null,
                $contentData['order_index'] ?? 0,
                $contentData['is_required'] ?? true
            ]);

            $contentId = $stmt->fetchColumn();

            $this->db->commit();

            return [
                'success' => true,
                'message' => 'Content added to training module successfully',
                'content_id' => $contentId
            ];

        } catch (\Exception $e) {
            $this->db->rollBack();
            $this->logger && $this->logger->error('Add module content failed: ' . $e->getMessage());
            return ['success' => false, 'message' => 'Failed to add content to training module'];
        }
    }

    /**
     * Assign training module to agent
     *
     * @param int $moduleId Training module ID
     * @param int $agentId Agent ID
     * @param array $assignmentData Assignment data
     * @return array Result of assignment
     */
    public function assignModuleToAgent($moduleId, $agentId, $assignmentData = [])
    {
        try {
            // Check if assignment already exists
            $stmt = $this->db->prepare("
                SELECT id FROM support_agent_training_assignments
                WHERE module_id = ? AND agent_id = ? AND status IN (?, ?, ?)
            ");

            $stmt->execute([$moduleId, $agentId, self::STATUS_NOT_STARTED, self::STATUS_IN_PROGRESS, self::STATUS_COMPLETED]);
            if ($stmt->fetch()) {
                return ['success' => false, 'message' => 'Training module already assigned to this agent'];
            }

            $this->db->beginTransaction();

            // Calculate due date
            $dueDate = isset($assignmentData['due_days']) ?
                date('Y-m-d H:i:s', strtotime("+{$assignmentData['due_days']} days")) : null;

            // Create assignment
            $stmt = $this->db->prepare("
                INSERT INTO support_agent_training_assignments (
                    module_id, agent_id, assigned_by, due_date,
                    priority, notes, status, created_at
                ) VALUES (?, ?, ?, ?, ?, ?, ?, NOW())
                RETURNING id
            ");

            $stmt->execute([
                $moduleId,
                $agentId,
                $assignmentData['assigned_by'] ?? null,
                $dueDate,
                $assignmentData['priority'] ?? 'normal',
                $assignmentData['notes'] ?? null,
                self::STATUS_NOT_STARTED
            ]);

            $assignmentId = $stmt->fetchColumn();

            // Create progress tracking for each content item
            $stmt = $this->db->prepare("
                SELECT id FROM support_training_content
                WHERE module_id = ? ORDER BY order_index
            ");

            $stmt->execute([$moduleId]);
            $contentItems = $stmt->fetchAll();

            foreach ($contentItems as $content) {
                $stmt = $this->db->prepare("
                    INSERT INTO support_agent_training_progress (
                        assignment_id, content_id, status, created_at
                    ) VALUES (?, ?, ?, NOW())
                ");

                $stmt->execute([$assignmentId, $content['id'], self::STATUS_NOT_STARTED]);
            }

            $this->db->commit();

            // Log assignment
            $this->logger && $this->logger->info('Training module assigned to agent', [
                'assignment_id' => $assignmentId,
                'module_id' => $moduleId,
                'agent_id' => $agentId
            ]);

            return [
                'success' => true,
                'message' => 'Training module assigned successfully',
                'assignment_id' => $assignmentId
            ];

        } catch (\Exception $e) {
            $this->db->rollBack();
            $this->logger && $this->logger->error('Assign module to agent failed: ' . $e->getMessage());
            return ['success' => false, 'message' => 'Failed to assign training module'];
        }
    }

    /**
     * Update training progress
     *
     * @param int $assignmentId Assignment ID
     * @param int $contentId Content ID
     * @param string $status New status
     * @param array $progressData Additional progress data
     * @return array Result of update
     */
    public function updateTrainingProgress($assignmentId, $contentId, $status, $progressData = [])
    {
        try {
            $this->db->beginTransaction();

            // Update progress
            $stmt = $this->db->prepare("
                UPDATE support_agent_training_progress
                SET status = ?, progress_data = ?, completed_at = ?,
                    time_spent_minutes = ?, updated_at = NOW()
                WHERE assignment_id = ? AND content_id = ?
            ");

            $completedAt = in_array($status, [self::STATUS_COMPLETED, self::STATUS_FAILED]) ? 'NOW()' : null;

            $stmt->execute([
                $status,
                json_encode($progressData),
                $completedAt,
                $progressData['time_spent_minutes'] ?? null,
                $assignmentId,
                $contentId
            ]);

            // Check if all required content is completed
            $this->checkAssignmentCompletion($assignmentId);

            $this->db->commit();

            return [
                'success' => true,
                'message' => 'Training progress updated successfully'
            ];

        } catch (\Exception $e) {
            $this->db->rollBack();
            $this->logger && $this->logger->error('Update training progress failed: ' . $e->getMessage());
            return ['success' => false, 'message' => 'Failed to update training progress'];
        }
    }

    /**
     * Get agent's training dashboard
     *
     * @param int $agentId Agent ID
     * @return array Training dashboard data
     */
    public function getAgentTrainingDashboard($agentId)
    {
        try {
            $dashboard = [
                'assigned_modules' => [],
                'completed_modules' => [],
                'overdue_modules' => [],
                'upcoming_deadlines' => [],
                'progress_summary' => [],
                'certifications' => []
            ];

            // Get assigned modules
            $stmt = $this->db->prepare("
                SELECT
                    ata.id as assignment_id,
                    stm.title,
                    stm.training_type,
                    stm.difficulty_level,
                    stm.estimated_duration,
                    ata.status,
                    ata.due_date,
                    ata.assigned_at,
                    ata.priority,
                    COUNT(atp.id) as total_content,
                    COUNT(CASE WHEN atp.status = ? THEN 1 END) as completed_content
                FROM support_agent_training_assignments ata
                JOIN support_training_modules stm ON ata.module_id = stm.id
                LEFT JOIN support_agent_training_progress atp ON ata.id = atp.assignment_id
                WHERE ata.agent_id = ? AND ata.status IN (?, ?)
                GROUP BY ata.id, stm.id
                ORDER BY ata.due_date ASC, ata.priority DESC
            ");

            $stmt->execute([$agentId, self::STATUS_COMPLETED, self::STATUS_NOT_STARTED, self::STATUS_IN_PROGRESS]);
            $assignments = $stmt->fetchAll();

            foreach ($assignments as $assignment) {
                $assignment['progress_percentage'] = $assignment['total_content'] > 0 ?
                    round(($assignment['completed_content'] / $assignment['total_content']) * 100, 2) : 0;

                if ($assignment['status'] === self::STATUS_COMPLETED) {
                    $dashboard['completed_modules'][] = $assignment;
                } elseif ($assignment['due_date'] && strtotime($assignment['due_date']) < time()) {
                    $dashboard['overdue_modules'][] = $assignment;
                } elseif ($assignment['due_date'] && strtotime($assignment['due_date']) < strtotime('+7 days')) {
                    $dashboard['upcoming_deadlines'][] = $assignment;
                } else {
                    $dashboard['assigned_modules'][] = $assignment;
                }
            }

            // Get progress summary
            $dashboard['progress_summary'] = $this->getAgentProgressSummary($agentId);

            // Get certifications
            $dashboard['certifications'] = $this->getAgentCertifications($agentId);

            return [
                'success' => true,
                'dashboard' => $dashboard
            ];

        } catch (\Exception $e) {
            $this->logger && $this->logger->error('Get agent training dashboard failed: ' . $e->getMessage());
            return ['success' => false, 'message' => 'Failed to get training dashboard'];
        }
    }

    /**
     * Create assessment for training module
     *
     * @param int $moduleId Training module ID
     * @param array $assessmentData Assessment data
     * @return array Result of creation
     */
    public function createModuleAssessment($moduleId, $assessmentData)
    {
        try {
            // Validate assessment data
            $validationRules = [
                'title' => 'required|string|max:200',
                'assessment_type' => 'required|in:quiz,assignment,practical,peer_review',
                'passing_score' => 'numeric|min:0|max:100',
                'time_limit_minutes' => 'numeric|min:1|max:480',
                'max_attempts' => 'numeric|min:1|max:10',
                'questions' => 'array',
                'is_active' => 'boolean'
            ];

            $validator = new Validator();
            $validation = $validator->validate($assessmentData, $validationRules);
            if (!$validation) {
                return ['success' => false, 'message' => 'Validation failed', 'errors' => $validator->errors()];
            }

            $this->db->beginTransaction();

            // Create assessment
            $stmt = $this->db->prepare("
                INSERT INTO support_training_assessments (
                    module_id, title, assessment_type, passing_score,
                    time_limit_minutes, max_attempts, questions,
                    is_active, created_at
                ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, NOW())
                RETURNING id
            ");

            $stmt->execute([
                $moduleId,
                $assessmentData['title'],
                $assessmentData['assessment_type'],
                $assessmentData['passing_score'] ?? 70,
                $assessmentData['time_limit_minutes'] ?? null,
                $assessmentData['max_attempts'] ?? 3,
                json_encode($assessmentData['questions'] ?? []),
                $assessmentData['is_active'] ?? true
            ]);

            $assessmentId = $stmt->fetchColumn();

            $this->db->commit();

            return [
                'success' => true,
                'message' => 'Assessment created successfully',
                'assessment_id' => $assessmentId
            ];

        } catch (\Exception $e) {
            $this->db->rollBack();
            $this->logger && $this->logger->error('Create module assessment failed: ' . $e->getMessage());
            return ['success' => false, 'message' => 'Failed to create assessment'];
        }
    }

    /**
     * Submit assessment attempt
     *
     * @param int $assessmentId Assessment ID
     * @param int $agentId Agent ID
     * @param array $answers Answers data
     * @return array Result of submission
     */
    public function submitAssessmentAttempt($assessmentId, $agentId, $answers)
    {
        try {
            $this->db->beginTransaction();

            // Get assessment details
            $stmt = $this->db->prepare("
                SELECT * FROM support_training_assessments WHERE id = ?
            ");

            $stmt->execute([$assessmentId]);
            $assessment = $stmt->fetch();

            if (!$assessment) {
                return ['success' => false, 'message' => 'Assessment not found'];
            }

            // Check attempt limit
            $stmt = $this->db->prepare("
                SELECT COUNT(*) as attempt_count
                FROM support_agent_assessment_attempts
                WHERE assessment_id = ? AND agent_id = ?
            ");

            $stmt->execute([$assessmentId, $agentId]);
            $attemptCount = $stmt->fetch()['attempt_count'];

            if ($attemptCount >= $assessment['max_attempts']) {
                return ['success' => false, 'message' => 'Maximum attempts exceeded'];
            }

            // Calculate score
            $score = $this->calculateAssessmentScore($assessment, $answers);
            $passed = $score >= $assessment['passing_score'];

            // Record attempt
            $stmt = $this->db->prepare("
                INSERT INTO support_agent_assessment_attempts (
                    assessment_id, agent_id, attempt_number, answers,
                    score, passed, submitted_at, created_at
                ) VALUES (?, ?, ?, ?, ?, ?, NOW(), NOW())
            ");

            $stmt->execute([
                $assessmentId,
                $agentId,
                $attemptCount + 1,
                json_encode($answers),
                $score,
                $passed,
                date('Y-m-d H:i:s')
            ]);

            // Update agent certification if passed
            if ($passed) {
                $this->updateAgentCertification($assessmentId, $agentId);
            }

            $this->db->commit();

            return [
                'success' => true,
                'message' => 'Assessment submitted successfully',
                'score' => $score,
                'passed' => $passed,
                'attempt_number' => $attemptCount + 1
            ];

        } catch (\Exception $e) {
            $this->db->rollBack();
            $this->logger && $this->logger->error('Submit assessment attempt failed: ' . $e->getMessage());
            return ['success' => false, 'message' => 'Failed to submit assessment'];
        }
    }

    /**
     * Get training analytics
     *
     * @param string $dateFrom Start date
     * @param string $dateTo End date
     * @param array $filters Additional filters
     * @return array Training analytics
     */
    public function getTrainingAnalytics($dateFrom, $dateTo, $filters = [])
    {
        try {
            $whereConditions = ["ata.created_at BETWEEN ? AND ?"];
            $params = [$dateFrom, $dateTo];

            // Add filters
            if (!empty($filters['training_type'])) {
                $whereConditions[] = "stm.training_type = ?";
                $params[] = $filters['training_type'];
            }

            if (!empty($filters['agent_id'])) {
                $whereConditions[] = "ata.agent_id = ?";
                $params[] = $filters['agent_id'];
            }

            $whereClause = implode(" AND ", $whereConditions);

            // Get training completion statistics
            $stmt = $this->db->prepare("
                SELECT
                    COUNT(*) as total_assignments,
                    COUNT(CASE WHEN ata.status = ? THEN 1 END) as completed_assignments,
                    COUNT(CASE WHEN ata.due_date < NOW() AND ata.status != ? THEN 1 END) as overdue_assignments,
                    AVG(CASE WHEN ata.status = ? THEN ata.completion_time_minutes END) as avg_completion_time,
                    COUNT(DISTINCT ata.agent_id) as active_agents
                FROM support_agent_training_assignments ata
                JOIN support_training_modules stm ON ata.module_id = stm.id
                WHERE {$whereClause}
            ");

            $paramsExtended = array_merge($params, [
                self::STATUS_COMPLETED,
                self::STATUS_COMPLETED,
                self::STATUS_COMPLETED
            ]);

            $stmt->execute($paramsExtended);
            $stats = $stmt->fetch();

            // Calculate completion rate
            $completionRate = $stats['total_assignments'] > 0 ?
                round(($stats['completed_assignments'] / $stats['total_assignments']) * 100, 2) : 0;

            // Get module effectiveness
            $stmt = $this->db->prepare("
                SELECT
                    stm.title,
                    stm.training_type,
                    COUNT(*) as total_assigned,
                    COUNT(CASE WHEN ata.status = ? THEN 1 END) as completed,
                    AVG(CASE WHEN ata.status = ? THEN ata.completion_time_minutes END) as avg_time
                FROM support_training_modules stm
                LEFT JOIN support_agent_training_assignments ata ON stm.id = ata.module_id
                    AND ata.created_at BETWEEN ? AND ?
                GROUP BY stm.id, stm.title, stm.training_type
                ORDER BY completed DESC
                LIMIT 10
            ");

            $stmt->execute(array_merge([self::STATUS_COMPLETED, self::STATUS_COMPLETED], [$dateFrom, $dateTo]));
            $moduleEffectiveness = $stmt->fetchAll();

            return [
                'success' => true,
                'analytics' => [
                    'summary' => [
                        'total_assignments' => (int)$stats['total_assignments'],
                        'completed_assignments' => (int)$stats['completed_assignments'],
                        'completion_rate' => $completionRate,
                        'overdue_assignments' => (int)$stats['overdue_assignments'],
                        'average_completion_time' => round($stats['avg_completion_time'], 2),
                        'active_agents' => (int)$stats['active_agents']
                    ],
                    'module_effectiveness' => $moduleEffectiveness
                ],
                'period' => ['from' => $dateFrom, 'to' => $dateTo]
            ];

        } catch (\Exception $e) {
            $this->logger && $this->logger->error('Training analytics failed: ' . $e->getMessage());
            return ['success' => false, 'message' => 'Failed to get training analytics'];
        }
    }

    /**
     * Create onboarding path for new agent
     *
     * @param array $pathData Onboarding path data
     * @return array Result of creation
     */
    public function createOnboardingPath($pathData)
    {
        try {
            // Validate path data
            $validationRules = [
                'name' => 'required|string|max:200',
                'description' => 'string|max:500',
                'modules' => 'required|array',
                'estimated_duration_days' => 'numeric|min:1|max:90',
                'is_active' => 'boolean'
            ];

            $validator = new Validator();
            $validation = $validator->validate($pathData, $validationRules);
            if (!$validation) {
                return ['success' => false, 'message' => 'Validation failed', 'errors' => $validator->errors()];
            }

            $this->db->beginTransaction();

            // Create onboarding path
            $stmt = $this->db->prepare("
                INSERT INTO support_onboarding_paths (
                    name, description, modules, estimated_duration_days,
                    is_active, created_at, updated_at
                ) VALUES (?, ?, ?, ?, ?, NOW(), NOW())
                RETURNING id
            ");

            $stmt->execute([
                $pathData['name'],
                $pathData['description'] ?? null,
                json_encode($pathData['modules']),
                $pathData['estimated_duration_days'],
                $pathData['is_active'] ?? true
            ]);

            $pathId = $stmt->fetchColumn();

            $this->db->commit();

            return [
                'success' => true,
                'message' => 'Onboarding path created successfully',
                'path_id' => $pathId
            ];

        } catch (\Exception $e) {
            $this->db->rollBack();
            $this->logger && $this->logger->error('Create onboarding path failed: ' . $e->getMessage());
            return ['success' => false, 'message' => 'Failed to create onboarding path'];
        }
    }

    /**
     * Assign onboarding path to new agent
     *
     * @param int $pathId Onboarding path ID
     * @param int $agentId Agent ID
     * @return array Result of assignment
     */
    public function assignOnboardingPath($pathId, $agentId)
    {
        try {
            // Get onboarding path details
            $stmt = $this->db->prepare("
                SELECT * FROM support_onboarding_paths WHERE id = ?
            ");

            $stmt->execute([$pathId]);
            $path = $stmt->fetch();

            if (!$path) {
                return ['success' => false, 'message' => 'Onboarding path not found'];
            }

            $this->db->beginTransaction();

            // Create onboarding assignment
            $stmt = $this->db->prepare("
                INSERT INTO support_agent_onboarding (
                    agent_id, path_id, status, progress_data,
                    started_at, created_at
                ) VALUES (?, ?, ?, ?, NOW(), NOW())
                RETURNING id
            ");

            $stmt->execute([
                $agentId,
                $pathId,
                self::STATUS_IN_PROGRESS,
                json_encode(['current_module' => 0, 'completed_modules' => []])
            ]);

            $assignmentId = $stmt->fetchColumn();

            // Assign all modules in the path
            $modules = json_decode($path['modules'], true);
            foreach ($modules as $index => $moduleId) {
                $this->assignModuleToAgent($moduleId, $agentId, [
                    'assigned_by' => null, // System assignment
                    'priority' => 'high',
                    'notes' => "Part of onboarding path: {$path['name']}"
                ]);
            }

            $this->db->commit();

            return [
                'success' => true,
                'message' => 'Onboarding path assigned successfully',
                'assignment_id' => $assignmentId
            ];

        } catch (\Exception $e) {
            $this->db->rollBack();
            $this->logger && $this->logger->error('Assign onboarding path failed: ' . $e->getMessage());
            return ['success' => false, 'message' => 'Failed to assign onboarding path'];
        }
    }

    // Private helper methods

    private function checkAssignmentCompletion($assignmentId)
    {
        // Check if all required content is completed
        $stmt = $this->db->prepare("
            SELECT
                COUNT(*) as total_content,
                COUNT(CASE WHEN atp.status = ? THEN 1 END) as completed_content
            FROM support_agent_training_progress atp
            JOIN support_training_content stc ON atp.content_id = stc.id
            WHERE atp.assignment_id = ? AND stc.is_required = true
        ");

        $stmt->execute([self::STATUS_COMPLETED, $assignmentId]);
        $progress = $stmt->fetch();

        if ($progress['total_content'] > 0 && $progress['completed_content'] === $progress['total_content']) {
            // Mark assignment as completed
            $stmt = $this->db->prepare("
                UPDATE support_agent_training_assignments
                SET status = ?, completed_at = NOW(), updated_at = NOW()
                WHERE id = ?
            ");

            $stmt->execute([self::STATUS_COMPLETED, $assignmentId]);
        }
    }

    private function getAgentProgressSummary($agentId)
    {
        $stmt = $this->db->prepare("
            SELECT
                COUNT(*) as total_assigned,
                COUNT(CASE WHEN ata.status = ? THEN 1 END) as completed,
                COUNT(CASE WHEN ata.due_date < NOW() AND ata.status != ? THEN 1 END) as overdue,
                AVG(CASE WHEN ata.status = ? THEN ata.completion_time_minutes END) as avg_completion_time
            FROM support_agent_training_assignments ata
            WHERE ata.agent_id = ?
        ");

        $stmt->execute([$agentId, self::STATUS_COMPLETED, self::STATUS_COMPLETED, self::STATUS_COMPLETED, $agentId]);
        $summary = $stmt->fetch();

        $summary['completion_rate'] = $summary['total_assigned'] > 0 ?
            round(($summary['completed'] / $summary['total_assigned']) * 100, 2) : 0;

        return $summary;
    }

    private function getAgentCertifications($agentId)
    {
        $stmt = $this->db->prepare("
            SELECT
                sta.title as assessment_title,
                saaa.score,
                saaa.submitted_at,
                saaa.passed
            FROM support_agent_assessment_attempts saaa
            JOIN support_training_assessments sta ON saaa.assessment_id = sta.id
            WHERE saaa.agent_id = ? AND saaa.passed = true
            ORDER BY saaa.submitted_at DESC
        ");

        $stmt->execute([$agentId]);
        return $stmt->fetchAll();
    }

    private function calculateAssessmentScore($assessment, $answers)
    {
        $questions = json_decode($assessment['questions'], true);
        $totalQuestions = count($questions);
        $correctAnswers = 0;

        foreach ($questions as $index => $question) {
            $userAnswer = $answers[$index] ?? null;
            $correctAnswer = $question['correct_answer'] ?? null;

            if ($userAnswer === $correctAnswer) {
                $correctAnswers++;
            }
        }

        return $totalQuestions > 0 ? round(($correctAnswers / $totalQuestions) * 100, 2) : 0;
    }

    private function updateAgentCertification($assessmentId, $agentId)
    {
        // Check if certification already exists
        $stmt = $this->db->prepare("
            SELECT id FROM support_agent_certifications
            WHERE assessment_id = ? AND agent_id = ?
        ");

        $stmt->execute([$assessmentId, $agentId]);
        if ($stmt->fetch()) {
            // Update existing certification
            $stmt = $this->db->prepare("
                UPDATE support_agent_certifications
                SET last_renewed_at = NOW(), updated_at = NOW()
                WHERE assessment_id = ? AND agent_id = ?
            ");

            $stmt->execute([$assessmentId, $agentId]);
        } else {
            // Create new certification
            $stmt = $this->db->prepare("
                INSERT INTO support_agent_certifications (
                    assessment_id, agent_id, certified_at, created_at
                ) VALUES (?, ?, NOW(), NOW())
            ");

            $stmt->execute([$assessmentId, $agentId]);
        }
    }

    /**
     * Get supported training types
     */
    public function getSupportedTrainingTypes()
    {
        return [
            self::TRAINING_TYPE_ONBOARDING => 'Onboarding',
            self::TRAINING_TYPE_PRODUCT_KNOWLEDGE => 'Product Knowledge',
            self::TRAINING_TYPE_PROCEDURE => 'Procedure',
            self::TRAINING_TYPE_COMPLIANCE => 'Compliance',
            self::TRAINING_TYPE_SKILL_DEVELOPMENT => 'Skill Development',
            self::TRAINING_TYPE_CERTIFICATION => 'Certification'
        ];
    }

    /**
     * Get supported content types
     */
    public function getSupportedContentTypes()
    {
        return [
            self::CONTENT_TYPE_VIDEO => 'Video',
            self::CONTENT_TYPE_DOCUMENT => 'Document',
            self::CONTENT_TYPE_QUIZ => 'Quiz',
            self::CONTENT_TYPE_INTERACTIVE => 'Interactive',
            self::CONTENT_TYPE_WEBINAR => 'Webinar',
            self::CONTENT_TYPE_ASSIGNMENT => 'Assignment'
        ];
    }

    /**
     * Get supported assessment types
     */
    public function getSupportedAssessmentTypes()
    {
        return [
            self::ASSESSMENT_TYPE_QUIZ => 'Quiz',
            self::ASSESSMENT_TYPE_ASSIGNMENT => 'Assignment',
            self::ASSESSMENT_TYPE_PRACTICAL => 'Practical',
            self::ASSESSMENT_TYPE_PEER_REVIEW => 'Peer Review'
        ];
    }
}
