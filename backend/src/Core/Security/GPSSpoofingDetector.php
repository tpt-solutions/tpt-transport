<?php
namespace TPT\Core\Security;

use TPT\Core\Database;
use TPT\Core\Audit\AuditLogger;
use TPT\Core\Logger;

/**
 * GPS Spoofing Detection System
 * Advanced detection of GPS spoofing and location manipulation
 */
class GPSSpoofingDetector
{
    private $db;
    private $auditLogger;
    private $logger;
    private $config;

    public function __construct()
    {
        $this->db = Database::getInstance();
        $this->auditLogger = new AuditLogger();
        $this->logger = new Logger();

        $this->config = [
            'enabled' => true,
            'risk_thresholds' => [
                'low' => 0.3,
                'medium' => 0.6,
                'high' => 0.8,
                'critical' => 0.95
            ],
            'speed_limits' => [
                'max_speed_kmh' => 200, // Commercial airliner speed
                'max_acceleration' => 50, // m/s² (0-100km/h in 2 seconds)
                'max_instant_speed' => 300 // km/h (impossible for ground vehicles)
            ],
            'accuracy_checks' => [
                'min_accuracy_meters' => 5,
                'max_accuracy_meters' => 100,
                'suspicious_accuracy' => 1, // Too precise
                'poor_accuracy_threshold' => 50
            ],
            'time_checks' => [
                'max_time_jump_seconds' => 300, // 5 minutes
                'min_time_interval_ms' => 100, // Minimum realistic interval
                'max_time_interval_ms' => 300000 // 5 minutes
            ],
            'distance_checks' => [
                'max_distance_per_second' => 83.33, // ~300 km/h in m/s
                'teleport_distance_threshold' => 1000, // 1km instant jump
                'impossible_distance_threshold' => 5000 // 5km instant jump
            ],
            'altitude_checks' => [
                'max_altitude_change_per_second' => 50, // m/s
                'suspicious_altitude' => 10000, // 10km above ground
                'impossible_altitude' => 20000 // 20km (commercial jet ceiling)
            ],
            'pattern_checks' => [
                'min_samples_for_pattern' => 5,
                'max_identical_locations' => 3,
                'grid_pattern_threshold' => 0.8,
                'circular_pattern_threshold' => 0.7
            ],
            'device_checks' => [
                'max_devices_per_location' => 5,
                'device_cluster_radius' => 10, // meters
                'suspicious_device_count' => 10
            ],
            'auto_block_threshold' => 0.9,
            'require_manual_review_threshold' => 0.7,
            'learning_enabled' => true
        ];
    }

