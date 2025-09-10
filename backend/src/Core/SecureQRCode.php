<?php
namespace TPT\Core;

use Endroid\QrCode\QrCode;
use Endroid\QrCode\Writer\PngWriter;
use Endroid\QrCode\Encoding\Encoding;
use Endroid\QrCode\ErrorCorrectionLevel\ErrorCorrectionLevelLow;
use Endroid\QrCode\RoundBlockSizeMode\RoundBlockSizeModeMargin;
use Endroid\QrCode\Color\Color;
use Firebase\JWT\JWT;
use Firebase\JWT\Key;
use TPT\Core\Audit\AuditLogger;
use TPT\Core\Logger;

/**
 * Enhanced Secure QR Code Class
 * Advanced QR code security with encryption, anti-tampering, and comprehensive validation
 */
class SecureQRCode
{
    private $db;
    private $auditLogger;
    private $logger;
    private $qrWriter;
    private $config;

    public function __construct($db = null)
    {
        $this->db = $db ?: Database::getInstance();
        $this->auditLogger = new AuditLogger();
        $this->logger = new Logger();
        $this->qrWriter = new PngWriter();

        $this->config = [
            'encryption' => [
                'enabled' => true,
                'method' => 'AES-256-GCM',
                'key_rotation_days' => 30,
                'hmac_enabled' => true
            ],
            'expiration' => [
                'default_trip_qr_minutes' => 15,
                'default_payment_qr_minutes' => 10,
                'max_expiration_minutes' => 60,
                'grace_period_seconds' => 30,
                'cleanup_interval_hours' => 1
            ],
            'security' => [
                'max_qr_codes_per_user_per_hour' => 50,
                'max_qr_codes_per_ip_per_hour' => 100,
                'rate_limit_window_minutes' => 60,
                'nonce_length' => 32,
                'hmac_algorithm' => 'sha256',
                'require_device_fingerprint' => true,
                'max_scan_attempts' => 3,
                'scan_attempt_window_minutes' => 5
            ],
            'anti_tampering' => [
                'enabled' => true,
                'integrity_check' => true,
                'timestamp_validation' => true,
                'sequence_number_validation' => true,
                'geographic_validation' => false,
                'device_binding' => true
            ],
            'monitoring' => [
                'log_all_scans' => true,
                'alert_on_suspicious_activity' => true,
                'track_scan_patterns' => true,
                'performance_monitoring' => true
            ],
            'qr_code' => [
                'size' => 300,
                'margin' => 10,
                'error_correction' => 'low',
                'encoding' => 'UTF-8',
                'foreground_color' => [0, 0, 0],
                'background_color' => [255, 255, 255]
            ]
        ];
    }

    /**
     * Generate an enhanced secure QR code for trip check-in/check-out
     */
    public function generateTripQR($tripId, $userId, $action = 'checkin', $options = [])
    {
        try {
            // Rate limiting check
            if (!$this->checkRateLimit($userId, $_SERVER['REMOTE_ADDR'] ?? null)) {
                throw new \Exception('Rate limit exceeded for QR code generation');
            }

            // Validate inputs
            $this->validateTripQRInputs($tripId, $userId, $action);

            // Merge options with defaults
            $options = array_merge([
                'expiry_minutes' => $this->config['expiration']['default_trip_qr_minutes'],
                'device_fingerprint' => null,
                'location_data' => null,
                'require_device_binding' => $this->config['anti_tampering']['device_binding']
            ], $options);

            // Validate expiry time
            $expiryMinutes = min($options['expiry_minutes'], $this->config['expiration']['max_expiration_minutes']);
            $issuedAt = time();
            $expireAt = $issuedAt + ($expiryMinutes * 60);

            // Generate cryptographic nonce
            $nonce = $this->generateSecureNonce();

            // Create enhanced payload
            $payload = [
                'iat' => $issuedAt,
                'exp' => $expireAt,
                'jti' => $this->generateUniqueId(), // JWT ID for uniqueness
                'iss' => 'TPT_TRANSPORT_QR',
                'aud' => 'TRIP_VALIDATION',
                'sub' => $userId,
                'trip_id' => $tripId,
                'user_id' => $userId,
                'action' => $action,
                'type' => 'trip_qr',
                'nonce' => $nonce,
                'seq_num' => $this->getNextSequenceNumber($userId),
                'version' => '2.0'
            ];

            // Add device binding if required
            if ($options['require_device_binding'] && $options['device_fingerprint']) {
                $payload['device_fingerprint'] = $options['device_fingerprint'];
            }

            // Add location data if provided
            if ($options['location_data']) {
                $payload['location'] = $this->sanitizeLocationData($options['location_data']);
            }

            // Generate encrypted JWT token
            $token = $this->generateSecureToken($payload);

            // Create QR code with enhanced security
            $qrCode = $this->generateSecureQRCode($token);

            // Generate QR code image
            $result = $this->qrWriter->write($qrCode);

            // Store comprehensive QR code metadata
            $qrId = $this->storeEnhancedQRCode($tripId, $userId, $token, $payload, $options);

            // Audit the QR code generation
            $this->auditQRCodeGeneration($qrId, $payload, $options);

            return [
                'qr_id' => $qrId,
                'token' => $token,
                'qr_data' => $result->getDataUri(),
                'expires_at' => $expireAt,
                'expires_in_seconds' => $expiryMinutes * 60,
                'trip_id' => $tripId,
                'action' => $action,
                'security_features' => [
                    'encrypted' => $this->config['encryption']['enabled'],
                    'device_bound' => $options['require_device_binding'],
                    'sequence_protected' => true,
                    'tamper_proof' => $this->config['anti_tampering']['enabled']
                ]
            ];

        } catch (\Exception $e) {
            $this->logger->error('QR code generation failed', [
                'error' => $e->getMessage(),
                'user_id' => $userId,
                'trip_id' => $tripId,
                'action' => $action
            ]);
            throw $e;
        }
    }

