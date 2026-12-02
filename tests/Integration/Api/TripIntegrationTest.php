<?php

namespace Tests\Integration\Api;

use PHPUnit\Framework\TestCase;
use Tests\Integration\TestHelper;

/**
 * Integration tests for Trip API endpoints
 */
class TripIntegrationTest extends TestCase
{
    private $testHelper;
    private $testUser;
    private $testToken;

    protected function setUp(): void
    {
        // Skipped, not deleted: written against REST paths (/trips, /trips/{id}) the app does not expose; rewrite against /api/trip/{action} (todo.md, integration triage).
        $this->markTestSkipped('written against REST paths (/trips, /trips/{id}) the app does not expose; rewrite against /api/trip/{action}');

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
     * Test creating a new trip
     */
    public function testCreateTrip()
    {
        $tripData = [
            'start_location' => [
                'lat' => 40.7128,
                'lng' => -74.0060
            ],
            'route_id' => 1,
            'transport_type' => 'bus'
        ];

        $response = $this->testHelper->makeRequest('POST', '/trips', $tripData, $this->testToken);

        $this->assertEquals(201, $response['status']);
        $this->assertArrayHasKey('trip', $response['data']);
        $this->assertEquals($this->testUser['user']['id'], $response['data']['trip']['user_id']);
        $this->assertEquals('active', $response['data']['trip']['status']);
        $this->assertArrayHasKey('qr_code', $response['data']);
    }

    /**
     * Test getting user trips
     */
    public function testGetUserTrips()
    {
        // Create a test trip first
        $this->testHelper->createTestTrip($this->testUser['user']['id']);

        $response = $this->testHelper->makeRequest('GET', '/trips', [], $this->testToken);

        $this->assertEquals(200, $response['status']);
        $this->assertArrayHasKey('trips', $response['data']);
        $this->assertIsArray($response['data']['trips']);
        $this->assertGreaterThan(0, count($response['data']['trips']));
    }

    /**
     * Test getting specific trip by ID
     */
    public function testGetTripById()
    {
        // Create a test trip first
        $trip = $this->testHelper->createTestTrip($this->testUser['user']['id']);

        $response = $this->testHelper->makeRequest('GET', '/trips/' . $trip['trip']['id'], [], $this->testToken);

        $this->assertEquals(200, $response['status']);
        $this->assertArrayHasKey('trip', $response['data']);
        $this->assertEquals($trip['trip']['id'], $response['data']['trip']['id']);
    }

    /**
     * Test completing a trip
     */
    public function testCompleteTrip()
    {
        // Create a test trip first
        $trip = $this->testHelper->createTestTrip($this->testUser['user']['id']);

        $completionData = [
            'end_location' => [
                'lat' => 40.7589,
                'lng' => -73.9851
            ],
            'checkout_method' => 'qr_code'
        ];

        $response = $this->testHelper->makeRequest('PUT', '/trips/' . $trip['trip']['id'] . '/complete', $completionData, $this->testToken);

        $this->assertEquals(200, $response['status']);
        $this->assertArrayHasKey('trip', $response['data']);
        $this->assertEquals('completed', $response['data']['trip']['status']);
        $this->assertArrayHasKey('fare_amount', $response['data']['trip']);
    }

    /**
     * Test trip validation
     */
    public function testTripValidation()
    {
        $invalidTripData = [
            'start_location' => [
                'lat' => 91, // Invalid latitude
                'lng' => -74.0060
            ],
            'route_id' => 1,
            'transport_type' => 'invalid_type'
        ];

        $response = $this->testHelper->makeRequest('POST', '/trips', $invalidTripData, $this->testToken);

        $this->assertEquals(422, $response['status']);
        $this->assertArrayHasKey('errors', $response['data']);
    }

    /**
     * Test accessing another user's trip (should fail)
     */
    public function testAccessAnotherUserTrip()
    {
        // Create another user
        $otherUser = $this->testHelper->createTestUser([
            'email' => 'other.user.' . time() . '@example.com'
        ]);

        // Create trip for other user
        $trip = $this->testHelper->createTestTrip($otherUser['user']['id']);

        // Try to access it with our test user's token
        $response = $this->testHelper->makeRequest('GET', '/trips/' . $trip['trip']['id'], [], $this->testToken);

        $this->assertEquals(403, $response['status']);
        $this->assertArrayHasKey('error', $response['data']);
    }

    /**
     * Test trip filtering by status
     */
    public function testTripFiltering()
    {
        // Create multiple trips with different statuses
        $this->testHelper->createTestTrip($this->testUser['user']['id']);

        $response = $this->testHelper->makeRequest('GET', '/trips?status=active', [], $this->testToken);

        $this->assertEquals(200, $response['status']);
        $this->assertArrayHasKey('trips', $response['data']);

        // All returned trips should have status 'active'
        foreach ($response['data']['trips'] as $trip) {
            $this->assertEquals('active', $trip['status']);
        }
    }

    /**
     * Test trip pagination
     */
    public function testTripPagination()
    {
        // Create multiple trips
        for ($i = 0; $i < 5; $i++) {
            $this->testHelper->createTestTrip($this->testUser['user']['id']);
        }

        $response = $this->testHelper->makeRequest('GET', '/trips?limit=2&page=1', [], $this->testToken);

        $this->assertEquals(200, $response['status']);
        $this->assertArrayHasKey('trips', $response['data']);
        $this->assertArrayHasKey('pagination', $response['data']);
        $this->assertCount(2, $response['data']['trips']);
    }

    /**
     * Test trip location update
     */
    public function testTripLocationUpdate()
    {
        // Create a test trip first
        $trip = $this->testHelper->createTestTrip($this->testUser['user']['id']);

        $locationData = [
            'location' => [
                'lat' => 40.7505,
                'lng' => -73.9934
            ],
            'accuracy' => 10.5
        ];

        $response = $this->testHelper->makeRequest('PUT', '/trips/' . $trip['trip']['id'] . '/location', $locationData, $this->testToken);

        $this->assertEquals(200, $response['status']);
        $this->assertArrayHasKey('message', $response['data']);
    }

    /**
     * Test trip QR code generation
     */
    public function testTripQRCodeGeneration()
    {
        // Create a test trip first
        $trip = $this->testHelper->createTestTrip($this->testUser['user']['id']);

        $response = $this->testHelper->makeRequest('GET', '/trips/' . $trip['trip']['id'] . '/qr', [], $this->testToken);

        $this->assertEquals(200, $response['status']);
        $this->assertArrayHasKey('qr_code', $response['data']);
        $this->assertArrayHasKey('expires_at', $response['data']);
    }

    /**
     * Test trip cancellation
     */
    public function testTripCancellation()
    {
        // Create a test trip first
        $trip = $this->testHelper->createTestTrip($this->testUser['user']['id']);

        $cancellationData = [
            'reason' => 'Changed my mind'
        ];

        $response = $this->testHelper->makeRequest('PUT', '/trips/' . $trip['trip']['id'] . '/cancel', $cancellationData, $this->testToken);

        $this->assertEquals(200, $response['status']);
        $this->assertArrayHasKey('trip', $response['data']);
        $this->assertEquals('cancelled', $response['data']['trip']['status']);
    }

    /**
     * Test trip fare calculation
     */
    public function testTripFareCalculation()
    {
        // Create a test trip first
        $trip = $this->testHelper->createTestTrip($this->testUser['user']['id']);

        $response = $this->testHelper->makeRequest('GET', '/trips/' . $trip['trip']['id'] . '/fare', [], $this->testToken);

        $this->assertEquals(200, $response['status']);
        $this->assertArrayHasKey('fare', $response['data']);
        $this->assertArrayHasKey('breakdown', $response['data']);
        $this->assertIsNumeric($response['data']['fare']['total']);
    }

    /**
     * Test trip route validation
     */
    public function testTripRouteValidation()
    {
        $tripData = [
            'start_location' => [
                'lat' => 40.7128,
                'lng' => -74.0060
            ],
            'route_id' => 999, // Non-existent route
            'transport_type' => 'bus'
        ];

        $response = $this->testHelper->makeRequest('POST', '/trips', $tripData, $this->testToken);

        $this->assertEquals(422, $response['status']);
        $this->assertArrayHasKey('errors', $response['data']);
        $this->assertArrayHasKey('route_id', $response['data']['errors']);
    }

    /**
     * Test concurrent trip creation (user should only have one active trip)
     */
    public function testConcurrentTripCreation()
    {
        // Create first trip
        $this->testHelper->createTestTrip($this->testUser['user']['id']);

        // Try to create second trip
        $tripData = [
            'start_location' => [
                'lat' => 40.7128,
                'lng' => -74.0060
            ],
            'route_id' => 1,
            'transport_type' => 'bus'
        ];

        $response = $this->testHelper->makeRequest('POST', '/trips', $tripData, $this->testToken);

        $this->assertEquals(409, $response['status']);
        $this->assertArrayHasKey('error', $response['data']);
        $this->assertStringContainsString('active trip', $response['data']['error']);
    }

    /**
     * Test trip data export
     */
    public function testTripDataExport()
    {
        // Create a completed trip first
        $trip = $this->testHelper->createTestTrip($this->testUser['user']['id']);

        // Complete the trip
        $completionData = [
            'end_location' => [
                'lat' => 40.7589,
                'lng' => -73.9851
            ],
            'checkout_method' => 'qr_code'
        ];

        $this->testHelper->makeRequest('PUT', '/trips/' . $trip['trip']['id'] . '/complete', $completionData, $this->testToken);

        // Export trip data
        $response = $this->testHelper->makeRequest('GET', '/trips/export?format=json', [], $this->testToken);

        $this->assertEquals(200, $response['status']);
        $this->assertArrayHasKey('trips', $response['data']);
        $this->assertIsArray($response['data']['trips']);
    }

    /**
     * Test trip statistics
     */
    public function testTripStatistics()
    {
        // Create and complete a few trips
        for ($i = 0; $i < 3; $i++) {
            $trip = $this->testHelper->createTestTrip($this->testUser['user']['id']);
            $completionData = [
                'end_location' => [
                    'lat' => 40.7589 + ($i * 0.01),
                    'lng' => -73.9851 + ($i * 0.01)
                ],
                'checkout_method' => 'qr_code'
            ];
            $this->testHelper->makeRequest('PUT', '/trips/' . $trip['trip']['id'] . '/complete', $completionData, $this->testToken);
        }

        $response = $this->testHelper->makeRequest('GET', '/trips/statistics', [], $this->testToken);

        $this->assertEquals(200, $response['status']);
        $this->assertArrayHasKey('statistics', $response['data']);
        $this->assertArrayHasKey('total_trips', $response['data']['statistics']);
        $this->assertArrayHasKey('total_distance', $response['data']['statistics']);
        $this->assertArrayHasKey('total_fare', $response['data']['statistics']);
    }
}
