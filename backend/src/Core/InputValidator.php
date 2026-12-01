<?php
namespace TPT\Core;

use TPT\Core\Database;

/**
 * Input Validation System
 * Comprehensive validation and sanitization for all user inputs
 */
class InputValidator
{
    private $db;
    private $logger;
    private $rules = [];
    private $errors = [];

    // Common validation patterns
    private $patterns = [
        'email' => '/^[a-zA-Z0-9._%+-]+@[a-zA-Z0-9.-]+\.[a-zA-Z]{2,}$/',
        'phone' => '/^\+?[1-9]\d{1,14}$/',
        'uuid' => '/^[0-9a-f]{8}-[0-9a-f]{4}-[1-5][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i',
        'url' => '/^https?:\/\/(www\.)?[-a-zA-Z0-9@:%._\+~#=]{1,256}\.[a-zA-Z0-9()]{1,6}\b([-a-zA-Z0-9()@:%_\+.~#?&\/\/=]*)$/',
        'ip' => '/^(?:(?:25[0-5]|2[0-4][0-9]|[01]?[0-9][0-9]?)\.){3}(?:25[0-5]|2[0-4][0-9]|[01]?[0-9][0-9]?)$/',
        'credit_card' => '/^(?:4[0-9]{12}(?:[0-9]{3})?|5[1-5][0-9]{14}|3[47][0-9]{13}|6(?:011|5[0-9]{2})[0-9]{12})$/',
        'postal_code' => '/^[A-Z]{1,2}[0-9][A-Z0-9]? ?[0-9][A-Z]{2}$/i', // UK format
        'date' => '/^\d{4}-\d{2}-\d{2}$/',
        'time' => '/^\d{2}:\d{2}(:\d{2})?$/',
        'latitude' => '/^(-?[1-8]?\d(?:\.\d{1,6})?|90(?:\.0{1,6})?)$/i',
        'longitude' => '/^(-?(?:1[0-7]|[1-9])?\d(?:\.\d{1,6})?|180(?:\.0{1,6})?)$/i'
    ];

    // XSS attack patterns
    private $xssPatterns = [
        '/<script\b[^<]*(?:(?!<\/script>)<[^<]*)*<\/script>/gi',
        '/javascript:/gi',
        '/vbscript:/gi',
        '/onload\s*=/gi',
        '/onerror\s*=/gi',
        '/onclick\s*=/gi',
        '/onmouseover\s*=/gi',
        '/onmouseout\s*=/gi',
        '/onkeydown\s*=/gi',
        '/onkeyup\s*=/gi',
        '/onkeypress\s*=/gi',
        '/<iframe\b[^<]*(?:(?!<\/iframe>)<[^<]*)*<\/iframe>/gi',
        '/<object\b[^<]*(?:(?!<\/object>)<[^<]*)*<\/object>/gi',
        '/<embed\b[^<]*(?:(?!<\/embed>)<[^<]*)*<\/embed>/gi'
    ];

    // SQL injection patterns
    private $sqlInjectionPatterns = [
        '/(\b(union|select|insert|update|delete|drop|create|alter|exec|execute)\b)/i',
        '/(\'|\")(.*?)(\;|\-\-)/i',
        '/(1=1|1=0)/i',
        '/(or\s+1=1|and\s+1=1)/i',
        '/(script|javascript|vbscript|onload|onerror)/i',
        '/(\%27|\%22|\%3B|\%2D|\%2D)/i' // URL encoded
    ];

    public function __construct()
    {
        $this->db = Database::getInstance();
        $this->logger = new Logger();
        $this->loadValidationRules();
    }

    /**
     * Validate input data against rules
     */
    /**
     * Email address check (FILTER_VALIDATE_EMAIL); rejects markup and malformed input
     */
    public function validateEmail($email)
    {
        return is_string($email) && filter_var($email, FILTER_VALIDATE_EMAIL) !== false;
    }

