<?php
namespace TPT\Core;

/**
 * GPS Spoofing Detection System
 * Detects and prevents GPS location spoofing attacks
 */
class GPSSpoofingDetector
{
    private $db;
    private $logger;
    private $maxSpeedKmh;
    private $maxAcceleration;
    private $minAccuracy;
    private $timeWindow;
    private $maxLocationHistory;

    public function __construct($db)
    {
        $this->db = $db;
        $this->logger = new Logger();

        // Configuration
        $this->maxSpeedKmh = 200; // Maximum realistic speed (km/h)
        $this->maxAcceleration = 10; // Maximum acceleration (m/s²)
        $this->minAccuracy = 100; // Minimum acceptable accuracy (meters)
        $this->timeWindow = 300; // Time window for analysis (seconds)
        $this->maxLocationHistory = 50; // Maximum location history to keep
    }

    /**
     * Analyze location update for spoofing indicators
     */
    public function analyzeLocation($userId, $locationData)
    {
        $analysis = [
            'isValid' => true,
            'riskLevel' => 'low',
            'flags' => [],
            'confidence' => 100,
            'recommendations' => []
        ];

        try {
            // Get recent location history
            $recentLocations = $this->getRecentLocations($userId, $this->timeWindow);

            // Perform various spoofing detection checks
            $speedCheck = $this->checkSpeedAnomaly($locationData, $recentLocations);
            $accelerationCheck = $this->checkAccelerationAnomaly($locationData, $recentLocations);
            $accuracyCheck = $this->checkAccuracyAnomaly($locationData);
            $patternCheck = $this->checkMovementPattern($locationData, $recentLocations);
            $deviceCheck = $this->checkDeviceConsistency($userId, $locationData);
            $timeCheck = $this->checkTimeAnomaly($locationData);

            // Combine results
            $analysis['flags'] = array_merge(
                $speedCheck['flags'],
                $accelerationCheck['flags'],
                $accuracyCheck['flags'],
                $patternCheck['flags'],
                $deviceCheck['flags'],
                $timeCheck['flags']
            );

            // Calculate overall risk level
            $analysis['riskLevel'] = $this->calculateRiskLevel([
                $speedCheck['risk'],
                $accelerationCheck['risk'],
                $accuracyCheck['risk'],
                $patternCheck['risk'],
                $deviceCheck['risk'],
                $timeCheck['risk']
            ]);

            // Calculate confidence score
            $analysis['confidence'] = $this->calculateConfidence($analysis['flags']);

            // Generate recommendations
            $analysis['recommendations'] = $this->generateRecommendations($analysis['flags']);

            // Determine if location is valid
            $analysis['isValid'] = $this->shouldAcceptLocation($analysis);

            // Store analysis result
            $this->storeLocationAnalysis($userId, $locationData, $analysis);

            // Log suspicious activity
            if ($analysis['riskLevel'] !== 'low') {
                $this->logSuspiciousActivity($userId, $locationData, $analysis);
            }

        } catch (\Exception $e) {
            $this->logger->error('GPS spoofing analysis failed: ' . $e->getMessage());
            $analysis['isValid'] = false;
            $analysis['flags'][] = 'analysis_error';
            $analysis['recommendations'][] = 'Manual review required due to analysis error';
        }

        return $analysis;
    }

    /**
     * Check for unrealistic speed changes
     */
    private function checkSpeedAnomaly($currentLocation, $recentLocations)
    {
        $result = ['risk' => 'low', 'flags' => []];

        if (empty($recentLocations)) {
            return $result;
        }

        $lastLocation = end($recentLocations);
        $timeDiff = ($currentLocation['timestamp'] - $lastLocation['timestamp']) / 1000; // seconds
        $distance = $this->calculateDistance(
            $lastLocation['latitude'], $lastLocation['longitude'],
            $currentLocation['latitude'], $currentLocation['longitude']
        );

        if ($timeDiff > 0) {
            $speedKmh = ($distance / $timeDiff) * 3.6; // Convert m/s to km/h

            if ($speedKmh > $this->maxSpeedKmh) {
                $result['risk'] = 'high';
                $result['flags'][] = 'excessive_speed';
                $result['flags'][] = "speed_{$speedKmh}kmh";
            } elseif ($speedKmh > $this->maxSpeedKmh * 0.8) {
                $result['risk'] = 'medium';
                $result['flags'][] = 'high_speed';
            }
        }

        return $result;
    }

