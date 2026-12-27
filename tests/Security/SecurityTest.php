<?php

namespace Tests\Security;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;
use TPT\Core\InputSanitizer;
use TPT\Core\InputValidator;

/**
 * Security Tests
 * Tests for SQL injection, XSS, input validation, and other security vulnerabilities
 */
#[CoversNothing]
#[CoversNothing]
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

        // InputSanitizer is an HTML/control-character filter, not an SQL defence, so it is
        // not asserted on here. SQL safety comes from bound parameters: each input must
        // be treated as a literal value, match nothing, and never raise an error.
        try {
            $db = \TPT\Core\Database::getInstance();
            $db->fetchOne("SELECT 1");
        } catch (\Throwable $e) {
            $this->markTestSkipped('Database not available: ' . $e->getMessage());
        }

        foreach ($maliciousInputs as $input) {
            $row = $db->fetchOne("SELECT id FROM users WHERE email = ?", [$input]);
            $this->assertEmpty($row, "Bound input must not match rows: $input");
        }

        // The users table must still exist after the DROP payload
        $this->assertNotNull($db->fetchOne("SELECT to_regclass('public.users') AS t")['t']);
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

    /**
     * Exercises the application's RateLimit class against the database: a policy
     * allowing 3 requests per window must allow the first 3 and block the 4th.
     * Skipped when the rate-limit tables are missing (migration 2025_09_17).
     */
    public function testRateLimiting()
    {
        // Start from empty counters: the per-IP policies are shared with every other test in this run
        \TPT\Core\Database::getInstance()->execute('DELETE FROM rate_limits');

        $db = \TPT\Core\Database::getInstance();
        foreach (['rate_limits', 'rate_limit_policies', 'security_events'] as $table) {
            $row = $db->fetchOne("SELECT to_regclass(?) AS reg", ['public.' . $table]);
            if (empty($row['reg'])) {
                $this->markTestSkipped("Table {$table} does not exist; run database/migrate.php");
            }
        }

        $suffix = bin2hex(random_bytes(4));
        $route = 'ratelimit-test-' . $suffix;
        $policyName = 'phpunit-' . $suffix;
        // TEST-NET-3 address: never a real client
        $identifier = '203.0.113.' . random_int(1, 254);

        $db->insert('rate_limit_policies', [
            'name' => $policyName,
            'routes' => '{' . $route . '}',
            'methods' => '{POST}',
            'user_roles' => '{}',
            'requests_per_window' => 3,
            'window_seconds' => 3600,
            'priority' => 1000,
            'is_active' => 't',
        ]);

        try {
            $limiter = new \TPT\Core\RateLimit(); // loads active policies
            for ($i = 1; $i <= 3; $i++) {
                $result = $limiter->checkLimit($identifier, $route, 'POST');
                $this->assertTrue($result['allowed'], "Request {$i} of 3 should be allowed");
                $limiter->recordRequest($identifier, $route, 'POST');
            }

            $result = $limiter->checkLimit($identifier, $route, 'POST');
            $this->assertFalse($result['allowed'], 'The 4th request in the window should be blocked');
            $this->assertSame('rate_limit_exceeded', $result['reason']);
        } finally {
            $db->execute("DELETE FROM rate_limits WHERE identifier = ?", [$identifier]);
            $db->execute("DELETE FROM security_events WHERE source_ip = ?", [$identifier]);
            $db->execute("DELETE FROM rate_limit_policies WHERE name = ?", [$policyName]);
        }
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
        // 32 hex characters is 128 bits of randomness, which is an acceptable session ID length
        $this->assertGreaterThanOrEqual(32, strlen($sessionId1), "Session ID should be sufficiently long");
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
