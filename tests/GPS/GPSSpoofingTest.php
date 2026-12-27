<?php

namespace Tests\GPS;

use PHPUnit\Framework\Attributes\CoversNothing;

use PHPUnit\Framework\TestCase;
use Tests\Integration\TestHelper;

/**
 * GPS Spoofing Detection Tests
 * Tests various spoofing detection mechanisms and edge cases
 */
#[CoversNothing]
class GPSSpoofingTest extends TestCase
{
    private $testHelper;
    private $testUser;
    private $testToken;

    protected function setUp(): void
    {
        $this->testHelper = new TestHelper();
        $this->testUser = $this->testHelper->createTestUser();
        $this->testToken = $this->testUser['token'];
    }

    protected function tearDown(): void
    {
        $this->testHelper->cleanup();
    }

    /**
     * Test impossible speed detection
     */
    public function testImpossibleSpeedDetection()
    {
        $trip = $this->testHelper->createTestTrip($this->testUser['user']['id']);

        // Normal speed update
        $normalUpdate = [
            'location' => [
                'lat' => 40.7128,
                'lng' => -74.0060,
                'accuracy' => 10
            ],
            'speed' => 2.5, // 9 km/h - walking speed
            'timestamp' => time()
        ];

        $response = $this->testHelper->makeRequest('PUT', '/trips/' . $trip['trip']['id'] . '/location', $normalUpdate, $this->testToken);
        $this->assertEquals(200, $response['status']);
        $this->assertFalse($response['data']['spoofing_detected']);

        // Impossible speed update
        $impossibleUpdate = [
            'location' => [
                'lat' => 40.7128,
                'lng' => -74.0060,
                'accuracy' => 10
            ],
            'speed' => 300, // 1080 km/h - impossible for ground transport
            'timestamp' => time() + 1
        ];

        $response = $this->testHelper->makeRequest('PUT', '/trips/' . $trip['trip']['id'] . '/location', $impossibleUpdate, $this->testToken);
        $this->assertEquals(200, $response['status']);
        $this->assertTrue($response['data']['spoofing_detected']);
        $this->assertContains('impossible_speed', $response['data']['spoofing_reasons']);
    }

    /**
     * Test teleportation detection
     */
    public function testTeleportationDetection()
    {
        $trip = $this->testHelper->createTestTrip($this->testUser['user']['id']);

        // First location update
        $firstUpdate = [
            'location' => [
                'lat' => 40.7128,
                'lng' => -74.0060,
                'accuracy' => 10
            ],
            'speed' => 0,
            'timestamp' => time()
        ];

        $this->testHelper->makeRequest('PUT', '/trips/' . $trip['trip']['id'] . '/location', $firstUpdate, $this->testToken);

        // Teleportation attempt (same timestamp, different location)
        $teleportUpdate = [
            'location' => [
                'lat' => 40.7228, // 1km away
                'lng' => -74.0160,
                'accuracy' => 10
            ],
            'speed' => 0,
            'timestamp' => time() // Same timestamp
        ];

        $response = $this->testHelper->makeRequest('PUT', '/trips/' . $trip['trip']['id'] . '/location', $teleportUpdate, $this->testToken);
        $this->assertEquals(200, $response['status']);
        $this->assertTrue($response['data']['spoofing_detected']);
        $this->assertContains('teleportation', $response['data']['spoofing_reasons']);
    }

    /**
     * Test location consistency over time
     */
    public function testLocationConsistencyOverTime()
    {
        $trip = $this->testHelper->createTestTrip($this->testUser['user']['id']);

        $baseTime = time();
        $locations = [
            ['lat' => 40.7128, 'lng' => -74.0060, 'timestamp' => $baseTime],
            ['lat' => 40.7129, 'lng' => -74.0061, 'timestamp' => $baseTime + 10], // 10 seconds later
            ['lat' => 40.7130, 'lng' => -74.0062, 'timestamp' => $baseTime + 20], // 20 seconds later
            ['lat' => 40.7131, 'lng' => -74.0063, 'timestamp' => $baseTime + 30], // 30 seconds later
        ];

        // Submit consistent locations
        foreach ($locations as $location) {
            $update = [
                'location' => [
                    'lat' => $location['lat'],
                    'lng' => $location['lng'],
                    'accuracy' => 10
                ],
                'speed' => 1.4, // ~5 km/h walking speed
                'timestamp' => $location['timestamp']
            ];

            $response = $this->testHelper->makeRequest('PUT', '/trips/' . $trip['trip']['id'] . '/location', $update, $this->testToken);
            $this->assertEquals(200, $response['status']);
            $this->assertFalse($response['data']['spoofing_detected']);
        }

        // Now submit inconsistent location (too far in too short time)
        $inconsistentUpdate = [
            'location' => [
                'lat' => 40.7228, // 1km away
                'lng' => -74.0160,
                'accuracy' => 10
            ],
            'speed' => 1.4,
            'timestamp' => $baseTime + 31 // Only 1 second later
        ];

        $response = $this->testHelper->makeRequest('PUT', '/trips/' . $trip['trip']['id'] . '/location', $inconsistentUpdate, $this->testToken);
        $this->assertEquals(200, $response['status']);
        $this->assertTrue($response['data']['spoofing_detected']);
        $this->assertContains('inconsistent_movement', $response['data']['spoofing_reasons']);
    }

