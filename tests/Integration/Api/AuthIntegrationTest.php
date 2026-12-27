<?php

namespace Tests\Integration\Api;

use PHPUnit\Framework\Attributes\CoversNothing;

use PHPUnit\Framework\TestCase;
use Tests\Integration\TestHelper;

/**
 * Integration tests for Authentication API endpoints
 */
#[CoversNothing]
class AuthIntegrationTest extends TestCase
{
    private $testHelper;
    private $baseUrl;

    protected function setUp(): void
    {
        $this->testHelper = new TestHelper();
        $this->baseUrl = getenv('API_BASE_URL') ?: 'http://localhost:8000/api';
        // Registration and login count against per-IP credential limits that persist between runs.
        // Start each test from a clean counter, so the result does not depend on the previous run.
        $this->testHelper->resetRateLimits();
    }

    /**
     * Test user registration endpoint
     */
    public function testUserRegistration()
    {
        $userData = [
            'first_name' => 'John',
            'last_name' => 'Doe',
            'email' => 'john.doe.' . time() . '@example.com',
            'password' => 'SecurePass123!',
            'phone' => '+1234567890',
            'country' => 'US'
        ];

        $response = $this->testHelper->makeRequest('POST', '/auth/register', $userData);

        $this->assertEquals(201, $response['status']);
        $this->assertArrayHasKey('user', $response['data']);
        $this->assertArrayHasKey('token', $response['data']);
        $this->assertEquals($userData['email'], $response['data']['user']['email']);
        $this->assertArrayNotHasKey('password', $response['data']['user']);
    }

    /**
     * Test user login endpoint
     */
    public function testUserLogin()
    {
        // First register a user
        $userData = [
            'first_name' => 'Jane',
            'last_name' => 'Smith',
            'email' => 'jane.smith.' . time() . '@example.com',
            'password' => 'SecurePass123!',
            'phone' => '+1234567890',
            'country' => 'US'
        ];

        $this->testHelper->makeRequest('POST', '/auth/register', $userData);

        // Now test login
        $loginData = [
            'email' => $userData['email'],
            'password' => $userData['password']
        ];

        $response = $this->testHelper->makeRequest('POST', '/auth/login', $loginData);

        $this->assertEquals(200, $response['status']);
        $this->assertArrayHasKey('user', $response['data']);
        $this->assertArrayHasKey('token', $response['data']);
        $this->assertEquals($userData['email'], $response['data']['user']['email']);
    }

    /**
     * Test invalid login credentials
     */
    public function testInvalidLoginCredentials()
    {
        // Unique per run: lockouts persist in account_lockouts between runs, and a locked
        // identifier answers 423 before the credentials are checked
        $loginData = [
            'email' => 'nonexistent.' . uniqid() . '@example.com',
            'password' => 'wrongpassword'
        ];

        $response = $this->testHelper->makeRequest('POST', '/auth/login', $loginData);

        $this->assertEquals(401, $response['status']);
        $this->assertArrayHasKey('message', $response['data']);
        $this->assertEquals('Invalid email or password', $response['data']['message']);
    }

    /**
     * Test password reset request
     */
    public function testPasswordResetRequest()
    {
        $resetData = [
            'email' => 'test@example.com'
        ];

        $response = $this->testHelper->makeRequest('POST', '/auth/requestPasswordReset', $resetData);

        // Same answer whether or not the account exists; success responses carry no body
        $this->assertEquals(200, $response['status']);
    }

    /**
     * Test user logout
     */
    public function testUserLogout()
    {
        // First login to get a token
        $userData = [
            'first_name' => 'Logout',
            'last_name' => 'Test',
            'email' => 'logout.test.' . time() . '@example.com',
            'password' => 'SecurePass123!',
            'phone' => '+1234567890',
            'country' => 'US'
        ];

        $registerResponse = $this->testHelper->makeRequest('POST', '/auth/register', $userData);
        $token = $registerResponse['data']['token'];

        // Now test logout
        $response = $this->testHelper->makeRequest('POST', '/auth/logout', [], $token);

        $this->assertEquals(200, $response['status']);
    }

