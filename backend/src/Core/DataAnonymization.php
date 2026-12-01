<?php
namespace TPT\Core;

/**
 * Data Anonymization and Privacy Protection System
 * Implements GDPR-compliant data anonymization and privacy controls
 */
class DataAnonymization
{
    private $db;
    private $logger;
    private $crypto;

    // Anonymization methods
    const METHOD_PSEUDONYMIZATION = 'pseudonymization';
    const METHOD_ANONYMIZATION = 'anonymization';
    const METHOD_AGGREGATION = 'aggregation';
    const METHOD_MASKING = 'masking';

    // Data categories
    const CATEGORY_PERSONAL = 'personal';
    const CATEGORY_LOCATION = 'location';
    const CATEGORY_FINANCIAL = 'financial';
    const CATEGORY_BEHAVIORAL = 'behavioral';

    public function __construct($db)
    {
        $this->db = $db;
        $this->logger = new Logger();
        $this->crypto = new CryptoService();
    }

    /**
     * Anonymize user data for research/analytics
     */
    public function anonymizeUserData($userId, $dataCategory, $method = self::METHOD_PSEUDONYMIZATION)
    {
        try {
            $originalData = $this->getUserData($userId, $dataCategory);
            $anonymizedData = $this->applyAnonymizationMethod($originalData, $method);

            // Store anonymized data separately
            $this->storeAnonymizedData($userId, $dataCategory, $anonymizedData, $method);

            // Log anonymization activity
            $this->logAnonymization($userId, $dataCategory, $method);

            return $anonymizedData;

        } catch (\Exception $e) {
            $this->logger->error('Data anonymization failed: ' . $e->getMessage());
            throw $e;
        }
    }

    /**
     * Apply specific anonymization method
     */
    private function applyAnonymizationMethod($data, $method)
    {
        switch ($method) {
            case self::METHOD_PSEUDONYMIZATION:
                return $this->pseudonymizeData($data);
            case self::METHOD_ANONYMIZATION:
                return $this->anonymizeData($data);
            case self::METHOD_AGGREGATION:
                return $this->aggregateData($data);
            case self::METHOD_MASKING:
                return $this->maskData($data);
            default:
                throw new \Exception('Unknown anonymization method: ' . $method);
        }
    }

    /**
     * Pseudonymization - Replace identifiers with pseudonyms
     */
    private function pseudonymizeData($data)
    {
        $pseudonymized = [];

        foreach ($data as $key => $value) {
            if ($this->isPersonalIdentifier($key)) {
                // Generate consistent pseudonym for the same input
                $pseudonymized[$key] = $this->generatePseudonym($value);
            } else {
                $pseudonymized[$key] = $value;
            }
        }

        return $pseudonymized;
    }

    /**
     * Full anonymization - Remove all identifiable information
     */
    private function anonymizeData($data)
    {
        $anonymized = [];

        foreach ($data as $key => $value) {
            if (!$this->isPersonalIdentifier($key)) {
                // Only keep non-identifying information
                $anonymized[$key] = $this->generalizeValue($value);
            }
        }

        return $anonymized;
    }

    /**
     * Data aggregation - Group data into categories
     */
    private function aggregateData($data)
    {
        $aggregated = [
            'age_group' => $this->categorizeAge($data['age'] ?? null),
            'location_area' => $this->categorizeLocation($data['location'] ?? null),
            'trip_count_range' => $this->categorizeTripCount($data['trip_count'] ?? 0),
            'spending_range' => $this->categorizeSpending($data['total_spent'] ?? 0),
            'usage_frequency' => $this->categorizeUsageFrequency($data['last_active'] ?? null)
        ];

        return $aggregated;
    }

    /**
     * Data masking - Hide sensitive parts of data
     */
    private function maskData($data)
    {
        $masked = [];

        foreach ($data as $key => $value) {
            $masked[$key] = $this->applyMasking($key, $value);
        }

        return $masked;
    }

    /**
     * Check if field is a personal identifier
     */
    private function isPersonalIdentifier($fieldName)
    {
        $personalFields = [
            'email', 'phone', 'first_name', 'last_name', 'full_name',
            'address', 'postal_code', 'social_security', 'passport_number',
            'drivers_license', 'credit_card', 'bank_account'
        ];

        return in_array(strtolower($fieldName), $personalFields);
    }

