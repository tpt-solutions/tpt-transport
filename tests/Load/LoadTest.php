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
    use WritesReport;

    private $testHelper;
    private $baseUrl;
    private $concurrentUsers = 50;
    private $testDuration = 60; // seconds

    protected function setUp(): void
    {
        $this->testHelper = new TestHelper();
        $this->baseUrl = 'http://localhost:8000'; // Adjust based on your setup
        // Load is generated from one IP; the credential/write/read policies would throttle it
        $this->testHelper->setRateLimitPoliciesActive(false);
    }

    protected function tearDown(): void
    {
        $this->testHelper->setRateLimitPoliciesActive(true);
        // A 429 blocks the client IP for an hour (rate_limits.blocked_until); clear it for later tests
        $this->testHelper->resetRateLimits();
        $this->testHelper->cleanup();
    }

    /**
     * Test concurrent user authentication load
     */
    public function testConcurrentUserAuthenticationLoad()
    {
        $results = [
            'total_requests' => 0,
            'successful_requests' => 0,
            'failed_requests' => 0,
            'response_times' => [],
            'errors' => []
        ];

        // Create multiple user accounts for testing (fixture setup, not timed)
        $testUsers = [];
        for ($i = 0; $i < $this->concurrentUsers; $i++) {
            $user = $this->testHelper->createTestUser([
                'email' => 'loadtest.user.' . $i . '.' . time() . '@example.com'
            ]);
            $testUsers[] = $user;
        }

        // Simulate concurrent login attempts; only the requests are timed
        $startTime = microtime(true);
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
        // Logins run sequentially and each verifies a bcrypt hash (BCRYPT_COST 12, about 0.3 s each),
        // so 50 logins take about 15 s. The budget is 20 s: it catches regressions, not bcrypt cost.
        $this->assertLessThan(20, $totalTime, 'Total authentication time should be under 20 seconds for 50 users');

        // Log results for analysis
        $this->report("\nAuthentication Load Test Results:\n");
        $this->report("Total Requests: {$results['total_requests']}\n");
        $this->report("Successful: {$results['successful_requests']}\n");
        $this->report("Failed: {$results['failed_requests']}\n");
        $this->report("Average Response Time: " . round($avgResponseTime, 3) . "s\n");
        $this->report("Success Rate: " . round($successRate, 2) . "%\n");
        $this->report("Total Time: " . round($totalTime, 3) . "s\n");
    }

    /**
     * Test concurrent trip creation load
     */
    public function testConcurrentTripCreationLoad()
    {
        $results = [
            'total_requests' => 0,
            'successful_requests' => 0,
            'failed_requests' => 0,
            'response_times' => [],
            'errors' => []
        ];

        // Create test users and add funds (fixture setup, not timed)
        $testUsers = [];
        for ($i = 0; $i < $this->concurrentUsers; $i++) {
            $user = $this->testHelper->createTestUser([
                'email' => 'trip.loadtest.' . $i . '.' . time() . '@example.com'
            ]);
            $this->testHelper->createTestPayment($user['user']['id'], 50.00);
            $testUsers[] = $user;
        }

        // Simulate concurrent trip creation; only the requests are timed
        $startTime = microtime(true);
        foreach ($testUsers as $index => $user) {
            $tripData = [
                'start_location' => [
                    'lat' => 40.7128 + ($index * 0.001),
                    'lng' => -74.0060 + ($index * 0.001)
                ],
                'checkin_method' => 'manual'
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

        $this->report("\nTrip Creation Load Test Results:\n");
        $this->report("Total Requests: {$results['total_requests']}\n");
        $this->report("Successful: {$results['successful_requests']}\n");
        $this->report("Failed: {$results['failed_requests']}\n");
        $this->report("Average Response Time: " . round($avgResponseTime, 3) . "s\n");
        $this->report("Success Rate: " . round($successRate, 2) . "%\n");
        $this->report("Total Time: " . round($totalTime, 3) . "s\n");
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

        $this->report("\nSustained Load Test Results:\n");
        $this->report("Duration: {$testDuration}s\n");
        $this->report("Total Requests: {$results['total_requests']}\n");
        $this->report("Requests/Second: " . round($requestsPerSecond, 2) . "\n");
        $this->report("Successful: {$results['successful_requests']}\n");
        $this->report("Average Response Time: " . round($avgResponseTime, 3) . "s\n");
        $this->report("Success Rate: " . round($successRate, 2) . "%\n");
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
                ['POST', '/group/myGroups', []],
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

        $this->report("\nDatabase Load Test Results:\n");
        $this->report("Total Requests: {$results['total_requests']}\n");
        $this->report("Successful: {$results['successful_requests']}\n");
        $this->report("Failed: {$results['failed_requests']}\n");
        $this->report("Average Response Time: " . round($avgResponseTime, 3) . "s\n");
        $this->report("Success Rate: " . round($successRate, 2) . "%\n");
        $this->report("Total Time: " . round($totalTime, 3) . "s\n");
    }

    /**
     * Test memory usage under load
     */
    public function testMemoryUsageUnderLoad()
    {
        $initialMemory = memory_get_usage(true);

        // Create multiple users and perform operations
        $testUsers = [];
        $requestTime = 0.0;
        for ($i = 0; $i < 30; $i++) {
            $user = $this->testHelper->createTestUser([
                'email' => 'memory.loadtest.' . $i . '.' . time() . '@example.com'
            ]);
            $this->testHelper->createTestPayment($user['user']['id'], 25.00);
            $testUsers[] = $user;

            // Perform multiple operations per user; only these requests are timed
            $requestStart = microtime(true);
            $this->testHelper->makeRequest('GET', '/auth/profile', [], $user['token']);
            $this->testHelper->makeRequest('GET', '/payment/getBalance', [], $user['token']);
            $this->testHelper->makeRequest('GET', '/trip/history', [], $user['token']);
            $requestTime += microtime(true) - $requestStart;
        }

        $finalMemory = memory_get_usage(true);
        $memoryUsed = $finalMemory - $initialMemory;
        $totalTime = $requestTime;

        // Convert to MB
        $memoryUsedMB = $memoryUsed / 1024 / 1024;

        $this->assertLessThan(50, $memoryUsedMB, 'Memory usage should be under 50MB for 30 concurrent users');
        $this->assertLessThan(10, $totalTime, 'Operations should complete within 10 seconds');

        $this->report("\nMemory Usage Load Test Results:\n");
        $this->report("Initial Memory: " . round($initialMemory / 1024 / 1024, 2) . " MB\n");
        $this->report("Final Memory: " . round($finalMemory / 1024 / 1024, 2) . " MB\n");
        $this->report("Memory Used: " . round($memoryUsedMB, 2) . " MB\n");
        $this->report("Total Time: " . round($totalTime, 3) . "s\n");
    }

    /**
     * Test API rate limiting under load
     */
    public function testRateLimitingUnderLoad()
    {
        $user = $this->testHelper->createTestUser();
        // This test needs the limits on; setUp turns them off for the other load tests
        $this->testHelper->setRateLimitPoliciesActive(true);
        $startTime = microtime(true);

        $results = [
            'total_requests' => 0,
            'successful_requests' => 0,
            'rate_limited_requests' => 0,
            'response_times' => []
        ];

        // Make rapid requests to trigger rate limiting
        // api-reads allows 600 GETs per 60-second window. The run takes about 20 s, so it spans at
        // most two windows, and one of them must hold at least 650 of these 1300 requests.
        for ($i = 0; $i < 1300; $i++) {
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

        $this->report("\nRate Limiting Load Test Results:\n");
        $this->report("Total Requests: {$results['total_requests']}\n");
        $this->report("Successful: {$results['successful_requests']}\n");
        $this->report("Rate Limited: {$results['rate_limited_requests']}\n");
        $this->report("Rate Limit Percentage: " . round($rateLimitPercentage, 2) . "%\n");
        $this->report("Average Response Time: " . round($avgResponseTime, 3) . "s\n");
        $this->report("Total Time: " . round($totalTime, 3) . "s\n");
    }

    /**
     * Test system recovery after load spike
     */
    public function testSystemRecoveryAfterLoadSpike()
    {
        $user = $this->testHelper->createTestUser();

        // Phase 1: Normal load
        $this->report("\nPhase 1: Normal Load\n");
        $normalResults = $this->performLoadTestPhase($user, 10, 100000); // 10 requests, 100ms delay

        // Phase 2: Load spike
        $this->report("\nPhase 2: Load Spike\n");
        $spikeResults = $this->performLoadTestPhase($user, 50, 10000); // 50 requests, 10ms delay

        // Phase 3: Recovery period
        $this->report("\nPhase 3: Recovery Period\n");
        sleep(5); // Allow system to recover
        $recoveryResults = $this->performLoadTestPhase($user, 20, 50000); // 20 requests, 50ms delay

        // Assert recovery
        $this->assertLessThan($spikeResults['avg_response_time'] * 1.5, $recoveryResults['avg_response_time'],
            'System should recover to near-normal response times');
        $this->assertGreaterThan(90, $recoveryResults['success_rate'],
            'System should maintain high success rate after recovery');

        $this->report("\nSystem Recovery Test Results:\n");
        $this->report("Normal Phase - Avg Response: " . round($normalResults['avg_response_time'], 3) . "s, Success: {$normalResults['success_rate']}%\n");
        $this->report("Spike Phase - Avg Response: " . round($spikeResults['avg_response_time'], 3) . "s, Success: {$spikeResults['success_rate']}%\n");
        $this->report("Recovery Phase - Avg Response: " . round($recoveryResults['avg_response_time'], 3) . "s, Success: {$recoveryResults['success_rate']}%\n");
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
