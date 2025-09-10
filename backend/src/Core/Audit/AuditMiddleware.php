<?php
namespace TPT\Core\Audit;

use TPT\Core\Request;
use TPT\Core\Response;
use TPT\Core\Database;

/**
 * Audit Middleware
 * Automatically logs all HTTP requests and responses for compliance and monitoring
 */
class AuditMiddleware
{
    private $auditLogger;
    private $db;
    private $config;

    public function __construct()
    {
        $this->auditLogger = new AuditLogger();
        $this->db = Database::getInstance();

        $this->config = [
            'enabled' => true,
            'log_request_body' => false, // Only log request body for specific endpoints
            'log_response_body' => false, // Only log response body for errors
            'sensitive_endpoints' => ['/api/auth/login', '/api/auth/register', '/api/users/*/password'],
            'exclude_endpoints' => ['/health', '/metrics', '/favicon.ico'],
            'log_headers' => ['User-Agent', 'Accept', 'Content-Type', 'X-Forwarded-For'],
            'max_body_log_size' => 1024, // Max bytes to log for request/response bodies
            'slow_request_threshold_ms' => 1000, // Log slow requests
            'exclude_methods' => ['OPTIONS'], // Don't log preflight requests
            'log_4xx_errors' => true,
            'log_5xx_errors' => true
        ];
    }

    /**
     * Handle audit middleware
     */
    public function handle(Request $request, callable $next)
    {
        if (!$this->config['enabled']) {
            return $next($request);
        }

        // Skip excluded endpoints and methods
        if ($this->shouldSkipLogging($request)) {
            return $next($request);
        }

        $startTime = microtime(true);
        $requestData = $this->captureRequestData($request);

        try {
            $response = $next($request);

            $processingTime = (microtime(true) - $startTime) * 1000; // Convert to milliseconds
            $responseData = $this->captureResponseData($response, $processingTime);

            // Log the request/response
            $this->logRequestResponse($requestData, $responseData);

            // Log slow requests
            if ($processingTime > $this->config['slow_request_threshold_ms']) {
                $this->logSlowRequest($requestData, $processingTime);
            }

            // Log errors
            if ($this->shouldLogError($response)) {
                $this->logErrorResponse($requestData, $responseData);
            }

            return $response;

        } catch (\Exception $e) {
            $processingTime = (microtime(true) - $startTime) * 1000;

            // Log the exception
            $this->logException($requestData, $e, $processingTime);

            throw $e;
        }
    }

    /**
     * Check if request should be skipped from logging
     */
    private function shouldSkipLogging(Request $request)
    {
        $path = $request->getPath();
        $method = $request->getMethod();

        // Skip excluded methods
        if (in_array($method, $this->config['exclude_methods'])) {
            return true;
        }

        // Skip excluded endpoints
        foreach ($this->config['exclude_endpoints'] as $excluded) {
            if (strpos($path, $excluded) === 0) {
                return true;
            }
        }

        return false;
    }

    /**
     * Capture request data for logging
     */
    private function captureRequestData(Request $request)
    {
        $data = [
            'method' => $request->getMethod(),
            'path' => $request->getPath(),
            'query_string' => $request->getQueryString(),
            'user_agent' => $request->getHeader('User-Agent'),
            'ip_address' => $this->getClientIP($request),
            'content_type' => $request->getHeader('Content-Type'),
            'content_length' => $request->getHeader('Content-Length'),
            'referer' => $request->getHeader('Referer'),
            'accept_language' => $request->getHeader('Accept-Language'),
            'timestamp' => date('c'),
            'session_id' => $this->getSessionId($request),
            'user_id' => $request->user['id'] ?? null
        ];

        // Capture selected headers
        $data['headers'] = [];
        foreach ($this->config['log_headers'] as $headerName) {
            $headerValue = $request->getHeader($headerName);
            if ($headerValue) {
                $data['headers'][$headerName] = $headerValue;
            }
        }

        // Capture request body for sensitive endpoints or when enabled
        if ($this->shouldLogRequestBody($request)) {
            $body = $request->getBody();
            if ($body) {
                $data['request_body'] = $this->sanitizeAndTruncate($body, 'request');
            }
        }

        // Capture query parameters
        $queryParams = $request->getQueryParams();
        if (!empty($queryParams)) {
            $data['query_params'] = $this->sanitizeQueryParams($queryParams);
        }

        return $data;
    }

