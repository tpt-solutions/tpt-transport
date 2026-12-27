<?php
namespace TPT\Api\Controllers;

use TPT\Core\Request;
use TPT\Core\Response;
use TPT\Core\Security\DeviceFingerprinting;
use TPT\Core\Audit\AuditLogger;
use TPT\Core\Validator;
use TPT\Core\Auth;

/**
 * Device Fingerprinting Controller
 * API endpoints for device fingerprinting and account sharing prevention
 */
class DeviceFingerprintingController
{
    private $deviceFingerprinting;
    private $auditLogger;
    private $validator;
    private $auth;

    public function __construct()
    {
        $this->deviceFingerprinting = new DeviceFingerprinting();
        $this->auditLogger = new AuditLogger();
        $this->validator = new Validator();
        $this->auth = new Auth(\TPT\Core\Database::getInstance());
    }

    /**
     * Generate device fingerprint
     * POST /api/device/fingerprint
     */
    public function generateFingerprint(Request $request)
    {
        try {
            $userId = $this->auth->getCurrentUserId();
            if (!$userId) {
                return Response::json(['error' => 'Authentication required'], 401);
            }

            $deviceData = $request->getBody();

            // Validate required device data
            $validationRules = [
                'user_agent' => 'required|string',
                'screen' => 'required|array',
                'screen.width' => 'required|integer|min:1',
                'screen.height' => 'required|integer|min:1',
                'timezone' => 'required|string',
                'language' => 'required|string',
                'platform' => 'required|string'
            ];

            if (!$this->validator->validate($deviceData, $validationRules)) {
                $errors = $this->validator->getErrors();
                return Response::json(['error' => 'Invalid device data', 'details' => $errors], 400);
            }

            // Add server-side data
            $deviceData['ip_address'] = $request->getClientIP();
            $deviceData['user_id'] = $userId;

            // Generate fingerprint
            $fingerprint = $this->deviceFingerprinting->generateFingerprint($deviceData);

            // Store device information
            $this->storeDeviceInfo($userId, $fingerprint, $deviceData);

            // Audit the fingerprint generation
            $this->auditLogger->log('device_fingerprint_generated', 'security', [
                'user_id' => $userId,
                'fingerprint_hash' => $fingerprint['fingerprint_hash'],
                'confidence_score' => $fingerprint['confidence_score'],
                'uniqueness_score' => $fingerprint['uniqueness_score'],
                'ip_address' => $request->getClientIP()
            ]);

            return Response::json([
                'fingerprint_hash' => $fingerprint['fingerprint_hash'],
                'confidence_score' => $fingerprint['confidence_score'],
                'uniqueness_score' => $fingerprint['uniqueness_score'],
                'risk_score' => $fingerprint['risk_score'],
                'components_count' => $fingerprint['metadata']['components_count']
            ]);

        } catch (\Exception $e) {
            $this->auditLogger->log('device_fingerprint_error', 'security', [
                'error' => $e->getMessage(),
                'user_id' => $this->auth->getCurrentUserId(),
                'ip_address' => $request->getClientIP()
            ]);

            return Response::json(['error' => 'Failed to generate device fingerprint'], 500);
        }
    }

    /**
     * Analyze device for sharing patterns
     * POST /api/device/analyze
     */
    public function analyzeDevice(Request $request)
    {
        try {
            $userId = $this->auth->getCurrentUserId();
            if (!$userId) {
                return Response::json(['error' => 'Authentication required'], 401);
            }

            $data = $request->getBody();

            // Validate input
            $validationRules = [
                'device_fingerprint' => 'required|string|min:32|max:128',
                'session_id' => 'optional|string'
            ];

            if (!$this->validator->validate($data, $validationRules)) {
                $errors = $this->validator->getErrors();
                return Response::json(['error' => 'Invalid input data', 'details' => $errors], 400);
            }

            // Analyze device for sharing patterns
            $analysis = $this->deviceFingerprinting->analyzeDeviceForSharing(
                $userId,
                $data['device_fingerprint'],
                $data['session_id'] ?? null
            );

            // Check if account should be blocked
            if ($analysis['is_shared_account']) {
                // Log security incident
                $this->auditLogger->log('account_sharing_detected', 'security', [
                    'user_id' => $userId,
                    'device_fingerprint' => $data['device_fingerprint'],
                    'risk_score' => $analysis['risk_score'],
                    'confidence' => $analysis['confidence'],
                    'indicators_count' => count($analysis['sharing_indicators']),
                    'action' => 'account_restricted'
                ]);

                return Response::json([
                    'error' => 'Account access restricted due to suspicious activity',
                    'reason' => 'Account sharing detected',
                    'support_ticket_required' => true
                ], 403);
            }

            // Return analysis results (without sensitive details)
            return Response::json([
                'risk_level' => $analysis['risk_level'],
                'risk_score' => $analysis['risk_score'],
                'confidence' => $analysis['confidence'],
                'recommendations' => $analysis['recommendations'],
                'requires_verification' => $analysis['risk_level'] === 'high',
                'analysis_time_ms' => $analysis['analysis_time_ms']
            ]);

        } catch (\Exception $e) {
            $this->auditLogger->log('device_analysis_error', 'security', [
                'error' => $e->getMessage(),
                'user_id' => $this->auth->getCurrentUserId(),
                'ip_address' => $request->getClientIP()
            ]);

            return Response::json(['error' => 'Failed to analyze device'], 500);
        }
    }

