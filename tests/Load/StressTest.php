<?php

namespace Tests\Load;

use PHPUnit\Framework\Attributes\CoversNothing;

use PHPUnit\Framework\TestCase;
use Tests\Integration\TestHelper;

/**
 * Stress Testing for System Limits
 * Tests system behavior at breaking points and under extreme conditions
 */
#[CoversNothing]
class StressTest extends TestCase
{
    use WritesReport;

    private $testHelper;
    private $maxConcurrentUsers = 100;
    private $stressDuration = 120; // 2 minutes

    protected function setUp(): void
    {
        $this->testHelper = new TestHelper();
        // Stress load is generated from one IP; the seeded policies would throttle it
        $this->testHelper->setRateLimitPoliciesActive(false);
    }

    protected function tearDown(): void
    {
        $this->testHelper->setRateLimitPoliciesActive(true);
        $this->testHelper->cleanup();
    }

    /**
     * Test maximum concurrent user load
     */
    public function testMaximumConcurrentUserLoad()
    {
        $startTime = microtime(true);
        $results = [
            'total_users' => $this->maxConcurrentUsers,
            'successful_operations' => 0,
            'failed_operations' => 0,
            'response_times' => [],
            'errors' => []
        ];

        // Create maximum number of test users
        $testUsers = [];
        for ($i = 0; $i < $this->maxConcurrentUsers; $i++) {
            $user = $this->testHelper->createTestUser([
                'email' => 'stress.user.' . $i . '.' . time() . '@example.com'
            ]);
            $this->testHelper->createTestPayment($user['user']['id'], 10.00);
            $testUsers[] = $user;
        }

        // Perform concurrent operations
        foreach ($testUsers as $index => $user) {
            $operationStart = microtime(true);

            // Perform multiple operations per user
            $operations = [
                $this->testHelper->makeRequest('GET', '/auth/profile', [], $user['token']),
                $this->testHelper->makeRequest('GET', '/payment/getBalance', [], $user['token']),
                $this->testHelper->makeRequest('POST', '/trip/start', [
                    'start_location' => [
                        'lat' => 40.7128 + ($index * 0.0001),
                        'lng' => -74.0060 + ($index * 0.0001)
                    ],
                    'checkin_method' => 'manual'
                ], $user['token'])
            ];

            $operationEnd = microtime(true);
            $operationTime = $operationEnd - $operationStart;

            $results['response_times'][] = $operationTime;

            // Count successful operations
            $successfulOps = 0;
            foreach ($operations as $response) {
                if ($response['status'] >= 200 && $response['status'] < 300) {
                    $successfulOps++;
                } else {
                    $results['errors'][] = $response;
                }
            }

            $results['successful_operations'] += $successfulOps;
            $results['failed_operations'] += (count($operations) - $successfulOps);
        }

        $endTime = microtime(true);
        $totalTime = $endTime - $startTime;

        $avgResponseTime = array_sum($results['response_times']) / count($results['response_times']);
        $successRate = ($results['successful_operations'] / ($results['successful_operations'] + $results['failed_operations'])) * 100;

        // Stress test assertions - more lenient than normal load tests
        $this->assertLessThan(10.0, $avgResponseTime, 'Average response time should be under 10 seconds under maximum load');
        $this->assertGreaterThan(70, $successRate, 'Success rate should be above 70% under maximum load');

        $this->report("\nMaximum Concurrent User Load Test Results:\n");
        $this->report("Total Users: {$results['total_users']}\n");
        $this->report("Successful Operations: {$results['successful_operations']}\n");
        $this->report("Failed Operations: {$results['failed_operations']}\n");
        $this->report("Average Response Time: " . round($avgResponseTime, 3) . "s\n");
        $this->report("Success Rate: " . round($successRate, 2) . "%\n");
        $this->report("Total Time: " . round($totalTime, 3) . "s\n");
    }

