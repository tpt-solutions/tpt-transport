<?php
/**
 * TPT Transport - Third-Party Integration SDK
 *
 * This SDK provides a comprehensive set of tools and APIs for third-party
 * developers to integrate with the TPT Transport platform.
 *
 * @package TPTTransport
 * @version 1.0.0
 * @author TPT Transport Team
 * @license MIT
 */

namespace TPTTransport\Core;

use TPTTransport\Core\Database;
use TPTTransport\Core\Response;
use TPTTransport\Core\Request;
use TPTTransport\Core\Validator;
use TPTTransport\Core\Logger;
use TPTTransport\Core\Auth;

/**
 * Main SDK class for third-party integrations
 */
class SDK
{
    private Database $db;
    private Auth $auth;
    private Logger $logger;
    private array $config;

    /**
     * SDK constructor
     *
     * @param array $config SDK configuration
     */
    public function __construct(array $config = [])
    {
        $this->config = array_merge([
            'api_base_url' => 'https://api.tpttransport.com/v1',
            'timeout' => 30,
            'retry_attempts' => 3,
            'webhook_secret' => null,
            'debug' => false
        ], $config);

        $this->db = new Database();
        $this->auth = new Auth();
        $this->logger = new Logger();
    }

    /**
     * Initialize SDK with API credentials
     *
     * @param string $apiKey API key
     * @param string $apiSecret API secret
     * @return bool Success status
     */
    public function initialize(string $apiKey, string $apiSecret): bool
    {
        try {
            // Validate credentials
            if (!$this->validateCredentials($apiKey, $apiSecret)) {
                throw new \Exception('Invalid API credentials');
            }

            // Store credentials securely
            $this->config['api_key'] = $apiKey;
            $this->config['api_secret'] = $apiSecret;

            $this->logger->info('SDK initialized successfully', [
                'api_key_hash' => hash('sha256', $apiKey)
            ]);

            return true;
        } catch (\Exception $e) {
            $this->logger->error('SDK initialization failed', [
                'error' => $e->getMessage()
            ]);
            return false;
        }
    }

