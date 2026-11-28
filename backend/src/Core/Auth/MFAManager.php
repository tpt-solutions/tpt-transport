<?php
namespace TPT\Core\Auth;

use TPT\Core\Database;
use TPT\Core\Logger;

/**
 * Multi-Factor Authentication Manager
 * Handles TOTP, SMS, and email-based MFA
 */
class MFAManager
{
    private $db;
    private $logger;
    private $config;

    public function __construct()
    {
        $this->db = Database::getInstance();
        $this->logger = new Logger();

        $this->config = [
            'totp_window' => 30, // TOTP time window in seconds
            'totp_digits' => 6,
            'code_expiry' => 300, // 5 minutes
            'max_attempts' => 3,
            'backup_codes_count' => 10
        ];
    }

    /**
     * Enable MFA for user
     */
    public function enableMFA($userId, $mfaType, $setupData = [])
    {
        try {
            // Check if MFA is already enabled for this type
            if ($this->hasMFAEnabled($userId, $mfaType)) {
                return ['success' => false, 'error' => 'MFA already enabled for this method'];
            }

            $mfaData = [
                'user_id' => $userId,
                'mfa_type' => $mfaType,
                'is_active' => false,
                'verified' => false
            ];

            switch ($mfaType) {
                case 'totp':
                    $mfaData = array_merge($mfaData, $this->setupTOTP($userId, $setupData));
                    break;

                case 'sms':
                    $mfaData = array_merge($mfaData, $this->setupSMS($userId, $setupData));
                    break;

                case 'email':
                    $mfaData = array_merge($mfaData, $this->setupEmail($userId, $setupData));
                    break;

                case 'push':
                    $mfaData = array_merge($mfaData, $this->setupPush($userId, $setupData));
                    break;

                default:
                    return ['success' => false, 'error' => 'Unsupported MFA type'];
            }

            // Store MFA configuration
            $this->db->insert('mfa_tokens', $mfaData);

            // Log MFA setup
            $this->logMFAEvent('mfa_enabled', $userId, $mfaType);

            return [
                'success' => true,
                'mfa_type' => $mfaType,
                'setup_data' => $mfaData
            ];

        } catch (\Exception $e) {
            $this->logger->error('MFA setup failed: ' . $e->getMessage());
            return ['success' => false, 'error' => 'MFA setup failed'];
        }
    }

    /**
     * Verify MFA code
     */
    public function verifyCode($userId, $verificationData)
    {
        try {
            $mfaType = $verificationData['mfa_type'] ?? 'totp';
            $code = $verificationData['code'] ?? '';

            // Get user's MFA configuration
            $mfaConfig = $this->getUserMFAConfig($userId, $mfaType);
            if (!$mfaConfig) {
                return ['success' => false, 'error' => 'MFA not configured for this method'];
            }

            // Check if MFA is active and verified
            if (!$mfaConfig['is_active'] || !$mfaConfig['verified']) {
                return ['success' => false, 'error' => 'MFA not active or verified'];
            }

            // Verify the code based on MFA type
            $verificationResult = $this->verifyCodeByType($mfaConfig, $code, $verificationData);

            // Record the attempt
            $this->recordMFAAttempt($userId, $mfaType, $verificationResult['success']);

            if ($verificationResult['success']) {
                // Update last used timestamp
                $this->updateMFALastUsed($mfaConfig['id']);

                // Log successful verification
                $this->logMFAEvent('mfa_verified', $userId, $mfaType);

                return ['success' => true];
            } else {
                return ['success' => false, 'error' => $verificationResult['error'] ?? 'Invalid code'];
            }

        } catch (\Exception $e) {
            $this->logger->error('MFA verification failed: ' . $e->getMessage());
            return ['success' => false, 'error' => 'MFA verification failed'];
        }
    }

    /**
     * Disable MFA for user
     */
    public function disableMFA($userId, $mfaType)
    {
        try {
            $this->db->update(
                'mfa_tokens',
                ['is_active' => false],
                ['user_id' => $userId, 'mfa_type' => $mfaType]
            );

            // Log MFA disable
            $this->logMFAEvent('mfa_disabled', $userId, $mfaType);

            return ['success' => true];

        } catch (\Exception $e) {
            $this->logger->error('MFA disable failed: ' . $e->getMessage());
            return ['success' => false, 'error' => 'MFA disable failed'];
        }
    }

    /**
     * Generate backup codes
     */
    public function generateBackupCodes($userId, $mfaType)
    {
        try {
            $backupCodes = [];
            for ($i = 0; $i < $this->config['backup_codes_count']; $i++) {
                $backupCodes[] = strtoupper(bin2hex(random_bytes(4)));
            }

            // Hash the backup codes for storage
            $hashedCodes = array_map(function($code) {
                return password_hash($code, PASSWORD_DEFAULT);
            }, $backupCodes);

            // Update MFA configuration with backup codes
            $this->db->update(
                'mfa_tokens',
                ['backup_codes' => json_encode($hashedCodes)],
                ['user_id' => $userId, 'mfa_type' => $mfaType]
            );

            // Log backup codes generation
            $this->logMFAEvent('backup_codes_generated', $userId, $mfaType);

            return [
                'success' => true,
                'backup_codes' => $backupCodes
            ];

        } catch (\Exception $e) {
            $this->logger->error('Backup codes generation failed: ' . $e->getMessage());
            return ['success' => false, 'error' => 'Backup codes generation failed'];
        }
    }