    /**
     * Test database stress with complex queries
     */
    public function testDatabaseStressWithComplexQueries()
    {
        $startTime = microtime(true);
        $results = [
            'total_queries' => 0,
            'successful_queries' => 0,
            'failed_queries' => 0,
            'response_times' => [],
            'memory_usage' => []
        ];

        // Create test data
        $testUsers = [];
        for ($i = 0; $i < 50; $i++) {
            $user = $this->testHelper->createTestUser([
                'email' => 'db.stress.' . $i . '.' . time() . '@example.com'
            ]);

            // The API allows one active trip per user, so each user gets one trip
            $this->testHelper->createTestTrip($user['user']['id']);

            $testUsers[] = $user;
        }

        // Perform complex database operations
        foreach ($testUsers as $user) {
            $complexQueries = [
                // Complex trip history with joins
                ['GET', '/trip/history?limit=50', []],
                // Complex payment history
                ['GET', '/payment/getTransactions?limit=50', []],
                // Complex group operations
                ['POST', '/group/myGroups', []],
                // Complex analytics query
                ['GET', '/support/getUserTickets?limit=50', []]
            ];

            foreach ($complexQueries as $query) {
                $queryStart = microtime(true);
                $response = $this->testHelper->makeRequest($query[0], $query[1], $query[2], $user['token']);
                $queryEnd = microtime(true);

                $results['total_queries']++;
                $results['response_times'][] = $queryEnd - $queryStart;

                if ($response['status'] >= 200 && $response['status'] < 300) {
                    $results['successful_queries']++;
                } else {
                    $results['failed_queries']++;
                }

                // Track memory usage
                $results['memory_usage'][] = memory_get_usage(true);
            }
        }

        $endTime = microtime(true);
        $totalTime = $endTime - $startTime;

        $avgResponseTime = array_sum($results['response_times']) / count($results['response_times']);
        $successRate = ($results['successful_queries'] / $results['total_queries']) * 100;
        $avgMemoryUsage = array_sum($results['memory_usage']) / count($results['memory_usage']);
        $memoryUsageMB = $avgMemoryUsage / 1024 / 1024;

        $this->assertLessThan(5.0, $avgResponseTime, 'Complex queries should complete within 5 seconds');
        $this->assertGreaterThan(80, $successRate, 'Complex query success rate should be above 80%');
        $this->assertLessThan(100, $memoryUsageMB, 'Memory usage should be under 100MB during complex queries');

        $this->report("\nDatabase Stress Test Results:\n");
        $this->report("Total Queries: {$results['total_queries']}\n");
        $this->report("Successful Queries: {$results['successful_queries']}\n");
        $this->report("Failed Queries: {$results['failed_queries']}\n");
        $this->report("Average Response Time: " . round($avgResponseTime, 3) . "s\n");
        $this->report("Success Rate: " . round($successRate, 2) . "%\n");
        $this->report("Average Memory Usage: " . round($memoryUsageMB, 2) . " MB\n");
        $this->report("Total Time: " . round($totalTime, 3) . "s\n");
    }

