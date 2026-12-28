<?php
namespace TPT\Core\Audit;

use TPT\Core\Database;
use TPT\Core\Logger;

/**
 * Compliance Manager for GDPR, CCPA, and other regulations
 * Handles data subject requests, consent management, and compliance reporting
 */
class ComplianceManager
{
    private $db;
    private $logger;
    private $auditLogger;
    private $config;

    public function __construct()
    {
        $this->db = Database::getInstance();
        $this->logger = new Logger();
        $this->auditLogger = new AuditLogger();

        $this->config = [
            'gdpr_enabled' => true,
            'ccpa_enabled' => true,
            'data_retention_days' => 2555, // 7 years
            'consent_retention_days' => 2555, // 7 years
            'auto_delete_after_request' => true,
            'notification_email' => 'privacy@tpt-transport.com',
            'data_controller' => 'TPT Transport Ltd',
            'legal_basis_options' => [
                'consent', 'contract', 'legitimate_interest', 'legal_obligation',
                'public_task', 'vital_interest'
            ],
            'processing_purposes' => [
                'account_management', 'payment_processing', 'trip_tracking',
                'location_services', 'marketing', 'analytics', 'support',
                'legal_compliance', 'fraud_prevention'
            ]
        ];
    }

    /**
     * Handle GDPR data access request
     */
    public function handleDataAccessRequest($userId, $requestDetails = '')
    {
        // Create data subject request record
        $requestId = $this->createDataSubjectRequest($userId, 'access', $requestDetails);

        // Log the request
        $this->auditLogger->logDataAccess(
            $userId,
            $userId,
            'all_personal_data',
            'export',
            [
                'request_id' => $requestId,
                'legal_basis' => 'data_subject_right',
                'access_reason' => 'user_request',
                'compliance_flags' => ['gdpr']
            ]
        );

        // Gather all user data
        $userData = $this->gatherUserData($userId);

        // Create data export record
        $exportId = $this->createDataExport($userId, $requestId, $userData);

        // Update request status
        $this->updateDataSubjectRequest($requestId, 'processing');

        return [
            'request_id' => $requestId,
            'export_id' => $exportId,
            'estimated_completion' => date('c', strtotime('+24 hours'))
        ];
    }

    /**
     * Handle GDPR data rectification request
     */
    public function handleDataRectificationRequest($userId, $rectificationData, $requestDetails = '')
    {
        $requestId = $this->createDataSubjectRequest($userId, 'rectification', $requestDetails);

        // Log the rectification request
        $this->auditLogger->log('data_rectification_request', 'data_access', [
            'user_id' => $userId,
            'resource_type' => 'user_data',
            'resource_id' => $userId,
            'action' => 'rectification',
            'new_values' => $rectificationData,
            'is_compliance_event' => true,
            'compliance_flags' => ['gdpr'],
            'metadata' => [
                'request_id' => $requestId,
                'rectification_fields' => array_keys($rectificationData)
            ]
        ]);

        // Apply the rectification
        $this->applyDataRectification($userId, $rectificationData);

        // Update request status
        $this->updateDataSubjectRequest($requestId, 'completed');

        return ['request_id' => $requestId];
    }

    /**
     * Handle GDPR data erasure request (Right to be Forgotten)
     */
    public function handleDataErasureRequest($userId, $requestDetails = '')
    {
        $requestId = $this->createDataSubjectRequest($userId, 'erasure', $requestDetails);

        // Check for legal grounds to refuse erasure
        $canErase = $this->canEraseUserData($userId);

        if (!$canErase['allowed']) {
            $this->updateDataSubjectRequest($requestId, 'rejected', $canErase['reason']);
            return [
                'request_id' => $requestId,
                'status' => 'rejected',
                'reason' => $canErase['reason']
            ];
        }

        // Log the erasure request
        $this->auditLogger->log('data_erasure_request', 'data_access', [
            'user_id' => $userId,
            'resource_type' => 'user_data',
            'resource_id' => $userId,
            'action' => 'erasure',
            'is_compliance_event' => true,
            'compliance_flags' => ['gdpr'],
            'metadata' => [
                'request_id' => $requestId,
                'erasure_reason' => $requestDetails
            ]
        ]);

        // Perform data erasure
        $erasureResult = $this->performDataErasure($userId, $requestId);

        // Update request status
        $this->updateDataSubjectRequest($requestId, 'completed');

        return [
            'request_id' => $requestId,
            'erasure_result' => $erasureResult
        ];
    }