    /**
     * Check for unrealistic acceleration
     */
    private function checkAccelerationAnomaly($currentLocation, $recentLocations)
    {
        $result = ['risk' => 'low', 'flags' => []];

        if (count($recentLocations) < 2) {
            return $result;
        }

        // Calculate acceleration from last two points
        $locations = array_slice($recentLocations, -2);
        $locations[] = $currentLocation;

        $speeds = [];
        for ($i = 1; $i < count($locations); $i++) {
            $prev = $locations[$i - 1];
            $curr = $locations[$i];
            $timeDiff = ($curr['timestamp'] - $prev['timestamp']) / 1000;
            $distance = $this->calculateDistance(
                $prev['latitude'], $prev['longitude'],
                $curr['latitude'], $curr['longitude']
            );

            if ($timeDiff > 0) {
                $speeds[] = $distance / $timeDiff; // m/s
            }
        }

        if (count($speeds) >= 2) {
            $acceleration = abs($speeds[1] - $speeds[0]);

            if ($acceleration > $this->maxAcceleration) {
                $result['risk'] = 'high';
                $result['flags'][] = 'excessive_acceleration';
                $result['flags'][] = "acceleration_{$acceleration}mps2";
            } elseif ($acceleration > $this->maxAcceleration * 0.7) {
                $result['risk'] = 'medium';
                $result['flags'][] = 'high_acceleration';
            }
        }

        return $result;
    }

    /**
     * Check GPS accuracy
     */
    private function checkAccuracyAnomaly($locationData)
    {
        $result = ['risk' => 'low', 'flags' => []];

        $accuracy = $locationData['accuracy'] ?? 999;

        if ($accuracy > $this->minAccuracy) {
            $result['risk'] = 'medium';
            $result['flags'][] = 'poor_accuracy';
            $result['flags'][] = "accuracy_{$accuracy}m";
        }

        if ($accuracy > $this->minAccuracy * 2) {
            $result['risk'] = 'high';
            $result['flags'][] = 'very_poor_accuracy';
        }

        return $result;
    }

    /**
     * Check movement patterns for anomalies
     */
    private function checkMovementPattern($currentLocation, $recentLocations)
    {
        $result = ['risk' => 'low', 'flags' => []];

        if (count($recentLocations) < 3) {
            return $result;
        }

        // Check for teleportation (sudden jumps)
        $lastLocation = end($recentLocations);
        $distance = $this->calculateDistance(
            $lastLocation['latitude'], $lastLocation['longitude'],
            $currentLocation['latitude'], $currentLocation['longitude']
        );

        $timeDiff = ($currentLocation['timestamp'] - $lastLocation['timestamp']) / 1000;
        $maxReasonableDistance = ($this->maxSpeedKmh / 3.6) * $timeDiff; // Max distance in meters

        if ($distance > $maxReasonableDistance * 2) {
            $result['risk'] = 'high';
            $result['flags'][] = 'teleportation_detected';
            $result['flags'][] = "jump_{$distance}m";
        }

        // Check for circular movement (possible GPS jamming/spoofing)
        $center = $this->calculateCentroid($recentLocations);
        $radius = $this->calculateMaxRadius($recentLocations, $center);

        if ($radius < 10 && count($recentLocations) > 5) { // Within 10m radius for extended period
            $result['risk'] = 'medium';
            $result['flags'][] = 'circular_movement';
            $result['flags'][] = "radius_{$radius}m";
        }

        return $result;
    }