    /**
     * Test file upload stress
     */
    public function testFileUploadStress()
    {
        $startTime = microtime(true);
        $results = [
            'total_uploads' => 0,
            'successful_uploads' => 0,
            'failed_uploads' => 0,
            'response_times' => [],
            'file_sizes' => []
        ];

        $user = $this->testHelper->createTestUser();

        // Create support ticket for file uploads
        $ticketData = [
            'subject' => 'File upload stress test',
            'description' => 'Testing file upload under stress',
            // category_id must be the UUID of an active support_categories row
            'category_id' => $this->testHelper->executeQuery('SELECT id FROM support_categories WHERE is_active = true LIMIT 1')[0]['id'],
            'priority' => 'low'
        ];

        $ticketResponse = $this->testHelper->makeRequest('POST', '/support/createTicket', $ticketData, $user['token']);
        // POST /support/createTicket returns the new id as data.ticket_id
        $ticketId = $ticketResponse['data']['ticket_id'] ?? null;

        // Simulate multiple file uploads. A ticket accepts at most 10 files (MAX_FILES_PER_TICKET),
        // so start a new ticket every 10 uploads.
        for ($i = 0; $i < 20; $i++) {
            if ($i > 0 && $i % 10 === 0) {
                $ticketId = $this->createSupportTicket($user);
            }
            $uploadStart = microtime(true);

            // Simulate file upload (mock data)
            $fileData = [
                'file_name' => 'stress_test_file_' . $i . '.jpg',
                'file_size' => rand(100000, 5000000), // 100KB to 5MB
                'file_type' => 'image/jpeg',
                // Mock JPEG: the server checks the content's magic bytes against the .jpg extension
                'file_content' => base64_encode("\xFF\xD8\xFF\xE0" . str_repeat("\x00", 99996))
            ];

            $uploadResponse = $this->testHelper->makeRequest('POST', '/support/uploadAttachment/' . $ticketId, $fileData, $user['token']);
            $uploadEnd = microtime(true);

            $results['total_uploads']++;
            $results['response_times'][] = $uploadEnd - $uploadStart;
            $results['file_sizes'][] = $fileData['file_size'];

            if ($uploadResponse['status'] === 201) {
                $results['successful_uploads']++;
            } else {
                $results['failed_uploads']++;
            }
        }

        $endTime = microtime(true);
        $totalTime = $endTime - $startTime;

        $avgResponseTime = array_sum($results['response_times']) / count($results['response_times']);
        $successRate = ($results['successful_uploads'] / $results['total_uploads']) * 100;
        $avgFileSize = array_sum($results['file_sizes']) / count($results['file_sizes']);
        $totalDataTransferred = array_sum($results['file_sizes']);

        $this->assertLessThan(5.0, $avgResponseTime, 'File upload response time should be under 5 seconds');
        $this->assertGreaterThan(85, $successRate, 'File upload success rate should be above 85%');

        $this->report("\nFile Upload Stress Test Results:\n");
        $this->report("Total Uploads: {$results['total_uploads']}\n");
        $this->report("Successful Uploads: {$results['successful_uploads']}\n");
        $this->report("Failed Uploads: {$results['failed_uploads']}\n");
        $this->report("Average Response Time: " . round($avgResponseTime, 3) . "s\n");
        $this->report("Success Rate: " . round($successRate, 2) . "%\n");
        $this->report("Average File Size: " . round($avgFileSize / 1024, 2) . " KB\n");
        $this->report("Total Data Transferred: " . round($totalDataTransferred / 1024 / 1024, 2) . " MB\n");
        $this->report("Total Time: " . round($totalTime, 3) . "s\n");
    }

