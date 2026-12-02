<?php
namespace TPT\Core\Auth;

use TPT\Core\Database;
use TPT\Core\Logger;
use TPT\Core\Encryption;

/**
 * Authentication Manager
 * Central authentication system handling multiple auth methods
 */
class AuthManager
{
    private $db;
    private $logger;
    private $jwtHandler;
    private $encryption;
    private $config;

    public function __construct()
    {
        $this->db = Database::getInstance();
        $this->logger = new Logger();
        $this->jwtHandler = new JWTHandler();
        $this->encryption = new Encryption();

        $this->config = [
            'password_min_length' => 8,
            'password_require_uppercase' => true,
            'password_require_lowercase' => true,
            'password_require_numbers' => true,
            'password_require_symbols' => false,
            'max_login_attempts' => 5,
            'lockout_duration_minutes' => 15,
            'session_timeout_minutes' => 480, // 8 hours
            'remember_me_days' => 30,
            'mfa_required' => false,
            // Off by default: no mail is sent yet, so enabling it would lock new accounts out.
            // Set EMAIL_VERIFICATION_REQUIRED=true once verification emails are delivered.
            'email_verification_required' => filter_var(getenv('EMAIL_VERIFICATION_REQUIRED') ?: 'false', FILTER_VALIDATE_BOOLEAN)
        ];
    }

    /**
     * User registration
     */
    public function register($userData, $context = [])
    {
        try {
            // Validate registration data
            $validation = $this->validateRegistrationData($userData);
            if (!$validation['valid']) {
                return ['success' => false, 'errors' => $validation['errors']];
            }

            // Check if user already exists
            if ($this->userExists($userData['email'])) {
                return ['success' => false, 'error' => 'User already exists'];
            }

            // Hash password
            $passwordHash = password_hash($userData['password'], PASSWORD_ARGON2ID);

            // Create user
            $userId = $this->createUser($userData, $passwordHash);

            // Send email verification if required
            if ($this->config['email_verification_required']) {
                $this->sendEmailVerification($userId, $userData['email']);
            }

            // Log registration
            $this->logAuthEvent('registration', $userId, $context);

            return [
                'success' => true,
                'user_id' => $userId,
                'requires_email_verification' => $this->config['email_verification_required']
            ];

        } catch (\Exception $e) {
            $this->logger->error('Registration failed: ' . $e->getMessage());
            return ['success' => false, 'error' => 'Registration failed'];
        }
    }

    /**
     * User login
     */
    public function login($credentials, $context = [])
    {
        try {
            // Check for account lockout
            if ($this->isAccountLocked($credentials['email'] ?? $credentials['username'] ?? '')) {
                return ['success' => false, 'error' => 'Account is temporarily locked'];
            }

            // Find user
            $user = $this->findUserByCredentials($credentials);
            if (!$user) {
                $this->recordFailedLogin($credentials, $context);
                return ['success' => false, 'error' => 'Invalid credentials'];
            }

            // Verify password
            if (!password_verify($credentials['password'], $user['password_hash'])) {
                $this->recordFailedLogin($credentials, $context, $user['id']);
                return ['success' => false, 'error' => 'Invalid credentials'];
            }

            // Check if account is active
            if (!$user['is_active']) {
                return ['success' => false, 'error' => 'Account is not active'];
            }

            // Check email verification
            if ($this->config['email_verification_required'] && !$user['email_verified']) {
                return ['success' => false, 'error' => 'Email not verified'];
            }

            // Handle MFA if enabled
            if ($this->hasMFAEnabled($user['id'])) {
                return [
                    'success' => true,
                    'requires_mfa' => true,
                    'user_id' => $user['id'],
                    'mfa_methods' => $this->getUserMFAMethods($user['id'])
                ];
            }

            // Generate tokens
            $tokens = $this->generateUserTokens($user['id'], $context);

            // Update last login
            $this->updateLastLogin($user['id']);

            // Clear failed login attempts
            $this->clearFailedLoginAttempts($user['id']);

            // Log successful login
            $this->logAuthEvent('login', $user['id'], $context);

            return [
                'success' => true,
                'user' => $this->getUserProfile($user['id']),
                'tokens' => $tokens
            ];

        } catch (\Exception $e) {
            $this->logger->error('Login failed: ' . $e->getMessage());
            return ['success' => false, 'error' => 'Login failed'];
        }
    }

