<?php
namespace TPT\Core;

/**
 * Device Fingerprinting System
 * Prevents account sharing and detects suspicious device usage
 */
class DeviceFingerprinting
{
    private $db;
    private $logger;
    private $maxDevicesPerUser;
    private $fingerprintTolerance;
    private $sessionTimeout;

    public function __construct($db)
    {
        $this->db = $db;
        $this->logger = new Logger();

        // Configuration
        $this->maxDevicesPerUser = 3; // Maximum devices per user
        $this->fingerprintTolerance = 0.8; // Similarity threshold (0-1)
        $this->sessionTimeout = 3600 * 24 * 30; // 30 days
    }

    /**
     * Generate device fingerprint from request data
     */
    public function generateFingerprint($requestData)
    {
        $components = [];

        // Browser and platform information
        $components[] = $requestData['userAgent'] ?? '';
        $components[] = $requestData['platform'] ?? '';
        $components[] = $requestData['language'] ?? '';
        $components[] = $requestData['timezone'] ?? '';
        $components[] = $requestData['screenResolution'] ?? '';
        $components[] = $requestData['colorDepth'] ?? '';
        $components[] = $requestData['cookieEnabled'] ?? '';
        $components[] = $requestData['doNotTrack'] ?? '';

        // Hardware information (if available)
        $components[] = $requestData['hardwareConcurrency'] ?? '';
        $components[] = $requestData['deviceMemory'] ?? '';
        $components[] = $requestData['platform'] ?? '';

        // Network information
        $components[] = $requestData['ipAddress'] ?? '';
        $components[] = $requestData['acceptLanguage'] ?? '';

        // Create fingerprint
        $fingerprintString = implode('|', $components);
        return hash('sha256', $fingerprintString);
    }

