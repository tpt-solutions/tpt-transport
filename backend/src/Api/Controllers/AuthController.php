<?php
namespace TPT\Api\Controllers;

use TPT\Core\Request;
use TPT\Core\Response;
use TPT\Core\Auth;
use TPT\Core\AuthCookie;
use TPT\Core\Database;
use TPT\Models\User;
use TPT\Core\DeviceFingerprinting;
use TPT\Core\Auth\AuthManager;

/**
 * Authentication Controller
 * Handles user authentication, registration, and token management
 */
class AuthController
{
    private $auth;
    private $database;

    public function __construct($database, $auth)
    {
        $this->database = $database;
        $this->auth = $auth;
    }

    /**
     * User login
     */
    public function login(Request $request)
    {
        // Validate input
        // The identifier is an email address or a phone number (matched through phone_lookup_hash)
        $validation = $request->validate([
            'email' => 'required',
            'password' => 'required|min:6'
        ]);

        if (!$validation) {
            return Response::validationError($request->errors());
        }

        $identifier = (string) $request->input('email');
        $validIdentifier = str_contains($identifier, '@')
            ? (bool) filter_var($identifier, FILTER_VALIDATE_EMAIL)
            : \TPT\Core\PhoneLookup::normalise($identifier) !== null;
        if (!$validIdentifier) {
            return Response::validationError(['email' => ['Enter a valid email address or phone number']]);
        }

        $email = $identifier;
        $password = $request->input('password');

        // Full login flow: account lockout, failed-attempt logging, MFA and refresh tokens
        $manager = new AuthManager();
        $result = $manager->login(['email' => $email, 'password' => $password], [
            'ip_address' => $request->getClientIp(),
            'user_agent' => $request->getHeader('User-Agent'),
        ]);

        if (!$result['success']) {
            if (str_contains($result['error'] ?? '', 'locked')) {
                return Response::error('Account is temporarily locked. Try again later.', 423);
            }
            if (($result['error'] ?? '') === 'Invalid credentials') {
                return Response::unauthorized('Invalid email or password');
            }
            return Response::error($result['error'] ?? 'Login failed', 403);
        }

        if (!empty($result['requires_mfa'])) {
            return Response::success([
                'requires_mfa' => true,
                'user_id' => $result['user_id'],
                'mfa_methods' => $result['mfa_methods'],
            ], 'MFA verification required');
        }

        $user = $result['user'];
        $tokens = $result['tokens'];
        // AuthManager returns ['token' => string, 'expires_at' => ..., 'token_type' => ...] per token
        $token = $tokens['access_token']['token'];
        $userId = $user['id'];

        // Device fingerprinting check
        $deviceFingerprinting = new DeviceFingerprinting($this->database);
        $deviceInfo = $request->input('device_info', []);
        $ipAddress = $request->getClientIp();

        // Generate device fingerprint
        $fingerprint = $deviceFingerprinting->generateFingerprint(array_merge($deviceInfo, [
            'ipAddress' => $ipAddress,
            'userAgent' => $request->getHeader('User-Agent')
        ]));

        // Register or validate device
        $deviceId = $deviceFingerprinting->registerDevice($userId, $fingerprint, $deviceInfo, $ipAddress);

        if (!$deviceId) {
            // Device registration failed (limit exceeded or blocked)
            return Response::error('Device access denied. Please contact support.', 403);
        }

        // Validate device access
        $deviceValidation = $deviceFingerprinting->validateDeviceAccess($userId, $fingerprint, $ipAddress);

        if (!$deviceValidation['isValid']) {
            // Log suspicious activity
            $this->logDeviceSuspiciousActivity($userId, $deviceValidation, $deviceInfo);

            if ($deviceValidation['riskLevel'] === 'high') {
                return Response::error('Suspicious device activity detected. Additional verification required.', 403);
            }
        }

        // Update last login
        $userModel = new User();
        $userModel->updateLastLogin($userId);

        AuthCookie::setAccess($token, JWT_EXPIRY);
        AuthCookie::setRefresh($tokens['refresh_token']['token'], AuthCookie::REFRESH_TTL);

        return Response::success(array_merge([
            'user' => $user,
            'expires_in' => JWT_EXPIRY,
            'device_validation' => $deviceValidation
        ], $this->bodyTokens($request, [
            'token' => $token,
            'refresh_token' => $tokens['refresh_token']['token'],
        ])), 'Login successful');
    }

    /**
     * Tokens in the JSON body are for scripts and other non-browser clients. Browser clients send
     * X-Requested-With and receive the HttpOnly cookies only, so page scripts never hold a token.
     */
    private function bodyTokens(Request $request, array $tokens)
    {
        return $request->getHeader('X-Requested-With') ? [] : $tokens;
    }

