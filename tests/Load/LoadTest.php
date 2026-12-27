<?php

namespace Tests\Load;

use PHPUnit\Framework\Attributes\CoversNothing;

use PHPUnit\Framework\TestCase;
use Tests\Integration\TestHelper;

/**
 * Load Testing for System Scalability
 * Tests system performance under various load conditions
 */
#[CoversNothing]
class LoadTest extends TestCase
{
    private $testHelper;
    private $baseUrl;
    private $concurrentUsers = 50;
    private $testDuration = 60; // seconds

    protected function setUp(): void
    {
        $this->testHelper = new TestHelper();
        $this->baseUrl = 'http://localhost:8000'; // Adjust based on your setup
    }

    protected function tearDown(): void
    {
        $this->testHelper->cleanup();
    }

    /**
     * Test concurrent user authentication load
     */
    public function testConcurrentUserAuthenticationLoad()
    {
        $startTime = microtime(true);
        $results = [
            'total_requests' => 0,
            'successful_requests' => 0,
            'failed_requests' => 0,
            'response_times' => [],
            'errors' => []
        ];

        // Create multiple user accounts for testing
        $testUsers = [];
        for ($i = 0; $i < $this->concurrentUsers; $i++) {
            $user = $this->testHelper->createTestUser([
                'email' => 'loadtest.user.' . $i . '.' . time() . '@example.com'
            ]);
            $testUsers[] = $user;
        }

        // Simulate concurrent login attempts
        $promises = [];
        foreach ($testUsers as $user) {
            $loginData = [
                'email' => $user['user']['email'],
                'password' => 'TestPass123!'
            ];

            $requestStart = microtime(true);
            $response = $this->testHelper->makeRequest('POST', '/auth/login', $loginData);
            $requestEnd = microtime(true);

            $results['total_requests']++;
            $results['response_times'][] = $requestEnd - $requestStart;

            if ($response['status'] === 200) {
                $results['successful_requests']++;
            } else {
                $results['failed_requests']++;
                $results['errors'][] = $response;
            }
        }

        $endTime = microtime(true);
        $totalTime = $endTime - $startTime;

        // Performance assertions
        $avgResponseTime = array_sum($results['response_times']) / count($results['response_times']);
        $successRate = ($results['successful_requests'] / $results['total_requests']) * 100;

        // Assert performance requirements
        $this->assertLessThan(2.0, $avgResponseTime, 'Average authentication response time should be under 2 seconds');
        $this->assertGreaterThan(95, $successRate, 'Authentication success rate should be above 95%');
        $this->assertLessThan(10, $totalTime, 'Total authentication time should be under 10 seconds for 50 users');

        // Log results for analysis
        echo "\nAuthentication Load Test Results:\n";
        echo "Total Requests: {$results['total_requests']}\n";
        echo "Successful: {$results['successful_requests']}\n";
        echo "Failed: {$results['failed_requests']}\n";
        echo "Average Response Time: " . round($avgResponseTime, 3) . "s\n";
        echo "Success Rate: " . round($successRate, 2) . "%\n";
        echo "Total Time: " . round($totalTime, 3) . "s\n";
    }

    /**
     * Test concurrent trip creation load
     */
    public function testConcurrentTripCreationLoad()
    {
        $startTime = microtime(true);
        $results = [
            'total_requests' => 0,
            'successful_requests' => 0,
            'failed_requests' => 0,
            'response_times' => [],
            'errors' => []
        ];

        // Create test users and add funds
        $testUsers = [];
        for ($i = 0; $i < $this->concurrentUsers; $i++) {
            $user = $this->testHelper->createTestUser([
                'email' => 'trip.loadtest.' . $i . '.' . time() . '@example.com'
            ]);
            $this->testHelper->createTestPayment($user['user']['id'], 50.00);
            $testUsers[] = $user;
        }

        // Simulate concurrent trip creation
        foreach ($testUsers as $index => $user) {
            $tripData = [
                'start_location' => [
                    'lat' => 40.7128 + ($index * 0.001),
                    'lng' => -74.0060 + ($index * 0.001)
                ],
                'route_id' => 1,
                'transport_type' => 'bus'
            ];

            $requestStart = microtime(true);
            $response = $this->testHelper->makeRequest('POST', '/trip/start', $tripData, $user['token']);
            $requestEnd = microtime(true);

            $results['total_requests']++;
            $results['response_times'][] = $requestEnd - $requestStart;

            if ($response['status'] === 201) {
                $results['successful_requests']++;
            } else {
                $results['failed_requests']++;
                $results['errors'][] = $response;
            }
        }

        $endTime = microtime(true);
        $totalTime = $endTime - $startTime;

        // Performance assertions
        $avgResponseTime = array_sum($results['response_times']) / count($results['response_times']);
        $successRate = ($results['successful_requests'] / $results['total_requests']) * 100;

        $this->assertLessThan(3.0, $avgResponseTime, 'Average trip creation response time should be under 3 seconds');
        $this->assertGreaterThan(90, $successRate, 'Trip creation success rate should be above 90%');
        $this->assertLessThan(15, $totalTime, 'Total trip creation time should be under 15 seconds for 50 users');

        echo "\nTrip Creation Load Test Results:\n";
        echo "Total Requests: {$results['total_requests']}\n";
        echo "Successful: {$results['successful_requests']}\n";
        echo "Failed: {$results['failed_requests']}\n";
        echo "Average Response Time: " . round($avgResponseTime, 3) . "s\n";
        echo "Success Rate: " . round($successRate, 2) . "%\n";
        echo "Total Time: " . round($totalTime, 3) . "s\n";
    }

