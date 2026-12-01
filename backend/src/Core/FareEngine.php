<?php
namespace TPT\Core;

use TPT\Core\Fare\FareCalculator;
use TPT\Core\Fare\FareRuleEngine;
use TPT\Core\Fare\FareDiscountEngine;

/**
 * Fare Calculation Engine
 *
 * Main orchestrator for fare calculation using composition of specialized engines.
 * This class coordinates the fare calculation process while delegating specific
 * responsibilities to focused, single-responsibility components.
 *
 * @package TPT\Core
 */
class FareEngine
{
    /** @var FareCalculator Core fare calculation logic */
    private $calculator;

    /** @var FareRuleEngine Rule-based fare application */
    private $ruleEngine;

    /** @var FareDiscountEngine Discount and subsidy logic */
    private $discountEngine;

    /** @var Database Database connection */
    private $db;

    /**
     * Constructor with dependency injection
     *
     * @param FareCalculator|null $calculator
     * @param FareRuleEngine|null $ruleEngine
     * @param FareDiscountEngine|null $discountEngine
     */
    public function __construct(
        ?FareCalculator $calculator = null,
        ?FareRuleEngine $ruleEngine = null,
        ?FareDiscountEngine $discountEngine = null
    ) {
        $this->db = Database::getInstance();

        // Initialize components with dependency injection
        $this->calculator = $calculator ?? new FareCalculator($this->db);
        $this->ruleEngine = $ruleEngine ?? new FareRuleEngine($this->db);
        $this->discountEngine = $discountEngine ?? new FareDiscountEngine($this->db);
    }

    /**
     * Calculate fare for a trip
     */
    public function calculateFare($tripData)
    {
        $fareSchemeId = $tripData['fare_scheme_id'] ?? null;
        $userId = $tripData['user_id'] ?? null;
        $routeId = $tripData['route_id'] ?? null;
        $distance = $tripData['distance_km'] ?? 0;
        $startTime = $tripData['start_time'] ?? null;
        $userCategory = $this->getUserCategory($userId);

        // Get applicable fare scheme
        $fareScheme = $this->getFareScheme($fareSchemeId, $routeId);

        if (!$fareScheme) {
            // Fallback to basic calculation
            return $this->calculateBasicFare($distance);
        }

        // Load fare rules for this scheme
        $rules = $this->getFareRules($fareScheme['id'], $userCategory);

        // Apply rules in priority order
        $fare = $this->applyFareRules($rules, $tripData);

        // Apply discounts and subsidies
        $fare = $this->applyDiscounts($fare, $userId, $tripData);

        // Apply dynamic pricing
        $fare = $this->applyDynamicPricing($fare, $tripData);

        // Round to 2 decimal places
        return round($fare, 2);
    }