    /**
     * Register device for user
     */
    public function registerDevice($userId, $fingerprint, $deviceInfo, $ipAddress = null)
    {
        try {
            // Check if device already exists
            $existingDevice = $this->db->fetchOne("
                SELECT id, is_blocked, last_seen
                FROM user_devices
                WHERE user_id = ? AND fingerprint = ?
            ", [$userId, $fingerprint]);

            if ($existingDevice) {
                if ($existingDevice['is_blocked']) {
                    $this->logger->warning("Blocked device attempted access", [
                        'user_id' => $userId,
                        'device_id' => $existingDevice['id'],
                        'fingerprint' => $fingerprint
                    ]);
                    return false;
                }

                // Update last seen
                $this->db->execute("
                    UPDATE user_devices
                    SET last_seen = NOW(), ip_address = ?
                    WHERE id = ?
                ", [$ipAddress, $existingDevice['id']]);

                return $existingDevice['id'];
            }

            // Check device limit
            $deviceCount = $this->db->fetchValue("
                SELECT COUNT(*) FROM user_devices
                WHERE user_id = ? AND is_blocked = false
            ", [$userId]);

            if ($deviceCount >= $this->maxDevicesPerUser) {
                $this->logger->warning("Device limit exceeded for user", [
                    'user_id' => $userId,
                    'device_count' => $deviceCount,
                    'max_devices' => $this->maxDevicesPerUser
                ]);

                // Flag for review
                $this->flagSuspiciousActivity($userId, 'device_limit_exceeded', [
                    'device_count' => $deviceCount,
                    'new_fingerprint' => $fingerprint
                ]);

                return false;
            }

            // Register new device
            $deviceId = $this->db->insert('user_devices', [
                'user_id' => $userId,
                'fingerprint' => $fingerprint,
                'device_info' => json_encode($deviceInfo),
                'ip_address' => $ipAddress,
                'first_seen' => date('Y-m-d H:i:s'),
                'last_seen' => date('Y-m-d H:i:s'),
                'is_blocked' => false
            ]);

            $this->logger->info("New device registered", [
                'user_id' => $userId,
                'device_id' => $deviceId,
                'fingerprint' => $fingerprint
            ]);

            return $deviceId;

        } catch (\Exception $e) {
            $this->logger->error('Failed to register device: ' . $e->getMessage());
            return false;
        }
    }

    /**
     * Validate device access
     */
    public function validateDeviceAccess($userId, $fingerprint, $ipAddress = null)
    {
        $result = [
            'isValid' => false,
            'riskLevel' => 'unknown',
            'deviceId' => null,
            'flags' => [],
            'recommendations' => []
        ];

        try {
            // Get device information
            $device = $this->db->fetchOne("
                SELECT id, user_id, is_blocked, last_seen, first_seen, device_info, ip_address
                FROM user_devices
                WHERE user_id = ? AND fingerprint = ?
            ", [$userId, $fingerprint]);

            if (!$device) {
                $result['riskLevel'] = 'high';
                $result['flags'][] = 'unknown_device';
                $result['recommendations'][] = 'Unknown device detected - additional verification required';
                return $result;
            }

            if ($device['is_blocked']) {
                $result['riskLevel'] = 'high';
                $result['flags'][] = 'blocked_device';
                $result['recommendations'][] = 'Device has been blocked due to suspicious activity';
                return $result;
            }

            $result['deviceId'] = $device['id'];
            $result['isValid'] = true;
            $result['riskLevel'] = 'low';

            // Check for suspicious patterns
            $suspiciousChecks = $this->performSuspiciousChecks($device, $ipAddress);
            $result['flags'] = array_merge($result['flags'], $suspiciousChecks['flags']);
            $result['recommendations'] = array_merge($result['recommendations'], $suspiciousChecks['recommendations']);

            if (!empty($suspiciousChecks['flags'])) {
                $result['riskLevel'] = $suspiciousChecks['riskLevel'];
            }

            // Update last seen
            $this->db->execute("
                UPDATE user_devices
                SET last_seen = NOW(), ip_address = ?
                WHERE id = ?
            ", [$ipAddress, $device['id']]);

        } catch (\Exception $e) {
            $this->logger->error('Device validation failed: ' . $e->getMessage());
            $result['flags'][] = 'validation_error';
            $result['recommendations'][] = 'Device validation failed - manual review required';
        }

        return $result;
    }

    /**
     * Perform suspicious activity checks
     */
    private function performSuspiciousChecks($device, $currentIp)
    {
        $result = [
            'flags' => [],
            'recommendations' => [],
            'riskLevel' => 'low'
        ];

        // Check IP address changes
        if ($currentIp && $device['ip_address'] && $currentIp !== $device['ip_address']) {
            $result['flags'][] = 'ip_address_changed';
            $result['riskLevel'] = 'medium';

            // Check if IP is from different geographic region
            if ($this->isSuspiciousIpChange($device['ip_address'], $currentIp)) {
                $result['flags'][] = 'geographic_ip_change';
                $result['riskLevel'] = 'high';
                $result['recommendations'][] = 'IP address changed to different geographic region';
            }
        }

        // Check device age (very new devices might be suspicious)
        $deviceAge = time() - strtotime($device['first_seen']);
        if ($deviceAge < 3600) { // Less than 1 hour old
            $result['flags'][] = 'very_new_device';
            $result['riskLevel'] = 'medium';
            $result['recommendations'][] = 'Very new device - monitor for suspicious activity';
        }

        // Check for rapid device switching
        $recentDevices = $this->getRecentDeviceActivity($device['user_id'], 3600); // Last hour
        if (count($recentDevices) > 2) {
            $result['flags'][] = 'rapid_device_switching';
            $result['riskLevel'] = 'high';
            $result['recommendations'][] = 'Multiple devices used recently - possible account sharing';
        }

        // Check device information consistency
        $deviceInfo = json_decode($device['device_info'], true);
        if ($deviceInfo) {
            $consistencyCheck = $this->checkDeviceConsistency($deviceInfo);
            if (!$consistencyCheck['isConsistent']) {
                $result['flags'] = array_merge($result['flags'], $consistencyCheck['flags']);
                $result['riskLevel'] = 'medium';
                $result['recommendations'][] = 'Device information has changed significantly';
            }
        }

        return $result;
    }

    /**
     * Check if IP change is geographically suspicious
     */
    private function isSuspiciousIpChange($oldIp, $newIp)
    {
        // This would typically use a GeoIP service
        // For now, we'll do a simple check
        try {
            // Get geographic info for both IPs (simplified)
            $oldGeo = $this->getIpGeoInfo($oldIp);
            $newGeo = $this->getIpGeoInfo($newIp);

            if ($oldGeo && $newGeo) {
                // Calculate distance between locations
                $distance = $this->calculateGeoDistance(
                    $oldGeo['lat'], $oldGeo['lon'],
                    $newGeo['lat'], $newGeo['lon']
                );

                // Flag if distance is greater than 500km
                return $distance > 500;
            }
        } catch (\Exception $e) {
            $this->logger->error('IP geo check failed: ' . $e->getMessage());
        }

        return false;
    }

    /**
     * Get geographic information for IP
     */
    private function getIpGeoInfo($ipAddress)
    {
        // This would integrate with a GeoIP service like MaxMind
        // For now, return mock data
        return [
            'lat' => 0,
            'lon' => 0,
            'country' => 'Unknown'
        ];
    }

    /**
     * Calculate geographic distance
     */
    private function calculateGeoDistance($lat1, $lon1, $lat2, $lon2)
    {
        $earthRadius = 6371; // km

        $latDelta = deg2rad($lat2 - $lat1);
        $lonDelta = deg2rad($lon2 - $lon1);

        $a = sin($latDelta / 2) * sin($latDelta / 2) +
            cos(deg2rad($lat1)) * cos(deg2rad($lat2)) *
            sin($lonDelta / 2) * sin($lonDelta / 2);

        $c = 2 * atan2(sqrt($a), sqrt(1 - $a));

        return $earthRadius * $c;
    }

    /**
     * Get recent device activity
     */
    private function getRecentDeviceActivity($userId, $timeWindowSeconds)
    {
        $cutoffTime = date('Y-m-d H:i:s', time() - $timeWindowSeconds);

        return $this->db->fetchAll("
            SELECT DISTINCT fingerprint, last_seen
            FROM user_devices
            WHERE user_id = ? AND last_seen >= ?
            ORDER BY last_seen DESC
        ", [$userId, $cutoffTime]);
    }

    /**
     * Check device information consistency
     */
    private function checkDeviceConsistency($deviceInfo)
    {
        $result = [
            'isConsistent' => true,
            'flags' => []
        ];

        // Check for major changes in device characteristics
        // This would compare against historical device info

        return $result;
    }

    /**
     * Block device
     */
    public function blockDevice($deviceId, $reason = '', $blockedBy = null)
    {
        try {
            $this->db->execute("
                UPDATE user_devices
                SET is_blocked = true, blocked_reason = ?, blocked_by = ?, blocked_at = NOW()
                WHERE id = ?
            ", [$reason, $blockedBy, $deviceId]);

            $this->logger->info("Device blocked", [
                'device_id' => $deviceId,
                'reason' => $reason,
                'blocked_by' => $blockedBy
            ]);

            return true;
        } catch (\Exception $e) {
            $this->logger->error('Failed to block device: ' . $e->getMessage());
            return false;
        }
    }

    /**
     * Unblock device
     */
    public function unblockDevice($deviceId, $unblockedBy = null)
    {
        try {
            $this->db->execute("
                UPDATE user_devices
                SET is_blocked = false, blocked_reason = NULL, blocked_by = NULL, blocked_at = NULL
                WHERE id = ?
            ", [$deviceId]);

            $this->logger->info("Device unblocked", [
                'device_id' => $deviceId,
                'unblocked_by' => $unblockedBy
            ]);

            return true;
        } catch (\Exception $e) {
            $this->logger->error('Failed to unblock device: ' . $e->getMessage());
            return false;
        }
    }

    /**
     * Get user devices
     */
    public function getUserDevices($userId)
    {
        return $this->db->fetchAll("
            SELECT * FROM user_devices
            WHERE user_id = ?
            ORDER BY last_seen DESC
        ", [$userId]);
    }

    /**
     * Flag suspicious activity
     */
    private function flagSuspiciousActivity($userId, $activityType, $details)
    {
        try {
            $this->db->insert('suspicious_activity', [
                'user_id' => $userId,
                'activity_type' => $activityType,
                'details' => json_encode($details),
                'severity' => 'medium',
                'detected_at' => time()
            ]);

            $this->logger->warning("Suspicious activity flagged", [
                'user_id' => $userId,
                'activity_type' => $activityType,
                'details' => $details
            ]);
        } catch (\Exception $e) {
            $this->logger->error('Failed to flag suspicious activity: ' . $e->getMessage());
        }
    }

    /**
     * Get device statistics
     */
    public function getDeviceStats($userId)
    {
        return $this->db->fetchOne("
            SELECT
                COUNT(*) as total_devices,
                SUM(CASE WHEN is_blocked = true THEN 1 ELSE 0 END) as blocked_devices,
                SUM(CASE WHEN last_seen >= (NOW() - INTERVAL '7 DAY') THEN 1 ELSE 0 END) as active_devices,
                MAX(last_seen) as last_activity
            FROM user_devices
            WHERE user_id = ?
        ", [$userId]);
    }

    /**
     * Clean up old device records
     */
    public function cleanupOldDevices($daysOld = 365)
    {
        try {
            $cutoffDate = date('Y-m-d H:i:s', time() - ($daysOld * 24 * 60 * 60));

            $deleted = $this->db->execute("
                DELETE FROM user_devices
                WHERE last_seen < ? AND is_blocked = false
            ", [$cutoffDate]);

            $this->logger->info("Cleaned up old devices", [
                'deleted_count' => $deleted,
                'cutoff_date' => $cutoffDate
            ]);

            return $deleted;
        } catch (\Exception $e) {
            $this->logger->error('Failed to cleanup old devices: ' . $e->getMessage());
            return false;
        }
    }

    /**
     * Configure fingerprinting parameters
     */
    public function configure($config)
    {
        if (isset($config['maxDevicesPerUser'])) {
            $this->maxDevicesPerUser = $config['maxDevicesPerUser'];
        }
        if (isset($config['fingerprintTolerance'])) {
            $this->fingerprintTolerance = $config['fingerprintTolerance'];
        }
        if (isset($config['sessionTimeout'])) {
            $this->sessionTimeout = $config['sessionTimeout'];
        }
    }
}
?>