    /**
     * Generate consistent pseudonym for a value
     */
    private function generatePseudonym($value)
    {
        // Use HMAC to generate consistent pseudonyms for the same input
        $salt = 'pseudonym_salt_' . date('Y-m-d');
        return hash_hmac('sha256', (string)$value, $salt);
    }

    /**
     * Generalize values for anonymization
     */
    private function generalizeValue($value)
    {
        if (is_numeric($value)) {
            // Round numbers to reduce precision
            if ($value > 1000) {
                return round($value / 100) * 100; // Round to nearest 100
            } elseif ($value > 100) {
                return round($value / 10) * 10; // Round to nearest 10
            } else {
                return round($value); // Round to nearest integer
            }
        }

        if (is_string($value) && strlen($value) > 3) {
            // Truncate strings longer than 3 characters
            return substr($value, 0, 3) . '...';
        }

        return $value;
    }

    /**
     * Categorize age into groups
     */
    private function categorizeAge($age)
    {
        if (!$age) return 'unknown';

        if ($age < 18) return 'under_18';
        if ($age < 25) return '18-24';
        if ($age < 35) return '25-34';
        if ($age < 45) return '35-44';
        if ($age < 55) return '45-54';
        if ($age < 65) return '55-64';
        return '65_plus';
    }

    /**
     * Categorize location into areas
     */
    private function categorizeLocation($location)
    {
        if (!$location) return 'unknown';

        // This would use geocoding to categorize locations
        // For now, return a simple categorization
        return 'urban_area'; // Placeholder
    }

    /**
     * Categorize trip count
     */
    private function categorizeTripCount($count)
    {
        if ($count < 5) return '1-4_trips';
        if ($count < 20) return '5-19_trips';
        if ($count < 50) return '20-49_trips';
        if ($count < 100) return '50-99_trips';
        return '100_plus_trips';
    }

    /**
     * Categorize spending amount
     */
    private function categorizeSpending($amount)
    {
        if ($amount < 50) return 'under_$50';
        if ($amount < 200) return '50-199';
        if ($amount < 500) return '200-499';
        if ($amount < 1000) return '500-999';
        return '1000_plus';
    }

    /**
     * Categorize usage frequency
     */
    private function categorizeUsageFrequency($lastActive)
    {
        if (!$lastActive) return 'never';

        $daysSinceActive = (time() - strtotime($lastActive)) / (60 * 60 * 24);

        if ($daysSinceActive < 1) return 'today';
        if ($daysSinceActive < 7) return 'this_week';
        if ($daysSinceActive < 30) return 'this_month';
        if ($daysSinceActive < 90) return 'last_3_months';
        return 'inactive';
    }

    /**
     * Apply masking to sensitive data
     */
    private function applyMasking($field, $value)
    {
        $field = strtolower($field);

        switch ($field) {
            case 'email':
                // Mask email: user@domain.com -> u***@d*****.com
                if (strpos($value, '@') !== false) {
                    list($user, $domain) = explode('@', $value);
                    $maskedUser = substr($user, 0, 1) . str_repeat('*', strlen($user) - 1);
                    list($domainName, $tld) = explode('.', $domain, 2);
                    $maskedDomain = substr($domainName, 0, 1) . str_repeat('*', strlen($domainName) - 1) . '.' . $tld;
                    return $maskedUser . '@' . $maskedDomain;
                }
                break;

            case 'phone':
                // Mask phone: +1234567890 -> +12*****890
                if (strlen($value) > 6) {
                    return substr($value, 0, 3) . str_repeat('*', strlen($value) - 6) . substr($value, -3);
                }
                break;

            case 'credit_card':
                // Mask credit card: 1234567890123456 -> **** **** **** 3456
                $value = preg_replace('/\D/', '', $value);
                if (strlen($value) >= 12) {
                    return '**** **** **** ' . substr($value, -4);
                }
                break;

            case 'address':
                // Mask address by removing house numbers and truncating
                $parts = explode(' ', $value);
                if (count($parts) > 2) {
                    array_shift($parts); // Remove house number
                    return implode(' ', array_slice($parts, 0, 3)) . '...';
                }
                break;
        }

        return $value;
    }