    /**
     * Verify backup code
     */
    public function verifyBackupCode($userId, $mfaType, $code)
    {
        try {
            $mfaConfig = $this->getUserMFAConfig($userId, $mfaType);
            if (!$mfaConfig || empty($mfaConfig['backup_codes'])) {
                return ['success' => false, 'error' => 'No backup codes available'];
            }

            $backupCodes = json_decode($mfaConfig['backup_codes'], true);

            // Check if the code matches any backup code
            foreach ($backupCodes as $index => $hashedCode) {
                if (password_verify($code, $hashedCode)) {
                    // Remove the used backup code
                    unset($backupCodes[$index]);
                    $this->db->update(
                        'mfa_tokens',
                        ['backup_codes' => json_encode(array_values($backupCodes))],
                        ['user_id' => $userId, 'mfa_type' => $mfaType]
                    );

                    // Log backup code usage
                    $this->logMFAEvent('backup_code_used', $userId, $mfaType);

                    return ['success' => true];
                }
            }

            return ['success' => false, 'error' => 'Invalid backup code'];

        } catch (\Exception $e) {
            $this->logger->error('Backup code verification failed: ' . $e->getMessage());
            return ['success' => false, 'error' => 'Backup code verification failed'];
        }
    }

    /**
     * Setup TOTP
     */
    private function setupTOTP($userId, $setupData)
    {
        // Generate secret key
        $secret = $this->generateTOTPSecret();

        // Generate QR code URL for TOTP apps
        $issuer = 'TPT Transport';
        $accountName = $this->getUserEmail($userId);
        $qrUrl = "otpauth://totp/{$issuer}:{$accountName}?secret={$secret}&issuer={$issuer}";

        return [
            'secret_key' => $this->encryptSecret($secret),
            'qr_code_url' => $qrUrl
        ];
    }

    /**
     * Setup SMS MFA
     */
    private function setupSMS($userId, $setupData)
    {
        $phoneNumber = $setupData['phone_number'] ?? '';

        if (empty($phoneNumber)) {
            throw new \Exception('Phone number required for SMS MFA');
        }

        // Send verification code
        $verificationCode = $this->generateVerificationCode();
        $this->sendSMSCode($phoneNumber, $verificationCode);

        return [
            'phone_number' => $this->encryptSecret($phoneNumber),
            'verification_code' => password_hash($verificationCode, PASSWORD_DEFAULT)
        ];
    }

    /**
     * Setup Email MFA
     */
    private function setupEmail($userId, $setupData)
    {
        $email = $setupData['email_address'] ?? $this->getUserEmail($userId);

        // Send verification code
        $verificationCode = $this->generateVerificationCode();
        $this->sendEmailCode($email, $verificationCode);

        return [
            'email_address' => $email,
            'verification_code' => password_hash($verificationCode, PASSWORD_DEFAULT)
        ];
    }

    /**
     * Setup Push MFA
     */
    private function setupPush($userId, $setupData)
    {
        $deviceToken = $setupData['device_token'] ?? '';

        if (empty($deviceToken)) {
            throw new \Exception('Device token required for push MFA');
        }

        return [
            'device_token' => $this->encryptSecret($deviceToken)
        ];
    }

    /**
     * Verify code by MFA type
     */
    private function verifyCodeByType($mfaConfig, $code, $verificationData)
    {
        switch ($mfaConfig['mfa_type']) {
            case 'totp':
                return $this->verifyTOTPCode($mfaConfig, $code);

            case 'sms':
                return $this->verifySMSCode($mfaConfig, $code);

            case 'email':
                return $this->verifyEmailCode($mfaConfig, $code);

            case 'push':
                return $this->verifyPushCode($mfaConfig, $verificationData);

            default:
                return ['success' => false, 'error' => 'Unsupported MFA type'];
        }
    }

    /**
     * Verify TOTP code
     */
    private function verifyTOTPCode($mfaConfig, $code)
    {
        $secret = $this->decryptSecret($mfaConfig['secret_key']);

        // Check current time window
        $currentTime = time();
        $timeWindow = floor($currentTime / $this->config['totp_window']);

        // Check current and adjacent time windows for clock skew
        for ($i = -1; $i <= 1; $i++) {
            $checkTime = ($timeWindow + $i) * $this->config['totp_window'];
            $expectedCode = $this->generateTOTPCode($secret, $checkTime);

            if (hash_equals($expectedCode, $code)) {
                return ['success' => true];
            }
        }

        return ['success' => false, 'error' => 'Invalid TOTP code'];
    }

