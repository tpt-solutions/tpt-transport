<?php

namespace Tests\Integration\Api;

use PHPUnit\Framework\Attributes\CoversNothing;

use PHPUnit\Framework\TestCase;
use Tests\Integration\TestHelper;

/**
 * Trip lifecycle over the real routes: /api/trip/{action}.
 *
 * Replaces the earlier REST-shaped version (/trips, /trips/{id}/complete), which the app never
 * exposed. Each test starts from a clean state: a user may have only one active trip.
 */
#[CoversNothing]
class TripIntegrationTest extends TestCase
{
    private TestHelper $testHelper;
    private array $user;
    private string $token;

    private const START = ['lat' => 40.7128, 'lng' => -74.0060];
    private const END = ['lat' => 40.7580, 'lng' => -73.9855];

    protected function setUp(): void
    {
        $this->testHelper = new TestHelper();
        $created = $this->testHelper->createTestUser();
        $this->user = $created['user'];
        $this->token = $created['token'];
    }

    public function testStartTripCreatesActiveTrip(): void
    {
        $response = $this->startTrip($this->token);

        $this->assertSame(201, $response['status']);
        $this->assertArrayHasKey('trip', $response['data']);
        $this->assertNotEmpty($response['data']['trip']['id']);
    }

    public function testUserCannotStartSecondActiveTrip(): void
    {
        $this->assertSame(201, $this->startTrip($this->token)['status']);

        $second = $this->startTrip($this->token);

        $this->assertSame(400, $second['status']);
        $this->assertStringContainsString('active trip', $second['data']['message']);
    }

    public function testStartRequiresStartLocation(): void
    {
        $response = $this->testHelper->makeRequest('POST', '/trip/start', [], $this->token);

        $this->assertSame(422, $response['status']);
        $this->assertArrayHasKey('start_location', $response['data']['errors']);
    }

    public function testCurrentTripReturnsActiveTrip(): void
    {
        $started = $this->startTrip($this->token)['data']['trip'];

        $response = $this->testHelper->makeRequest('GET', '/trip/current', [], $this->token);

        $this->assertSame(200, $response['status']);
        $this->assertSame($started['id'], $response['data']['trip']['id']);
    }

    public function testUpdateLocationDuringTrip(): void
    {
        $this->startTrip($this->token);

        $response = $this->testHelper->makeRequest('POST', '/trip/updateLocation', [
            'location' => ['lat' => 40.72, 'lng' => -74.00],
            // A real fix always reports accuracy. Without it the detector assumes 999 m and rejects the fix.
            'accuracy' => 8.5,
            'speed' => 22.5,
            'heading' => 90,
        ], $this->token);

        $this->assertContains($response['status'], [200, 201], 'Location update should be accepted');
    }

    public function testEndTripCompletesAndPricesIt(): void
    {
        $started = $this->startTrip($this->token)['data']['trip'];

        $response = $this->testHelper->makeRequest('POST', '/trip/end', [
            'end_location' => self::END,
            'checkout_method' => 'manual',
        ], $this->token);

        $this->assertSame(200, $response['status']);
        $this->assertSame($started['id'], $response['data']['trip']['id']);
        $this->assertArrayHasKey('fare', $response['data']);
    }

    public function testEndWithoutActiveTripIsNotFound(): void
    {
        $response = $this->testHelper->makeRequest('POST', '/trip/end', [
            'end_location' => self::END,
        ], $this->token);

        $this->assertSame(404, $response['status']);
    }

    public function testCancelActiveTrip(): void
    {
        $this->startTrip($this->token);

        $response = $this->testHelper->makeRequest('POST', '/trip/cancel', [], $this->token);

        $this->assertSame(200, $response['status']);
        // "No active trip" is a successful answer with a null trip, not a 404
        $after = $this->testHelper->makeRequest('GET', '/trip/current', [], $this->token);
        $this->assertSame(200, $after['status']);
        $this->assertNull($after['data']['trip'], 'No trip should be active after cancelling');
    }

    public function testHistoryListsFinishedTrips(): void
    {
        $this->startTrip($this->token);
        $this->testHelper->makeRequest('POST', '/trip/end', ['end_location' => self::END], $this->token);

        $response = $this->testHelper->makeRequest('GET', '/trip/history?limit=10', [], $this->token);

        $this->assertSame(200, $response['status']);
        $this->assertNotEmpty($response['data']['data'] ?? $response['data']);
    }

    public function testShowOwnTrip(): void
    {
        $started = $this->startTrip($this->token)['data']['trip'];

        $response = $this->testHelper->makeRequest('GET', '/trip/show/' . $started['id'], [], $this->token);

        $this->assertSame(200, $response['status']);
    }

    public function testAnotherUsersTripIsNotShown(): void
    {
        $owner = $this->startTrip($this->token)['data']['trip'];
        $other = $this->testHelper->createTestUser();

        $response = $this->testHelper->makeRequest('GET', '/trip/show/' . $owner['id'], [], $other['token']);

        $this->assertNotSame(200, $response['status'], 'Users must not read each other\'s trips');
    }

    public function testStatsAreForStaffOnly(): void
    {
        $response = $this->testHelper->makeRequest('GET', '/trip/stats', [], $this->token);

        $this->assertSame(403, $response['status']);
    }

    public function testTripRoutesNeedAToken(): void
    {
        $response = $this->testHelper->makeRequest('GET', '/trip/history');

        $this->assertSame(401, $response['status']);
    }

    private function startTrip(string $token): array
    {
        return $this->testHelper->makeRequest('POST', '/trip/start', [
            'start_location' => self::START,
            'checkin_method' => 'manual',
        ], $token);
    }
}
