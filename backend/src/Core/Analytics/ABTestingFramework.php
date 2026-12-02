<?php

namespace TPT\Core\Analytics;

use TPT\Core\Database;
use TPT\Core\Logger;
use PDO;

/**
 * A/B Testing Framework
 * Manages experiments, variants, and statistical analysis
 */
class ABTestingFramework
{
    private $db;
    private $logger;
    private $cache = [];

    public function __construct()
    {
        $this->db = Database::getInstance();
        $this->logger = new \TPT\Core\Logger();
    }

    /**
     * Create a new A/B test experiment
     *
     * @param string $name Experiment name
     * @param string $description Experiment description
     * @param array $variants Test variants
     * @param array $targeting Targeting rules
     * @param string $startDate Start date
     * @param string $endDate End date
     * @return int Experiment ID
     */
    public function createExperiment(
        string $name,
        string $description,
        array $variants,
        array $targeting = [],
        ?string $startDate = null,
        ?string $endDate = null
    ): int {
        // Validate variants
        if (count($variants) < 2) {
            throw new \InvalidArgumentException('A/B test must have at least 2 variants');
        }

        // Calculate traffic distribution
        $totalWeight = array_sum(array_column($variants, 'weight'));
        if ($totalWeight !== 100) {
            throw new \InvalidArgumentException('Variant weights must sum to 100');
        }

        $this->db->beginTransaction();

        try {
            // Create experiment
            $query = "
                INSERT INTO ab_experiments (name, description, targeting_rules, start_date, end_date, status, created_at)
                VALUES (?, ?, ?, ?, ?, 'draft', NOW())
                RETURNING id
            ";

            $stmt = $this->db->prepare($query);
            $stmt->execute([
                $name,
                $description,
                json_encode($targeting),
                $startDate,
                $endDate
            ]);

            $experimentId = $stmt->fetchColumn();

            // Create variants
            $variantQuery = "
                INSERT INTO ab_variants (experiment_id, name, description, weight, config, created_at)
                VALUES (?, ?, ?, ?, ?, NOW())
            ";

            $variantStmt = $this->db->prepare($variantQuery);

            foreach ($variants as $variant) {
                $variantStmt->execute([
                    $experimentId,
                    $variant['name'],
                    $variant['description'] ?? '',
                    $variant['weight'],
                    json_encode($variant['config'] ?? [])
                ]);
            }

            $this->db->commit();
            $this->logger->info("A/B experiment created: {$name} (ID: {$experimentId})");

            return $experimentId;

        } catch (\Exception $e) {
            $this->db->rollBack();
            $this->logger->error("Failed to create A/B experiment: " . $e->getMessage());
            throw $e;
        }
    }

    /**
     * Start an A/B test experiment
     *
     * @param int $experimentId Experiment ID
     * @return bool Success status
     */
    public function startExperiment(int $experimentId): bool
    {
        $query = "
            UPDATE ab_experiments
            SET status = 'running',
                start_date = COALESCE(start_date, CURRENT_DATE)
            WHERE id = ? AND status = 'draft'
        ";

        $stmt = $this->db->prepare($query);
        $result = $stmt->execute([$experimentId]);

        if ($result) {
            $this->logger->info("A/B experiment started: {$experimentId}");
        }

        return $result;
    }

    /**
     * Stop an A/B test experiment
     *
     * @param int $experimentId Experiment ID
     * @return bool Success status
     */
    public function stopExperiment(int $experimentId): bool
    {
        $query = "
            UPDATE ab_experiments
            SET status = 'completed',
                end_date = COALESCE(end_date, CURRENT_DATE)
            WHERE id = ? AND status = 'running'
        ";

        $stmt = $this->db->prepare($query);
        $result = $stmt->execute([$experimentId]);

        if ($result) {
            $this->logger->info("A/B experiment stopped: {$experimentId}");
        }

        return $result;
    }

    /**
     * Assign user to experiment variant
     *
     * @param int $userId User ID
     * @param int $experimentId Experiment ID
     * @return array Variant assignment
     */
    public function assignUserToVariant(int $userId, int $experimentId): array
    {
        // Check if user is already assigned
        $assignmentQuery = "
            SELECT variant_id, assigned_at
            FROM ab_assignments
            WHERE user_id = ? AND experiment_id = ?
        ";

        $stmt = $this->db->prepare($assignmentQuery);
        $stmt->execute([$userId, $experimentId]);
        $existing = $stmt->fetch(PDO::FETCH_ASSOC);

        if ($existing) {
            return $this->getVariantDetails($existing['variant_id']);
        }

        // Get experiment and variants
        $experiment = $this->getExperiment($experimentId);
        if (!$experiment || $experiment['status'] !== 'running') {
            throw new \RuntimeException('Experiment not running or not found');
        }

        // Check targeting rules
        if (!$this->userMatchesTargeting($userId, $experiment['targeting_rules'])) {
            throw new \RuntimeException('User does not match targeting rules');
        }

        // Assign variant based on consistent hashing
        $variant = $this->selectVariant($userId, $experiment['variants']);

        // Record assignment
        $assignmentQuery = "
            INSERT INTO ab_assignments (user_id, experiment_id, variant_id, assigned_at)
            VALUES (?, ?, ?, NOW())
        ";

        $stmt = $this->db->prepare($assignmentQuery);
        $stmt->execute([$userId, $experimentId, $variant['id']]);

        return $variant;
    }