    /**
     * http(s) URL only; rejects javascript:, data: and other schemes
     */
    public function validateURL($url)
    {
        if (!is_string($url) || filter_var($url, FILTER_VALIDATE_URL) === false) {
            return false;
        }

        $scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));
        return in_array($scheme, ['http', 'https'], true);
    }

    /**
     * Phone number: digits with optional leading +, spaces, dashes, dots and brackets
     */
    public function validatePhone($phone)
    {
        return is_string($phone)
            && preg_match('/^\+?[0-9 ().\-]{7,20}$/', $phone) === 1
            && preg_match('/[0-9]/', $phone) === 1;
    }

    /**
     * Reject file names that can be used to escape the upload directory or run code.
     * Any dot-separated extension that is executable is refused, including
     * double extensions such as shell.php.jpg.
     */
    public function validateFileName($name)
    {
        if (!is_string($name) || $name === '' || strlen($name) > 255) {
            return false;
        }

        if (preg_match('/[\/\\\\\x00]/', $name) || str_contains($name, '..')) {
            return false;
        }

        $executable = ['php', 'php3', 'php4', 'php5', 'phtml', 'phar', 'asp', 'aspx', 'jsp', 'cgi', 'pl', 'py',
            'sh', 'bat', 'cmd', 'exe', 'com', 'js', 'vbs', 'ps1'];

        $parts = explode('.', strtolower($name));
        array_shift($parts);
        foreach ($parts as $part) {
            if (in_array($part, $executable, true)) {
                return false;
            }
        }

        return true;
    }

    public function validate($data, $rules = [], $context = [])
    {
        $this->errors = [];

        // Load custom rules from database if context provided
        if (!empty($context['route'])) {
            $customRules = $this->getCustomRules($context['route'], $context['method'] ?? 'POST');
            $rules = array_merge($rules, $customRules);
        }

        foreach ($rules as $field => $fieldRules) {
            $value = $data[$field] ?? null;

            if (is_string($fieldRules)) {
                $fieldRules = explode('|', $fieldRules);
            }

            foreach ($fieldRules as $rule) {
                if (!$this->validateRule($field, $value, $rule, $data)) {
                    break; // Stop validating this field if one rule fails
                }
            }
        }

        return empty($this->errors);
    }

    /**
     * Validate a single rule
     */
    private function validateRule($field, $value, $rule, $allData = [])
    {
        $ruleParts = explode(':', $rule, 2);
        $ruleName = $ruleParts[0];
        $ruleParam = $ruleParts[1] ?? null;

        switch ($ruleName) {
            case 'required':
                if (empty($value) && $value !== '0' && $value !== 0) {
                    $this->addError($field, 'required', 'This field is required');
                    return false;
                }
                break;

            case 'email':
                if (!empty($value) && !preg_match($this->patterns['email'], $value)) {
                    $this->addError($field, 'email', 'Invalid email format');
                    return false;
                }
                break;

            case 'phone':
                if (!empty($value) && !preg_match($this->patterns['phone'], $value)) {
                    $this->addError($field, 'phone', 'Invalid phone number format');
                    return false;
                }
                break;

            case 'url':
                if (!empty($value) && !preg_match($this->patterns['url'], $value)) {
                    $this->addError($field, 'url', 'Invalid URL format');
                    return false;
                }
                break;

            case 'uuid':
                if (!empty($value) && !preg_match($this->patterns['uuid'], $value)) {
                    $this->addError($field, 'uuid', 'Invalid UUID format');
                    return false;
                }
                break;

            case 'ip':
                if (!empty($value) && !preg_match($this->patterns['ip'], $value)) {
                    $this->addError($field, 'ip', 'Invalid IP address format');
                    return false;
                }
                break;

            case 'date':
                if (!empty($value) && !preg_match($this->patterns['date'], $value)) {
                    $this->addError($field, 'date', 'Invalid date format (YYYY-MM-DD)');
                    return false;
                }
                break;

            case 'numeric':
                if (!empty($value) && !is_numeric($value)) {
                    $this->addError($field, 'numeric', 'Must be a number');
                    return false;
                }
                break;

            case 'integer':
                if (!empty($value) && !filter_var($value, FILTER_VALIDATE_INT)) {
                    $this->addError($field, 'integer', 'Must be an integer');
                    return false;
                }
                break;

            case 'boolean':
                if (!empty($value) && !filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE)) {
                    $this->addError($field, 'boolean', 'Must be true or false');
                    return false;
                }
                break;

            case 'min':
                if (isset($value) && strlen($value) < $ruleParam) {
                    $this->addError($field, 'min', "Minimum length is {$ruleParam} characters");
                    return false;
                }
                break;

            case 'max':
                if (isset($value) && strlen($value) > $ruleParam) {
                    $this->addError($field, 'max', "Maximum length is {$ruleParam} characters");
                    return false;
                }
                break;

            case 'between':
                $params = explode(',', $ruleParam);
                if (isset($value) && (strlen($value) < $params[0] || strlen($value) > $params[1])) {
                    $this->addError($field, 'between', "Length must be between {$params[0]} and {$params[1]} characters");
                    return false;
                }
                break;

            case 'in':
                $allowedValues = explode(',', $ruleParam);
                if (isset($value) && !in_array($value, $allowedValues)) {
                    $this->addError($field, 'in', 'Invalid value');
                    return false;
                }
                break;

            case 'regex':
                if (!empty($value) && !preg_match($ruleParam, $value)) {
                    $this->addError($field, 'regex', 'Invalid format');
                    return false;
                }
                break;

            case 'unique':
                if (!empty($value) && !$this->isUnique($field, $value, $ruleParam)) {
                    $this->addError($field, 'unique', 'Value must be unique');
                    return false;
                }
                break;

            case 'exists':
                if (!empty($value) && !$this->exists($field, $value, $ruleParam)) {
                    $this->addError($field, 'exists', 'Referenced record does not exist');
                    return false;
                }
                break;

            case 'no_xss':
                if (!empty($value) && $this->containsXSS($value)) {
                    $this->logSecurityEvent('xss_attempt', $field, $value);
                    $this->addError($field, 'no_xss', 'Invalid characters detected');
                    return false;
                }
                break;

            case 'no_sql_injection':
                if (!empty($value) && $this->containsSQLInjection($value)) {
                    $this->logSecurityEvent('sql_injection_attempt', $field, $value);
                    $this->addError($field, 'no_sql_injection', 'Invalid input detected');
                    return false;
                }
                break;

            case 'safe_filename':
                if (!empty($value) && !$this->isSafeFilename($value)) {
                    $this->addError($field, 'safe_filename', 'Invalid filename');
                    return false;
                }
                break;

            case 'latitude':
                if (!empty($value) && !preg_match($this->patterns['latitude'], $value)) {
                    $this->addError($field, 'latitude', 'Invalid latitude');
                    return false;
                }
                break;

            case 'longitude':
                if (!empty($value) && !preg_match($this->patterns['longitude'], $value)) {
                    $this->addError($field, 'longitude', 'Invalid longitude');
                    return false;
                }
                break;
        }

        return true;
    }

    /**
     * Check if value is unique in database
     */
    private function isUnique($field, $value, $table)
    {
        try {
            $result = $this->db->fetchOne("SELECT COUNT(*) as count FROM {$table} WHERE {$field} = ?", [$value]);
            return ($result['count'] ?? 0) == 0;
        } catch (\Exception $e) {
            return false;
        }
    }

    /**
     * Check if referenced record exists
     */
    private function exists($field, $value, $table)
    {
        try {
            $result = $this->db->fetchOne("SELECT COUNT(*) as count FROM {$table} WHERE {$field} = ?", [$value]);
            return ($result['count'] ?? 0) > 0;
        } catch (\Exception $e) {
            return false;
        }
    }

    /**
     * Check for XSS attack patterns
     */
    private function containsXSS($value)
    {
        foreach ($this->xssPatterns as $pattern) {
            if (preg_match($pattern, $value)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Check for SQL injection patterns
     */
    private function containsSQLInjection($value)
    {
        foreach ($this->sqlInjectionPatterns as $pattern) {
            if (preg_match($pattern, $value)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Check if filename is safe
     */
    private function isSafeFilename($filename)
    {
        // Remove path components
        $filename = basename($filename);

        // Check for dangerous characters
        if (preg_match('/[<>:"\/\\|?*\x00-\x1f]/', $filename)) {
            return false;
        }

        // Check for dangerous extensions
        $dangerousExtensions = ['php', 'php3', 'php4', 'php5', 'phtml', 'exe', 'bat', 'cmd', 'com', 'scr', 'pif'];
        $extension = strtolower(pathinfo($filename, PATHINFO_EXTENSION));

        if (in_array($extension, $dangerousExtensions)) {
            return false;
        }

        return true;
    }

    /**
     * Add validation error
     */
    private function addError($field, $rule, $message)
    {
        $this->errors[$field][] = [
            'rule' => $rule,
            'message' => $message
        ];
    }

    /**
     * Get validation errors
     */
    public function errors()
    {
        return $this->errors;
    }

    /**
     * Get first error for field
     */
    public function firstError($field)
    {
        return $this->errors[$field][0]['message'] ?? null;
    }

    /**
     * Load custom validation rules from database
     */
    private function loadValidationRules()
    {
        $rows = $this->db->fetchAll("
            SELECT * FROM validation_rules
            WHERE is_active = true
            ORDER BY field_name
        ");

        // PDO returns PostgreSQL TEXT[] as a string such as {/a,/b}; in_array() needs an array
        foreach ($rows as &$row) {
            if (isset($row['applies_to']) && is_string($row['applies_to'])) {
                $inner = trim($row['applies_to'], '{}');
                $row['applies_to'] = $inner === '' ? [] : str_getcsv($inner);
            }
        }
        unset($row);

        $this->rules = $rows;
    }

    /**
     * Get custom rules for route
     */
    private function getCustomRules($route, $method)
    {
        $customRules = [];

        foreach ($this->rules as $rule) {
            if (!empty($rule['applies_to']) && in_array($route, $rule['applies_to'])) {
                $customRules[$rule['field_name']] = $rule['rule_type'] . ':' . $rule['rule_value'];
            }
        }

        return $customRules;
    }

    /**
     * Log security event
     */
    private function logSecurityEvent($eventType, $field, $value, $context = [])
    {
        $eventData = [
            'event_type' => $eventType,
            'severity' => 'high',
            'route' => $context['route'] ?? null,
            'method' => $context['method'] ?? null,
            'details' => json_encode([
                'field' => $field,
                'input_value' => substr($value, 0, 100), // Truncate for security
                'user_id' => $context['user_id'] ?? null,
                'ip_address' => $context['ip_address'] ?? null
            ])
        ];

        try {
            $this->db->insert('security_events', $eventData);
        } catch (\Exception $e) {
            // Log error but don't fail validation
            error_log('Failed to log security event: ' . $e->getMessage());
        }
    }

    /**
     * Validate file upload
     */
    public function validateFile($file, $rules = [])
    {
        $errors = [];

        // Check file size
        if (isset($rules['max_size']) && $file['size'] > $rules['max_size']) {
            $errors[] = 'File size exceeds maximum allowed size';
        }

        // Check MIME type
        if (isset($rules['allowed_mime_types'])) {
            $allowedTypes = is_array($rules['allowed_mime_types']) ? $rules['allowed_mime_types'] : [$rules['allowed_mime_types']];
            if (!in_array($file['type'], $allowedTypes)) {
                $errors[] = 'File type not allowed';
            }
        }

        // Check file extension
        if (isset($rules['allowed_extensions'])) {
            $extension = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
            $allowedExtensions = is_array($rules['allowed_extensions']) ? $rules['allowed_extensions'] : [$rules['allowed_extensions']];
            if (!in_array($extension, $allowedExtensions)) {
                $errors[] = 'File extension not allowed';
            }
        }

        // Check for dangerous content
        if (isset($rules['scan_content']) && $rules['scan_content']) {
            if ($this->containsMaliciousContent($file['tmp_name'])) {
                $errors[] = 'File contains potentially malicious content';
            }
        }

        return empty($errors) ? true : $errors;
    }

    /**
     * Check file for malicious content
     */
    private function containsMaliciousContent($filePath)
    {
        // Basic check for common malicious patterns
        $content = file_get_contents($filePath);

        $maliciousPatterns = [
            '/<\?php/i',
            '/<%/i',
            '/<script/i',
            '/javascript:/i',
            '/vbscript:/i',
            '/onload\s*=/i',
            '/eval\s*\(/i'
        ];

        foreach ($maliciousPatterns as $pattern) {
            if (preg_match($pattern, $content)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Sanitize input data
     */
    public function sanitize($data, $rules = [])
    {
        $sanitized = [];

        foreach ($data as $key => $value) {
            $rule = $rules[$key] ?? 'string';

            switch ($rule) {
                case 'email':
                    $sanitized[$key] = filter_var($value, FILTER_SANITIZE_EMAIL);
                    break;

                case 'url':
                    $sanitized[$key] = filter_var($value, FILTER_SANITIZE_URL);
                    break;

                case 'string':
                default:
                    $sanitized[$key] = $this->sanitizeString($value);
                    break;

                case 'html':
                    $sanitized[$key] = $this->sanitizeHtml($value);
                    break;

                case 'numeric':
                    $sanitized[$key] = filter_var($value, FILTER_SANITIZE_NUMBER_FLOAT, FILTER_FLAG_ALLOW_FRACTION);
                    break;

                case 'integer':
                    $sanitized[$key] = filter_var($value, FILTER_SANITIZE_NUMBER_INT);
                    break;
            }
        }

        return $sanitized;
    }

    /**
     * Sanitize string input
     */
    private function sanitizeString($value)
    {
        if (!is_string($value)) {
            return $value;
        }

        // Remove null bytes
        $value = str_replace("\0", '', $value);

        // Remove control characters except newlines and tabs
        $value = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', $value);

        // Trim whitespace
        $value = trim($value);

        return $value;
    }

    /**
     * Sanitize HTML input
     */
    private function sanitizeHtml($value)
    {
        if (!is_string($value)) {
            return $value;
        }

        // Remove dangerous tags and attributes
        $allowedTags = '<p><br><strong><em><u><h1><h2><h3><h4><h5><h6><ul><ol><li><a><img>';
        $allowedAttributes = ['href', 'src', 'alt', 'title'];

        // Use PHP's built-in strip_tags for basic sanitization
        $value = strip_tags($value, $allowedTags);

        // Remove dangerous attributes
        $value = preg_replace('/<([^>]+)on\w+="[^"]*"/i', '<$1', $value);
        $value = preg_replace('/<([^>]+)javascript:[^>]+/i', '<$1', $value);

        return $value;
    }

    /**
     * Validate and sanitize input with logging
     */
    public function validateAndSanitize($data, $rules = [], $context = [])
    {
        // First sanitize
        $sanitized = $this->sanitize($data, $rules);

        // Then validate
        $isValid = $this->validate($sanitized, $rules, $context);

        // Log validation results
        $this->logValidationResult($data, $sanitized, $rules, $isValid, $context);

        return [
            'valid' => $isValid,
            'data' => $sanitized,
            'errors' => $this->errors
        ];
    }

    /**
     * Log validation result
     */
    private function logValidationResult($original, $sanitized, $rules, $isValid, $context)
    {
        $logData = [
            'user_id' => $context['user_id'] ?? null,
            'source_ip' => $context['ip_address'] ?? null,
            'route' => $context['route'] ?? null,
            'method' => $context['method'] ?? null,
            'validation_result' => $isValid ? 'passed' : 'failed',
            'request_headers' => json_encode($context['headers'] ?? [])
        ];

        // Log each field validation
        foreach ($rules as $field => $fieldRules) {
            $fieldLog = $logData;
            $fieldLog['field_name'] = $field;
            $fieldLog['input_value'] = substr($original[$field] ?? '', 0, 255);

            if (isset($this->errors[$field])) {
                $fieldLog['validation_result'] = 'failed';
                $fieldLog['error_message'] = json_encode($this->errors[$field]);
            } elseif ($original[$field] !== $sanitized[$field]) {
                $fieldLog['validation_result'] = 'sanitized';
            }

            try {
                $this->db->insert('validation_logs', $fieldLog);
            } catch (\Exception $e) {
                // Log error but don't fail
                error_log('Failed to log validation: ' . $e->getMessage());
            }
        }
    }
}