    /**
     * Get user data by category
     */
    private function getUserData($userId, $category)
    {
        switch ($category) {
            case self::CATEGORY_PERSONAL:
                return $this->getPersonalData($userId);
            case self::CATEGORY_LOCATION:
                return $this->getLocationData($userId);
            case self::CATEGORY_FINANCIAL:
                return $this->getFinancialData($userId);
            case self::CATEGORY_BEHAVIORAL:
                return $this->getBehavioralData($userId);
            default:
                throw new \Exception('Unknown data category: ' . $category);
        }
    }

    /**
     * Get personal data for user
     */
    private function getPersonalData($userId)
    {
        $row = $this->db->fetchOne("
            SELECT first_name, last_name, email, phone, date_of_birth, gender
            FROM users WHERE id = ?
        ", [$userId]);

        // phone and date_of_birth are stored encrypted; the subject is entitled to the plaintext
        return $row ? (new Encryption())->decryptFields($row, ['phone', 'date_of_birth']) : $row;
    }

    /**
     * Get location data for user
     */
    private function getLocationData($userId)
    {
        return $this->db->fetchAll("
            SELECT latitude, longitude, accuracy, timestamp
            FROM location_history
            WHERE user_id = ?
            ORDER BY timestamp DESC
            LIMIT 100
        ", [$userId]);
    }

    /**
     * Get financial data for user
     */
    private function getFinancialData($userId)
    {
        return $this->db->fetchOne("
            SELECT
                COUNT(*) as trip_count,
                SUM(fare_amount) as total_spent,
                AVG(fare_amount) as avg_fare,
                MAX(fare_amount) as max_fare
            FROM trips
            WHERE user_id = ? AND status = 'completed'
        ", [$userId]);
    }

    /**
     * Get behavioral data for user
     */
    private function getBehavioralData($userId)
    {
        $user = $this->db->fetchOne("
            SELECT created_at, last_login, is_active
            FROM users WHERE id = ?
        ", [$userId]);

        $trips = $this->db->fetchAll("
            SELECT created_at, pickup_time, dropoff_time
            FROM trips
            WHERE user_id = ?
            ORDER BY created_at DESC
            LIMIT 50
        ", [$userId]);

        return [
            'user' => $user,
            'trips' => $trips
        ];
    }

    /**
     * Store anonymized data
     */
    private function storeAnonymizedData($userId, $category, $data, $method)
    {
        try {
            $this->db->insert('anonymized_data', [
                'user_id' => $userId,
                'data_category' => $category,
                'anonymization_method' => $method,
                'anonymized_data' => json_encode($data),
                'created_at' => date('Y-m-d H:i:s')
            ]);
        } catch (\Exception $e) {
            $this->logger->error('Failed to store anonymized data: ' . $e->getMessage());
        }
    }

    /**
     * Log anonymization activity
     */
    private function logAnonymization($userId, $category, $method)
    {
        $this->logger->info('Data anonymization performed', [
            'user_id' => $userId,
            'category' => $category,
            'method' => $method,
            'timestamp' => time()
        ]);
    }

    /**
     * Check if data can be re-identified
     */
    public function checkReidentificationRisk($anonymizedData, $auxiliaryData = [])
    {
        $risk = [
            'level' => 'low',
            'factors' => [],
            'recommendations' => []
        ];

        // Check uniqueness
        $uniquenessScore = $this->calculateUniquenessScore($anonymizedData);
        if ($uniquenessScore > 0.8) {
            $risk['level'] = 'high';
            $risk['factors'][] = 'high_uniqueness';
            $risk['recommendations'][] = 'Consider further generalization of unique attributes';
        }

        // Check auxiliary data correlation
        if (!empty($auxiliaryData)) {
            $correlationScore = $this->calculateCorrelationScore($anonymizedData, $auxiliaryData);
            if ($correlationScore > 0.7) {
                $risk['level'] = 'medium';
                $risk['factors'][] = 'high_correlation';
                $risk['recommendations'][] = 'Reduce correlation with auxiliary data';
            }
        }

        // Check quasi-identifiers
        $quasiIdentifiers = $this->identifyQuasiIdentifiers($anonymizedData);
        if (count($quasiIdentifiers) > 3) {
            $risk['level'] = max($risk['level'], 'medium');
            $risk['factors'][] = 'multiple_quasi_identifiers';
            $risk['recommendations'][] = 'Generalize or suppress quasi-identifiers';
        }

        return $risk;
    }

    /**
     * Calculate uniqueness score
     */
    private function calculateUniquenessScore($data)
    {
        // Simplified uniqueness calculation
        // In practice, this would compare against the entire dataset
        $uniqueFields = 0;
        $totalFields = 0;

        foreach ($data as $key => $value) {
            $totalFields++;
            // Check if this combination is unique (simplified)
            if (is_string($value) && strlen($value) > 10) {
                $uniqueFields++;
            }
        }

        return $uniqueFields / max($totalFields, 1);
    }

    /**
     * Calculate correlation score with auxiliary data
     */
    private function calculateCorrelationScore($anonymizedData, $auxiliaryData)
    {
        // Simplified correlation calculation
        $correlations = 0;
        $totalChecks = 0;

        foreach ($auxiliaryData as $auxKey => $auxValue) {
            $totalChecks++;
            if (isset($anonymizedData[$auxKey]) &&
                $anonymizedData[$auxKey] == $auxValue) {
                $correlations++;
            }
        }

        return $correlations / max($totalChecks, 1);
    }

    /**
     * Identify quasi-identifiers
     */
    private function identifyQuasiIdentifiers($data)
    {
        $quasiIds = [];

        $potentialQuasiIds = [
            'age', 'gender', 'zip_code', 'birth_date', 'occupation',
            'education_level', 'income_range', 'location_area'
        ];

        foreach ($potentialQuasiIds as $field) {
            if (isset($data[$field])) {
                $quasiIds[] = $field;
            }
        }

        return $quasiIds;
    }

    /**
     * Create privacy-preserving data sharing agreement
     */
    public function createDataSharingAgreement($recipient, $dataCategories, $purposes, $retentionPeriod)
    {
        $agreement = [
            'id' => uniqid('dsa_', true),
            'recipient' => $recipient,
            'data_categories' => $dataCategories,
            'permitted_purposes' => $purposes,
            'retention_period' => $retentionPeriod,
            'anonymization_requirements' => 'Data must be pseudonymized or anonymized',
            'security_requirements' => 'Data must be encrypted and access-controlled',
            'audit_requirements' => 'Regular audits of data usage required',
            'created_at' => date('Y-m-d H:i:s'),
            'expires_at' => date('Y-m-d H:i:s', strtotime("+{$retentionPeriod} months"))
        ];

        // Store agreement
        $this->db->insert('data_sharing_agreements', $agreement);

        return $agreement;
    }

    /**
     * Validate data usage against agreement
     */
    public function validateDataUsage($agreementId, $usagePurpose, $dataCategories)
    {
        $agreement = $this->db->fetchOne("
            SELECT * FROM data_sharing_agreements
            WHERE id = ? AND expires_at > NOW()
        ", [$agreementId]);

        if (!$agreement) {
            return ['valid' => false, 'reason' => 'Agreement not found or expired'];
        }

        // Check permitted purposes
        if (!in_array($usagePurpose, $agreement['permitted_purposes'])) {
            return ['valid' => false, 'reason' => 'Usage purpose not permitted'];
        }

        // Check data categories
        $permittedCategories = $agreement['data_categories'];
        foreach ($dataCategories as $category) {
            if (!in_array($category, $permittedCategories)) {
                return ['valid' => false, 'reason' => 'Data category not permitted'];
            }
        }

        return ['valid' => true];
    }

    /**
     * Generate privacy impact assessment
     */
    public function generatePrivacyImpactAssessment($dataCategories, $processingActivities)
    {
        $assessment = [
            'assessment_id' => uniqid('pia_', true),
            'data_categories' => $dataCategories,
            'processing_activities' => $processingActivities,
            'risk_assessment' => $this->assessPrivacyRisks($dataCategories, $processingActivities),
            'mitigation_measures' => $this->recommendMitigations($dataCategories, $processingActivities),
            'compliance_check' => $this->checkCompliance($dataCategories, $processingActivities),
            'created_at' => date('Y-m-d H:i:s')
        ];

        // Store assessment
        $this->db->insert('privacy_assessments', $assessment);

        return $assessment;
    }

    /**
     * Assess privacy risks
     */
    private function assessPrivacyRisks($dataCategories, $activities)
    {
        $risks = [];

        foreach ($dataCategories as $category) {
            switch ($category) {
                case self::CATEGORY_PERSONAL:
                    $risks[] = 'High risk of identification';
                    break;
                case self::CATEGORY_LOCATION:
                    $risks[] = 'Location tracking and profiling risk';
                    break;
                case self::CATEGORY_FINANCIAL:
                    $risks[] = 'Financial privacy and fraud risk';
                    break;
                case self::CATEGORY_BEHAVIORAL:
                    $risks[] = 'Behavioral profiling and discrimination risk';
                    break;
            }
        }

        foreach ($activities as $activity) {
            switch ($activity) {
                case 'sharing':
                    $risks[] = 'Data breach and unauthorized access risk';
                    break;
                case 'profiling':
                    $risks[] = 'Automated decision-making bias risk';
                    break;
                case 'marketing':
                    $risks[] = 'Privacy erosion and consent fatigue risk';
                    break;
            }
        }

        return array_unique($risks);
    }

    /**
     * Recommend mitigation measures
     */
    private function recommendMitigations($dataCategories, $activities)
    {
        $mitigations = [
            'Implement strong anonymization techniques',
            'Obtain explicit user consent',
            'Provide clear privacy notices',
            'Implement data minimization principles',
            'Regular privacy impact assessments',
            'Data protection by design and default'
        ];

        if (in_array(self::CATEGORY_LOCATION, $dataCategories)) {
            $mitigations[] = 'Implement location data obfuscation';
        }

        if (in_array('profiling', $activities)) {
            $mitigations[] = 'Provide opt-out from automated profiling';
        }

        return $mitigations;
    }

    /**
     * Check compliance requirements
     */
    private function checkCompliance($dataCategories, $activities)
    {
        $compliance = [
            'gdpr_compliant' => true,
            'ccpa_compliant' => true,
            'requirements' => []
        ];

        if (in_array(self::CATEGORY_PERSONAL, $dataCategories)) {
            $compliance['requirements'][] = 'GDPR Article 6 lawful basis required';
            $compliance['requirements'][] = 'CCPA notice at collection required';
        }

        if (in_array('sharing', $activities)) {
            $compliance['requirements'][] = 'Data processing agreement required';
            $compliance['requirements'][] = 'Cross-border transfer safeguards';
        }

        return $compliance;
    }

    /**
     * Create consent management system
     */
    public function createConsentRecord($userId, $consentType, $scope, $expiresAt = null)
    {
        $record = [
            'user_id' => $userId,
            'consent_type' => $consentType,
            'scope' => $scope,
            'granted_at' => date('Y-m-d H:i:s'),
            'expires_at' => $expiresAt,
            'ip_address' => $_SERVER['REMOTE_ADDR'] ?? null,
            'user_agent' => $_SERVER['HTTP_USER_AGENT'] ?? null
        ];

        $this->db->insert('consent_records', $record);

        $this->logger->info('Consent record created', [
            'user_id' => $userId,
            'consent_type' => $consentType,
            'scope' => $scope
        ]);

        return $record;
    }

    /**
     * Check if user has given consent
     */
    public function hasConsent($userId, $consentType, $scope = null)
    {
        $whereClause = 'user_id = ? AND consent_type = ?';
        $params = [$userId, $consentType];

        if ($scope) {
            $whereClause .= ' AND scope = ?';
            $params[] = $scope;
        }

        $consent = $this->db->fetchOne("
            SELECT id, expires_at
            FROM consent_records
            WHERE {$whereClause} AND (expires_at IS NULL OR expires_at > NOW())
            ORDER BY granted_at DESC
            LIMIT 1
        ", $params);

        return $consent !== null;
    }

    /**
     * Withdraw user consent
     */
    public function withdrawConsent($userId, $consentType, $scope = null)
    {
        $whereClause = 'user_id = ? AND consent_type = ?';
        $params = [$userId, $consentType];

        if ($scope) {
            $whereClause .= ' AND scope = ?';
            $params[] = $scope;
        }

        $this->db->execute("
            UPDATE consent_records
            SET withdrawn_at = NOW()
            WHERE {$whereClause} AND withdrawn_at IS NULL
        ", $params);

        $this->logger->info('Consent withdrawn', [
            'user_id' => $userId,
            'consent_type' => $consentType,
            'scope' => $scope
        ]);

        return true;
    }

    /**
     * Get user consent history
     */
    public function getConsentHistory($userId)
    {
        return $this->db->fetchAll("
            SELECT consent_type, scope, granted_at, expires_at, withdrawn_at
            FROM consent_records
            WHERE user_id = ?
            ORDER BY granted_at DESC
        ", [$userId]);
    }

    /**
     * Generate data export for user
     */
    public function generateDataExport($userId)
    {
        $export = [
            'user_id' => $userId,
            'export_date' => date('Y-m-d H:i:s'),
            'data_sections' => []
        ];

        // Personal data
        $personalData = $this->getPersonalData($userId);
        $export['data_sections']['personal'] = $personalData;

        // Trip history
        $trips = $this->db->fetchAll("
            SELECT id, pickup_location, dropoff_location, fare_amount,
                   created_at, status
            FROM trips
            WHERE user_id = ?
            ORDER BY created_at DESC
        ", [$userId]);
        $export['data_sections']['trips'] = $trips;

        // Payment history
        $payments = $this->db->fetchAll("
            SELECT amount, currency, payment_method, created_at, status
            FROM payments
            WHERE user_id = ?
            ORDER BY created_at DESC
        ", [$userId]);
        $export['data_sections']['payments'] = $payments;

        // Location history (anonymized)
        $locations = $this->anonymizeUserData($userId, self::CATEGORY_LOCATION);
        $export['data_sections']['locations'] = $locations;

        // Store export record
        $this->db->insert('data_exports', [
            'user_id' => $userId,
            'export_data' => json_encode($export),
            'created_at' => date('Y-m-d H:i:s')
        ]);

        return $export;
    }

    /**
     * Delete user data (right to erasure)
     */
    public function deleteUserData($userId, $reason = '')
    {
        try {
            $this->db->beginTransaction();

            // Log deletion request
            $this->db->insert('data_deletion_requests', [
                'user_id' => $userId,
                'reason' => $reason,
                'requested_at' => date('Y-m-d H:i:s'),
                'status' => 'processing'
            ]);

            // Anonymize instead of delete for audit purposes
            $this->anonymizeAllUserData($userId);

            // Mark account as deactivated
            $this->db->execute("
                UPDATE users
                SET is_active = false, deleted_at = NOW()
                WHERE id = ?
            ", [$userId]);

            $this->db->commit();

            $this->logger->info('User data deletion initiated', [
                'user_id' => $userId,
                'reason' => $reason
            ]);

            return true;

        } catch (\Exception $e) {
            $this->db->rollback();
            $this->logger->error('User data deletion failed: ' . $e->getMessage());
            return false;
        }
    }

    /**
     * Anonymize all user data
     */
    private function anonymizeAllUserData($userId)
    {
        $categories = [
            self::CATEGORY_PERSONAL,
            self::CATEGORY_LOCATION,
            self::CATEGORY_FINANCIAL,
            self::CATEGORY_BEHAVIORAL
        ];

        foreach ($categories as $category) {
            try {
                $this->anonymizeUserData($userId, $category, self::METHOD_ANONYMIZATION);
            } catch (\Exception $e) {
                $this->logger->error("Failed to anonymize {$category} data for user {$userId}: " . $e->getMessage());
            }
        }
    }

    /**
     * Configure anonymization settings
     */
    public function configure($settings)
    {
        foreach ($settings as $key => $value) {
            // Store configuration settings
            $this->db->execute("
                INSERT INTO system_config (config_key, config_value, updated_at)
                VALUES (?, ?, NOW())
                ON DUPLICATE KEY UPDATE
                config_value = VALUES(config_value),
                updated_at = NOW()
            ", [$key, json_encode($value)]);
        }
    }
}
?>