    /**
     * MFA verification
     */
    public function verifyMFA($userId, $mfaData, $context = [])
    {
        try {
            $mfaManager = new MFAManager();
            $verification = $mfaManager->verifyCode($userId, $mfaData);

            if (!$verification['success']) {
                $this->recordMFAAttempt($userId, false, $context);
                return ['success' => false, 'error' => $verification['error']];
            }

            // Generate tokens after successful MFA
            $tokens = $this->generateUserTokens($userId, $context);

            // Update last login
            $this->updateLastLogin($userId);

            // Log successful MFA
            $this->logAuthEvent('mfa_verified', $userId, $context);

            return [
                'success' => true,
                'user' => $this->getUserProfile($userId),
                'tokens' => $tokens
            ];

        } catch (\Exception $e) {
            $this->logger->error('MFA verification failed: ' . $e->getMessage());
            return ['success' => false, 'error' => 'MFA verification failed'];
        }
    }

    /**
     * Refresh access token
     */
    public function refreshToken($refreshToken, $context = [])
    {
        $result = $this->jwtHandler->refreshAccessToken($refreshToken, $context);

        if ($result['success']) {
            $this->logAuthEvent('token_refresh', null, $context);
        }

        return $result;
    }

    /**
     * Logout user
     */
    public function logout($userId, $context = [])
    {
        try {
            // Revoke all user tokens
            $this->jwtHandler->revokeAllUserTokens($userId, 'user_logout');

            // End user sessions
            $this->endUserSessions($userId);

            // Log logout
            $this->logAuthEvent('logout', $userId, $context);

            return ['success' => true];

        } catch (\Exception $e) {
            $this->logger->error('Logout failed: ' . $e->getMessage());
            return ['success' => false, 'error' => 'Logout failed'];
        }
    }

    /**
     * Change password
     */
    public function changePassword($userId, $currentPassword, $newPassword, $context = [])
    {
        try {
            // Verify current password
            $user = $this->getUserById($userId);
            if (!$user || !password_verify($currentPassword, $user['password_hash'])) {
                return ['success' => false, 'error' => 'Current password is incorrect'];
            }

            // Validate new password
            $passwordValidation = $this->validatePassword($newPassword);
            if (!$passwordValidation['valid']) {
                return ['success' => false, 'errors' => $passwordValidation['errors']];
            }

            // Hash new password
            $newPasswordHash = password_hash($newPassword, PASSWORD_ARGON2ID);

            // Update password
            $this->updateUserPassword($userId, $newPasswordHash);

            // Revoke all existing tokens for security
            $this->jwtHandler->revokeAllUserTokens($userId, 'password_changed');

            // Log password change
            $this->logAuthEvent('password_changed', $userId, $context);

            return ['success' => true];

        } catch (\Exception $e) {
            $this->logger->error('Password change failed: ' . $e->getMessage());
            return ['success' => false, 'error' => 'Password change failed'];
        }
    }

    /**
     * Request password reset
     */
    public function requestPasswordReset($email, $context = [])
    {
        try {
            $user = $this->findUserByEmail($email);
            if (!$user) {
                // Don't reveal if email exists for security
                return ['success' => true, 'message' => 'If the email exists, a reset link has been sent'];
            }

            // Generate reset token
            $resetToken = $this->generatePasswordResetToken($user['id']);

            // Send reset email
            $this->sendPasswordResetEmail($user['email'], $resetToken);

            // Log password reset request
            $this->logAuthEvent('password_reset_requested', $user['id'], $context);

            return ['success' => true, 'message' => 'Password reset link sent'];

        } catch (\Exception $e) {
            $this->logger->error('Password reset request failed: ' . $e->getMessage());
            return ['success' => false, 'error' => 'Password reset request failed'];
        }
    }