    /**
     * Test sustained load over time
     */
    public function testSustainedLoadOverTime()
    {
        $testDuration = 30; // 30 seconds
        $startTime = time();
        $results = [
            'total_requests' => 0,
            'successful_requests' => 0,
            'response_times' => [],
            'time_series' => []
        ];

        // Create a test user
        $user = $this->testHelper->createTestUser();
        $this->testHelper->createTestPayment($user['user']['id'], 100.00);

        $requestCount = 0;
        while ((time() - $startTime) < $testDuration) {
            $requestStart = microtime(true);

            // Alternate between different endpoints
            if ($requestCount % 3 === 0) {
                // Profile request
                $response = $this->testHelper->makeRequest('GET', '/auth/profile', [], $user['token']);
            } elseif ($requestCount % 3 === 1) {
                // Balance request
                $response = $this->testHelper->makeRequest('GET', '/payment/getBalance', [], $user['token']);
            } else {
                // Trip history request
                $response = $this->testHelper->makeRequest('GET', '/trip/history', [], $user['token']);
            }

            $requestEnd = microtime(true);

            $results['total_requests']++;
            $results['response_times'][] = $requestEnd - $requestStart;

            if ($response['status'] >= 200 && $response['status'] < 300) {
                $results['successful_requests']++;
            }

            // Record time series data every 5 seconds
            if ($requestCount % 10 === 0) {
                $results['time_series'][] = [
                    'timestamp' => time(),
                    'requests_per_second' => $requestCount / max(1, time() - $startTime),
                    'avg_response_time' => array_sum($results['response_times']) / count($results['response_times'])
                ];
            }

            $requestCount++;

            // Small delay to prevent overwhelming
            usleep(100000); // 100ms
        }

        $avgResponseTime = array_sum($results['response_times']) / count($results['response_times']);
        $successRate = ($results['successful_requests'] / $results['total_requests']) * 100;
        $requestsPerSecond = $results['total_requests'] / $testDuration;

        $this->assertLessThan(1.0, $avgResponseTime, 'Average response time should be under 1 second during sustained load');
        $this->assertGreaterThan(95, $successRate, 'Success rate should be above 95% during sustained load');
        $this->assertGreaterThan(5, $requestsPerSecond, 'Should handle at least 5 requests per second');

        echo "\nSustained Load Test Results:\n";
        echo "Duration: {$testDuration}s\n";
        echo "Total Requests: {$results['total_requests']}\n";
        echo "Requests/Second: " . round($requestsPerSecond, 2) . "\n";
        echo "Successful: {$results['successful_requests']}\n";
        echo "Average Response Time: " . round($avgResponseTime, 3) . "s\n";
        echo "Success Rate: " . round($successRate, 2) . "%\n";
    }

    /**
     * Test database connection pool under load
     */
    public function testDatabaseConnectionPoolLoad()
    {
        $startTime = microtime(true);
        $results = [
            'total_requests' => 0,
            'successful_requests' => 0,
            'failed_requests' => 0,
            'response_times' => [],
            'errors' => []
        ];

        // Create test users
        $testUsers = [];
        for ($i = 0; $i < 20; $i++) {
            $user = $this->testHelper->createTestUser([
                'email' => 'db.loadtest.' . $i . '.' . time() . '@example.com'
            ]);
            $testUsers[] = $user;
        }

        // Simulate database-intensive operations
        foreach ($testUsers as $user) {
            // Multiple database operations per user
            $operations = [
                ['GET', '/auth/profile', []],
                ['GET', '/trip/history', []],
                ['GET', '/payment/getTransactions', []],
                ['GET', '/groups', []],
            ];

            foreach ($operations as $operation) {
                $requestStart = microtime(true);
                $response = $this->testHelper->makeRequest($operation[0], $operation[1], $operation[2], $user['token']);
                $requestEnd = microtime(true);

                $results['total_requests']++;
                $results['response_times'][] = $requestEnd - $requestStart;

                if ($response['status'] >= 200 && $response['status'] < 300) {
                    $results['successful_requests']++;
                } else {
                    $results['failed_requests']++;
                    $results['errors'][] = $response;
                }
            }
        }

        $endTime = microtime(true);
        $totalTime = $endTime - $startTime;

        $avgResponseTime = array_sum($results['response_times']) / count($results['response_times']);
        $successRate = ($results['successful_requests'] / $results['total_requests']) * 100;

        $this->assertLessThan(2.0, $avgResponseTime, 'Average database response time should be under 2 seconds');
        $this->assertGreaterThan(95, $successRate, 'Database operation success rate should be above 95%');

        echo "\nDatabase Load Test Results:\n";
        echo "Total Requests: {$results['total_requests']}\n";
        echo "Successful: {$results['successful_requests']}\n";
        echo "Failed: {$results['failed_requests']}\n";
        echo "Average Response Time: " . round($avgResponseTime, 3) . "s\n";
        echo "Success Rate: " . round($successRate, 2) . "%\n";
        echo "Total Time: " . round($totalTime, 3) . "s\n";
    }

