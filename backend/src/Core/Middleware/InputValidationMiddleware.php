<?php
namespace TPT\Core\Middleware;

use TPT\Core\Request;
use TPT\Core\Response;
use TPT\Core\InputValidator;
use TPT\Core\InputSanitizer;

/**
 * Input Validation Middleware
 * Advanced sanitization and validation using dedicated classes
 */
class InputValidationMiddleware
{
    private $validator;
    private $sanitizer;
    private $logger;
    private $config;

    public function __construct()
    {
        $this->validator = new InputValidator();
        $this->sanitizer = new InputSanitizer();
        $this->logger = new \TPT\Core\Logger();

        $this->config = [
            'enable_validation' => true,
            'enable_sanitization' => true,
            'strict_mode' => false, // Block request on validation failure
            'log_validation_failures' => true,
            'log_sanitization_changes' => true,
            'max_request_size' => 1048576, // 1MB
            // Support attachments are base64 in JSON: a 10MB file is ~13.4MB on the wire
            'max_attachment_request_size' => 15728640, // 15MB
            'allowed_content_types' => [
                'application/json',
                'application/x-www-form-urlencoded',
                'multipart/form-data'
            ]
        ];
    }

    /**
     * Handle input validation and sanitization
     */
    public function handle(Request $request, callable $next)
    {
        if (!$this->config['enable_validation'] && !$this->config['enable_sanitization']) {
            return $next($request);
        }

        try {
            // Reject oversized bodies with 413 before anything else reads them
            $contentLength = (int) $request->getHeader('Content-Length');
            $sizeLimit = $this->getRequestSizeLimit($request);
            if ($contentLength > $sizeLimit) {
                $this->logger->warning('Request too large', [
                    'content_length' => $contentLength,
                    'max_allowed' => $sizeLimit
                ]);
                return Response::error('Request body too large', 413);
            }

            // Validate request content type
            if (!$this->validateRequestBasics($request)) {
                return Response::error('Invalid request', 400);
            }

            // Get validation context
            $context = $this->getValidationContext($request);

            // Sanitize input data
            if ($this->config['enable_sanitization']) {
                $request = $this->sanitizeRequestData($request, $context);
            }

            // Validate input data
            if ($this->config['enable_validation']) {
                $validationResult = $this->validateRequestData($request, $context);

                if (!$validationResult['valid']) {
                    $this->logValidationFailure($request, $validationResult);

                    if ($this->config['strict_mode']) {
                        return Response::error('Invalid input data', 400, [
                            'errors' => $validationResult['errors']
                        ]);
                    }
                }
            }

            // Validate file uploads if present
            if ($this->hasFileUploads($request)) {
                $fileValidation = $this->validateFileUploads($request);
                if (!$fileValidation['valid']) {
                    return Response::error('Invalid file upload', 400, [
                        'file_errors' => $fileValidation['errors']
                    ]);
                }
            }

            // Add validation metadata to request
            $request->validationMetadata = [
                'validated_at' => date('c'),
                'sanitized' => $this->config['enable_sanitization'],
                'validated' => $this->config['enable_validation'],
                'has_files' => $this->hasFileUploads($request)
            ];

            return $next($request);

        } catch (\Exception $e) {
            $this->logger->error('Input validation middleware error: ' . $e->getMessage(), [
                'path' => $request->getPath(),
                'method' => $request->getMethod(),
                'ip' => $this->getClientIP($request)
            ]);

            return Response::error('Input processing error', 500);
        }
    }

    /**
     * Body size cap for a request: attachment uploads get the larger limit
     */
    private function getRequestSizeLimit(Request $request)
    {
        if (str_contains((string) $request->getPath(), '/support/uploadAttachment/')) {
            return $this->config['max_attachment_request_size'];
        }

        return $this->config['max_request_size'];
    }

    /**
     * Validate basic request properties
     */
    private function validateRequestBasics(Request $request)
    {
        // Check content type for POST/PUT/PATCH requests
        $method = $request->getMethod();
        if (in_array($method, ['POST', 'PUT', 'PATCH'])) {
            $contentType = $request->getHeader('Content-Type');
            if ($contentType && !in_array($contentType, $this->config['allowed_content_types'])) {
                $this->logger->warning('Invalid content type', [
                    'content_type' => $contentType,
                    'allowed_types' => $this->config['allowed_content_types']
                ]);
                return false;
            }
        }

        return true;
    }