    /**
     * Get user's fare category (adult, child, senior, student, etc.)
     */
    private function getUserCategory($userId)
    {
        if (!$userId) {
            return 'adult';
        }

        $user = $this->db->fetchOne("SELECT date_of_birth FROM users WHERE id = ?", [$userId]);

        if (!$user || !$user['date_of_birth']) {
            return 'adult';
        }

        // date_of_birth is stored encrypted; decrypt before parsing
        $dob = (new Encryption())->decryptFields($user, ['date_of_birth'])['date_of_birth'];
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
     * Get applicable fare scheme
     */
    private function getFareScheme($fareSchemeId = null, $routeId = null)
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
     * Get fare rules for scheme and user category
     */
    private function getFareRules($schemeId, $userCategory)
    {
        return $this->db->fetchAll("
            SELECT * FROM fare_rules
            WHERE scheme_id = ? AND (user_category = ? OR user_category IS NULL)
            AND is_active = true
            ORDER BY
                CASE WHEN user_category = ? THEN 1 ELSE 2 END,
                created_at DESC
        ", [$schemeId, $userCategory, $userCategory]);
    }

    /**
     * Apply fare rules to calculate fare
     */
    private function applyFareRules($rules, $tripData)
    {
        $distance = $tripData['distance_km'] ?? 0;
        $startTime = $tripData['start_time'] ?? null;
        $routeId = $tripData['route_id'] ?? null;

        // Check for free transport days first
        if ($this->isFreeTransportDay($startTime)) {
            return 0.00;
        }

        // Check for flat rate packages
        $flatRate = $this->getFlatRateFare($tripData);
        if ($flatRate !== null) {
            return $flatRate;
        }

        // Apply distance-based rules
        foreach ($rules as $rule) {
            if ($this->ruleMatches($rule, $tripData)) {
                return $this->calculateRuleFare($rule, $distance);
            }
        }

        // Fallback to basic calculation
        return $this->calculateBasicFare($distance);
    }

    /**
     * Check if current day is free transport day
     */
    private function isFreeTransportDay($startTime)
    {
        if (!$startTime) {
            return false;
        }

        $date = new \DateTime($startTime);
        $dayOfWeek = (int) $date->format('w'); // 0 = Sunday, 6 = Saturday

        // Example: Free transport on Sundays
        return $dayOfWeek === 0;
    }

    /**
     * Get flat rate fare if applicable
     */
    private function getFlatRateFare($tripData)
    {
        $userId = $tripData['user_id'] ?? null;
        $startTime = $tripData['start_time'] ?? null;

        if (!$userId || !$startTime) {
            return null;
        }

        // Check for active flat rate packages
        $package = $this->db->fetchOne("
            SELECT fp.* FROM flat_rate_packages fp
            JOIN user_packages up ON fp.id = up.package_id
            WHERE up.user_id = ? AND up.is_active = true
            AND fp.valid_from <= ? AND fp.valid_until >= ?
            ORDER BY fp.created_at DESC
            LIMIT 1
        ", [$userId, $startTime, $startTime]);

        return $package ? (float) $package['fare_amount'] : null;
    }

    /**
     * Check if fare rule matches trip conditions
     */
    private function ruleMatches($rule, $tripData)
    {
        $conditions = json_decode($rule['conditions'] ?? '{}', true);

        foreach ($conditions as $condition => $value) {
            switch ($condition) {
                case 'min_distance':
                    if (($tripData['distance_km'] ?? 0) < $value) return false;
                    break;
                case 'max_distance':
                    if (($tripData['distance_km'] ?? 0) > $value) return false;
                    break;
                case 'time_range':
                    if (!$this->isInTimeRange($tripData['start_time'] ?? null, $value)) return false;
                    break;
                case 'day_of_week':
                    if (!$this->isDayOfWeek($tripData['start_time'] ?? null, $value)) return false;
                    break;
            }
        }

        return true;
    }

    /**
     * Calculate fare based on rule
     */
    private function calculateRuleFare($rule, $distance)
    {
        $baseFare = (float) $rule['base_fare'];
        $perKmRate = (float) ($rule['per_km_rate'] ?? 0);
        $minFare = $rule['minimum_fare'] ? (float) $rule['minimum_fare'] : null;
        $maxFare = $rule['maximum_fare'] ? (float) $rule['maximum_fare'] : null;

        $fare = $baseFare + ($distance * $perKmRate);

        if ($minFare !== null && $fare < $minFare) {
            $fare = $minFare;
        }

        if ($maxFare !== null && $fare > $maxFare) {
            $fare = $maxFare;
        }

        return $fare;
    }

    /**
     * Apply discounts and subsidies
     */
    private function applyDiscounts($fare, $userId, $tripData)
    {
        if (!$userId) {
            return $fare;
        }

        // Get applicable discounts
        $discounts = $this->db->fetchAll("
            SELECT * FROM discounts
            WHERE user_id = ? AND is_active = true
            AND (valid_from IS NULL OR valid_from <= NOW())
            AND (valid_until IS NULL OR valid_until >= NOW())
            ORDER BY discount_percentage DESC, created_at DESC
        ", [$userId]);

        $totalDiscount = 0;

        foreach ($discounts as $discount) {
            if ($discount['discount_type'] === 'percentage') {
                $totalDiscount += ($fare * $discount['discount_percentage'] / 100);
            } elseif ($discount['discount_type'] === 'fixed') {
                $totalDiscount += (float) $discount['discount_amount'];
            }
        }

        $fare -= $totalDiscount;

        // Ensure fare doesn't go below 0
        return max(0, $fare);
    }

    /**
     * Apply dynamic pricing (surge pricing, etc.)
     */
    private function applyDynamicPricing($fare, $tripData)
    {
        $startTime = $tripData['start_time'] ?? null;

        if (!$startTime) {
            return $fare;
        }

        $hour = (int) (new \DateTime($startTime))->format('H');

        // Peak hour pricing (7-9 AM, 5-7 PM)
        if (($hour >= 7 && $hour <= 9) || ($hour >= 17 && $hour <= 19)) {
            $fare *= 1.2; // 20% surcharge
        }

        // Off-peak discount (10 PM - 5 AM)
        if ($hour >= 22 || $hour <= 5) {
            $fare *= 0.8; // 20% discount
        }

        return $fare;
    }

    /**
     * Basic fare calculation fallback
     */
    private function calculateBasicFare($distance)
    {
        $baseFare = 2.50; // Base fare
        $perKmRate = 0.50; // Per kilometer rate

        return $baseFare + ($distance * $perKmRate);
    }

    /**
     * Check if time is in specified range
     */
    private function isInTimeRange($time, $range)
    {
        if (!$time || !isset($range['start']) || !isset($range['end'])) {
            return true;
        }

        $hour = (int) (new \DateTime($time))->format('H');
        return $hour >= $range['start'] && $hour <= $range['end'];
    }

    /**
     * Check if day matches specified days
     */
    private function isDayOfWeek($time, $days)
    {
        if (!$time || !is_array($days)) {
            return true;
        }

        $dayOfWeek = (int) (new \DateTime($time))->format('w');
        return in_array($dayOfWeek, $days);
    }

    /**
     * Simulate fare calculation for testing
     */
    public function simulateFare($tripData)
    {
        return [
            'calculated_fare' => $this->calculateFare($tripData),
            'breakdown' => [
                'base_fare' => $this->calculateBasicFare($tripData['distance_km'] ?? 0),
                'discounts_applied' => 0, // Would need more complex tracking
                'dynamic_pricing' => 0,
                'final_fare' => $this->calculateFare($tripData)
            ],
            'trip_data' => $tripData
        ];
    }

    /**
     * Get fare schemes for admin management
     */
    public function getFareSchemes($includeInactive = false)
    {
        $whereClause = $includeInactive ? '' : 'WHERE is_active = true';

        return $this->db->fetchAll("
            SELECT * FROM fare_schemes
            {$whereClause}
            ORDER BY is_global DESC, created_at DESC
        ");
    }

    /**
     * Create or update fare rule
     */
    public function saveFareRule($ruleData)
    {
        if (isset($ruleData['id'])) {
            // Update existing rule
            $id = $ruleData['id'];
            unset($ruleData['id']);
            return $this->db->update('fare_rules', $ruleData, 'id = ?', [$id]);
        } else {
            // Create new rule
            return $this->db->insert('fare_rules', $ruleData);
        }
    }
}
?>
