<?php

namespace Tests\Integration;

use PDO;
use PDOException;

/**
 * Helper class for integration tests
 * Provides utilities for making HTTP requests, database operations, and test data management
 */
class TestHelper
{
    private $pdo;
    private $baseUrl;
    private $testUsers = [];
    private $testTokens = [];

    public function __construct()
    {
        // Routes are /api/{controller}/{action} (README); there is no version prefix
        $this->baseUrl = getenv('API_BASE_URL') ?: 'http://localhost:8000/api';
        $this->connectToDatabase();
    }

    /**
     * Connect to test database
     */
    private function connectToDatabase()
    {
        try {
            $host = getenv('DB_HOST') ?: 'localhost';
            $port = getenv('DB_PORT') ?: '5432';
            $dbname = getenv('DB_NAME') ?: 'tpt_test';
            $user = getenv('DB_USER') ?: 'postgres';
            // DB_PASS is the name used by config.php, .env.example and CI; DB_PASSWORD kept as a fallback
            $password = getenv('DB_PASS') ?: (getenv('DB_PASSWORD') ?: '');

            $dsn = "pgsql:host=$host;port=$port;dbname=$dbname";
            $this->pdo = new PDO($dsn, $user, $password, [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES => false,
            ]);
        } catch (PDOException $e) {
            throw new \RuntimeException('Database connection failed: ' . $e->getMessage());
        }
    }

    /**
     * Make HTTP request to API
     */
    public function makeRequest(string $method, string $endpoint, array $data = [], ?string $token = null, array $extraHeaders = []): array
    {
        $url = $this->baseUrl . $endpoint;
        $ch = curl_init();

        $headers = [
            'Content-Type: application/json',
            'Accept: application/json',
            'User-Agent: TPT-Integration-Test/1.0'
        ];

        if ($token) {
            $headers[] = 'Authorization: Bearer ' . $token;
        }

        // Name => value pairs, e.g. ['Origin' => 'http://localhost:3000']
        foreach ($extraHeaders as $name => $value) {
            $headers[] = $name . ': ' . $value;
        }

        $options = [
            CURLOPT_URL => $url,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HEADER => true, // needed to return response headers to the security tests
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS => 5,
            CURLOPT_TIMEOUT => 30,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_SSL_VERIFYPEER => false, // For testing only
            CURLOPT_SSL_VERIFYHOST => false, // For testing only
        ];

        if ($method === 'POST') {
            $options[CURLOPT_POST] = true;
            $options[CURLOPT_POSTFIELDS] = json_encode($data);
        } elseif ($method === 'PUT') {
            $options[CURLOPT_CUSTOMREQUEST] = 'PUT';
            $options[CURLOPT_POSTFIELDS] = json_encode($data);
        } elseif ($method === 'PATCH') {
            $options[CURLOPT_CUSTOMREQUEST] = 'PATCH';
            $options[CURLOPT_POSTFIELDS] = json_encode($data);
        } elseif ($method === 'DELETE') {
            $options[CURLOPT_CUSTOMREQUEST] = 'DELETE';
        }

        curl_setopt_array($ch, $options);

        $raw = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $headerSize = curl_getinfo($ch, CURLINFO_HEADER_SIZE);
        $error = curl_error($ch);

        curl_close($ch);

        if ($error) {
            throw new \RuntimeException('HTTP request failed: ' . $error);
        }

        // Split headers from body. With redirects, several header blocks precede the body; keep the last.
        $headerBlock = substr((string) $raw, 0, $headerSize);
        $response = (string) substr((string) $raw, $headerSize);
        $headers = [];
        foreach (preg_split('/\r?\n/', trim($headerBlock)) as $line) {
            if (strpos($line, ':') !== false && !str_starts_with($line, 'HTTP/')) {
                [$name, $value] = explode(':', $line, 2);
                $headers[trim($name)] = trim($value);
            }
        }

        $responseData = json_decode($response, true);
        if (json_last_error() !== JSON_ERROR_NONE) {
            $responseData = ['raw_response' => $response];
        }

        return [
            'status' => $httpCode,
            'headers' => $headers,
            'data' => $responseData,
            'raw_response' => $response
        ];
    }