    /**
     * Test GPS accuracy degradation detection
     */
    public function testGPSAccuracyDegradationDetection()
    {
        $trip = $this->testHelper->createTestTrip($this->testUser['user']['id']);

        // Start with good accuracy
        $goodAccuracyUpdate = [
            'location' => [
                'lat' => 40.7128,
                'lng' => -74.0060,
                'accuracy' => 5 // Excellent accuracy
            ],
            'speed' => 0,
            'timestamp' => time()
        ];

        $response = $this->testHelper->makeRequest('PUT', '/trips/' . $trip['trip']['id'] . '/location', $goodAccuracyUpdate, $this->testToken);
        $this->assertEquals(200, $response['status']);
        $this->assertFalse($response['data']['spoofing_detected']);

        // Sudden accuracy degradation (suspicious)
        $poorAccuracyUpdate = [
            'location' => [
                'lat' => 40.7128,
                'lng' => -74.0060,
                'accuracy' => 500 // Very poor accuracy
            ],
            'speed' => 0,
            'timestamp' => time() + 1
        ];

        $response = $this->testHelper->makeRequest('PUT', '/trips/' . $trip['trip']['id'] . '/location', $poorAccuracyUpdate, $this->testToken);
        $this->assertEquals(200, $response['status']);
        $this->assertTrue($response['data']['spoofing_detected']);
        $this->assertContains('accuracy_degradation', $response['data']['spoofing_reasons']);
    }

    /**
     * Test device fingerprint consistency
     */
    public function testDeviceFingerprintConsistency()
    {
        $trip = $this->testHelper->createTestTrip($this->testUser['user']['id']);

        // First update with device fingerprint
        $firstUpdate = [
            'location' => [
                'lat' => 40.7128,
                'lng' => -74.0060,
                'accuracy' => 10
            ],
            'speed' => 0,
            'timestamp' => time(),
            'device_fingerprint' => 'device123'
        ];

        $response = $this->testHelper->makeRequest('PUT', '/trips/' . $trip['trip']['id'] . '/location', $firstUpdate, $this->testToken);
        $this->assertEquals(200, $response['status']);
        $this->assertFalse($response['data']['spoofing_detected']);

        // Second update with different device fingerprint (suspicious)
        $secondUpdate = [
            'location' => [
                'lat' => 40.7129,
                'lng' => -74.0061,
                'accuracy' => 10
            ],
            'speed' => 1.4,
            'timestamp' => time() + 10,
            'device_fingerprint' => 'device456' // Different device
        ];

        $response = $this->testHelper->makeRequest('PUT', '/trips/' . $trip['trip']['id'] . '/location', $secondUpdate, $this->testToken);
        $this->assertEquals(200, $response['status']);
        $this->assertTrue($response['data']['spoofing_detected']);
        $this->assertContains('device_fingerprint_mismatch', $response['data']['spoofing_reasons']);
    }