    /**
     * Handle GDPR data portability request
     */
    public function handleDataPortabilityRequest($userId, $requestDetails = '')
    {
        $requestId = $this->createDataSubjectRequest($userId, 'portability', $requestDetails);

        // Gather user data in portable format
        $portableData = $this->gatherPortableUserData($userId);

        // Create data export record
        $exportId = $this->createDataExport($userId, $requestId, $portableData, 'portability');

        // Log the portability request
        $this->auditLogger->log('data_portability_request', 'data_access', [
            'user_id' => $userId,
            'resource_type' => 'user_data',
            'resource_id' => $userId,
            'action' => 'export',
            'is_compliance_event' => true,
            'compliance_flags' => ['gdpr'],
            'metadata' => [
                'request_id' => $requestId,
                'export_id' => $exportId,
                'portable_format' => 'json'
            ]
        ]);

        $this->updateDataSubjectRequest($requestId, 'completed');

        return [
            'request_id' => $requestId,
            'export_id' => $exportId
        ];
    }

    /**
     * Handle GDPR restriction of processing request
     */
    public function handleProcessingRestrictionRequest($userId, $restrictionType, $requestDetails = '')
    {
        $requestId = $this->createDataSubjectRequest($userId, 'restriction', $requestDetails);

        // Apply processing restriction
        $this->applyProcessingRestriction($userId, $restrictionType);

        // Log the restriction request
        $this->auditLogger->log('processing_restriction_request', 'data_access', [
            'user_id' => $userId,
            'resource_type' => 'user_data',
            'resource_id' => $userId,
            'action' => 'restriction',
            'is_compliance_event' => true,
            'compliance_flags' => ['gdpr'],
            'metadata' => [
                'request_id' => $requestId,
                'restriction_type' => $restrictionType
            ]
        ]);

        $this->updateDataSubjectRequest($requestId, 'completed');

        return ['request_id' => $requestId];
    }

    /**
     * Handle GDPR objection request
     */
    public function handleObjectionRequest($userId, $objectionType, $requestDetails = '')
    {
        $requestId = $this->createDataSubjectRequest($userId, 'objection', $requestDetails);

        // Process the objection
        $this->processObjection($userId, $objectionType);

        // Log the objection
        $this->auditLogger->log('objection_request', 'data_access', [
            'user_id' => $userId,
            'resource_type' => 'user_data',
            'resource_id' => $userId,
            'action' => 'objection',
            'is_compliance_event' => true,
            'compliance_flags' => ['gdpr'],
            'metadata' => [
                'request_id' => $requestId,
                'objection_type' => $objectionType
            ]
        ]);

        $this->updateDataSubjectRequest($requestId, 'completed');

        return ['request_id' => $requestId];
    }

    /**
     * Handle CCPA data access request
     */
    public function handleCCPADataRequest($userId, $requestType, $requestDetails = '')
    {
        $requestId = $this->createDataSubjectRequest($userId, $requestType, $requestDetails, 'ccpa');

        // Log CCPA request
        $this->auditLogger->log('ccpa_data_request', 'data_access', [
            'user_id' => $userId,
            'resource_type' => 'user_data',
            'resource_id' => $userId,
            'action' => $requestType,
            'is_compliance_event' => true,
            'compliance_flags' => ['ccpa'],
            'metadata' => [
                'request_id' => $requestId,
                'ccpa_request_type' => $requestType
            ]
        ]);

        if ($requestType === 'access') {
            $userData = $this->gatherUserData($userId);
            $exportId = $this->createDataExport($userId, $requestId, $userData, 'ccpa');
            return ['request_id' => $requestId, 'export_id' => $exportId];
        }

        $this->updateDataSubjectRequest($requestId, 'completed');
        return ['request_id' => $requestId];
    }

    /**
     * Create data subject request record
     */
    private function createDataSubjectRequest($userId, $requestType, $details, $regulation = 'gdpr')
    {
        $requestId = $this->db->insert('data_subject_requests', [
            'user_id' => $userId,
            'request_type' => $requestType,
            'request_details' => $details,
            'verification_token' => bin2hex(random_bytes(32)),
            'expires_at' => date('c', strtotime('+30 days')),
            'created_at' => date('c'),
            'updated_at' => date('c')
        ]);

        return $requestId;
    }

    /**
     * Update data subject request status
     */
    private function updateDataSubjectRequest($requestId, $status, $rejectionReason = null)
    {
        $updateData = [
            'status' => $status,
            'updated_at' => date('c')
        ];

        if ($status === 'completed') {
            $updateData['completed_at'] = date('c');
        }

        if ($status === 'rejected' && $rejectionReason) {
            $updateData['rejection_reason'] = $rejectionReason;
        }

        $this->db->update('data_subject_requests', $updateData, ['id' => $requestId]);
    }