    /**
     * Analyze location data for GPS spoofing
     */
    public function analyzeLocation($locationData)
    {
        $startTime = microtime(true);

        $analysis = [
            'location_id' => $locationData['id'] ?? null,
            'user_id' => $locationData['user_id'],
            'trip_id' => $locationData['trip_id'] ?? null,
            'latitude' => $locationData['latitude'],
            'longitude' => $locationData['longitude'],
            'accuracy' => $locationData['accuracy'] ?? null,
            'altitude' => $locationData['altitude'] ?? null,
            'speed' => $locationData['speed'] ?? null,
            'heading' => $locationData['heading'] ?? null,
            'timestamp' => $locationData['timestamp'],
            'risk_score' => 0.0,
            'risk_level' => 'low',
            'risk_factors' => [],
            'recommendations' => [],
            'analysis_time_ms' => 0,
            'is_spoofed' => false,
            'confidence' => 0.0
        ];

        try {
            // 1. Accuracy analysis
            $accuracyRisk = $this->analyzeAccuracy($locationData);
            $analysis['risk_score'] += $accuracyRisk['score'];
            $analysis['risk_factors'] = array_merge($analysis['risk_factors'], $accuracyRisk['factors']);

            // 2. Speed and physics analysis
            $physicsRisk = $this->analyzePhysics($locationData);
            $analysis['risk_score'] += $physicsRisk['score'];
            $analysis['risk_factors'] = array_merge($analysis['risk_factors'], $physicsRisk['factors']);

            // 3. Time analysis
            $timeRisk = $this->analyzeTimePatterns($locationData);
            $analysis['risk_score'] += $timeRisk['score'];
            $analysis['risk_factors'] = array_merge($analysis['risk_factors'], $timeRisk['factors']);

            // 4. Distance and movement analysis
            $distanceRisk = $this->analyzeDistanceMovement($locationData);
            $analysis['risk_score'] += $distanceRisk['score'];
            $analysis['risk_factors'] = array_merge($analysis['risk_factors'], $distanceRisk['factors']);

            // 5. Altitude analysis
            if (isset($locationData['altitude'])) {
                $altitudeRisk = $this->analyzeAltitude($locationData);
                $analysis['risk_score'] += $altitudeRisk['score'];
                $analysis['risk_factors'] = array_merge($analysis['risk_factors'], $altitudeRisk['factors']);
            }

            // 6. Pattern analysis
            $patternRisk = $this->analyzePatterns($locationData);
            $analysis['risk_score'] += $patternRisk['score'];
            $analysis['risk_factors'] = array_merge($analysis['risk_factors'], $patternRisk['factors']);

            // 7. Device clustering analysis
            $deviceRisk = $this->analyzeDeviceClustering($locationData);
            $analysis['risk_score'] += $deviceRisk['score'];
            $analysis['risk_factors'] = array_merge($analysis['risk_factors'], $deviceRisk['factors']);

            // 8. Historical comparison
            $historicalRisk = $this->analyzeHistoricalPatterns($locationData);
            $analysis['risk_score'] += $historicalRisk['score'];
            $analysis['risk_factors'] = array_merge($analysis['risk_factors'], $historicalRisk['factors']);

            // 9. Environmental validation
            $environmentalRisk = $this->analyzeEnvironmentalData($locationData);
            $analysis['risk_score'] += $environmentalRisk['score'];
            $analysis['risk_factors'] = array_merge($analysis['risk_factors'], $environmentalRisk['factors']);

            // Normalize risk score (0.0 to 1.0)
            $analysis['risk_score'] = min(1.0, max(0.0, $analysis['risk_score']));

            // Determine risk level
            $analysis['risk_level'] = $this->calculateRiskLevel($analysis['risk_score']);

            // Calculate confidence
            $analysis['confidence'] = $this->calculateConfidence($analysis);

            // Generate recommendations
            $analysis['recommendations'] = $this->generateRecommendations($analysis);

            // Determine spoofing status
            $analysis['is_spoofed'] = $analysis['risk_score'] >= $this->config['auto_block_threshold'];

            // Store analysis results
            $this->storeAnalysisResults($analysis, $locationData);

        } catch (\Exception $e) {
            $this->logger->error('GPS analysis error: ' . $e->getMessage(), $locationData);
            $analysis['error'] = $e->getMessage();
        }

        $analysis['analysis_time_ms'] = round((microtime(true) - $startTime) * 1000, 2);

        // Audit the analysis
        $this->auditAnalysis($analysis, $locationData);

        return $analysis;
    }

    /**
     * Analyze GPS accuracy for spoofing indicators
     */
    private function analyzeAccuracy($location)
    {
        $risk = ['score' => 0.0, 'factors' => []];

        if (!isset($location['accuracy'])) {
            $risk['score'] += 0.2;
            $risk['factors'][] = "No accuracy data provided";
            return $risk;
        }

        $accuracy = $location['accuracy'];

        // Too precise accuracy (suspicious)
        if ($accuracy < $this->config['accuracy_checks']['suspicious_accuracy']) {
            $risk['score'] += 0.8;
            $risk['factors'][] = "Unrealistically precise accuracy: {$accuracy}m";
        }

        // Poor accuracy (could indicate spoofing)
        if ($accuracy > $this->config['accuracy_checks']['poor_accuracy_threshold']) {
            $risk['score'] += 0.3;
            $risk['factors'][] = "Poor accuracy: {$accuracy}m (may indicate indoor or spoofed location)";
        }

        // Accuracy outside normal range
        if ($accuracy < $this->config['accuracy_checks']['min_accuracy_meters'] ||
            $accuracy > $this->config['accuracy_checks']['max_accuracy_meters']) {
            $risk['score'] += 0.4;
            $risk['factors'][] = "Accuracy outside normal range: {$accuracy}m";
        }

        return $risk;
    }

