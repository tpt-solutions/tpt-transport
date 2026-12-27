<?php

namespace Tests\E2E;

use PHPUnit\Framework\Attributes\CoversNothing;

use PHPUnit\Framework\TestCase;
use Tests\Integration\TestHelper;

/**
 * End-to-end scenarios over the real routes: /controller/action (see Application::parseRoute).
 *
 * Scenarios that depend on features the backend does not have were removed, not skipped; todo.md
 * lists them. That covers group join by invite code (large group), rate-limit probing (which needs
 * a rate-limit policy and a 60-second wait), and the user dashboard.
 */
#[CoversNothing]
class ComplexScenariosTest extends TestCase
{
    private $testHelper;
    private $testUsers = [];
    private $testTokens = [];

    protected function setUp(): void
    {
        $this->testHelper = new TestHelper();

        for ($i = 0; $i < 5; $i++) {
            $user = $this->testHelper->createTestUser([
                'email' => 'complex.user.' . $i . '.' . bin2hex(random_bytes(6)) . '@example.com'
            ]);
            $this->testUsers[] = $user;
            $this->testTokens[] = $user['token'];
        }
    }

    protected function tearDown(): void
    {
        $this->testHelper->cleanup();
        $this->testUsers = [];
        $this->testTokens = [];
    }

    /**
     * Many trips in a row by one passenger: start and end each in turn
     */
    public function testHighFrequencyTripScenario()
    {
        $user = $this->testUsers[0];
        $token = $this->testTokens[0];

        $this->testHelper->createTestPayment($user['user']['id'], 100.00);

        $startTime = microtime(true);
        for ($i = 0; $i < 10; $i++) {
            $startResponse = $this->testHelper->makeRequest('POST', '/trip/start', [
                'start_location' => ['lat' => 40.7128 + ($i * 0.001), 'lng' => -74.0060 + ($i * 0.001)]
            ], $token);
            $this->assertEquals(201, $startResponse['status']);

            $endResponse = $this->testHelper->makeRequest('PUT', '/trip/end', [
                'end_location' => ['lat' => 40.7589 + ($i * 0.001), 'lng' => -73.9851 + ($i * 0.001)]
            ], $token);
            $this->assertEquals(200, $endResponse['status']);
            $this->assertEquals('completed', $endResponse['data']['trip']['status']);
        }
        $totalTime = microtime(true) - $startTime;

        $this->assertLessThan(30, $totalTime, 'High frequency operations should complete within 30 seconds');

        $historyResponse = $this->testHelper->makeRequest('GET', '/trip/history', [], $token);
        $this->assertEquals(200, $historyResponse['status']);

        $balanceResponse = $this->testHelper->makeRequest('GET', '/payment/getBalance', [], $token);
        $this->assertEquals(200, $balanceResponse['status']);
    }

    /**
     * Several passengers each fund an account, start a trip, and end it
     */
    public function testConcurrentUserScenario()
    {
        $operations = [];

        foreach ($this->testUsers as $index => $user) {
            $token = $this->testTokens[$index];
            $this->testHelper->createTestPayment($user['user']['id'], 50.00);

            $startResponse = $this->testHelper->makeRequest('POST', '/trip/start', [
                'start_location' => ['lat' => 40.7128 + ($index * 0.01), 'lng' => -74.0060 + ($index * 0.01)]
            ], $token);
            $this->assertEquals(201, $startResponse['status']);

            $operations[] = ['token' => $token, 'trip_id' => $startResponse['data']['trip']['id'], 'index' => $index];
        }

        foreach ($operations as $operation) {
            $endResponse = $this->testHelper->makeRequest('PUT', '/trip/end', [
                'end_location' => ['lat' => 40.7589 + ($operation['index'] * 0.01), 'lng' => -73.9851 + ($operation['index'] * 0.01)]
            ], $operation['token']);
            $this->assertEquals(200, $endResponse['status']);

            $showResponse = $this->testHelper->makeRequest('GET', '/trip/show/' . $operation['trip_id'], [], $operation['token']);
            $this->assertEquals(200, $showResponse['status']);
            $this->assertEquals('completed', $showResponse['data']['trip']['status']);
        }
    }

    /**
     * An invalid request is refused, and the same passenger can then complete a valid trip
     */
    public function testErrorRecoveryScenario()
    {
        $token = $this->testTokens[0];

        $invalidResponse = $this->testHelper->makeRequest('POST', '/trip/start', [
            'start_location' => ['lat' => 91, 'lng' => -74.0060] // latitude out of range
        ], $token);
        $this->assertEquals(422, $invalidResponse['status']);

        $retryResponse = $this->testHelper->makeRequest('POST', '/trip/start', [
            'start_location' => ['lat' => 40.7128, 'lng' => -74.0060]
        ], $token);
        $this->assertEquals(201, $retryResponse['status']);

        $endResponse = $this->testHelper->makeRequest('PUT', '/trip/end', [
            'end_location' => ['lat' => 40.7589, 'lng' => -73.9851]
        ], $token);
        $this->assertEquals(200, $endResponse['status']);
        $this->assertEquals('completed', $endResponse['data']['trip']['status']);
    }