    /**
     * Gather all user data for export
     */
    private function gatherUserData($userId)
    {
        $data = [];

        // User profile
        $profile = $this->db->fetchOne(
            "SELECT id, email, first_name, last_name, phone, date_of_birth, profile_image_url, is_active, email_verified, phone_verified, created_at, updated_at, last_login_at FROM users WHERE id = ?",
            [$userId]
        );
        // phone and date_of_birth are stored encrypted; export the plaintext
        $data['user_profile'] = $profile
            ? (new \TPT\Core\Encryption())->decryptFields($profile, ['phone', 'date_of_birth'])
            : $profile;

        // User trips
        $data['trips'] = $this->db->fetchAll(
            "SELECT id, route_id, start_location, end_location, start_time, end_time, distance_km, fare_amount, status, created_at FROM trips WHERE user_id = ?",
            [$userId]
        );

        // User balances and transactions
        $data['balances'] = $this->db->fetchAll(
            "SELECT id, currency, amount, created_at FROM balances WHERE user_id = ?",
            [$userId]
        );

        $data['transactions'] = $this->db->fetchAll(
            "SELECT id, type, amount, currency, status, description, created_at FROM transactions WHERE user_id = ?",
            [$userId]
        );

        // User consents
        $data['consents'] = $this->db->fetchAll(
            "SELECT consent_type, consented, consent_version, consented_at, withdrawn_at FROM user_consents WHERE user_id = ?",
            [$userId]
        );

        // Location data (anonymized)
        $data['location_history'] = $this->db->fetchAll(
            "SELECT ST_AsText(location) as location, accuracy, timestamp, created_at FROM trip_locations WHERE trip_id IN (SELECT id FROM trips WHERE user_id = ?) AND is_crowdsourced = false",
            [$userId]
        );

        return $data;
    }

    /**
     * Gather user data in portable format
     */
    private function gatherPortableUserData($userId)
    {
        $data = $this->gatherUserData($userId);

        // Convert to more portable format
        return [
            'data_controller' => $this->config['data_controller'],
            'data_subject_id' => $userId,
            'export_date' => date('c'),
            'data_portability_format' => 'GDPR Article 20',
            'data' => $data
        ];
    }

    /**
     * Create data export record
     */
    private function createDataExport($userId, $requestId, $data, $exportType = 'access')
    {
        $jsonData = json_encode($data, JSON_PRETTY_PRINT);
        $checksum = hash('sha256', $jsonData);

        $exportId = $this->db->insert('data_export_logs', [
            'user_id' => $userId,
            'request_id' => $requestId,
            'export_format' => 'json',
            'data_categories' => array_keys($data),
            'file_path' => "/exports/user_{$userId}_export_" . date('Y-m-d_H-i-s') . '.json',
            'file_size_bytes' => strlen($jsonData),
            'checksum' => $checksum,
            'download_token' => bin2hex(random_bytes(32)),
            'expires_at' => date('c', strtotime('+30 days')),
            'created_at' => date('c')
        ]);

        // In a real implementation, you would save the file to storage
        // file_put_contents($filePath, $jsonData);

        return $exportId;
    }

    /**
     * Check if user data can be erased
     */
    private function canEraseUserData($userId)
    {
        // Check for legal obligations that prevent erasure
        $activeTransactions = $this->db->fetchOne(
            "SELECT COUNT(*) as count FROM transactions WHERE user_id = ? AND status IN ('pending', 'processing')",
            [$userId]
        );

        if ($activeTransactions['count'] > 0) {
            return [
                'allowed' => false,
                'reason' => 'Active financial transactions prevent data erasure'
            ];
        }

        // Check for ongoing legal disputes
        $legalHold = $this->db->fetchOne(
            "SELECT COUNT(*) as count FROM data_processing_records WHERE user_id = ? AND legal_basis = 'legal_obligation'",
            [$userId]
        );

        if ($legalHold['count'] > 0) {
            return [
                'allowed' => false,
                'reason' => 'Legal obligations prevent data erasure'
            ];
        }

        return ['allowed' => true];
    }