    /**
     * Clear per-IP rate-limit counters. Every test runs from the same client IP, and the
     * credential policy (10 per 15 minutes) would otherwise block later tests' registrations.
     * Tests that check the limiter itself do so within a single test, after this reset.
     */
    public function resetRateLimits(): void
    {
        try {
            \TPT\Core\Database::getInstance()->execute('DELETE FROM rate_limits');
        } catch (\Throwable $e) {
            // No database in this run (for example unit-only runs): nothing to reset
        }
    }

    /**
     * Turn the seeded rate-limit policies on or off. Load tests switch them off so that
     * every test client (one IP) is not throttled; the limiter's own tests keep them on.
     */
    public function setRateLimitPoliciesActive(bool $active): void
    {
        $stmt = $this->pdo->prepare(
            "UPDATE rate_limit_policies SET is_active = ? WHERE name IN ('auth-credentials', 'api-writes', 'api-reads')"
        );
        $stmt->execute([$active ? 'true' : 'false']);
    }

    /**
     * Create a test user and return user data with token
     */
    public function createTestUser(array $overrides = []): array
    {
        $this->resetRateLimits();

        $userData = array_merge([
            'first_name' => 'Test',
            'last_name' => 'User',
            'email' => 'test.user.' . time() . rand(1000, 9999) . '@example.com',
            'password' => 'TestPass123!',
            'phone' => '+1234567890',
            'country' => 'US'
        ], $overrides);

        $response = $this->makeRequest('POST', '/auth/register', $userData);

        if ($response['status'] !== 201) {
            throw new \RuntimeException('Failed to create test user: ' . json_encode($response));
        }

        $this->testUsers[] = $response['data']['user'];
        $this->testTokens[$response['data']['user']['id']] = $response['data']['token'];

        return $response['data'];
    }

    /**
     * Get authentication token for a test user
     */
    public function getTestUserToken($userId): ?string
    {
        return $this->testTokens[$userId] ?? null;
    }

    /**
     * Clean up test data
     */
    public function cleanup()
    {
        // Delete test users
        foreach ($this->testUsers as $user) {
            try {
                $this->pdo->prepare("DELETE FROM users WHERE id = ?")
                         ->execute([$user['id']]);
            } catch (PDOException $e) {
                // Log but don't fail
                error_log('Failed to cleanup test user: ' . $e->getMessage());
            }
        }

        $this->testUsers = [];
        $this->testTokens = [];
    }

    /**
     * Setup test database schema
     */
    public function setupTestDatabase()
    {
        try {
            // Run migrations
            $this->runMigrations();

            // Seed test data
            $this->seedTestData();

        } catch (PDOException $e) {
            throw new \RuntimeException('Database setup failed: ' . $e->getMessage());
        }
    }

    /**
     * Run database migrations
     */
    private function runMigrations()
    {
        $migrationFiles = glob(__DIR__ . '/../../database/migrations/*.php');

        foreach ($migrationFiles as $file) {
            require_once $file;

            $className = basename($file, '.php');
            $className = str_replace('_', ' ', $className);
            $className = ucwords($className);
            $className = str_replace(' ', '', $className);

            if (class_exists($className)) {
                $migration = new $className();
                if (method_exists($migration, 'up')) {
                    $migration->up($this->pdo);
                }
            }
        }
    }

