<?php

namespace Tests\GPS;

use PHPUnit\Framework\Attributes\CoversNothing;

use PHPUnit\Framework\TestCase;
use Tests\Integration\TestHelper;

/**
 * GPS Accuracy and Geolocation Testing
 * Tests GPS accuracy, spoofing detection, and location-based features
 */
#[CoversNothing]
class GPSAccuracyTest extends TestCase
{
    private $testHelper;
    private $testUser;
    private $testToken;

    protected function setUp(): void
    {
        $this->testHelper = new TestHelper();

        // Create test user
        $this->testUser = $this->testHelper->createTestUser();
        $this->testToken = $this->testUser['token'];
    }

    protected function tearDown(): void
    {
        $this->testHelper->cleanup();
    }

    /**
     * Test GPS coordinate validation
     */
    public function testGPSCoordinateValidation()
    {
        // Test valid coordinates
        $validCoordinates = [
            ['lat' => 40.7128, 'lng' => -74.0060], // New York
            ['lat' => 51.5074, 'lng' => -0.1278],  // London
            ['lat' => -33.8688, 'lng' => 151.2093], // Sydney
            ['lat' => 0.0, 'lng' => 0.0],         // Null Island
        ];

        foreach ($validCoordinates as $coord) {
            $response = $this->testHelper->makeRequest('POST', '/gps/validate', $coord, $this->testToken);
            $this->assertEquals(200, $response['status']);
            $this->assertArrayHasKey('valid', $response['data']);
            $this->assertTrue($response['data']['valid']);
        }

        // Test invalid coordinates
        $invalidCoordinates = [
            ['lat' => 91, 'lng' => -74.0060],     // Invalid latitude (>90)
            ['lat' => -91, 'lng' => -74.0060],    // Invalid latitude (<-90)
            ['lat' => 40.7128, 'lng' => 181],     // Invalid longitude (>180)
            ['lat' => 40.7128, 'lng' => -181],    // Invalid longitude (<-180)
            ['lat' => 'invalid', 'lng' => -74.0060], // Non-numeric latitude
            ['lat' => 40.7128, 'lng' => 'invalid'],   // Non-numeric longitude
        ];

        foreach ($invalidCoordinates as $coord) {
            $response = $this->testHelper->makeRequest('POST', '/gps/validate', $coord, $this->testToken);
            $this->assertEquals(422, $response['status']);
            $this->assertArrayHasKey('errors', $response['data']);
        }
    }

    /**
     * Test GPS accuracy levels
     */
    public function testGPSAccuracyLevels()
    {
        $accuracyLevels = [
            ['accuracy' => 5, 'expected' => 'excellent'],
            ['accuracy' => 15, 'expected' => 'good'],
            ['accuracy' => 35, 'expected' => 'fair'],
            ['accuracy' => 75, 'expected' => 'poor'],
            ['accuracy' => 150, 'expected' => 'unusable'],
        ];

        foreach ($accuracyLevels as $level) {
            $locationData = [
                'lat' => 40.7128,
                'lng' => -74.0060,
                'accuracy' => $level['accuracy']
            ];

            $response = $this->testHelper->makeRequest('POST', '/gps/accuracy', $locationData, $this->testToken);
            $this->assertEquals(200, $response['status']);
            $this->assertArrayHasKey('accuracy_level', $response['data']);
            $this->assertEquals($level['expected'], $response['data']['accuracy_level']);
        }
    }

    /**
     * Test GPS spoofing detection
     */
    public function testGPSSpoofingDetection()
    {
        // Create a trip first
        $trip = $this->testHelper->createTestTrip($this->testUser['user']['id']);

        // Test normal location update
        $normalLocation = [
            'location' => [
                'lat' => 40.7128,
                'lng' => -74.0060,
                'accuracy' => 10
            ],
            'speed' => 0,
            'timestamp' => time()
        ];

        $response = $this->testHelper->makeRequest('PUT', '/trips/' . $trip['trip']['id'] . '/location', $normalLocation, $this->testToken);
        $this->assertEquals(200, $response['status']);
        $this->assertArrayHasKey('spoofing_detected', $response['data']);
        $this->assertFalse($response['data']['spoofing_detected']);

        // Test suspicious location update (impossible speed)
        $suspiciousLocation = [
            'location' => [
                'lat' => 40.7128,
                'lng' => -74.0060,
                'accuracy' => 10
            ],
            'speed' => 500, // 500 m/s = 1800 km/h (impossible)
            'timestamp' => time()
        ];

        $response = $this->testHelper->makeRequest('PUT', '/trips/' . $trip['trip']['id'] . '/location', $suspiciousLocation, $this->testToken);
        $this->assertEquals(200, $response['status']);
        $this->assertArrayHasKey('spoofing_detected', $response['data']);
        $this->assertTrue($response['data']['spoofing_detected']);
        $this->assertArrayHasKey('spoofing_reasons', $response['data']);
    }