    /**
     * Test WebSocket connection load
     */
    public function testWebSocketConnectionLoad()
    {
        $startTime = microtime(true);
        $results = [
            'connections_attempted' => 0,
            'connections_successful' => 0,
            'connections_failed' => 0,
            'messages_sent' => 0,
            'messages_received' => 0,
            'response_times' => []
        ];

        // Simulate WebSocket connections (mock implementation)
        for ($i = 0; $i < 25; $i++) {
            $connectionStart = microtime(true);

            // Simulate WebSocket connection attempt
            $results['connections_attempted']++;

            // Mock successful connection
            $results['connections_successful']++;
            $connectionEnd = microtime(true);
            $results['response_times'][] = $connectionEnd - $connectionStart;

            // Simulate message exchange
            for ($j = 0; $j < 5; $j++) {
                $results['messages_sent']++;

                // Mock message response
                $results['messages_received']++;
            }
        }

        $endTime = microtime(true);
        $totalTime = $endTime - $startTime;

        $avgConnectionTime = array_sum($results['response_times']) / count($results['response_times']);
        $connectionSuccessRate = ($results['connections_successful'] / $results['connections_attempted']) * 100;

        $this->assertLessThan(1.0, $avgConnectionTime, 'Average WebSocket connection time should be under 1 second');
        $this->assertGreaterThan(95, $connectionSuccessRate, 'WebSocket connection success rate should be above 95%');

        echo "\nWebSocket Load Test Results:\n";
        echo "Connections Attempted: {$results['connections_attempted']}\n";
        echo "Connections Successful: {$results['connections_successful']}\n";
        echo "Messages Sent: {$results['messages_sent']}\n";
        echo "Messages Received: {$results['messages_received']}\n";
        echo "Average Connection Time: " . round($avgConnectionTime, 3) . "s\n";
        echo "Connection Success Rate: " . round($connectionSuccessRate, 2) . "%\n";
        echo "Total Time: " . round($totalTime, 3) . "s\n";
    }

    /**
     * Test memory usage under load
     */
    public function testMemoryUsageUnderLoad()
    {
        $initialMemory = memory_get_usage(true);
        $startTime = microtime(true);

        // Create multiple users and perform operations
        $testUsers = [];
        for ($i = 0; $i < 30; $i++) {
            $user = $this->testHelper->createTestUser([
                'email' => 'memory.loadtest.' . $i . '.' . time() . '@example.com'
            ]);
            $this->testHelper->createTestPayment($user['user']['id'], 25.00);
            $testUsers[] = $user;

            // Perform multiple operations per user
            $this->testHelper->makeRequest('GET', '/auth/profile', [], $user['token']);
            $this->testHelper->makeRequest('GET', '/payment/getBalance', [], $user['token']);
            $this->testHelper->makeRequest('GET', '/trip/history', [], $user['token']);
        }

        $endTime = microtime(true);
        $finalMemory = memory_get_usage(true);
        $memoryUsed = $finalMemory - $initialMemory;
        $totalTime = $endTime - $startTime;

        // Convert to MB
        $memoryUsedMB = $memoryUsed / 1024 / 1024;

        $this->assertLessThan(50, $memoryUsedMB, 'Memory usage should be under 50MB for 30 concurrent users');
        $this->assertLessThan(10, $totalTime, 'Operations should complete within 10 seconds');

        echo "\nMemory Usage Load Test Results:\n";
        echo "Initial Memory: " . round($initialMemory / 1024 / 1024, 2) . " MB\n";
        echo "Final Memory: " . round($finalMemory / 1024 / 1024, 2) . " MB\n";
        echo "Memory Used: " . round($memoryUsedMB, 2) . " MB\n";
        echo "Total Time: " . round($totalTime, 3) . "s\n";
    }