    /**
     * Reset password with token
     */
    public function resetPassword($token, $newPassword, $context = [])
    {
        try {
            // Validate reset token
            $tokenData = $this->validatePasswordResetToken($token);
            if (!$tokenData['valid']) {
                return ['success' => false, 'error' => 'Invalid or expired reset token'];
            }

            // Validate new password
            $passwordValidation = $this->validatePassword($newPassword);
            if (!$passwordValidation['valid']) {
                return ['success' => false, 'errors' => $passwordValidation['errors']];
            }

            // Hash new password
            $newPasswordHash = password_hash($newPassword, PASSWORD_ARGON2ID);

            // Update password
            $this->updateUserPassword($tokenData['user_id'], $newPasswordHash);

            // Mark token as used
            $this->markPasswordResetTokenUsed($token);

            // Revoke all existing tokens
            $this->jwtHandler->revokeAllUserTokens($tokenData['user_id'], 'password_reset');

            // Log password reset
            $this->logAuthEvent('password_reset', $tokenData['user_id'], $context);

            return ['success' => true];

        } catch (\Exception $e) {
            $this->logger->error('Password reset failed: ' . $e->getMessage());
            return ['success' => false, 'error' => 'Password reset failed'];
        }
    }

    /**
     * Verify email address
     */
    public function verifyEmail($token, $context = [])
    {
        try {
            $tokenData = $this->validateEmailVerificationToken($token);
            if (!$tokenData['valid']) {
                return ['success' => false, 'error' => 'Invalid or expired verification token'];
            }

            // Mark email as verified
            $this->markEmailVerified($tokenData['user_id']);

            // Mark token as used
            $this->markEmailVerificationTokenUsed($token);

            // Log email verification
            $this->logAuthEvent('email_verified', $tokenData['user_id'], $context);

            return ['success' => true];

        } catch (\Exception $e) {
            $this->logger->error('Email verification failed: ' . $e->getMessage());
            return ['success' => false, 'error' => 'Email verification failed'];
        }
    }

    /**
     * Validate JWT token and get user
     */
    public function validateToken($token, $type = 'access')
    {
        $validation = $this->jwtHandler->validateToken($token, $type);

        if (!$validation['valid']) {
            return $validation;
        }

        $payload = $validation['payload'];
        $userId = $payload['sub'];

        // Get user data
        $user = $this->getUserById($userId);
        if (!$user || !$user['is_active']) {
            return ['valid' => false, 'error' => 'User not found or inactive'];
        }

        return [
            'valid' => true,
            'user' => $user,
            'payload' => $payload
        ];
    }

    /**
     * Generate tokens for user
     */
    /**
     * Issue an access and refresh token for a user. Tokens from this method are the ones
     * AuthMiddleware accepts; do not sign tokens with Core\Auth::generateToken().
     */
    public function issueTokens($userId, $context = [])
    {
        return $this->generateUserTokens($userId, $context);
    }

    private function generateUserTokens($userId, $context = [])
    {
        // Get user scopes/permissions
        $scopes = $this->getUserScopes($userId);

        // Generate access token
        $accessToken = $this->jwtHandler->generateAccessToken($userId, $scopes);

        // Generate refresh token
        $deviceFingerprint = $this->generateDeviceFingerprint($context);
        $refreshToken = $this->jwtHandler->generateRefreshToken($userId, $deviceFingerprint, $context);

        return [
            'access_token' => $accessToken,
            'refresh_token' => $refreshToken
        ];
    }