    /**
     * User registration
     */
    public function register(Request $request)
    {
        // Validate input
        $validation = $request->validate([
            'email' => 'required|email',
            'password' => 'required|min:8',
            'first_name' => 'required|min:2|max:50|namechars',
            'last_name' => 'required|min:2|max:50|namechars',
            'phone' => 'required|min:10|max:20'
        ]);

        if (!$validation) {
            return Response::validationError($request->errors());
        }

        try {
            // Create user
            $userData = [
                'email' => $request->input('email'),
                'password' => $request->input('password'),
                'first_name' => $request->input('first_name'),
                'last_name' => $request->input('last_name'),
                'phone' => $request->input('phone'),
                'date_of_birth' => $request->input('date_of_birth'),
                'profile_image_url' => $request->input('profile_image_url')
            ];

            $user = User::createUser($userData);

            // Assign default passenger role
            $passengerRole = $this->database->fetchOne("SELECT id FROM roles WHERE name = 'passenger'");
            if ($passengerRole) {
                $this->database->insert('user_roles', [
                    'user_id' => $user->id,
                    'role_id' => $passengerRole['id']
                ]);
            }

            // Create initial balance
            $this->database->insert('balances', [
                'user_id' => $user->id,
                'currency' => 'USD',
                'amount' => 0.00,
                'available_amount' => 0.00
            ]);

            // Generate token
            // Same token type as login, so the auth middleware accepts it
            $tokens = (new AuthManager())->issueTokens($user->id, [
                'ip_address' => $request->getClientIp(),
                'user_agent' => $request->getHeader('User-Agent'),
            ]);

            AuthCookie::setAccess($tokens['access_token']['token'], JWT_EXPIRY);
            AuthCookie::setRefresh($tokens['refresh_token']['token'], AuthCookie::REFRESH_TTL);

            return Response::created(array_merge([
                'user' => $user->toArray(),
                'expires_in' => JWT_EXPIRY
            ], $this->bodyTokens($request, [
                'token' => $tokens['access_token']['token'],
                'refresh_token' => $tokens['refresh_token']['token'],
            ])), 'User registered successfully');

        } catch (\Exception $e) {
            // A taken email is a conflict with existing state, not a malformed request
            if ($e->getMessage() === 'Email already exists') {
                return Response::error('An account with this email already exists', 409);
            }
            return Response::error('Registration failed: ' . $e->getMessage(), 400);
        }
    }

    /**
     * Get current user profile
     */
    public function profile(Request $request)
    {
        if (!isset($request->user)) {
            return Response::unauthorized('Authentication required');
        }

        $user = $request->user;

        // Get additional user data
        $userModel = new User();
        $user['groups'] = $userModel->getGroups($user['id']);
        $user['balance'] = $userModel->getBalance($user['id']);
        $user['roles'] = $userModel->getRoles($user['id']);
        $user['permissions'] = $userModel->getPermissions($user['id']);

        return Response::success(['user' => $user], 'Profile retrieved successfully');
    }

    /**
     * Update user profile
     */
    public function updateProfile(Request $request)
    {
        if (!isset($request->user)) {
            return Response::unauthorized('Authentication required');
        }

        $userId = $request->user['id'];

        // Validate input
        $validation = $request->validate([
            'first_name' => 'min:2|max:50|namechars',
            'last_name' => 'min:2|max:50|namechars',
            'phone' => 'min:10|max:20',
            'profile_image_url' => 'max:500'
        ]);

        if (!$validation) {
            return Response::validationError($request->errors());
        }

        // Update user
        $updateData = array_filter([
            'first_name' => $request->input('first_name'),
            'last_name' => $request->input('last_name'),
            'phone' => $request->input('phone'),
            'profile_image_url' => $request->input('profile_image_url')
        ]);

        if (empty($updateData)) {
            return Response::error('No valid fields to update', 400);
        }

        $userModel = new User();
        $updatedUser = $userModel->update($userId, $updateData);

        if (!$updatedUser) {
            return Response::error('Failed to update profile', 500);
        }

        return Response::success([
            'user' => $updatedUser->toArray()
        ], 'Profile updated successfully');
    }

    /**
     * Change password
     */
    public function changePassword(Request $request)
    {
        if (!isset($request->user)) {
            return Response::unauthorized('Authentication required');
        }

        // Validate input
        $validation = $request->validate([
            'current_password' => 'required',
            'new_password' => 'required|min:8',
            'confirm_password' => 'required'
        ]);

        if (!$validation) {
            return Response::validationError($request->errors());
        }

        $userId = $request->user['id'];
        $currentPassword = $request->input('current_password');
        $newPassword = $request->input('new_password');
        $confirmPassword = $request->input('confirm_password');

        // Verify new password confirmation
        if ($newPassword !== $confirmPassword) {
            return Response::error('New passwords do not match', 400);
        }

        // Get user and verify current password
        $user = $this->database->fetchOne("SELECT password_hash FROM users WHERE id = ?", [$userId]);

        if (!$user || !password_verify($currentPassword, $user['password_hash'])) {
            return Response::error('Current password is incorrect', 400);
        }

        // Update password
        $newHash = password_hash($newPassword, PASSWORD_BCRYPT, ['cost' => BCRYPT_COST]);
        $updated = $this->database->update('users', ['password_hash' => $newHash], 'id = ?', [$userId]);

        if (!$updated) {
            return Response::error('Failed to update password', 500);
        }

        return Response::success([], 'Password changed successfully');
    }

