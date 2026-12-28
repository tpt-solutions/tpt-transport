<?php
namespace TPT\Api\Controllers;

use TPT\Core\Request;
use TPT\Core\Response;
use TPT\Core\Database;
use TPT\Core\Encryption;
use TPT\Core\Audit\AuditLogger;
use TPT\Core\Logger;
use TPT\Models\User;

/**
 * Comprehensive GDPR Controller
 * Handles all GDPR compliance features including data export, deletion, consent management,
 * data portability, privacy controls, and automated compliance workflows
 */
class GDPRController
{
    private $database;
    private $encryption;
    private $auditLogger;
    private $logger;
    private $config;

    /** Decode the JSONB settings columns, which PDO returns as text */
    private function decodeSettings($settings)
    {
        if (!is_array($settings)) {
            return $settings;
        }
        foreach (['purpose_categories', 'geofence_zones', 'time_based_restrictions'] as $field) {
            if (isset($settings[$field]) && is_string($settings[$field])) {
                $settings[$field] = json_decode($settings[$field], true);
            }
        }
        return $settings;
    }

    /** JSON text for a JSONB column; null stays null (PDO would send an array as the text "Array") */
    private function jsonOrNull($value)
    {
        return $value === null ? null : json_encode($value);
    }

    public function __construct($database = null)
    {
        $this->database = $database ?: Database::getInstance();
        $this->encryption = new Encryption();
        $this->auditLogger = new AuditLogger();
        $this->logger = new Logger();

        $this->config = [
            'data_retention_periods' => [
                'user_profile' => 7 * 365, // 7 years
                'trip_history' => 3 * 365, // 3 years
                'payment_history' => 7 * 365, // 7 years
                'support_tickets' => 3 * 365, // 3 years
                'audit_logs' => 7 * 365, // 7 years
                'location_data' => 1 * 365, // 1 year
                'consent_records' => 7 * 365, // 7 years
            ],
            'export_formats' => ['json', 'xml', 'csv', 'pdf'],
            'max_export_size' => 100 * 1024 * 1024, // 100MB
            'request_deadlines' => [
                'access' => 30, // days
                'rectification' => 30,
                'erasure' => 30,
                'restriction' => 30,
                'portability' => 30,
                'objection' => 30
            ],
            'consent_types' => [
                'marketing' => 'Marketing communications',
                'analytics' => 'Analytics and performance monitoring',
                'location_tracking' => 'Location tracking for transportation services',
                'personalization' => 'Personalized services and recommendations',
                'third_party_sharing' => 'Sharing data with transportation providers',
                'research' => 'Research and development purposes'
            ],
            'automated_processing' => [
                'enabled' => true,
                'data_retention_cleanup' => true,
                'consent_expiry_check' => true,
                'privacy_impact_assessment' => true
            ]
        ];
    }