    /**
     * Analyze physical impossibility (speed, acceleration)
     */
    private function analyzePhysics($location)
    {
        $risk = ['score' => 0.0, 'factors' => []];

        // Get previous location for speed calculation
        $previousLocation = $this->getPreviousLocation($location['user_id'], $location['trip_id']);

        if ($previousLocation) {
            $distance = $this->calculateDistance(
                $location['latitude'], $location['longitude'],
                $previousLocation['latitude'], $previousLocation['longitude']
            );

            $timeDiff = abs($location['timestamp'] - $previousLocation['timestamp']) / 1000; // seconds

            if ($timeDiff > 0) {
                $speed = $distance / $timeDiff; // m/s
                $speedKmh = $speed * 3.6; // km/h

                // Impossible speed
                if ($speed > $this->config['speed_limits']['max_speed_kmh'] / 3.6) {
                    $risk['score'] += 0.9;
                    $risk['factors'][] = "Impossible speed: {$speedKmh} km/h";
                }

                // Suspicious speed
                if ($speed > $this->config['speed_limits']['max_distance_per_second']) {
                    $risk['score'] += 0.7;
                    $risk['factors'][] = "Suspicious speed: {$speedKmh} km/h";
                }

                // Calculate acceleration if we have speed data
                if (isset($location['speed']) && isset($previousLocation['speed'])) {
                    $speedChange = abs($location['speed'] - $previousLocation['speed']);
                    $acceleration = $speedChange / $timeDiff; // m/s²

                    if ($acceleration > $this->config['speed_limits']['max_acceleration']) {
                        $risk['score'] += 0.6;
                        $risk['factors'][] = "Impossible acceleration: {$acceleration} m/s²";
                    }
                }
            }
        }

        // Check reported speed vs calculated speed
        if (isset($location['speed'])) {
            $reportedSpeedKmh = $location['speed'] * 3.6;

            if ($reportedSpeedKmh > $this->config['speed_limits']['max_instant_speed']) {
                $risk['score'] += 0.8;
                $risk['factors'][] = "Impossible reported speed: {$reportedSpeedKmh} km/h";
            }
        }

        return $risk;
    }

    /**
     * Analyze time patterns for spoofing
     */
    private function analyzeTimePatterns($location)
    {
        $risk = ['score' => 0.0, 'factors' => []];

        $timestamp = $location['timestamp'];

        // Check for future timestamps
        if ($timestamp > time() * 1000 + 60000) { // More than 1 minute in future
            $risk['score'] += 0.9;
            $risk['factors'][] = "Future timestamp detected";
        }

        // Check for timestamps too far in past
        if ($timestamp < time() * 1000 - 86400000) { // More than 24 hours ago
            $risk['score'] += 0.7;
            $risk['factors'][] = "Timestamp too far in past";
        }

        // Get recent locations for time pattern analysis
        $recentLocations = $this->getRecentLocations($location['user_id'], 10);

        if (count($recentLocations) >= 2) {
            $timeIntervals = [];
            for ($i = 1; $i < count($recentLocations); $i++) {
                $interval = $recentLocations[$i]['timestamp'] - $recentLocations[$i-1]['timestamp'];
                $timeIntervals[] = $interval;
            }

            $avgInterval = array_sum($timeIntervals) / count($timeIntervals);

            // Check for suspicious time jumps
            if ($avgInterval > $this->config['time_checks']['max_time_jump_seconds'] * 1000) {
                $risk['score'] += 0.5;
                $risk['factors'][] = "Irregular time intervals detected";
            }

            // Check for too frequent updates (possible automated spoofing)
            if ($avgInterval < $this->config['time_checks']['min_time_interval_ms']) {
                $risk['score'] += 0.4;
                $risk['factors'][] = "Unusually frequent location updates";
            }
        }

        return $risk;
    }

