<?php
namespace TPT\Api\Controllers;

use TPT\Core\Request;
use TPT\Core\Response;
use TPT\Core\Database;
use TPT\Core\RBAC;

/**
 * Token Controller
 * Handles physical token management, smart cards, NFC tags, and QR code tokens
 */
class TokenController
{
    private $db;

    public function __construct($db, $auth)
    {
        $this->db = $db;
    }

    /**
     * Staff (system.admin) may issue, batch-create, print, analyse and tap tokens.
     */
    private function requireStaff(Request $request)
    {
        $uid = is_array($request->user) ? ($request->user['id'] ?? null) : null;
        if ($uid === null || !(new RBAC($this->db))->hasPermission($uid, 'system.admin')) {
            return Response::forbidden('Insufficient permissions');
        }
        return null;
    }

    /**
     * Staff, or the user who owns the token (for example, reporting their own card lost).
     */
    private function requireStaffOrOwner(Request $request, $tokenId)
    {
        $uid = is_array($request->user) ? ($request->user['id'] ?? null) : null;
        if ($uid === null) {
            return Response::forbidden('Insufficient permissions');
        }
        if ((new RBAC($this->db))->hasPermission($uid, 'system.admin')) {
            return null;
        }
        $token = $this->db->fetchOne('SELECT user_id FROM physical_tokens WHERE id = ?', [$tokenId]);
        if (!$token || $token['user_id'] === null || (string) $token['user_id'] !== (string) $uid) {
            return Response::forbidden('Insufficient permissions');
        }
        return null;
    }

    /**
     * Create a new physical token
     */
    public function createToken(Request $request)
    {
        if ($denied = $this->requireStaff($request)) {
            return $denied;
        }

        $validation = $request->validate([
            'token_type' => 'required|in:smart_card,nfc_tag,qr_code,printed_qr',
            'user_id' => 'uuid|exists:users,id',
            'group_id' => 'uuid|exists:groups,id',
            'token_format' => 'in:iso_14443_a,iso_14443_b,felica,mifare_classic,mifare_ultralight,ntag',
            'initial_balance' => 'numeric|min:0',
            'currency' => 'string|max:3',
            'valid_from' => 'date',
            'valid_until' => 'date',
            'max_daily_limit' => 'numeric|min:0',
            'max_transaction_limit' => 'numeric|min:0',
            'allowed_transport_types' => 'array',
            'metadata' => 'array'
        ]);

        if (!$validation) {
            return Response::validationError($request->errors());
        }

        try {
            $tokenData = [
                'token_type' => $request->input('token_type'),
                'user_id' => $request->input('user_id'),
                'group_id' => $request->input('group_id'),
                'token_uid' => $this->generateTokenUID($request->input('token_type')),
                'token_format' => $request->input('token_format', 'mifare_ultralight'),
                'status' => 'inactive',
                'initial_balance' => $request->input('initial_balance', 0),
                'current_balance' => $request->input('initial_balance', 0),
                'currency' => strtoupper($request->input('currency', 'USD')),
                'valid_from' => $request->input('valid_from', date('Y-m-d')),
                'valid_until' => $request->input('valid_until'),
                'max_daily_limit' => $request->input('max_daily_limit'),
                'max_transaction_limit' => $request->input('max_transaction_limit'),
                'daily_usage' => 0,
                'allowed_transport_types' => json_encode($request->input('allowed_transport_types', ['bus', 'train', 'ferry', 'tram'])),
                'metadata' => json_encode($request->input('metadata', [])),
                'created_at' => date('c'),
                'updated_at' => date('c')
            ];

            $tokenId = $this->db->insert('physical_tokens', $tokenData);

            // Generate QR code data for QR-based tokens
            if (in_array($request->input('token_type'), ['qr_code', 'printed_qr'])) {
                $qrData = $this->generateTokenQRData($tokenId, $tokenData);
                $this->db->update('physical_tokens', [
                    'qr_data' => json_encode($qrData),
                    'qr_code_url' => $this->generateQRCodeURL($tokenId)
                ], 'id = ?', [$tokenId]);
            }

            return Response::success([
                'token_id' => $tokenId,
                'token' => $tokenData,
                'activation_code' => $this->generateActivationCode($tokenId)
            ], 'Token created successfully', 201);

        } catch (\Exception $e) {
            return Response::error('Failed to create token: ' . $e->getMessage(), 500);
        }
    }