    /**
     * Get user's devices
     * GET /api/device/list
     */
    public function getUserDevices(Request $request)
    {
        try {
            $userId = $this->auth->getCurrentUserId();
            if (!$userId) {
                return Response::json(['error' => 'Authentication required'], 401);
            }

            $devices = $this->deviceFingerprinting->getUserDevices($userId);

            // Format devices for response (remove sensitive data)
            $formattedDevices = array_map(function($device) {
                return [
                    'id' => $device['id'],
                    'fingerprint' => substr($device['fingerprint'], 0, 16) . '...', // Partial hash only
                    'first_seen' => $device['first_seen'],
                    'last_seen' => $device['last_seen'],
                    'is_blocked' => $device['is_blocked'],
                    'is_trusted' => $device['is_trusted'] ?? false,
                    'risk_level' => $device['risk_level'] ?? 'unknown',
                    'device_info' => $this->sanitizeDeviceInfo($device['device_info'])
                ];
            }, $devices);

            return Response::json([
                'devices' => $formattedDevices,
                'total_count' => count($formattedDevices),
                'blocked_count' => count(array_filter($formattedDevices, fn($d) => $d['is_blocked']))
            ]);

        } catch (\Exception $e) {
            return Response::json(['error' => 'Failed to retrieve devices'], 500);
        }
    }

    /**
     * Trust a device
     * POST /api/device/trust
     */
    public function trustDevice(Request $request)
    {
        try {
            $userId = $this->auth->getCurrentUserId();
            if (!$userId) {
                return Response::json(['error' => 'Authentication required'], 401);
            }

            $data = $request->getBody();

            // Validate input
            $validationRules = [
                'device_fingerprint' => 'required|string|min:32|max:128'
            ];

            if (!$this->validator->validate($data, $validationRules)) {
                $errors = $this->validator->getErrors();
                return Response::json(['error' => 'Invalid input data', 'details' => $errors], 400);
            }

            // Trust the device
            $success = $this->deviceFingerprinting->trustDevice($userId, $data['device_fingerprint']);

            if ($success) {
                $this->auditLogger->log('device_trusted', 'user_action', [
                    'user_id' => $userId,
                    'device_fingerprint' => $data['device_fingerprint'],
                    'ip_address' => $request->getClientIP()
                ]);

                return Response::json(['message' => 'Device trusted successfully']);
            } else {
                return Response::json(['error' => 'Failed to trust device'], 500);
            }

        } catch (\Exception $e) {
            return Response::json(['error' => 'Failed to trust device'], 500);
        }
    }

    /**
     * Block a device
     * POST /api/device/block
     */
    public function blockDevice(Request $request)
    {
        try {
            $userId = $this->auth->getCurrentUserId();
            if (!$userId) {
                return Response::json(['error' => 'Authentication required'], 401);
            }

            $data = $request->getBody();

            // Validate input
            $validationRules = [
                'device_fingerprint' => 'required|string|min:32|max:128',
                'reason' => 'required|string|min:10|max:500'
            ];

            if (!$this->validator->validate($data, $validationRules)) {
                $errors = $this->validator->getErrors();
                return Response::json(['error' => 'Invalid input data', 'details' => $errors], 400);
            }

            // Block the device
            $success = $this->deviceFingerprinting->blockDevice($userId, $data['device_fingerprint'], $data['reason']);

            if ($success) {
                $this->auditLogger->log('device_blocked', 'security', [
                    'user_id' => $userId,
                    'device_fingerprint' => $data['device_fingerprint'],
                    'reason' => $data['reason'],
                    'ip_address' => $request->getClientIP()
                ]);

                return Response::json(['message' => 'Device blocked successfully']);
            } else {
                return Response::json(['error' => 'Failed to block device'], 500);
            }

        } catch (\Exception $e) {
            return Response::json(['error' => 'Failed to block device'], 500);
        }
    }

    /**
     * Get device fingerprinting statistics
     * GET /api/device/stats
     */
    public function getStatistics(Request $request)
    {
        try {
            // Check if user has admin permissions
            if (!$this->auth->hasPermission($request->user['id'] ?? null, 'admin.device.view_stats')) {
                return Response::json(['error' => 'Insufficient permissions'], 403);
            }

            $stats = $this->deviceFingerprinting->getStatistics();

            return Response::json($stats);

        } catch (\Exception $e) {
            return Response::json(['error' => 'Failed to retrieve statistics'], 500);
        }
    }