    /**
     * Check device consistency
     */
    private function checkDeviceConsistency($userId, $locationData)
    {
        $result = ['risk' => 'low', 'flags' => []];

        // Check if device fingerprint is consistent
        $deviceInfo = $this->getDeviceFingerprint($userId);

        if ($deviceInfo) {
            $currentFingerprint = $this->generateDeviceFingerprint($locationData);

            if ($deviceInfo['fingerprint'] !== $currentFingerprint) {
                $result['risk'] = 'medium';
                $result['flags'][] = 'device_fingerprint_mismatch';
            }

            // Check for rapid device changes
            $lastChange = strtotime($deviceInfo['last_updated']);
            $timeSinceChange = time() - $lastChange;

            if ($timeSinceChange < 3600) { // Changed within last hour
                $result['risk'] = 'high';
                $result['flags'][] = 'rapid_device_change';
            }
        }

        return $result;
    }

    /**
     * Check for time anomalies
     */
    private function checkTimeAnomaly($locationData)
    {
        $result = ['risk' => 'low', 'flags' => []];

        $timestamp = $locationData['timestamp'] / 1000; // Convert to seconds
        $currentTime = time();
        $timeDiff = abs($currentTime - $timestamp);

        // Allow 5 minute tolerance for clock differences
        if ($timeDiff > 300) {
            $result['risk'] = 'medium';
            $result['flags'][] = 'time_anomaly';
            $result['flags'][] = "time_diff_{$timeDiff}s";
        }

        if ($timeDiff > 3600) { // More than 1 hour difference
            $result['risk'] = 'high';
            $result['flags'][] = 'severe_time_anomaly';
        }

        return $result;
    }

    /**
     * Calculate distance between two points using Haversine formula
     */
    private function calculateDistance($lat1, $lon1, $lat2, $lon2)
    {
        $earthRadius = 6371000; // Earth's radius in meters

        $latDelta = deg2rad($lat2 - $lat1);
        $lonDelta = deg2rad($lon2 - $lon1);

        $a = sin($latDelta / 2) * sin($latDelta / 2) +
            cos(deg2rad($lat1)) * cos(deg2rad($lat2)) *
            sin($lonDelta / 2) * sin($lonDelta / 2);

        $c = 2 * atan2(sqrt($a), sqrt(1 - $a));

        return $earthRadius * $c;
    }

    /**
     * Calculate centroid of location points
     */
    private function calculateCentroid($locations)
    {
        $latSum = 0;
        $lonSum = 0;
        $count = count($locations);

        foreach ($locations as $location) {
            $latSum += $location['latitude'];
            $lonSum += $location['longitude'];
        }

        return [
            'latitude' => $latSum / $count,
            'longitude' => $lonSum / $count
        ];
    }

    /**
     * Calculate maximum radius from centroid
     */
    private function calculateMaxRadius($locations, $centroid)
    {
        $maxRadius = 0;

        foreach ($locations as $location) {
            $distance = $this->calculateDistance(
                $centroid['latitude'], $centroid['longitude'],
                $location['latitude'], $location['longitude']
            );
            $maxRadius = max($maxRadius, $distance);
        }

        return $maxRadius;
    }

    /**
     * Calculate overall risk level from individual checks
     */
    private function calculateRiskLevel($riskLevels)
    {
        $riskScores = [
            'low' => 1,
            'medium' => 2,
            'high' => 3
        ];

        $totalScore = 0;
        foreach ($riskLevels as $level) {
            $totalScore += $riskScores[$level] ?? 1;
        }

        $averageScore = $totalScore / count($riskLevels);

        if ($averageScore >= 2.5) return 'high';
        if ($averageScore >= 1.5) return 'medium';
        return 'low';
    }

    /**
     * Calculate confidence score based on flags
     */
    private function calculateConfidence($flags)
    {
        $baseConfidence = 100;
        $penaltyPerFlag = 10;

        $confidence = max(0, $baseConfidence - (count($flags) * $penaltyPerFlag));

        // Additional penalties for high-risk flags
        $highRiskFlags = ['excessive_speed', 'teleportation_detected', 'severe_time_anomaly'];
        foreach ($flags as $flag) {
            if (in_array($flag, $highRiskFlags)) {
                $confidence = max(0, $confidence - 15);
            }
        }

        return $confidence;
    }

