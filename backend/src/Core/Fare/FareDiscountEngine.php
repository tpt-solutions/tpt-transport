<?php
namespace TPT\Core\Fare;

use TPT\Core\Database;

/**
 * Fare Discount Engine
 *
 * Handles discount and subsidy application, user eligibility checking,
 * and complex discount calculation logic.
 *
 * @package TPT\Core\Fare
 */
class FareDiscountEngine
{
    /** @var Database */
    private $db;

    /** @var array Discount types */
    private const DISCOUNT_TYPES = ['percentage', 'fixed', 'free_ride'];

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
     * Apply discounts to fare
     *
     * @param float $fare Base fare amount
     * @param int|null $userId User ID
     * @param array $tripData Trip data for discount evaluation
     * @return array Discount result with final fare and breakdown
     */
    public function applyDiscounts(float $fare, ?int $userId, array $tripData): array
    {
        if (!$userId) {
            return [
                'final_fare' => $fare,
                'total_discount' => 0.0,
                'discounts_applied' => [],
                'free_ride' => false
            ];
        }

        $discounts = $this->getApplicableDiscounts($userId, $tripData);
        $totalDiscount = 0.0;
        $appliedDiscounts = [];
        $freeRide = false;

        foreach ($discounts as $discount) {
            $discountAmount = $this->calculateDiscountAmount($fare - $totalDiscount, $discount);

            if ($discount['discount_type'] === 'free_ride') {
                $freeRide = true;
                $discountAmount = $fare - $totalDiscount; // Full remaining fare
            }

            $totalDiscount += $discountAmount;
            $appliedDiscounts[] = [
                'id' => $discount['id'],
                'name' => $discount['name'],
                'type' => $discount['discount_type'],
                'amount' => $discountAmount,
                'description' => $discount['description']
            ];

            // Stop if fare becomes zero or negative
            if (($fare - $totalDiscount) <= 0) {
                break;
            }
        }

        $finalFare = max(0, $fare - $totalDiscount);

        return [
            'final_fare' => $finalFare,
            'total_discount' => $totalDiscount,
            'discounts_applied' => $appliedDiscounts,
            'free_ride' => $freeRide
        ];
    }