    /**
     * Get validation context for the request
     */
    private function getValidationContext(Request $request)
    {
        return [
            'route' => $request->getPath(),
            'method' => $request->getMethod(),
            'user_id' => $request->user['id'] ?? null,
            'ip_address' => $this->getClientIP($request),
            'user_agent' => $request->getHeader('User-Agent'),
            'headers' => $request->getHeaders()
        ];
    }

    /**
     * Sanitize request data
     */
    private function sanitizeRequestData(Request $request, $context)
    {
        $sanitizedData = [];

        // Sanitize query parameters
        $queryParams = $request->getQueryParams();
        if (!empty($queryParams)) {
            $sanitizedData['query'] = $this->sanitizer->sanitizeArray($queryParams, $this->getQuerySanitizationRules(), $context);
        }

        // Sanitize body data
        $bodyData = $request->getBody();
        if (!empty($bodyData)) {
            $sanitizedData['body'] = $this->sanitizer->sanitizeArray($bodyData, $this->getBodySanitizationRules(), $context);
        }

        // Store sanitized data on request
        $request->sanitizedData = $sanitizedData;

        return $request;
    }

    /**
     * Validate request data
     */
    private function validateRequestData(Request $request, $context)
    {
        $validationRules = $this->getValidationRules($request);

        // Validate query parameters
        $queryParams = $request->getQueryParams();
        if (!empty($queryParams)) {
            $queryValidation = $this->validator->validate($queryParams, $validationRules['query'] ?? [], $context);
            if (!$queryValidation) {
                return [
                    'valid' => false,
                    'errors' => ['query' => $this->validator->getErrors()]
                ];
            }
        }

        // Validate body data
        $bodyData = $request->getBody();
        if (!empty($bodyData)) {
            $bodyValidation = $this->validator->validate($bodyData, $validationRules['body'] ?? [], $context);
            if (!$bodyValidation) {
                return [
                    'valid' => false,
                    'errors' => ['body' => $this->validator->getErrors()]
                ];
            }
        }

        return ['valid' => true, 'errors' => []];
    }

    /**
     * Check if request has file uploads
     */
    private function hasFileUploads(Request $request)
    {
        return !empty($_FILES);
    }

    /**
     * Validate file uploads
     */
    private function validateFileUploads(Request $request)
    {
        $errors = [];
        $isValid = true;

        foreach ($_FILES as $fieldName => $file) {
            if (is_array($file['name'])) {
                // Multiple files
                for ($i = 0; $i < count($file['name']); $i++) {
                    $fileInfo = [
                        'name' => $file['name'][$i],
                        'type' => $file['type'][$i],
                        'tmp_name' => $file['tmp_name'][$i],
                        'error' => $file['error'][$i],
                        'size' => $file['size'][$i]
                    ];

                    $fileValidation = $this->validator->validateFile($fileInfo, $this->getFileValidationRules($fieldName));
                    if (!$fileValidation) {
                        $errors[$fieldName][$i] = $fileValidation;
                        $isValid = false;
                    }
                }
            } else {
                // Single file
                $fileValidation = $this->validator->validateFile($file, $this->getFileValidationRules($fieldName));
                if (!$fileValidation) {
                    $errors[$fieldName] = $fileValidation;
                    $isValid = false;
                }
            }
        }

        return [
            'valid' => $isValid,
            'errors' => $errors
        ];
    }

    /**
     * Get query parameter sanitization rules
     */
    private function getQuerySanitizationRules()
    {
        return [
            'page' => 'integer',
            'limit' => 'integer',
            'offset' => 'integer',
            'id' => 'integer',
            'user_id' => 'integer',
            'search' => 'string',
            'sort' => 'string',
            'order' => 'string',
            'filter' => 'string',
            'date_from' => 'date',
            'date_to' => 'date'
        ];
    }

    /**
     * Get body data sanitization rules
     */
    private function getBodySanitizationRules()
    {
        return [
            'email' => 'email',
            'password' => 'string',
            'first_name' => 'string',
            'last_name' => 'string',
            'phone' => 'phone',
            'address' => 'string',
            'city' => 'string',
            'country' => 'string',
            'postal_code' => 'string',
            'description' => 'html',
            'comments' => 'string',
            'amount' => 'numeric',
            'balance' => 'numeric',
            'latitude' => 'numeric',
            'longitude' => 'numeric',
            'card_number' => 'credit_card',
            'expiry_date' => 'string',
            'cvv' => 'string'
        ];
    }