    /**
     * Capture response data for logging
     */
    private function captureResponseData(Response $response, $processingTime)
    {
        $data = [
            'status_code' => $response->getStatusCode(),
            'status_text' => $response->getStatusText(),
            'content_type' => $response->getHeader('Content-Type'),
            'content_length' => $response->getHeader('Content-Length'),
            'processing_time_ms' => round($processingTime, 2),
            'timestamp' => date('c')
        ];

        // Capture response body for errors or when enabled
        if ($this->shouldLogResponseBody($response)) {
            $body = $response->getBody();
            if ($body) {
                $data['response_body'] = $this->sanitizeAndTruncate($body, 'response');
            }
        }

        return $data;
    }

    /**
     * Log request and response data
     */
    private function logRequestResponse($requestData, $responseData)
    {
        $auditData = [
            'event_type' => 'api_access',
            'event_category' => 'system',
            'user_id' => $requestData['user_id'],
            'session_id' => $requestData['session_id'],
            'ip_address' => $requestData['ip_address'],
            'user_agent' => $requestData['user_agent'],
            'resource_type' => 'api_endpoint',
            'resource_id' => $requestData['path'],
            'action' => 'access',
            'api_endpoint' => $requestData['path'],
            'http_method' => $requestData['method'],
            'response_status' => $responseData['status_code'],
            'processing_time_ms' => $responseData['processing_time_ms'],
            'severity' => $this->getSeverityLevel($responseData['status_code']),
            'metadata' => [
                'query_params' => $requestData['query_params'] ?? null,
                'request_body' => $requestData['request_body'] ?? null,
                'response_body' => $responseData['response_body'] ?? null,
                'headers' => $requestData['headers'] ?? null,
                'content_type' => $requestData['content_type'],
                'accept_language' => $requestData['accept_language']
            ]
        ];

        // Add compliance flags for sensitive operations
        if ($this->isSensitiveEndpoint($requestData['path'])) {
            $auditData['compliance_flags'] = ['gdpr', 'pci_dss'];
            $auditData['is_compliance_event'] = true;
        }

        $this->auditLogger->log(
            $auditData['event_type'],
            $auditData['event_category'],
            $auditData
        );
    }

    /**
     * Log slow requests
     */
    private function logSlowRequest($requestData, $processingTime)
    {
        $this->auditLogger->log('slow_request', 'system', [
            'user_id' => $requestData['user_id'],
            'resource_type' => 'api_endpoint',
            'resource_id' => $requestData['path'],
            'action' => 'slow_request',
            'processing_time_ms' => round($processingTime, 2),
            'severity' => 'warning',
            'api_endpoint' => $requestData['path'],
            'http_method' => $requestData['method'],
            'ip_address' => $requestData['ip_address'],
            'metadata' => [
                'threshold_ms' => $this->config['slow_request_threshold_ms'],
                'query_params' => $requestData['query_params'] ?? null
            ]
        ]);
    }

    /**
     * Log error responses
     */
    private function logErrorResponse($requestData, $responseData)
    {
        $this->auditLogger->log('api_error', 'system', [
            'user_id' => $requestData['user_id'],
            'resource_type' => 'api_endpoint',
            'resource_id' => $requestData['path'],
            'action' => 'error',
            'severity' => $responseData['status_code'] >= 500 ? 'error' : 'warning',
            'api_endpoint' => $requestData['path'],
            'http_method' => $requestData['method'],
            'response_status' => $responseData['status_code'],
            'error_message' => $responseData['response_body'] ?? 'HTTP ' . $responseData['status_code'],
            'ip_address' => $requestData['ip_address'],
            'metadata' => [
                'request_body' => $requestData['request_body'] ?? null,
                'response_body' => $responseData['response_body'] ?? null,
                'processing_time_ms' => $responseData['processing_time_ms']
            ]
        ]);
    }

    /**
     * Log exceptions
     */
    private function logException($requestData, \Exception $e, $processingTime)
    {
        $this->auditLogger->log('application_error', 'system', [
            'user_id' => $requestData['user_id'],
            'resource_type' => 'api_endpoint',
            'resource_id' => $requestData['path'],
            'action' => 'exception',
            'severity' => 'error',
            'api_endpoint' => $requestData['path'],
            'http_method' => $requestData['method'],
            'error_message' => $e->getMessage(),
            'processing_time_ms' => round($processingTime, 2),
            'ip_address' => $requestData['ip_address'],
            'metadata' => [
                'exception_type' => get_class($e),
                'file' => $e->getFile(),
                'line' => $e->getLine(),
                'trace' => substr($e->getTraceAsString(), 0, 1000), // Truncate trace
                'request_body' => $requestData['request_body'] ?? null
            ]
        ]);
    }