    /**
     * Analyze distance and movement patterns
     */
    private function analyzeDistanceMovement($location)
    {
        $risk = ['score' => 0.0, 'factors' => []];

        $previousLocation = $this->getPreviousLocation($location['user_id'], $location['trip_id']);

        if ($previousLocation) {
            $distance = $this->calculateDistance(
                $location['latitude'], $location['longitude'],
                $previousLocation['latitude'], $previousLocation['longitude']
            );

            $timeDiff = abs($location['timestamp'] - $previousLocation['timestamp']) / 1000;

            if ($timeDiff > 0) {
                $speed = $distance / $timeDiff;

                // Teleportation detection
                if ($distance > $this->config['distance_checks']['teleport_distance_threshold'] &&
                    $timeDiff < 10) { // Instant jump
                    $risk['score'] += 0.8;
                    $risk['factors'][] = "Teleportation detected: {$distance}m in {$timeDiff}s";
                }

                // Impossible distance
                if ($distance > $this->config['distance_checks']['impossible_distance_threshold']) {
                    $risk['score'] += 0.9;
                    $risk['factors'][] = "Impossible distance traveled: {$distance}m";
                }
            }
        }

        // Check for identical locations (stationary spoofing)
        $identicalLocations = $this->db->fetchValue("
            SELECT COUNT(*) FROM trip_locations
            WHERE user_id = ? AND latitude = ? AND longitude = ?
            AND created_at >= DATE_SUB(NOW(), INTERVAL 1 HOUR)
        ", [$location['user_id'], $location['latitude'], $location['longitude']]);

        if ($identicalLocations > $this->config['pattern_checks']['max_identical_locations']) {
            $risk['score'] += 0.6;
            $risk['factors'][] = "Multiple identical locations: {$identicalLocations} times";
        }

        return $risk;
    }

    /**
     * Analyze altitude patterns
     */
    private function analyzeAltitude($location)
    {
        $risk = ['score' => 0.0, 'factors' => []];

        $altitude = $location['altitude'];

        // Suspicious altitude
        if ($altitude > $this->config['altitude_checks']['suspicious_altitude']) {
            $risk['score'] += 0.7;
            $risk['factors'][] = "Suspicious altitude: {$altitude}m";
        }

        // Impossible altitude
        if ($altitude > $this->config['altitude_checks']['impossible_altitude']) {
            $risk['score'] += 0.9;
            $risk['factors'][] = "Impossible altitude: {$altitude}m";
        }

        // Check altitude changes
        $previousLocation = $this->getPreviousLocation($location['user_id'], $location['trip_id']);

        if ($previousLocation && isset($previousLocation['altitude'])) {
            $altitudeChange = abs($altitude - $previousLocation['altitude']);
            $timeDiff = abs($location['timestamp'] - $previousLocation['timestamp']) / 1000;

            if ($timeDiff > 0) {
                $altitudeChangeRate = $altitudeChange / $timeDiff;

                if ($altitudeChangeRate > $this->config['altitude_checks']['max_altitude_change_per_second']) {
                    $risk['score'] += 0.8;
                    $risk['factors'][] = "Impossible altitude change rate: {$altitudeChangeRate} m/s";
                }
            }
        }

        return $risk;
    }

    /**
     * Analyze location patterns for spoofing
     */
    private function analyzePatterns($location)
    {
        $risk = ['score' => 0.0, 'factors' => []];

        // Get recent locations for pattern analysis
        $recentLocations = $this->getRecentLocations($location['user_id'], 20);

        if (count($recentLocations) >= $this->config['pattern_checks']['min_samples_for_pattern']) {
            // Check for grid patterns (common in spoofing)
            if ($this->detectGridPattern($recentLocations)) {
                $risk['score'] += 0.7;
                $risk['factors'][] = "Grid pattern detected in location data";
            }

            // Check for circular patterns
            if ($this->detectCircularPattern($recentLocations)) {
                $risk['score'] += 0.6;
                $risk['factors'][] = "Circular movement pattern detected";
            }

            // Check for repetitive patterns
            if ($this->detectRepetitivePattern($recentLocations)) {
                $risk['score'] += 0.5;
                $risk['factors'][] = "Repetitive location pattern detected";
            }
        }

        return $risk;
    }

    /**
     * Analyze device clustering
     */
    private function analyzeDeviceClustering($location)
    {
        $risk = ['score' => 0.0, 'factors' => []];

        // Count devices at this location
        $deviceCount = $this->db->fetchValue("
            SELECT COUNT(DISTINCT device_fingerprint) FROM trip_locations
            WHERE latitude BETWEEN ? AND ?
            AND longitude BETWEEN ? AND ?
            AND created_at >= DATE_SUB(NOW(), INTERVAL 1 HOUR)
        ", [
            $location['latitude'] - 0.0001, $location['latitude'] + 0.0001,
            $location['longitude'] - 0.0001, $location['longitude'] + 0.0001
        ]);

        if ($deviceCount > $this->config['device_checks']['suspicious_device_count']) {
            $risk['score'] += 0.8;
            $risk['factors'][] = "Unusual device clustering: {$deviceCount} devices at same location";
        }

        return $risk;
    }

