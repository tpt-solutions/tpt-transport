<?php

namespace Tests\GPS;

use PHPUnit\Framework\Attributes\CoversNothing;

use PHPUnit\Framework\TestCase;
use Tests\Integration\TestHelper;

/**
 * GPS spoofing detection, exercised through PUT /trip/update-location.
 *
 * TripController passes every update to TPT\Core\GPSSpoofingDetector::analyzeLocation(). A
 * rejected update returns 400 with the analysis under errors.analysis. An accepted one returns
 * 200 with the analysis under analysis. Detector checks that the endpoint does not feed (device
 * fingerprint, altitude, network source) are not tested here.
 */
#[CoversNothing]
class GPSSpoofingTest extends TestCase
{
    private const SPEED_OR_TELEPORT_FLAGS = ['excessive_speed', 'teleportation_detected'];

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
     * Stationary updates at one place are accepted and raise no flags.
     */
    public function testStationaryUpdatesAreAccepted()
    {
        $this->testHelper->createTestTrip($this->testUser['user']['id']);

        for ($i = 0; $i < 3; $i++) {
            $response = $this->testHelper->sendTripLocation($this->testToken, 40.7128, -74.0060, 10, 0);

            $this->assertEquals(200, $response['status'], $response['raw_response']);
            $this->assertTrue($response['data']['analysis']['isValid']);
            $this->assertSame([], $response['data']['analysis']['flags']);
        }
    }

    /**
     * A jump of about 1 km with no time elapsed is flagged as a teleport or an impossible speed.
     * The detector needs at least three earlier points before it checks teleports, which is why
     * the test sends three first. Which of the two flags fires depends on whether the jump falls
     * inside one wall-clock second, so either counts.
     *
     * Rejection is asserted separately in testTeleportationIsRejected.
     */
    public function testTeleportationIsFlagged()
    {
        $this->testHelper->createTestTrip($this->testUser['user']['id']);

        for ($i = 0; $i < 3; $i++) {
            $this->testHelper->sendTripLocation($this->testToken, 40.7128, -74.0060, 10, 0);
        }

        $response = $this->testHelper->sendTripLocation($this->testToken, 40.7228, -74.0160, 10, 0);

        // Accepted (200, data.analysis) or rejected (400, data.errors.analysis), depending on the average
        $this->assertContains($response['status'], [200, 400], $response['raw_response']);
        $analysis = $response['data']['analysis'] ?? $response['data']['errors']['analysis'];
        $this->assertNotEmpty(array_intersect(self::SPEED_OR_TELEPORT_FLAGS, $analysis['flags']), 'Expected a speed or teleport flag');
    }

    /**
     * The same jump is rejected: a high-risk check makes the overall risk high.
     */
    public function testTeleportationIsRejected()
    {
        $this->testHelper->createTestTrip($this->testUser['user']['id']);

        for ($i = 0; $i < 3; $i++) {
            $this->testHelper->sendTripLocation($this->testToken, 40.7128, -74.0060, 10, 0);
        }

        $response = $this->testHelper->sendTripLocation($this->testToken, 40.7228, -74.0160, 10, 0);

        $this->assertEquals(400, $response['status'], $response['raw_response']);
        $this->assertSame('high', $response['data']['errors']['analysis']['riskLevel']);
        $this->assertFalse($response['data']['errors']['analysis']['isValid']);
    }

    /**
     * Accuracy worse than twice the minimum (200 m) is high risk, so the update is rejected.
     */
    public function testVeryPoorAccuracyIsRejected()
    {
        $this->testHelper->createTestTrip($this->testUser['user']['id']);

        $response = $this->testHelper->sendTripLocation($this->testToken, 40.7128, -74.0060, 500, 0);

        $this->assertEquals(400, $response['status'], $response['raw_response']);
        $this->assertContains('very_poor_accuracy', $response['data']['errors']['analysis']['flags']);
    }

    /**
     * Only one active trip per user: a second start is refused while the first is open.
     */
    public function testSecondActiveTripIsRejected()
    {
        $this->testHelper->createTestTrip($this->testUser['user']['id']);

        $response = $this->testHelper->makeRequest('POST', '/trip/start', [
            'start_location' => ['lat' => 40.7128, 'lng' => -74.0060],
            'checkin_method' => 'manual',
        ], $this->testToken);

        $this->assertEquals(400, $response['status'], $response['raw_response']);
        $this->assertEquals('User already has an active trip', $response['data']['message']);
    }

    /**
     * A location cannot be recorded when the user has no active trip.
     */
    public function testUpdateWithoutActiveTripIsRejected()
    {
        $response = $this->testHelper->sendTripLocation($this->testToken, 40.7128, -74.0060, 10, 0);

        $this->assertEquals(404, $response['status'], $response['raw_response']);
        $this->assertEquals('No active trip found', $response['data']['message']);
    }

    /**
     * Location updates need a signed-in user.
     */
    public function testUpdateRequiresAuthentication()
    {
        $this->testHelper->createTestTrip($this->testUser['user']['id']);

        $response = $this->testHelper->sendTripLocation('', 40.7128, -74.0060, 10, 0);

        $this->assertEquals(401, $response['status'], $response['raw_response']);
    }
}