    /**
     * Generate recommendations based on flags
     */
    private function generateRecommendations($flags)
    {
        $recommendations = [];

        foreach ($flags as $flag) {
            switch ($flag) {
                case 'excessive_speed':
                    $recommendations[] = 'Verify vehicle capabilities and route conditions';
                    break;
                case 'teleportation_detected':
                    $recommendations[] = 'Check GPS signal strength and device location services';
                    break;
                case 'poor_accuracy':
                    $recommendations[] = 'Move to an open area with clear sky view for better GPS accuracy';
                    break;
                case 'circular_movement':
                    $recommendations[] = 'Check for GPS jamming or spoofing in the area';
                    break;
                case 'device_fingerprint_mismatch':
                    $recommendations[] = 'Verify device authenticity and recent changes';
                    break;
                case 'time_anomaly':
                    $recommendations[] = 'Synchronize device clock with network time';
                    break;
                case 'rapid_device_change':
                    $recommendations[] = 'Monitor for potential account sharing or device theft';
                    break;
            }
        }

        return array_unique($recommendations);
    }

    /**
     * Determine if location should be accepted
     */
    private function shouldAcceptLocation($analysis)
    {
        // Reject if high risk or very low confidence
        if ($analysis['riskLevel'] === 'high' || $analysis['confidence'] < 30) {
            return false;
        }

        // Accept if low risk and reasonable confidence
        if ($analysis['riskLevel'] === 'low' && $analysis['confidence'] > 70) {
            return true;
        }

        // For medium risk, check specific conditions
        if ($analysis['riskLevel'] === 'medium') {
            $criticalFlags = ['excessive_speed', 'teleportation_detected', 'severe_time_anomaly'];
            $hasCriticalFlags = array_intersect($analysis['flags'], $criticalFlags);

            return empty($hasCriticalFlags) && $analysis['confidence'] > 50;
        }

        return true; // Default to accept for edge cases
    }