    /**
     * Analyze historical patterns
     */
    private function analyzeHistoricalPatterns($location)
    {
        $risk = ['score' => 0.0, 'factors' => []];

        // Check if location is in user's typical area
        $typicalLocations = $this->getUserTypicalLocations($location['user_id']);

        if (!empty($typicalLocations)) {
            $isInTypicalArea = false;
            foreach ($typicalLocations as $typical) {
                $distance = $this->calculateDistance(
                    $location['latitude'], $location['longitude'],
                    $typical['latitude'], $typical['longitude']
                );

                if ($distance < 50000) { // Within 50km of typical area
                    $isInTypicalArea = true;
                    break;
                }
            }

            if (!$isInTypicalArea) {
                $risk['score'] += 0.4;
                $risk['factors'][] = "Location outside user's typical area";
            }
        }

        return $risk;
    }

    /**
     * Analyze environmental data
     */
    private function analyzeEnvironmentalData($location)
    {
        $risk = ['score' => 0.0, 'factors' => []];

        // Check if location is in water (impossible for ground transport)
        if ($this->isLocationInWater($location['latitude'], $location['longitude'])) {
            $risk['score'] += 0.9;
            $risk['factors'][] = "Location appears to be in water";
        }

        // Check if location is at impossible coordinates
        if (!$this->isValidCoordinates($location['latitude'], $location['longitude'])) {
            $risk['score'] += 1.0;
            $risk['factors'][] = "Invalid coordinates";
        }

        return $risk;
    }

    /**
     * Calculate risk level from score
     */
    private function calculateRiskLevel($score)
    {
        if ($score >= $this->config['risk_thresholds']['critical']) {
            return 'critical';
        } elseif ($score >= $this->config['risk_thresholds']['high']) {
            return 'high';
        } elseif ($score >= $this->config['risk_thresholds']['medium']) {
            return 'medium';
        } else {
            return 'low';
        }
    }

    /**
     * Calculate confidence in the analysis
     */
    private function calculateConfidence($analysis)
    {
        $factorCount = count($analysis['risk_factors']);
        $score = $analysis['risk_score'];

        // Higher confidence with more factors and higher scores
        $confidence = min(1.0, ($factorCount * 0.1) + ($score * 0.5));

        return round($confidence, 2);
    }