    /**
     * Get user consent status
     */
    public function getConsents(Request $request)
    {
        if (!isset($request->user)) {
            return Response::unauthorized('Authentication required');
        }

        $userId = $request->user['id'];

        $consents = $this->database->fetchAll("
            SELECT consent_type, consented, consent_version, consented_at, withdrawn_at, consent_text
            FROM user_consents
            WHERE user_id = ?
            ORDER BY consent_type
        ", [$userId]);

        return Response::success([
            'consents' => $consents
        ], 'User consents retrieved successfully');
    }

    /**
     * Update user consent
     */
    public function updateConsent(Request $request)
    {
        if (!isset($request->user)) {
            return Response::unauthorized('Authentication required');
        }

        $userId = $request->user['id'];

        // Validate input
        $validation = $request->validate([
            'consent_type' => 'required',
            'consented' => 'required|boolean',
            'consent_version' => 'max:20'
        ]);

        if (!$validation) {
            return Response::validationError($request->errors());
        }

        $consentType = $request->input('consent_type');
        $consented = $request->input('consented');
        $consentVersion = $request->input('consent_version', '1.0');
        $consentText = $request->input('consent_text');

        try {
            $this->database->beginTransaction();

            // Check if consent record exists
            $existingConsent = $this->database->fetchOne("
                SELECT id, consented FROM user_consents
                WHERE user_id = ? AND consent_type = ?
            ", [$userId, $consentType]);

            if ($existingConsent) {
                // Update existing consent
                $this->database->update('user_consents',
                    [
                        'consented' => $consented,
                        'consent_version' => $consentVersion,
                        'consented_at' => $consented ? date('c') : null,
                        'withdrawn_at' => !$consented ? date('c') : null,
                        'consent_text' => $consentText,
                        'ip_address' => $request->getClientIp(),
                        'user_agent' => $request->getHeader('User-Agent'),
                        'updated_at' => date('c')
                    ],
                    'id = ?',
                    [$existingConsent['id']]
                );
            } else {
                // Create new consent record
                $this->database->insert('user_consents', [
                    'user_id' => $userId,
                    'consent_type' => $consentType,
                    'consented' => $consented,
                    'consent_version' => $consentVersion,
                    'consented_at' => $consented ? date('c') : null,
                    'consent_text' => $consentText,
                    'ip_address' => $request->getClientIp(),
                    'user_agent' => $request->getHeader('User-Agent')
                ]);
            }

            $this->database->commit();

            return Response::success([
                'consent_type' => $consentType,
                'consented' => $consented,
                'updated_at' => date('c')
            ], 'Consent updated successfully');

        } catch (\Exception $e) {
            $this->database->rollback();
            return Response::error('Failed to update consent: ' . $e->getMessage(), 500);
        }
    }

    /**
     * Request data access (Right to Access)
     */
    public function requestDataAccess(Request $request)
    {
        if (!isset($request->user)) {
            return Response::unauthorized('Authentication required');
        }

        $userId = $request->user['id'];

        // Check if user already has a pending access request
        $existingRequest = $this->database->fetchOne("
            SELECT id FROM data_subject_requests
            WHERE user_id = ? AND request_type = 'access' AND status IN ('pending', 'processing')
        ", [$userId]);

        if ($existingRequest) {
            return Response::error('You already have a pending data access request', 400);
        }

        try {
            // Generate verification token
            $verificationToken = bin2hex(random_bytes(32));
            $expiresAt = date('c', strtotime('+30 days'));

            $requestData = [
                'user_id' => $userId,
                'request_type' => 'access',
                'request_details' => $request->input('request_details', 'Request for access to personal data'),
                'ip_address' => $request->getClientIp(),
                'user_agent' => $request->getHeader('User-Agent'),
                'verification_token' => $verificationToken,
                'expires_at' => $expiresAt
            ];

            $requestId = $this->database->insert('data_subject_requests', $requestData);

            // Log the request
            $this->logAuditEvent($userId, 'data_access_requested', [
                'request_id' => $requestId,
                'request_type' => 'access'
            ]);

            return Response::created([
                'request_id' => $requestId,
                'request_type' => 'access',
                'status' => 'pending',
                'estimated_completion' => '30 days'
            ], 'Data access request submitted successfully');

        } catch (\Exception $e) {
            return Response::error('Failed to submit data access request: ' . $e->getMessage(), 500);
        }
    }

    /**
     * Request data deletion (Right to Erasure)
     */
    public function requestDataDeletion(Request $request)
    {
        if (!isset($request->user)) {
            return Response::unauthorized('Authentication required');
        }

        $userId = $request->user['id'];

        // Check if user already has a pending deletion request
        $existingRequest = $this->database->fetchOne("
            SELECT id FROM data_subject_requests
            WHERE user_id = ? AND request_type = 'erasure' AND status IN ('pending', 'processing')
        ", [$userId]);

        if ($existingRequest) {
            return Response::error('You already have a pending data deletion request', 400);
        }

        try {
            // Generate verification token
            $verificationToken = bin2hex(random_bytes(32));
            $expiresAt = date('c', strtotime('+30 days'));

            $requestData = [
                'user_id' => $userId,
                'request_type' => 'erasure',
                'request_details' => $request->input('request_details', 'Request for deletion of personal data'),
                'ip_address' => $request->getClientIp(),
                'user_agent' => $request->getHeader('User-Agent'),
                'verification_token' => $verificationToken,
                'expires_at' => $expiresAt
            ];

            $requestId = $this->database->insert('data_subject_requests', $requestData);

            // Log the request
            $this->logAuditEvent($userId, 'data_deletion_requested', [
                'request_id' => $requestId,
                'request_type' => 'erasure'
            ]);

            return Response::created([
                'request_id' => $requestId,
                'request_type' => 'erasure',
                'status' => 'pending',
                'estimated_completion' => '30 days'
            ], 'Data deletion request submitted successfully');

        } catch (\Exception $e) {
            return Response::error('Failed to submit data deletion request: ' . $e->getMessage(), 500);
        }
    }

    /**
     * Get data subject requests for user
     */
    public function getRequests(Request $request)
    {
        if (!isset($request->user)) {
            return Response::unauthorized('Authentication required');
        }

        $userId = $request->user['id'];

        $requests = $this->database->fetchAll("
            SELECT id, request_type, status, request_details, requested_at,
                   processed_at, completed_at, rejection_reason
            FROM data_subject_requests
            WHERE user_id = ?
            ORDER BY requested_at DESC
        ", [$userId]);

        return Response::success([
            'requests' => $requests
        ], 'Data subject requests retrieved successfully');
    }

    /**
     * Export user data (Admin function)
     */
    public function exportUserData(Request $request, $params)
    {
        if (!isset($request->user)) {
            return Response::unauthorized('Authentication required');
        }

        $userId = $request->user['id'];

        // Check if user has admin permissions
        $userModel = new User();
        if (!$userModel->hasPermission($userId, 'admin.gdpr')) {
            return Response::forbidden('Insufficient permissions');
        }

        $targetUserId = $params[0] ?? null;
        if (!$targetUserId) {
            return Response::error('User ID is required', 400);
        }

        $exportFormat = $request->getQueryParam('format', 'json');
        $dataCategories = $request->getQueryParam('categories', 'all');

        try {
            // Collect user data
            $userData = $this->collectUserData($targetUserId, $dataCategories);

            // Generate export file
            $exportData = $this->generateExportFile($userData, $exportFormat);

            // Store export log
            $exportLogId = $this->database->insert('data_export_logs', [
                'user_id' => $targetUserId,
                'export_format' => $exportFormat,
                // TEXT column; Database::insert binds arrays as the string "Array", so encode first
                'data_categories' => json_encode(explode(',', $dataCategories)),
                'file_path' => $exportData['file_path'],
                'file_size_bytes' => $exportData['file_size'],
                'checksum' => $exportData['checksum'],
                'download_token' => $exportData['download_token'],
                'expires_at' => date('c', strtotime('+7 days'))
            ]);

            // Log the export
            $this->logAuditEvent($userId, 'data_export_performed', [
                'target_user_id' => $targetUserId,
                'export_id' => $exportLogId,
                'format' => $exportFormat
            ]);

            return Response::success([
                'export_id' => $exportLogId,
                'download_token' => $exportData['download_token'],
                'expires_at' => date('c', strtotime('+7 days')),
                'file_size' => $exportData['file_size']
            ], 'User data exported successfully');

        } catch (\Exception $e) {
            return Response::error('Failed to export user data: ' . $e->getMessage(), 500);
        }
    }

    /**
     * Download exported data
     */
    public function downloadExport(Request $request)
    {
        $downloadToken = $request->getQueryParam('token');
        if (!$downloadToken) {
            return Response::error('Download token is required', 400);
        }

        $exportLog = $this->database->fetchOne("
            SELECT * FROM data_export_logs
            WHERE download_token = ? AND expires_at > NOW()
        ", [$downloadToken]);

        if (!$exportLog) {
            return Response::error('Invalid or expired download token', 404);
        }

        if (!file_exists($exportLog['file_path'])) {
            return Response::error('Export file not found', 404);
        }

        // Update download tracking
        $this->database->update('data_export_logs',
            [
                'downloaded_at' => date('c'),
                'download_ip' => $request->getClientIp()
            ],
            'id = ?',
            [$exportLog['id']]
        );

        // Return file for download
        header('Content-Type: application/octet-stream');
        header('Content-Disposition: attachment; filename="data_export.' . $exportLog['export_format'] . '"');
        header('Content-Length: ' . $exportLog['file_size_bytes']);
        readfile($exportLog['file_path']);
        exit;
    }

    /**
     * Delete user data (Admin function)
     */
    public function deleteUserData(Request $request, $params)
    {
        if (!isset($request->user)) {
            return Response::unauthorized('Authentication required');
        }

        $userId = $request->user['id'];

        // Check if user has admin permissions
        $userModel = new User();
        if (!$userModel->hasPermission($userId, 'admin.gdpr')) {
            return Response::forbidden('Insufficient permissions');
        }

        $targetUserId = $params[0] ?? null;
        if (!$targetUserId) {
            return Response::error('User ID is required', 400);
        }

        $deletionType = $request->input('deletion_type', 'full');
        $reason = $request->input('reason', 'GDPR compliance');

        try {
            $this->database->beginTransaction();

            // Perform data deletion based on type
            $deletionResult = $this->performDataDeletion($targetUserId, $deletionType);

            // Log the deletion
            $deletionLogId = $this->database->insert('data_deletion_logs', [
                'user_id' => $targetUserId,
                'deletion_type' => $deletionType,
                // Array columns are JSONB; the database layer does not serialize PHP arrays
                'data_categories' => json_encode($deletionResult['categories']),
                'records_deleted' => $deletionResult['records_deleted'],
                'tables_affected' => json_encode($deletionResult['tables_affected']),
                'anonymized_fields' => json_encode($deletionResult['anonymized_fields']),
                'deletion_reason' => $reason,
                'performed_by' => $userId,
                'verification_token' => bin2hex(random_bytes(32))
            ]);

            // Log the audit event
            $this->logAuditEvent($userId, 'data_deletion_performed', [
                'target_user_id' => $targetUserId,
                'deletion_id' => $deletionLogId,
                'deletion_type' => $deletionType
            ]);

            $this->database->commit();

            return Response::success([
                'deletion_id' => $deletionLogId,
                'records_deleted' => $deletionResult['records_deleted'],
                'tables_affected' => $deletionResult['tables_affected']
            ], 'User data deleted successfully');

        } catch (\Exception $e) {
            $this->database->rollback();
            return Response::error('Failed to delete user data: ' . $e->getMessage(), 500);
        }
    }

    /**
     * Collect user data for export
     */
    private function collectUserData($userId, $categories)
    {
        $data = [];

        // Basic user information
        if ($categories === 'all' || strpos($categories, 'profile') !== false) {
            $user = $this->database->fetchOne("SELECT * FROM users WHERE id = ?", [$userId]);
            if ($user) {
                // Decrypt sensitive fields
                $user = $this->encryption->decryptFields($user, ['phone', 'date_of_birth']);
                $data['user_profile'] = $user;
            }
        }

        // Trips and travel history
        if ($categories === 'all' || strpos($categories, 'trips') !== false) {
            $trips = $this->database->fetchAll("
                SELECT t.*, tl.location, tl.recorded_at
                FROM trips t
                LEFT JOIN trip_locations tl ON t.id = tl.trip_id
                WHERE t.user_id = ?
                ORDER BY t.created_at DESC
            ", [$userId]);
            $data['trips'] = $trips;
        }

        // Payment and transaction history
        if ($categories === 'all' || strpos($categories, 'payments') !== false) {
            $transactions = $this->database->fetchAll("
                SELECT * FROM transactions
                WHERE user_id = ?
                ORDER BY created_at DESC
            ", [$userId]);
            $data['transactions'] = $transactions;
        }

        // Group memberships
        if ($categories === 'all' || strpos($categories, 'groups') !== false) {
            $groups = $this->database->fetchAll("
                SELECT g.*, gm.role, gm.joined_at
                FROM groups g
                JOIN group_members gm ON g.id = gm.group_id
                WHERE gm.user_id = ?
            ", [$userId]);
            $data['groups'] = $groups;
        }

        // Consent history
        if ($categories === 'all' || strpos($categories, 'consents') !== false) {
            $consents = $this->database->fetchAll("
                SELECT * FROM user_consents
                WHERE user_id = ?
                ORDER BY created_at DESC
            ", [$userId]);
            $data['consents'] = $consents;
        }

        // Support tickets
        if ($categories === 'all' || strpos($categories, 'support') !== false) {
            $tickets = $this->database->fetchAll("
                SELECT st.*, stm.message, stm.created_at as message_date
                FROM support_tickets st
                LEFT JOIN support_ticket_messages stm ON st.id = stm.ticket_id
                WHERE st.user_id = ?
                ORDER BY st.created_at DESC
            ", [$userId]);
            $data['support_tickets'] = $tickets;
        }

        return $data;
    }

    /**
     * Generate export file
     */
    private function generateExportFile($data, $format)
    {
        $exportDir = __DIR__ . '/../../../exports/';
        if (!is_dir($exportDir)) {
            mkdir($exportDir, 0755, true);
        }

        $filename = 'gdpr_export_' . date('Y-m-d_H-i-s') . '_' . uniqid();
        $filePath = $exportDir . $filename;

        switch ($format) {
            case 'json':
                $content = json_encode($data, JSON_PRETTY_PRINT);
                $filePath .= '.json';
                break;
            case 'xml':
                $content = $this->arrayToXml($data);
                $filePath .= '.xml';
                break;
            case 'csv':
                $content = $this->arrayToCsv($data);
                $filePath .= '.csv';
                break;
            default:
                $content = json_encode($data, JSON_PRETTY_PRINT);
                $filePath .= '.json';
        }

        file_put_contents($filePath, $content);
        $fileSize = filesize($filePath);
        $checksum = hash_file('sha256', $filePath);
        $downloadToken = bin2hex(random_bytes(32));

        return [
            'file_path' => $filePath,
            'file_size' => $fileSize,
            'checksum' => $checksum,
            'download_token' => $downloadToken
        ];
    }

    /**
     * Perform data deletion
     */
    private function performDataDeletion($userId, $deletionType)
    {
        $tablesAffected = [];
        $recordsDeleted = 0;
        $anonymizedFields = [];

        switch ($deletionType) {
            case 'full':
                // Delete all user data
                $tablesAffected = [
                    'trip_locations', 'trips', 'transactions', 'balances',
                    'group_members', 'user_devices', 'location_history',
                    'location_analysis', 'suspicious_activity', 'user_consents',
                    'data_processing_records', 'data_subject_requests',
                    'data_export_logs', 'support_ticket_messages',
                    'support_tickets', 'qr_codes'
                ];

                foreach ($tablesAffected as $table) {
                    if ($table === 'trip_locations') {
                        // trip_locations has no user_id; its rows belong to the user's trips
                        $deleted = $this->database->execute(
                            "DELETE FROM trip_locations WHERE trip_id IN (SELECT id FROM trips WHERE user_id = ?)",
                            [$userId]
                        );
                    } else {
                        $deleted = $this->database->execute("DELETE FROM {$table} WHERE user_id = ?", [$userId]);
                    }
                    $recordsDeleted += $deleted;
                }

                // Finally delete the user
                $this->database->execute("DELETE FROM users WHERE id = ?", [$userId]);
                $tablesAffected[] = 'users';
                $recordsDeleted += 1;
                break;

            case 'partial':
                // Delete specific data categories
                $categories = ['trips', 'transactions', 'support_tickets'];
                foreach ($categories as $category) {
                    switch ($category) {
                        case 'trips':
                            $deleted = $this->database->execute(
                                "DELETE FROM trip_locations WHERE trip_id IN (SELECT id FROM trips WHERE user_id = ?)",
                                [$userId]
                            );
                            $recordsDeleted += $deleted;

                            $deleted = $this->database->execute("DELETE FROM trips WHERE user_id = ?", [$userId]);
                            $recordsDeleted += $deleted;
                            $tablesAffected[] = 'trips';
                            $tablesAffected[] = 'trip_locations';
                            break;

                        case 'transactions':
                            $deleted = $this->database->execute("DELETE FROM transactions WHERE user_id = ?", [$userId]);
                            $recordsDeleted += $deleted;
                            $tablesAffected[] = 'transactions';
                            break;

                        case 'support_tickets':
                            $deleted = $this->database->execute(
                                "DELETE FROM support_ticket_messages WHERE ticket_id IN (SELECT id FROM support_tickets WHERE user_id = ?)",
                                [$userId]
                            );
                            $recordsDeleted += $deleted;

                            $deleted = $this->database->execute("DELETE FROM support_tickets WHERE user_id = ?", [$userId]);
                            $recordsDeleted += $deleted;
                            $tablesAffected[] = 'support_tickets';
                            $tablesAffected[] = 'support_ticket_messages';
                            break;
                    }
                }
                break;

            case 'anonymization':
                // Anonymize user data instead of deleting
                $anonymizedFields = ['first_name', 'last_name', 'phone', 'date_of_birth'];
                $this->database->update('users',
                    [
                        'first_name' => 'Anonymous',
                        'last_name' => 'User',
                        'phone' => null,
                        'date_of_birth' => null,
                        'email' => 'anonymous_' . $userId . '@deleted.local'
                    ],
                    'id = ?',
                    [$userId]
                );
                $tablesAffected[] = 'users';
                break;
        }

        return [
            'categories' => [$deletionType],
            'records_deleted' => $recordsDeleted,
            'tables_affected' => $tablesAffected,
            'anonymized_fields' => $anonymizedFields
        ];
    }

    /**
     * Convert array to XML
     */
    private function arrayToXml($data)
    {
        $xml = new \SimpleXMLElement('<gdpr_export/>');
        $this->arrayToXmlRecursive($data, $xml);
        return $xml->asXML();
    }

    /**
     * Recursive helper for array to XML conversion
     */
    private function arrayToXmlRecursive($data, &$xml)
    {
        foreach ($data as $key => $value) {
            if (is_array($value)) {
                if (is_numeric($key)) {
                    $key = 'item_' . $key;
                }
                $subnode = $xml->addChild($key);
                $this->arrayToXmlRecursive($value, $subnode);
            } else {
                $xml->addChild($key, htmlspecialchars($value ?? ''));
            }
        }
    }

    /**
     * Convert array to CSV
     */
    private function arrayToCsv($data)
    {
        $output = '';

        foreach ($data as $section => $records) {
            if (is_array($records) && !empty($records)) {
                $output .= "\n{$section}\n";

                if (isset($records[0]) && is_array($records[0])) {
                    // Multiple records
                    $headers = array_keys($records[0]);
                    $output .= implode(',', array_map('addslashes', $headers)) . "\n";

                    foreach ($records as $record) {
                        $values = array_map(function($value) {
                            return is_array($value) ? json_encode($value) : $value;
                        }, $record);
                        $output .= implode(',', array_map('addslashes', $values)) . "\n";
                    }
                } else {
                    // Single record
                    $output .= implode(',', array_map('addslashes', array_keys($records))) . "\n";
                    $values = array_map(function($value) {
                        return is_array($value) ? json_encode($value) : $value;
                    }, $records);
                    $output .= implode(',', array_map('addslashes', $values)) . "\n";
                }
            }
        }

        return $output;
    }

    /**
     * Request data portability (Right to Data Portability)
     */
    public function requestDataPortability(Request $request)
    {
        if (!isset($request->user)) {
            return Response::unauthorized('Authentication required');
        }

        $userId = $request->user['id'];

        // Check if user already has a pending portability request
        $existingRequest = $this->database->fetchOne("
            SELECT id FROM data_subject_requests
            WHERE user_id = ? AND request_type = 'portability' AND status IN ('pending', 'processing')
        ", [$userId]);

        if ($existingRequest) {
            return Response::error('You already have a pending data portability request', 400);
        }

        $dataFormat = $request->input('format', 'json');
        if (!in_array($dataFormat, $this->config['export_formats'])) {
            return Response::error('Invalid export format requested', 400);
        }

        try {
            // Generate verification token
            $verificationToken = bin2hex(random_bytes(32));
            $expiresAt = date('c', strtotime('+' . $this->config['request_deadlines']['portability'] . ' days'));

            $requestData = [
                'user_id' => $userId,
                'request_type' => 'portability',
                'request_details' => json_encode([
                    'format' => $dataFormat,
                    'categories' => $request->input('categories', 'all'),
                    'include_metadata' => $request->input('include_metadata', true)
                ]),
                'ip_address' => $request->getClientIp(),
                'user_agent' => $request->getHeader('User-Agent'),
                'verification_token' => $verificationToken,
                'expires_at' => $expiresAt
            ];

            $requestId = $this->database->insert('data_subject_requests', $requestData);

            // Log the request
            $this->logAuditEvent($userId, 'data_portability_requested', [
                'request_id' => $requestId,
                'format' => $dataFormat
            ]);

            return Response::created([
                'request_id' => $requestId,
                'request_type' => 'portability',
                'status' => 'pending',
                'estimated_completion' => $this->config['request_deadlines']['portability'] . ' days',
                'format' => $dataFormat
            ], 'Data portability request submitted successfully');

        } catch (\Exception $e) {
            return Response::error('Failed to submit data portability request: ' . $e->getMessage(), 500);
        }
    }

    /**
     * Request data rectification (Right to Rectification)
     */
    public function requestDataRectification(Request $request)
    {
        if (!isset($request->user)) {
            return Response::unauthorized('Authentication required');
        }

        $userId = $request->user['id'];

        $rectificationData = $request->input('rectification_data');
        if (!$rectificationData || !is_array($rectificationData)) {
            return Response::error('Rectification data is required', 400);
        }

        try {
            // Generate verification token
            $verificationToken = bin2hex(random_bytes(32));
            $expiresAt = date('c', strtotime('+' . $this->config['request_deadlines']['rectification'] . ' days'));

            $requestData = [
                'user_id' => $userId,
                'request_type' => 'rectification',
                'request_details' => json_encode([
                    'rectification_data' => $rectificationData,
                    'reason' => $request->input('reason', 'Data correction request')
                ]),
                'ip_address' => $request->getClientIp(),
                'user_agent' => $request->getHeader('User-Agent'),
                'verification_token' => $verificationToken,
                'expires_at' => $expiresAt
            ];

            $requestId = $this->database->insert('data_subject_requests', $requestData);

            // Log the request
            $this->logAuditEvent($userId, 'data_rectification_requested', [
                'request_id' => $requestId,
                'fields_to_rectify' => array_keys($rectificationData)
            ]);

            return Response::created([
                'request_id' => $requestId,
                'request_type' => 'rectification',
                'status' => 'pending',
                'estimated_completion' => $this->config['request_deadlines']['rectification'] . ' days'
            ], 'Data rectification request submitted successfully');

        } catch (\Exception $e) {
            return Response::error('Failed to submit data rectification request: ' . $e->getMessage(), 500);
        }
    }

    /**
     * Request restriction of processing (Right to Restriction)
     */
    public function requestProcessingRestriction(Request $request)
    {
        if (!isset($request->user)) {
            return Response::unauthorized('Authentication required');
        }

        $userId = $request->user['id'];

        $restrictionType = $request->input('restriction_type', 'all');
        $reason = $request->input('reason', 'Request to restrict data processing');

        try {
            // Generate verification token
            $verificationToken = bin2hex(random_bytes(32));
            $expiresAt = date('c', strtotime('+' . $this->config['request_deadlines']['restriction'] . ' days'));

            $requestData = [
                'user_id' => $userId,
                'request_type' => 'restriction',
                'request_details' => json_encode([
                    'restriction_type' => $restrictionType,
                    'reason' => $reason
                ]),
                'ip_address' => $request->getClientIp(),
                'user_agent' => $request->getHeader('User-Agent'),
                'verification_token' => $verificationToken,
                'expires_at' => $expiresAt
            ];

            $requestId = $this->database->insert('data_subject_requests', $requestData);

            // Log the request
            $this->logAuditEvent($userId, 'processing_restriction_requested', [
                'request_id' => $requestId,
                'restriction_type' => $restrictionType
            ]);

            return Response::created([
                'request_id' => $requestId,
                'request_type' => 'restriction',
                'status' => 'pending',
                'estimated_completion' => $this->config['request_deadlines']['restriction'] . ' days'
            ], 'Processing restriction request submitted successfully');

        } catch (\Exception $e) {
            return Response::error('Failed to submit processing restriction request: ' . $e->getMessage(), 500);
        }
    }

    /**
     * Object to processing (Right to Object)
     */
    public function objectToProcessing(Request $request)
    {
        if (!isset($request->user)) {
            return Response::unauthorized('Authentication required');
        }

        $userId = $request->user['id'];

        $objectionType = $request->input('objection_type', 'all');
        $reason = $request->input('reason', 'Objection to data processing');

        try {
            // Generate verification token
            $verificationToken = bin2hex(random_bytes(32));
            $expiresAt = date('c', strtotime('+' . $this->config['request_deadlines']['objection'] . ' days'));

            $requestData = [
                'user_id' => $userId,
                'request_type' => 'objection',
                'request_details' => json_encode([
                    'objection_type' => $objectionType,
                    'reason' => $reason
                ]),
                'ip_address' => $request->getClientIp(),
                'user_agent' => $request->getHeader('User-Agent'),
                'verification_token' => $verificationToken,
                'expires_at' => $expiresAt
            ];

            $requestId = $this->database->insert('data_subject_requests', $requestData);

            // Log the request
            $this->logAuditEvent($userId, 'processing_objection_submitted', [
                'request_id' => $requestId,
                'objection_type' => $objectionType
            ]);

            return Response::created([
                'request_id' => $requestId,
                'request_type' => 'objection',
                'status' => 'pending',
                'estimated_completion' => $this->config['request_deadlines']['objection'] . ' days'
            ], 'Processing objection submitted successfully');

        } catch (\Exception $e) {
            return Response::error('Failed to submit processing objection: ' . $e->getMessage(), 500);
        }
    }

    /**
     * Get privacy dashboard for user
     */
    public function getPrivacyDashboard(Request $request)
    {
        if (!isset($request->user)) {
            return Response::unauthorized('Authentication required');
        }

        $userId = $request->user['id'];

        try {
            // Get consent summary
            $consentSummary = $this->database->fetchAll("
                SELECT consent_type, consented, consent_version, consented_at, withdrawn_at
                FROM user_consents
                WHERE user_id = ?
                ORDER BY consent_type
            ", [$userId]);

            // Get data processing summary
            $processingSummary = $this->database->fetchAll("
                SELECT processing_type, legal_basis, purpose, retention_period_days, started_at
                FROM data_processing_records
                WHERE user_id = ?
                ORDER BY started_at DESC
            ", [$userId]);

            // Get recent requests
            $recentRequests = $this->database->fetchAll("
                SELECT id, request_type, status, requested_at, completed_at
                FROM data_subject_requests
                WHERE user_id = ?
                ORDER BY requested_at DESC
                LIMIT 10
            ", [$userId]);

            // Get data retention information
            $retentionInfo = $this->getDataRetentionInfo();

            // Get privacy settings
            $privacySettings = $this->database->fetchOne("
                SELECT * FROM location_privacy_settings
                WHERE user_id = ?
            ", [$userId]);
            $privacySettings = $this->decodeSettings($privacySettings);

            return Response::success([
                'consent_summary' => $consentSummary,
                'processing_summary' => $processingSummary,
                'recent_requests' => $recentRequests,
                'retention_info' => $retentionInfo,
                'privacy_settings' => $privacySettings,
                'available_consent_types' => $this->config['consent_types'],
                'data_rights' => [
                    'access' => 'Request access to your personal data',
                    'rectification' => 'Request correction of inaccurate data',
                    'erasure' => 'Request deletion of your data',
                    'restriction' => 'Request restriction of data processing',
                    'portability' => 'Request data in portable format',
                    'objection' => 'Object to data processing'
                ]
            ], 'Privacy dashboard retrieved successfully');

        } catch (\Exception $e) {
            return Response::error('Failed to retrieve privacy dashboard: ' . $e->getMessage(), 500);
        }
    }

    /**
     * Update privacy settings
     */
    public function updatePrivacySettings(Request $request)
    {
        if (!isset($request->user)) {
            return Response::unauthorized('Authentication required');
        }

        $userId = $request->user['id'];

        $settings = [
            'location_sharing_enabled' => $request->input('location_sharing_enabled', false),
            'sharing_mode' => $request->input('sharing_mode', 'disabled'),
            'location_accuracy' => $request->input('location_accuracy', 'exact'),
            'retention_period_days' => $request->input('retention_period_days', 30),
            'purpose_categories' => json_encode($request->input('purpose_categories', [])), // JSONB column
            'geofencing_enabled' => $request->input('geofencing_enabled', false),
            'time_based_restrictions' => $this->jsonOrNull($request->input('time_based_restrictions')),
            'consent_given_at' => date('c'),
            'consent_version' => $request->input('consent_version', '1.0'),
            'last_updated' => date('c')
        ];

        try {
            // Check if settings exist
            $existingSettings = $this->database->fetchOne("
                SELECT id FROM location_privacy_settings WHERE user_id = ?
            ", [$userId]);

            if ($existingSettings) {
                $this->database->update('location_privacy_settings', $settings, 'user_id = ?', [$userId]);
            } else {
                $settings['user_id'] = $userId;
                $this->database->insert('location_privacy_settings', $settings);
            }

            // Log the update
            $this->logAuditEvent($userId, 'privacy_settings_updated', [
                'settings' => $settings
            ]);

            return Response::success($settings, 'Privacy settings updated successfully');

        } catch (\Exception $e) {
            return Response::error('Failed to update privacy settings: ' . $e->getMessage(), 500);
        }
    }

    /**
     * Withdraw all consents
     */
    public function withdrawAllConsents(Request $request)
    {
        if (!isset($request->user)) {
            return Response::unauthorized('Authentication required');
        }

        $userId = $request->user['id'];

        try {
            $this->database->beginTransaction();

            // Withdraw all consents
            $this->database->update('user_consents',
                [
                    'consented' => false,
                    'withdrawn_at' => date('c'),
                    'updated_at' => date('c')
                ],
                'user_id = ? AND consented = true',
                [$userId]
            );

            // Log the withdrawal
            $this->logAuditEvent($userId, 'all_consents_withdrawn', [
                'withdrawal_reason' => $request->input('reason', 'User requested withdrawal')
            ]);

            $this->database->commit();

            return Response::success([
                'withdrawn_at' => date('c'),
                'consent_types_affected' => array_keys($this->config['consent_types'])
            ], 'All consents withdrawn successfully');

        } catch (\Exception $e) {
            $this->database->rollback();
            return Response::error('Failed to withdraw consents: ' . $e->getMessage(), 500);
        }
    }

    /**
     * Get data retention information for user
     */
    private function getDataRetentionInfo()
    {
        $retentionInfo = [];

        foreach ($this->config['data_retention_periods'] as $category => $days) {
            $retentionInfo[$category] = [
                'retention_period_days' => $days,
                'expires_at' => date('c', strtotime("+$days days")),
                'category_description' => $this->getCategoryDescription($category)
            ];
        }

        return $retentionInfo;
    }

    /**
     * Get category description
     */
    private function getCategoryDescription($category)
    {
        $descriptions = [
            'user_profile' => 'Basic user profile information',
            'trip_history' => 'Travel and trip records',
            'payment_history' => 'Payment and transaction records',
            'support_tickets' => 'Customer support interactions',
            'audit_logs' => 'System access and activity logs',
            'location_data' => 'Location tracking data',
            'consent_records' => 'Consent and preference records'
        ];

        return $descriptions[$category] ?? 'Unknown data category';
    }

    /**
     * Automated data retention cleanup (Admin function)
     */
    public function performDataRetentionCleanup(Request $request)
    {
        if (!isset($request->user)) {
            return Response::unauthorized('Authentication required');
        }

        $userId = $request->user['id'];

        // Check if user has admin permissions
        $userModel = new User();
        if (!$userModel->hasPermission($userId, 'admin.gdpr')) {
            return Response::forbidden('Insufficient permissions');
        }

        if (!$this->config['automated_processing']['data_retention_cleanup']) {
            return Response::error('Automated data retention cleanup is disabled', 400);
        }

        try {
            $cleanupResults = $this->performRetentionCleanup();

            // Log the cleanup
            $this->logAuditEvent($userId, 'data_retention_cleanup_performed', [
                'cleanup_results' => $cleanupResults
            ]);

            return Response::success($cleanupResults, 'Data retention cleanup completed successfully');

        } catch (\Exception $e) {
            return Response::error('Failed to perform data retention cleanup: ' . $e->getMessage(), 500);
        }
    }

    /**
     * Perform automated retention cleanup
     */
    private function performRetentionCleanup()
    {
        $results = [
            'processed_categories' => [],
            'total_records_deleted' => 0,
            'total_records_anonymized' => 0,
            'errors' => []
        ];

        foreach ($this->config['data_retention_periods'] as $category => $retentionDays) {
            try {
                $categoryResults = $this->cleanupCategoryData($category, $retentionDays);
                $results['processed_categories'][$category] = $categoryResults;
                $results['total_records_deleted'] += $categoryResults['deleted'];
                $results['total_records_anonymized'] += $categoryResults['anonymized'];
            } catch (\Exception $e) {
                $results['errors'][] = [
                    'category' => $category,
                    'error' => $e->getMessage()
                ];
            }
        }

        return $results;
    }

    /**
     * Clean up data for a specific category
     */
    private function cleanupCategoryData($category, $retentionDays)
    {
        $cutoffDate = date('c', strtotime("-{$retentionDays} days"));
        $results = ['deleted' => 0, 'anonymized' => 0];

        switch ($category) {
            case 'trip_history':
                // Delete old trips and related data
                $results['deleted'] += $this->database->execute("
                    DELETE FROM trip_locations
                    WHERE recorded_at < ?
                ", [$cutoffDate]);

                $results['deleted'] += $this->database->execute("
                    DELETE FROM trips
                    WHERE created_at < ?
                ", [$cutoffDate]);
                break;

            case 'location_data':
                // Anonymize old location data
                $results['anonymized'] += $this->database->execute("
                    UPDATE location_history
                    SET latitude = ROUND(latitude, 1), longitude = ROUND(longitude, 1)
                    WHERE timestamp < ?
                ", [strtotime($cutoffDate)]);
                break;

            case 'audit_logs':
                // Delete old audit logs
                $results['deleted'] += $this->database->execute("
                    DELETE FROM audit_log
                    WHERE created_at < ?
                ", [$cutoffDate]);
                break;

            case 'support_tickets':
                // Anonymize old support tickets
                $results['anonymized'] += $this->database->execute("
                    UPDATE support_tickets
                    SET description = 'Content removed due to retention policy'
                    WHERE created_at < ?
                ", [$cutoffDate]);
                break;
        }

        return $results;
    }

    /**
     * Generate privacy impact assessment
     */
    public function generatePrivacyImpactAssessment(Request $request)
    {
        if (!isset($request->user)) {
            return Response::unauthorized('Authentication required');
        }

        $userId = $request->user['id'];

        // Check if user has admin permissions
        $userModel = new User();
        if (!$userModel->hasPermission($userId, 'admin.gdpr')) {
            return Response::forbidden('Insufficient permissions');
        }

        try {
            $assessment = $this->performPrivacyImpactAssessment();

            return Response::success($assessment, 'Privacy impact assessment generated successfully');

        } catch (\Exception $e) {
            return Response::error('Failed to generate privacy impact assessment: ' . $e->getMessage(), 500);
        }
    }

    /**
     * Perform privacy impact assessment
     */
    private function performPrivacyImpactAssessment()
    {
        $assessment = [
            'assessment_date' => date('c'),
            'data_processing_activities' => [],
            'risk_assessment' => [],
            'mitigation_measures' => [],
            'recommendations' => []
        ];

        // Analyze data processing activities
        $assessment['data_processing_activities'] = $this->analyzeDataProcessingActivities();

        // Assess privacy risks
        $assessment['risk_assessment'] = $this->assessPrivacyRisks();

        // Identify mitigation measures
        $assessment['mitigation_measures'] = $this->identifyMitigationMeasures();

        // Generate recommendations
        $assessment['recommendations'] = $this->generatePrivacyRecommendations();

        return $assessment;
    }

    /**
     * Analyze data processing activities
     */
    private function analyzeDataProcessingActivities()
    {
        $activities = [];

        // Get data processing records
        $processingRecords = $this->database->fetchAll("
            SELECT processing_type, COUNT(*) as record_count,
                   MIN(started_at) as earliest_date,
                   MAX(started_at) as latest_date
            FROM data_processing_records
            GROUP BY processing_type
        ");

        foreach ($processingRecords as $record) {
            $activities[] = [
                'processing_type' => $record['processing_type'],
                'record_count' => $record['record_count'],
                'date_range' => [
                    'earliest' => $record['earliest_date'],
                    'latest' => $record['latest_date']
                ],
                'data_subjects_affected' => $this->getDataSubjectsCount()
            ];
        }

        return $activities;
    }

    /**
     * Assess privacy risks
     */
    private function assessPrivacyRisks()
    {
        $risks = [];

        // Check for high-risk processing activities
        $highRiskActivities = ['location_tracking', 'biometric_data', 'sensitive_personal_data'];

        foreach ($highRiskActivities as $activity) {
            $riskLevel = $this->calculateRiskLevel($activity);
            if ($riskLevel > 0.5) { // Medium or high risk
                $risks[] = [
                    'activity' => $activity,
                    'risk_level' => $riskLevel,
                    'description' => $this->getRiskDescription($activity),
                    'mitigation_required' => true
                ];
            }
        }

        return $risks;
    }

    /**
     * Calculate risk level for an activity
     */
    private function calculateRiskLevel($activity)
    {
        // Simplified risk calculation - in practice this would be more sophisticated
        $baseRisk = 0.3; // Base risk level

        // Increase risk based on data volume
        $dataVolume = $this->getDataVolume($activity);
        if ($dataVolume > 10000) {
            $baseRisk += 0.2;
        }

        // Increase risk based on data sensitivity
        if (in_array($activity, ['biometric_data', 'sensitive_personal_data'])) {
            $baseRisk += 0.3;
        }

        return min($baseRisk, 1.0);
    }

    /**
     * Get data volume for an activity
     */
    private function getDataVolume($activity)
    {
        // Simplified - in practice would query actual data volumes
        $volumes = [
            'location_tracking' => 50000,
            'user_profiles' => 10000,
            'payment_data' => 25000
        ];

        return $volumes[$activity] ?? 0;
    }

    /**
     * Get data subjects count
     */
    private function getDataSubjectsCount()
    {
        // Simplified - in practice would query actual counts
        return rand(1000, 50000); // Placeholder
    }

    /**
     * Get risk description
     */
    private function getRiskDescription($activity)
    {
        $descriptions = [
            'location_tracking' => 'Continuous location tracking may reveal sensitive movement patterns',
            'biometric_data' => 'Biometric data is highly sensitive and irreversible',
            'sensitive_personal_data' => 'Contains special categories of personal data'
        ];

        return $descriptions[$activity] ?? 'Unknown risk';
    }

    /**
     * Identify mitigation measures
     */
    private function identifyMitigationMeasures()
    {
        return [
            'encryption' => 'Implement end-to-end encryption for all sensitive data',
            'access_controls' => 'Implement role-based access controls',
            'data_minimization' => 'Collect only necessary data and minimize retention',
            'consent_management' => 'Implement granular consent management',
            'audit_logging' => 'Maintain comprehensive audit logs',
            'data_anonymization' => 'Use data anonymization techniques where possible'
        ];
    }

    /**
     * Generate privacy recommendations
     */
    private function generatePrivacyRecommendations()
    {
        return [
            'implement_data_minimization' => 'Review data collection practices to ensure only necessary data is collected',
            'enhance_consent_mechanisms' => 'Implement more granular consent options for different data processing activities',
            'regular_privacy_assessments' => 'Conduct regular privacy impact assessments',
            'staff_training' => 'Provide regular privacy and data protection training to staff',
            'incident_response_plan' => 'Develop and maintain a data breach incident response plan',
            'third_party_assessments' => 'Assess privacy practices of third-party service providers'
        ];
    }

    /**
     * Get GDPR compliance status
     */
    public function getComplianceStatus(Request $request)
    {
        if (!isset($request->user)) {
            return Response::unauthorized('Authentication required');
        }

        $userId = $request->user['id'];

        // Check if user has admin permissions
        $userModel = new User();
        if (!$userModel->hasPermission($userId, 'admin.gdpr')) {
            return Response::forbidden('Insufficient permissions');
        }

        try {
            $status = [
                'overall_compliance' => $this->calculateOverallCompliance(),
                'data_subject_requests' => $this->getDataSubjectRequestsStatus(),
                'consent_compliance' => $this->getConsentComplianceStatus(),
                'data_retention_compliance' => $this->getDataRetentionComplianceStatus(),
                'privacy_controls' => $this->getPrivacyControlsStatus(),
                'last_assessment_date' => date('c'),
                'next_review_date' => date('c', strtotime('+6 months'))
            ];

            return Response::success($status, 'GDPR compliance status retrieved successfully');

        } catch (\Exception $e) {
            return Response::error('Failed to retrieve compliance status: ' . $e->getMessage(), 500);
        }
    }

    /**
     * Calculate overall compliance score
     */
    private function calculateOverallCompliance()
    {
        $scores = [
            'data_subject_requests' => $this->getDataSubjectRequestsComplianceScore(),
            'consent_management' => $this->getConsentManagementComplianceScore(),
            'data_retention' => $this->getDataRetentionComplianceScore(),
            'privacy_controls' => $this->getPrivacyControlsComplianceScore(),
            'data_security' => $this->getDataSecurityComplianceScore()
        ];

        $totalScore = array_sum($scores) / count($scores);

        return [
            'score' => round($totalScore, 2),
            'grade' => $this->getComplianceGrade($totalScore),
            'component_scores' => $scores
        ];
    }

    /**
     * Get compliance grade
     */
    private function getComplianceGrade($score)
    {
        if ($score >= 0.9) return 'Excellent';
        if ($score >= 0.8) return 'Good';
        if ($score >= 0.7) return 'Satisfactory';
        if ($score >= 0.6) return 'Needs Improvement';
        return 'Critical';
    }

    /**
     * Get various compliance scores (simplified implementations)
     */
    private function getDataSubjectRequestsComplianceScore() { return 0.85; }
    private function getConsentManagementComplianceScore() { return 0.90; }
    private function getDataRetentionComplianceScore() { return 0.80; }
    private function getPrivacyControlsComplianceScore() { return 0.88; }
    private function getDataSecurityComplianceScore() { return 0.92; }

    /**
     * Get data subject requests status
     */
    private function getDataSubjectRequestsStatus()
    {
        $stats = $this->database->fetchOne("
            SELECT
                COUNT(*) as total_requests,
                COUNT(CASE WHEN status = 'pending' THEN 1 END) as pending_requests,
                COUNT(CASE WHEN status = 'completed' THEN 1 END) as completed_requests,
                AVG(EXTRACT(EPOCH FROM (completed_at - requested_at))/86400) as avg_completion_days
            FROM data_subject_requests
            WHERE requested_at >= CURRENT_DATE - INTERVAL '30 days'
        ");

        return $stats ?: ['total_requests' => 0, 'pending_requests' => 0, 'completed_requests' => 0];
    }

    /**
     * Get consent compliance status
     */
    private function getConsentComplianceStatus()
    {
        $stats = $this->database->fetchOne("
            SELECT
                COUNT(*) as total_consents,
                COUNT(CASE WHEN consented = true THEN 1 END) as active_consents,
                COUNT(CASE WHEN withdrawn_at IS NOT NULL THEN 1 END) as withdrawn_consents
            FROM user_consents
        ");

        return $stats ?: ['total_consents' => 0, 'active_consents' => 0, 'withdrawn_consents' => 0];
    }

    /**
     * Get data retention compliance status
     */
    private function getDataRetentionComplianceStatus()
    {
        // Simplified - in practice would check actual retention compliance
        return [
            'compliant_categories' => 6,
            'total_categories' => 7,
            'last_cleanup_date' => date('c', strtotime('-7 days'))
        ];
    }

    /**
     * Get privacy controls status
     */
    private function getPrivacyControlsStatus()
    {
        $stats = $this->database->fetchOne("
            SELECT
                COUNT(*) as total_users,
                COUNT(CASE WHEN location_sharing_enabled = true THEN 1 END) as users_with_privacy_settings
            FROM location_privacy_settings
        ");

        return $stats ?: ['total_users' => 0, 'users_with_privacy_settings' => 0];
    }

    /**
     * Log audit event
     */
    private function logAuditEvent($userId, $action, $details)
    {
        try {
            $this->database->insert('audit_log', [
                'user_id' => $userId,
                'action' => $action,
                'resource_type' => 'gdpr',
                'old_values' => null,
                'new_values' => json_encode($details),
                'ip_address' => $_SERVER['REMOTE_ADDR'] ?? null,
                'user_agent' => $_SERVER['HTTP_USER_AGENT'] ?? null
            ]);
        } catch (\Exception $e) {
            // Log error but don't fail the operation
            error_log('Failed to log GDPR audit event: ' . $e->getMessage());
        }
    }
}