    /**
     * Seed test data
     */
    private function seedTestData()
    {
        // Insert test transport providers
        $this->pdo->exec("
            INSERT INTO transport_providers (name, api_key, webhook_url, is_active, created_at)
            VALUES ('Test Provider', 'test_key_123', 'https://example.com/webhook', true, NOW())
            ON CONFLICT (name) DO NOTHING
        ");

        // Insert test routes
        $this->pdo->exec("
            INSERT INTO routes (name, start_location, end_location, distance_km, provider_id, is_active, created_at)
            VALUES ('Test Route', 'Point A', 'Point B', 10.5, 1, true, NOW())
            ON CONFLICT (name) DO NOTHING
        ");

        // Insert test fare schemes
        $this->pdo->exec("
            INSERT INTO fare_schemes (name, base_fare, per_km_rate, provider_id, is_active, created_at)
            VALUES ('Test Scheme', 2.50, 0.25, 1, true, NOW())
            ON CONFLICT (name) DO NOTHING
        ");
    }

    /**
     * Create test trip
     */
    public function createTestTrip($userId, array $overrides = []): array
    {
        // route_id is optional and must be a UUID (TripController::start), so it is not sent by default
        $tripData = array_merge([
            'start_location' => [
                'lat' => 40.7128,
                'lng' => -74.0060
            ],
            'checkin_method' => 'manual'
        ], $overrides);

        $token = $this->getTestUserToken($userId);
        $response = $this->makeRequest('POST', '/trip/start', $tripData, $token);

        if ($response['status'] !== 201) {
            throw new \RuntimeException('Failed to create test trip: ' . json_encode($response));
        }

        // Body is {"trip": {...}}, so callers read $trip['trip']['id']
        return $response['data'];
    }

    /**
     * Send a GPS update for the user's active trip (PUT /trip/update-location).
     * The server stamps the time itself, so consecutive calls differ only by wall-clock seconds.
     */
    public function sendTripLocation(string $token, float $lat, float $lng, ?float $accuracy = null, ?float $speed = null): array
    {
        $payload = ['location' => ['lat' => $lat, 'lng' => $lng]];
        if ($accuracy !== null) {
            $payload['accuracy'] = $accuracy;
        }
        if ($speed !== null) {
            $payload['speed'] = $speed;
        }

        return $this->makeRequest('PUT', '/trip/update-location', $payload, $token);
    }

    /**
     * Create test group
     */
    public function createTestGroup($userId, array $overrides = []): array
    {
        $groupData = array_merge([
            'name' => 'Test Group ' . time(),
            'description' => 'Test group description',
            'max_members' => 10
        ], $overrides);

        $token = $this->getTestUserToken($userId);
        $response = $this->makeRequest('POST', '/groups', $groupData, $token);

        if ($response['status'] !== 201) {
            throw new \RuntimeException('Failed to create test group: ' . json_encode($response));
        }

        return $response['data'];
    }

    /**
     * Add test credit to a user's balance (POST /payment/addCredit, which answers 200)
     */
    public function createTestPayment($userId, float $amount, array $overrides = []): array
    {
        $paymentData = array_merge([
            'amount' => $amount,
            'currency' => 'USD',
            'description' => 'Test payment'
        ], $overrides);

        $token = $this->getTestUserToken($userId);
        $response = $this->makeRequest('POST', '/payment/addCredit', $paymentData, $token);

        if ($response['status'] !== 200) {
            throw new \RuntimeException('Failed to create test payment: ' . json_encode($response));
        }

        return $response['data'];
    }

    /**
     * Wait for async operation to complete
     */
    public function waitForAsync(int $timeoutMs = 5000): void
    {
        usleep($timeoutMs * 1000);
    }

    /**
     * Assert response has expected structure
     */
    public function assertResponseStructure(array $response, array $expectedKeys): void
    {
        foreach ($expectedKeys as $key) {
            if (!isset($response[$key])) {
                throw new \AssertionError("Response missing expected key: $key");
            }
        }
    }

    /**
     * Get database connection for direct queries
     */
    public function getDatabase(): PDO
    {
        return $this->pdo;
    }

    /**
     * Execute raw SQL query
     */
    public function executeQuery(string $sql, array $params = []): array
    {
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchAll();
    }

    /**
     * Truncate all test tables
     */
    public function truncateTables()
    {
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
                $this->pdo->exec("TRUNCATE TABLE $table CASCADE");
            } catch (PDOException $e) {
                // Some tables might not exist, continue
                continue;
            }
        }
    }

    /**
     * Setup test environment
     */
    public static function setupTestEnvironment()
    {
        // Set test environment variables
        putenv('APP_ENV=testing');
        putenv('DB_NAME=tpt_test');
        putenv('API_BASE_URL=http://localhost:8000/api');

        // Disable error reporting for tests
        error_reporting(E_ALL & ~E_DEPRECATED & ~E_STRICT);
    }

    /**
     * Tear down test environment
     */
    public static function tearDownTestEnvironment()
    {
        // Clean up environment variables
        putenv('APP_ENV');
        putenv('DB_NAME');
        putenv('API_BASE_URL');
    }
}