    /**
     * Test proximity detection for auto-check-in
     */
    public function testProximityDetection()
    {
        // Define transport stop location
        $stopLocation = [
            'lat' => 40.7128,
            'lng' => -74.0060
        ];

        // Test various distances from stop
        $testCases = [
            ['lat' => 40.7128, 'lng' => -74.0060, 'expected' => true, 'description' => 'At stop'],
            ['lat' => 40.7129, 'lng' => -74.0061, 'expected' => true, 'description' => 'Near stop (10m)'],
            ['lat' => 40.7138, 'lng' => -74.0070, 'expected' => false, 'description' => 'Far from stop (100m)'],
            ['lat' => 40.7228, 'lng' => -74.0160, 'expected' => false, 'description' => 'Very far from stop (1km)'],
        ];

        foreach ($testCases as $testCase) {
            $proximityData = [
                'user_location' => [
                    'lat' => $testCase['lat'],
                    'lng' => $testCase['lng']
                ],
                'stop_location' => $stopLocation,
                'threshold_meters' => 50
            ];

            $response = $this->testHelper->makeRequest('POST', '/gps/proximity', $proximityData, $this->testToken);
            $this->assertEquals(200, $response['status']);
            $this->assertArrayHasKey('in_proximity', $response['data']);
            $this->assertEquals($testCase['expected'], $response['data']['in_proximity']);
        }
    }

    /**
     * Test route deviation detection
     */
    public function testRouteDeviationDetection()
    {
        // Create a trip first
        $trip = $this->testHelper->createTestTrip($this->testUser['user']['id']);

        // Define route path
        $routePath = [
            ['lat' => 40.7128, 'lng' => -74.0060],
            ['lat' => 40.7130, 'lng' => -74.0062],
            ['lat' => 40.7132, 'lng' => -74.0064],
            ['lat' => 40.7134, 'lng' => -74.0066],
        ];

        // Test location on route
        $onRouteLocation = [
            'location' => [
                'lat' => 40.7130,
                'lng' => -74.0062,
                'accuracy' => 10
            ],
            'route_path' => $routePath,
            'deviation_threshold' => 20
        ];

        $response = $this->testHelper->makeRequest('POST', '/gps/route-deviation', $onRouteLocation, $this->testToken);
        $this->assertEquals(200, $response['status']);
        $this->assertArrayHasKey('on_route', $response['data']);
        $this->assertTrue($response['data']['on_route']);

        // Test location off route
        $offRouteLocation = [
            'location' => [
                'lat' => 40.7200, // Far from route
                'lng' => -74.0100,
                'accuracy' => 10
            ],
            'route_path' => $routePath,
            'deviation_threshold' => 20
        ];

        $response = $this->testHelper->makeRequest('POST', '/gps/route-deviation', $offRouteLocation, $this->testToken);
        $this->assertEquals(200, $response['status']);
        $this->assertArrayHasKey('on_route', $response['data']);
        $this->assertFalse($response['data']['on_route']);
        $this->assertArrayHasKey('deviation_distance', $response['data']);
    }

    /**
     * Test geofencing functionality
     */
    public function testGeofencing()
    {
        // Define geofence (circular area)
        $geofence = [
            'center' => ['lat' => 40.7128, 'lng' => -74.0060],
            'radius' => 500 // 500 meters
        ];

        // Test points inside and outside geofence
        $testPoints = [
            ['lat' => 40.7128, 'lng' => -74.0060, 'expected' => true, 'description' => 'Center of geofence'],
            ['lat' => 40.7130, 'lng' => -74.0062, 'expected' => true, 'description' => 'Inside geofence'],
            ['lat' => 40.7178, 'lng' => -74.0110, 'expected' => false, 'description' => 'Outside geofence'],
            ['lat' => 40.7228, 'lng' => -74.0160, 'expected' => false, 'description' => 'Far outside geofence'],
        ];

        foreach ($testPoints as $point) {
            $geofenceData = [
                'point' => ['lat' => $point['lat'], 'lng' => $point['lng']],
                'geofence' => $geofence
            ];

            $response = $this->testHelper->makeRequest('POST', '/gps/geofence', $geofenceData, $this->testToken);
            $this->assertEquals(200, $response['status']);
            $this->assertArrayHasKey('inside_geofence', $response['data']);
            $this->assertEquals($point['expected'], $response['data']['inside_geofence']);
        }
    }