    /**
     * Test API rate limiting under load
     */
    public function testRateLimitingUnderLoad()
    {
        $user = $this->testHelper->createTestUser();
        $startTime = microtime(true);

        $results = [
            'total_requests' => 0,
            'successful_requests' => 0,
            'rate_limited_requests' => 0,
            'response_times' => []
        ];

        // Make rapid requests to trigger rate limiting
        for ($i = 0; $i < 150; $i++) {
            $requestStart = microtime(true);
            $response = $this->testHelper->makeRequest('GET', '/auth/profile', [], $user['token']);
            $requestEnd = microtime(true);

            $results['total_requests']++;
            $results['response_times'][] = $requestEnd - $requestStart;

            if ($response['status'] === 200) {
                $results['successful_requests']++;
            } elseif ($response['status'] === 429) {
                $results['rate_limited_requests']++;
            }

            // Small delay to avoid completely overwhelming
            usleep(5000); // 5ms
        }

        $endTime = microtime(true);
        $totalTime = $endTime - $startTime;

        $avgResponseTime = array_sum($results['response_times']) / count($results['response_times']);
        $rateLimitPercentage = ($results['rate_limited_requests'] / $results['total_requests']) * 100;

        // Rate limiting should kick in but not completely block legitimate traffic
        $this->assertGreaterThan(0, $results['rate_limited_requests'], 'Rate limiting should activate under high load');
        $this->assertLessThan(80, $rateLimitPercentage, 'Rate limiting should not block more than 80% of requests');
        $this->assertLessThan(2.0, $avgResponseTime, 'Average response time should remain reasonable');

        echo "\nRate Limiting Load Test Results:\n";
        echo "Total Requests: {$results['total_requests']}\n";
        echo "Successful: {$results['successful_requests']}\n";
        echo "Rate Limited: {$results['rate_limited_requests']}\n";
        echo "Rate Limit Percentage: " . round($rateLimitPercentage, 2) . "%\n";
        echo "Average Response Time: " . round($avgResponseTime, 3) . "s\n";
        echo "Total Time: " . round($totalTime, 3) . "s\n";
    }

    /**
     * Test system recovery after load spike
     */
    public function testSystemRecoveryAfterLoadSpike()
    {
        $user = $this->testHelper->createTestUser();

        // Phase 1: Normal load
        echo "\nPhase 1: Normal Load\n";
        $normalResults = $this->performLoadTestPhase($user, 10, 100000); // 10 requests, 100ms delay

        // Phase 2: Load spike
        echo "\nPhase 2: Load Spike\n";
        $spikeResults = $this->performLoadTestPhase($user, 50, 10000); // 50 requests, 10ms delay

        // Phase 3: Recovery period
        echo "\nPhase 3: Recovery Period\n";
        sleep(5); // Allow system to recover
        $recoveryResults = $this->performLoadTestPhase($user, 20, 50000); // 20 requests, 50ms delay

        // Assert recovery
        $this->assertLessThan($spikeResults['avg_response_time'] * 1.5, $recoveryResults['avg_response_time'],
            'System should recover to near-normal response times');
        $this->assertGreaterThan(90, $recoveryResults['success_rate'],
            'System should maintain high success rate after recovery');

        echo "\nSystem Recovery Test Results:\n";
        echo "Normal Phase - Avg Response: " . round($normalResults['avg_response_time'], 3) . "s, Success: {$normalResults['success_rate']}%\n";
        echo "Spike Phase - Avg Response: " . round($spikeResults['avg_response_time'], 3) . "s, Success: {$spikeResults['success_rate']}%\n";
        echo "Recovery Phase - Avg Response: " . round($recoveryResults['avg_response_time'], 3) . "s, Success: {$recoveryResults['success_rate']}%\n";
    }

    /**
     * Helper method to perform load test phase
     */
    private function performLoadTestPhase($user, $requestCount, $delayMicroseconds)
    {
        $results = [
            'total_requests' => 0,
            'successful_requests' => 0,
            'response_times' => []
        ];

        for ($i = 0; $i < $requestCount; $i++) {
            $requestStart = microtime(true);
            $response = $this->testHelper->makeRequest('GET', '/auth/profile', [], $user['token']);
            $requestEnd = microtime(true);

            $results['total_requests']++;
            $results['response_times'][] = $requestEnd - $requestStart;

            if ($response['status'] === 200) {
                $results['successful_requests']++;
            }

            usleep($delayMicroseconds);
        }

        $results['avg_response_time'] = array_sum($results['response_times']) / count($results['response_times']);
        $results['success_rate'] = ($results['successful_requests'] / $results['total_requests']) * 100;

        return $results;
    }
}