    /**
     * Test API endpoint stress with mixed operations
     */
    public function testAPIEndpointStressWithMixedOperations()
    {
        $startTime = microtime(true);
        $results = [
            'total_operations' => 0,
            'successful_operations' => 0,
            'failed_operations' => 0,
            'response_times' => [],
            'endpoint_stats' => []
        ];

        $user = $this->testHelper->createTestUser();
        $this->testHelper->createTestPayment($user['user']['id'], 100.00);

        $endpoints = [
            ['GET', '/auth/profile'],
            ['GET', '/payment/getBalance'],
            ['GET', '/trip/history'],
            ['POST', '/group/myGroups'],
            ['GET', '/payment/getMethods'],
            ['GET', '/support/getUserTickets'],
        ];

        // Perform rapid mixed operations
        for ($i = 0; $i < 200; $i++) {
            $endpoint = $endpoints[$i % count($endpoints)];
            $operationStart = microtime(true);

            $response = $this->testHelper->makeRequest($endpoint[0], $endpoint[1], [], $user['token']);
            $operationEnd = microtime(true);

            $results['total_operations']++;
            $results['response_times'][] = $operationEnd - $operationStart;

            $endpointKey = $endpoint[0] . ' ' . $endpoint[1];
            if (!isset($results['endpoint_stats'][$endpointKey])) {
                $results['endpoint_stats'][$endpointKey] = ['count' => 0, 'success' => 0, 'total_time' => 0];
            }

            $results['endpoint_stats'][$endpointKey]['count']++;
            $results['endpoint_stats'][$endpointKey]['total_time'] += ($operationEnd - $operationStart);

            if ($response['status'] >= 200 && $response['status'] < 300) {
                $results['successful_operations']++;
                $results['endpoint_stats'][$endpointKey]['success']++;
            } else {
                $results['failed_operations']++;
            }

            // Small delay to prevent complete overwhelming
            usleep(2000); // 2ms
        }

        $endTime = microtime(true);
        $totalTime = $endTime - $startTime;

        $avgResponseTime = array_sum($results['response_times']) / count($results['response_times']);
        $successRate = ($results['successful_operations'] / $results['total_operations']) * 100;
        $operationsPerSecond = $results['total_operations'] / $totalTime;

        $this->assertLessThan(2.0, $avgResponseTime, 'Average API response time should be under 2 seconds');
        $this->assertGreaterThan(90, $successRate, 'API success rate should be above 90%');
        $this->assertGreaterThan(20, $operationsPerSecond, 'Should handle at least 20 operations per second');

        $this->report("\nAPI Endpoint Stress Test Results:\n");
        $this->report("Total Operations: {$results['total_operations']}\n");
        $this->report("Successful Operations: {$results['successful_operations']}\n");
        $this->report("Failed Operations: {$results['failed_operations']}\n");
        $this->report("Operations/Second: " . round($operationsPerSecond, 2) . "\n");
        $this->report("Average Response Time: " . round($avgResponseTime, 3) . "s\n");
        $this->report("Success Rate: " . round($successRate, 2) . "%\n");
        $this->report("Total Time: " . round($totalTime, 3) . "s\n");

        $this->report("\nEndpoint Statistics:\n");
        foreach ($results['endpoint_stats'] as $endpoint => $stats) {
            $endpointSuccessRate = ($stats['success'] / $stats['count']) * 100;
            $avgEndpointTime = $stats['total_time'] / $stats['count'];
            $this->report("$endpoint: {$stats['count']} requests, " . round($endpointSuccessRate, 1) . "% success, " . round($avgEndpointTime, 3) . "s avg\n");
        }
    }

    /**
     * Test system degradation under prolonged stress
     */
    public function testSystemDegradationUnderProlongedStress()
    {
        $stressDuration = 60; // 1 minute
        $startTime = time();
        $results = [
            'time_series' => [],
            'degradation_metrics' => []
        ];

        $user = $this->testHelper->createTestUser();

        $baselineResponseTime = null;
        $baselineSuccessRate = null;

        while ((time() - $startTime) < $stressDuration) {
            $intervalStart = microtime(true);
            $intervalResults = [
                'requests' => 0,
                'successful' => 0,
                'response_times' => []
            ];

            // Perform operations in this interval
            for ($i = 0; $i < 10; $i++) {
                $requestStart = microtime(true);
                $response = $this->testHelper->makeRequest('GET', '/auth/profile', [], $user['token']);
                $requestEnd = microtime(true);

                $intervalResults['requests']++;
                $intervalResults['response_times'][] = $requestEnd - $requestStart;

                if ($response['status'] === 200) {
                    $intervalResults['successful']++;
                }
            }

            $intervalEnd = microtime(true);
            $intervalTime = $intervalEnd - $intervalStart;

            $avgResponseTime = array_sum($intervalResults['response_times']) / count($intervalResults['response_times']);
            $successRate = ($intervalResults['successful'] / $intervalResults['requests']) * 100;

            // Store baseline metrics from first interval
            if ($baselineResponseTime === null) {
                $baselineResponseTime = $avgResponseTime;
                $baselineSuccessRate = $successRate;
            }

            $results['time_series'][] = [
                'timestamp' => time(),
                'avg_response_time' => $avgResponseTime,
                'success_rate' => $successRate,
                'response_time_degradation' => $baselineResponseTime > 0 ? $avgResponseTime / $baselineResponseTime : null,
                'success_rate_degradation' => $baselineSuccessRate > 0 ? $successRate / $baselineSuccessRate : null
            ];

            // Brief pause between intervals
            usleep(100000); // 100ms
        }

        // Analyze degradation
        $finalMetrics = end($results['time_series']);
        $overallDegradation = $finalMetrics['response_time_degradation'];
        $successDegradation = $finalMetrics['success_rate_degradation'];

        $this->assertLessThan(3.0, $overallDegradation, 'Response time degradation should be less than 3x baseline');
        $this->assertGreaterThan(0.8, $successDegradation, 'Success rate should not degrade below 80% of baseline');

        $this->report("\nSystem Degradation Test Results:\n");
        $this->report("Test Duration: {$stressDuration}s\n");
        $this->report("Baseline Response Time: " . round($baselineResponseTime, 3) . "s\n");
        $this->report("Baseline Success Rate: " . round($baselineSuccessRate, 2) . "%\n");
        $this->report("Final Response Time: " . round($finalMetrics['avg_response_time'], 3) . "s\n");
        $this->report("Final Success Rate: " . round($finalMetrics['success_rate'], 2) . "%\n");
        $this->report("Response Time Degradation: " . round($overallDegradation, 2) . "x\n");
        $this->report("Success Rate Degradation: " . round($successDegradation, 2) . "x\n");
    }