    /**
     * Refresh authentication token
     */
    public function refresh(Request $request)
    {
        // The refresh token is the credential here. An expired access token is not accepted.
        // Body first (driver and admin clients), then the HttpOnly cookie (browsers)
        $refreshToken = $request->input('refresh_token') ?: $request->getCookie(AuthCookie::REFRESH);
        if (empty($refreshToken) || !is_string($refreshToken)) {
            return Response::validationError(['refresh_token' => ['The refresh_token field is required']]);
        }

        $manager = new AuthManager();
        $result = $manager->refreshToken($refreshToken, [
            'ip_address' => $request->getClientIp(),
            'user_agent' => $request->getHeader('User-Agent'),
        ]);

        if (empty($result['success'])) {
            return Response::unauthorized('Invalid or expired refresh token');
        }

        AuthCookie::setAccess($result['access_token']['token'], JWT_EXPIRY);
        if (!empty($result['refresh_token']['token'])) {
            AuthCookie::setRefresh($result['refresh_token']['token'], AuthCookie::REFRESH_TTL);
        }

        return Response::success(array_merge([
            'expires_in' => JWT_EXPIRY,
        ], $this->bodyTokens($request, [
            'token' => $result['access_token']['token'],
            // Only present when the refresh token was rotated (see JWTHandler::shouldRotateRefreshToken)
            'refresh_token' => $result['refresh_token']['token'] ?? null,
        ])), 'Token refreshed successfully');
    }

    /**
     * Logout (client-side token removal)
     */
    public function logout()
    {
        // Clears the browser cookies. Tokens are not yet blacklisted server-side, so a copied
        // token stays valid until it expires.
        AuthCookie::clear();
        return Response::success([], 'Logged out successfully');
    }

    /**
     * Verify email
     */
    public function verifyEmail(Request $request)
    {
        // Validate input
        $validation = $request->validate([
            'token' => 'required'
        ]);

        if (!$validation) {
            return Response::validationError($request->errors());
        }

        // In a real implementation, you'd validate the email verification token
        // For now, we'll just mark the email as verified
        $token = $request->input('token');

        // Decode and validate token (simplified)
        $payload = $this->auth->validateToken($token);

        if (!$payload || !isset($payload['user_id'])) {
            return Response::error('Invalid verification token', 400);
        }

        $userId = $payload['user_id'];

        $updated = $this->database->update('users', ['email_verified' => true], 'id = ?', [$userId]);

        if (!$updated) {
            return Response::error('Failed to verify email', 500);
        }

        return Response::success([], 'Email verified successfully');
    }

    /**
     * Request password reset
     */
    public function requestPasswordReset(Request $request)
    {
        // Validate input
        $validation = $request->validate([
            'email' => 'required|email'
        ]);

        if (!$validation) {
            return Response::validationError($request->errors());
        }

        $email = $request->input('email');

        // The token is only ever sent by email. The response is identical whether or not
        // the account exists, so it cannot be used to enumerate accounts.
        (new AuthManager())->requestPasswordReset($email, [
            'ip_address' => $request->getClientIp(),
            'user_agent' => $request->getHeader('User-Agent'),
        ]);

        return Response::success([], 'If the email exists, a reset link has been sent');
    }

    /**
     * Reset password
     */
    public function resetPassword(Request $request)
    {
        // Validate input
        $validation = $request->validate([
            'token' => 'required',
            'password' => 'required|min:8',
            'confirm_password' => 'required'
        ]);

        if (!$validation) {
            return Response::validationError($request->errors());
        }

        $token = $request->input('token');
        $password = $request->input('password');
        $confirmPassword = $request->input('confirm_password');

        if ($password !== $confirmPassword) {
            return Response::error('Passwords do not match', 400);
        }

        // Single-use, hashed, time-limited token. AuthManager checks all three and revokes sessions.
        $result = (new AuthManager())->resetPassword($token, $password, [
            'ip_address' => $request->getClientIp(),
            'user_agent' => $request->getHeader('User-Agent'),
        ]);

        if (!empty($result['errors'])) {
            return Response::validationError(['password' => $result['errors']]);
        }

        if (empty($result['success'])) {
            return Response::error($result['error'] ?? 'Invalid or expired reset token', 400);
        }

        return Response::success([], 'Password reset successfully');
    }

    /**
     * Log suspicious device activity
     */
    private function logDeviceSuspiciousActivity($userId, $deviceValidation, $deviceInfo)
    {
        try {
            $this->database->insert('suspicious_activity', [
                'user_id' => $userId,
                'activity_type' => 'device_fingerprint_mismatch',
                'details' => json_encode([
                    'device_validation' => $deviceValidation,
                    'device_info' => $deviceInfo,
                    'ip_address' => $this->database->getLastQuery()['ip'] ?? null
                ]),
                'severity' => $deviceValidation['riskLevel'] === 'high' ? 'high' : 'medium',
                'detected_at' => time()
            ]);
        } catch (\Exception $e) {
            // Log error but don't fail the request
            error_log('Failed to log device suspicious activity: ' . $e->getMessage());
        }
    }
}
?>