    /**
     * Perform data erasure
     */
    private function performDataErasure($userId, $requestId)
    {
        $erasureResult = [
            'user_id' => $userId,
            'erasure_date' => date('c'),
            'tables_affected' => [],
            'records_deleted' => 0,
            'records_anonymized' => 0
        ];

        // Define erasure strategy for each table
        $erasureStrategy = [
            'users' => 'anonymize', // Keep record but anonymize
            'trips' => 'anonymize',
            'trip_locations' => 'delete',
            'balances' => 'delete',
            'transactions' => 'anonymize',
            'user_consents' => 'delete',
            'location_history' => 'delete',
            'user_devices' => 'delete',
            'suspicious_activity' => 'delete'
        ];

        foreach ($erasureStrategy as $table => $method) {
            try {
                if ($method === 'delete') {
                    $deleted = $this->deleteUserDataFromTable($table, $userId);
                    $erasureResult['records_deleted'] += $deleted;
                } elseif ($method === 'anonymize') {
                    $anonymized = $this->anonymizeUserDataInTable($table, $userId);
                    $erasureResult['records_anonymized'] += $anonymized;
                }

                $erasureResult['tables_affected'][] = $table;

            } catch (\Exception $e) {
                $this->logger->error("Failed to erase data from {$table}: " . $e->getMessage());
            }
        }

        // Log the erasure
        $this->db->insert('data_deletion_logs', [
            'user_id' => $userId,
            'request_id' => $requestId,
            'deletion_type' => 'full',
            'data_categories' => json_encode(array_keys($erasureStrategy)),
            'records_deleted' => $erasureResult['records_deleted'],
            'tables_affected' => json_encode($erasureResult['tables_affected']),
            'anonymized_fields' => json_encode(['email', 'first_name', 'last_name', 'phone']),
            'performed_by' => null, // System automated
            'performed_at' => date('c'),
            'created_at' => date('c')
        ]);

        return $erasureResult;
    }

    /**
     * Delete user data from table
     */
    private function deleteUserDataFromTable($table, $userId)
    {
        $userField = $this->getUserFieldForTable($table);
        if (!$userField) return 0;

        $result = $this->db->execute(
            "DELETE FROM {$table} WHERE {$userField} = ?",
            [$userId]
        );

        return $result;
    }

    /**
     * Anonymize user data in table
     */
    private function anonymizeUserDataInTable($table, $userId)
    {
        $userField = $this->getUserFieldForTable($table);
        if (!$userField) return 0;

        $anonymizationFields = $this->getAnonymizationFieldsForTable($table);

        if (empty($anonymizationFields)) {
            return 0;
        }

        $setClause = [];
        $params = [];

        foreach ($anonymizationFields as $field => $value) {
            $setClause[] = "{$field} = ?";
            $params[] = $value;
        }

        $params[] = $userId;
        $result = $this->db->execute(
            "UPDATE {$table} SET " . implode(', ', $setClause) . " WHERE {$userField} = ?",
            $params
        );

        return $result;
    }

    /**
     * Get user field name for table
     */
    private function getUserFieldForTable($table)
    {
        $fieldMap = [
            'users' => 'id',
            'trips' => 'user_id',
            'trip_locations' => 'trip_id', // Indirect through trips
            'balances' => 'user_id',
            'transactions' => 'user_id',
            'user_consents' => 'user_id',
            'location_history' => 'user_id',
            'user_devices' => 'user_id',
            'suspicious_activity' => 'user_id'
        ];

        return $fieldMap[$table] ?? null;
    }

    /**
     * Get anonymization fields for table
     */
    private function getAnonymizationFieldsForTable($table)
    {
        $anonymizationMap = [
            'users' => [
                'email' => 'deleted@tpt-transport.com',
                'first_name' => 'Deleted',
                'last_name' => 'User',
                'phone' => null,
                'date_of_birth' => null,
                'profile_image_url' => null
            ],
            'trips' => [
                'start_location' => 'POINT(0 0)',
                'end_location' => 'POINT(0 0)'
            ],
            'transactions' => [
                'description' => 'Anonymized transaction'
            ]
        ];

        return $anonymizationMap[$table] ?? [];
    }

    /**
     * Apply data rectification
     */
    private function applyDataRectification($userId, $rectificationData)
    {
        // Update user profile
        if (isset($rectificationData['profile'])) {
            $this->db->update('users', $rectificationData['profile'], ['id' => $userId]);
        }

        // Log old and new values
        $oldValues = $this->db->fetchOne("SELECT * FROM users WHERE id = ?", [$userId]);

        $this->auditLogger->log('data_rectification_applied', 'data_access', [
            'user_id' => $userId,
            'resource_type' => 'user_profile',
            'resource_id' => $userId,
            'action' => 'update',
            'old_values' => $oldValues,
            'new_values' => $rectificationData,
            'is_compliance_event' => true,
            'compliance_flags' => ['gdpr']
        ]);
    }