    /**
     * Test altitude consistency
     */
    public function testAltitudeConsistency()
    {
        $trip = $this->testHelper->createTestTrip($this->testUser['user']['id']);

        // Ground level location
        $groundUpdate = [
            'location' => [
                'lat' => 40.7128,
                'lng' => -74.0060,
                'accuracy' => 10,
                'altitude' => 10 // 10 meters above sea level
            ],
            'speed' => 0,
            'timestamp' => time()
        ];

        $response = $this->testHelper->makeRequest('PUT', '/trips/' . $trip['trip']['id'] . '/location', $groundUpdate, $this->testToken);
        $this->assertEquals(200, $response['status']);
        $this->assertFalse($response['data']['spoofing_detected']);

        // Impossible altitude change (flying)
        $flyingUpdate = [
            'location' => [
                'lat' => 40.7129,
                'lng' => -74.0061,
                'accuracy' => 10,
                'altitude' => 10000 // 10km up (impossible)
            ],
            'speed' => 50,
            'timestamp' => time() + 10
        ];

        $response = $this->testHelper->makeRequest('PUT', '/trips/' . $trip['trip']['id'] . '/location', $flyingUpdate, $this->testToken);
        $this->assertEquals(200, $response['status']);
        $this->assertTrue($response['data']['spoofing_detected']);
        $this->assertContains('impossible_altitude_change', $response['data']['spoofing_reasons']);
    }

    /**
     * Test time manipulation detection
     */
    public function testTimeManipulationDetection()
    {
        $trip = $this->testHelper->createTestTrip($this->testUser['user']['id']);

        // Normal time progression
        $firstUpdate = [
            'location' => [
                'lat' => 40.7128,
                'lng' => -74.0060,
                'accuracy' => 10
            ],
            'speed' => 0,
            'timestamp' => time()
        ];

        $this->testHelper->makeRequest('PUT', '/trips/' . $trip['trip']['id'] . '/location', $firstUpdate, $this->testToken);

        // Time going backwards (suspicious)
        $timeTravelUpdate = [
            'location' => [
                'lat' => 40.7129,
                'lng' => -74.0061,
                'accuracy' => 10
            ],
            'speed' => 1.4,
            'timestamp' => time() - 100 // Time going backwards
        ];

        $response = $this->testHelper->makeRequest('PUT', '/trips/' . $trip['trip']['id'] . '/location', $timeTravelUpdate, $this->testToken);
        $this->assertEquals(200, $response['status']);
        $this->assertTrue($response['data']['spoofing_detected']);
        $this->assertContains('time_manipulation', $response['data']['spoofing_reasons']);
    }

    /**
     * Test coordinate rounding detection
     */
    public function testCoordinateRoundingDetection()
    {
        $trip = $this->testHelper->createTestTrip($this->testUser['user']['id']);

        // Precise coordinates
        $preciseUpdate = [
            'location' => [
                'lat' => 40.712845,
                'lng' => -74.006012,
                'accuracy' => 10
            ],
            'speed' => 0,
            'timestamp' => time()
        ];

        $response = $this->testHelper->makeRequest('PUT', '/trips/' . $trip['trip']['id'] . '/location', $preciseUpdate, $this->testToken);
        $this->assertEquals(200, $response['status']);
        $this->assertFalse($response['data']['spoofing_detected']);

        // Rounded coordinates (suspicious pattern)
        $roundedUpdate = [
            'location' => [
                'lat' => 40.713000, // Rounded to 3 decimal places
                'lng' => -74.006000,
                'accuracy' => 10
            ],
            'speed' => 1.4,
            'timestamp' => time() + 10
        ];

        $response = $this->testHelper->makeRequest('PUT', '/trips/' . $trip['trip']['id'] . '/location', $roundedUpdate, $this->testToken);
        $this->assertEquals(200, $response['status']);
        $this->assertTrue($response['data']['spoofing_detected']);
        $this->assertContains('suspicious_coordinate_pattern', $response['data']['spoofing_reasons']);
    }

    /**
     * Test network-based location spoofing detection
     */
    public function testNetworkBasedSpoofingDetection()
    {
        $trip = $this->testHelper->createTestTrip($this->testUser['user']['id']);

        // GPS-based location
        $gpsUpdate = [
            'location' => [
                'lat' => 40.7128,
                'lng' => -74.0060,
                'accuracy' => 10,
                'source' => 'gps'
            ],
            'speed' => 0,
            'timestamp' => time()
        ];

        $response = $this->testHelper->makeRequest('PUT', '/trips/' . $trip['trip']['id'] . '/location', $gpsUpdate, $this->testToken);
        $this->assertEquals(200, $response['status']);
        $this->assertFalse($response['data']['spoofing_detected']);

        // Network-based location with GPS accuracy (suspicious)
        $networkUpdate = [
            'location' => [
                'lat' => 40.7129,
                'lng' => -74.0061,
                'accuracy' => 5, // GPS-level accuracy from network
                'source' => 'network'
            ],
            'speed' => 1.4,
            'timestamp' => time() + 10
        ];

        $response = $this->testHelper->makeRequest('PUT', '/trips/' . $trip['trip']['id'] . '/location', $networkUpdate, $this->testToken);
        $this->assertEquals(200, $response['status']);
        $this->assertTrue($response['data']['spoofing_detected']);
        $this->assertContains('inconsistent_location_source', $response['data']['spoofing_reasons']);
    }

