<?php
namespace TPT\Core\Fare;

use TPT\Core\Database;

/**
 * Fare Rule Engine
 *
 * Handles rule-based fare application, condition matching,
 * and complex fare calculation logic.
 *
 * @package TPT\Core\Fare
 */
class FareRuleEngine
{
    /** @var Database */
    private $db;

    /**
     * Constructor
     *
     * @param Database $db Database connection instance
     */
    public function __construct(Database $db)
    {
        $this->db = $db;
    }

    /**
     * Apply fare rules to trip data
     *
     * @param array $rules Array of fare rules
     * @param array $tripData Trip data for rule evaluation
     * @return array|null Matching rule or null if no rule matches
     */
    public function applyFareRules(array $rules, array $tripData): ?array
    {
        foreach ($rules as $rule) {
            if ($this->ruleMatches($rule, $tripData)) {
                return $rule;
            }
        }

        return null;
    }

    /**
     * Check if a fare rule matches trip conditions
     *
     * @param array $rule Fare rule configuration
     * @param array $tripData Trip data for evaluation
     * @return bool True if rule matches
     */
    public function ruleMatches(array $rule, array $tripData): bool
    {
        $conditions = json_decode($rule['conditions'] ?? '{}', true);

        if (empty($conditions)) {
            return true; // No conditions means rule always applies
        }

        foreach ($conditions as $condition => $value) {
            if (!$this->evaluateCondition($condition, $value, $tripData)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Evaluate a single condition
     *
     * @param string $condition Condition type
     * @param mixed $value Condition value
     * @param array $tripData Trip data
     * @return bool True if condition is met
     */
    private function evaluateCondition(string $condition, $value, array $tripData): bool
    {
        switch ($condition) {
            case 'min_distance':
                return ($tripData['distance_km'] ?? 0) >= $value;

            case 'max_distance':
                return ($tripData['distance_km'] ?? 0) <= $value;

            case 'time_range':
                return $this->isInTimeRange($tripData['start_time'] ?? null, $value);

            case 'day_of_week':
                return $this->isDayOfWeek($tripData['start_time'] ?? null, $value);

            case 'user_category':
                return $this->matchesUserCategory($tripData['user_id'] ?? null, $value);

            case 'route_id':
                return ($tripData['route_id'] ?? null) == $value;

            case 'transport_provider':
                return $this->matchesTransportProvider($tripData['route_id'] ?? null, $value);

            case 'zone':
                return $this->isInZone($tripData, $value);

            default:
                // Unknown condition - log warning but don't fail
                error_log("Unknown fare condition: {$condition}");
                return false;
        }
    }

    /**
     * Check if time is within specified range
     *
     * @param string|null $time Time string
     * @param array $range Time range with 'start' and 'end' (24-hour format)
     * @return bool True if within range
     */
    private function isInTimeRange(?string $time, array $range): bool
    {
        if (!$time || !isset($range['start']) || !isset($range['end'])) {
            return true;
        }

        try {
            $hour = (int) (new \DateTime($time))->format('H');
            return $hour >= $range['start'] && $hour <= $range['end'];
        } catch (\Exception $e) {
            return false;
        }
    }

    /**
     * Check if day matches specified days
     *
     * @param string|null $time Time string
     * @param array $days Array of day numbers (0=Sunday, 6=Saturday)
     * @return bool True if day matches
     */
    private function isDayOfWeek(?string $time, array $days): bool
    {
        if (!$time || !is_array($days)) {
            return true;
        }

        try {
            $dayOfWeek = (int) (new \DateTime($time))->format('w');
            return in_array($dayOfWeek, $days);
        } catch (\Exception $e) {
            return false;
        }
    }

    /**
     * Check if user matches category
     *
     * @param int|null $userId User ID
     * @param string $category User category to match
     * @return bool True if matches
     */
    private function matchesUserCategory(?int $userId, string $category): bool
    {
        if (!$userId) {
            return $category === 'adult'; // Default category
        }

        try {
            $userCategory = $this->getUserCategory($userId);
            return $userCategory === $category;
        } catch (\Exception $e) {
            return false;
        }
    }

    /**
     * Check if route belongs to transport provider
     *
     * @param int|null $routeId Route ID
     * @param int $providerId Provider ID to match
     * @return bool True if matches
     */
    private function matchesTransportProvider(?int $routeId, int $providerId): bool
    {
        if (!$routeId) {
            return false;
        }

        try {
            $stmt = $this->db->prepare("
                SELECT transport_provider_id
                FROM routes
                WHERE id = ?
            ");
            $stmt->execute([$routeId]);
            $result = $stmt->fetch();

            return $result && (int) $result['transport_provider_id'] === $providerId;
        } catch (\Exception $e) {
            return false;
        }
    }

    /**
     * Check if trip is within geographic zone
     *
     * @param array $tripData Trip data with location info
     * @param int $zoneId Zone ID to check
     * @return bool True if within zone
     */
    private function isInZone(array $tripData, int $zoneId): bool
    {
        // This would require PostGIS or similar spatial queries
        // For now, return true (zone checking not implemented)
        return true;
    }

    /**
     * Get user's fare category
     *
     * @param int $userId User ID
     * @return string User category
     */
    private function getUserCategory(int $userId): string
    {
        $user = $this->db->fetchOne("SELECT date_of_birth FROM users WHERE id = ?", [$userId]);

        if (!$user || !$user['date_of_birth']) {
            return 'adult';
        }

        // date_of_birth is stored encrypted; decrypt before parsing
        $dob = (new \TPT\Core\Encryption())->decryptFields($user, ['date_of_birth'])['date_of_birth'];
        if (!$dob) {
            return 'adult';
        }
        $birthDate = new \DateTime($dob);
        $now = new \DateTime();
        $age = $now->diff($birthDate)->y;

        if ($age < 6) return 'infant';
        if ($age < 12) return 'child';
        if ($age < 18) return 'youth';
        if ($age >= 65) return 'senior';

        return 'adult';
    }

    /**
     * Get applicable fare rules for scheme and user category
     *
     * @param int $schemeId Fare scheme ID
     * @param string $userCategory User category
     * @return array Array of fare rules
     */
    public function getFareRules(int $schemeId, string $userCategory): array
    {
        try {
            $stmt = $this->db->prepare("
                SELECT * FROM fare_rules
                WHERE scheme_id = ? AND (user_category = ? OR user_category IS NULL)
                    AND is_active = true
                ORDER BY
                    CASE WHEN user_category = ? THEN 1 ELSE 2 END,
                    priority DESC,
                    created_at DESC
            ");

            $stmt->execute([$schemeId, $userCategory, $userCategory]);
            return $stmt->fetchAll();
        } catch (\Exception $e) {
            error_log('Failed to get fare rules: ' . $e->getMessage());
            return [];
        }
    }

    /**
     * Get fare scheme for trip
     *
     * @param int|null $fareSchemeId Specific scheme ID
     * @param int|null $routeId Route ID for fallback
     * @return array|null Fare scheme data or null
     */
    public function getFareScheme(?int $fareSchemeId = null, ?int $routeId = null): ?array
    {
        // Try specific scheme first
        if ($fareSchemeId) {
            $scheme = $this->db->fetchOne("
                SELECT * FROM fare_schemes
                WHERE id = ? AND is_active = true
                    AND (valid_from IS NULL OR valid_from <= NOW())
                    AND (valid_until IS NULL OR valid_until >= NOW())
            ", [$fareSchemeId]);

            if ($scheme) {
                return $scheme;
            }
        }

        // Try route-specific scheme
        if ($routeId) {
            $scheme = $this->db->fetchOne("
                SELECT fs.* FROM fare_schemes fs
                JOIN routes r ON fs.provider_id = r.provider_id
                WHERE r.id = ? AND fs.is_active = true
                    AND (fs.valid_from IS NULL OR fs.valid_from <= NOW())
                    AND (fs.valid_until IS NULL OR fs.valid_until >= NOW())
                ORDER BY fs.is_global DESC, fs.created_at DESC
                LIMIT 1
            ", [$routeId]);

            if ($scheme) {
                return $scheme;
            }
        }

        // Try global scheme
        $scheme = $this->db->fetchOne("
            SELECT * FROM fare_schemes
            WHERE is_global = true AND is_active = true
                AND (valid_from IS NULL OR valid_from <= NOW())
                AND (valid_until IS NULL OR valid_until >= NOW())
            ORDER BY created_at DESC
            LIMIT 1
        ");

        return $scheme;
    }

    /**
     * Validate fare rule conditions
     *
     * @param array $conditions Rule conditions
     * @return bool True if valid
     */
    public function validateConditions(array $conditions): bool
    {
        $validConditions = [
            'min_distance', 'max_distance', 'time_range', 'day_of_week',
            'user_category', 'route_id', 'transport_provider', 'zone'
        ];

        foreach ($conditions as $condition => $value) {
            if (!in_array($condition, $validConditions)) {
                return false;
            }

            // Validate condition-specific requirements
            if (!$this->validateConditionValue($condition, $value)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Validate condition value format
     *
     * @param string $condition Condition type
     * @param mixed $value Condition value
     * @return bool True if valid
     */
    private function validateConditionValue(string $condition, $value): bool
    {
        switch ($condition) {
            case 'min_distance':
            case 'max_distance':
                return is_numeric($value) && $value >= 0;

            case 'time_range':
                return is_array($value) &&
                       isset($value['start'], $value['end']) &&
                       is_numeric($value['start']) &&
                       is_numeric($value['end']);

            case 'day_of_week':
                return is_array($value) &&
                       array_filter($value, 'is_int') === $value &&
                       count(array_filter($value, function($day) {
                           return $day >= 0 && $day <= 6;
                       })) === count($value);

            case 'user_category':
                return is_string($value) &&
                       in_array($value, ['infant', 'child', 'youth', 'adult', 'senior']);

            case 'route_id':
            case 'transport_provider':
            case 'zone':
                return is_numeric($value) && $value > 0;

            default:
                return false;
        }
    }

    /**
     * Get rule priority score for sorting
     *
     * @param array $rule Fare rule
     * @return int Priority score (higher = more specific)
     */
    public function getRulePriority(array $rule): int
    {
        $score = 0;
        $conditions = json_decode($rule['conditions'] ?? '{}', true);

        // More specific conditions get higher priority
        if (isset($conditions['route_id'])) $score += 100;
        if (isset($conditions['transport_provider'])) $score += 50;
        if (isset($conditions['user_category'])) $score += 25;
        if (isset($conditions['zone'])) $score += 20;
        if (isset($conditions['time_range'])) $score += 10;
        if (isset($conditions['day_of_week'])) $score += 5;

        return $score + ($rule['priority'] ?? 0);
    }
}
