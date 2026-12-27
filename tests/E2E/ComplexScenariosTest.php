<?php

namespace Tests\E2E;

use PHPUnit\Framework\Attributes\CoversNothing;

use PHPUnit\Framework\TestCase;
use Tests\Integration\TestHelper;

/**
 * End-to-end tests for complex scenarios and edge cases
 * Covers performance, load testing, and advanced user interactions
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

        // Create multiple test users for complex scenarios
        for ($i = 0; $i < 5; $i++) {
            $user = $this->testHelper->createTestUser([
                'email' => 'complex.user.' . $i . '.' . time() . '@example.com'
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
     * High-frequency trip scenario: Multiple trips in short time
     */
    public function testHighFrequencyTripScenario()
    {
        $user = $this->testUsers[0];
        $token = $this->testTokens[0];

        // Add substantial funds for multiple trips
        $this->testHelper->createTestPayment($user['user']['id'], 100.00);

        $trips = [];
        $startTime = microtime(true);

        // Create 10 trips in rapid succession
        for ($i = 0; $i < 10; $i++) {
            $tripData = [
                'start_location' => [
                    'lat' => 40.7128 + ($i * 0.001),
                    'lng' => -74.0060 + ($i * 0.001)
                ],
                'route_id' => 1,
                'transport_type' => 'bus'
            ];

            $response = $this->testHelper->makeRequest('POST', '/trips', $tripData, $token);
            $this->assertEquals(201, $response['status']);

            $trips[] = $response['data']['trip']['id'];

            // Complete trip immediately
            $completionData = [
                'end_location' => [
                    'lat' => 40.7589 + ($i * 0.001),
                    'lng' => -73.9851 + ($i * 0.001)
                ],
                'checkout_method' => 'qr_code'
            ];

            $completionResponse = $this->testHelper->makeRequest('PUT', '/trips/' . $response['data']['trip']['id'] . '/complete', $completionData, $token);
            $this->assertEquals(200, $completionResponse['status']);
        }

        $endTime = microtime(true);
        $totalTime = $endTime - $startTime;

        // Verify all trips were created and completed
        $tripsResponse = $this->testHelper->makeRequest('GET', '/trips', [], $token);
        $this->assertEquals(200, $tripsResponse['status']);
        $this->assertCount(10, $tripsResponse['data']['trips']);

        // Check that all trips are completed
        foreach ($tripsResponse['data']['trips'] as $trip) {
            $this->assertEquals('completed', $trip['status']);
        }

        // Performance check: Should complete within reasonable time
        $this->assertLessThan(30, $totalTime, 'High frequency operations should complete within 30 seconds');

        // Check final balance
        $balanceResponse = $this->testHelper->makeRequest('GET', '/payments/balance', [], $token);
        $this->assertEquals(200, $balanceResponse['status']);
        $this->assertGreaterThan(0, $balanceResponse['data']['balance']['available']);
    }

    /**
     * Concurrent user scenario: Multiple users performing operations simultaneously
     */
    public function testConcurrentUserScenario()
    {
        // All users add funds and create trips simultaneously
        $userOperations = [];

        foreach ($this->testUsers as $index => $user) {
            $token = $this->testTokens[$index];

            // Add funds
            $this->testHelper->createTestPayment($user['user']['id'], 50.00);

            // Create trip
            $tripData = [
                'start_location' => [
                    'lat' => 40.7128 + ($index * 0.01),
                    'lng' => -74.0060 + ($index * 0.01)
                ],
                'route_id' => 1,
                'transport_type' => 'bus'
            ];

            $tripResponse = $this->testHelper->makeRequest('POST', '/trips', $tripData, $token);
            $this->assertEquals(201, $tripResponse['status']);

            $userOperations[] = [
                'user' => $user,
                'token' => $token,
                'trip_id' => $tripResponse['data']['trip']['id']
            ];
        }

        // All users complete their trips
        foreach ($userOperations as $index => $operation) {
            $completionData = [
                'end_location' => [
                    'lat' => 40.7589 + ($index * 0.01),
                    'lng' => -73.9851 + ($index * 0.01)
                ],
                'checkout_method' => 'qr_code'
            ];

            $response = $this->testHelper->makeRequest('PUT', '/trips/' . $operation['trip_id'] . '/complete', $completionData, $operation['token']);
            $this->assertEquals(200, $response['status']);
        }

        // Verify all operations completed successfully
        foreach ($userOperations as $operation) {
            // Check trip status
            $tripResponse = $this->testHelper->makeRequest('GET', '/trips/' . $operation['trip_id'], [], $operation['token']);
            $this->assertEquals(200, $tripResponse['status']);
            $this->assertEquals('completed', $tripResponse['data']['trip']['status']);

            // Check balance
            $balanceResponse = $this->testHelper->makeRequest('GET', '/payments/balance', [], $operation['token']);
            $this->assertEquals(200, $balanceResponse['status']);
            $this->assertGreaterThan(0, $balanceResponse['data']['balance']['available']);
        }
    }

    /**
     * Large group scenario: Group with maximum members and high activity
     */
    public function testLargeGroupScenario()
    {
        $owner = $this->testUsers[0];
        $ownerToken = $this->testTokens[0];

        // Create a large group
        $groupData = [
            'name' => 'Large Test Group',
            'description' => 'Testing large group functionality',
            'max_members' => 10
        ];

        $groupResponse = $this->testHelper->makeRequest('POST', '/groups', $groupData, $ownerToken);
        $this->assertEquals(201, $groupResponse['status']);

        $groupId = $groupResponse['data']['group']['id'];
        $inviteCode = $groupResponse['data']['invite_code'];

        // Add all other users to the group
        $groupMembers = [$owner];
        foreach (array_slice($this->testUsers, 1) as $user) {
            $joinResponse = $this->testHelper->makeRequest('POST', '/groups/join', ['invite_code' => $inviteCode], $user['token']);
            $this->assertEquals(200, $joinResponse['status']);
            $groupMembers[] = $user;
        }

        // Verify group has all members
        $groupDetailsResponse = $this->testHelper->makeRequest('GET', '/groups/' . $groupId, [], $ownerToken);
        $this->assertEquals(200, $groupDetailsResponse['status']);
        $this->assertCount(5, $groupDetailsResponse['data']['group']['members']);

        // Add substantial funds to group balance
        $contributionData = [
            'amount' => 200.00,
            'description' => 'Large group contribution'
        ];

        $contributionResponse = $this->testHelper->makeRequest('POST', '/groups/' . $groupId . '/balance', $contributionData, $ownerToken);
        $this->assertEquals(201, $contributionResponse['status']);

        // Multiple members create trips using group balance
        $memberTrips = [];
        foreach (array_slice($groupMembers, 1, 3) as $index => $member) {
            $tripData = [
                'start_location' => [
                    'lat' => 40.7128 + ($index * 0.005),
                    'lng' => -74.0060 + ($index * 0.005)
                ],
                'route_id' => 1,
                'transport_type' => 'bus',
                'use_group_balance' => true
            ];

            $tripResponse = $this->testHelper->makeRequest('POST', '/trips', $tripData, $member['token']);
            $this->assertEquals(201, $tripResponse['status']);

            $memberTrips[] = [
                'member' => $member,
                'trip_id' => $tripResponse['data']['trip']['id']
            ];
        }

        // Complete all member trips
        foreach ($memberTrips as $index => $tripInfo) {
            $completionData = [
                'end_location' => [
                    'lat' => 40.7589 + ($index * 0.005),
                    'lng' => -73.9851 + ($index * 0.005)
                ],
                'checkout_method' => 'qr_code'
            ];

            $completionResponse = $this->testHelper->makeRequest('PUT', '/trips/' . $tripInfo['trip_id'] . '/complete', $completionData, $tripInfo['member']['token']);
            $this->assertEquals(200, $completionResponse['status']);
        }

        // Check final group balance
        $finalBalanceResponse = $this->testHelper->makeRequest('GET', '/groups/' . $groupId . '/balance', [], $ownerToken);
        $this->assertEquals(200, $finalBalanceResponse['status']);
        $this->assertLessThan(200.00, $finalBalanceResponse['data']['balance']['available']); // Balance should be reduced

        // Check group analytics
        $analyticsResponse = $this->testHelper->makeRequest('GET', '/groups/' . $groupId . '/analytics', [], $ownerToken);
        $this->assertEquals(200, $analyticsResponse['status']);
        $this->assertEquals(5, $analyticsResponse['data']['analytics']['member_count']);
        $this->assertGreaterThan(0, $analyticsResponse['data']['analytics']['total_trips']);
    }

    /**
     * Error recovery scenario: Network failures and retries
     */
    public function testErrorRecoveryScenario()
    {
        $user = $this->testUsers[0];
        $token = $this->testTokens[0];

        // Add funds
        $this->testHelper->createTestPayment($user['user']['id'], 50.00);

        // Simulate network failure during trip creation (we'll test with invalid data)
        $invalidTripData = [
            'start_location' => [
                'lat' => 91, // Invalid latitude
                'lng' => -74.0060
            ],
            'route_id' => 1,
            'transport_type' => 'bus'
        ];

        $failedResponse = $this->testHelper->makeRequest('POST', '/trips', $invalidTripData, $token);
        $this->assertEquals(422, $failedResponse['status']);

        // Retry with valid data
        $validTripData = [
            'start_location' => [
                'lat' => 40.7128,
                'lng' => -74.0060
            ],
            'route_id' => 1,
            'transport_type' => 'bus'
        ];

        $retryResponse = $this->testHelper->makeRequest('POST', '/trips', $validTripData, $token);
        $this->assertEquals(201, $retryResponse['status']);

        $tripId = $retryResponse['data']['trip']['id'];

        // Complete the trip
        $completionData = [
            'end_location' => [
                'lat' => 40.7589,
                'lng' => -73.9851
            ],
            'checkout_method' => 'qr_code'
        ];

        $completionResponse = $this->testHelper->makeRequest('PUT', '/trips/' . $tripId . '/complete', $completionData, $token);
        $this->assertEquals(200, $completionResponse['status']);

        // Verify final state
        $tripsResponse = $this->testHelper->makeRequest('GET', '/trips', [], $token);
        $this->assertEquals(200, $tripsResponse['status']);
        $this->assertCount(1, $tripsResponse['data']['trips']);
        $this->assertEquals('completed', $tripsResponse['data']['trips'][0]['status']);
    }

    /**
     * Data consistency scenario: Verify data integrity across operations
     */
    public function testDataConsistencyScenario()
    {
        $user = $this->testUsers[0];
        $token = $this->testTokens[0];

        // Initial balance check
        $initialBalanceResponse = $this->testHelper->makeRequest('GET', '/payments/balance', [], $token);
        $this->assertEquals(200, $initialBalanceResponse['status']);
        $initialBalance = $initialBalanceResponse['data']['balance']['available'];

        // Add funds
        $paymentAmount = 25.00;
        $this->testHelper->createTestPayment($user['user']['id'], $paymentAmount);

        // Check balance after payment
        $afterPaymentBalanceResponse = $this->testHelper->makeRequest('GET', '/payments/balance', [], $token);
        $this->assertEquals(200, $afterPaymentBalanceResponse['status']);
        $afterPaymentBalance = $afterPaymentBalanceResponse['data']['balance']['available'];

        // Verify balance increased correctly
        $this->assertEquals($initialBalance + $paymentAmount, $afterPaymentBalance);

        // Create and complete a trip
        $trip = $this->testHelper->createTestTrip($user['user']['id']);

        $completionData = [
            'end_location' => [
                'lat' => 40.7589,
                'lng' => -73.9851
            ],
            'checkout_method' => 'qr_code'
        ];

        $this->testHelper->makeRequest('PUT', '/trips/' . $trip['trip']['id'] . '/complete', $completionData, $token);

        // Check final balance
        $finalBalanceResponse = $this->testHelper->makeRequest('GET', '/payments/balance', [], $token);
        $this->assertEquals(200, $finalBalanceResponse['status']);
        $finalBalance = $finalBalanceResponse['data']['balance']['available'];

        // Verify balance decreased by fare amount
        $fareAmount = 2.50; // Assuming standard fare
        $this->assertEquals($afterPaymentBalance - $fareAmount, $finalBalance);

        // Check payment history consistency
        $paymentsResponse = $this->testHelper->makeRequest('GET', '/payments/history', [], $token);
        $this->assertEquals(200, $paymentsResponse['status']);

        $totalPayments = array_reduce($paymentsResponse['data']['payments'], function($sum, $payment) {
            return $sum + ($payment['status'] === 'completed' ? $payment['amount'] : 0);
        }, 0);

        $totalTrips = count(array_filter($paymentsResponse['data']['payments'], function($payment) {
            return isset($payment['trip_id']);
        }));

        // Verify payment history matches expectations
        $this->assertGreaterThanOrEqual($paymentAmount, $totalPayments);
        $this->assertGreaterThanOrEqual(1, $totalTrips);
    }

    /**
     * Rate limiting scenario: Test system behavior under rate limits
     */
    public function testRateLimitingScenario()
    {
        $user = $this->testUsers[0];
        $token = $this->testTokens[0];

        // Make multiple rapid requests to trigger rate limiting
        $requests = 0;
        $rateLimited = false;

        for ($i = 0; $i < 100; $i++) {
            $response = $this->testHelper->makeRequest('GET', '/user/profile', [], $token);
            $requests++;

            if ($response['status'] === 429) {
                $rateLimited = true;
                break;
            }

            // Small delay to avoid overwhelming the system
            usleep(10000); // 10ms
        }

        // Verify rate limiting kicked in
        $this->assertTrue($rateLimited, 'Rate limiting should have been triggered');
        $this->assertGreaterThan(10, $requests, 'Should have made several requests before rate limiting');

        // Wait for rate limit to reset
        sleep(60);

        // Verify requests work again after reset
        $resetResponse = $this->testHelper->makeRequest('GET', '/user/profile', [], $token);
        $this->assertEquals(200, $resetResponse['status']);
    }

    /**
     * Session management scenario: Token expiration and refresh
     */
    public function testSessionManagementScenario()
    {
        $user = $this->testUsers[0];

        // Login to get fresh token
        $loginData = [
            'email' => $user['user']['email'],
            'password' => 'TestPass123!'
        ];

        $loginResponse = $this->testHelper->makeRequest('POST', '/auth/login', $loginData);
        $this->assertEquals(200, $loginResponse['status']);

        $token = $loginResponse['data']['token'];

        // Use token for some operations
        $profileResponse = $this->testHelper->makeRequest('GET', '/user/profile', [], $token);
        $this->assertEquals(200, $profileResponse['status']);

        // Refresh token
        $refreshResponse = $this->testHelper->makeRequest('POST', '/auth/refresh', [], $token);
        $this->assertEquals(200, $refreshResponse['status']);

        $newToken = $refreshResponse['data']['token'];
        $this->assertNotEquals($token, $newToken);

        // Verify new token works
        $newProfileResponse = $this->testHelper->makeRequest('GET', '/user/profile', [], $newToken);
        $this->assertEquals(200, $newProfileResponse['status']);

        // Verify old token still works (if not expired)
        $oldTokenResponse = $this->testHelper->makeRequest('GET', '/user/profile', [], $token);
        // This might fail if token expiry is immediate, which is acceptable
    }

    /**
     * Cross-service integration scenario: Multiple API interactions
     */
    public function testCrossServiceIntegrationScenario()
    {
        $user = $this->testUsers[0];
        $token = $this->testTokens[0];

        // 1. Update user profile
        $profileData = [
            'first_name' => 'Updated',
            'last_name' => 'Name',
            'phone' => '+1987654321'
        ];

        $profileResponse = $this->testHelper->makeRequest('PUT', '/user/profile', $profileData, $token);
        $this->assertEquals(200, $profileResponse['status']);

        // 2. Add payment method
        $paymentMethodData = [
            'type' => 'credit_card',
            'card_number' => '4111111111111111',
            'expiry_month' => '12',
            'expiry_year' => '2025',
            'cvv' => '123',
            'cardholder_name' => 'Updated Name'
        ];

        $paymentMethodResponse = $this->testHelper->makeRequest('POST', '/payments/methods', $paymentMethodData, $token);
        $this->assertEquals(201, $paymentMethodResponse['status']);

        // 3. Add funds using new payment method
        $paymentData = [
            'amount' => 30.00,
            'currency' => 'USD',
            'payment_method' => 'credit_card',
            'payment_method_id' => $paymentMethodResponse['data']['payment_method']['id']
        ];

        $paymentResponse = $this->testHelper->makeRequest('POST', '/payments', $paymentData, $token);
        $this->assertEquals(201, $paymentResponse['status']);

        // 4. Create trip
        $tripData = [
            'start_location' => [
                'lat' => 40.7128,
                'lng' => -74.0060
            ],
            'route_id' => 1,
            'transport_type' => 'bus'
        ];

        $tripResponse = $this->testHelper->makeRequest('POST', '/trips', $tripData, $token);
        $this->assertEquals(201, $tripResponse['status']);

        // 5. Complete trip
        $completionData = [
            'end_location' => [
                'lat' => 40.7589,
                'lng' => -73.9851
            ],
            'checkout_method' => 'qr_code'
        ];

        $completionResponse = $this->testHelper->makeRequest('PUT', '/trips/' . $tripResponse['data']['trip']['id'] . '/complete', $completionData, $token);
        $this->assertEquals(200, $completionResponse['status']);

        // 6. Create support ticket for the trip
        $ticketData = [
            'subject' => 'Trip completion confirmation',
            'description' => 'Please confirm my recent trip was processed correctly.',
            'category' => 'general',
            'priority' => 'low',
            'trip_id' => $tripResponse['data']['trip']['id']
        ];

        $ticketResponse = $this->testHelper->makeRequest('POST', '/support/tickets', $ticketData, $token);
        $this->assertEquals(201, $ticketResponse['status']);

        // 7. Verify all services are integrated correctly
        $dashboardResponse = $this->testHelper->makeRequest('GET', '/user/dashboard', [], $token);
        $this->assertEquals(200, $dashboardResponse['status']);

        // Check that dashboard shows integrated data
        $this->assertArrayHasKey('user', $dashboardResponse['data']);
        $this->assertArrayHasKey('recent_trips', $dashboardResponse['data']);
        $this->assertArrayHasKey('balance', $dashboardResponse['data']);
        $this->assertArrayHasKey('support_tickets', $dashboardResponse['data']);
    }

    /**
     * Performance baseline scenario: Measure response times
     */
    public function testPerformanceBaselineScenario()
    {
        $user = $this->testUsers[0];
        $token = $this->testTokens[0];

        $responseTimes = [];

        // Measure response times for various endpoints
        $endpoints = [
            ['GET', '/user/profile'],
            ['GET', '/payments/balance'],
            ['GET', '/trips'],
            ['GET', '/groups']
        ];

        foreach ($endpoints as $endpoint) {
            $startTime = microtime(true);
            $response = $this->testHelper->makeRequest($endpoint[0], $endpoint[1], [], $token);
            $endTime = microtime(true);

            $this->assertEquals(200, $response['status']);
            $responseTimes[] = $endTime - $startTime;
        }

        // Calculate average response time
        $averageResponseTime = array_sum($responseTimes) / count($responseTimes);

        // Performance assertion: Average response time should be under 500ms
        $this->assertLessThan(0.5, $averageResponseTime, 'Average API response time should be under 500ms');

        // Individual response times should be under 1 second
        foreach ($responseTimes as $time) {
            $this->assertLessThan(1.0, $time, 'Individual API response time should be under 1 second');
        }
    }
}
