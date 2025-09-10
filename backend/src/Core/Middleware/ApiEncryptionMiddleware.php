<?php
namespace TPT\Core\Middleware;

use TPT\Core\Encryption;
use TPT\Core\Audit\AuditLogger;

/**
 * API Encryption Middleware
 * Handles encryption/decryption of API requests and responses
 */
class ApiEncryptionMiddleware
{
    private $encryption;
    private $auditLogger;
    private $config;

    public function __construct()
    {
        $this->encryption = new Encryption();
        $this->auditLogger = new AuditLogger();

        $this->config = [
            'enabled' => true,
            'encrypt_request_body' => false, // Generally not needed for APIs
            'encrypt_response_body' => false, // Generally not needed for APIs
            'encrypt_headers' => ['authorization', 'x-api-key', 'x-session-token'],
            'encrypt_cookies' => ['session_id', 'auth_token'],
            'compression' => true,
            'compression_threshold' => 1024, // Compress if response > 1KB
            'max_request_size' => 10 * 1024 * 1024, // 10MB max request size
            'max_response_size' => 50 * 1024 * 1024, // 50MB max response size
            'exclude_endpoints' => [
                '/health',
                '/status',
                '/metrics',
                '/docs'
            ],
            'require_encryption_for' => [], // Endpoints that require encryption
            'encryption_algorithms' => ['aes-256-gcm', 'aes-256-cbc']
        ];
    }

    /**
     * Process incoming API request
     */
    public function processRequest($request, $response, $next)
    {
        if (!$this->config['enabled']) {
            return $next($request, $response);
        }

        $path = $request->getUri()->getPath();

        // Skip encryption for excluded endpoints
        if ($this->isExcludedEndpoint($path)) {
            return $next($request, $response);
        }

        try {
            // Decrypt headers if needed
            $request = $this->decryptRequestHeaders($request);

            // Decrypt cookies if needed
            $request = $this->decryptRequestCookies($request);

            // Decrypt request body if configured
            if ($this->config['encrypt_request_body']) {
                $request = $this->decryptRequestBody($request);
            }

            // Check if encryption is required for this endpoint
            if ($this->requiresEncryption($path)) {
                $this->validateRequestEncryption($request);
            }

            // Continue to next middleware
            $response = $next($request, $response);

            // Encrypt response if configured
            if ($this->config['encrypt_response_body']) {
                $response = $this->encryptResponseBody($response);
            }

            // Encrypt response headers if needed
            $response = $this->encryptResponseHeaders($response);

            // Add encryption metadata to response
            $response = $this->addEncryptionMetadata($response);

            return $response;

        } catch (\Exception $e) {
            // Log encryption error
            $this->auditLogger->log('api_encryption_error', 'security', [
                'endpoint' => $path,
                'method' => $request->getMethod(),
                'error' => $e->getMessage(),
                'client_ip' => $this->getClientIP($request)
            ]);

            // Return error response
            $response->getBody()->write(json_encode([
                'error' => 'Encryption processing failed',
                'code' => 'ENCRYPTION_ERROR'
            ]));

            return $response->withStatus(400)->withHeader('Content-Type', 'application/json');
        }
    }

    /**
     * Decrypt request headers
     */
    private function decryptRequestHeaders($request)
    {
        $headers = $request->getHeaders();
        $decryptedHeaders = $headers;

        foreach ($this->config['encrypt_headers'] as $headerName) {
            if (isset($headers[$headerName])) {
                $encryptedValue = $headers[$headerName][0]; // PSR-7 headers are arrays

                try {
                    $context = [
                        'type' => 'request_header',
                        'header' => $headerName,
                        'endpoint' => $request->getUri()->getPath()
                    ];

                    $decryptedValue = $this->encryption->decrypt($encryptedValue, $context);
                    $decryptedHeaders[$headerName] = [$decryptedValue];

                    $this->auditLogger->log('api_header_decrypted', 'security', [
                        'header' => $headerName,
                        'endpoint' => $request->getUri()->getPath(),
                        'method' => $request->getMethod()
                    ]);

                } catch (\Exception $e) {
                    // If decryption fails, keep original value
                    $this->auditLogger->log('api_header_decryption_failed', 'security', [
                        'header' => $headerName,
                        'endpoint' => $request->getUri()->getPath(),
                        'error' => $e->getMessage()
                    ]);
                }
            }
        }

        // Create new request with decrypted headers
        $newRequest = $request;
        foreach ($decryptedHeaders as $name => $values) {
            $newRequest = $newRequest->withHeader($name, $values[0]);
        }

        return $newRequest;
    }