    /**
     * Validate API credentials
     *
     * @param string $apiKey API key
     * @param string $apiSecret API secret
     * @return bool Validation result
     */
    private function validateCredentials(string $apiKey, string $apiSecret): bool
    {
        // Query database to validate credentials
        $stmt = $this->db->prepare("
            SELECT id, status, permissions
            FROM api_credentials
            WHERE api_key = ? AND api_secret = ? AND status = 'active'
        ");

        $stmt->execute([$apiKey, $apiSecret]);
        $result = $stmt->fetch();

        return $result !== false;
    }

    /**
     * Get user information
     *
     * @param int $userId User ID
     * @return array|null User data or null if not found
     */
    public function getUser(int $userId): ?array
    {
        try {
            $stmt = $this->db->prepare("
                SELECT id, email, first_name, last_name, balance, status, created_at
                FROM users
                WHERE id = ? AND status = 'active'
            ");

            $stmt->execute([$userId]);
            $user = $stmt->fetch();

            if ($user) {
                $this->logger->info('User data retrieved via SDK', [
                    'user_id' => $userId,
                    'api_key_hash' => hash('sha256', $this->config['api_key'])
                ]);
            }

            return $user ?: null;
        } catch (\Exception $e) {
            $this->logger->error('Failed to get user via SDK', [
                'user_id' => $userId,
                'error' => $e->getMessage()
            ]);
            return null;
        }
    }

    /**
     * Create a new trip
     *
     * @param array $tripData Trip data
     * @return array|null Created trip data or null on failure
     */
    public function createTrip(array $tripData): ?array
    {
        try {
            // Validate trip data
            $validator = new Validator();
            $rules = [
                'user_id' => 'required|integer',
                'start_location' => 'required|string',
                'end_location' => 'required|string',
                'distance' => 'required|numeric',
                'fare_amount' => 'required|numeric',
                'transport_type' => 'required|string'
            ];

            if (!$validator->validate($tripData, $rules)) {
                throw new \Exception('Invalid trip data: ' . implode(', ', $validator->getErrors()));
            }

            // Insert trip
            $stmt = $this->db->prepare("
                INSERT INTO trips (
                    user_id, start_location, end_location, distance,
                    fare_amount, transport_type, status, created_at
                ) VALUES (?, ?, ?, ?, ?, ?, 'completed', NOW())
            ");

            $stmt->execute([
                $tripData['user_id'],
                $tripData['start_location'],
                $tripData['end_location'],
                $tripData['distance'],
                $tripData['fare_amount'],
                $tripData['transport_type']
            ]);

            $tripId = $this->db->lastInsertId();

            // Update user balance
            $this->updateUserBalance($tripData['user_id'], -$tripData['fare_amount']);

            $this->logger->info('Trip created via SDK', [
                'trip_id' => $tripId,
                'user_id' => $tripData['user_id'],
                'amount' => $tripData['fare_amount']
            ]);

            return $this->getTrip($tripId);
        } catch (\Exception $e) {
            $this->logger->error('Failed to create trip via SDK', [
                'error' => $e->getMessage(),
                'trip_data' => $tripData
            ]);
            return null;
        }
    }

    /**
     * Get trip information
     *
     * @param int $tripId Trip ID
     * @return array|null Trip data or null if not found
     */
    public function getTrip(int $tripId): ?array
    {
        try {
            $stmt = $this->db->prepare("
                SELECT * FROM trips WHERE id = ?
            ");

            $stmt->execute([$tripId]);
            $trip = $stmt->fetch();

            return $trip ?: null;
        } catch (\Exception $e) {
            $this->logger->error('Failed to get trip via SDK', [
                'trip_id' => $tripId,
                'error' => $e->getMessage()
            ]);
            return null;
        }
    }

    /**
     * Get user trips
     *
     * @param int $userId User ID
     * @param int $limit Number of trips to retrieve
     * @param int $offset Offset for pagination
     * @return array User trips
     */
    public function getUserTrips(int $userId, int $limit = 50, int $offset = 0): array
    {
        try {
            $stmt = $this->db->prepare("
                SELECT * FROM trips
                WHERE user_id = ?
                ORDER BY created_at DESC
                LIMIT ? OFFSET ?
            ");

            $stmt->execute([$userId, $limit, $offset]);
            $trips = $stmt->fetchAll();

            $this->logger->info('User trips retrieved via SDK', [
                'user_id' => $userId,
                'count' => count($trips)
            ]);

            return $trips;
        } catch (\Exception $e) {
            $this->logger->error('Failed to get user trips via SDK', [
                'user_id' => $userId,
                'error' => $e->getMessage()
            ]);
            return [];
        }
    }

    /**
     * Update user balance
     *
     * @param int $userId User ID
     * @param float $amount Amount to add/subtract
     * @return bool Success status
     */
    public function updateUserBalance(int $userId, float $amount): bool
    {
        try {
            $stmt = $this->db->prepare("
                UPDATE users
                SET balance = balance + ?, updated_at = NOW()
                WHERE id = ?
            ");

            $result = $stmt->execute([$amount, $userId]);

            if ($result) {
                $this->logger->info('User balance updated via SDK', [
                    'user_id' => $userId,
                    'amount' => $amount
                ]);
            }

            return $result;
        } catch (\Exception $e) {
            $this->logger->error('Failed to update user balance via SDK', [
                'user_id' => $userId,
                'amount' => $amount,
                'error' => $e->getMessage()
            ]);
            return false;
        }
    }

    /**
     * Get user balance
     *
     * @param int $userId User ID
     * @return float|null User balance or null on failure
     */
    public function getUserBalance(int $userId): ?float
    {
        try {
            $stmt = $this->db->prepare("
                SELECT balance FROM users WHERE id = ?
            ");

            $stmt->execute([$userId]);
            $result = $stmt->fetch();

            return $result ? (float)$result['balance'] : null;
        } catch (\Exception $e) {
            $this->logger->error('Failed to get user balance via SDK', [
                'user_id' => $userId,
                'error' => $e->getMessage()
            ]);
            return null;
        }
    }

    /**
     * Calculate fare for a trip
     *
     * @param array $fareData Fare calculation data
     * @return array|null Fare calculation result or null on failure
     */
    public function calculateFare(array $fareData): ?array
    {
        try {
            $fareEngine = new FareEngine();

            $result = $fareEngine->calculateFare($fareData);

            $this->logger->info('Fare calculated via SDK', [
                'fare_data' => $fareData,
                'result' => $result
            ]);

            return $result;
        } catch (\Exception $e) {
            $this->logger->error('Failed to calculate fare via SDK', [
                'fare_data' => $fareData,
                'error' => $e->getMessage()
            ]);
            return null;
        }
    }

    /**
     * Process payment
     *
     * @param array $paymentData Payment data
     * @return array|null Payment result or null on failure
     */
    public function processPayment(array $paymentData): ?array
    {
        try {
            $paymentManager = new \TPTTransport\Core\Payment\PaymentManager();

            $result = $paymentManager->processPayment($paymentData);

            $this->logger->info('Payment processed via SDK', [
                'payment_id' => $result['id'] ?? null,
                'amount' => $paymentData['amount'] ?? 0
            ]);

            return $result;
        } catch (\Exception $e) {
            $this->logger->error('Failed to process payment via SDK', [
                'error' => $e->getMessage(),
                'payment_data' => $paymentData
            ]);
            return null;
        }
    }

    /**
     * Get transport providers
     *
     * @param array $filters Optional filters
     * @return array Transport providers
     */
    public function getTransportProviders(array $filters = []): array
    {
        try {
            $query = "SELECT * FROM transport_providers WHERE status = 'active'";
            $params = [];

            // Apply filters
            if (!empty($filters['city'])) {
                $query .= " AND city = ?";
                $params[] = $filters['city'];
            }

            if (!empty($filters['type'])) {
                $query .= " AND type = ?";
                $params[] = $filters['type'];
            }

            $stmt = $this->db->prepare($query);
            $stmt->execute($params);

            $providers = $stmt->fetchAll();

            $this->logger->info('Transport providers retrieved via SDK', [
                'count' => count($providers),
                'filters' => $filters
            ]);

            return $providers;
        } catch (\Exception $e) {
            $this->logger->error('Failed to get transport providers via SDK', [
                'error' => $e->getMessage(),
                'filters' => $filters
            ]);
            return [];
        }
    }

    /**
     * Register webhook endpoint
     *
     * @param string $event Event type
     * @param string $url Webhook URL
     * @return bool Success status
     */
    public function registerWebhook(string $event, string $url): bool
    {
        try {
            // Validate URL
            if (!filter_var($url, FILTER_VALIDATE_URL)) {
                throw new \Exception('Invalid webhook URL');
            }

            $stmt = $this->db->prepare("
                INSERT INTO webhooks (event, url, status, created_at)
                VALUES (?, ?, 'active', NOW())
            ");

            $result = $stmt->execute([$event, $url]);

            if ($result) {
                $this->logger->info('Webhook registered via SDK', [
                    'event' => $event,
                    'url' => $url
                ]);
            }

            return $result;
        } catch (\Exception $e) {
            $this->logger->error('Failed to register webhook via SDK', [
                'event' => $event,
                'url' => $url,
                'error' => $e->getMessage()
            ]);
            return false;
        }
    }

    /**
     * Send webhook notification
     *
     * @param string $event Event type
     * @param array $data Event data
     * @return bool Success status
     */
    public function sendWebhookNotification(string $event, array $data): bool
    {
        try {
            // Get registered webhooks for this event
            $stmt = $this->db->prepare("
                SELECT url FROM webhooks
                WHERE event = ? AND status = 'active'
            ");

            $stmt->execute([$event]);
            $webhooks = $stmt->fetchAll();

            $successCount = 0;

            foreach ($webhooks as $webhook) {
                if ($this->sendWebhookRequest($webhook['url'], $event, $data)) {
                    $successCount++;
                }
            }

            $this->logger->info('Webhook notifications sent via SDK', [
                'event' => $event,
                'total_webhooks' => count($webhooks),
                'successful' => $successCount
            ]);

            return $successCount > 0;
        } catch (\Exception $e) {
            $this->logger->error('Failed to send webhook notifications via SDK', [
                'event' => $event,
                'error' => $e->getMessage()
            ]);
            return false;
        }
    }

    /**
     * Send webhook request to specific URL
     *
     * @param string $url Webhook URL
     * @param string $event Event type
     * @param array $data Event data
     * @return bool Success status
     */
    private function sendWebhookRequest(string $url, string $event, array $data): bool
    {
        try {
            $payload = [
                'event' => $event,
                'timestamp' => time(),
                'data' => $data
            ];

            // Generate signature if webhook secret is configured
            if ($this->config['webhook_secret']) {
                $payload['signature'] = hash_hmac(
                    'sha256',
                    json_encode($payload),
                    $this->config['webhook_secret']
                );
            }

            $ch = curl_init($url);
            curl_setopt_array($ch, [
                CURLOPT_POST => true,
                CURLOPT_POSTFIELDS => json_encode($payload),
                CURLOPT_HTTPHEADER => [
                    'Content-Type: application/json',
                    'User-Agent: TPT-Transport-SDK/1.0'
                ],
                CURLOPT_TIMEOUT => $this->config['timeout'],
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_SSL_VERIFYPEER => true
            ]);

            $response = curl_exec($ch);
            $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $error = curl_error($ch);

            curl_close($ch);

            if ($error) {
                throw new \Exception('cURL error: ' . $error);
            }

            return $httpCode >= 200 && $httpCode < 300;
        } catch (\Exception $e) {
            $this->logger->error('Webhook request failed', [
                'url' => $url,
                'event' => $event,
                'error' => $e->getMessage()
            ]);
            return false;
        }
    }

    /**
     * Get API usage statistics
     *
     * @return array Usage statistics
     */
    public function getUsageStats(): array
    {
        try {
            $stmt = $this->db->prepare("
                SELECT
                    COUNT(*) as total_requests,
                    DATE(created_at) as date,
                    HOUR(created_at) as hour
                FROM api_logs
                WHERE api_key = ?
                AND created_at >= DATE_SUB(NOW(), INTERVAL 30 DAY)
                GROUP BY DATE(created_at), HOUR(created_at)
                ORDER BY date DESC, hour DESC
            ");

            $stmt->execute([$this->config['api_key']]);
            $stats = $stmt->fetchAll();

            return [
                'total_requests' => array_sum(array_column($stats, 'total_requests')),
                'daily_stats' => $stats,
                'rate_limits' => $this->getRateLimits()
            ];
        } catch (\Exception $e) {
            $this->logger->error('Failed to get usage stats via SDK', [
                'error' => $e->getMessage()
            ]);
            return [];
        }
    }

    /**
     * Get rate limits for current API key
     *
     * @return array Rate limit information
     */
    private function getRateLimits(): array
    {
        try {
            $stmt = $this->db->prepare("
                SELECT requests_per_hour, requests_per_day
                FROM api_credentials
                WHERE api_key = ?
            ");

            $stmt->execute([$this->config['api_key']]);
            $limits = $stmt->fetch();

            return $limits ?: ['requests_per_hour' => 1000, 'requests_per_day' => 10000];
        } catch (\Exception $e) {
            return ['requests_per_hour' => 1000, 'requests_per_day' => 10000];
        }
    }

    /**
     * Validate webhook signature
     *
     * @param string $payload Raw payload
     * @param string $signature Received signature
     * @return bool Signature validity
     */
    public function validateWebhookSignature(string $payload, string $signature): bool
    {
        if (!$this->config['webhook_secret']) {
            return true; // No secret configured, accept all
        }

        $expectedSignature = hash_hmac('sha256', $payload, $this->config['webhook_secret']);

        return hash_equals($expectedSignature, $signature);
    }

    /**
     * Get SDK version
     *
     * @return string SDK version
     */
    public function getVersion(): string
    {
        return '1.0.0';
    }

    /**
     * Get SDK configuration
     *
     * @return array SDK configuration (without sensitive data)
     */
    public function getConfig(): array
    {
        $config = $this->config;
        unset($config['api_key'], $config['api_secret'], $config['webhook_secret']);

        return $config;
    }
}

/**
 * SDK Exception class
 */
class SDKException extends \Exception
{
    public function __construct(string $message, int $code = 0, \Throwable $previous = null)
    {
        parent::__construct($message, $code, $previous);
    }
}

/**
 * SDK Client for JavaScript/Node.js integrations
 */
class SDKClient
{
    private string $apiKey;
    private string $apiSecret;
    private string $baseUrl;
    private int $timeout;

    public function __construct(string $apiKey, string $apiSecret, string $baseUrl = 'https://api.tpttransport.com/v1', int $timeout = 30)
    {
        $this->apiKey = $apiKey;
        $this->apiSecret = $apiSecret;
        $this->baseUrl = rtrim($baseUrl, '/');
        $this->timeout = $timeout;
    }

    /**
     * Make API request
     *
     * @param string $method HTTP method
     * @param string $endpoint API endpoint
     * @param array $data Request data
     * @return array Response data
     */
    private function request(string $method, string $endpoint, array $data = []): array
    {
        $url = $this->baseUrl . $endpoint;
        $timestamp = time();
        $payload = json_encode($data);

        // Generate signature
        $signature = hash_hmac('sha256', $method . $endpoint . $timestamp . $payload, $this->apiSecret);

        $headers = [
            'Content-Type: application/json',
            'X-API-Key: ' . $this->apiKey,
            'X-Timestamp: ' . $timestamp,
            'X-Signature: ' . $signature,
            'User-Agent: TPT-Transport-SDK/1.0'
        ];

        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_POSTFIELDS => $payload,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_TIMEOUT => $this->timeout,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_SSL_VERIFYPEER => true
        ]);

        $response = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $error = curl_error($ch);

        curl_close($ch);

        if ($error) {
            throw new SDKException('Request failed: ' . $error);
        }

        $result = json_decode($response, true);

        if ($httpCode >= 400) {
            throw new SDKException($result['message'] ?? 'API request failed', $httpCode);
        }

        return $result;
    }

    /**
     * Get user information
     *
     * @param int $userId User ID
     * @return array User data
     */
    public function getUser(int $userId): array
    {
        return $this->request('GET', "/users/{$userId}");
    }

    /**
     * Create a new trip
     *
     * @param array $tripData Trip data
     * @return array Created trip data
     */
    public function createTrip(array $tripData): array
    {
        return $this->request('POST', '/trips', $tripData);
    }

    /**
     * Get user trips
     *
     * @param int $userId User ID
     * @param int $limit Number of trips
     * @param int $offset Offset
     * @return array User trips
     */
    public function getUserTrips(int $userId, int $limit = 50, int $offset = 0): array
    {
        return $this->request('GET', "/users/{$userId}/trips?limit={$limit}&offset={$offset}");
    }

    /**
     * Update user balance
     *
     * @param int $userId User ID
     * @param float $amount Amount to add/subtract
     * @return array Response data
     */
    public function updateBalance(int $userId, float $amount): array
    {
        return $this->request('POST', "/users/{$userId}/balance", ['amount' => $amount]);
    }

    /**
     * Calculate fare
     *
     * @param array $fareData Fare calculation data
     * @return array Fare calculation result
     */
    public function calculateFare(array $fareData): array
    {
        return $this->request('POST', '/fare/calculate', $fareData);
    }

    /**
     * Process payment
     *
     * @param array $paymentData Payment data
     * @return array Payment result
     */
    public function processPayment(array $paymentData): array
    {
        return $this->request('POST', '/payments', $paymentData);
    }

    /**
     * Get transport providers
     *
     * @param array $filters Filters
     * @return array Transport providers
     */
    public function getTransportProviders(array $filters = []): array
    {
        $query = http_build_query($filters);
        return $this->request('GET', '/providers' . ($query ? '?' . $query : ''));
    }

    /**
     * Register webhook
     *
     * @param string $event Event type
     * @param string $url Webhook URL
     * @return array Response data
     */
    public function registerWebhook(string $event, string $url): array
    {
        return $this->request('POST', '/webhooks', [
            'event' => $event,
            'url' => $url
        ]);
    }
}