    /**
     * Activate a token
     */
    public function activateToken(Request $request, $tokenId)
    {
        $validation = $request->validate([
            'activation_code' => 'required|string',
            'device_fingerprint' => 'string',
            'ip_address' => 'string'
        ]);

        if (!$validation) {
            return Response::validationError($request->errors());
        }

        // An unknown or malformed token id gets the same answer as a wrong code, so the endpoint
        // does not reveal which token ids exist.
        $generic = 'Invalid or expired activation code';
        if (!preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', (string) $tokenId)) {
            return Response::error($generic, 400);
        }

        try {
            $state = $this->db->fetchOne(
                'SELECT (activation_locked_until > CURRENT_TIMESTAMP) AS locked FROM physical_tokens WHERE id = ?',
                [$tokenId]
            );
            if (!$state) {
                return Response::error($generic, 400);
            }
            // Checked before the code, so a correct guess during a lock is refused too
            if ($state['locked']) {
                return Response::error('Too many failed attempts. Try again in 15 minutes', 429);
            }

            // Verify activation code
            $activationCode = $request->input('activation_code');
            $storedCode = $this->db->fetchOne("
                SELECT activation_code FROM token_activation_codes
                WHERE token_id = ? AND activation_code = ? AND used = false
                AND expires_at > CURRENT_TIMESTAMP
            ", [$tokenId, $activationCode]);

            if (!$storedCode) {
                // One atomic statement: count the failure, and lock on the fifth in a row
                $this->db->execute("
                    UPDATE physical_tokens
                    SET activation_failures = activation_failures + 1,
                        activation_locked_until = CASE WHEN activation_failures + 1 >= 5
                            THEN CURRENT_TIMESTAMP + INTERVAL '15 minutes' ELSE activation_locked_until END
                    WHERE id = ?
                ", [$tokenId]);
                return Response::error($generic, 400);
            }

            // Update token status
            $this->db->update('physical_tokens', [
                'status' => 'active',
                'activation_failures' => 0,
                'activation_locked_until' => null,
                'activated_at' => date('c'),
                'activated_by_ip' => $request->input('ip_address'),
                'device_fingerprint' => $request->input('device_fingerprint'),
                'updated_at' => date('c')
            ], 'id = ?', [$tokenId]);

            // Mark activation code as used
            $this->db->update('token_activation_codes', [
                'used' => true,
                'used_at' => date('c')
            ], 'token_id = ? AND activation_code = ?', [$tokenId, $activationCode]);

            // Log activation
            $this->logTokenEvent($tokenId, 'activated', [
                'activation_code' => substr($activationCode, 0, 4) . '****',
                'ip_address' => $request->input('ip_address'),
                'device_fingerprint' => $request->input('device_fingerprint')
            ]);

            return Response::success([
                'token_id' => $tokenId,
                'status' => 'active',
                'activated_at' => date('c')
            ], 'Token activated successfully');

        } catch (\Exception $e) {
            return Response::error('Failed to activate token: ' . $e->getMessage(), 500);
        }
    }

    /**
     * Deactivate a token
     */
    public function deactivateToken(Request $request, $tokenId)
    {
        if ($denied = $this->requireStaffOrOwner($request, $tokenId)) {
            return $denied;
        }
        $validation = $request->validate([
            'reason' => 'required|in:lost,stolen,damaged,suspended,expired',
            'notes' => 'string'
        ]);

        if (!$validation) {
            return Response::validationError($request->errors());
        }

        try {
            $this->db->update('physical_tokens', [
                'status' => 'inactive',
                'deactivated_at' => date('c'),
                'deactivation_reason' => $request->input('reason'),
                'deactivation_notes' => $request->input('notes'),
                'updated_at' => date('c')
            ], 'id = ?', [$tokenId]);

            // Log deactivation
            $this->logTokenEvent($tokenId, 'deactivated', [
                'reason' => $request->input('reason'),
                'notes' => $request->input('notes')
            ]);

            return Response::success([
                'token_id' => $tokenId,
                'status' => 'inactive',
                'deactivated_at' => date('c')
            ], 'Token deactivated successfully');

        } catch (\Exception $e) {
            return Response::error('Failed to deactivate token: ' . $e->getMessage(), 500);
        }
    }

    /**
     * Process NFC tag read/write
     */
    public function processNFCTag(Request $request)
    {
        if ($denied = $this->requireStaff($request)) {
            return $denied;
        }
        $validation = $request->validate([
            'tag_uid' => 'required|string',
            'tag_format' => 'required|in:iso_14443_a,iso_14443_b,felica,mifare_classic,mifare_ultralight,ntag',
            'operation' => 'required|in:read,write,authenticate',
            'data' => 'array',
            'reader_id' => 'string',
            'location' => 'array'
        ]);

        if (!$validation) {
            return Response::validationError($request->errors());
        }

        try {
            $tagUid = $request->input('tag_uid');
            $operation = $request->input('operation');

            // Find token by UID
            $token = $this->db->fetchOne("
                SELECT * FROM physical_tokens
                WHERE token_uid = ? AND status = 'active'
            ", [$tagUid]);

            if (!$token) {
                // Log unknown tag access attempt
                $this->logSecurityEvent('unknown_nfc_tag', [
                    'tag_uid' => $tagUid,
                    'tag_format' => $request->input('tag_format'),
                    'reader_id' => $request->input('reader_id'),
                    'location' => $request->input('location')
                ]);
                return Response::error('Token not found or inactive', 404);
            }

            $result = [];

            switch ($operation) {
                case 'read':
                    $result = $this->handleNFCRead($token, $request->all());
                    break;
                case 'write':
                    $result = $this->handleNFCWrite($token, $request->all());
                    break;
                case 'authenticate':
                    $result = $this->handleNFCAuthentication($token, $request->all());
                    break;
            }

            // Log NFC operation
            $this->logTokenEvent($token['id'], 'nfc_' . $operation, [
                'reader_id' => $request->input('reader_id'),
                'location' => $request->input('location'),
                'result' => $result
            ]);

            return Response::success([
                'token_id' => $token['id'],
                'operation' => $operation,
                'result' => $result
            ], 'NFC operation completed successfully');

        } catch (\Exception $e) {
            return Response::error('Failed to process NFC tag: ' . $e->getMessage(), 500);
        }
    }

    /**
     * Generate printed QR code
     */
    public function generatePrintedQR(Request $request)
    {
        if ($denied = $this->requireStaff($request)) {
            return $denied;
        }
        $validation = $request->validate([
            'token_id' => 'required|uuid|exists:physical_tokens,id',
            'print_format' => 'in:standard,large,thermal',
            'include_balance' => 'boolean',
            'include_expiry' => 'boolean',
            'custom_message' => 'string|max:100'
        ]);

        if (!$validation) {
            return Response::validationError($request->errors());
        }

        try {
            $tokenId = $request->input('token_id');
            $token = $this->db->fetchOne("SELECT * FROM physical_tokens WHERE id = ?", [$tokenId]);

            if (!$token) {
                return Response::error('Token not found', 404);
            }

            // Generate QR code data
            $qrData = $this->generatePrintedQRData($token, $request->all());

            // Store print job
            $printJobId = $this->db->insert('token_print_jobs', [
                'token_id' => $tokenId,
                'print_format' => $request->input('print_format', 'standard'),
                'qr_data' => json_encode($qrData),
                'status' => 'pending',
                'requested_at' => date('c'),
                'metadata' => json_encode($request->all())
            ]);

            // Log print request
            $this->logTokenEvent($tokenId, 'print_requested', [
                'print_job_id' => $printJobId,
                'format' => $request->input('print_format')
            ]);

            return Response::success([
                'print_job_id' => $printJobId,
                'token_id' => $tokenId,
                'qr_data' => $qrData,
                'print_format' => $request->input('print_format', 'standard')
            ], 'Print job created successfully');

        } catch (\Exception $e) {
            return Response::error('Failed to generate printed QR: ' . $e->getMessage(), 500);
        }
    }

    /**
     * Bulk token operations
     */
    public function bulkCreateTokens(Request $request)
    {
        if ($denied = $this->requireStaff($request)) {
            return $denied;
        }
        $validation = $request->validate([
            'count' => 'required|integer|min:1|max:1000',
            'token_type' => 'required|in:smart_card,nfc_tag,qr_code,printed_qr',
            'user_id' => 'uuid|exists:users,id',
            'group_id' => 'uuid|exists:groups,id',
            'batch_name' => 'string|max:100',
            'initial_balance' => 'numeric|min:0',
            'currency' => 'string|max:3'
        ]);

        if (!$validation) {
            return Response::validationError($request->errors());
        }

        try {
            $count = $request->input('count');
            $batchId = $this->generateBatchId();
            $createdTokens = [];

            // Create batch record
            $this->db->insert('token_batches', [
                'batch_id' => $batchId,
                'batch_name' => $request->input('batch_name', 'Bulk Creation ' . date('Y-m-d H:i:s')),
                'token_type' => $request->input('token_type'),
                'total_count' => $count,
                'created_count' => 0,
                'status' => 'processing',
                'created_by' => $request->user['id'] ?? null,
                'created_at' => date('c')
            ]);

            // Create tokens in batch
            for ($i = 0; $i < $count; $i++) {
                $tokenData = [
                    'token_type' => $request->input('token_type'),
                    'user_id' => $request->input('user_id'),
                    'group_id' => $request->input('group_id'),
                    'token_uid' => $this->generateTokenUID($request->input('token_type')),
                    'batch_id' => $batchId,
                    'status' => 'inactive',
                    'initial_balance' => $request->input('initial_balance', 0),
                    'current_balance' => $request->input('initial_balance', 0),
                    'currency' => strtoupper($request->input('currency', 'USD')),
                    'created_at' => date('c'),
                    'updated_at' => date('c')
                ];

                $tokenId = $this->db->insert('physical_tokens', $tokenData);
                $createdTokens[] = $tokenId;

                // Generate activation code
                $activationCode = $this->generateActivationCode($tokenId);
            }

            // Update batch status
            $this->db->update('token_batches', [
                'created_count' => count($createdTokens),
                'status' => 'completed',
                'completed_at' => date('c')
            ], 'batch_id = ?', [$batchId]);

            return Response::success([
                'batch_id' => $batchId,
                'created_count' => count($createdTokens),
                'tokens' => $createdTokens
            ], 'Bulk token creation completed successfully');

        } catch (\Exception $e) {
            return Response::error('Failed to create bulk tokens: ' . $e->getMessage(), 500);
        }
    }

    /**
     * Report lost/stolen token
     */
    public function reportLostStolen(Request $request, $tokenId)
    {
        if ($denied = $this->requireStaffOrOwner($request, $tokenId)) {
            return $denied;
        }
        $validation = $request->validate([
            'report_type' => 'required|in:lost,stolen',
            'description' => 'required|string|max:500',
            'last_seen_location' => 'array',
            'contact_phone' => 'string',
            'police_report_number' => 'string'
        ]);

        if (!$validation) {
            return Response::validationError($request->errors());
        }

        try {
            // Update token status
            $this->db->update('physical_tokens', [
                'status' => 'suspended',
                'suspended_at' => date('c'),
                'suspension_reason' => $request->input('report_type'),
                'updated_at' => date('c')
            ], 'id = ?', [$tokenId]);

            // Create incident report
            $incidentId = $this->db->insert('token_incidents', [
                'token_id' => $tokenId,
                'incident_type' => $request->input('report_type'),
                'description' => $request->input('description'),
                'last_seen_location' => json_encode($request->input('last_seen_location', [])),
                'contact_phone' => $request->input('contact_phone'),
                'police_report_number' => $request->input('police_report_number'),
                'reported_by' => $request->user['id'] ?? null,
                'reported_at' => date('c'),
                'status' => 'investigating'
            ]);

            // Log security event
            $this->logSecurityEvent('token_' . $request->input('report_type'), [
                'token_id' => $tokenId,
                'incident_id' => $incidentId,
                'description' => $request->input('description')
            ]);

            return Response::success([
                'token_id' => $tokenId,
                'incident_id' => $incidentId,
                'status' => 'suspended'
            ], 'Lost/stolen token reported successfully');

        } catch (\Exception $e) {
            return Response::error('Failed to report lost/stolen token: ' . $e->getMessage(), 500);
        }
    }

    /**
     * Get token analytics
     */
    public function getTokenAnalytics(Request $request)
    {
        if ($denied = $this->requireStaff($request)) {
            return $denied;
        }
        try {
            $period = $request->input('period', '30d');
            $tokenType = $request->input('token_type');

            $query = "
                SELECT
                    COUNT(*) as total_tokens,
                    COUNT(CASE WHEN status = 'active' THEN 1 END) as active_tokens,
                    COUNT(CASE WHEN status = 'inactive' THEN 1 END) as inactive_tokens,
                    COUNT(CASE WHEN status = 'suspended' THEN 1 END) as suspended_tokens,
                    COUNT(CASE WHEN token_type = 'smart_card' THEN 1 END) as smart_card_tokens,
                    COUNT(CASE WHEN token_type = 'nfc_tag' THEN 1 END) as nfc_tokens,
                    COUNT(CASE WHEN token_type = 'qr_code' THEN 1 END) as qr_tokens,
                    COUNT(CASE WHEN token_type = 'printed_qr' THEN 1 END) as printed_qr_tokens,
                    AVG(current_balance) as avg_balance,
                    SUM(current_balance) as total_balance
                FROM physical_tokens
                WHERE created_at >= CURRENT_TIMESTAMP - INTERVAL '$period'
            ";

            if ($tokenType) {
                $query .= " AND token_type = ?";
                $analytics = $this->db->fetchOne($query, [$tokenType]);
            } else {
                $analytics = $this->db->fetchOne($query);
            }

            return Response::success([
                'period' => $period,
                'analytics' => $analytics
            ], 'Token analytics retrieved successfully');

        } catch (\Exception $e) {
            return Response::error('Failed to get token analytics: ' . $e->getMessage(), 500);
        }
    }

    /**
     * Generate token UID
     */
    private function generateTokenUID($tokenType)
    {
        $prefix = '';
        switch ($tokenType) {
            case 'smart_card':
                $prefix = 'SC';
                break;
            case 'nfc_tag':
                $prefix = 'NFC';
                break;
            case 'qr_code':
                $prefix = 'QR';
                break;
            case 'printed_qr':
                $prefix = 'PQ';
                break;
        }

        do {
            $uid = $prefix . strtoupper(substr(md5(uniqid(mt_rand(), true)), 0, 12));
            $exists = $this->db->fetchOne("SELECT id FROM physical_tokens WHERE token_uid = ?", [$uid]);
        } while ($exists);

        return $uid;
    }

    /**
     * Generate batch ID
     */
    private function generateBatchId()
    {
        return 'BATCH-' . date('Ymd') . '-' . strtoupper(substr(md5(uniqid()), 0, 8));
    }

    /**
     * Generate activation code
     */
    private function generateActivationCode($tokenId)
    {
        // 10 characters from a 32-symbol alphabet with no look-alikes (no 0/O, 1/I), drawn from a CSPRNG.
        $alphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
        $code = '';
        for ($i = 0; $i < 10; $i++) {
            $code .= $alphabet[random_int(0, strlen($alphabet) - 1)];
        }

        $this->db->insert('token_activation_codes', [
            'token_id' => $tokenId,
            'activation_code' => $code,
            'expires_at' => date('c', strtotime('+24 hours')),
            'created_at' => date('c')
        ]);

        return $code;
    }

    /**
     * Generate token QR data
     */
    private function generateTokenQRData($tokenId, $tokenData)
    {
        return [
            'token_id' => $tokenId,
            'token_uid' => $tokenData['token_uid'],
            'token_type' => $tokenData['token_type'],
            'user_id' => $tokenData['user_id'],
            'group_id' => $tokenData['group_id'],
            'balance' => $tokenData['current_balance'],
            'currency' => $tokenData['currency'],
            'valid_until' => $tokenData['valid_until'],
            'issued_at' => date('c'),
            'signature' => $this->generateQRSignature($tokenId, $tokenData)
        ];
    }

    /**
     * Generate QR code URL
     */
    private function generateQRCodeURL($tokenId)
    {
        return "/api/tokens/{$tokenId}/qr";
    }

    /**
     * Generate QR signature
     */
    private function generateQRSignature($tokenId, $tokenData)
    {
        $data = $tokenId . $tokenData['token_uid'] . $tokenData['current_balance'] . date('Y-m-d');
        return hash_hmac('sha256', $data, getenv('QR_SECRET_KEY') ?: 'default_secret');
    }

    /**
     * Generate printed QR data
     */
    private function generatePrintedQRData($token, $options)
    {
        $data = $this->generateTokenQRData($token['id'], $token);

        if ($options['include_balance'] ?? true) {
            $data['display_balance'] = number_format($token['current_balance'], 2) . ' ' . $token['currency'];
        }

        if ($options['include_expiry'] ?? true) {
            $data['display_expiry'] = $token['valid_until'] ? date('M j, Y', strtotime($token['valid_until'])) : 'No expiry';
        }

        if ($options['custom_message'] ?? null) {
            $data['custom_message'] = $options['custom_message'];
        }

        return $data;
    }

    /**
     * Handle NFC read operation
     */
    private function handleNFCRead($token, $requestData)
    {
        // Update last accessed
        $this->db->update('physical_tokens', [
            'last_accessed_at' => date('c'),
            'last_reader_id' => $requestData['reader_id'] ?? null,
            'updated_at' => date('c')
        ], 'id = ?', [$token['id']]);

        return [
            'token_uid' => $token['token_uid'],
            'balance' => $token['current_balance'],
            'currency' => $token['currency'],
            'status' => $token['status'],
            'valid_until' => $token['valid_until']
        ];
    }

    /**
     * Handle NFC write operation
     */
    private function handleNFCWrite($token, $requestData)
    {
        $data = $requestData['data'] ?? [];

        if (isset($data['balance'])) {
            $this->db->update('physical_tokens', [
                'current_balance' => $data['balance'],
                'updated_at' => date('c')
            ], 'id = ?', [$token['id']]);
        }

        return ['status' => 'written', 'fields_updated' => array_keys($data)];
    }

    /**
     * Handle NFC authentication
     */
    private function handleNFCAuthentication($token, $requestData)
    {
        $isValid = $this->verifyTokenAuthentication($token, $requestData);

        if ($isValid) {
            $this->db->update('physical_tokens', [
                'last_authenticated_at' => date('c'),
                'updated_at' => date('c')
            ], 'id = ?', [$token['id']]);
        }

        return [
            'authenticated' => $isValid,
            'token_id' => $token['id'],
            'timestamp' => date('c')
        ];
    }

    /**
     * Verify token authentication.
     *
     * Fails closed. A tag UID is public (anyone who reads the tag learns it), so
     * matching the UID alone proves nothing. Real verification needs a per-tag secret
     * (for example a challenge-response HMAC with a key stored encrypted per token),
     * and the schema has no such column yet. Until that exists, every authenticate
     * attempt is refused and logged.
     */
    private function verifyTokenAuthentication($token, $requestData)
    {
        $this->logSecurityEvent('nfc_authentication_unsupported', [
            'token_id' => $token['id'],
            'tag_uid' => $token['token_uid'] ?? null,
            'reason' => 'no per-token authentication secret is provisioned'
        ]);

        return false;
    }

    /**
     * Log token event
     */
    private function logTokenEvent($tokenId, $eventType, $details)
    {
        $this->db->insert('token_events', [
            'token_id' => $tokenId,
            'event_type' => $eventType,
            'details' => json_encode($details),
            'ip_address' => $_SERVER['REMOTE_ADDR'] ?? null,
            'user_agent' => $_SERVER['HTTP_USER_AGENT'] ?? null,
            'created_at' => date('c')
        ]);
    }

    /**
     * Log security event
     */
    private function logSecurityEvent($eventType, $details)
    {
        $this->db->insert('token_security_events', [
            'event_type' => $eventType,
            'details' => json_encode($details),
            'ip_address' => $_SERVER['REMOTE_ADDR'] ?? null,
            'user_agent' => $_SERVER['HTTP_USER_AGENT'] ?? null,
            'severity' => 'medium',
            'detected_at' => date('c')
        ]);
    }
}
?>
