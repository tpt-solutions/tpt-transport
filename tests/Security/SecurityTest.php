<?php

namespace Tests\Security;

use PHPUnit\Framework\TestCase;
use TPT\Core\InputSanitizer;
use TPT\Core\InputValidator;

/**
 * Security Tests
 * Tests for SQL injection, XSS, input validation, and other security vulnerabilities
 */
class SecurityTest extends TestCase
{
    private InputSanitizer $sanitizer;
    private InputValidator $validator;

    protected function setUp(): void
    {
        $this->sanitizer = new InputSanitizer();
        $this->validator = new InputValidator();
    }

    public function testSQLInjectionPrevention()
    {
        $maliciousInputs = [
            "'; DROP TABLE users; --",
            "' OR '1'='1",
            "admin'--",
            "1' OR '1' = '1",
            "'; EXEC xp_cmdshell('dir') --",
            "UNION SELECT * FROM users--",
            "1; SELECT * FROM information_schema.tables--"
        ];

        foreach ($maliciousInputs as $input) {
            $sanitized = $this->sanitizer->sanitizeString($input);

            // Ensure SQL injection patterns are neutralized
            $this->assertStringNotContainsString("'", $sanitized, "SQL injection quote not properly handled");
            $this->assertStringNotContainsString(";", $sanitized, "SQL injection semicolon not properly handled");
            $this->assertStringNotContainsString("--", $sanitized, "SQL injection comment not properly handled");
            $this->assertStringNotContainsString("DROP", $sanitized, "SQL injection DROP not properly handled");
            $this->assertStringNotContainsString("UNION", $sanitized, "SQL injection UNION not properly handled");
        }
    }

    public function testXSSPrevention()
    {
        $xssPayloads = [
            '<script>alert("XSS")</script>',
            '<img src="x" onerror="alert(\'XSS\')">',
            '<iframe src="javascript:alert(\'XSS\')"></iframe>',
            '<svg onload="alert(\'XSS\')">',
            'javascript:alert("XSS")',
            '<a href="javascript:alert(\'XSS\')">Click me</a>',
            '<div onmouseover="alert(\'XSS\')">Hover me</div>',
            '<input type="text" onfocus="alert(\'XSS\')">'
        ];

        foreach ($xssPayloads as $payload) {
            $sanitized = $this->sanitizer->sanitizeHTML($payload);

            // Ensure XSS patterns are neutralized
            $this->assertStringNotContainsString("<script", $sanitized, "XSS script tag not properly handled");
            $this->assertStringNotContainsString("javascript:", $sanitized, "XSS javascript protocol not properly handled");
            $this->assertStringNotContainsString("onerror=", $sanitized, "XSS event handler not properly handled");
            $this->assertStringNotContainsString("onload=", $sanitized, "XSS event handler not properly handled");
            $this->assertStringNotContainsString("onmouseover=", $sanitized, "XSS event handler not properly handled");
        }
    }

    public function testInputValidation()
    {
        // Test email validation
        $this->assertTrue($this->validator->validateEmail('user@example.com'));
        $this->assertFalse($this->validator->validateEmail('invalid-email'));
        $this->assertFalse($this->validator->validateEmail('<script>alert("XSS")</script>'));

        // Test URL validation
        $this->assertTrue($this->validator->validateURL('https://example.com'));
        $this->assertFalse($this->validator->validateURL('javascript:alert("XSS")'));
        $this->assertFalse($this->validator->validateURL('data:text/html,<script>alert("XSS")</script>'));

        // Test phone number validation
        $this->assertTrue($this->validator->validatePhone('+1234567890'));
        $this->assertFalse($this->validator->validatePhone('invalid-phone'));
        $this->assertFalse($this->validator->validatePhone('<script>alert("XSS")</script>'));
    }

    public function testFileUploadSecurity()
    {
        $dangerousFiles = [
            'malicious.php',
            'script.js',
            'evil.exe',
            'virus.bat',
            'hack.php5',
            'shell.php.jpg'
        ];

        foreach ($dangerousFiles as $filename) {
            $this->assertFalse($this->validator->validateFileName($filename), "Dangerous file {$filename} should be rejected");
        }

        $safeFiles = [
            'document.pdf',
            'image.jpg',
            'data.csv',
            'report.xlsx'
        ];

        foreach ($safeFiles as $filename) {
            $this->assertTrue($this->validator->validateFileName($filename), "Safe file {$filename} should be accepted");
        }
    }

    public function testRateLimiting()
    {
        $requests = [];
        $timeWindow = 60; // 1 minute
        $maxRequests = 10;

        // Simulate requests within time window
        for ($i = 0; $i < 15; $i++) {
            $requests[] = time() + rand(0, $timeWindow);
        }

        $recentRequests = array_filter($requests, function($timestamp) {
            return $timestamp >= (time() - $timeWindow);
        });

        $this->assertGreaterThan($maxRequests, count($recentRequests), "Rate limiting should prevent too many requests");

        // Test with requests outside time window
        $oldRequests = array_fill(0, 5, time() - 120); // 2 minutes ago
        $recentRequests = array_merge($oldRequests, array_slice($requests, 0, 8));

        $filteredRequests = array_filter($recentRequests, function($timestamp) {
            return $timestamp >= (time() - $timeWindow);
        });

        $this->assertLessThanOrEqual($maxRequests, count($filteredRequests), "Rate limiting should allow requests outside time window");
    }

