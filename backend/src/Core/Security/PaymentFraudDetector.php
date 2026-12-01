<?php
namespace TPT\Core\Security;

use TPT\Core\Database;
use TPT\Core\Audit\AuditLogger;
use TPT\Core\Logger;

/**
 * Payment Fraud Detection for Shared Balances
 * Advanced fraud detection system for group balance transactions
 */
class PaymentFraudDetector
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
            'velocity_checks' => [
                'hourly_transaction_limit' => 10,
                'daily_transaction_limit' => 50,
                'weekly_transaction_limit' => 200,
                'monthly_transaction_limit' => 500
            ],
            'amount_thresholds' => [
                'suspicious_amount' => 100.00,
                'high_risk_amount' => 500.00,
                'critical_amount' => 1000.00
            ],
            'geographic_checks' => [
                'max_distance_km' => 500,
                'suspicious_countries' => ['North Korea', 'Iran', 'Syria'],
                'high_risk_countries' => ['Russia', 'China', 'India']
            ],
            'behavioral_checks' => [
                'unusual_hour_start' => 22, // 10 PM
                'unusual_hour_end' => 6,   // 6 AM
                'new_device_risk' => 0.7,
                'first_time_large_transaction' => 0.8
            ],
            'group_checks' => [
                'max_members_for_high_risk' => 5,
                'new_group_transaction_risk' => 0.6,
                'single_member_dominance_risk' => 0.5
            ],
            'auto_block_threshold' => 0.9,
            'require_manual_review_threshold' => 0.7,
            'learning_enabled' => true
        ];
    }

    /**
     * Analyze transaction for fraud risk
     */
    public function analyzeTransaction($transactionData)
    {
        $startTime = microtime(true);

        $analysis = [
            'transaction_id' => $transactionData['id'] ?? null,
            'user_id' => $transactionData['user_id'],
            'group_id' => $transactionData['group_id'] ?? null,
            'amount' => $transactionData['amount'],
            'risk_score' => 0.0,
            'risk_level' => 'low',
            'risk_factors' => [],
            'recommendations' => [],
            'analysis_time_ms' => 0,
            'requires_review' => false,
            'should_block' => false
        ];

        try {
            // 1. Velocity analysis
            $velocityRisk = $this->analyzeVelocity($transactionData);
            $analysis['risk_score'] += $velocityRisk['score'];
            $analysis['risk_factors'] = array_merge($analysis['risk_factors'], $velocityRisk['factors']);

            // 2. Amount analysis
            $amountRisk = $this->analyzeAmount($transactionData);
            $analysis['risk_score'] += $amountRisk['score'];
            $analysis['risk_factors'] = array_merge($analysis['risk_factors'], $amountRisk['factors']);

            // 3. Geographic analysis
            $geoRisk = $this->analyzeGeographic($transactionData);
            $analysis['risk_score'] += $geoRisk['score'];
            $analysis['risk_factors'] = array_merge($analysis['risk_factors'], $geoRisk['factors']);

            // 4. Behavioral analysis
            $behavioralRisk = $this->analyzeBehavioral($transactionData);
            $analysis['risk_score'] += $behavioralRisk['score'];
            $analysis['risk_factors'] = array_merge($analysis['risk_factors'], $behavioralRisk['factors']);

            // 5. Group-specific analysis
            if ($transactionData['group_id']) {
                $groupRisk = $this->analyzeGroupSpecific($transactionData);
                $analysis['risk_score'] += $groupRisk['score'];
                $analysis['risk_factors'] = array_merge($analysis['risk_factors'], $groupRisk['factors']);
            }

            // 6. Historical pattern analysis
            $historicalRisk = $this->analyzeHistoricalPatterns($transactionData);
            $analysis['risk_score'] += $historicalRisk['score'];
            $analysis['risk_factors'] = array_merge($analysis['risk_factors'], $historicalRisk['factors']);

            // 7. Cross-reference with external data
            $externalRisk = $this->analyzeExternalData($transactionData);
            $analysis['risk_score'] += $externalRisk['score'];
            $analysis['risk_factors'] = array_merge($analysis['risk_factors'], $externalRisk['factors']);

            // Normalize risk score (0.0 to 1.0)
            $analysis['risk_score'] = min(1.0, max(0.0, $analysis['risk_score']));

            // Determine risk level
            $analysis['risk_level'] = $this->calculateRiskLevel($analysis['risk_score']);

            // Generate recommendations
            $analysis['recommendations'] = $this->generateRecommendations($analysis);

            // Determine actions
            $analysis['requires_review'] = $analysis['risk_score'] >= $this->config['require_manual_review_threshold'];
            $analysis['should_block'] = $analysis['risk_score'] >= $this->config['auto_block_threshold'];

            // Store analysis results
            $this->storeAnalysisResults($analysis, $transactionData);

        } catch (\Exception $e) {
            $this->logger->error('Fraud analysis error: ' . $e->getMessage(), $transactionData);
            $analysis['error'] = $e->getMessage();
        }

        $analysis['analysis_time_ms'] = round((microtime(true) - $startTime) * 1000, 2);

        // Audit the analysis
        $this->auditAnalysis($analysis, $transactionData);

        return $analysis;
    }

    /**
     * Analyze transaction velocity patterns
     */
    private function analyzeVelocity($transaction)
    {
        $userId = $transaction['user_id'];
        $groupId = $transaction['group_id'] ?? null;
        $now = date('Y-m-d H:i:s');

        $risk = ['score' => 0.0, 'factors' => []];

        // Check hourly velocity
        $hourlyCount = $this->db->fetchValue("
            SELECT COUNT(*) FROM transactions
            WHERE user_id = ? AND created_at >= (CAST(? AS TIMESTAMPTZ) - INTERVAL '1 HOUR')
        ", [$userId, $now]);

        if ($hourlyCount >= $this->config['velocity_checks']['hourly_transaction_limit']) {
            $risk['score'] += 0.3;
            $risk['factors'][] = "High hourly transaction frequency: {$hourlyCount} transactions";
        }

        // Check daily velocity
        $dailyCount = $this->db->fetchValue("
            SELECT COUNT(*) FROM transactions
            WHERE user_id = ? AND created_at >= (CAST(? AS TIMESTAMPTZ) - INTERVAL '1 DAY')
        ", [$userId, $now]);

        if ($dailyCount >= $this->config['velocity_checks']['daily_transaction_limit']) {
            $risk['score'] += 0.4;
            $risk['factors'][] = "High daily transaction frequency: {$dailyCount} transactions";
        }

        // Check group velocity if applicable
        if ($groupId) {
            $groupHourlyCount = $this->db->fetchValue("
                SELECT COUNT(*) FROM transactions
                WHERE group_id = ? AND created_at >= (CAST(? AS TIMESTAMPTZ) - INTERVAL '1 HOUR')
            ", [$groupId, $now]);

            if ($groupHourlyCount >= 5) { // Group-specific limit
                $risk['score'] += 0.2;
                $risk['factors'][] = "High group transaction frequency: {$groupHourlyCount} transactions/hour";
            }
        }

        // Check for rapid succession of large transactions
        $recentLargeTransactions = $this->db->fetchValue("
            SELECT COUNT(*) FROM transactions
            WHERE user_id = ? AND amount >= ? AND created_at >= (CAST(? AS TIMESTAMPTZ) - INTERVAL '30 MINUTE')
        ", [$userId, $this->config['amount_thresholds']['suspicious_amount'], $now]);

        if ($recentLargeTransactions >= 3) {
            $risk['score'] += 0.5;
            $risk['factors'][] = "Multiple large transactions in short time: {$recentLargeTransactions}";
        }

        return $risk;
    }

    /**
     * Analyze transaction amount patterns
     */
    private function analyzeAmount($transaction)
    {
        $amount = $transaction['amount'];
        $userId = $transaction['user_id'];

        $risk = ['score' => 0.0, 'factors' => []];

        // Amount-based risk scoring
        if ($amount >= $this->config['amount_thresholds']['critical_amount']) {
            $risk['score'] += 0.8;
            $risk['factors'][] = "Critical amount transaction: $" . number_format($amount, 2);
        } elseif ($amount >= $this->config['amount_thresholds']['high_risk_amount']) {
            $risk['score'] += 0.6;
            $risk['factors'][] = "High-risk amount transaction: $" . number_format($amount, 2);
        } elseif ($amount >= $this->config['amount_thresholds']['suspicious_amount']) {
            $risk['score'] += 0.3;
            $risk['factors'][] = "Suspicious amount transaction: $" . number_format($amount, 2);
        }

        // Check if this is the largest transaction for this user
        $maxPreviousAmount = $this->db->fetchValue("
            SELECT MAX(amount) FROM transactions WHERE user_id = ?
        ", [$userId]);

        if ($maxPreviousAmount && $amount > $maxPreviousAmount * 2) {
            $risk['score'] += 0.4;
            $risk['factors'][] = "Amount significantly larger than previous maximum: {$amount} vs {$maxPreviousAmount}";
        }

        // Check for round number amounts (often fraudulent)
        if ($this->isRoundNumber($amount)) {
            $risk['score'] += 0.1;
            $risk['factors'][] = "Round number amount: $" . number_format($amount, 2);
        }

        // Check for unusual precision
        if ($this->hasUnusualPrecision($amount)) {
            $risk['score'] += 0.2;
            $risk['factors'][] = "Unusual amount precision: $" . number_format($amount, 2);
        }

        return $risk;
    }

    /**
     * Analyze geographic patterns
     */
    private function analyzeGeographic($transaction)
    {
        $userId = $transaction['user_id'];
        $ipAddress = $transaction['ip_address'] ?? null;

        $risk = ['score' => 0.0, 'factors' => []];

        if (!$ipAddress) {
            $risk['score'] += 0.1;
            $risk['factors'][] = "No IP address available for geographic analysis";
            return $risk;
        }

        // Get user's typical location patterns
        $typicalLocations = $this->getUserTypicalLocations($userId);

        // Get current location from IP
        $currentLocation = $this->getLocationFromIP($ipAddress);

        if ($currentLocation && !empty($typicalLocations)) {
            // Check distance from typical locations
            $minDistance = PHP_FLOAT_MAX;
            foreach ($typicalLocations as $location) {
                $distance = $this->calculateDistance(
                    $currentLocation['lat'], $currentLocation['lon'],
                    $location['lat'], $location['lon']
                );
                $minDistance = min($minDistance, $distance);
            }

            if ($minDistance > $this->config['geographic_checks']['max_distance_km']) {
                $risk['score'] += 0.6;
                $risk['factors'][] = "Transaction from unusual location: {$minDistance}km from typical area";
            }

            // Check for suspicious countries
            if (in_array($currentLocation['country'], $this->config['geographic_checks']['suspicious_countries'])) {
                $risk['score'] += 0.9;
                $risk['factors'][] = "Transaction from high-risk country: {$currentLocation['country']}";
            } elseif (in_array($currentLocation['country'], $this->config['geographic_checks']['high_risk_countries'])) {
                $risk['score'] += 0.4;
                $risk['factors'][] = "Transaction from monitored country: {$currentLocation['country']}";
            }
        }

        // Check for VPN/Tor usage
        if ($this->isVPNIP($ipAddress)) {
            $risk['score'] += 0.5;
            $risk['factors'][] = "Transaction from VPN IP address";
        }

        return $risk;
    }

    /**
     * Analyze behavioral patterns
     */
    private function analyzeBehavioral($transaction)
    {
        $userId = $transaction['user_id'];
        $amount = $transaction['amount'];
        $timestamp = strtotime($transaction['created_at'] ?? 'now');
        $deviceFingerprint = $transaction['device_fingerprint'] ?? null;

        $risk = ['score' => 0.0, 'factors' => []];

        // Check for unusual transaction time
        $hour = (int) date('H', $timestamp);
        if ($hour >= $this->config['behavioral_checks']['unusual_hour_start'] ||
            $hour <= $this->config['behavioral_checks']['unusual_hour_end']) {
            $risk['score'] += 0.3;
            $risk['factors'][] = "Transaction at unusual hour: {$hour}:00";
        }

        // Check for new device
        if ($deviceFingerprint) {
            $deviceHistory = $this->db->fetchOne("
                SELECT COUNT(*) as transaction_count, MAX(created_at) as last_used
                FROM transactions
                WHERE user_id = ? AND device_fingerprint = ?
            ", [$userId, $deviceFingerprint]);

            if ($deviceHistory['transaction_count'] == 0) {
                $risk['score'] += $this->config['behavioral_checks']['new_device_risk'];
                $risk['factors'][] = "Transaction from new/unrecognized device";
            }
        }

        // Check for first-time large transaction
        $previousLargeTransactions = $this->db->fetchValue("
            SELECT COUNT(*) FROM transactions
            WHERE user_id = ? AND amount >= ?
        ", [$userId, $amount]);

        if ($previousLargeTransactions == 0 && $amount >= $this->config['amount_thresholds']['suspicious_amount']) {
            $risk['score'] += $this->config['behavioral_checks']['first_time_large_transaction'];
            $risk['factors'][] = "First-time large transaction: $" . number_format($amount, 2);
        }

        // Check for unusual transaction frequency pattern
        $recentTransactions = $this->db->fetchAll("
            SELECT created_at FROM transactions
            WHERE user_id = ? AND created_at >= (NOW() - INTERVAL '1 HOUR')
            ORDER BY created_at DESC
        ", [$userId]);

        if (count($recentTransactions) >= 3) {
            $intervals = [];
            for ($i = 1; $i < count($recentTransactions); $i++) {
                $intervals[] = strtotime($recentTransactions[$i-1]['created_at']) -
                              strtotime($recentTransactions[$i]['created_at']);
            }

            $avgInterval = array_sum($intervals) / count($intervals);
            $currentInterval = $timestamp - strtotime($recentTransactions[0]['created_at']);

            if ($currentInterval < $avgInterval * 0.5) { // Much faster than usual
                $risk['score'] += 0.2;
                $risk['factors'][] = "Unusually rapid transaction sequence";
            }
        }

        return $risk;
    }

    /**
     * Analyze group-specific patterns
     */
    private function analyzeGroupSpecific($transaction)
    {
        $groupId = $transaction['group_id'];
        $userId = $transaction['user_id'];
        $amount = $transaction['amount'];

        $risk = ['score' => 0.0, 'factors' => []];

        // Get group information
        $group = $this->db->fetchOne("
            SELECT g.*, COUNT(gm.id) as member_count
            FROM groups g
            LEFT JOIN group_members gm ON g.id = gm.group_id AND gm.is_active = true
            WHERE g.id = ?
            GROUP BY g.id
        ", [$groupId]);

        if (!$group) {
            $risk['score'] += 0.5;
            $risk['factors'][] = "Transaction for non-existent or inactive group";
            return $risk;
        }

        // Check group size risk
        if ($group['member_count'] <= $this->config['group_checks']['max_members_for_high_risk']) {
            $risk['score'] += 0.2;
            $risk['factors'][] = "Small group transaction: {$group['member_count']} members";
        }

        // Check if this is a new group
        $groupAge = strtotime('now') - strtotime($group['created_at']);
        if ($groupAge < 86400 * 7) { // Less than 7 days old
            $risk['score'] += $this->config['group_checks']['new_group_transaction_risk'];
            $risk['factors'][] = "Transaction from very new group: " . round($groupAge / 86400) . " days old";
        }

        // Check single member dominance
        $memberTransactionStats = $this->db->fetchAll("
            SELECT user_id, COUNT(*) as transaction_count, SUM(amount) as total_amount
            FROM transactions
            WHERE group_id = ? AND created_at >= (NOW() - INTERVAL '30 DAY')
            GROUP BY user_id
            ORDER BY total_amount DESC
        ", [$groupId]);

        if (count($memberTransactionStats) > 1) {
            $topMemberPercentage = $memberTransactionStats[0]['total_amount'] /
                                 array_sum(array_column($memberTransactionStats, 'total_amount'));

            if ($topMemberPercentage > 0.8) { // One member makes 80%+ of transactions
                $risk['score'] += $this->config['group_checks']['single_member_dominance_risk'];
                $risk['factors'][] = "Single member dominates group transactions: " . round($topMemberPercentage * 100) . "%";
            }
        }

        // Check for unusual transaction patterns within group
        $groupRecentTransactions = $this->db->fetchValue("
            SELECT COUNT(*) FROM transactions
            WHERE group_id = ? AND created_at >= (NOW() - INTERVAL '1 HOUR')
        ", [$groupId]);

        if ($groupRecentTransactions >= 10) {
            $risk['score'] += 0.4;
            $risk['factors'][] = "High group transaction frequency: {$groupRecentTransactions} transactions/hour";
        }

        return $risk;
    }

    /**
     * Analyze historical patterns
     */
    private function analyzeHistoricalPatterns($transaction)
    {
        $userId = $transaction['user_id'];
        $amount = $transaction['amount'];

        $risk = ['score' => 0.0, 'factors' => []];

        // Check for amount pattern anomalies
        $userTransactionStats = $this->db->fetchOne("
            SELECT
                AVG(amount) as avg_amount,
                STDDEV(amount) as std_amount,
                COUNT(*) as total_transactions
            FROM transactions
            WHERE user_id = ? AND created_at >= (NOW() - INTERVAL '90 DAY')
        ", [$userId]);

        if ($userTransactionStats['total_transactions'] >= 10) {
            $zScore = ($amount - $userTransactionStats['avg_amount']) / max($userTransactionStats['std_amount'], 1);

            if (abs($zScore) > 3) { // More than 3 standard deviations
                $risk['score'] += 0.4;
                $risk['factors'][] = "Amount significantly deviates from user pattern: {$zScore} std devs";
            }
        }

        // Check for merchant/recipient pattern changes
        $recipient = $transaction['description'] ?? '';
        $recentRecipients = $this->db->fetchAll("
            SELECT DISTINCT description FROM transactions
            WHERE user_id = ? AND created_at >= (NOW() - INTERVAL '30 DAY')
            LIMIT 20
        ", [$userId]);

        $knownRecipients = array_unique(array_column($recentRecipients, 'description'));
        if (!in_array($recipient, $knownRecipients) && !empty($knownRecipients)) {
            $risk['score'] += 0.2;
            $risk['factors'][] = "Transaction to unknown recipient: {$recipient}";
        }

        return $risk;
    }

    /**
     * Analyze external data sources
     */
    private function analyzeExternalData($transaction)
    {
        $risk = ['score' => 0.0, 'factors' => []];

        // This would integrate with external fraud detection services
        // For now, return minimal risk

        // Placeholder for external fraud scoring
        // $externalScore = $this->queryExternalFraudService($transaction);
        // if ($externalScore > 0.5) {
        //     $risk['score'] += 0.3;
        //     $risk['factors'][] = "External fraud service flagged transaction";
        // }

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
     * Generate recommendations based on analysis
     */
    private function generateRecommendations($analysis)
    {
        $recommendations = [];

        if ($analysis['risk_level'] === 'critical') {
            $recommendations[] = "BLOCK: Critical risk level detected - transaction blocked";
            $recommendations[] = "INVESTIGATE: Immediate security investigation required";
            $recommendations[] = "NOTIFY: Alert security team and account holder";
        } elseif ($analysis['risk_level'] === 'high') {
            $recommendations[] = "REVIEW: Manual review required before processing";
            $recommendations[] = "VERIFY: Request additional verification from user";
            $recommendations[] = "MONITOR: Add user to enhanced monitoring";
        } elseif ($analysis['risk_level'] === 'medium') {
            $recommendations[] = "VERIFY: Request additional user confirmation";
            $recommendations[] = "LIMIT: Apply transaction limits for user";
        }

        // Specific recommendations based on risk factors
        foreach ($analysis['risk_factors'] as $factor) {
            if (strpos($factor, 'unusual location') !== false) {
                $recommendations[] = "LOCATION: Verify user location and intent";
            }
            if (strpos($factor, 'new device') !== false) {
                $recommendations[] = "DEVICE: Verify new device legitimacy";
            }
            if (strpos($factor, 'large transaction') !== false) {
                $recommendations[] = "AMOUNT: Verify large transaction intent";
            }
            if (strpos($factor, 'high frequency') !== false) {
                $recommendations[] = "VELOCITY: Implement rate limiting for user";
            }
        }

        return array_unique($recommendations);
    }

    /**
     * Store analysis results in database
     */
    private function storeAnalysisResults($analysis, $transactionData)
    {
        $this->db->insert('fraud_analysis_results', [
            'transaction_id' => $analysis['transaction_id'],
            'user_id' => $analysis['user_id'],
            'group_id' => $analysis['group_id'],
            'amount' => $analysis['amount'],
            'risk_score' => $analysis['risk_score'],
            'risk_level' => $analysis['risk_level'],
            'risk_factors' => json_encode($analysis['risk_factors']),
            'recommendations' => json_encode($analysis['recommendations']),
            'requires_review' => $analysis['requires_review'],
            'should_block' => $analysis['should_block'],
            'analysis_metadata' => json_encode([
                'analysis_time_ms' => $analysis['analysis_time_ms'],
                'ip_address' => $transactionData['ip_address'] ?? null,
                'user_agent' => $transactionData['user_agent'] ?? null,
                'device_fingerprint' => $transactionData['device_fingerprint'] ?? null
            ]),
            'created_at' => date('c')
        ]);
    }

    /**
     * Audit the fraud analysis
     */
    private function auditAnalysis($analysis, $transactionData)
    {
        $this->auditLogger->log('fraud_analysis_completed', 'security', [
            'transaction_id' => $analysis['transaction_id'],
            'user_id' => $analysis['user_id'],
            'group_id' => $analysis['group_id'],
            'amount' => $analysis['amount'],
            'risk_score' => $analysis['risk_score'],
            'risk_level' => $analysis['risk_level'],
            'risk_factors_count' => count($analysis['risk_factors']),
            'requires_review' => $analysis['requires_review'],
            'should_block' => $analysis['should_block'],
            'analysis_time_ms' => $analysis['analysis_time_ms'],
            'action' => $analysis['should_block'] ? 'blocked' : ($analysis['requires_review'] ? 'flagged' : 'approved')
        ]);
    }

    /**
     * Helper methods
     */
    private function isRoundNumber($amount)
    {
        // Check for amounts like 100.00, 500.00, 1000.00
        return $amount == round($amount) && $amount >= 100;
    }

    private function hasUnusualPrecision($amount)
    {
        // Check for unusual decimal precision (e.g., 123.456789)
        $decimalPart = $amount - floor($amount);
        return strlen(substr(strrchr(strval($decimalPart), "."), 1)) > 2;
    }

    private function getUserTypicalLocations($userId)
    {
        // Get user's typical transaction locations
        return $this->db->fetchAll("
            SELECT DISTINCT ip_address
            FROM transactions
            WHERE user_id = ? AND ip_address IS NOT NULL
            ORDER BY created_at DESC
            LIMIT 10
        ", [$userId]);
    }

    private function getLocationFromIP($ipAddress)
    {
        // This would use a GeoIP service
        // For now, return mock data
        return [
            'lat' => 40.7128,
            'lon' => -74.0060,
            'country' => 'United States'
        ];
    }

    private function calculateDistance($lat1, $lon1, $lat2, $lon2)
    {
        // Haversine formula for distance calculation
        $earthRadius = 6371; // km

        $latDelta = deg2rad($lat2 - $lat1);
        $lonDelta = deg2rad($lon2 - $lon1);

        $a = sin($latDelta/2) * sin($latDelta/2) +
             cos(deg2rad($lat1)) * cos(deg2rad($lat2)) *
             sin($lonDelta/2) * sin($lonDelta/2);

        $c = 2 * atan2(sqrt($a), sqrt(1-$a));

        return $earthRadius * $c;
    }

    private function isVPNIP($ipAddress)
    {
        // This would check against VPN IP databases
        // For now, return false
        return false;
    }

    /**
     * Configure fraud detection settings
     */
    public function configure($settings)
    {
        $this->config = array_merge($this->config, $settings);
    }

    /**
     * Get fraud detection statistics
     */
    public function getStatistics()
    {
        $stats = [];

        // Risk level distribution
        $stats['risk_distribution'] = $this->db->fetchAll("
            SELECT risk_level, COUNT(*) as count
            FROM fraud_analysis_results
            WHERE created_at >= (NOW() - INTERVAL '7 DAY')
            GROUP BY risk_level
        ");

        // Blocked transactions
        $stats['blocked_transactions'] = $this->db->fetchValue("
            SELECT COUNT(*) FROM fraud_analysis_results
            WHERE should_block = true AND created_at >= (NOW() - INTERVAL '7 DAY')
        ");

        // Flagged for review
        $stats['flagged_transactions'] = $this->db->fetchValue("
            SELECT COUNT(*) FROM fraud_analysis_results
            WHERE requires_review = true AND created_at >= (NOW() - INTERVAL '7 DAY')
        ");

        // Average analysis time
        $stats['avg_analysis_time'] = $this->db->fetchValue("
            SELECT AVG(analysis_time_ms) FROM fraud_analysis_results
            WHERE created_at >= (NOW() - INTERVAL '7 DAY')
        ");

        return $stats;
    }

    /**
     * Update fraud detection rules based on learning
     */
    public function updateRulesFromLearning()
    {
        if (!$this->config['learning_enabled']) {
            return;
        }

        // Analyze recent false positives/negatives and adjust thresholds
        // This would implement machine learning-based rule updates
    }
}