    /**
     * Create a support ticket for the user and return its id
     */
    private function createSupportTicket($user): string
    {
        $response = $this->testHelper->makeRequest('POST', '/support/createTicket', [
            'subject' => 'File upload stress test',
            'description' => 'Testing file upload under stress',
            // category_id must be the UUID of an active support_categories row
            'category_id' => $this->testHelper->executeQuery('SELECT id FROM support_categories WHERE is_active = true LIMIT 1')[0]['id'],
            'priority' => 'low'
        ], $user['token']);

        return $response['data']['ticket_id'];
    }

    /**
     * Test memory leak detection under stress
     */
    public function testMemoryLeakDetectionUnderStress()
    {
        $initialMemory = memory_get_usage(true);
        $startTime = microtime(true);

        $memoryCheckpoints = [];
        $user = $this->testHelper->createTestUser();

        // Perform operations and monitor memory usage
        for ($i = 0; $i < 100; $i++) {
            // Perform memory-intensive operations
            $this->testHelper->makeRequest('GET', '/auth/profile', [], $user['token']);
            $this->testHelper->makeRequest('GET', '/trip/history', [], $user['token']);
            $this->testHelper->makeRequest('GET', '/payment/getTransactions', [], $user['token']);

            // Record memory usage every 10 operations
            if ($i % 10 === 0) {
                $currentMemory = memory_get_usage(true);
                $memoryCheckpoints[] = [
                    'operation' => $i,
                    'memory_used' => $currentMemory,
                    'memory_mb' => $currentMemory / 1024 / 1024
                ];
            }
        }

        $endTime = microtime(true);
        $finalMemory = memory_get_usage(true);
        $totalTime = $endTime - $startTime;

        $memoryIncrease = $finalMemory - $initialMemory;
        $memoryIncreaseMB = $memoryIncrease / 1024 / 1024;

        // Check for memory leaks (significant increase over time)
        $firstCheckpoint = $memoryCheckpoints[0]['memory_used'];
        $lastCheckpoint = end($memoryCheckpoints)['memory_used'];
        $memoryGrowth = $lastCheckpoint - $firstCheckpoint;
        $memoryGrowthMB = $memoryGrowth / 1024 / 1024;

        $this->assertLessThan(10, $memoryIncreaseMB, 'Total memory increase should be under 10MB');
        $this->assertLessThan(5, $memoryGrowthMB, 'Memory growth over time should be under 5MB (potential leak)');

        $this->report("\nMemory Leak Detection Test Results:\n");
        $this->report("Initial Memory: " . round($initialMemory / 1024 / 1024, 2) . " MB\n");
        $this->report("Final Memory: " . round($finalMemory / 1024 / 1024, 2) . " MB\n");
        $this->report("Memory Increase: " . round($memoryIncreaseMB, 2) . " MB\n");
        $this->report("Memory Growth (first to last): " . round($memoryGrowthMB, 2) . " MB\n");
        $this->report("Total Time: " . round($totalTime, 3) . "s\n");

        $this->report("\nMemory Checkpoints:\n");
        foreach ($memoryCheckpoints as $checkpoint) {
            $this->report("Operation {$checkpoint['operation']}: {$checkpoint['memory_mb']} MB\n");
        }
    }
}
