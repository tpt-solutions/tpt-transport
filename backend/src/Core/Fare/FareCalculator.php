<?php
namespace TPT\Core\Fare;

use TPT\Core\Database;

/**
 * Core Fare Calculation Logic
 *
 * Handles the fundamental fare calculation operations including
 * distance-based pricing, base fares, and basic fare structures.
 *
 * @package TPT\Core\Fare
 */
class FareCalculator
{
    /** @var Database */
    private $db;

    /** @var float Default base fare */
    private const DEFAULT_BASE_FARE = 2.50;

    /** @var float Default per-kilometer rate */
    private const DEFAULT_PER_KM_RATE = 0.50;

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
     * Calculate basic fare based on distance
     *
     * @param float $distanceKm Distance in kilometers
     * @param float|null $baseFare Custom base fare (optional)
     * @param float|null $perKmRate Custom per-kilometer rate (optional)
     * @return float Calculated basic fare
     */
    public function calculateBasicFare(
        float $distanceKm,
        ?float $baseFare = null,
        ?float $perKmRate = null
    ): float {
        $baseFare = $baseFare ?? self::DEFAULT_BASE_FARE;
        $perKmRate = $perKmRate ?? self::DEFAULT_PER_KM_RATE;

        return $baseFare + ($distanceKm * $perKmRate);
    }

    /**
     * Calculate fare using rule-based system
     *
     * @param array $fareRule Fare rule configuration
     * @param float $distanceKm Distance in kilometers
     * @return float Calculated fare based on rule
     * @throws \InvalidArgumentException If fare rule is invalid
     */
    public function calculateRuleFare(array $fareRule, float $distanceKm): float
    {
        $this->validateFareRule($fareRule);

        $baseFare = (float) $fareRule['base_fare'];
        $perKmRate = (float) ($fareRule['per_km_rate'] ?? 0);
        $minFare = $fareRule['minimum_fare'] ? (float) $fareRule['minimum_fare'] : null;
        $maxFare = $fareRule['maximum_fare'] ? (float) $fareRule['maximum_fare'] : null;

        $fare = $baseFare + ($distanceKm * $perKmRate);

        // Apply minimum and maximum constraints
        if ($minFare !== null && $fare < $minFare) {
            $fare = $minFare;
        }

        if ($maxFare !== null && $fare > $maxFare) {
            $fare = $maxFare;
        }

        return $fare;
    }

    /**
     * Get flat rate fare for user
     *
     * @param int $userId User ID
     * @param string $startTime Trip start time
     * @return float|null Flat rate fare or null if not applicable
     */
    public function getFlatRateFare(int $userId, string $startTime): ?float
    {
        try {
            $stmt = $this->db->prepare("
                SELECT fp.fare_amount
                FROM flat_rate_packages fp
                JOIN user_packages up ON fp.id = up.package_id
                WHERE up.user_id = ?
                    AND up.is_active = true
                    AND fp.valid_from <= ?
                    AND fp.valid_until >= ?
                ORDER BY fp.created_at DESC
                LIMIT 1
            ");

            $stmt->execute([$userId, $startTime, $startTime]);
            $result = $stmt->fetch();

            return $result ? (float) $result['fare_amount'] : null;
        } catch (\Exception $e) {
            // Log error but don't fail - return null for fallback
            error_log('Failed to get flat rate fare: ' . $e->getMessage());
            return null;
        }
    }

    /**
     * Check if current day is free transport day
     *
     * @param string|null $startTime Trip start time
     * @return bool True if free transport day
     */
    public function isFreeTransportDay(?string $startTime): bool
    {
        if (!$startTime) {
            return false;
        }

        try {
            $date = new \DateTime($startTime);
            $dayOfWeek = (int) $date->format('w'); // 0 = Sunday

            // Example: Free transport on Sundays
            return $dayOfWeek === 0;
        } catch (\Exception $e) {
            return false;
        }
    }

    /**
     * Validate fare rule structure
     *
     * @param array $fareRule Fare rule to validate
     * @throws \InvalidArgumentException If fare rule is invalid
     */
    private function validateFareRule(array $fareRule): void
    {
        $requiredFields = ['base_fare'];

        foreach ($requiredFields as $field) {
            if (!isset($fareRule[$field]) || !is_numeric($fareRule[$field])) {
                throw new \InvalidArgumentException("Invalid fare rule: missing or invalid {$field}");
            }
        }

        // Validate optional numeric fields
        $numericFields = ['per_km_rate', 'minimum_fare', 'maximum_fare'];
        foreach ($numericFields as $field) {
            if (isset($fareRule[$field]) && !is_numeric($fareRule[$field])) {
                throw new \InvalidArgumentException("Invalid fare rule: {$field} must be numeric");
            }
        }
    }

    /**
     * Round fare to appropriate decimal places
     *
     * @param float $fare Raw fare amount
     * @param int $decimals Number of decimal places (default: 2)
     * @return float Rounded fare
     */
    public function roundFare(float $fare, int $decimals = 2): float
    {
        return round($fare, $decimals);
    }

    /**
     * Calculate distance-based fare with custom rates
     *
     * @param float $distanceKm Distance in kilometers
     * @param array $rateStructure Rate structure with base_fare and per_km_rate
     * @return float Calculated fare
     */
    public function calculateDistanceFare(float $distanceKm, array $rateStructure): float
    {
        $baseFare = (float) ($rateStructure['base_fare'] ?? self::DEFAULT_BASE_FARE);
        $perKmRate = (float) ($rateStructure['per_km_rate'] ?? self::DEFAULT_PER_KM_RATE);

        return $baseFare + ($distanceKm * $perKmRate);
    }

    /**
     * Get fare calculation metadata
     *
     * @param float $distanceKm Distance used in calculation
     * @param array $fareComponents Breakdown of fare components
     * @return array Fare calculation metadata
     */
    public function getFareMetadata(float $distanceKm, array $fareComponents): array
    {
        return [
            'distance_km' => $distanceKm,
            'components' => $fareComponents,
            'calculated_at' => date('c'),
            'version' => '1.0'
        ];
    }
}
