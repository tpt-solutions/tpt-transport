<?php

/**
 * TPT Transport - Test Bootstrap
 * Sets up the testing environment and loads necessary dependencies
 */

// Set error reporting for tests
error_reporting(E_ALL & ~E_DEPRECATED & ~E_STRICT);
ini_set('display_errors', '1');

// Define test environment constants
define('TESTING', true);
define('APP_ENV', 'testing');

// Set up autoloading
require_once __DIR__ . '/../backend/autoload.php';

// Load test configuration
require_once __DIR__ . '/config.php';

// Set up test database connection
try {
    $pdo = new PDO(
        'pgsql:host=' . getenv('DB_HOST', 'localhost') .
        ';port=' . getenv('DB_PORT', '5432') .
        ';dbname=' . getenv('DB_NAME', 'tpt_test'),
        getenv('DB_USER', 'postgres'),
        getenv('DB_PASSWORD', ''),
        [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]
    );

    // Store PDO instance globally for tests
    $GLOBALS['test_pdo'] = $pdo;

} catch (PDOException $e) {
    die('Test database connection failed: ' . $e->getMessage());
}

// Load test utilities
require_once __DIR__ . '/Integration/TestHelper.php';

// Set up test environment variables
putenv('APP_ENV=testing');
putenv('DB_NAME=tpt_test');
putenv('API_BASE_URL=http://localhost:8000/api/v1');

// Clean up function for test isolation
function cleanupTestData() {
    if (isset($GLOBALS['test_pdo'])) {
        $pdo = $GLOBALS['test_pdo'];

        // Truncate test tables in correct order (respecting foreign keys)
        $tables = [
            'audit_logs',
            'payment_transactions',
            'trip_logs',
            'user_groups',
            'groups',
            'support_ticket_messages',
            'support_tickets',
            'user_sessions',
            'user_roles',
            'roles',
            'trips',
            'users'
        ];

        foreach ($tables as $table) {
            try {
                $pdo->exec("TRUNCATE TABLE $table CASCADE");
            } catch (PDOException $e) {
                // Some tables might not exist, continue
                continue;
            }
        }
    }
}

// Register cleanup function to run after each test
register_shutdown_function('cleanupTestData');

/**
 * Helper function to get test database connection
 */
function getTestDatabase(): PDO {
    return $GLOBALS['test_pdo'] ?? null;
}

/**
 * Helper function to create test user
 */
function createTestUser(array $overrides = []): array {
    $testHelper = new Tests\Integration\TestHelper();
    return $testHelper->createTestUser($overrides);
}

/**
 * Helper function to make authenticated API request
 */
function makeAuthenticatedRequest(string $method, string $endpoint, array $data = [], string $token = null): array {
    $testHelper = new Tests\Integration\TestHelper();
    return $testHelper->makeRequest($method, $endpoint, $data, $token);
}

/**
 * Helper function to setup test database
 */
function setupTestDatabase(): void {
    $testHelper = new Tests\Integration\TestHelper();
    $testHelper->setupTestDatabase();
}

/**
 * Helper function to truncate all test tables
 */
function truncateTestTables(): void {
    $testHelper = new Tests\Integration\TestHelper();
    $testHelper->truncateTables();
}

/**
 * Assert response has expected structure
 */
function assertResponseStructure(array $response, array $expectedKeys): void {
    foreach ($expectedKeys as $key) {
        if (!isset($response[$key])) {
            throw new AssertionError("Response missing expected key: $key");
        }
    }
}

/**
 * Custom test case base class
 */
class TPTIntegrationTestCase extends PHPUnit\Framework\TestCase {
    protected $testHelper;
    protected $testUser;
    protected $testToken;

    protected function setUp(): void {
        parent::setUp();

        $this->testHelper = new Tests\Integration\TestHelper();

        // Create test user for authenticated tests
        $this->testUser = $this->testHelper->createTestUser();
        $this->testToken = $this->testUser['token'];
    }

    protected function tearDown(): void {
        parent::tearDown();

        // Clean up test data
        if ($this->testHelper) {
            $this->testHelper->cleanup();
        }
    }

    /**
     * Make authenticated API request
     */
    protected function makeRequest(string $method, string $endpoint, array $data = [], ?string $token = null): array {
        return $this->testHelper->makeRequest($method, $endpoint, $data, $token ?: $this->testToken);
    }

    /**
     * Create additional test user
     */
    protected function createTestUser(array $overrides = []): array {
        return $this->testHelper->createTestUser($overrides);
    }

    /**
     * Create test trip
     */
    protected function createTestTrip(int $userId, array $overrides = []): array {
        return $this->testHelper->createTestTrip($userId, $overrides);
    }

    /**
     * Create test group
     */
    protected function createTestGroup(int $userId, array $overrides = []): array {
        return $this->testHelper->createTestGroup($userId, $overrides);
    }

    /**
     * Create test payment
     */
    protected function createTestPayment(int $userId, float $amount, array $overrides = []): array {
        return $this->testHelper->createTestPayment($userId, $amount, $overrides);
    }

    /**
     * Assert response has expected status
     */
    protected function assertResponseStatus(int $expectedStatus, array $response): void {
        $this->assertEquals($expectedStatus, $response['status']);
    }

    /**
     * Assert response has expected data structure
     */
    protected function assertResponseHasData(array $response, array $expectedKeys): void {
        $this->assertArrayHasKey('data', $response);
        foreach ($expectedKeys as $key) {
            $this->assertArrayHasKey($key, $response['data']);
        }
    }

    /**
     * Assert response has error
     */
    protected function assertResponseHasError(array $response, int $expectedStatus = 400): void {
        $this->assertEquals($expectedStatus, $response['status']);
        $this->assertArrayHasKey('error', $response['data']);
    }

    /**
     * Assert response has validation errors
     */
    protected function assertResponseHasValidationErrors(array $response): void {
        $this->assertEquals(422, $response['status']);
        $this->assertArrayHasKey('errors', $response['data']);
        $this->assertIsArray($response['data']['errors']);
    }
}

// Load environment variables from .env.test if it exists
if (file_exists(__DIR__ . '/../.env.test')) {
    $envContent = file_get_contents(__DIR__ . '/../.env.test');
    $lines = explode("\n", $envContent);

    foreach ($lines as $line) {
        $line = trim($line);
        if ($line && strpos($line, '=') !== false && !str_starts_with($line, '#')) {
            list($key, $value) = explode('=', $line, 2);
            putenv(trim($key) . '=' . trim($value));
        }
    }
}

// Set default test environment variables if not set
if (!getenv('DB_HOST')) putenv('DB_HOST=localhost');
if (!getenv('DB_PORT')) putenv('DB_PORT=5432');
if (!getenv('DB_NAME')) putenv('DB_NAME=tpt_test');
if (!getenv('DB_USER')) putenv('DB_USER=postgres');
if (!getenv('DB_PASSWORD')) putenv('DB_PASSWORD=');
if (!getenv('API_BASE_URL')) putenv('API_BASE_URL=http://localhost:8000/api/v1');

// Output test environment info
echo "TPT Transport Integration Tests\n";
echo "================================\n";
echo "Database: " . getenv('DB_HOST') . ':' . getenv('DB_PORT') . '/' . getenv('DB_NAME') . "\n";
echo "API URL: " . getenv('API_BASE_URL') . "\n";
echo "Environment: testing\n";
echo "\n";