    /**
     * Track conversion event for user
     *
     * @param int $userId User ID
     * @param int $experimentId Experiment ID
     * @param string $eventType Event type
     * @param array $eventData Additional event data
     * @return bool Success status
     */
    public function trackConversion(int $userId, int $experimentId, string $eventType, array $eventData = []): bool
    {
        // Get user's variant assignment
        $assignmentQuery = "
            SELECT variant_id
            FROM ab_assignments
            WHERE user_id = ? AND experiment_id = ?
        ";

        $stmt = $this->db->prepare($assignmentQuery);
        $stmt->execute([$userId, $experimentId]);
        $assignment = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$assignment) {
            return false; // User not in experiment
        }

        // Record conversion event
        $eventQuery = "
            INSERT INTO ab_conversions (user_id, experiment_id, variant_id, event_type, event_data, converted_at)
            VALUES (?, ?, ?, ?, ?, NOW())
        ";

        $stmt = $this->db->prepare($eventQuery);
        $result = $stmt->execute([
            $userId,
            $experimentId,
            $assignment['variant_id'],
            $eventType,
            json_encode($eventData)
        ]);

        return $result;
    }

    /**
     * Get experiment results and statistics
     *
     * @param int $experimentId Experiment ID
     * @return array Experiment results
     */
    public function getExperimentResults(int $experimentId): array
    {
        $experiment = $this->getExperiment($experimentId);
        if (!$experiment) {
            throw new \RuntimeException('Experiment not found');
        }

        $results = [
            'experiment' => $experiment,
            'variants' => [],
            'statistics' => [],
            'confidence' => []
        ];

        foreach ($experiment['variants'] as $variant) {
            $variantResults = $this->getVariantResults($experimentId, $variant['id']);
            $results['variants'][] = array_merge($variant, $variantResults);
        }

        // Calculate statistical significance
        if (count($results['variants']) >= 2) {
            $results['statistics'] = $this->calculateStatistics($results['variants']);
            $results['confidence'] = $this->calculateConfidenceIntervals($results['variants']);
        }

        return $results;
    }

    /**
     * Get all active experiments for user
     *
     * @param int $userId User ID
     * @return array Active experiments
     */
    public function getActiveExperimentsForUser(int $userId): array
    {
        $query = "
            SELECT e.id, e.name, e.description, v.name as variant_name, v.config as variant_config
            FROM ab_experiments e
            JOIN ab_assignments a ON e.id = a.experiment_id
            JOIN ab_variants v ON a.variant_id = v.id
            WHERE a.user_id = ? AND e.status = 'running'
                AND (e.end_date IS NULL OR e.end_date >= CURRENT_DATE)
        ";

        $stmt = $this->db->prepare($query);
        $stmt->execute([$userId]);
        $experiments = $stmt->fetchAll(PDO::FETCH_ASSOC);

        return array_map(function($exp) {
            return [
                'id' => (int) $exp['id'],
                'name' => $exp['name'],
                'description' => $exp['description'],
                'variant_name' => $exp['variant_name'],
                'variant_config' => json_decode($exp['variant_config'], true)
            ];
        }, $experiments);
    }

    /**
     * Get experiment details
     */
    private function getExperiment(int $experimentId): ?array
    {
        $query = "
            SELECT e.*, json_agg(v.*) as variants
            FROM ab_experiments e
            LEFT JOIN ab_variants v ON e.id = v.experiment_id
            WHERE e.id = ?
            GROUP BY e.id
        ";

        $stmt = $this->db->prepare($query);
        $stmt->execute([$experimentId]);
        $result = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$result) {
            return null;
        }

        return [
            'id' => (int) $result['id'],
            'name' => $result['name'],
            'description' => $result['description'],
            'status' => $result['status'],
            'targeting_rules' => json_decode($result['targeting_rules'], true),
            'start_date' => $result['start_date'],
            'end_date' => $result['end_date'],
            'variants' => json_decode($result['variants'], true)
        ];
    }

    /**
     * Get variant results
     */
    private function getVariantResults(int $experimentId, int $variantId): array
    {
        // Get assignment count
        $assignmentQuery = "
            SELECT COUNT(*) as assignments
            FROM ab_assignments
            WHERE experiment_id = ? AND variant_id = ?
        ";

        $stmt = $this->db->prepare($assignmentQuery);
        $stmt->execute([$experimentId, $variantId]);
        $assignments = (int) $stmt->fetch(PDO::FETCH_ASSOC)['assignments'];

        // Get conversion counts by event type
        $conversionQuery = "
            SELECT event_type, COUNT(*) as conversions
            FROM ab_conversions
            WHERE experiment_id = ? AND variant_id = ?
            GROUP BY event_type
        ";

        $stmt = $this->db->prepare($conversionQuery);
        $stmt->execute([$experimentId, $variantId]);
        $conversions = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $conversionData = [];
        foreach ($conversions as $conversion) {
            $conversionData[$conversion['event_type']] = (int) $conversion['conversions'];
        }

        return [
            'assignments' => $assignments,
            'conversions' => $conversionData,
            'conversion_rates' => array_map(function($count) use ($assignments) {
                return $assignments > 0 ? round(($count / $assignments) * 100, 2) : 0;
            }, $conversionData)
        ];
    }

    /**
     * Select variant for user using consistent hashing
     */
    private function selectVariant(int $userId, array $variants): array
    {
        // Simple consistent hashing based on user ID
        $hash = crc32((string) $userId) % 100;

        $cumulativeWeight = 0;
        foreach ($variants as $variant) {
            $cumulativeWeight += $variant['weight'];
            if ($hash < $cumulativeWeight) {
                return $variant;
            }
        }

        // Fallback to first variant
        return $variants[0];
    }

    /**
     * Check if user matches targeting rules
     */
    private function userMatchesTargeting(int $userId, array $targetingRules): bool
    {
        if (empty($targetingRules)) {
            return true; // No targeting rules means all users
        }

        // Get user data for targeting
        $userQuery = "
            SELECT u.*, COUNT(t.id) as trip_count, COALESCE(SUM(t.fare_amount), 0) as total_spent
            FROM users u
            LEFT JOIN trips t ON u.id = t.user_id AND t.status = 'completed'
            WHERE u.id = ?
            GROUP BY u.id
        ";

        $stmt = $this->db->prepare($userQuery);
        $stmt->execute([$userId]);
        $user = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$user) {
            return false;
        }

        // Apply targeting rules
        foreach ($targetingRules as $rule) {
            $field = $rule['field'];
            $operator = $rule['operator'];
            $value = $rule['value'];

            if (!isset($user[$field])) {
                return false;
            }

            $userValue = $user[$field];

            switch ($operator) {
                case 'equals':
                    if ($userValue != $value) return false;
                    break;
                case 'not_equals':
                    if ($userValue == $value) return false;
                    break;
                case 'greater_than':
                    if ($userValue <= $value) return false;
                    break;
                case 'less_than':
                    if ($userValue >= $value) return false;
                    break;
                case 'contains':
                    if (strpos($userValue, $value) === false) return false;
                    break;
                case 'in':
                    if (!in_array($userValue, $value)) return false;
                    break;
            }
        }

        return true;
    }

    /**
     * Get variant details
     */
    private function getVariantDetails(int $variantId): array
    {
        $query = "SELECT * FROM ab_variants WHERE id = ?";
        $stmt = $this->db->prepare($query);
        $stmt->execute([$variantId]);
        $variant = $stmt->fetch(PDO::FETCH_ASSOC);

        return [
            'id' => (int) $variant['id'],
            'name' => $variant['name'],
            'description' => $variant['description'],
            'weight' => (int) $variant['weight'],
            'config' => json_decode($variant['config'], true)
        ];
    }

    /**
     * Calculate statistical significance
     */
    private function calculateStatistics(array $variants): array
    {
        if (count($variants) < 2) {
            return [];
        }

        $control = $variants[0];
        $statistics = [];

        for ($i = 1; $i < count($variants); $i++) {
            $variant = $variants[$i];
            $stats = $this->calculateVariantStatistics($control, $variant);
            $statistics[] = [
                'variant_a' => $control['name'],
                'variant_b' => $variant['name'],
                'statistics' => $stats
            ];
        }

        return $statistics;
    }

    /**
     * Calculate statistics between two variants
     */
    private function calculateVariantStatistics(array $variantA, array $variantB): array
    {
        $stats = [];

        foreach ($variantA['conversions'] as $eventType => $countA) {
            $countB = $variantB['conversions'][$eventType] ?? 0;
            $rateA = $variantA['assignments'] > 0 ? $countA / $variantA['assignments'] : 0;
            $rateB = $variantB['assignments'] > 0 ? $countB / $variantB['assignments'] : 0;

            // Calculate statistical significance (simplified chi-square test)
            $significance = $this->calculateStatisticalSignificance($countA, $countB, $variantA['assignments'], $variantB['assignments']);

            $stats[$eventType] = [
                'variant_a_rate' => round($rateA * 100, 2),
                'variant_b_rate' => round($rateB * 100, 2),
                'improvement' => $rateA > 0 ? round((($rateB - $rateA) / $rateA) * 100, 2) : 0,
                'statistical_significance' => $significance,
                'confidence_level' => $significance > 0.05 ? 'significant' : 'not_significant'
            ];
        }

        return $stats;
    }

    /**
     * Calculate statistical significance (simplified)
     */
    private function calculateStatisticalSignificance(int $successA, int $successB, int $totalA, int $totalB): float
    {
        // Simplified p-value calculation using normal approximation
        $p1 = $totalA > 0 ? $successA / $totalA : 0;
        $p2 = $totalB > 0 ? $successB / $totalB : 0;
        $p = ($successA + $successB) / ($totalA + $totalB);

        if ($p == 0 || $p == 1) {
            return 1.0; // No variance
        }

        $z = ($p2 - $p1) / sqrt($p * (1 - $p) * (1/$totalA + 1/$totalB));

        // Two-tailed test
        return 2 * (1 - $this->cumulativeNormalDistribution(abs($z)));
    }

    /**
     * Cumulative normal distribution approximation
     */
    private function cumulativeNormalDistribution(float $x): float
    {
        // Abramowitz & Stegun approximation
        $a1 =  0.254829592;
        $a2 = -0.284496736;
        $a3 =  1.421413741;
        $a4 = -1.453152027;
        $a5 =  1.061405429;
        $p  =  0.3275911;

        $sign = $x < 0 ? -1 : 1;
        $x = abs($x) / sqrt(2.0);

        $t = 1.0 / (1.0 + $p * $x);
        $y = 1.0 - (((((($a5 * $t + $a4) * $t) + $a3) * $t + $a2) * $t) + $a1) * $t * exp(-$x * $x);

        return 0.5 * (1.0 + $sign * $y);
    }

    /**
     * Calculate confidence intervals
     */
    private function calculateConfidenceIntervals(array $variants): array
    {
        $confidence = [];

        foreach ($variants as $variant) {
            $variantConfidence = [];

            foreach ($variant['conversions'] as $eventType => $conversions) {
                $assignments = $variant['assignments'];
                $rate = $assignments > 0 ? $conversions / $assignments : 0;

                // 95% confidence interval using normal approximation
                $standardError = sqrt($rate * (1 - $rate) / $assignments);
                $marginOfError = 1.96 * $standardError;

                $variantConfidence[$eventType] = [
                    'conversion_rate' => round($rate * 100, 2),
                    'confidence_interval' => [
                        'lower' => round(max(0, ($rate - $marginOfError) * 100), 2),
                        'upper' => round(min(100, ($rate + $marginOfError) * 100), 2)
                    ],
                    'margin_of_error' => round($marginOfError * 100, 2)
                ];
            }

            $confidence[$variant['name']] = $variantConfidence;
        }

        return $confidence;
    }

    /**
     * Get experiment list
     */
    public function getExperiments(array $filters = []): array
    {
        $whereClause = "1=1";
        $params = [];

        if (isset($filters['status'])) {
            $whereClause .= " AND status = ?";
            $params[] = $filters['status'];
        }

        $query = "
            SELECT e.*, COUNT(a.id) as total_assignments
            FROM ab_experiments e
            LEFT JOIN ab_assignments a ON e.id = a.experiment_id
            WHERE {$whereClause}
            GROUP BY e.id
            ORDER BY e.created_at DESC
        ";

        $stmt = $this->db->prepare($query);
        $stmt->execute($params);
        $experiments = $stmt->fetchAll(PDO::FETCH_ASSOC);

        return array_map(function($exp) {
            return [
                'id' => (int) $exp['id'],
                'name' => $exp['name'],
                'description' => $exp['description'],
                'status' => $exp['status'],
                'start_date' => $exp['start_date'],
                'end_date' => $exp['end_date'],
                'total_assignments' => (int) $exp['total_assignments'],
                'created_at' => $exp['created_at']
            ];
        }, $experiments);
    }

    /**
     * Clear A/B testing cache
     */
    public function clearCache(): void
    {
        $this->cache = [];
        $this->logger->info('A/B testing cache cleared');
    }
}