    /**
     * Decrypt request cookies
     */
    private function decryptRequestCookies($request)
    {
        $cookies = $request->getCookieParams();
        $decryptedCookies = $cookies;

        foreach ($this->config['encrypt_cookies'] as $cookieName) {
            if (isset($cookies[$cookieName])) {
                try {
                    $context = [
                        'type' => 'request_cookie',
                        'cookie' => $cookieName,
                        'endpoint' => $request->getUri()->getPath()
                    ];

                    $decryptedCookies[$cookieName] = $this->encryption->decrypt($cookies[$cookieName], $context);

                    $this->auditLogger->log('api_cookie_decrypted', 'security', [
                        'cookie' => $cookieName,
                        'endpoint' => $request->getUri()->getPath()
                    ]);

                } catch (\Exception $e) {
                    // If decryption fails, keep original value
                    $this->auditLogger->log('api_cookie_decryption_failed', 'security', [
                        'cookie' => $cookieName,
                        'endpoint' => $request->getUri()->getPath(),
                        'error' => $e->getMessage()
                    ]);
                }
            }
        }

        return $request->withCookieParams($decryptedCookies);
    }

    /**
     * Decrypt request body
     */
    private function decryptRequestBody($request)
    {
        $body = $request->getBody();
        $bodyContent = $body->getContents();

        if (empty($bodyContent)) {
            return $request;
        }

        // Check content size
        if (strlen($bodyContent) > $this->config['max_request_size']) {
            throw new \Exception('Request body too large for decryption');
        }

        try {
            $context = [
                'type' => 'request_body',
                'endpoint' => $request->getUri()->getPath(),
                'method' => $request->getMethod(),
                'content_type' => $request->getHeaderLine('Content-Type')
            ];

            $decryptedBody = $this->encryption->decrypt($bodyContent, $context);

            // Handle compression
            if ($this->isCompressed($bodyContent)) {
                $decryptedBody = gzuncompress($decryptedBody);
            }

            $this->auditLogger->log('api_request_body_decrypted', 'security', [
                'endpoint' => $request->getUri()->getPath(),
                'method' => $request->getMethod(),
                'original_size' => strlen($bodyContent),
                'decrypted_size' => strlen($decryptedBody)
            ]);

            // Create new request with decrypted body
            $newBody = \GuzzleHttp\Psr7\Utils::streamFor($decryptedBody);
            return $request->withBody($newBody);

        } catch (\Exception $e) {
            $this->auditLogger->log('api_request_body_decryption_failed', 'security', [
                'endpoint' => $request->getUri()->getPath(),
                'method' => $request->getMethod(),
                'error' => $e->getMessage()
            ]);
            throw $e;
        }
    }

    /**
     * Encrypt response body
     */
    private function encryptResponseBody($response)
    {
        $body = $response->getBody();
        $bodyContent = $body->getContents();

        if (empty($bodyContent)) {
            return $response;
        }

        // Check content size
        if (strlen($bodyContent) > $this->config['max_response_size']) {
            // Skip encryption for large responses
            $newBody = \GuzzleHttp\Psr7\Utils::streamFor($bodyContent);
            return $response->withBody($newBody);
        }

        try {
            $context = [
                'type' => 'response_body',
                'status_code' => $response->getStatusCode(),
                'content_type' => $response->getHeaderLine('Content-Type')
            ];

            // Handle compression
            $shouldCompress = $this->config['compression'] &&
                            strlen($bodyContent) > $this->config['compression_threshold'];

            if ($shouldCompress) {
                $bodyContent = gzcompress($bodyContent);
            }

            $encryptedBody = $this->encryption->encrypt($bodyContent, $context);

            $this->auditLogger->log('api_response_body_encrypted', 'security', [
                'status_code' => $response->getStatusCode(),
                'original_size' => strlen($bodyContent),
                'encrypted_size' => strlen($encryptedBody),
                'compressed' => $shouldCompress
            ]);

            // Create new response with encrypted body
            $newBody = \GuzzleHttp\Psr7\Utils::streamFor($encryptedBody);
            return $response->withBody($newBody);

        } catch (\Exception $e) {
            $this->auditLogger->log('api_response_body_encryption_failed', 'security', [
                'status_code' => $response->getStatusCode(),
                'error' => $e->getMessage()
            ]);

            // Return original response if encryption fails
            $newBody = \GuzzleHttp\Psr7\Utils::streamFor($bodyContent);
            return $response->withBody($newBody);
        }
    }