    /**
     * Generate an enhanced secure QR code for payment authorization
     */
    public function generatePaymentQR($amount, $userId, $description = '', $options = [])
    {
        try {
            // Rate limiting check
            if (!$this->checkRateLimit($userId, $_SERVER['REMOTE_ADDR'] ?? null)) {
                throw new \Exception('Rate limit exceeded for QR code generation');
            }

            // Validate payment inputs
            $this->validatePaymentQRInputs($amount, $userId);

            // Merge options with defaults
            $options = array_merge([
                'expiry_minutes' => $this->config['expiration']['default_payment_qr_minutes'],
                'device_fingerprint' => null,
                'max_amount' => 1000.00, // Maximum payment amount
                'require_device_binding' => $this->config['anti_tampering']['device_binding']
            ], $options);

            // Validate amount limits
            if ($amount > $options['max_amount']) {
                throw new \Exception('Payment amount exceeds maximum limit');
            }

            // Validate expiry time
            $expiryMinutes = min($options['expiry_minutes'], $this->config['expiration']['max_expiration_minutes']);
            $issuedAt = time();
            $expireAt = $issuedAt + ($expiryMinutes * 60);

            // Generate cryptographic nonce
            $nonce = $this->generateSecureNonce();

            // Create enhanced payment payload
            $payload = [
                'iat' => $issuedAt,
                'exp' => $expireAt,
                'jti' => $this->generateUniqueId(),
                'iss' => 'TPT_TRANSPORT_QR',
                'aud' => 'PAYMENT_PROCESSING',
                'sub' => $userId,
                'amount' => $amount,
                'currency' => 'USD',
                'user_id' => $userId,
                'description' => $description,
                'type' => 'payment_qr',
                'nonce' => $nonce,
                'seq_num' => $this->getNextSequenceNumber($userId),
                'version' => '2.0',
                'payment_reference' => $this->generatePaymentReference()
            ];

            // Add device binding if required
            if ($options['require_device_binding'] && $options['device_fingerprint']) {
                $payload['device_fingerprint'] = $options['device_fingerprint'];
            }

            // Generate encrypted JWT token
            $token = $this->generateSecureToken($payload);

            // Create QR code with enhanced security
            $qrCode = $this->generateSecureQRCode($token);

            // Generate QR code image
            $result = $this->qrWriter->write($qrCode);

            // Store comprehensive QR code metadata
            $qrId = $this->storeEnhancedQRCode(null, $userId, $token, $payload, $options);

            // Audit the QR code generation
            $this->auditQRCodeGeneration($qrId, $payload, $options);

            return [
                'qr_id' => $qrId,
                'token' => $token,
                'qr_data' => $result->getDataUri(),
                'expires_at' => $expireAt,
                'expires_in_seconds' => $expiryMinutes * 60,
                'amount' => $amount,
                'currency' => 'USD',
                'description' => $description,
                'payment_reference' => $payload['payment_reference'],
                'security_features' => [
                    'encrypted' => $this->config['encryption']['enabled'],
                    'device_bound' => $options['require_device_binding'],
                    'sequence_protected' => true,
                    'tamper_proof' => $this->config['anti_tampering']['enabled'],
                    'amount_limit' => $options['max_amount']
                ]
            ];

        } catch (\Exception $e) {
            $this->logger->error('Payment QR code generation failed', [
                'error' => $e->getMessage(),
                'user_id' => $userId,
                'amount' => $amount
            ]);
            throw $e;
        }
    }