    /**
     * Configure device fingerprinting settings
     * POST /api/device/configure
     */
    public function configure(Request $request)
    {
        try {
            // Check if user has admin permissions
            if (!$this->auth->hasPermission($request->user['id'] ?? null, 'admin.device.configure')) {
                return Response::json(['error' => 'Insufficient permissions'], 403);
            }

            $settings = $request->getBody();

            // Validate settings
            $validationRules = [
                'enabled' => 'optional|boolean',
                'risk_thresholds.low' => 'optional|numeric|min:0|max:1',
                'risk_thresholds.medium' => 'optional|numeric|min:0|max:1',
                'risk_thresholds.high' => 'optional|numeric|min:0|max:1',
                'risk_thresholds.critical' => 'optional|numeric|min:0|max:1',
                'device_limits.max_devices_per_user' => 'optional|integer|min:1|max:20',
                'device_limits.max_simultaneous_sessions' => 'optional|integer|min:1|max:10',
                'auto_block_threshold' => 'optional|numeric|min:0|max:1',
                'require_manual_review_threshold' => 'optional|numeric|min:0|max:1'
            ];

            if (!$this->validator->validate($settings, $validationRules)) {
                $errors = $this->validator->getErrors();
                return Response::json(['error' => 'Invalid settings', 'details' => $errors], 400);
            }

            // Configure the device fingerprinting system
            $this->deviceFingerprinting->configure($settings);

            $this->auditLogger->log('device_fingerprinting_configured', 'admin', [
                'user_id' => $this->auth->getCurrentUserId(),
                'settings' => $settings,
                'ip_address' => $request->getClientIP()
            ]);

            return Response::json(['message' => 'Device fingerprinting settings updated successfully']);

        } catch (\Exception $e) {
            return Response::json(['error' => 'Failed to update settings'], 500);
        }
    }

    /**
     * Report suspicious device activity
     * POST /api/device/report
     */
    public function reportSuspiciousActivity(Request $request)
    {
        try {
            $userId = $this->auth->getCurrentUserId();
            if (!$userId) {
                return Response::json(['error' => 'Authentication required'], 401);
            }

            $data = $request->getBody();

            // Validate input
            $validationRules = [
                'device_fingerprint' => 'required|string|min:32|max:128',
                'activity_type' => 'required|string|in:login,payment,location_update',
                'description' => 'required|string|min:10|max:1000',
                'severity' => 'optional|string|in:low,medium,high,critical'
            ];

            if (!$this->validator->validate($data, $validationRules)) {
                $errors = $this->validator->getErrors();
                return Response::json(['error' => 'Invalid input data', 'details' => $errors], 400);
            }

            // Log the suspicious activity report
            $this->auditLogger->log('suspicious_device_activity_reported', 'security', [
                'user_id' => $userId,
                'device_fingerprint' => $data['device_fingerprint'],
                'activity_type' => $data['activity_type'],
                'description' => $data['description'],
                'severity' => $data['severity'] ?? 'medium',
                'ip_address' => $request->getClientIP(),
                'user_agent' => $request->getHeader('User-Agent')
            ]);

            return Response::json(['message' => 'Suspicious activity reported successfully']);

        } catch (\Exception $e) {
            return Response::json(['error' => 'Failed to report suspicious activity'], 500);
        }
    }

    /**
     * Store device information in database
     */
    private function storeDeviceInfo($userId, $fingerprint, $deviceData)
    {
        $db = \TPT\Core\Database::getInstance();

        // Check if device already exists
        $existingDevice = $db->fetchRow("
            SELECT id, last_seen FROM user_devices
            WHERE user_id = ? AND fingerprint = ?
        ", [$userId, $fingerprint['fingerprint_hash']]);

        if ($existingDevice) {
            // Update last seen
            $db->update('user_devices', [
                'last_seen' => date('c'),
                'device_info' => json_encode($deviceData)
            ], [
                'id' => $existingDevice['id']
            ]);
        } else {
            // Insert new device
            $db->insert('user_devices', [
                'user_id' => $userId,
                'fingerprint' => $fingerprint['fingerprint_hash'],
                'device_info' => json_encode($deviceData),
                'ip_address' => $deviceData['ip_address'],
                'first_seen' => date('c'),
                'last_seen' => date('c')
            ]);
        }
    }

    /**
     * Sanitize device information for API responses
     */
    private function sanitizeDeviceInfo($deviceInfo)
    {
        if (!$deviceInfo) return null;

        $info = json_decode($deviceInfo, true);
        if (!$info) return null;

        // Remove sensitive information
        $sensitiveFields = ['ip_address', 'location', 'battery', 'connection'];
        foreach ($sensitiveFields as $field) {
            unset($info[$field]);
        }

        return $info;
    }
}