    /**
     * Get applicable discounts for user and trip
     *
     * @param int $userId User ID
     * @param array $tripData Trip data
     * @return array Array of applicable discounts
     */
    public function getApplicableDiscounts(int $userId, array $tripData): array
    {
        try {
            $stmt = $this->db->prepare("
                SELECT d.* FROM discounts d
                WHERE d.user_id = ?
                    AND d.is_active = true
                    AND (d.valid_from IS NULL OR d.valid_from <= ?)
                    AND (d.valid_until IS NULL OR d.valid_until >= ?)
                    AND (d.usage_limit IS NULL OR d.times_used < d.usage_limit)
                ORDER BY
                    CASE d.discount_type
                        WHEN 'free_ride' THEN 1
                        WHEN 'percentage' THEN 2
                        WHEN 'fixed' THEN 3
                        ELSE 4
                    END,
                    d.discount_percentage DESC,
                    d.created_at DESC
            ");

            $startTime = $tripData['start_time'] ?? date('Y-m-d H:i:s');
            $stmt->execute([$userId, $startTime, $startTime]);

            $discounts = $stmt->fetchAll();

            // Filter by additional conditions
            return array_filter($discounts, function($discount) use ($tripData) {
                return $this->checkDiscountConditions($discount, $tripData);
            });

        } catch (\Exception $e) {
            error_log('Failed to get applicable discounts: ' . $e->getMessage());
            return [];
        }
    }

    /**
     * Check if discount conditions are met
     *
     * @param array $discount Discount configuration
     * @param array $tripData Trip data
     * @return bool True if conditions are met
     */
    private function checkDiscountConditions(array $discount, array $tripData): bool
    {
        $conditions = json_decode($discount['conditions'] ?? '{}', true);

        if (empty($conditions)) {
            return true;
        }

        foreach ($conditions as $condition => $value) {
            if (!$this->evaluateDiscountCondition($condition, $value, $tripData)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Evaluate a discount condition
     *
     * @param string $condition Condition type
     * @param mixed $value Condition value
     * @param array $tripData Trip data
     * @return bool True if condition is met
     */
    private function evaluateDiscountCondition(string $condition, $value, array $tripData): bool
    {
        switch ($condition) {
            case 'min_trip_distance':
                return ($tripData['distance_km'] ?? 0) >= $value;

            case 'max_trip_distance':
                return ($tripData['distance_km'] ?? 0) <= $value;

            case 'route_id':
                return ($tripData['route_id'] ?? null) == $value;

            case 'transport_provider':
                return $this->matchesTransportProvider($tripData['route_id'] ?? null, $value);

            case 'time_range':
                return $this->isInTimeRange($tripData['start_time'] ?? null, $value);

            case 'day_of_week':
                return $this->isDayOfWeek($tripData['start_time'] ?? null, $value);

            case 'user_category':
                return $this->matchesUserCategory($tripData['user_id'] ?? null, $value);

            case 'first_ride_of_day':
                return $this->isFirstRideOfDay($tripData['user_id'] ?? null, $tripData['start_time'] ?? null);

            case 'consecutive_rides':
                return $this->hasConsecutiveRides($tripData['user_id'] ?? null, $value);

            default:
                return true; // Unknown conditions default to true
        }
    }

    /**
     * Calculate discount amount
     *
     * @param float $currentFare Current fare amount (after previous discounts)
     * @param array $discount Discount configuration
     * @return float Discount amount
     */
    private function calculateDiscountAmount(float $currentFare, array $discount): float
    {
        switch ($discount['discount_type']) {
            case 'percentage':
                $percentage = (float) $discount['discount_percentage'];
                return $currentFare * ($percentage / 100);

            case 'fixed':
                $amount = (float) $discount['discount_amount'];
                return min($amount, $currentFare); // Don't exceed current fare

            case 'free_ride':
                return $currentFare; // Full discount

            default:
                return 0.0;
        }
    }

    /**
     * Check if route belongs to transport provider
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
     * Check if time is within specified range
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
     */
    private function matchesUserCategory(?int $userId, string $category): bool
    {
        if (!$userId) {
            return $category === 'adult';
        }

        try {
            $userCategory = $this->getUserCategory($userId);
            return $userCategory === $category;
        } catch (\Exception $e) {
            return false;
        }
    }

    /**
     * Check if this is the first ride of the day for the user
     */
    private function isFirstRideOfDay(?int $userId, ?string $startTime): bool
    {
        if (!$userId || !$startTime) {
            return false;
        }

        try {
            $date = (new \DateTime($startTime))->format('Y-m-d');

            $stmt = $this->db->prepare("
                SELECT COUNT(*) as ride_count
                FROM trips
                WHERE user_id = ?
                    AND DATE(start_time) = ?
                    AND start_time < ?
                    AND status IN ('completed', 'in_progress')
            ");

            $stmt->execute([$userId, $date, $startTime]);
            $result = $stmt->fetch();

            return ($result['ride_count'] ?? 0) === 0;
        } catch (\Exception $e) {
            return false;
        }
    }

    /**
     * Check if user has consecutive rides
     */
    private function hasConsecutiveRides(?int $userId, int $requiredCount): bool
    {
        if (!$userId || $requiredCount <= 0) {
            return false;
        }

        try {
            // Check rides in the last 7 days
            $stmt = $this->db->prepare("
                SELECT COUNT(*) as recent_rides
                FROM trips
                WHERE user_id = ?
                    AND start_time >= NOW() - INTERVAL '7 days'
                    AND status = 'completed'
            ");

            $stmt->execute([$userId]);
            $result = $stmt->fetch();

            return ($result['recent_rides'] ?? 0) >= $requiredCount;
        } catch (\Exception $e) {
            return false;
        }
    }

    /**
     * Get user's fare category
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
     * Record discount usage
     *
     * @param int $discountId Discount ID
     * @param int $userId User ID
     * @param float $amount Discount amount applied
     * @return bool Success status
     */
    public function recordDiscountUsage(int $discountId, int $userId, float $amount): bool
    {
        try {
            $stmt = $this->db->prepare("
                UPDATE discounts
                SET times_used = times_used + 1,
                    total_amount_saved = total_amount_saved + ?,
                    last_used_at = NOW()
                WHERE id = ? AND user_id = ?
            ");

            return $stmt->execute([$amount, $discountId, $userId]);
        } catch (\Exception $e) {
            error_log('Failed to record discount usage: ' . $e->getMessage());
            return false;
        }
    }

    /**
     * Get discount statistics for user
     *
     * @param int $userId User ID
     * @return array Discount statistics
     */
    public function getDiscountStats(int $userId): array
    {
        try {
            $stmt = $this->db->prepare("
                SELECT
                    COUNT(*) as total_discounts,
                    SUM(times_used) as total_usage,
                    SUM(total_amount_saved) as total_savings,
                    AVG(discount_percentage) as avg_percentage
                FROM discounts
                WHERE user_id = ? AND is_active = true
            ");

            $stmt->execute([$userId]);
            $stats = $stmt->fetch();

            return [
                'total_discounts' => (int) ($stats['total_discounts'] ?? 0),
                'total_usage' => (int) ($stats['total_usage'] ?? 0),
                'total_savings' => (float) ($stats['total_savings'] ?? 0.0),
                'avg_percentage' => (float) ($stats['avg_percentage'] ?? 0.0)
            ];
        } catch (\Exception $e) {
            error_log('Failed to get discount stats: ' . $e->getMessage());
            return [
                'total_discounts' => 0,
                'total_usage' => 0,
                'total_savings' => 0.0,
                'avg_percentage' => 0.0
            ];
        }
    }

    /**
     * Validate discount configuration
     *
     * @param array $discount Discount data
     * @return bool True if valid
     */
    public function validateDiscount(array $discount): bool
    {
        // Check required fields
        if (!isset($discount['discount_type']) || !in_array($discount['discount_type'], self::DISCOUNT_TYPES)) {
            return false;
        }

        // Validate type-specific requirements
        switch ($discount['discount_type']) {
            case 'percentage':
                if (!isset($discount['discount_percentage']) ||
                    !is_numeric($discount['discount_percentage']) ||
                    $discount['discount_percentage'] < 0 ||
                    $discount['discount_percentage'] > 100) {
                    return false;
                }
                break;

            case 'fixed':
                if (!isset($discount['discount_amount']) ||
                    !is_numeric($discount['discount_amount']) ||
                    $discount['discount_amount'] < 0) {
                    return false;
                }
                break;

            case 'free_ride':
                // No additional validation needed
                break;
        }

        return true;
    }

    /**
     * Create discount for user
     *
     * @param array $discountData Discount configuration
     * @return int|null Discount ID or null on failure
     */
    public function createDiscount(array $discountData): ?int
    {
        if (!$this->validateDiscount($discountData)) {
            return null;
        }

        try {
            $stmt = $this->db->prepare("
                INSERT INTO discounts (
                    user_id, name, description, discount_type, discount_percentage,
                    discount_amount, conditions, valid_from, valid_until,
                    usage_limit, is_active, created_at
                ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())
                RETURNING id
            ");

            $conditions = isset($discountData['conditions']) ?
                json_encode($discountData['conditions']) : null;

            $stmt->execute([
                $discountData['user_id'],
                $discountData['name'] ?? 'Discount',
                $discountData['description'] ?? '',
                $discountData['discount_type'],
                $discountData['discount_percentage'] ?? null,
                $discountData['discount_amount'] ?? null,
                $conditions,
                $discountData['valid_from'] ?? null,
                $discountData['valid_until'] ?? null,
                $discountData['usage_limit'] ?? null,
                $discountData['is_active'] ?? true
            ]);

            return (int) $stmt->fetchColumn();
        } catch (\Exception $e) {
            error_log('Failed to create discount: ' . $e->getMessage());
            return null;
        }
    }
}