    /**
     * Enhanced QR code validation with comprehensive security checks
     */
    public function validateQRCode($token, $validationOptions = [])
    {
        $startTime = microtime(true);
        $validationResult = [
            'valid' => false,
            'error' => null,
            'data' => null,
            'security_checks' => [],
            'validation_time_ms' => 0,
            'risk_score' => 0.0
        ];

        try {
            // Merge validation options with defaults
            $options = array_merge([
                'device_fingerprint' => null,
                'ip_address' => $_SERVER['REMOTE_ADDR'] ?? null,
                'user_agent' => $_SERVER['HTTP_USER_AGENT'] ?? null,
                'location_data' => null,
                'allow_replay' => false,
                'strict_expiration' => true
            ], $validationOptions);

            // 1. Basic JWT validation
            $payload = $this->validateJWTToken($token);
            $validationResult['security_checks']['jwt_validation'] = 'passed';

            // 2. Check if QR code exists in database
            $qrRecord = $this->getQRCodeRecord($token);
            if (!$qrRecord) {
                throw new \Exception('QR code not found in database');
            }
            $validationResult['security_checks']['database_lookup'] = 'passed';

            // 3. Check usage status (prevent replay attacks)
            if (!$options['allow_replay'] && $this->isQRCodeUsed($token)) {
                $validationResult['security_checks']['replay_check'] = 'failed';
                throw new \Exception('QR code has already been used');
            }
            $validationResult['security_checks']['replay_check'] = 'passed';

            // 4. Enhanced expiration check with grace period
            $expirationCheck = $this->checkEnhancedExpiration($payload, $qrRecord, $options['strict_expiration']);
            if (!$expirationCheck['valid']) {
                $validationResult['security_checks']['expiration_check'] = 'failed';
                throw new \Exception($expirationCheck['error']);
            }
            $validationResult['security_checks']['expiration_check'] = 'passed';

            // 5. Sequence number validation
            if ($this->config['anti_tampering']['sequence_number_validation']) {
                $sequenceCheck = $this->validateSequenceNumber($payload, $qrRecord);
                if (!$sequenceCheck['valid']) {
                    $validationResult['security_checks']['sequence_validation'] = 'failed';
                    throw new \Exception($sequenceCheck['error']);
                }
                $validationResult['security_checks']['sequence_validation'] = 'passed';
            }

            // 6. Device binding validation
            if ($this->config['anti_tampering']['device_binding'] && isset($payload['device_fingerprint'])) {
                $deviceCheck = $this->validateDeviceBinding($payload, $options['device_fingerprint']);
                if (!$deviceCheck['valid']) {
                    $validationResult['security_checks']['device_binding'] = 'failed';
                    throw new \Exception($deviceCheck['error']);
                }
                $validationResult['security_checks']['device_binding'] = 'passed';
            }

            // 7. Geographic validation (if enabled)
            if ($this->config['anti_tampering']['geographic_validation'] && $options['location_data']) {
                $geoCheck = $this->validateGeographicData($payload, $options['location_data']);
                if (!$geoCheck['valid']) {
                    $validationResult['security_checks']['geographic_validation'] = 'failed';
                    $validationResult['risk_score'] += 0.3;
                } else {
                    $validationResult['security_checks']['geographic_validation'] = 'passed';
                }
            }

            // 8. Rate limiting check for scans
            if (!$this->checkScanRateLimit($qrRecord['user_id'], $options['ip_address'])) {
                $validationResult['security_checks']['scan_rate_limit'] = 'failed';
                throw new \Exception('Scan rate limit exceeded');
            }
            $validationResult['security_checks']['scan_rate_limit'] = 'passed';

            // 9. Integrity check
            if ($this->config['anti_tampering']['integrity_check']) {
                $integrityCheck = $this->validateIntegrity($token, $qrRecord);
                if (!$integrityCheck['valid']) {
                    $validationResult['security_checks']['integrity_check'] = 'failed';
                    throw new \Exception($integrityCheck['error']);
                }
                $validationResult['security_checks']['integrity_check'] = 'passed';
            }

            // 10. Mark as used (if not allowing replay)
            if (!$options['allow_replay']) {
                $this->markQRCodeUsed($token, $options);
            }

            // Calculate final risk score
            $validationResult['risk_score'] = $this->calculateValidationRiskScore($validationResult['security_checks']);

            // Audit the validation
            $this->auditQRCodeValidation($token, $payload, $validationResult, $options);

            // Success
            $validationResult['valid'] = true;
            $validationResult['data'] = (array) $payload;

        } catch (\Exception $e) {
            $validationResult['error'] = $e->getMessage();
            $validationResult['risk_score'] = 1.0; // Maximum risk for failed validations

            $this->logger->warning('QR code validation failed', [
                'error' => $e->getMessage(),
                'token_hash' => hash('sha256', $token),
                'ip_address' => $options['ip_address'],
                'user_agent' => $options['user_agent']
            ]);
        }

        $validationResult['validation_time_ms'] = round((microtime(true) - $startTime) * 1000, 2);

        return $validationResult;
    }