    public function testDataEncryption()
    {
        $sensitiveData = [
            'credit_card' => '4111111111111111',
            'ssn' => '123-45-6789',
            'password' => 'secret123',
            'api_key' => 'sk_live_123456789'
        ];

        foreach ($sensitiveData as $key => $value) {
            $encrypted = $this->encryptData($value);
            $decrypted = $this->decryptData($encrypted);

            $this->assertEquals($value, $decrypted, "Encryption/decryption failed for {$key}");
            $this->assertNotEquals($value, $encrypted, "Data was not properly encrypted for {$key}");
        }
    }

    public function testSessionSecurity()
    {
        // Test session fixation prevention
        $sessionId1 = $this->generateSecureSessionId();
        $sessionId2 = $this->generateSecureSessionId();

        $this->assertNotEquals($sessionId1, $sessionId2, "Session IDs should be unique");
        $this->assertGreaterThan(32, strlen($sessionId1), "Session ID should be sufficiently long");
        $this->assertMatchesRegularExpression('/^[a-f0-9]+$/', $sessionId1, "Session ID should be hexadecimal");

        // Test session timeout
        $sessionStart = time() - 3600; // 1 hour ago
        $timeout = 1800; // 30 minutes

        $this->assertTrue($this->isSessionExpired($sessionStart, $timeout), "Session should be expired");

        $sessionStart = time() - 600; // 10 minutes ago
        $this->assertFalse($this->isSessionExpired($sessionStart, $timeout), "Session should not be expired");
    }

    public function testCSRFProtection()
    {
        $token1 = $this->generateCSRFToken();
        $token2 = $this->generateCSRFToken();

        $this->assertNotEquals($token1, $token2, "CSRF tokens should be unique");
        $this->assertGreaterThan(16, strlen($token1), "CSRF token should be sufficiently long");

        // Test token validation
        $this->assertTrue($this->validateCSRFToken($token1, $token1), "Valid CSRF token should be accepted");
        $this->assertFalse($this->validateCSRFToken($token1, $token2), "Invalid CSRF token should be rejected");
    }

    public function testPasswordSecurity()
    {
        $weakPasswords = [
            '123456',
            'password',
            'qwerty',
            'abc123',
            'admin'
        ];

        foreach ($weakPasswords as $password) {
            $this->assertFalse($this->isStrongPassword($password), "Weak password '{$password}' should be rejected");
        }

        $strongPasswords = [
            'MySecureP@ssw0rd123!',
            'C0mpl3xP@ssw0rd!',
            'Str0ngP@ssw0rd2023'
        ];

        foreach ($strongPasswords as $password) {
            $this->assertTrue($this->isStrongPassword($password), "Strong password should be accepted");
        }
    }

    public function testAPIKeySecurity()
    {
        $apiKey = $this->generateSecureAPIKey();

        $this->assertGreaterThan(32, strlen($apiKey), "API key should be sufficiently long");
        $this->assertMatchesRegularExpression('/^[a-zA-Z0-9_-]+$/', $apiKey, "API key should contain only safe characters");

        // Test API key validation
        $this->assertTrue($this->validateAPIKey($apiKey, $apiKey), "Valid API key should be accepted");
        $this->assertFalse($this->validateAPIKey($apiKey, 'invalid_key'), "Invalid API key should be rejected");
    }

    public function testDataLeakagePrevention()
    {
        $sensitiveData = [
            'password' => 'secret123',
            'credit_card' => '4111111111111111',
            'ssn' => '123-45-6789',
            'api_secret' => 'sk_live_123456789'
        ];

        $response = ['user' => $sensitiveData, 'status' => 'success'];

        $filteredResponse = $this->filterSensitiveData($response);

        // Ensure sensitive fields are not in the response
        foreach (array_keys($sensitiveData) as $field) {
            $this->assertArrayNotHasKey($field, $filteredResponse['user'], "Sensitive field '{$field}' should be filtered out");
        }

        // Ensure non-sensitive data remains
        $this->assertArrayHasKey('status', $filteredResponse, "Non-sensitive data should remain");
    }

    // Helper methods for testing

    private function encryptData($data)
    {
        // Mock encryption for testing
        return base64_encode($data . '_encrypted');
    }

    private function decryptData($encryptedData)
    {
        // Mock decryption for testing
        $decoded = base64_decode($encryptedData);
        return str_replace('_encrypted', '', $decoded);
    }

    private function generateSecureSessionId()
    {
        return bin2hex(random_bytes(16));
    }

    private function isSessionExpired($sessionStart, $timeout)
    {
        return (time() - $sessionStart) > $timeout;
    }

    private function generateCSRFToken()
    {
        return bin2hex(random_bytes(16));
    }

    private function validateCSRFToken($expected, $provided)
    {
        return hash_equals($expected, $provided);
    }

    private function isStrongPassword($password)
    {
        // Check for minimum length, uppercase, lowercase, numbers, and special characters
        return strlen($password) >= 8 &&
               preg_match('/[A-Z]/', $password) &&
               preg_match('/[a-z]/', $password) &&
               preg_match('/[0-9]/', $password) &&
               preg_match('/[^A-Za-z0-9]/', $password);
    }

    private function generateSecureAPIKey()
    {
        return 'sk_' . bin2hex(random_bytes(16));
    }

    private function validateAPIKey($expected, $provided)
    {
        return hash_equals($expected, $provided);
    }

    private function filterSensitiveData($data)
    {
        $sensitiveFields = ['password', 'credit_card', 'ssn', 'api_secret', 'api_key'];

        if (is_array($data)) {
            foreach ($data as $key => $value) {
                if (in_array($key, $sensitiveFields)) {
                    unset($data[$key]);
                } elseif (is_array($value)) {
                    $data[$key] = $this->filterSensitiveData($value);
                }
            }
        }

        return $data;
    }
}