    /**
     * Generate recommendations based on analysis
     */
    private function generateRecommendations($analysis)
    {
        $recommendations = [];

        if ($analysis['is_spoofed']) {
            $recommendations[] = "BLOCK: GPS spoofing detected - location rejected";
            $recommendations[] = "ALERT: Notify user of suspicious location activity";
            $recommendations[] = "INVESTIGATE: Manual review of user's location history";
        } elseif ($analysis['risk_level'] === 'high') {
            $recommendations[] = "VERIFY: Request additional location verification";
            $recommendations[] = "MONITOR: Add user to enhanced GPS monitoring";
            $recommendations[] = "LIMIT: Apply rate limiting to location updates";
        } elseif ($analysis['risk_level'] === 'medium') {
            $recommendations[] = "WARN: Notify user of unusual location activity";
            $recommendations[] = "LOG: Increased logging for this user";
        }

        // Specific recommendations based on risk factors
        foreach ($analysis['risk_factors'] as $factor) {
            if (strpos($factor, 'impossible') !== false) {
                $recommendations[] = "PHYSICS: Location violates physical laws";
            }
            if (strpos($factor, 'teleportation') !== false) {
                $recommendations[] = "MOVEMENT: Investigate sudden location jumps";
            }
            if (strpos($factor, 'pattern') !== false) {
                $recommendations[] = "PATTERN: Automated spoofing pattern detected";
            }
        }

        return array_unique($recommendations);
    }

    /**
     * Store analysis results
     */
    private function storeAnalysisResults($analysis, $locationData)
    {
        $this->db->insert('location_analysis', [
            'user_id' => $analysis['user_id'],
            'latitude' => $analysis['latitude'],
            'longitude' => $analysis['longitude'],
            'accuracy' => $analysis['accuracy'],
            'timestamp' => $analysis['timestamp'],
            'risk_level' => $analysis['risk_level'],
            'flags' => json_encode($analysis['risk_factors']),
            'confidence' => $analysis['confidence'],
            'is_valid' => !$analysis['is_spoofed'],
            'recommendations' => json_encode($analysis['recommendations']),
            'created_at' => date('c')
        ]);
    }

    /**
     * Audit the analysis
     */
    private function auditAnalysis($analysis, $locationData)
    {
        $this->auditLogger->log('gps_spoofing_analysis', 'security', [
            'user_id' => $analysis['user_id'],
            'trip_id' => $analysis['trip_id'],
            'location_id' => $analysis['location_id'],
            'latitude' => $analysis['latitude'],
            'longitude' => $analysis['longitude'],
            'risk_score' => $analysis['risk_score'],
            'risk_level' => $analysis['risk_level'],
            'is_spoofed' => $analysis['is_spoofed'],
            'confidence' => $analysis['confidence'],
            'risk_factors_count' => count($analysis['risk_factors']),
            'analysis_time_ms' => $analysis['analysis_time_ms'],
            'action' => $analysis['is_spoofed'] ? 'blocked' : 'approved'
        ]);
    }

    /**
     * Helper methods
     */
    private function getPreviousLocation($userId, $tripId = null)
    {
        $query = "SELECT * FROM trip_locations WHERE user_id = ?";
        $params = [$userId];

        if ($tripId) {
            $query .= " AND trip_id = ?";
            $params[] = $tripId;
        }

        $query .= " ORDER BY timestamp DESC LIMIT 1";

        return $this->db->fetchOne($query, $params);
    }