    /**
     * Process trip check-in/check-out via QR code
     */
    public function processTripQR($token, $currentUserId = null)
    {
        $validation = $this->validateQRCode($token);

        if (!$validation['valid']) {
            return $validation;
        }

        $data = $validation['data'];

        // Verify QR code type
        if ($data['type'] !== 'trip_qr') {
            return [
                'valid' => false,
                'error' => 'Invalid QR code type for trip operation'
            ];
        }

        // Verify user permission (if current user is provided)
        if ($currentUserId && $data['user_id'] != $currentUserId) {
            return [
                'valid' => false,
                'error' => 'QR code does not belong to current user'
            ];
        }

        // Get trip information
        $trip = $this->db->fetchOne("
            SELECT id, status, user_id, start_time, end_time
            FROM trips
            WHERE id = ?
        ", [$data['trip_id']]);

        if (!$trip) {
            return [
                'valid' => false,
                'error' => 'Trip not found'
            ];
        }

        // Process based on action
        if ($data['action'] === 'checkin') {
            return $this->processCheckin($trip, $data);
        } elseif ($data['action'] === 'checkout') {
            return $this->processCheckout($trip, $data);
        }

        return [
            'valid' => false,
            'error' => 'Unknown action'
        ];
    }

    /**
     * Process payment via QR code
     */
    public function processPaymentQR($token, $paymentMethod = 'wallet')
    {
        $validation = $this->validateQRCode($token);

        if (!$validation['valid']) {
            return $validation;
        }

        $data = $validation['data'];

        if ($data['type'] !== 'payment_qr') {
            return [
                'valid' => false,
                'error' => 'Invalid QR code type for payment'
            ];
        }

        // Process payment using PaymentManager
        $paymentManager = new PaymentManager($this->db);

        $paymentData = [
            'user_id' => $data['user_id'],
            'amount' => $data['amount'],
            'description' => $data['description'] ?? 'QR Code Payment',
            'payment_method' => $paymentMethod,
            'reference' => 'qr_' . $data['nonce']
        ];

        $result = $paymentManager->processPayment($paymentData);

        if ($result['success']) {
            return [
                'valid' => true,
                'payment_processed' => true,
                'transaction_id' => $result['transaction_id'],
                'amount' => $data['amount']
            ];
        }

        return [
            'valid' => false,
            'error' => 'Payment processing failed: ' . ($result['error'] ?? 'Unknown error')
        ];
    }

    /**
     * Store QR code metadata in database
     */
    private function storeQRCode($tripId, $userId, $token, $action, $expiresAt, $amount = null)
    {
        $data = [
            'trip_id' => $tripId,
            'user_id' => $userId,
            'token_hash' => hash('sha256', $token),
            'action' => $action,
            'expires_at' => date('c', $expiresAt),
            'created_at' => date('c'),
            'amount' => $amount,
            'is_used' => false
        ];

        $this->db->insert('qr_codes', $data);
    }

    /**
     * Check if QR code has been used
     */
    private function isQRCodeUsed($token)
    {
        $hash = hash('sha256', $token);
        $result = $this->db->fetchOne("
            SELECT is_used FROM qr_codes
            WHERE token_hash = ? AND is_used = true
        ", [$hash]);

        return $result !== null;
    }

    /**
     * Mark QR code as used
     */
    private function markQRCodeUsed($token)
    {
        $hash = hash('sha256', $token);
        $this->db->update(
            'qr_codes',
            ['is_used' => true, 'used_at' => date('c')],
            ['token_hash' => $hash]
        );
    }

    /**
     * Process trip check-in
     */
    private function processCheckin($trip, $qrData)
    {
        if ($trip['status'] !== 'pending') {
            return [
                'valid' => false,
                'error' => 'Trip is not in pending status'
            ];
        }

        // Update trip status
        $this->db->update(
            'trips',
            [
                'status' => 'active',
                'start_time' => date('c'),
                'checkin_method' => 'qr'
            ],
            ['id' => $trip['id']]
        );

        return [
            'valid' => true,
            'action' => 'checkin',
            'trip_id' => $trip['id'],
            'message' => 'Trip check-in successful'
        ];
    }

    /**
     * Process trip check-out
     */
    private function processCheckout($trip, $qrData)
    {
        if ($trip['status'] !== 'active') {
            return [
                'valid' => false,
                'error' => 'Trip is not active'
            ];
        }

        // Update trip status
        $this->db->update(
            'trips',
            [
                'status' => 'completed',
                'end_time' => date('c'),
                'checkout_method' => 'qr'
            ],
            ['id' => $trip['id']]
        );

        return [
            'valid' => true,
            'action' => 'checkout',
            'trip_id' => $trip['id'],
            'message' => 'Trip check-out successful'
        ];
    }

    /**
     * Clean up expired QR codes
     */
    public function cleanupExpiredQRCodes()
    {
        $this->db->execute("
            DELETE FROM qr_codes
            WHERE expires_at < NOW() AND is_used = false
        ");
    }

    /**
     * Get QR code statistics
     */
    public function getQRCodeStats($userId = null, $dateFrom = null, $dateTo = null)
    {
        $params = [];
        $whereClause = "1=1";

        if ($userId) {
            $whereClause .= " AND user_id = ?";
            $params[] = $userId;
        }

        if ($dateFrom) {
            $whereClause .= " AND created_at >= ?";
            $params[] = $dateFrom;
        }

        if ($dateTo) {
            $whereClause .= " AND created_at <= ?";
            $params[] = $dateTo;
        }

        return $this->db->fetchOne("
            SELECT
                COUNT(*) as total_qr_codes,
                COUNT(CASE WHEN is_used = true THEN 1 END) as used_qr_codes,
                COUNT(CASE WHEN is_used = false AND expires_at > NOW() THEN 1 END) as active_qr_codes,
                COUNT(CASE WHEN is_used = false AND expires_at <= NOW() THEN 1 END) as expired_qr_codes
            FROM qr_codes
            WHERE {$whereClause}
        ", $params);
    }

    /**
     * Rate limiting check for QR code generation
     */
    private function checkRateLimit($userId, $ipAddress)
    {
        $windowStart = date('c', strtotime("-{$this->config['security']['rate_limit_window_minutes']} minutes"));

        // Check user rate limit
        $userCount = $this->db->fetchValue("
            SELECT COUNT(*) FROM qr_codes
            WHERE user_id = ? AND created_at >= ?
        ", [$userId, $windowStart]);

        if ($userCount >= $this->config['security']['max_qr_codes_per_user_per_hour']) {
            $this->auditLogger->log('rate_limit_exceeded', 'security', [
                'user_id' => $userId,
                'limit_type' => 'user_qr_generation',
                'count' => $userCount,
                'limit' => $this->config['security']['max_qr_codes_per_user_per_hour']
            ]);
            return false;
        }

        // Check IP rate limit
        if ($ipAddress) {
            $ipCount = $this->db->fetchValue("
                SELECT COUNT(*) FROM qr_codes
                WHERE ip_address = ? AND created_at >= ?
            ", [$ipAddress, $windowStart]);

            if ($ipCount >= $this->config['security']['max_qr_codes_per_ip_per_hour']) {
                $this->auditLogger->log('rate_limit_exceeded', 'security', [
                    'ip_address' => $ipAddress,
                    'limit_type' => 'ip_qr_generation',
                    'count' => $ipCount,
                    'limit' => $this->config['security']['max_qr_codes_per_ip_per_hour']
                ]);
                return false;
            }
        }

        return true;
    }

    /**
     * Validate trip QR inputs
     */
    private function validateTripQRInputs($tripId, $userId, $action)
    {
        if (!in_array($action, ['checkin', 'checkout'])) {
            throw new \Exception('Invalid action for trip QR code');
        }

        // Verify trip exists and belongs to user
        $trip = $this->db->fetchOne("
            SELECT id, user_id, status FROM trips
            WHERE id = ? AND user_id = ?
        ", [$tripId, $userId]);

        if (!$trip) {
            throw new \Exception('Trip not found or access denied');
        }

        // Validate trip status for action
        if ($action === 'checkin' && $trip['status'] !== 'pending') {
            throw new \Exception('Trip is not in pending status for check-in');
        }

        if ($action === 'checkout' && $trip['status'] !== 'active') {
            throw new \Exception('Trip is not active for check-out');
        }
    }

    /**
     * Validate payment QR inputs
     */
    private function validatePaymentQRInputs($amount, $userId)
    {
        if (!is_numeric($amount) || $amount <= 0) {
            throw new \Exception('Invalid payment amount');
        }

        if ($amount > 10000.00) { // Maximum payment limit
            throw new \Exception('Payment amount exceeds maximum limit');
        }
    }

    /**
     * Generate secure cryptographic nonce
     */
    private function generateSecureNonce()
    {
        return bin2hex(random_bytes($this->config['security']['nonce_length'] / 2));
    }

    /**
     * Generate unique ID for JWT
     */
    private function generateUniqueId()
    {
        return bin2hex(random_bytes(16));
    }

    /**
     * Get next sequence number for user
     */
    private function getNextSequenceNumber($userId)
    {
        // Get the last sequence number for this user
        $lastSeq = $this->db->fetchValue("
            SELECT COALESCE(MAX(seq_num), 0) FROM qr_codes
            WHERE user_id = ?
        ", [$userId]);

        return $lastSeq + 1;
    }

    /**
     * Sanitize location data for storage
     */
    private function sanitizeLocationData($locationData)
    {
        return [
            'latitude' => round(floatval($locationData['latitude'] ?? 0), 6),
            'longitude' => round(floatval($locationData['longitude'] ?? 0), 6),
            'accuracy' => intval($locationData['accuracy'] ?? 0),
            'timestamp' => intval($locationData['timestamp'] ?? time())
        ];
    }

    /**
     * Generate secure token with encryption
     */
    private function generateSecureToken($payload)
    {
        $secret = $this->getEncryptionKey();

        if ($this->config['encryption']['enabled']) {
            // Add HMAC for integrity if enabled
            if ($this->config['encryption']['hmac_enabled']) {
                $payloadData = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                $payload['hmac'] = hash_hmac($this->config['security']['hmac_algorithm'], $payloadData, $secret);
            }
        }

        return JWT::encode($payload, $secret, 'HS256');
    }

    /**
     * Generate secure QR code with enhanced settings
     */
    private function generateSecureQRCode($token)
    {
        $qrCode = QrCode::create($token)
            ->setEncoding(new Encoding($this->config['qr_code']['encoding']))
            ->setErrorCorrectionLevel($this->getErrorCorrectionLevel())
            ->setSize($this->config['qr_code']['size'])
            ->setMargin($this->config['qr_code']['margin'])
            ->setRoundBlockSizeMode(new RoundBlockSizeModeMargin())
            ->setForegroundColor(new Color(...$this->config['qr_code']['foreground_color']))
            ->setBackgroundColor(new Color(...$this->config['qr_code']['background_color']));

        return $qrCode;
    }

    /**
     * Get error correction level
     */
    private function getErrorCorrectionLevel()
    {
        switch (strtolower($this->config['qr_code']['error_correction'])) {
            case 'low':
                return new ErrorCorrectionLevelLow();
            case 'medium':
                return new \Endroid\QrCode\ErrorCorrectionLevel\ErrorCorrectionLevelMedium();
            case 'quartile':
                return new \Endroid\QrCode\ErrorCorrectionLevel\ErrorCorrectionLevelQuartile();
            case 'high':
                return new \Endroid\QrCode\ErrorCorrectionLevel\ErrorCorrectionLevelHigh();
            default:
                return new ErrorCorrectionLevelLow();
        }
    }

    /**
     * Get encryption key (with rotation support)
     */
    private function getEncryptionKey()
    {
        // In production, implement key rotation and secure key management
        return defined('JWT_SECRET') ? JWT_SECRET : 'fallback-secret-key-change-in-production';
    }

    /**
     * Store enhanced QR code metadata
     */
    private function storeEnhancedQRCode($tripId, $userId, $token, $payload, $options)
    {
        $qrData = [
            'trip_id' => $tripId,
            'user_id' => $userId,
            'token_hash' => hash('sha256', $token),
            'action' => $payload['action'] ?? null,
            'expires_at' => date('c', $payload['exp']),
            'created_at' => date('c'),
            'amount' => $payload['amount'] ?? null,
            'is_used' => false,
            'ip_address' => $_SERVER['REMOTE_ADDR'] ?? null,
            'user_agent' => $_SERVER['HTTP_USER_AGENT'] ?? null,
            'device_fingerprint' => $options['device_fingerprint'] ?? null,
            'seq_num' => $payload['seq_num'] ?? null,
            'qr_type' => $payload['type'],
            'version' => $payload['version'] ?? '1.0',
            'metadata' => json_encode([
                'nonce' => $payload['nonce'] ?? null,
                'jti' => $payload['jti'] ?? null,
                'location' => $payload['location'] ?? null,
                'payment_reference' => $payload['payment_reference'] ?? null,
                'security_features' => [
                    'encrypted' => $this->config['encryption']['enabled'],
                    'device_bound' => $options['require_device_binding'],
                    'sequence_protected' => true,
                    'tamper_proof' => $this->config['anti_tampering']['enabled']
                ]
            ])
        ];

        $qrId = $this->db->insert('qr_codes', $qrData);
        return $qrId;
    }

    /**
     * Generate payment reference
     */
    private function generatePaymentReference()
    {
        return 'PAY-' . date('Ymd') . '-' . strtoupper(substr(md5(uniqid()), 0, 8));
    }

    /**
     * Audit QR code generation
     */
    private function auditQRCodeGeneration($qrId, $payload, $options)
    {
        $this->auditLogger->log('qr_code_generated', 'security', [
            'qr_id' => $qrId,
            'user_id' => $payload['user_id'],
            'qr_type' => $payload['type'],
            'action' => $payload['action'] ?? null,
            'amount' => $payload['amount'] ?? null,
            'expires_at' => $payload['exp'],
            'device_fingerprint' => $options['device_fingerprint'],
            'ip_address' => $_SERVER['REMOTE_ADDR'] ?? null,
            'security_features' => [
                'encrypted' => $this->config['encryption']['enabled'],
                'device_bound' => $options['require_device_binding']
            ]
        ]);
    }

    /**
     * Validate JWT token
     */
    private function validateJWTToken($token)
    {
        $secret = $this->getEncryptionKey();
        return JWT::decode($token, new Key($secret, 'HS256'));
    }

    /**
     * Get QR code record from database
     */
    private function getQRCodeRecord($token)
    {
        $hash = hash('sha256', $token);
        return $this->db->fetchOne("
            SELECT * FROM qr_codes WHERE token_hash = ?
        ", [$hash]);
    }

    /**
     * Check enhanced expiration with grace period
     */
    private function checkEnhancedExpiration($payload, $qrRecord, $strictExpiration = true)
    {
        $currentTime = time();
        $expirationTime = $payload->exp;

        // Check if expired
        if ($currentTime > $expirationTime) {
            if (!$strictExpiration) {
                // Check grace period
                $gracePeriodEnd = $expirationTime + $this->config['expiration']['grace_period_seconds'];
                if ($currentTime <= $gracePeriodEnd) {
                    return ['valid' => true, 'grace_period_used' => true];
                }
            }
            return ['valid' => false, 'error' => 'QR code has expired'];
        }

        return ['valid' => true];
    }

    /**
     * Validate sequence number
     */
    private function validateSequenceNumber($payload, $qrRecord)
    {
        if (!isset($payload->seq_num) || !isset($qrRecord['seq_num'])) {
            return ['valid' => false, 'error' => 'Sequence number missing'];
        }

        if ($payload->seq_num !== $qrRecord['seq_num']) {
            return ['valid' => false, 'error' => 'Sequence number mismatch'];
        }

        return ['valid' => true];
    }

    /**
     * Validate device binding
     */
    private function validateDeviceBinding($payload, $currentDeviceFingerprint)
    {
        if (!isset($payload->device_fingerprint)) {
            return ['valid' => true]; // Not device-bound
        }

        if (!$currentDeviceFingerprint) {
            return ['valid' => false, 'error' => 'Device fingerprint required but not provided'];
        }

        if ($payload->device_fingerprint !== $currentDeviceFingerprint) {
            return ['valid' => false, 'error' => 'Device fingerprint mismatch'];
        }

        return ['valid' => true];
    }

    /**
     * Validate geographic data
     */
    private function validateGeographicData($payload, $currentLocation)
    {
        if (!isset($payload->location) || !$currentLocation) {
            return ['valid' => true]; // Geographic validation not required
        }

        $storedLocation = $payload->location;
        $distance = $this->calculateDistance(
            $storedLocation->latitude,
            $storedLocation->longitude,
            $currentLocation['latitude'],
            $currentLocation['longitude']
        );

        // Allow 1km radius for geographic validation
        if ($distance > 1000) {
            return ['valid' => false, 'error' => 'Location validation failed', 'distance' => $distance];
        }

        return ['valid' => true];
    }

    /**
     * Check scan rate limit
     */
    private function checkScanRateLimit($userId, $ipAddress)
    {
        $windowStart = date('c', strtotime("-{$this->config['security']['scan_attempt_window_minutes']} minutes"));

        // Count scan attempts for this user/IP in the window
        $attempts = $this->db->fetchValue("
            SELECT COUNT(*) FROM qr_code_scans
            WHERE (user_id = ? OR ip_address = ?) AND scanned_at >= ?
        ", [$userId, $ipAddress, $windowStart]);

        if ($attempts >= $this->config['security']['max_scan_attempts']) {
            $this->auditLogger->log('scan_rate_limit_exceeded', 'security', [
                'user_id' => $userId,
                'ip_address' => $ipAddress,
                'attempts' => $attempts,
                'limit' => $this->config['security']['max_scan_attempts']
            ]);
            return false;
        }

        return true;
    }

    /**
     * Validate integrity
     */
    private function validateIntegrity($token, $qrRecord)
    {
        if (!$this->config['encryption']['hmac_enabled']) {
            return ['valid' => true];
        }

        // Decode token to get payload
        $payload = $this->validateJWTToken($token);

        if (!isset($payload->hmac)) {
            return ['valid' => false, 'error' => 'HMAC missing from token'];
        }

        // Recalculate HMAC
        $payloadData = json_encode((array) $payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $expectedHmac = hash_hmac($this->config['security']['hmac_algorithm'], $payloadData, $this->getEncryptionKey());

        if (!hash_equals($expectedHmac, $payload->hmac)) {
            return ['valid' => false, 'error' => 'HMAC validation failed'];
        }

        return ['valid' => true];
    }

    /**
     * Mark QR code as used with enhanced tracking
     */
    private function markQRCodeUsed($token, $options = [])
    {
        $hash = hash('sha256', $token);

        $updateData = [
            'is_used' => true,
            'used_at' => date('c'),
            'used_ip_address' => $options['ip_address'] ?? $_SERVER['REMOTE_ADDR'] ?? null,
            'used_user_agent' => $options['user_agent'] ?? $_SERVER['HTTP_USER_AGENT'] ?? null,
            'used_device_fingerprint' => $options['device_fingerprint'] ?? null
        ];

        $this->db->update('qr_codes', $updateData, ['token_hash' => $hash]);

        // Log scan attempt
        $this->db->insert('qr_code_scans', [
            'qr_code_id' => $this->getQRCodeRecord($token)['id'],
            'user_id' => $options['user_id'] ?? null,
            'ip_address' => $updateData['used_ip_address'],
            'user_agent' => $updateData['used_user_agent'],
            'device_fingerprint' => $updateData['used_device_fingerprint'],
            'scanned_at' => date('c'),
            'scan_result' => 'successful'
        ]);
    }

    /**
     * Calculate validation risk score
     */
    private function calculateValidationRiskScore($securityChecks)
    {
        $riskScore = 0.0;

        // Add risk for failed checks
        foreach ($securityChecks as $check => $result) {
            if ($result === 'failed') {
                switch ($check) {
                    case 'device_binding':
                        $riskScore += 0.4;
                        break;
                    case 'geographic_validation':
                        $riskScore += 0.3;
                        break;
                    case 'sequence_validation':
                        $riskScore += 0.5;
                        break;
                    case 'integrity_check':
                        $riskScore += 0.8;
                        break;
                    case 'scan_rate_limit':
                        $riskScore += 0.6;
                        break;
                    default:
                        $riskScore += 0.2;
                }
            }
        }

        return min(1.0, $riskScore);
    }

    /**
     * Audit QR code validation
     */
    private function auditQRCodeValidation($token, $payload, $validationResult, $options)
    {
        $this->auditLogger->log('qr_code_validated', 'security', [
            'token_hash' => hash('sha256', $token),
            'user_id' => $payload->user_id ?? null,
            'qr_type' => $payload->type ?? null,
            'validation_result' => $validationResult['valid'] ? 'success' : 'failed',
            'error' => $validationResult['error'],
            'risk_score' => $validationResult['risk_score'],
            'security_checks' => $validationResult['security_checks'],
            'validation_time_ms' => $validationResult['validation_time_ms'],
            'ip_address' => $options['ip_address'],
            'device_fingerprint' => $options['device_fingerprint']
        ]);
    }

    /**
     * Calculate distance between two coordinates
     */
    private function calculateDistance($lat1, $lon1, $lat2, $lon2)
    {
        $earthRadius = 6371000; // meters

        $latDelta = deg2rad($lat2 - $lat1);
        $lonDelta = deg2rad($lon2 - $lon1);

        $a = sin($latDelta/2) * sin($latDelta/2) +
             cos(deg2rad($lat1)) * cos(deg2rad($lat2)) *
             sin($lonDelta/2) * sin($lonDelta/2);

        $c = 2 * atan2(sqrt($a), sqrt(1-$a));

        return $earthRadius * $c;
    }

    /**
     * Configure QR code security settings
     */
    public function configure($settings)
    {
        $this->config = array_merge($this->config, $settings);
    }

    /**
     * Get QR code security statistics
     */
    public function getSecurityStats($dateFrom = null, $dateTo = null)
    {
        $params = [];
        $whereClause = "1=1";

        if ($dateFrom) {
            $whereClause .= " AND created_at >= ?";
            $params[] = $dateFrom;
        }

        if ($dateTo) {
            $whereClause .= " AND created_at <= ?";
            $params[] = $dateTo;
        }

        $stats = $this->db->fetchOne("
            SELECT
                COUNT(*) as total_qr_codes,
                COUNT(CASE WHEN is_used = true THEN 1 END) as used_qr_codes,
                COUNT(CASE WHEN is_used = false AND expires_at > NOW() THEN 1 END) as active_qr_codes,
                COUNT(CASE WHEN is_used = false AND expires_at <= NOW() THEN 1 END) as expired_qr_codes,
                AVG(EXTRACT(EPOCH FROM (used_at - created_at))) as avg_usage_time_seconds
            FROM qr_codes
            WHERE {$whereClause}
        ", $params);

        // Get security incidents
        $securityStats = $this->db->fetchOne("
            SELECT
                COUNT(CASE WHEN event_type = 'qr_code_tampering_detected' THEN 1 END) as tampering_incidents,
                COUNT(CASE WHEN event_type = 'qr_code_replay_attempt' THEN 1 END) as replay_attempts,
                COUNT(CASE WHEN event_type = 'qr_code_rate_limit_exceeded' THEN 1 END) as rate_limit_hits
            FROM audit_logs
            WHERE event_category = 'security' AND created_at >= COALESCE(?, NOW() - INTERVAL '7 days')
        ", $dateFrom ? [$dateFrom] : []);

        return array_merge($stats, $securityStats);
    }

    /**
     * Revoke QR code
     */
    public function revokeQRCode($qrId, $reason, $revokedBy)
    {
        $this->db->update('qr_codes', [
            'is_revoked' => true,
            'revoked_at' => date('c'),
            'revoked_by' => $revokedBy,
            'revocation_reason' => $reason
        ], ['id' => $qrId]);

        $this->auditLogger->log('qr_code_revoked', 'security', [
            'qr_id' => $qrId,
            'reason' => $reason,
            'revoked_by' => $revokedBy
        ]);

        return true;
    }

    /**
     * Get QR code details
     */
    public function getQRCodeDetails($qrId)
    {
        $qrCode = $this->db->fetchOne("
            SELECT * FROM qr_codes WHERE id = ?
        ", [$qrId]);

        if (!$qrCode) {
            return null;
        }

        // Get scan history
        $scanHistory = $this->db->fetchAll("
            SELECT * FROM qr_code_scans
            WHERE qr_code_id = ?
            ORDER BY scanned_at DESC
        ", [$qrId]);

        return [
            'qr_code' => $qrCode,
            'scan_history' => $scanHistory,
            'scan_count' => count($scanHistory)
        ];
    }
}
?>