    /**
     * Encrypt response headers
     */
    private function encryptResponseHeaders($response)
    {
        $headers = $response->getHeaders();
        $newResponse = $response;

        foreach ($this->config['encrypt_headers'] as $headerName) {
            if (isset($headers[$headerName])) {
                $headerValue = $response->getHeaderLine($headerName);

                try {
                    $context = [
                        'type' => 'response_header',
                        'header' => $headerName,
                        'status_code' => $response->getStatusCode()
                    ];

                    $encryptedValue = $this->encryption->encrypt($headerValue, $context);
                    $newResponse = $newResponse->withHeader($headerName, $encryptedValue);

                    $this->auditLogger->log('api_response_header_encrypted', 'security', [
                        'header' => $headerName,
                        'status_code' => $response->getStatusCode()
                    ]);

                } catch (\Exception $e) {
                    // If encryption fails, keep original header
                    $this->auditLogger->log('api_response_header_encryption_failed', 'security', [
                        'header' => $headerName,
                        'status_code' => $response->getStatusCode(),
                        'error' => $e->getMessage()
                    ]);
                }
            }
        }

        return $newResponse;
    }

    /**
     * Add encryption metadata to response
     */
    private function addEncryptionMetadata($response)
    {
        $metadata = [
            'encryption' => [
                'enabled' => $this->config['enabled'],
                'algorithm' => $this->encryption->getInfo()['primary_algorithm'] ?? 'aes-256-gcm',
                'key_version' => $this->encryption->getInfo()['current_key_version'] ?? 1,
                'timestamp' => time()
            ]
        ];

        // Add as header or in response body depending on content type
        $contentType = $response->getHeaderLine('Content-Type');

        if (strpos($contentType, 'application/json') !== false) {
            // For JSON responses, add to body
            $body = $response->getBody();
            $bodyContent = $body->getContents();

            if (!empty($bodyContent)) {
                $jsonData = json_decode($bodyContent, true);
                if (is_array($jsonData)) {
                    $jsonData['_encryption'] = $metadata['encryption'];
                    $newBodyContent = json_encode($jsonData);
                    $newBody = \GuzzleHttp\Psr7\Utils::streamFor($newBodyContent);
                    return $response->withBody($newBody);
                }
            }
        }

        // Add as header for non-JSON responses
        return $response->withHeader('X-Encryption-Metadata', json_encode($metadata));
    }

    /**
     * Check if endpoint is excluded from encryption
     */
    private function isExcludedEndpoint($path)
    {
        foreach ($this->config['exclude_endpoints'] as $excluded) {
            if (strpos($path, $excluded) === 0) {
                return true;
            }
        }
        return false;
    }

    /**
     * Check if endpoint requires encryption
     */
    private function requiresEncryption($path)
    {
        foreach ($this->config['require_encryption_for'] as $required) {
            if (strpos($path, $required) === 0) {
                return true;
            }
        }
        return false;
    }

    /**
     * Validate request encryption
     */
    private function validateRequestEncryption($request)
    {
        // Check if request has proper encryption headers
        $encryptionHeader = $request->getHeaderLine('X-Encryption-Required');

        if (empty($encryptionHeader)) {
            throw new \Exception('Encryption required for this endpoint');
        }

        // Additional validation logic can be added here
    }

    /**
     * Check if content is compressed
     */
    private function isCompressed($content)
    {
        return substr($content, 0, 2) === "\x1f\x8b"; // GZIP magic bytes
    }

    /**
     * Get client IP address
     */
    private function getClientIP($request)
    {
        $serverParams = $request->getServerParams();

        return $serverParams['REMOTE_ADDR'] ??
               $serverParams['HTTP_X_FORWARDED_FOR'] ??
               $serverParams['HTTP_X_REAL_IP'] ??
               'unknown';
    }

    /**
     * Update configuration
     */
    public function updateConfig($newConfig)
    {
        $oldConfig = $this->config;
        $this->config = array_merge($this->config, $newConfig);

        // Audit configuration change
        $this->auditLogger->log('api_encryption_config_updated', 'security', [
            'old_config' => $oldConfig,
            'new_config' => $this->config,
            'changes' => array_diff_assoc($newConfig, $oldConfig)
        ]);
    }

    /**
     * Get current configuration
     */
    public function getConfig()
    {
        return $this->config;
    }

    /**
     * Get encryption statistics
     */
    public function getEncryptionStats()
    {
        return [
            'enabled' => $this->config['enabled'],
            'request_body_encryption' => $this->config['encrypt_request_body'],
            'response_body_encryption' => $this->config['encrypt_response_body'],
            'encrypted_headers' => $this->config['encrypt_headers'],
            'encrypted_cookies' => $this->config['encrypt_cookies'],
            'compression_enabled' => $this->config['compression'],
            'excluded_endpoints' => $this->config['exclude_endpoints'],
            'required_encryption_endpoints' => $this->config['require_encryption_for']
        ];
    }
}