    /**
     * Apply processing restriction
     */
    private function applyProcessingRestriction($userId, $restrictionType)
    {
        // Mark user as restricted
        $this->db->update('users', [
            'is_active' => false,
            'updated_at' => date('c')
        ], ['id' => $userId]);

        // Log the restriction
        $this->db->insert('data_processing_records', [
            'user_id' => $userId,
            'processing_type' => 'restriction',
            'data_categories' => ['all'],
            'legal_basis' => 'data_subject_right',
            'purpose' => "Processing restriction: {$restrictionType}",
            'started_at' => date('c'),
            'created_at' => date('c')
        ]);
    }

    /**
     * Process objection
     */
    private function processObjection($userId, $objectionType)
    {
        // Withdraw relevant consents
        if ($objectionType === 'marketing') {
            $this->db->update('user_consents', [
                'consented' => false,
                'withdrawn_at' => date('c')
            ], [
                'user_id' => $userId,
                'consent_type' => 'marketing'
            ]);
        }

        // Log the objection
        $this->auditLogger->logConsentChange($userId, $objectionType, 'objection', [
            'objection_type' => $objectionType
        ]);
    }

    /**
     * Get compliance statistics
     */
    public function getComplianceStatistics()
    {
        $stats = [];

        // Data subject requests
        $stats['data_subject_requests'] = $this->db->fetchAll("
            SELECT request_type, status, COUNT(*) as count
            FROM data_subject_requests
            WHERE created_at >= ?
            GROUP BY request_type, status
        ", [date('c', strtotime('-30 days'))]);

        // Data exports
        $stats['data_exports'] = $this->db->fetchOne("
            SELECT COUNT(*) as total_exports,
                   AVG(file_size_bytes) as avg_export_size
            FROM data_export_logs
            WHERE created_at >= ?
        ", [date('c', strtotime('-30 days'))]);

        // Data deletions
        $stats['data_deletions'] = $this->db->fetchOne("
            SELECT COUNT(*) as total_deletions,
                   SUM(records_deleted) as total_records_deleted
            FROM data_deletion_logs
            WHERE performed_at >= ?
        ", [date('c', strtotime('-30 days'))]);

        // Consent statistics
        $stats['consent_stats'] = $this->db->fetchAll("
            SELECT consent_type,
                   COUNT(*) as total_users,
                   SUM(CASE WHEN consented THEN 1 ELSE 0 END) as consented_users
            FROM user_consents
            GROUP BY consent_type
        ");

        return $stats;
    }

    /**
     * Generate compliance report
     */
    public function generateComplianceReport($startDate, $endDate)
    {
        $report = [
            'report_period' => [
                'start_date' => $startDate,
                'end_date' => $endDate,
                'generated_at' => date('c')
            ],
            'data_subject_requests' => [],
            'data_processing_activities' => [],
            'consent_management' => [],
            'data_breaches' => [],
            'audit_findings' => []
        ];

        // Data subject requests
        $report['data_subject_requests'] = $this->db->fetchAll("
            SELECT request_type, status, COUNT(*) as count,
                   AVG(EXTRACT(EPOCH FROM (completed_at - created_at))/86400) as avg_completion_days
            FROM data_subject_requests
            WHERE created_at BETWEEN ? AND ?
            GROUP BY request_type, status
        ", [$startDate, $endDate]);

        // Data processing activities
        $report['data_processing_activities'] = $this->db->fetchAll("
            SELECT processing_type, legal_basis, COUNT(*) as count
            FROM data_processing_records
            WHERE started_at BETWEEN ? AND ?
            GROUP BY processing_type, legal_basis
        ", [$startDate, $endDate]);

        // Consent management
        $report['consent_management'] = $this->db->fetchAll("
            SELECT consent_type,
                   COUNT(*) as total_consents,
                   SUM(CASE WHEN consented THEN 1 ELSE 0 END) as active_consents,
                   SUM(CASE WHEN withdrawn_at IS NOT NULL THEN 1 ELSE 0 END) as withdrawn_consents
            FROM user_consents
            WHERE created_at BETWEEN ? AND ?
            GROUP BY consent_type
        ", [$startDate, $endDate]);

        return $report;
    }

    /**
     * Configure compliance settings
     */
    public function configure($settings)
    {
        $this->config = array_merge($this->config, $settings);
    }

    /**
     * Get current configuration
     */
    public function getConfiguration()
    {
        return $this->config;
    }
}