    /**
     * Test multi-device spoofing detection
     */
    public function testMultiDeviceSpoofingDetection()
    {
        $trip = $this->testHelper->createTestTrip($this->testUser['user']['id']);

        // Location from phone
        $phoneUpdate = [
            'location' => [
                'lat' => 40.7128,
                'lng' => -74.0060,
                'accuracy' => 10
            ],
            'speed' => 0,
            'timestamp' => time(),
            'device_type' => 'phone'
        ];

        $this->testHelper->makeRequest('PUT', '/trips/' . $trip['trip']['id'] . '/location', $phoneUpdate, $this->testToken);

        // Simultaneous location from watch (should be flagged)
        $watchUpdate = [
            'location' => [
                'lat' => 40.7228, // Different location
                'lng' => -74.0160,
                'accuracy' => 15
            ],
            'speed' => 0,
            'timestamp' => time(), // Same timestamp
            'device_type' => 'watch'
        ];

        $response = $this->testHelper->makeRequest('PUT', '/trips/' . $trip['trip']['id'] . '/location', $watchUpdate, $this->testToken);
        $this->assertEquals(200, $response['status']);
        $this->assertTrue($response['data']['spoofing_detected']);
        $this->assertContains('multi_device_inconsistency', $response['data']['spoofing_reasons']);
    }

    /**
     * Test spoofing confidence scoring
     */
    public function testSpoofingConfidenceScoring()
    {
        $trip = $this->testHelper->createTestTrip($this->testUser['user']['id']);

        // Multiple suspicious indicators
        $suspiciousUpdate = [
            'location' => [
                'lat' => 40.7128,
                'lng' => -74.0060,
                'accuracy' => 500 // Poor accuracy
            ],
            'speed' => 200, // Impossible speed
            'timestamp' => time(),
            'device_fingerprint' => 'suspicious123'
        ];

        $response = $this->testHelper->makeRequest('PUT', '/trips/' . $trip['trip']['id'] . '/location', $suspiciousUpdate, $this->testToken);
        $this->assertEquals(200, $response['status']);
        $this->assertTrue($response['data']['spoofing_detected']);
        $this->assertArrayHasKey('spoofing_confidence', $response['data']);
        $this->assertGreaterThan(0.8, $response['data']['spoofing_confidence']); // High confidence
    }

    /**
     * Test legitimate edge cases (should not be flagged as spoofing)
     */
    public function testLegitimateEdgeCases()
    {
        $trip = $this->testHelper->createTestTrip($this->testUser['user']['id']);

        $legitimateCases = [
            [
                'description' => 'GPS signal recovery after tunnel',
                'location' => ['lat' => 40.7128, 'lng' => -74.0060, 'accuracy' => 150], // Poor accuracy
                'speed' => 0,
                'timestamp' => time()
            ],
            [
                'description' => 'High-speed train',
                'location' => ['lat' => 40.7128, 'lng' => -74.0060, 'accuracy' => 10],
                'speed' => 80, // 288 km/h - possible for high-speed rail
                'timestamp' => time()
            ],
            [
                'description' => 'Mountainous terrain',
                'location' => ['lat' => 40.7128, 'lng' => -74.0060, 'accuracy' => 50],
                'speed' => 0,
                'timestamp' => time()
            ]
        ];

        foreach ($legitimateCases as $case) {
            $update = [
                'location' => [
                    'lat' => $case['location']['lat'],
                    'lng' => $case['location']['lng'],
                    'accuracy' => $case['location']['accuracy']
                ],
                'speed' => $case['speed'],
                'timestamp' => $case['timestamp']
            ];

            $response = $this->testHelper->makeRequest('PUT', '/trips/' . $trip['trip']['id'] . '/location', $update, $this->testToken);
            $this->assertEquals(200, $response['status']);
            $this->assertFalse($response['data']['spoofing_detected'], 'Legitimate case should not be flagged: ' . $case['description']);
        }
    }
}
