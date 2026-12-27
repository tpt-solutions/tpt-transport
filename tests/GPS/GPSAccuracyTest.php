<?php

namespace Tests\GPS;

use PHPUnit\Framework\Attributes\CoversNothing;

use PHPUnit\Framework\TestCase;
use Tests\Integration\TestHelper;

/**
 * GPS coordinate validation and accuracy handling, through the trip endpoints.
 *
 * Coordinates are checked by TPT\Core\Geo::point when a trip starts. Accuracy is checked by
 * GPSSpoofingDetector on each location update. Features without an endpoint (proximity, geofence,
 * route deviation, fare from GPS, anonymisation, accuracy trend) are not tested here until they exist.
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
     * Valid coordinates start a trip, invalid ones are rejected with 422.
     */
    public function testGPSCoordinateValidation()
    {
        $validCoordinates = [
            ['lat' => 40.7128, 'lng' => -74.0060],  // New York
            ['lat' => 51.5074, 'lng' => -0.1278],   // London
            ['lat' => -33.8688, 'lng' => 151.2093], // Sydney
            ['lat' => 0.0, 'lng' => 0.0],           // Null Island
        ];

        foreach ($validCoordinates as $coord) {
            $start = $this->testHelper->makeRequest('POST', '/trip/start', [
                'start_location' => $coord,
                'checkin_method' => 'manual',
            ], $this->testToken);
            $this->assertEquals(201, $start['status'], 'Valid start rejected: ' . json_encode($coord) . ' ' . $start['raw_response']);

            // Close the trip so the next start is allowed
            $end = $this->testHelper->makeRequest('PUT', '/trip/end', [
                'end_location' => $coord,
            ], $this->testToken);
            $this->assertEquals(200, $end['status'], $end['raw_response']);
        }

        $invalidCoordinates = [
            ['lat' => 91, 'lng' => -74.0060],          // latitude > 90
            ['lat' => -91, 'lng' => -74.0060],         // latitude < -90
            ['lat' => 40.7128, 'lng' => 181],          // longitude > 180
            ['lat' => 40.7128, 'lng' => -181],         // longitude < -180
            ['lat' => 'invalid', 'lng' => -74.0060],   // non-numeric latitude
            ['lat' => 40.7128, 'lng' => 'invalid'],    // non-numeric longitude
        ];

        foreach ($invalidCoordinates as $coord) {
            $response = $this->testHelper->makeRequest('POST', '/trip/start', [
                'start_location' => $coord,
                'checkin_method' => 'manual',
            ], $this->testToken);
            $this->assertEquals(422, $response['status'], 'Invalid start accepted: ' . json_encode($coord));
            $this->assertArrayHasKey('errors', $response['data']);
        }
    }

    /**
     * A trip is active from start until end; current() reports it and then nothing.
     */
    public function testTripLifecycleTracksActiveTrip()
    {
        $this->testHelper->createTestTrip($this->testUser['user']['id']);

        $current = $this->testHelper->makeRequest('GET', '/trip/current', [], $this->testToken);
        $this->assertEquals(200, $current['status'], $current['raw_response']);
        $this->assertArrayHasKey('trip', $current['data']);

        $end = $this->testHelper->makeRequest('PUT', '/trip/end', [
            'end_location' => ['lat' => 40.7128, 'lng' => -74.0060],
        ], $this->testToken);
        $this->assertEquals(200, $end['status'], $end['raw_response']);

        // With no active trip, current() answers 200 with a null trip
        $afterEnd = $this->testHelper->makeRequest('GET', '/trip/current', [], $this->testToken);
        $this->assertEquals(200, $afterEnd['status'], $afterEnd['raw_response']);
        $this->assertNull($afterEnd['data']['trip']);
    }

    /**
     * Accuracy between 5 m and 50 m is accepted over a series of updates with no flags.
     */
    public function testGoodAccuracyOverTimeIsAccepted()
    {
        $this->testHelper->createTestTrip($this->testUser['user']['id']);

        foreach ([5, 8, 15, 25, 50] as $accuracy) {
            $response = $this->testHelper->sendTripLocation($this->testToken, 40.7128, -74.0060, $accuracy, 0);

            $this->assertEquals(200, $response['status'], $response['raw_response']);
            $this->assertTrue($response['data']['analysis']['isValid']);
            $this->assertNotContains('poor_accuracy', $response['data']['analysis']['flags']);
        }
    }

    /**
     * Accuracy above 100 m is flagged as poor but the update is still accepted.
     */
    public function testPoorAccuracyIsFlaggedButAccepted()
    {
        $this->testHelper->createTestTrip($this->testUser['user']['id']);

        $response = $this->testHelper->sendTripLocation($this->testToken, 40.7128, -74.0060, 150, 0);

        $this->assertEquals(200, $response['status'], $response['raw_response']);
        $this->assertTrue($response['data']['analysis']['isValid']);
        $this->assertContains('poor_accuracy', $response['data']['analysis']['flags']);
    }

    /**
     * Non-numeric accuracy is a validation error.
     */
    public function testNonNumericAccuracyIsRejected()
    {
        $this->testHelper->createTestTrip($this->testUser['user']['id']);

        $response = $this->testHelper->makeRequest('PUT', '/trip/update-location', [
            'location' => ['lat' => 40.7128, 'lng' => -74.0060],
            'accuracy' => 'precise',
        ], $this->testToken);

        $this->assertEquals(422, $response['status'], $response['raw_response']);
    }
}