    /**
     * Get user scopes/permissions
     */
    private function getUserScopes($userId)
    {
        try {
            $result = $this->db->fetchAll("
                SELECT DISTINCT p.name
                FROM permissions p
                JOIN role_permissions rp ON p.id = rp.permission_id
                JOIN user_roles ur ON rp.role_id = ur.role_id
                WHERE ur.user_id = ?
                UNION
                SELECT DISTINCT p.name
                FROM permissions p
                JOIN role_permissions rp ON p.id = rp.permission_id
                JOIN user_roles ur ON rp.role_id = ur.role_id
                JOIN group_members gm ON ur.user_id = gm.user_id
                JOIN groups g ON gm.group_id = g.id
                WHERE gm.user_id = ? AND g.is_active = true
            ", [$userId, $userId]);

            return array_column($result, 'name');
        } catch (\Exception $e) {
            return [];
        }
    }

    /**
     * Generate device fingerprint
     */
    private function generateDeviceFingerprint($context)
    {
        $components = [
            $context['user_agent'] ?? '',
            $context['ip_address'] ?? '',
            $context['accept_language'] ?? '',
            $context['platform'] ?? ''
        ];

        return hash('sha256', implode('|', $components));
    }

    /**
     * Validate registration data
     */
    private function validateRegistrationData($data)
    {
        $errors = [];

        // Email validation
        if (empty($data['email']) || !filter_var($data['email'], FILTER_VALIDATE_EMAIL)) {
            $errors[] = 'Valid email is required';
        }

        // Password validation
        $passwordValidation = $this->validatePassword($data['password'] ?? '');
        if (!$passwordValidation['valid']) {
            $errors = array_merge($errors, $passwordValidation['errors']);
        }

        // Name validation
        if (empty($data['first_name']) || strlen($data['first_name']) < 2) {
            $errors[] = 'First name is required and must be at least 2 characters';
        }

        if (empty($data['last_name']) || strlen($data['last_name']) < 2) {
            $errors[] = 'Last name is required and must be at least 2 characters';
        }

        return [
            'valid' => empty($errors),
            'errors' => $errors
        ];
    }

    /**
     * Validate password strength
     */
    private function validatePassword($password)
    {
        $errors = [];

        if (strlen($password) < $this->config['password_min_length']) {
            $errors[] = "Password must be at least {$this->config['password_min_length']} characters long";
        }

        if ($this->config['password_require_uppercase'] && !preg_match('/[A-Z]/', $password)) {
            $errors[] = 'Password must contain at least one uppercase letter';
        }

        if ($this->config['password_require_lowercase'] && !preg_match('/[a-z]/', $password)) {
            $errors[] = 'Password must contain at least one lowercase letter';
        }

        if ($this->config['password_require_numbers'] && !preg_match('/[0-9]/', $password)) {
            $errors[] = 'Password must contain at least one number';
        }

        if ($this->config['password_require_symbols'] && !preg_match('/[^A-Za-z0-9]/', $password)) {
            $errors[] = 'Password must contain at least one special character';
        }

        return [
            'valid' => empty($errors),
            'errors' => $errors
        ];
    }

    /**
     * Check if user exists
     */
    private function userExists($email)
    {
        $result = $this->db->fetchOne("SELECT COUNT(*) as count FROM users WHERE email = ?", [$email]);
        return ($result['count'] ?? 0) > 0;
    }

    /**
     * Create new user
     */
    private function createUser($userData, $passwordHash)
    {
        // Through the User model, so phone and date_of_birth are encrypted and the lookup hash is set.
        // Writing the row here directly stored the phone in plain text.
        $user = (new \TPT\Models\User())->create([
            'email' => $userData['email'],
            'password_hash' => $passwordHash,
            'first_name' => $userData['first_name'],
            'last_name' => $userData['last_name'],
            'phone' => $userData['phone'] ?? null,
            'date_of_birth' => $userData['date_of_birth'] ?? null,
            'is_active' => !$this->config['email_verification_required'],
            'email_verified' => false
        ]);

        return $user->toArray()['id'] ?? null;
    }

    /**
     * Phone lookup hash for an identifier that may be a phone number. Emails are not hashed:
     * their digits could otherwise match a phone number. Returns '' (matches nothing) when the
     * identifier is not a usable phone.
     */
    private function phoneHashFor($identifier)
    {
        if (!is_string($identifier) || str_contains($identifier, '@')) {
            return '';
        }
        return \TPT\Core\PhoneLookup::hash($identifier) ?? '';
    }

    /**
     * Find user by credentials
     */
    private function findUserByCredentials($credentials)
    {
        $identifier = $credentials['email'] ?? $credentials['username'] ?? '';

        return $this->db->fetchOne("
            SELECT id, email, password_hash, is_active, email_verified
            FROM users
            WHERE email = ? OR phone_lookup_hash = ?
        ", [$identifier, $this->phoneHashFor($identifier)]);
    }

    /**
     * Get user by ID
     */
    private function getUserById($userId)
    {
        $row = $this->db->fetchOne("SELECT * FROM users WHERE id = ?", [$userId]);
        if (!$row) {
            return $row;
        }
        // phone and date_of_birth are stored encrypted; the request user and profile must see plain values
        return $this->encryption->decryptFields($row, ['phone', 'date_of_birth']);
    }

    /**
     * Get user profile
     */
    private function getUserProfile($userId)
    {
        $user = $this->getUserById($userId);

        if (!$user) {
            return null;
        }

        // Remove sensitive data
        unset($user['password_hash']);

        return $user;
    }

    /**
     * Check if account is locked
     */
    private function isAccountLocked($identifier)
    {
        $result = $this->db->fetchOne("
            SELECT locked_until
            FROM account_lockouts
            WHERE (user_id IS NOT NULL AND user_id = (
                SELECT id FROM users WHERE email = ? OR phone_lookup_hash = ?
            )) OR identifier = ?
            ORDER BY created_at DESC
            LIMIT 1
        ", [$identifier, $this->phoneHashFor($identifier), $identifier]);

        if (!$result) {
            return false;
        }

        return strtotime($result['locked_until']) > time();
    }

    /**
     * Record failed login attempt
     */
    private function recordFailedLogin($credentials, $context, $userId = null)
    {
        $identifier = $credentials['email'] ?? $credentials['username'] ?? '';

        // Record login attempt
        $this->db->insert('login_attempts', [
            'identifier' => $identifier,
            'ip_address' => $context['ip_address'] ?? null,
            'user_agent' => $context['user_agent'] ?? null,
            'success' => false,
            'failure_reason' => 'invalid_credentials',
            'device_fingerprint' => $this->generateDeviceFingerprint($context)
        ]);

        // Check if we should lock the account
        $this->checkForAccountLockout($identifier, $userId);
    }

    /**
     * Check for account lockout
     */
    private function checkForAccountLockout($identifier, $userId = null)
    {
        // Count recent failed attempts
        $since = date('c', strtotime('-15 minutes'));
        $result = $this->db->fetchOne("
            SELECT COUNT(*) as count
            FROM login_attempts
            WHERE identifier = ? AND success = false AND attempted_at > ?
        ", [$identifier, $since]);

        if (($result['count'] ?? 0) >= $this->config['max_login_attempts']) {
            $this->lockAccount($identifier, $userId);
        }
    }

    /**
     * Lock account
     */
    private function lockAccount($identifier, $userId = null)
    {
        $lockedUntil = date('c', strtotime("+{$this->config['lockout_duration_minutes']} minutes"));

        $this->db->insert('account_lockouts', [
            'user_id' => $userId,
            'identifier' => $identifier,
            'lockout_reason' => 'too_many_failed_attempts',
            'failed_attempts' => $this->config['max_login_attempts'],
            'lockout_duration_minutes' => $this->config['lockout_duration_minutes'],
            'locked_until' => $lockedUntil
        ]);
    }

    /**
     * Clear failed login attempts
     */
    private function clearFailedLoginAttempts($userId)
    {
        // This would typically be done with a cleanup job
        // For now, we'll just log successful login
    }

    /**
     * Update last login
     */
    private function updateLastLogin($userId)
    {
        $this->db->update('users', ['last_login_at' => 'NOW()'], ['id' => $userId]);
    }

    /**
     * Check if user has MFA enabled
     */
    private function hasMFAEnabled($userId)
    {
        $result = $this->db->fetchOne("
            SELECT COUNT(*) as count
            FROM mfa_tokens
            WHERE user_id = ? AND is_active = true AND verified = true
        ", [$userId]);

        return ($result['count'] ?? 0) > 0;
    }

    /**
     * Get user MFA methods
     */
    private function getUserMFAMethods($userId)
    {
        return $this->db->fetchAll("
            SELECT mfa_type, verified
            FROM mfa_tokens
            WHERE user_id = ? AND is_active = true
        ", [$userId]);
    }

    /**
     * Record MFA attempt
     */
    private function recordMFAAttempt($userId, $success, $context)
    {
        $this->db->insert('mfa_attempts', [
            'user_id' => $userId,
            'mfa_type' => 'unknown', // Would be passed in real implementation
            'success' => $success,
            'ip_address' => $context['ip_address'] ?? null,
            'user_agent' => $context['user_agent'] ?? null
        ]);
    }

    /**
     * End user sessions
     */
    private function endUserSessions($userId)
    {
        $this->db->update(
            'user_sessions',
            ['is_active' => false, 'terminated_at' => 'NOW()', 'termination_reason' => 'user_logout'],
            ['user_id' => $userId, 'is_active' => true]
        );
    }

    /**
     * Generate password reset token
     */
    private function generatePasswordResetToken($userId)
    {
        $token = bin2hex(random_bytes(32));
        $tokenHash = hash('sha256', $token);
        $expiresAt = date('c', strtotime('+1 hour'));

        $this->db->insert('password_reset_tokens', [
            'user_id' => $userId,
            'token_hash' => $tokenHash,
            'expires_at' => $expiresAt
        ]);

        return $token;
    }

    /**
     * Validate password reset token
     */
    private function validatePasswordResetToken($token)
    {
        $tokenHash = hash('sha256', $token);

        $result = $this->db->fetchOne("
            SELECT user_id, expires_at, used
            FROM password_reset_tokens
            WHERE token_hash = ?
        ", [$tokenHash]);

        if (!$result || $result['used']) {
            return ['valid' => false];
        }

        if (strtotime($result['expires_at']) < time()) {
            return ['valid' => false];
        }

        return ['valid' => true, 'user_id' => $result['user_id']];
    }

    /**
     * Mark password reset token as used
     */
    private function markPasswordResetTokenUsed($token)
    {
        $tokenHash = hash('sha256', $token);

        $this->db->update(
            'password_reset_tokens',
            ['used' => true, 'used_at' => 'NOW()'],
            ['token_hash' => $tokenHash]
        );
    }

    /**
     * Update user password
     */
    private function updateUserPassword($userId, $passwordHash)
    {
        $this->db->update('users', ['password_hash' => $passwordHash], ['id' => $userId]);
    }

    /**
     * Send email verification
     */
    private function sendEmailVerification($userId, $email)
    {
        // Implementation would send actual email
        $this->logger->info('Email verification sent', ['user_id' => $userId, 'email' => $email]);
    }

    /**
     * Send password reset email
     */
    private function sendPasswordResetEmail($email, $token)
    {
        $base = rtrim((string) (getenv('APP_URL') ?: 'http://localhost:8000'), '/');
        $link = $base . '/reset-password?token=' . urlencode($token);
        $body = "Reset your password: {$link}\n\n"
            . "The link expires in 1 hour. If you did not ask for this, ignore this email.";

        $sent = (new \TPT\Core\Mailer())->send($email, 'Reset your password', $body);

        // Never log the token or the link here; only the outcome
        if ($sent) {
            $this->logger->info('Password reset email accepted for delivery');
        } else {
            $this->logger->error('Password reset email could not be delivered');
        }
    }

    /**
     * Find user by email
     */
    private function findUserByEmail($email)
    {
        return $this->db->fetchOne("SELECT * FROM users WHERE email = ?", [$email]);
    }

    /**
     * Generate email verification token
     */
    private function generateEmailVerificationToken($userId, $email)
    {
        $token = bin2hex(random_bytes(32));
        $tokenHash = hash('sha256', $token);
        $expiresAt = date('c', strtotime('+24 hours'));

        $this->db->insert('email_verification_tokens', [
            'user_id' => $userId,
            'token_hash' => $tokenHash,
            'email_address' => $email,
            'expires_at' => $expiresAt
        ]);

        return $token;
    }

    /**
     * Validate email verification token
     */
    private function validateEmailVerificationToken($token)
    {
        $tokenHash = hash('sha256', $token);

        $result = $this->db->fetchOne("
            SELECT user_id, email_address, expires_at, verified
            FROM email_verification_tokens
            WHERE token_hash = ?
        ", [$tokenHash]);

        if (!$result || $result['verified']) {
            return ['valid' => false];
        }

        if (strtotime($result['expires_at']) < time()) {
            return ['valid' => false];
        }

        return ['valid' => true, 'user_id' => $result['user_id'], 'email' => $result['email_address']];
    }

    /**
     * Mark email verification token as used
     */
    private function markEmailVerificationTokenUsed($token)
    {
        $tokenHash = hash('sha256', $token);

        $this->db->update(
            'email_verification_tokens',
            ['verified' => true, 'verified_at' => 'NOW()'],
            ['token_hash' => $tokenHash]
        );
    }

    /**
     * Mark email as verified
     */
    private function markEmailVerified($userId)
    {
        $this->db->update('users', ['email_verified' => true], ['id' => $userId]);
    }

    /**
     * Log authentication event
     */
    private function logAuthEvent($event, $userId, $context = [])
    {
        $this->logger->info('Authentication Event', [
            'event' => $event,
            'user_id' => $userId,
            'ip_address' => $context['ip_address'] ?? null,
            'user_agent' => $context['user_agent'] ?? null
        ]);
    }

    /**
     * Configure authentication settings
     */
    public function configure($settings)
    {
        $this->config = array_merge($this->config, $settings);
    }
}