    /**
     * Test speed-based auto-check-in
     */
    public function testSpeedBasedAutoCheckIn()
    {
        $speedScenarios = [
            ['speed' => 0, 'expected' => true, 'description' => 'Stationary (should check-in)'],
            ['speed' => 5, 'expected' => true, 'description' => 'Walking speed (should check-in)'],
            ['speed' => 15, 'expected' => false, 'description' => 'Cycling speed (should not check-in)'],
            ['speed' => 30, 'expected' => false, 'description' => 'Vehicle speed (should not check-in)'],
            ['speed' => 80, 'expected' => false, 'description' => 'Highway speed (should not check-in)'],
        ];

        foreach ($speedScenarios as $scenario) {
            $speedData = [
                'speed' => $scenario['speed'],
                'location' => [
                    'lat' => 40.7128,
                    'lng' => -74.0060,
                    'accuracy' => 10
                ],
                'stop_location' => [
                    'lat' => 40.7128,
                    'lng' => -74.0060
                ]
            ];

            $response = $this->testHelper->makeRequest('POST', '/gps/auto-checkin', $speedData, $this->testToken);
            $this->assertEquals(200, $response['status']);
            $this->assertArrayHasKey('should_checkin', $response['data']);
            $this->assertEquals($scenario['expected'], $response['data']['should_checkin']);
        }
    }

    /**
     * Test GPS data consistency and validation
     */
    public function testGPSDataConsistency()
    {
        // Create multiple location updates
        $locationUpdates = [
            ['lat' => 40.7128, 'lng' => -74.0060, 'timestamp' => time()],
            ['lat' => 40.7129, 'lng' => -74.0061, 'timestamp' => time() + 10],
            ['lat' => 40.7130, 'lng' => -74.0062, 'timestamp' => time() + 20],
            ['lat' => 40.7131, 'lng' => -74.0063, 'timestamp' => time() + 30],
        ];

        $consistencyData = [
            'location_history' => $locationUpdates,
            'expected_speed_range' => [0, 50], // m/s
            'time_window' => 60 // seconds
        ];

        $response = $this->testHelper->makeRequest('POST', '/gps/consistency', $consistencyData, $this->testToken);
        $this->assertEquals(200, $response['status']);
        $this->assertArrayHasKey('consistent', $response['data']);
        $this->assertArrayHasKey('average_speed', $response['data']);
        $this->assertArrayHasKey('total_distance', $response['data']);
    }

    /**
     * Test GPS accuracy over time
     */
    public function testGPSAccuracyOverTime()
    {
        // Create a trip first
        $trip = $this->testHelper->createTestTrip($this->testUser['user']['id']);

        // Simulate location updates with varying accuracy
        $accuracyHistory = [
            ['accuracy' => 5, 'timestamp' => time()],
            ['accuracy' => 8, 'timestamp' => time() + 30],
            ['accuracy' => 15, 'timestamp' => time() + 60],
            ['accuracy' => 25, 'timestamp' => time() + 90],
            ['accuracy' => 50, 'timestamp' => time() + 120],
        ];

        foreach ($accuracyHistory as $accuracyData) {
            $locationData = [
                'location' => [
                    'lat' => 40.7128,
                    'lng' => -74.0060,
                    'accuracy' => $accuracyData['accuracy']
                ],
                'timestamp' => $accuracyData['timestamp']
            ];

            $response = $this->testHelper->makeRequest('PUT', '/trips/' . $trip['trip']['id'] . '/location', $locationData, $this->testToken);
            $this->assertEquals(200, $response['status']);
        }

        // Check accuracy trend
        $accuracyTrendData = [
            'trip_id' => $trip['trip']['id'],
            'time_window' => 180 // 3 minutes
        ];

        $response = $this->testHelper->makeRequest('GET', '/trips/' . $trip['trip']['id'] . '/accuracy-trend', [], $this->testToken);
        $this->assertEquals(200, $response['status']);
        $this->assertArrayHasKey('accuracy_trend', $response['data']);
        $this->assertArrayHasKey('average_accuracy', $response['data']);
        $this->assertArrayHasKey('accuracy_degradation', $response['data']);
    }