    /**
     * Get validation rules for request
     */
    private function getValidationRules(Request $request)
    {
        $route = $request->getPath();
        $method = $request->getMethod();

        // Default rules
        $rules = [
            'query' => [
                'page' => 'integer|min:1',
                'limit' => 'integer|min:1|max:1000',
                'offset' => 'integer|min:0',
                'id' => 'integer|min:1',
                'user_id' => 'integer|min:1',
                'search' => 'max:255',
                'sort' => 'in:id,name,email,created_at',
                'order' => 'in:asc,desc',
                'date_from' => 'date',
                'date_to' => 'date'
            ],
            'body' => []
        ];

        // Route-specific rules
        switch (true) {
            case preg_match('#^/api/auth/register$#', $route) && $method === 'POST':
                $rules['body'] = [
                    'email' => 'required|email|max:255|unique:users',
                    'password' => 'required|min:8|max:255',
                    'first_name' => 'required|max:50',
                    'last_name' => 'required|max:50',
                    'phone' => 'max:20',
                    'date_of_birth' => 'date'
                ];
                break;

            case preg_match('#^/api/auth/login$#', $route) && $method === 'POST':
                $rules['body'] = [
                    'email' => 'required|email',
                    'password' => 'required'
                ];
                break;

            case preg_match('#^/api/users/\d+$#', $route) && $method === 'PUT':
                $rules['body'] = [
                    'email' => 'email|max:255',
                    'first_name' => 'max:50',
                    'last_name' => 'max:50',
                    'phone' => 'max:20',
                    'date_of_birth' => 'date'
                ];
                break;

            case preg_match('#^/api/trips$#', $route) && $method === 'POST':
                $rules['body'] = [
                    'start_location' => 'required',
                    'end_location' => 'required',
                    'fare_amount' => 'numeric|min:0'
                ];
                break;

            case preg_match('#^/api/payments$#', $route) && $method === 'POST':
                $rules['body'] = [
                    'amount' => 'required|numeric|min:0.01',
                    'currency' => 'required|in:USD,EUR,GBP',
                    'payment_method' => 'required|in:credit_card,paypal,bank_transfer',
                    'card_number' => 'no_xss',
                    'expiry_date' => 'max:10',
                    'cvv' => 'max:4'
                ];
                break;
        }

        return $rules;
    }

    /**
     * Get file validation rules
     */
    private function getFileValidationRules($fieldName)
    {
        $rules = [
            'max_size' => 5242880, // 5MB default
            'allowed_mime_types' => ['image/jpeg', 'image/png', 'image/gif'],
            'allowed_extensions' => ['jpg', 'jpeg', 'png', 'gif'],
            'scan_content' => true
        ];

        // Field-specific rules
        switch ($fieldName) {
            case 'profile_image':
                $rules['max_size'] = 2097152; // 2MB
                $rules['allowed_mime_types'] = ['image/jpeg', 'image/png'];
                $rules['allowed_extensions'] = ['jpg', 'jpeg', 'png'];
                break;

            case 'document':
                $rules['max_size'] = 10485760; // 10MB
                $rules['allowed_mime_types'] = ['application/pdf', 'image/jpeg', 'image/png'];
                $rules['allowed_extensions'] = ['pdf', 'jpg', 'jpeg', 'png'];
                break;
        }

        return $rules;
    }

    /**
     * Log validation failure
     */
    private function logValidationFailure(Request $request, $validationResult)
    {
        if (!$this->config['log_validation_failures']) {
            return;
        }

        $this->logger->warning('Input validation failed', [
            'path' => $request->getPath(),
            'method' => $request->getMethod(),
            'ip' => $this->getClientIP($request),
            'user_id' => $request->user['id'] ?? null,
            'errors' => $validationResult['errors']
        ]);
    }

    /**
     * Get client IP address
     */
    private function getClientIP(Request $request)
    {
        return $request->getClientIp();
    }

    /**
     * Get sanitized data from request
     */
    public static function getSanitizedData(Request $request)
    {
        return $request->sanitizedData ?? [];
    }

    /**
     * Get validation metadata from request
     */
    public static function getValidationMetadata(Request $request)
    {
        return $request->validationMetadata ?? [];
    }

    /**
     * Configure middleware settings
     */
    public function configure($settings)
    {
        $this->config = array_merge($this->config, $settings);
    }
}
?>