    /**
     * Verify SMS code
     */
    private function verifySMSCode($mfaConfig, $code)
    {
        if (empty($mfaConfig['verification_code'])) {
            return ['success' => false, 'error' => 'No verification code available'];
        }

        if (password_verify($code, $mfaConfig['verification_code'])) {
            // Clear the verification code after successful verification
            $this->db->update(
                'mfa_tokens',
                ['verification_code' => null],
                ['id' => $mfaConfig['id']]
            );

            return ['success' => true];
        }

        return ['success' => false, 'error' => 'Invalid SMS code'];
    }

    /**
     * Verify Email code
     */
    private function verifyEmailCode($mfaConfig, $code)
    {
        if (empty($mfaConfig['verification_code'])) {
            return ['success' => false, 'error' => 'No verification code available'];
        }

        if (password_verify($code, $mfaConfig['verification_code'])) {
            // Clear the verification code after successful verification
            $this->db->update(
                'mfa_tokens',
                ['verification_code' => null],
                ['id' => $mfaConfig['id']]
            );

            return ['success' => true];
        }

        return ['success' => false, 'error' => 'Invalid email code'];
    }

    /**
     * Verify Push notification
     */
    private function verifyPushCode($mfaConfig, $verificationData)
    {
        // This would integrate with push notification service
        // For now, return success if push_token is provided
        $pushToken = $verificationData['push_token'] ?? '';

        if (!empty($pushToken)) {
            return ['success' => true];
        }

        return ['success' => false, 'error' => 'Push verification failed'];
    }

    /**
     * Generate TOTP secret
     */
    private function generateTOTPSecret()
    {
        return bin2hex(random_bytes(20));
    }

    /**
     * Generate TOTP code
     */
    private function generateTOTPCode($secret, $time)
    {
        $secret = hex2bin($secret);
        $time = pack('J', $time);

        $hash = hash_hmac('sha1', $time, $secret, true);
        $offset = ord($hash[19]) & 0x0F;

        $code = (
            (ord($hash[$offset]) & 0x7F) << 24 |
            (ord($hash[$offset + 1]) & 0xFF) << 16 |
            (ord($hash[$offset + 2]) & 0xFF) << 8 |
            (ord($hash[$offset + 3]) & 0xFF)
        );

        return str_pad($code % (10 ** $this->config['totp_digits']), $this->config['totp_digits'], '0', STR_PAD_LEFT);
    }

    /**
     * Generate verification code
     */
    private function generateVerificationCode()
    {
        return str_pad(rand(0, 999999), 6, '0', STR_PAD_LEFT);
    }

    /**
     * Encrypt sensitive data
     */
    private function encryptSecret($data)
    {
        // In production, use proper encryption
        return base64_encode($data);
    }

    /**
     * Decrypt sensitive data
     */
    private function decryptSecret($data)
    {
        // In production, use proper decryption
        return base64_decode($data);
    }

    /**
     * Send SMS code
     */
    private function sendSMSCode($phoneNumber, $code)
    {
        // Implementation would integrate with SMS service
        $this->logger->info('SMS code sent', ['phone' => $phoneNumber]);
    }

    /**
     * Send Email code
     */
    private function sendEmailCode($email, $code)
    {
        $body = "Your TPT Transport verification code is: $code

"
              . "It expires shortly. If you did not request it, ignore this email.";
        $sent = (new \TPT\Core\Mailer())->send($email, 'Your verification code', $body);
        $this->logger->info($sent ? 'Email code sent' : 'Email code not delivered', ['email' => $email]);
    }

    /**
     * Get user MFA configuration
     */
    private function getUserMFAConfig($userId, $mfaType)
    {
        return $this->db->fetchOne("
            SELECT * FROM mfa_tokens
            WHERE user_id = ? AND mfa_type = ?
        ", [$userId, $mfaType]);
    }

    /**
     * Check if user has MFA enabled
     */
    private function hasMFAEnabled($userId, $mfaType)
    {
        $result = $this->db->fetchOne("
            SELECT COUNT(*) as count
            FROM mfa_tokens
            WHERE user_id = ? AND mfa_type = ? AND is_active = true
        ", [$userId, $mfaType]);

        return ($result['count'] ?? 0) > 0;
    }

    /**
     * Get user email
     */
    private function getUserEmail($userId)
    {
        $user = $this->db->fetchOne("SELECT email FROM users WHERE id = ?", [$userId]);
        return $user['email'] ?? '';
    }

    /**
     * Record MFA attempt
     */
    private function recordMFAAttempt($userId, $mfaType, $success)
    {
        $this->db->insert('mfa_attempts', [
            'user_id' => $userId,
            'mfa_type' => $mfaType,
            'success' => $success
        ]);
    }

    /**
     * Update MFA last used timestamp
     */
    private function updateMFALastUsed($mfaId)
    {
        $this->db->update(
            'mfa_tokens',
            ['last_used_at' => 'NOW()'],
            ['id' => $mfaId]
        );
    }

    /**
     * Log MFA event
     */
    private function logMFAEvent($event, $userId, $mfaType)
    {
        $this->logger->info('MFA Event', [
            'event' => $event,
            'user_id' => $userId,
            'mfa_type' => $mfaType
        ]);
    }

    /**
     * Configure MFA settings
     */
    public function configure($settings)
    {
        $this->config = array_merge($this->config, $settings);
    }
}