    private function getRecentLocations($userId, $limit = 10)
    {
        return $this->db->fetchAll("
            SELECT * FROM trip_locations
            WHERE user_id = ?
            ORDER BY timestamp DESC
            LIMIT ?
        ", [$userId, $limit]);
    }

    private function getUserTypicalLocations($userId)
    {
        return $this->db->fetchAll("
            SELECT latitude, longitude, COUNT(*) as frequency
            FROM trip_locations
            WHERE user_id = ? AND created_at >= DATE_SUB(NOW(), INTERVAL 30 DAY)
            GROUP BY ROUND(latitude, 2), ROUND(longitude, 2)
            ORDER BY frequency DESC
            LIMIT 5
        ", [$userId]);
    }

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

    private function detectGridPattern($locations)
    {
        if (count($locations) < 10) return false;

        $latitudes = array_column($locations, 'latitude');
        $longitudes = array_column($locations, 'longitude');

        // Check for regular grid patterns
        $latVariance = $this->calculateVariance($latitudes);
        $lonVariance = $this->calculateVariance($longitudes);

        // Low variance might indicate grid spoofing
        return $latVariance < 0.0001 && $lonVariance < 0.0001;
    }

    private function detectCircularPattern($locations)
    {
        if (count($locations) < 10) return false;

        // Simple circular pattern detection
        $centerLat = array_sum(array_column($locations, 'latitude')) / count($locations);
        $centerLon = array_sum(array_column($locations, 'longitude')) / count($locations);

        $distances = [];
        foreach ($locations as $location) {
            $distances[] = $this->calculateDistance(
                $centerLat, $centerLon,
                $location['latitude'], $location['longitude']
            );
        }

        $avgDistance = array_sum($distances) / count($distances);
        $distanceVariance = $this->calculateVariance($distances);

        // Low variance in distance from center indicates circular pattern
        return $distanceVariance / ($avgDistance * $avgDistance) < 0.1;
    }

    private function detectRepetitivePattern($locations)
    {
        if (count($locations) < 15) return false;

        $patterns = [];
        for ($i = 0; $i < count($locations) - 5; $i++) {
            $pattern = [];
            for ($j = 0; $j < 5; $j++) {
                $pattern[] = [
                    'lat' => round($locations[$i + $j]['latitude'], 4),
                    'lon' => round($locations[$i + $j]['longitude'], 4)
                ];
            }
            $patterns[] = $pattern;
        }

        // Count pattern repetitions
        $patternCounts = [];
        foreach ($patterns as $pattern) {
            $key = json_encode($pattern);
            $patternCounts[$key] = ($patternCounts[$key] ?? 0) + 1;
        }

        $maxRepetitions = max($patternCounts);
        return $maxRepetitions > 3; // Pattern repeated more than 3 times
    }

    private function calculateVariance($values)
    {
        $mean = array_sum($values) / count($values);
        $variance = 0;
        foreach ($values as $value) {
            $variance += pow($value - $mean, 2);
        }
        return $variance / count($values);
    }

    private function isLocationInWater($lat, $lon)
    {
        // This would integrate with a water body database
        // For now, return false
        return false;
    }

    private function isValidCoordinates($lat, $lon)
    {
        return $lat >= -90 && $lat <= 90 && $lon >= -180 && $lon <= 180;
    }

    /**
     * Configure GPS spoofing detection settings
     */
    public function configure($settings)
    {
        $this->config = array_merge($this->config, $settings);
    }

    /**
     * Get GPS spoofing detection statistics
     */
    public function getStatistics()
    {
        $stats = [];

        // Spoofing detection rate
        $stats['spoofing_detected'] = $this->db->fetchValue("
            SELECT COUNT(*) FROM location_analysis
            WHERE is_valid = false AND created_at >= DATE_SUB(NOW(), INTERVAL 7 DAY)
        ");

        // Risk level distribution
        $stats['risk_distribution'] = $this->db->fetchAll("
            SELECT risk_level, COUNT(*) as count
            FROM location_analysis
            WHERE created_at >= DATE_SUB(NOW(), INTERVAL 7 DAY)
            GROUP BY risk_level
        ");

        // Average analysis time
        $stats['avg_analysis_time'] = $this->db->fetchValue("
            SELECT AVG(analysis_time_ms) FROM location_analysis
            WHERE created_at >= DATE_SUB(NOW(), INTERVAL 7 DAY)
        ");

        return $stats;
    }

    /**
     * Validate location for trip check-in/check-out
     */
    public function validateTripLocation($userId, $tripId, $locationData)
    {
        $analysis = $this->analyzeLocation($locationData);

        // Additional trip-specific validation
        if ($tripId) {
            $trip = $this->db->fetchOne("SELECT * FROM trips WHERE id = ?", [$tripId]);
            if ($trip) {
                // Check if location is near route
                $routeCheck = $this->validateRouteProximity($locationData, $trip['route_id']);
                if (!$routeCheck['valid']) {
                    $analysis['risk_score'] += 0.3;
                    $analysis['risk_factors'][] = "Location not near expected route";
                }
            }
        }

        return $analysis;
    }

    /**
     * Validate proximity to route
     */
    private function validateRouteProximity($location, $routeId)
    {
        // This would check if location is near the expected route
        // For now, return valid
        return ['valid' => true, 'distance' => 0];
    }
}
