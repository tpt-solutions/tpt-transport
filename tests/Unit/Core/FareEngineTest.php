<?php

namespace Tests\Unit\Core;

use PHPUnit\Framework\TestCase;
use TPT\Core\FareEngine;

/**
 * @covers \TPT\Core\FareEngine
 */
class FareEngineTest extends TestCase
{
    private FareEngine $fareEngine;

    protected function setUp(): void
    {
        $this->fareEngine = new FareEngine();
    }

    public function testCalculateDistanceBasedFare()
    {
        $distance = 10.5; // 10.5 km
        $baseFare = 2.50;
        $perKmRate = 1.20;

        $fare = $this->fareEngine->calculateDistanceBasedFare($distance, $baseFare, $perKmRate);

        // Expected: 2.50 + (10.5 * 1.20) = 15.10
        $this->assertEquals(15.10, $fare);
    }

    public function testCalculateTimeBasedFare()
    {
        $duration = 45; // 45 minutes
        $baseFare = 3.00;
        $perMinuteRate = 0.25;

        $fare = $this->fareEngine->calculateTimeBasedFare($duration, $baseFare, $perMinuteRate);

        // Expected: 3.00 + (45 * 0.25) = 14.25
        $this->assertEquals(14.25, $fare);
    }

    public function testCalculateZoneBasedFare()
    {
        $zones = 3;
        $baseFare = 2.00;
        $perZoneRate = 1.50;

        $fare = $this->fareEngine->calculateZoneBasedFare($zones, $baseFare, $perZoneRate);

        // Expected: 2.00 + (3 * 1.50) = 6.50
        $this->assertEquals(6.50, $fare);
    }

    public function testApplyDiscountPercentage()
    {
        $originalFare = 20.00;
        $discountPercentage = 15; // 15%

        $discountedFare = $this->fareEngine->applyDiscount($originalFare, $discountPercentage);

        // Expected: 20.00 * (1 - 0.15) = 17.00
        $this->assertEquals(17.00, $discountedFare);
    }

    public function testApplyDiscountFixedAmount()
    {
        $originalFare = 25.00;
        $discountAmount = 5.00;

        $discountedFare = $this->fareEngine->applyDiscount($originalFare, $discountAmount, 'fixed');

        // Expected: 25.00 - 5.00 = 20.00
        $this->assertEquals(20.00, $discountedFare);
    }

    public function testApplyMinimumFare()
    {
        $calculatedFare = 1.50;
        $minimumFare = 3.00;

        $finalFare = $this->fareEngine->applyMinimumFare($calculatedFare, $minimumFare);

        $this->assertEquals(3.00, $finalFare);
    }

    public function testApplyMaximumFare()
    {
        $calculatedFare = 50.00;
        $maximumFare = 25.00;

        $finalFare = $this->fareEngine->applyMaximumFare($calculatedFare, $maximumFare);

        $this->assertEquals(25.00, $finalFare);
    }

    public function testCalculateComplexFare()
    {
        $params = [
            'distance' => 8.5,
            'duration' => 30,
            'zones' => 2,
            'base_fare' => 2.50,
            'per_km_rate' => 1.00,
            'per_minute_rate' => 0.20,
            'per_zone_rate' => 1.25,
            'minimum_fare' => 5.00,
            'maximum_fare' => 50.00,
            'discount_percentage' => 10
        ];

        $fare = $this->fareEngine->calculateComplexFare($params);

        // Distance fare: 2.50 + (8.5 * 1.00) = 11.00
        // Time fare: 30 * 0.20 = 6.00
        // Zone fare: 2 * 1.25 = 2.50
        // Total before min/max: 11.00 + 6.00 + 2.50 = 19.50
        // After discount: 19.50 * 0.90 = 17.55
        // Final (within min/max): 17.55

        $this->assertEquals(17.55, $fare);
    }

    public function testCalculateComplexFareWithMinimum()
    {
        $params = [
            'distance' => 1.0,
            'duration' => 5,
            'zones' => 1,
            'base_fare' => 1.00,
            'per_km_rate' => 0.50,
            'per_minute_rate' => 0.10,
            'per_zone_rate' => 0.50,
            'minimum_fare' => 5.00,
            'maximum_fare' => 50.00,
            'discount_percentage' => 0
        ];

        $fare = $this->fareEngine->calculateComplexFare($params);

        // Distance fare: 1.00 + (1.0 * 0.50) = 1.50
        // Time fare: 5 * 0.10 = 0.50
        // Zone fare: 1 * 0.50 = 0.50
        // Total: 2.50 (below minimum of 5.00)

        $this->assertEquals(5.00, $fare);
    }

    public function testCalculateComplexFareWithMaximum()
    {
        $params = [
            'distance' => 100.0,
            'duration' => 200,
            'zones' => 10,
            'base_fare' => 5.00,
            'per_km_rate' => 2.00,
            'per_minute_rate' => 1.00,
            'per_zone_rate' => 5.00,
            'minimum_fare' => 1.00,
            'maximum_fare' => 100.00,
            'discount_percentage' => 0
        ];

        $fare = $this->fareEngine->calculateComplexFare($params);

        // Distance fare: 5.00 + (100.0 * 2.00) = 205.00
        // Time fare: 200 * 1.00 = 200.00
        // Zone fare: 10 * 5.00 = 50.00
        // Total: 455.00 (above maximum of 100.00)

        $this->assertEquals(100.00, $fare);
    }

    public function testCalculateFareWithUserCategoryDiscount()
    {
        $params = [
            'distance' => 5.0,
            'base_fare' => 2.50,
            'per_km_rate' => 1.00,
            'user_category' => 'student',
            'category_discounts' => [
                'student' => 20, // 20% discount
                'senior' => 30,
                'child' => 50
            ]
        ];

        $fare = $this->fareEngine->calculateFareWithDiscounts($params);

        // Base fare: 2.50 + (5.0 * 1.00) = 7.50
        // Student discount: 7.50 * 0.80 = 6.00

        $this->assertEquals(6.00, $fare);
    }

    public function testCalculateFareWithTimeBasedDiscount()
    {
        $params = [
            'distance' => 5.0,
            'base_fare' => 2.50,
            'per_km_rate' => 1.00,
            'current_hour' => 10, // 10 AM
            'time_discounts' => [
                ['start_hour' => 9, 'end_hour' => 11, 'discount_percentage' => 15],
                ['start_hour' => 18, 'end_hour' => 20, 'discount_percentage' => 10]
            ]
        ];

        $fare = $this->fareEngine->calculateFareWithDiscounts($params);

        // Base fare: 2.50 + (5.0 * 1.00) = 7.50
        // Time discount (10 AM): 7.50 * 0.85 = 6.375

        $this->assertEquals(6.375, $fare);
    }

    public function testCalculateFareWithMultipleDiscounts()
    {
        $params = [
            'distance' => 5.0,
            'base_fare' => 2.50,
            'per_km_rate' => 1.00,
            'user_category' => 'student',
            'current_hour' => 10,
            'category_discounts' => [
                'student' => 20
            ],
            'time_discounts' => [
                ['start_hour' => 9, 'end_hour' => 11, 'discount_percentage' => 15]
            ]
        ];

        $fare = $this->fareEngine->calculateFareWithDiscounts($params);

        // Base fare: 2.50 + (5.0 * 1.00) = 7.50
        // Student discount: 7.50 * 0.80 = 6.00
        // Time discount: 6.00 * 0.85 = 5.10
        // Note: Discounts are applied sequentially, not compounded

        $this->assertEquals(5.10, $fare);
    }
}