    /**
     * A completed trip is visible to its passenger, and the balance and transactions stay readable
     */
    public function testDataConsistencyScenario()
    {
        $user = $this->testUsers[0];
        $token = $this->testTokens[0];

        $this->testHelper->createTestPayment($user['user']['id'], 25.00);

        $balanceBefore = $this->testHelper->makeRequest('GET', '/payment/getBalance', [], $token);
        $this->assertEquals(200, $balanceBefore['status']);

        $startResponse = $this->testHelper->makeRequest('POST', '/trip/start', [
            'start_location' => ['lat' => 40.7128, 'lng' => -74.0060]
        ], $token);
        $this->assertEquals(201, $startResponse['status']);
        $tripId = $startResponse['data']['trip']['id'];

        $endResponse = $this->testHelper->makeRequest('PUT', '/trip/end', [
            'end_location' => ['lat' => 40.7589, 'lng' => -73.9851]
        ], $token);
        $this->assertEquals(200, $endResponse['status']);

        $showResponse = $this->testHelper->makeRequest('GET', '/trip/show/' . $tripId, [], $token);
        $this->assertEquals(200, $showResponse['status']);
        $this->assertEquals('completed', $showResponse['data']['trip']['status']);

        $balanceAfter = $this->testHelper->makeRequest('GET', '/payment/getBalance', [], $token);
        $this->assertEquals(200, $balanceAfter['status']);

        $transactionsResponse = $this->testHelper->makeRequest('GET', '/payment/getTransactions', [], $token);
        $this->assertEquals(200, $transactionsResponse['status']);
    }

    /**
     * Log in, use the access token, refresh it, use the new token, then log out
     */
    public function testSessionManagementScenario()
    {
        $user = $this->testUsers[0];

        $loginResponse = $this->testHelper->makeRequest('POST', '/auth/login', [
            'email' => $user['user']['email'],
            'password' => 'TestPass123!'
        ]);
        $this->assertEquals(200, $loginResponse['status']);

        $token = $loginResponse['data']['token'];
        $refreshToken = $loginResponse['data']['refresh_token'];

        $profileResponse = $this->testHelper->makeRequest('GET', '/auth/profile', [], $token);
        $this->assertEquals(200, $profileResponse['status']);

        $refreshResponse = $this->testHelper->makeRequest('POST', '/auth/refresh', [
            'refresh_token' => $refreshToken
        ]);
        $this->assertEquals(200, $refreshResponse['status']);

        $newToken = $refreshResponse['data']['token'];
        $this->assertNotEquals($token, $newToken);

        $newProfileResponse = $this->testHelper->makeRequest('GET', '/auth/profile', [], $newToken);
        $this->assertEquals(200, $newProfileResponse['status']);

        $logoutResponse = $this->testHelper->makeRequest('POST', '/auth/logout', [], $newToken);
        $this->assertEquals(200, $logoutResponse['status']);
    }

    /**
     * Update the profile, pay for a trip with credit, and raise a support ticket about it
     */
    public function testCrossServiceIntegrationScenario()
    {
        $user = $this->testUsers[0];
        $token = $this->testTokens[0];

        $profileResponse = $this->testHelper->makeRequest('PUT', '/auth/updateProfile', [
            'first_name' => 'Updated',
            'last_name' => 'Name',
            'phone' => '+1987654321'
        ], $token);
        $this->assertEquals(200, $profileResponse['status']);

        $this->testHelper->createTestPayment($user['user']['id'], 30.00);

        $startResponse = $this->testHelper->makeRequest('POST', '/trip/start', [
            'start_location' => ['lat' => 40.7128, 'lng' => -74.0060]
        ], $token);
        $this->assertEquals(201, $startResponse['status']);
        $tripId = $startResponse['data']['trip']['id'];

        $endResponse = $this->testHelper->makeRequest('PUT', '/trip/end', [
            'end_location' => ['lat' => 40.7589, 'lng' => -73.9851]
        ], $token);
        $this->assertEquals(200, $endResponse['status']);

        $categoriesResponse = $this->testHelper->makeRequest('GET', '/support/getCategories', [], $token);
        $this->assertEquals(200, $categoriesResponse['status']);
        $this->assertNotEmpty($categoriesResponse['data']['categories']);

        $ticketResponse = $this->testHelper->makeRequest('POST', '/support/createTicket', [
            'subject' => 'Trip completion confirmation',
            'description' => 'Please confirm my recent trip ' . $tripId . ' was processed correctly.',
            'category_id' => $categoriesResponse['data']['categories'][0]['id']
        ], $token);
        $this->assertEquals(201, $ticketResponse['status']);
    }

    /**
     * Measure response times of the main read endpoints
     */
    public function testPerformanceBaselineScenario()
    {
        $token = $this->testTokens[0];

        $endpoints = [
            '/auth/profile',
            '/payment/getBalance',
            '/trip/history',
        ];

        $responseTimes = [];
        foreach ($endpoints as $endpoint) {
            $startTime = microtime(true);
            $response = $this->testHelper->makeRequest('GET', $endpoint, [], $token);
            $responseTimes[] = microtime(true) - $startTime;

            $this->assertEquals(200, $response['status'], "GET {$endpoint} should succeed");
        }

        $averageResponseTime = array_sum($responseTimes) / count($responseTimes);
        $this->assertLessThan(0.5, $averageResponseTime, 'Average API response time should be under 500ms');

        foreach ($responseTimes as $time) {
            $this->assertLessThan(1.0, $time, 'Individual API response time should be under 1 second');
        }
    }
}
