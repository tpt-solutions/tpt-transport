<?php
namespace TPT\Core\Security;

use TPT\Core\Database;
use TPT\Core\Audit\AuditLogger;
use TPT\Core\Logger;

/**
 * Device Fingerprinting for Account Sharing Prevention
 * Advanced device identification and account sharing detection
 */
class DeviceFingerprinting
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
            'device_limits' => [
                'max_devices_per_user' => 5,
                'max_simultaneous_sessions' => 3,
                'max_devices_per_ip' => 10,
                'device_age_grace_period_days' => 30
            ],
            'fingerprinting_weights' => [
                'user_agent' => 0.15,
                'screen_resolution' => 0.12,
                'timezone' => 0.10,
                'language' => 0.08,
                'platform' => 0.10,
                'hardware_concurrency' => 0.08,
                'device_memory' => 0.07,
                'touch_support' => 0.05,
                'webgl_vendor' => 0.10,
                'webgl_renderer' => 0.10,
                'canvas_fingerprint' => 0.15,
                'audio_fingerprint' => 0.10,
                'fonts' => 0.08,
                'plugins' => 0.06,
                'cookies_enabled' => 0.03,
                'do_not_track' => 0.02
            ],
            'behavioral_analysis' => [
                'session_duration_weight' => 0.1,
                'login_frequency_weight' => 0.15,
                'location_consistency_weight' => 0.2,
                'time_pattern_weight' => 0.15,
                'device_switching_weight' => 0.25,
                'ip_consistency_weight' => 0.15
            ],
            'account_sharing_detection' => [
                'min_shared_sessions_threshold' => 3,
                'max_shared_devices_threshold' => 2,
                'time_window_hours' => 24,
                'similarity_threshold' => 0.85
            ],
            'auto_block_threshold' => 0.9,
            'require_manual_review_threshold' => 0.7,
            'learning_enabled' => true
        ];
    }

    /**
     * Generate comprehensive device fingerprint
     */
    public function generateFingerprint($deviceData)
    {
        $fingerprint = [
            'fingerprint_hash' => '',
            'components' => [],
            'confidence_score' => 0.0,
            'uniqueness_score' => 0.0,
            'risk_score' => 0.0,
            'metadata' => []
        ];

        // 1. Browser and OS fingerprinting
        $browserFingerprint = $this->generateBrowserFingerprint($deviceData);
        $fingerprint['components']['browser'] = $browserFingerprint;

        // 2. Hardware fingerprinting
        $hardwareFingerprint = $this->generateHardwareFingerprint($deviceData);
        $fingerprint['components']['hardware'] = $hardwareFingerprint;

        // 3. Canvas fingerprinting
        $canvasFingerprint = $this->generateCanvasFingerprint($deviceData);
        $fingerprint['components']['canvas'] = $canvasFingerprint;

        // 4. Audio fingerprinting
        $audioFingerprint = $this->generateAudioFingerprint($deviceData);
        $fingerprint['components']['audio'] = $audioFingerprint;

        // 5. Font fingerprinting
        $fontFingerprint = $this->generateFontFingerprint($deviceData);
        $fingerprint['components']['fonts'] = $fontFingerprint;

        // 6. Plugin fingerprinting
        $pluginFingerprint = $this->generatePluginFingerprint($deviceData);
        $fingerprint['components']['plugins'] = $pluginFingerprint;

        // 7. Behavioral fingerprinting
        $behavioralFingerprint = $this->generateBehavioralFingerprint($deviceData);
        $fingerprint['components']['behavioral'] = $behavioralFingerprint;

        // Calculate overall fingerprint hash
        $fingerprint['fingerprint_hash'] = $this->calculateFingerprintHash($fingerprint['components']);

        // Calculate confidence and uniqueness scores
        $fingerprint['confidence_score'] = $this->calculateConfidenceScore($fingerprint['components']);
        $fingerprint['uniqueness_score'] = $this->calculateUniquenessScore($fingerprint['fingerprint_hash']);

        // Calculate risk score
        $fingerprint['risk_score'] = $this->calculateRiskScore($fingerprint);

        // Add metadata
        $fingerprint['metadata'] = [
            'generated_at' => date('c'),
            'ip_address' => $deviceData['ip_address'] ?? null,
            'user_agent' => $deviceData['user_agent'] ?? null,
            'components_count' => count($fingerprint['components']),
            'fingerprint_version' => '2.0'
        ];

        return $fingerprint;
    }

    /**
     * Analyze device for account sharing patterns
     */
    public function analyzeDeviceForSharing($userId, $deviceFingerprint, $currentSession = null)
    {
        $analysis = [
            'user_id' => $userId,
            'device_fingerprint' => $deviceFingerprint,
            'risk_score' => 0.0,
            'risk_level' => 'low',
            'sharing_indicators' => [],
            'recommendations' => [],
            'analysis_time_ms' => 0,
            'is_shared_account' => false,
            'confidence' => 0.0
        ];

        $startTime = microtime(true);

        try {
            // 1. Device count analysis
            $deviceCountRisk = $this->analyzeDeviceCount($userId);
            $analysis['risk_score'] += $deviceCountRisk['score'];
            $analysis['sharing_indicators'] = array_merge($analysis['sharing_indicators'], $deviceCountRisk['indicators']);

            // 2. Session overlap analysis
            $sessionOverlapRisk = $this->analyzeSessionOverlap($userId, $deviceFingerprint);
            $analysis['risk_score'] += $sessionOverlapRisk['score'];
            $analysis['sharing_indicators'] = array_merge($analysis['sharing_indicators'], $sessionOverlapRisk['indicators']);

            // 3. Behavioral pattern analysis
            $behavioralRisk = $this->analyzeBehavioralPatterns($userId, $deviceFingerprint);
            $analysis['risk_score'] += $behavioralRisk['score'];
            $analysis['sharing_indicators'] = array_merge($analysis['sharing_indicators'], $behavioralRisk['indicators']);

            // 4. Location consistency analysis
            $locationRisk = $this->analyzeLocationConsistency($userId, $deviceFingerprint);
            $analysis['risk_score'] += $locationRisk['score'];
            $analysis['sharing_indicators'] = array_merge($analysis['sharing_indicators'], $locationRisk['indicators']);

            // 5. Time pattern analysis
            $timeRisk = $this->analyzeTimePatterns($userId, $deviceFingerprint);
            $analysis['risk_score'] += $timeRisk['score'];
            $analysis['sharing_indicators'] = array_merge($analysis['sharing_indicators'], $timeRisk['indicators']);

            // 6. Device similarity analysis
            $similarityRisk = $this->analyzeDeviceSimilarity($userId, $deviceFingerprint);
            $analysis['risk_score'] += $similarityRisk['score'];
            $analysis['sharing_indicators'] = array_merge($analysis['sharing_indicators'], $similarityRisk['indicators']);

            // 7. IP address analysis
            $ipRisk = $this->analyzeIPAddressPatterns($userId, $deviceFingerprint);
            $analysis['risk_score'] += $ipRisk['score'];
            $analysis['sharing_indicators'] = array_merge($analysis['sharing_indicators'], $ipRisk['indicators']);

            // Normalize risk score (0.0 to 1.0)
            $analysis['risk_score'] = min(1.0, max(0.0, $analysis['risk_score']));

            // Determine risk level
            $analysis['risk_level'] = $this->calculateRiskLevel($analysis['risk_score']);

            // Calculate confidence
            $analysis['confidence'] = $this->calculateSharingConfidence($analysis);

            // Generate recommendations
            $analysis['recommendations'] = $this->generateSharingRecommendations($analysis);

            // Determine sharing status
            $analysis['is_shared_account'] = $analysis['risk_score'] >= $this->config['auto_block_threshold'];

            // Store analysis results
            $this->storeSharingAnalysis($analysis);

        } catch (\Exception $e) {
            $this->logger->error('Device sharing analysis error: ' . $e->getMessage(), [
                'user_id' => $userId,
                'device_fingerprint' => $deviceFingerprint
            ]);
            $analysis['error'] = $e->getMessage();
        }

        $analysis['analysis_time_ms'] = round((microtime(true) - $startTime) * 1000, 2);

        // Audit the analysis
        $this->auditSharingAnalysis($analysis);

        return $analysis;
    }

    /**
     * Generate browser fingerprint
     */
    private function generateBrowserFingerprint($deviceData)
    {
        $components = [];

        // User agent analysis
        if (isset($deviceData['user_agent'])) {
            $components['user_agent'] = $this->hashValue($deviceData['user_agent']);
            $components['browser'] = $this->extractBrowserInfo($deviceData['user_agent']);
            $components['os'] = $this->extractOSInfo($deviceData['user_agent']);
        }

        // Screen and viewport
        if (isset($deviceData['screen'])) {
            $components['screen_resolution'] = $deviceData['screen']['width'] . 'x' . $deviceData['screen']['height'];
            $components['screen_color_depth'] = $deviceData['screen']['colorDepth'] ?? 24;
            $components['screen_pixel_ratio'] = $deviceData['screen']['pixelRatio'] ?? 1;
        }

        // Timezone and locale
        $components['timezone'] = $deviceData['timezone'] ?? date_default_timezone_get();
        $components['language'] = $deviceData['language'] ?? 'en-US';
        $components['languages'] = json_encode($deviceData['languages'] ?? ['en-US']);

        // Platform
        $components['platform'] = $deviceData['platform'] ?? PHP_OS;

        return $components;
    }

    /**
     * Generate hardware fingerprint
     */
    private function generateHardwareFingerprint($deviceData)
    {
        $components = [];

        // Hardware concurrency (CPU cores)
        $components['hardware_concurrency'] = $deviceData['hardwareConcurrency'] ?? null;

        // Device memory
        $components['device_memory'] = $deviceData['deviceMemory'] ?? null;

        // Touch capabilities
        $components['touch_support'] = $deviceData['touchSupport'] ?? false;
        $components['max_touch_points'] = $deviceData['maxTouchPoints'] ?? 0;

        // Battery information
        if (isset($deviceData['battery'])) {
            $components['battery_charging'] = $deviceData['battery']['charging'] ?? null;
            $components['battery_level'] = $deviceData['battery']['level'] ?? null;
        }

        // Network information
        $components['connection_type'] = $deviceData['connection']['effectiveType'] ?? null;
        $components['connection_downlink'] = $deviceData['connection']['downlink'] ?? null;

        return $components;
    }

    /**
     * Generate canvas fingerprint
     */
    private function generateCanvasFingerprint($deviceData)
    {
        $components = [];

        if (isset($deviceData['canvas'])) {
            $components['canvas_hash'] = $this->hashValue($deviceData['canvas']);
            $components['canvas_geometry'] = $deviceData['canvas']['width'] . 'x' . $deviceData['canvas']['height'];
        }

        // WebGL information
        if (isset($deviceData['webgl'])) {
            $components['webgl_vendor'] = $deviceData['webgl']['vendor'] ?? null;
            $components['webgl_renderer'] = $deviceData['webgl']['renderer'] ?? null;
            $components['webgl_version'] = $deviceData['webgl']['version'] ?? null;
            $components['webgl_extensions'] = json_encode($deviceData['webgl']['extensions'] ?? []);
        }

        return $components;
    }

    /**
     * Generate audio fingerprint
     */
    private function generateAudioFingerprint($deviceData)
    {
        $components = [];

        if (isset($deviceData['audio'])) {
            $components['audio_hash'] = $this->hashValue(json_encode($deviceData['audio']));
            $components['audio_sample_rate'] = $deviceData['audio']['sampleRate'] ?? null;
            $components['audio_channels'] = $deviceData['audio']['channels'] ?? null;
        }

        return $components;
    }

    /**
     * Generate font fingerprint
     */
    private function generateFontFingerprint($deviceData)
    {
        $components = [];

        if (isset($deviceData['fonts'])) {
            sort($deviceData['fonts']); // Ensure consistent ordering
            $components['fonts_hash'] = $this->hashValue(json_encode($deviceData['fonts']));
            $components['fonts_count'] = count($deviceData['fonts']);
            $components['fonts_list'] = json_encode(array_slice($deviceData['fonts'], 0, 10)); // First 10 fonts
        }

        return $components;
    }

    /**
     * Generate plugin fingerprint
     */
    private function generatePluginFingerprint($deviceData)
    {
        $components = [];

        if (isset($deviceData['plugins'])) {
            sort($deviceData['plugins']); // Ensure consistent ordering
            $components['plugins_hash'] = $this->hashValue(json_encode($deviceData['plugins']));
            $components['plugins_count'] = count($deviceData['plugins']);
            $components['plugins_list'] = json_encode(array_slice($deviceData['plugins'], 0, 5)); // First 5 plugins
        }

        return $components;
    }

    /**
     * Generate behavioral fingerprint
     */
    private function generateBehavioralFingerprint($deviceData)
    {
        $components = [];

        // Session patterns
        $components['session_start_time'] = $deviceData['sessionStartTime'] ?? null;
        $components['session_duration'] = $deviceData['sessionDuration'] ?? null;

        // Interaction patterns
        $components['click_patterns'] = json_encode($deviceData['clickPatterns'] ?? []);
        $components['scroll_patterns'] = json_encode($deviceData['scrollPatterns'] ?? []);

        // Timing patterns
        $components['timing_hash'] = $this->hashValue(json_encode($deviceData['timing'] ?? []));

        return $components;
    }

    /**
     * Analyze device count for sharing patterns
     */
    private function analyzeDeviceCount($userId)
    {
        $risk = ['score' => 0.0, 'indicators' => []];

        // Count unique devices for this user
        $deviceCount = $this->db->fetchValue("
            SELECT COUNT(DISTINCT fingerprint) FROM user_devices
            WHERE user_id = ? AND is_blocked = false
        ", [$userId]);

        if ($deviceCount > $this->config['device_limits']['max_devices_per_user']) {
            $risk['score'] += 0.6;
            $risk['indicators'][] = "Too many devices: {$deviceCount} (limit: {$this->config['device_limits']['max_devices_per_user']})";
        }

        // Count simultaneous active sessions
        $activeSessions = $this->db->fetchValue("
            SELECT COUNT(*) FROM user_sessions
            WHERE user_id = ? AND is_active = true
        ", [$userId]);

        if ($activeSessions > $this->config['device_limits']['max_simultaneous_sessions']) {
            $risk['score'] += 0.4;
            $risk['indicators'][] = "Too many simultaneous sessions: {$activeSessions}";
        }

        return $risk;
    }

    /**
     * Analyze session overlap patterns
     */
    private function analyzeSessionOverlap($userId, $deviceFingerprint)
    {
        $risk = ['score' => 0.0, 'indicators' => []];

        // Check for overlapping sessions from different devices
        $overlappingSessions = $this->db->fetchValue("
            SELECT COUNT(DISTINCT us1.id) FROM user_sessions us1
            JOIN user_sessions us2 ON us1.user_id = us2.user_id
            WHERE us1.user_id = ?
            AND us1.device_fingerprint != us2.device_fingerprint
            AND us1.is_active = true AND us2.is_active = true
            AND (
                (us1.created_at BETWEEN us2.created_at AND us2.expires_at) OR
                (us2.created_at BETWEEN us1.created_at AND us1.expires_at)
            )
        ", [$userId]);

        if ($overlappingSessions > 0) {
            $risk['score'] += 0.5;
            $risk['indicators'][] = "Overlapping sessions from different devices: {$overlappingSessions}";
        }

        return $risk;
    }

    /**
     * Analyze behavioral patterns
     */
    private function analyzeBehavioralPatterns($userId, $deviceFingerprint)
    {
        $risk = ['score' => 0.0, 'indicators' => []];

        // Check session duration patterns
        $avgSessionDuration = $this->db->fetchValue("
            SELECT AVG(EXTRACT(EPOCH FROM (last_activity - created_at))) as avg_duration
            FROM user_sessions
            WHERE user_id = ? AND device_fingerprint = ?
        ", [$userId, $deviceFingerprint]);

        $overallAvgDuration = $this->db->fetchValue("
            SELECT AVG(EXTRACT(EPOCH FROM (last_activity - created_at))) as avg_duration
            FROM user_sessions
            WHERE user_id = ?
        ", [$userId]);

        if ($avgSessionDuration && $overallAvgDuration) {
            $durationRatio = $avgSessionDuration / $overallAvgDuration;
            if ($durationRatio < 0.5) { // Much shorter sessions
                $risk['score'] += 0.3;
                $risk['indicators'][] = "Abnormally short sessions on this device";
            }
        }

        return $risk;
    }

    /**
     * Analyze location consistency
     */
    private function analyzeLocationConsistency($userId, $deviceFingerprint)
    {
        $risk = ['score' => 0.0, 'indicators' => []];

        // Get locations from this device
        $deviceLocations = $this->db->fetchAll("
            SELECT DISTINCT latitude, longitude FROM trip_locations
            WHERE user_id = ? AND device_fingerprint = ?
            ORDER BY created_at DESC LIMIT 10
        ", [$userId, $deviceFingerprint]);

        // Get all user locations
        $allLocations = $this->db->fetchAll("
            SELECT DISTINCT latitude, longitude FROM trip_locations
            WHERE user_id = ?
            ORDER BY created_at DESC LIMIT 20
        ", [$userId]);

        if (!empty($deviceLocations) && !empty($allLocations)) {
            $deviceLocation = $deviceLocations[0];
            $isConsistent = false;

            foreach ($allLocations as $location) {
                $distance = $this->calculateDistance(
                    $deviceLocation['latitude'], $deviceLocation['longitude'],
                    $location['latitude'], $location['longitude']
                );

                if ($distance < 10000) { // Within 10km
                    $isConsistent = true;
                    break;
                }
            }

            if (!$isConsistent) {
                $risk['score'] += 0.4;
                $risk['indicators'][] = "Device location inconsistent with user pattern";
            }
        }

        return $risk;
    }

    /**
     * Analyze time patterns
     */
    private function analyzeTimePatterns($userId, $deviceFingerprint)
    {
        $risk = ['score' => 0.0, 'indicators' => []];

        // Check login time patterns
        $deviceLoginHours = $this->db->fetchAll("
            SELECT EXTRACT(HOUR FROM created_at) as login_hour, COUNT(*) as count
            FROM user_sessions
            WHERE user_id = ? AND device_fingerprint = ?
            GROUP BY EXTRACT(HOUR FROM created_at)
        ", [$userId, $deviceFingerprint]);

        $allLoginHours = $this->db->fetchAll("
            SELECT EXTRACT(HOUR FROM created_at) as login_hour, COUNT(*) as count
            FROM user_sessions
            WHERE user_id = ?
            GROUP BY EXTRACT(HOUR FROM created_at)
        ", [$userId]);

        if (!empty($deviceLoginHours) && !empty($allLoginHours)) {
            // Check for unusual login times
            $deviceHours = array_column($deviceLoginHours, 'login_hour');
            $allHours = array_column($allLoginHours, 'login_hour');

            $unusualHours = array_diff($deviceHours, $allHours);
            if (!empty($unusualHours)) {
                $risk['score'] += 0.2;
                $risk['indicators'][] = "Unusual login hours for this device";
            }
        }

        return $risk;
    }

    /**
     * Analyze device similarity
     */
    private function analyzeDeviceSimilarity($userId, $deviceFingerprint)
    {
        $risk = ['score' => 0.0, 'indicators' => []];

        // Find similar devices
        $similarDevices = $this->db->fetchValue("
            SELECT COUNT(*) FROM user_devices
            WHERE user_id = ? AND fingerprint != ?
            AND similarity_score > ?
        ", [$userId, $deviceFingerprint, $this->config['account_sharing_detection']['similarity_threshold']]);

        if ($similarDevices > $this->config['account_sharing_detection']['max_shared_devices_threshold']) {
            $risk['score'] += 0.7;
            $risk['indicators'][] = "Multiple similar devices detected: {$similarDevices}";
        }

        return $risk;
    }

    /**
     * Analyze IP address patterns
     */
    private function analyzeIPAddressPatterns($userId, $deviceFingerprint)
    {
        $risk = ['score' => 0.0, 'indicators' => []];

        // Check if multiple devices share the same IP
        $sharedIPDevices = $this->db->fetchValue("
            SELECT COUNT(DISTINCT ud.fingerprint) FROM user_devices ud
            JOIN user_sessions us ON ud.fingerprint = us.device_fingerprint
            WHERE ud.user_id = ? AND us.ip_address IN (
                SELECT ip_address FROM user_sessions
                WHERE user_id = ? AND device_fingerprint = ?
                ORDER BY created_at DESC LIMIT 5
            )
        ", [$userId, $userId, $deviceFingerprint]);

        if ($sharedIPDevices > $this->config['device_limits']['max_devices_per_ip']) {
            $risk['score'] += 0.6;
            $risk['indicators'][] = "Multiple devices sharing same IP: {$sharedIPDevices}";
        }

        return $risk;
    }

    /**
     * Calculate fingerprint hash
     */
    private function calculateFingerprintHash($components)
    {
        $fingerprintString = json_encode($components, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        return hash('sha256', $fingerprintString);
    }

    /**
     * Calculate confidence score
     */
    private function calculateConfidenceScore($components)
    {
        $totalComponents = count($this->config['fingerprinting_weights']);
        $availableComponents = count(array_filter($components, function($component) {
            return !empty($component);
        }));

        return $availableComponents / $totalComponents;
    }

    /**
     * Calculate uniqueness score
     */
    private function calculateUniquenessScore($fingerprintHash)
    {
        // Check how many times this fingerprint appears
        $occurrences = $this->db->fetchValue("
            SELECT COUNT(*) FROM user_devices WHERE fingerprint = ?
        ", [$fingerprintHash]);

        // Lower score for more common fingerprints
        return max(0.1, 1.0 / (1 + log($occurrences + 1)));
    }

    /**
     * Calculate risk score
     */
    private function calculateRiskScore($fingerprint)
    {
        $score = 0.0;

        // Risk based on uniqueness (less unique = higher risk)
        $score += (1 - $fingerprint['uniqueness_score']) * 0.4;

        // Risk based on confidence (less confident = higher risk)
        $score += (1 - $fingerprint['confidence_score']) * 0.2;

        return min(1.0, $score);
    }

    /**
     * Calculate risk level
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
     * Calculate sharing confidence
     */
    private function calculateSharingConfidence($analysis)
    {
        $indicatorCount = count($analysis['sharing_indicators']);
        $score = $analysis['risk_score'];

        // Higher confidence with more indicators and higher scores
        return min(1.0, ($indicatorCount * 0.15) + ($score * 0.6));
    }

    /**
     * Generate sharing recommendations
     */
    private function generateSharingRecommendations($analysis)
    {
        $recommendations = [];

        if ($analysis['is_shared_account']) {
            $recommendations[] = "BLOCK: Account sharing detected - access restricted";
            $recommendations[] = "NOTIFY: Alert user of suspicious account activity";
            $recommendations[] = "VERIFY: Require additional identity verification";
        } elseif ($analysis['risk_level'] === 'high') {
            $recommendations[] = "MONITOR: Enhanced monitoring for this account";
            $recommendations[] = "LIMIT: Apply rate limiting and session restrictions";
            $recommendations[] = "VERIFY: Request device verification";
        } elseif ($analysis['risk_level'] === 'medium') {
            $recommendations[] = "WARN: Notify user of unusual device activity";
            $recommendations[] = "LOG: Increased logging for account activity";
        }

        return array_unique($recommendations);
    }

    /**
     * Store sharing analysis results
     */
    private function storeSharingAnalysis($analysis)
    {
        $this->db->insert('device_sharing_analysis', [
            'user_id' => $analysis['user_id'],
            'device_fingerprint' => $analysis['device_fingerprint'],
            'risk_score' => $analysis['risk_score'],
            'risk_level' => $analysis['risk_level'],
            'sharing_indicators' => json_encode($analysis['sharing_indicators']),
            'recommendations' => json_encode($analysis['recommendations']),
            'is_shared_account' => $analysis['is_shared_account'],
            'confidence' => $analysis['confidence'],
            'analysis_time_ms' => (int) $analysis['analysis_time_ms'],
            'analysis_metadata' => json_encode([
                'analysis_time_ms' => $analysis['analysis_time_ms'],
                'indicators_count' => count($analysis['sharing_indicators'])
            ]),
            'created_at' => date('c')
        ]);
    }

    /**
     * Audit sharing analysis
     */
    private function auditSharingAnalysis($analysis)
    {
        $this->auditLogger->log('device_sharing_analysis', 'security', [
            'user_id' => $analysis['user_id'],
            'device_fingerprint' => $analysis['device_fingerprint'],
            'risk_score' => $analysis['risk_score'],
            'risk_level' => $analysis['risk_level'],
            'is_shared_account' => $analysis['is_shared_account'],
            'confidence' => $analysis['confidence'],
            'sharing_indicators_count' => count($analysis['sharing_indicators']),
            'analysis_time_ms' => $analysis['analysis_time_ms'],
            'action' => $analysis['is_shared_account'] ? 'restricted' : 'approved'
        ]);
    }

    /**
     * Helper methods
     */
    private function hashValue($value)
    {
        return hash('sha256', $value);
    }

    private function extractBrowserInfo($userAgent)
    {
        // Simple browser extraction - in production, use a proper parser
        if (strpos($userAgent, 'Chrome') !== false) return 'Chrome';
        if (strpos($userAgent, 'Firefox') !== false) return 'Firefox';
        if (strpos($userAgent, 'Safari') !== false) return 'Safari';
        if (strpos($userAgent, 'Edge') !== false) return 'Edge';
        return 'Unknown';
    }

    private function extractOSInfo($userAgent)
    {
        // Simple OS extraction - in production, use a proper parser
        if (strpos($userAgent, 'Windows') !== false) return 'Windows';
        if (strpos($userAgent, 'Mac OS X') !== false) return 'macOS';
        if (strpos($userAgent, 'Linux') !== false) return 'Linux';
        if (strpos($userAgent, 'Android') !== false) return 'Android';
        if (strpos($userAgent, 'iOS') !== false) return 'iOS';
        return 'Unknown';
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

    /**
     * Configure device fingerprinting settings
     */
    public function configure($settings)
    {
        $this->config = array_merge($this->config, $settings);
    }

    /**
     * Get device fingerprinting statistics
     */
    public function getStatistics()
    {
        $stats = [];

        // Sharing detection rate
        $stats['sharing_detected'] = $this->db->fetchValue("
            SELECT COUNT(*) FROM device_sharing_analysis
            WHERE is_shared_account = true AND created_at >= (NOW() - INTERVAL '7 DAY')
        ");

        // Risk level distribution
        $stats['risk_distribution'] = $this->db->fetchAll("
            SELECT risk_level, COUNT(*) as count
            FROM device_sharing_analysis
            WHERE created_at >= (NOW() - INTERVAL '7 DAY')
            GROUP BY risk_level
        ");

        // Average analysis time
        $stats['avg_analysis_time'] = $this->db->fetchValue("
            SELECT AVG(analysis_time_ms) FROM device_sharing_analysis
            WHERE created_at >= (NOW() - INTERVAL '7 DAY')
        ");

        // Device count statistics
        $stats['avg_devices_per_user'] = $this->db->fetchValue("
            SELECT AVG(device_count) FROM (
                SELECT user_id, COUNT(*) as device_count
                FROM user_devices
                WHERE is_blocked = false
                GROUP BY user_id
            ) as device_counts
        ");

        return $stats;
    }

    /**
     * Get device information for a user
     */
    public function getUserDevices($userId)
    {
        return $this->db->fetchAll("
            SELECT ud.*, usa.risk_level, usa.is_shared_account
            FROM user_devices ud
            LEFT JOIN device_sharing_analysis usa ON ud.fingerprint = usa.device_fingerprint
            WHERE ud.user_id = ?
            ORDER BY ud.last_seen DESC
        ", [$userId]);
    }

    /**
     * Block a device
     */
    public function blockDevice($userId, $deviceFingerprint, $reason)
    {
        $this->db->update('user_devices', [
            'is_blocked' => true,
            'blocked_reason' => $reason,
            'blocked_by' => $userId,
            'blocked_at' => date('c')
        ], [
            'user_id' => $userId,
            'fingerprint' => $deviceFingerprint
        ]);

        $this->auditLogger->log('device_blocked', 'security', [
            'user_id' => $userId,
            'device_fingerprint' => $deviceFingerprint,
            'reason' => $reason,
            'action' => 'block_device'
        ]);

        return true;
    }

    /**
     * Trust a device
     */
    public function trustDevice($userId, $deviceFingerprint)
    {
        $this->db->update('user_devices', [
            'is_trusted' => true,
            'trust_expires_at' => date('c', strtotime('+1 year'))
        ], [
            'user_id' => $userId,
            'fingerprint' => $deviceFingerprint
        ]);

        $this->auditLogger->log('device_trusted', 'user_action', [
            'user_id' => $userId,
            'device_fingerprint' => $deviceFingerprint,
            'action' => 'trust_device'
        ]);

        return true;
    }
}
