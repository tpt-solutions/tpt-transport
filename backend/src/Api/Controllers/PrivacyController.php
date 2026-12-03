<?php
namespace TPT\Api\Controllers;

use TPT\Core\Request;
use TPT\Core\Response;
use TPT\Core\Database;

/**
 * Privacy Controller
 * Handles location privacy controls and data anonymization
 */
class PrivacyController
{
    private $db;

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

    public function __construct($db, $auth)
    {
        $this->db = $db;
    }

    /**
     * Get user's location privacy settings
     */
    public function getPrivacySettings(Request $request)
    {
        if (!isset($request->user)) {
            return Response::unauthorized('Authentication required');
        }

        $userId = $request->user['id'];

        $settings = $this->db->fetchOne("
            SELECT * FROM location_privacy_settings
            WHERE user_id = ?
        ", [$userId]);
        $settings = $this->decodeSettings($settings);

        if (!$settings) {
            // Return default settings
            $settings = [
                'user_id' => $userId,
                'location_sharing_enabled' => false,
                'sharing_mode' => 'disabled',
                'allowed_recipients' => [],
                'location_accuracy' => 'exact',
                'retention_period_days' => 30,
                'purpose_categories' => [],
                'geofencing_enabled' => false,
                'geofence_zones' => null,
                'time_based_restrictions' => null,
                'consent_given_at' => null,
                'consent_version' => '1.0'
            ];
        }

        return Response::success([
            'privacy_settings' => $settings
        ], 'Privacy settings retrieved successfully');
    }

    /**
     * Update user's location privacy settings
     */
    public function updatePrivacySettings(Request $request)
    {
        if (!isset($request->user)) {
            return Response::unauthorized('Authentication required');
        }

        $userId = $request->user['id'];

        // Validate input
        $validation = $request->validate([
            'location_sharing_enabled' => 'required|boolean',
            'sharing_mode' => 'required|in:disabled,anonymous,pseudonymous,identified',
            'location_accuracy' => 'required|in:exact,approximate,area,city',
            'retention_period_days' => 'required|integer|min:1|max:365',
            'geofencing_enabled' => 'boolean',
            'consent_version' => 'max:20'
        ]);

        if (!$validation) {
            return Response::validationError($request->errors());
        }

        $settings = [
            'user_id' => $userId,
            'location_sharing_enabled' => $request->input('location_sharing_enabled'),
            'sharing_mode' => $request->input('sharing_mode'),
            'allowed_recipients' => json_encode($request->input('allowed_recipients', [])), // JSONB column
            'location_accuracy' => $request->input('location_accuracy'),
            'retention_period_days' => $request->input('retention_period_days'),
            'purpose_categories' => json_encode($request->input('purpose_categories', [])), // JSONB column
            'geofencing_enabled' => $request->input('geofencing_enabled', false),
            'geofence_zones' => $this->jsonOrNull($request->input('geofence_zones')),
            'time_based_restrictions' => $this->jsonOrNull($request->input('time_based_restrictions')),
            'consent_given_at' => $request->input('location_sharing_enabled') ? date('c') : null,
            'consent_version' => $request->input('consent_version', '1.0'),
            'last_updated' => date('c')
        ];

        try {
            $this->db->beginTransaction();

            // Check if settings exist
            $existingSettings = $this->db->fetchOne("
                SELECT id FROM location_privacy_settings
                WHERE user_id = ?
            ", [$userId]);

            if ($existingSettings) {
                // Update existing settings
                $this->db->update('location_privacy_settings',
                    $settings,
                    'user_id = ?',
                    [$userId]
                );
            } else {
                // Create new settings
                $settings['created_at'] = date('c');
                $this->db->insert('location_privacy_settings', $settings);
            }

            // Log the privacy settings change
            $this->logPrivacyChange($userId, 'privacy_settings_updated', $settings);

            $this->db->commit();

            return Response::success([
                'privacy_settings' => $settings
            ], 'Privacy settings updated successfully');

        } catch (\Exception $e) {
            $this->db->rollback();
            return Response::error('Failed to update privacy settings: ' . $e->getMessage(), 500);
        }
    }

    /**
     * Get location sharing history
     */
    public function getSharingHistory(Request $request)
    {
        if (!isset($request->user)) {
            return Response::unauthorized('Authentication required');
        }

        $userId = $request->user['id'];
        $limit = $request->getQueryParam('limit', 50);
        $offset = $request->getQueryParam('offset', 0);

        $history = $this->db->fetchAll("
            SELECT lsl.*, tl.location, tl.recorded_at
            FROM location_sharing_logs lsl
            LEFT JOIN trip_locations tl ON lsl.location_id = tl.id
            WHERE lsl.user_id = ?
            ORDER BY lsl.shared_at DESC
            LIMIT ? OFFSET ?
        ", [$userId, $limit, $offset]);

        return Response::success([
            'sharing_history' => $history
        ], 'Location sharing history retrieved successfully');
    }

    /**
     * Revoke location sharing access
     */
    public function revokeSharing(Request $request)
    {
        if (!isset($request->user)) {
            return Response::unauthorized('Authentication required');
        }

        $userId = $request->user['id'];

        // Validate input
        $validation = $request->validate([
            'sharing_id' => 'required'
        ]);

        if (!$validation) {
            return Response::validationError($request->errors());
        }

        $sharingId = $request->input('sharing_id');

        try {
            $this->db->beginTransaction();

            // Update the sharing log
            $this->db->update('location_sharing_logs',
                [
                    'access_revoked' => true,
                    'revoked_at' => date('c')
                ],
                'id = ? AND user_id = ?',
                [$sharingId, $userId]
            );

            // Log the revocation
            $this->logPrivacyChange($userId, 'location_sharing_revoked', [
                'sharing_id' => $sharingId
            ]);

            $this->db->commit();

            return Response::success([
                'sharing_id' => $sharingId,
                'revoked_at' => date('c')
            ], 'Location sharing access revoked successfully');

        } catch (\Exception $e) {
            $this->db->rollback();
            return Response::error('Failed to revoke sharing access: ' . $e->getMessage(), 500);
        }
    }

    /**
     * Anonymize user location data
     */
    public function anonymizeLocationData(Request $request)
    {
        if (!isset($request->user)) {
            return Response::unauthorized('Authentication required');
        }

        $userId = $request->user['id'];

        // Validate input
        $validation = $request->validate([
            'data_type' => 'required|in:location,trip,profile',
            'anonymization_method' => 'required|in:generalization,suppression,perturbation,aggregation',
            'retention_days' => 'integer|min:1|max:365'
        ]);

        if (!$validation) {
            return Response::validationError($request->errors());
        }

        $dataType = $request->input('data_type');
        $method = $request->input('anonymization_method');
        $retentionDays = $request->input('retention_days', 30);

        try {
            $this->db->beginTransaction();

            // Perform anonymization based on data type and method
            $result = $this->performAnonymization($userId, $dataType, $method, $retentionDays);

            // Log the anonymization
            $this->db->insert('data_anonymization_logs', [
                'user_id' => $userId,
                'data_type' => $dataType,
                'anonymization_method' => $method,
                'fields_anonymized' => $result['fields_anonymized'],
                'retention_expires_at' => date('c', strtotime("+{$retentionDays} days")),
                'legal_basis' => 'user_consent',
                'performed_by' => $userId,
                'reversible' => $method === 'perturbation' // Perturbation can be reversible
            ]);

            $this->db->commit();

            return Response::success([
                'data_type' => $dataType,
                'anonymization_method' => $method,
                'records_processed' => $result['records_processed'],
                'fields_anonymized' => $result['fields_anonymized'],
                'retention_expires_at' => date('c', strtotime("+{$retentionDays} days"))
            ], 'Location data anonymized successfully');

        } catch (\Exception $e) {
            $this->db->rollback();
            return Response::error('Failed to anonymize data: ' . $e->getMessage(), 500);
        }
    }

    /**
     * Get data anonymization history
     */
    public function getAnonymizationHistory(Request $request)
    {
        if (!isset($request->user)) {
            return Response::unauthorized('Authentication required');
        }

        $userId = $request->user['id'];

        $history = $this->db->fetchAll("
            SELECT * FROM data_anonymization_logs
            WHERE user_id = ?
            ORDER BY anonymized_at DESC
        ", [$userId]);

        return Response::success([
            'anonymization_history' => $history
        ], 'Anonymization history retrieved successfully');
    }

    /**
     * Check if location sharing is allowed
     */
    public function checkSharingPermission(Request $request)
    {
        if (!isset($request->user)) {
            return Response::unauthorized('Authentication required');
        }

        $userId = $request->user['id'];

        // Validate input
        $validation = $request->validate([
            'recipient_id' => 'required',
            'purpose' => 'required',
            'location' => 'required'
        ]);

        if (!$validation) {
            return Response::validationError($request->errors());
        }

        $recipientId = $request->input('recipient_id');
        $purpose = $request->input('purpose');
        $location = $request->input('location');

        // Get user's privacy settings
        $settings = $this->db->fetchOne("
            SELECT * FROM location_privacy_settings
            WHERE user_id = ?
        ", [$userId]);
        $settings = $this->decodeSettings($settings);

        if (!$settings || !$settings['location_sharing_enabled']) {
            return Response::success([
                'allowed' => false,
                'reason' => 'Location sharing is disabled'
            ], 'Sharing permission checked');
        }

        // Check if recipient is allowed
        $allowedRecipients = $settings['allowed_recipients'] ?? [];
        $recipientAllowed = in_array($recipientId, $allowedRecipients) ||
                           in_array('public', $allowedRecipients) ||
                           in_array('friends', $allowedRecipients);

        // Check if purpose is allowed
        $allowedPurposes = $settings['purpose_categories'] ?? [];
        $purposeAllowed = empty($allowedPurposes) || in_array($purpose, $allowedPurposes);

        // Check geofencing if enabled
        $geofenceAllowed = true;
        if ($settings['geofencing_enabled'] && $settings['geofence_zones']) {
            $geofenceAllowed = $this->checkGeofence($location, $settings['geofence_zones']);
        }

        // Check time-based restrictions
        $timeAllowed = true;
        if ($settings['time_based_restrictions']) {
            $timeAllowed = $this->checkTimeRestrictions($settings['time_based_restrictions']);
        }

        $allowed = $recipientAllowed && $purposeAllowed && $geofenceAllowed && $timeAllowed;

        return Response::success([
            'allowed' => $allowed,
            'checks' => [
                'recipient_allowed' => $recipientAllowed,
                'purpose_allowed' => $purposeAllowed,
                'geofence_allowed' => $geofenceAllowed,
                'time_allowed' => $timeAllowed
            ]
        ], 'Sharing permission checked');
    }

    /**
     * Get location retention policies
     */
    public function getRetentionPolicies(Request $request)
    {
        if (!isset($request->user)) {
            return Response::unauthorized('Authentication required');
        }

        $userId = $request->user['id'];

        // Check if user has admin permissions
        $userModel = new \TPT\Models\User();
        if (!$userModel->hasPermission($userId, 'admin.privacy')) {
            return Response::forbidden('Insufficient permissions');
        }

        $policies = $this->db->fetchAll("
            SELECT * FROM location_retention_policies
            WHERE is_active = true
            ORDER BY data_category, created_at DESC
        ");

        return Response::success([
            'retention_policies' => $policies
        ], 'Retention policies retrieved successfully');
    }

    /**
     * Create or update retention policy
     */
    public function updateRetentionPolicy(Request $request)
    {
        if (!isset($request->user)) {
            return Response::unauthorized('Authentication required');
        }

        $userId = $request->user['id'];

        // Check if user has admin permissions
        $userModel = new \TPT\Models\User();
        if (!$userModel->hasPermission($userId, 'admin.privacy')) {
            return Response::forbidden('Insufficient permissions');
        }

        // Validate input
        $validation = $request->validate([
            'policy_name' => 'required|max:100',
            'data_category' => 'required|in:trip_locations,crowdsourced_locations,location_history',
            'retention_period_days' => 'required|integer|min:1',
            'anonymization_required' => 'boolean',
            'legal_basis' => 'max:100'
        ]);

        if (!$validation) {
            return Response::validationError($request->errors());
        }

        $policyData = [
            'policy_name' => $request->input('policy_name'),
            'description' => $request->input('description'),
            'data_category' => $request->input('data_category'),
            'retention_period_days' => $request->input('retention_period_days'),
            'anonymization_required' => $request->input('anonymization_required', false),
            'anonymization_method' => $request->input('anonymization_method'),
            'legal_basis' => $request->input('legal_basis'),
            // TEXT column; arrays must be encoded before binding
            'applicable_regions' => json_encode($request->input('applicable_regions') ?? []),
            'created_by' => $userId,
            'updated_at' => date('c')
        ];

        try {
            $policyId = $request->input('policy_id');
            if ($policyId) {
                // Update existing policy
                $this->db->update('location_retention_policies',
                    $policyData,
                    'id = ?',
                    [$policyId]
                );
            } else {
                // Create new policy
                $policyData['created_at'] = date('c');
                $policyId = $this->db->insert('location_retention_policies', $policyData);
            }

            return Response::success([
                'policy_id' => $policyId,
                'policy' => $policyData
            ], 'Retention policy updated successfully');

        } catch (\Exception $e) {
            return Response::error('Failed to update retention policy: ' . $e->getMessage(), 500);
        }
    }

    /**
     * Perform data anonymization
     */
    private function performAnonymization($userId, $dataType, $method, $retentionDays)
    {
        $recordsProcessed = 0;
        $fieldsAnonymized = [];

        switch ($dataType) {
            case 'location':
                switch ($method) {
                    case 'generalization':
                        // Reduce location precision
                        $this->db->execute("
                            UPDATE trip_locations
                            SET location = ST_SnapToGrid(location, 0.01, 0.01)
                            WHERE trip_id IN (
                                SELECT id FROM trips WHERE user_id = ?
                            )
                        ", [$userId]);
                        $fieldsAnonymized = ['location'];
                        $recordsProcessed = $this->db->getAffectedRows();
                        break;

                    case 'suppression':
                        // Remove location data entirely
                        $recordsProcessed = $this->db->execute("
                            DELETE FROM trip_locations
                            WHERE trip_id IN (
                                SELECT id FROM trips WHERE user_id = ?
                            )
                        ", [$userId]);
                        $fieldsAnonymized = ['location', 'accuracy', 'speed', 'heading'];
                        break;

                    case 'perturbation':
                        // Add random noise to location
                        $this->db->execute("
                            UPDATE trip_locations
                            SET location = ST_Translate(location,
                                (RANDOM() - 0.5) * 0.001,
                                (RANDOM() - 0.5) * 0.001
                            )
                            WHERE trip_id IN (
                                SELECT id FROM trips WHERE user_id = ?
                            )
                        ", [$userId]);
                        $fieldsAnonymized = ['location'];
                        $recordsProcessed = $this->db->getAffectedRows();
                        break;
                }
                break;

            case 'trip':
                // Anonymize trip data
                $this->db->execute("
                    UPDATE trips
                    SET start_location = NULL, end_location = NULL
                    WHERE user_id = ?
                ", [$userId]);
                $fieldsAnonymized = ['start_location', 'end_location'];
                $recordsProcessed = $this->db->getAffectedRows();
                break;
        }

        return [
            'records_processed' => $recordsProcessed,
            'fields_anonymized' => $fieldsAnonymized
        ];
    }

    /**
     * Check if location is within geofence
     */
    private function checkGeofence($location, $geofenceZones)
    {
        // This would implement GeoJSON polygon checking
        // For now, return true as placeholder
        return true;
    }

    /**
     * Check time-based restrictions
     */
    private function checkTimeRestrictions($timeRestrictions)
    {
        $currentHour = date('H');
        $currentDay = date('N'); // 1 = Monday, 7 = Sunday

        // Parse time restrictions and check if current time is allowed
        // For now, return true as placeholder
        return true;
    }

    /**
     * Log privacy-related changes
     */
    private function logPrivacyChange($userId, $action, $details)
    {
        try {
            $this->db->insert('audit_log', [
                'user_id' => $userId,
                'action' => $action,
                'resource_type' => 'privacy',
                'old_values' => null,
                'new_values' => json_encode($details),
                'ip_address' => $_SERVER['REMOTE_ADDR'] ?? null,
                'user_agent' => $_SERVER['HTTP_USER_AGENT'] ?? null
            ]);
        } catch (\Exception $e) {
            // Log error but don't fail the operation
            error_log('Failed to log privacy change: ' . $e->getMessage());
        }
    }
}