    /**
     * Check if request body should be logged
     */
    private function shouldLogRequestBody(Request $request)
    {
        if (!$this->config['log_request_body']) {
            return false;
        }

        // Always log sensitive endpoints
        if ($this->isSensitiveEndpoint($request->getPath())) {
            return true;
        }

        // Log POST/PUT/PATCH requests
        return in_array($request->getMethod(), ['POST', 'PUT', 'PATCH']);
    }

    /**
     * Check if response body should be logged
     */
    private function shouldLogResponseBody(Response $response)
    {
        if (!$this->config['log_response_body']) {
            return false;
        }

        // Always log error responses
        return $response->getStatusCode() >= 400;
    }

    /**
     * Check if endpoint is sensitive
     */
    private function isSensitiveEndpoint($path)
    {
        foreach ($this->config['sensitive_endpoints'] as $sensitive) {
            if (strpos($path, $sensitive) !== false) {
                return true;
            }
        }
        return false;
    }

    /**
     * Check if error should be logged
     */
    private function shouldLogError(Response $response)
    {
        $statusCode = $response->getStatusCode();

        if ($statusCode >= 500 && $this->config['log_5xx_errors']) {
            return true;
        }

        if ($statusCode >= 400 && $statusCode < 500 && $this->config['log_4xx_errors']) {
            return true;
        }

        return false;
    }

    /**
     * Sanitize and truncate data
     */
    private function sanitizeAndTruncate($data, $type)
    {
        if (is_array($data)) {
            $data = json_encode($data);
        }

        if (!is_string($data)) {
            return (string) $data;
        }

        // Truncate if too long
        if (strlen($data) > $this->config['max_body_log_size']) {
            $data = substr($data, 0, $this->config['max_body_log_size']) . '...[TRUNCATED]';
        }

        // Basic sanitization for sensitive data
        if ($type === 'request' && $this->containsSensitiveData($data)) {
            $data = $this->redactSensitiveData($data);
        }

        return $data;
    }

    /**
     * Sanitize query parameters
     */
    private function sanitizeQueryParams($params)
    {
        $sanitized = [];
        $sensitiveKeys = ['password', 'token', 'key', 'secret', 'api_key'];

        foreach ($params as $key => $value) {
            if (in_array(strtolower($key), $sensitiveKeys)) {
                $sanitized[$key] = '[REDACTED]';
            } else {
                $sanitized[$key] = is_array($value) ? json_encode($value) : (string) $value;
            }
        }

        return $sanitized;
    }

    /**
     * Check if data contains sensitive information
     */
    private function containsSensitiveData($data)
    {
        $sensitivePatterns = [
            '/password/i',
            '/token/i',
            '/secret/i',
            '/key/i',
            '/credit_card/i',
            '/ssn/i'
        ];

        foreach ($sensitivePatterns as $pattern) {
            if (preg_match($pattern, $data)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Redact sensitive data from string
     */
    private function redactSensitiveData($data)
    {
        // Simple redaction - replace sensitive values with [REDACTED]
        $data = preg_replace('/("password":\s*)"[^"]*"/i', '$1"[REDACTED]"', $data);
        $data = preg_replace('/("token":\s*)"[^"]*"/i', '$1"[REDACTED]"', $data);
        $data = preg_replace('/("secret":\s*)"[^"]*"/i', '$1"[REDACTED]"', $data);
        $data = preg_replace('/("key":\s*)"[^"]*"/i', '$1"[REDACTED]"', $data);

        return $data;
    }

    /**
     * Get severity level based on status code
     */
    private function getSeverityLevel($statusCode)
    {
        if ($statusCode >= 500) {
            return 'error';
        } elseif ($statusCode >= 400) {
            return 'warning';
        } elseif ($statusCode >= 300) {
            return 'info';
        } else {
            return 'debug';
        }
    }

    /**
     * Get client IP address
     */
    private function getClientIP(Request $request)
    {
        return $request->getClientIp();
    }

    /**
     * Get session ID from request
     */
    private function getSessionId(Request $request)
    {
        // Try to get from various sources
        return $request->getCookie('session_id') ??
               $request->getHeader('X-Session-ID') ??
               session_id() ??
               null;
    }

    /**
     * Configure audit middleware settings
     */
    public function configure($settings)
    {
        $this->config = array_merge($this->config, $settings);
    }
}