    /**
     * Test GPS-based fare calculation
     */
    public function testGPSBasedFareCalculation()
    {
        $fareCalculationData = [
            'start_location' => [
                'lat' => 40.7128,
                'lng' => -74.0060
            ],
            'end_location' => [
                'lat' => 40.7589,
                'lng' => -73.9851
            ],
            'distance_km' => 8.5,
            'duration_minutes' => 25,
            'transport_type' => 'bus'
        ];

        $response = $this->testHelper->makeRequest('POST', '/gps/fare-calculation', $fareCalculationData, $this->testToken);
        $this->assertEquals(200, $response['status']);
        $this->assertArrayHasKey('fare', $response['data']);
        $this->assertArrayHasKey('breakdown', $response['data']);
        $this->assertArrayHasKey('distance_fare', $response['data']['breakdown']);
        $this->assertArrayHasKey('time_fare', $response['data']['breakdown']);
    }

    /**
     * Test GPS data anonymization for crowdsourced features
     */
    public function testGPSDataAnonymization()
    {
        $originalLocation = [
            'lat' => 40.712845,
            'lng' => -74.006012,
            'accuracy' => 5
        ];

        $anonymizationData = [
            'location' => $originalLocation,
            'privacy_level' => 'medium'
        ];

        $response = $this->testHelper->makeRequest('POST', '/gps/anonymize', $anonymizationData, $this->testToken);
        $this->assertEquals(200, $response['status']);
        $this->assertArrayHasKey('anonymized_location', $response['data']);

        $anonymized = $response['data']['anonymized_location'];

        // Check that location is anonymized (coordinates should be different but close)
        $this->assertNotEquals($originalLocation['lat'], $anonymized['lat']);
        $this->assertNotEquals($originalLocation['lng'], $anonymized['lng']);

        // Check that anonymized location is still reasonably close (within 100m)
        $distance = $this->calculateDistance($originalLocation['lat'], $originalLocation['lng'], $anonymized['lat'], $anonymized['lng']);
        $this->assertLessThan(100, $distance, 'Anonymized location should be within 100 meters of original');
    }

    /**
     * Test GPS-based route optimization
     */
    public function testGPSRouteOptimization()
    {
        $routeData = [
            'waypoints' => [
                ['lat' => 40.7128, 'lng' => -74.0060],
                ['lat' => 40.7130, 'lng' => -74.0062],
                ['lat' => 40.7132, 'lng' => -74.0064],
                ['lat' => 40.7134, 'lng' => -74.0066],
                ['lat' => 40.7136, 'lng' => -74.0068],
            ],
            'current_location' => [
                'lat' => 40.7129,
                'lng' => -74.0061
            ],
            'destination' => [
                'lat' => 40.7136,
                'lng' => -74.0068
            ]
        ];

        $response = $this->testHelper->makeRequest('POST', '/gps/route-optimize', $routeData, $this->testToken);
        $this->assertEquals(200, $response['status']);
        $this->assertArrayHasKey('optimized_route', $response['data']);
        $this->assertArrayHasKey('estimated_time', $response['data']);
        $this->assertArrayHasKey('distance_savings', $response['data']);
    }

    /**
     * Test GPS accuracy validation for different device types
     */
    public function testGPSAccuracyByDeviceType()
    {
        $deviceTypes = [
            'smartphone' => ['expected_accuracy' => 15, 'description' => 'Smartphone GPS'],
            'tablet' => ['expected_accuracy' => 20, 'description' => 'Tablet GPS'],
            'smartwatch' => ['expected_accuracy' => 25, 'description' => 'Smartwatch GPS'],
            'vehicle_gps' => ['expected_accuracy' => 5, 'description' => 'Vehicle GPS'],
        ];

        foreach ($deviceTypes as $deviceType => $config) {
            $accuracyData = [
                'device_type' => $deviceType,
                'measured_accuracy' => $config['expected_accuracy'],
                'location' => [
                    'lat' => 40.7128,
                    'lng' => -74.0060
                ]
            ];

            $response = $this->testHelper->makeRequest('POST', '/gps/device-accuracy', $accuracyData, $this->testToken);
            $this->assertEquals(200, $response['status']);
            $this->assertArrayHasKey('accuracy_rating', $response['data']);
            $this->assertArrayHasKey('recommended_settings', $response['data']);
        }
    }

    /**
     * Helper method to calculate distance between two GPS coordinates
     */
    private function calculateDistance($lat1, $lng1, $lat2, $lng2)
    {
        $earthRadius = 6371000; // meters

        $latDelta = deg2rad($lat2 - $lat1);
        $lngDelta = deg2rad($lng2 - $lng1);

        $a = sin($latDelta / 2) * sin($latDelta / 2) +
             cos(deg2rad($lat1)) * cos(deg2rad($lat2)) *
             sin($lngDelta / 2) * sin($lngDelta / 2);

        $c = 2 * atan2(sqrt($a), sqrt(1 - $a));

        return $earthRadius * $c;
    }
}