    /**
     * Test token refresh
     */
    public function testTokenRefresh()
    {
        // First login to get a token
        $userData = [
            'first_name' => 'Refresh',
            'last_name' => 'Test',
            'email' => 'refresh.test.' . time() . '@example.com',
            'password' => 'SecurePass123!',
            'phone' => '+1234567890',
            'country' => 'US'
        ];

        $registerResponse = $this->testHelper->makeRequest('POST', '/auth/register', $userData);
        $token = $registerResponse['data']['token'];

        // Test token refresh
        $refreshToken = $registerResponse['data']['refresh_token'];
        $response = $this->testHelper->makeRequest('POST', '/auth/refresh', ['refresh_token' => $refreshToken]);

        $this->assertEquals(200, $response['status']);
        $this->assertArrayHasKey('token', $response['data']);
        $this->assertNotEquals($token, $response['data']['token']); // Should be a new token
    }

    /**
     * Test registration validation
     */
    public function testRegistrationValidation()
    {
        $invalidData = [
            'first_name' => '',
            'last_name' => 'Doe',
            'email' => 'invalid-email',
            'password' => '123', // Too short
            'phone' => 'invalid-phone',
            'country' => 'US'
        ];

        $response = $this->testHelper->makeRequest('POST', '/auth/register', $invalidData);

        $this->assertEquals(422, $response['status']);
        $this->assertArrayHasKey('errors', $response['data']);
        $this->assertArrayHasKey('first_name', $response['data']['errors']);
        $this->assertArrayHasKey('email', $response['data']['errors']);
        $this->assertArrayHasKey('password', $response['data']['errors']);
    }

    /**
     * Test duplicate email registration
     */
    public function testDuplicateEmailRegistration()
    {
        $userData = [
            'first_name' => 'Duplicate',
            'last_name' => 'Test',
            'email' => 'duplicate.test.' . time() . '@example.com',
            'password' => 'SecurePass123!',
            'phone' => '+1234567890',
            'country' => 'US'
        ];

        // Register first time
        $this->testHelper->makeRequest('POST', '/auth/register', $userData);

        // Try to register again with same email
        $response = $this->testHelper->makeRequest('POST', '/auth/register', $userData);

        $this->assertEquals(409, $response['status']);
        $this->assertArrayHasKey('message', $response['data']);
        $this->assertStringContainsString('already exists', $response['data']['message']);
    }

    /**
     * Test MFA setup and verification
     */
    public function testMFASetup()
    {
        // First register and login
        $userData = [
            'first_name' => 'MFA',
            'last_name' => 'Test',
            'email' => 'mfa.test.' . time() . '@example.com',
            'password' => 'SecurePass123!',
            'phone' => '+1234567890',
            'country' => 'US'
        ];

        $registerResponse = $this->testHelper->makeRequest('POST', '/auth/register', $userData);
        $token = $registerResponse['data']['token'];

        $this->markTestSkipped('MFA setup is not routed: MFAManager exists but AuthController has no action for it (todo.md)');

        // Setup MFA
        $response = $this->testHelper->makeRequest('POST', '/auth/mfa/setup', [], $token);

        $this->assertEquals(200, $response['status']);
        $this->assertArrayHasKey('secret', $response['data']);
        $this->assertArrayHasKey('qr_code', $response['data']);
    }

    /**
     * Test rate limiting on auth endpoints
     */
    public function testRateLimiting()
    {
        $loginData = [
            'email' => 'test@example.com',
            'password' => 'wrongpassword'
        ];

        try {
            // Make multiple failed login attempts
            for ($i = 0; $i < 10; $i++) {
                $this->testHelper->makeRequest('POST', '/auth/login', $loginData);
            }

            // Next attempt should be rate limited
            $response = $this->testHelper->makeRequest('POST', '/auth/login', $loginData);

            $this->assertEquals(429, $response['status']);
            // Error responses carry the text in "message" (Response::error)
            $this->assertArrayHasKey('message', $response['data']);
            $this->assertStringContainsString('Too many requests', $response['data']['message']);
        } finally {
            // The credential limit is per IP. Clear it so the other auth tests in this run are not locked out.
            $this->testHelper->resetRateLimits();
        }
    }
}