    /**
     * Get recent location history for user
     */
    private function getRecentLocations($userId, $timeWindowSeconds)
    {
        $cutoffTime = time() - $timeWindowSeconds;

        return $this->db->fetchAll("
            SELECT latitude, longitude, accuracy, timestamp
            FROM location_history
            WHERE user_id = ? AND timestamp >= ?
            ORDER BY timestamp DESC
            LIMIT ?
        ", [$userId, $cutoffTime * 1000, $this->maxLocationHistory]);
    }

    /**
     * Store location analysis result
     */
    private function storeLocationAnalysis($userId, $locationData, $analysis)
    {
        try {
            $this->db->insert('location_analysis', [
                'user_id' => $userId,
                'latitude' => $locationData['latitude'],
                'longitude' => $locationData['longitude'],
                'accuracy' => $locationData['accuracy'] ?? null,
                'timestamp' => $locationData['timestamp'],
                'risk_level' => $analysis['riskLevel'],
                'flags' => json_encode($analysis['flags']),
                'confidence' => $analysis['confidence'],
                'is_valid' => $analysis['isValid'],
                'recommendations' => json_encode($analysis['recommendations'])
            ]);

            // Clean up old analysis records (keep last 1000 per user)
            $this->db->execute("
                DELETE FROM location_analysis
                WHERE user_id = ? AND id NOT IN (
                    SELECT id FROM (
                        SELECT id FROM location_analysis
                        WHERE user_id = ?
                        ORDER BY timestamp DESC
                        LIMIT 1000
                    ) latest
                )
            ", [$userId, $userId]);

        } catch (\Exception $e) {
            $this->logger->error('Failed to store location analysis: ' . $e->getMessage());
        }
    }

    /**
     * Log suspicious activity
     */
    private function logSuspiciousActivity($userId, $locationData, $analysis)
    {
        $this->logger->warning('GPS spoofing detected', [
            'user_id' => $userId,
            'location' => $locationData,
            'analysis' => $analysis,
            'timestamp' => time()
        ]);

        // Store in suspicious_activity table
        try {
            $this->db->insert('suspicious_activity', [
                'user_id' => $userId,
                'activity_type' => 'gps_spoofing',
                'details' => json_encode([
                    'location' => $locationData,
                    'analysis' => $analysis
                ]),
                'severity' => $analysis['riskLevel'],
                'detected_at' => time()
            ]);
        } catch (\Exception $e) {
            $this->logger->error('Failed to log suspicious activity: ' . $e->getMessage());
        }
    }

    /**
     * Get device fingerprint for user
     */
    private function getDeviceFingerprint($userId)
    {
        return $this->db->fetchOne("
            SELECT fingerprint, last_updated
            FROM device_fingerprints
            WHERE user_id = ?
            ORDER BY last_updated DESC
            LIMIT 1
        ", [$userId]);
    }

    /**
     * Generate device fingerprint from location data
     */
    private function generateDeviceFingerprint($locationData)
    {
        // Create a simple fingerprint based on available device characteristics
        $fingerprint = '';

        if (isset($locationData['device_info'])) {
            $deviceInfo = $locationData['device_info'];
            $fingerprint = md5(
                ($deviceInfo['platform'] ?? '') .
                ($deviceInfo['userAgent'] ?? '') .
                ($deviceInfo['language'] ?? '') .
                ($deviceInfo['timezone'] ?? '')
            );
        }

        return $fingerprint;
    }

    /**
     * Update device fingerprint
     */
    public function updateDeviceFingerprint($userId, $locationData)
    {
        $fingerprint = $this->generateDeviceFingerprint($locationData);

        if (!empty($fingerprint)) {
            try {
                $this->db->execute("
                    INSERT INTO device_fingerprints (user_id, fingerprint, last_updated)
                    VALUES (?, ?, NOW())
                    ON DUPLICATE KEY UPDATE
                    fingerprint = VALUES(fingerprint),
                    last_updated = NOW()
                ", [$userId, $fingerprint]);
            } catch (\Exception $e) {
                $this->logger->error('Failed to update device fingerprint: ' . $e->getMessage());
            }
        }
    }

    /**
     * Get spoofing statistics for user
     */
    public function getSpoofingStats($userId, $days = 30)
    {
        $cutoffTime = time() - ($days * 24 * 60 * 60);

        return $this->db->fetchOne("
            SELECT
                COUNT(*) as total_locations,
                SUM(CASE WHEN risk_level = 'high' THEN 1 ELSE 0 END) as high_risk_count,
                SUM(CASE WHEN risk_level = 'medium' THEN 1 ELSE 0 END) as medium_risk_count,
                SUM(CASE WHEN risk_level = 'low' THEN 1 ELSE 0 END) as low_risk_count,
                AVG(confidence) as avg_confidence,
                SUM(CASE WHEN is_valid = false THEN 1 ELSE 0 END) as rejected_count
            FROM location_analysis
            WHERE user_id = ? AND timestamp >= ?
        ", [$userId, $cutoffTime * 1000]);
    }

    /**
     * Get suspicious activity report
     */
    public function getSuspiciousActivityReport($days = 7)
    {
        $cutoffTime = time() - ($days * 24 * 60 * 60);

        return $this->db->fetchAll("
            SELECT
                sa.*,
                u.email as user_email,
                u.first_name,
                u.last_name
            FROM suspicious_activity sa
            JOIN users u ON sa.user_id = u.id
            WHERE sa.detected_at >= ?
            ORDER BY sa.detected_at DESC
        ", [$cutoffTime]);
    }

    /**
     * Configure detection parameters
     */
    public function configure($config)
    {
        if (isset($config['maxSpeedKmh'])) {
            $this->maxSpeedKmh = $config['maxSpeedKmh'];
        }
        if (isset($config['maxAcceleration'])) {
            $this->maxAcceleration = $config['maxAcceleration'];
        }
        if (isset($config['minAccuracy'])) {
            $this->minAccuracy = $config['minAccuracy'];
        }
        if (isset($config['timeWindow'])) {
            $this->timeWindow = $config['timeWindow'];
        }
        if (isset($config['maxLocationHistory'])) {
            $this->maxLocationHistory = $config['maxLocationHistory'];
        }
    }

    /**
     * Reset user location history (for testing)
     */
    public function resetUserHistory($userId)
    {
        $this->db->execute("DELETE FROM location_history WHERE user_id = ?", [$userId]);
        $this->db->execute("DELETE FROM location_analysis WHERE user_id = ?", [$userId]);
        $this->db->execute("DELETE FROM device_fingerprints WHERE user_id = ?", [$userId]);
    }
}
?>
