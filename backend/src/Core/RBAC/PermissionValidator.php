<?php
namespace TPT\Core\RBAC;

use TPT\Core\Database;
use TPT\Core\RBAC;
use TPT\Core\Audit\AuditLogger;

/**
 * Advanced Permission Validator
 * Provides comprehensive permission validation with context awareness
 */
class PermissionValidator
{
    private $db;
    private $rbac;
    private $auditLogger;
    private $cache = [];
    private $config;

    public function __construct()
    {
        $this->db = Database::getInstance();
        $this->rbac = new RBAC($this->db);
        $this->auditLogger = new AuditLogger();

        $this->config = [
            'cache_enabled' => true,
            'cache_ttl' => 300,
            'enable_dynamic_permissions' => true,
            'enable_business_rules' => true,
            'audit_decisions' => true
        ];
    }

    /**
     * Validate permission with full context
     */
    public function validate($userId, $permission, $context = [])
    {
        $startTime = microtime(true);

        // Check cache first
        $cacheKey = $this->getCacheKey($userId, $permission, $context);
        if ($this->config['cache_enabled'] && isset($this->cache[$cacheKey])) {
            return $this->cache[$cacheKey];
        }

        $result = [
            'granted' => false,
            'reason' => 'denied',
            'confidence' => 0,
            'metadata' => [],
            'processing_time_ms' => 0
        ];

        try {
            // 1. Basic RBAC check
            $rbacResult = $this->checkRBACPermission($userId, $permission);
            if ($rbacResult['granted']) {
                $result = array_merge($result, $rbacResult);
                $result['confidence'] = 1.0;
            }

            // 2. Context-aware permission check
            if (!$result['granted']) {
                $contextResult = $this->checkContextAwarePermission($userId, $permission, $context);
                if ($contextResult['granted']) {
                    $result = array_merge($result, $contextResult);
                    $result['confidence'] = 0.9;
                }
            }

            // 3. Business rule validation
            if ($this->config['enable_business_rules'] && !$result['granted']) {
                $businessResult = $this->checkBusinessRules($userId, $permission, $context);
                if ($businessResult['granted']) {
                    $result = array_merge($result, $businessResult);
                    $result['confidence'] = 0.8;
                }
            }

            // 4. Dynamic permission evaluation
            if ($this->config['enable_dynamic_permissions'] && !$result['granted']) {
                $dynamicResult = $this->checkDynamicPermissions($userId, $permission, $context);
                if ($dynamicResult['granted']) {
                    $result = array_merge($result, $dynamicResult);
                    $result['confidence'] = 0.7;
                }
            }

            // 5. Risk-based assessment
            $result['risk_level'] = $this->assessRiskLevel($userId, $permission, $context, $result);

        } catch (\Exception $e) {
            $result['granted'] = false;
            $result['reason'] = 'error';
            $result['error'] = $e->getMessage();

            $this->auditLogger->log('permission_validation_error', 'system', [
                'user_id' => $userId,
                'permission' => $permission,
                'context' => $context,
                'error' => $e->getMessage()
            ]);
        }

        $result['processing_time_ms'] = round((microtime(true) - $startTime) * 1000, 2);

        // Cache the result
        if ($this->config['cache_enabled']) {
            $this->cache[$cacheKey] = $result;
        }

        // Audit the decision
        if ($this->config['audit_decisions']) {
            $this->auditDecision($userId, $permission, $context, $result);
        }

        return $result;
    }

    /**
     * Check basic RBAC permission
     */
    private function checkRBACPermission($userId, $permission)
    {
        $hasPermission = $this->rbac->hasPermission($userId, $permission);

        return [
            'granted' => $hasPermission,
            'reason' => $hasPermission ? 'rbac_granted' : 'rbac_denied',
            'method' => 'rbac',
            'metadata' => [
                'user_permissions' => $this->rbac->getUserPermissions($userId),
                'user_roles' => $this->rbac->getUserRoles($userId)
            ]
        ];
    }

    /**
     * Check context-aware permissions
     */
    private function checkContextAwarePermission($userId, $permission, $context)
    {
        $result = [
            'granted' => false,
            'reason' => 'context_denied',
            'method' => 'context_aware',
            'metadata' => []
        ];

        // Time-based permissions
        if ($this->checkTimeBasedPermission($userId, $permission, $context)) {
            $result['granted'] = true;
            $result['reason'] = 'time_based_granted';
            $result['metadata']['time_restriction'] = true;
        }

        // Location-based permissions
        if (!$result['granted'] && $this->checkLocationBasedPermission($userId, $permission, $context)) {
            $result['granted'] = true;
            $result['reason'] = 'location_based_granted';
            $result['metadata']['location_restriction'] = true;
        }

        // Device-based permissions
        if (!$result['granted'] && $this->checkDeviceBasedPermission($userId, $permission, $context)) {
            $result['granted'] = true;
            $result['reason'] = 'device_based_granted';
            $result['metadata']['device_restriction'] = true;
        }

        // Resource ownership
        if (!$result['granted'] && $this->checkResourceOwnership($userId, $permission, $context)) {
            $result['granted'] = true;
            $result['reason'] = 'resource_ownership';
            $result['metadata']['is_owner'] = true;
        }

        return $result;
    }

    /**
     * Check business rules
     */
    private function checkBusinessRules($userId, $permission, $context)
    {
        $result = [
            'granted' => false,
            'reason' => 'business_rule_denied',
            'method' => 'business_rule',
            'metadata' => []
        ];

        // Account status rules
        if ($this->checkAccountStatusRules($userId, $permission)) {
            $result['granted'] = true;
            $result['reason'] = 'account_status_granted';
        }

        // Usage limit rules
        if (!$result['granted'] && $this->checkUsageLimitRules($userId, $permission, $context)) {
            $result['granted'] = true;
            $result['reason'] = 'usage_limit_granted';
        }

        // Compliance rules
        if (!$result['granted'] && $this->checkComplianceRules($userId, $permission, $context)) {
            $result['granted'] = true;
            $result['reason'] = 'compliance_granted';
        }

        return $result;
    }

    /**
     * Check dynamic permissions
     */
    private function checkDynamicPermissions($userId, $permission, $context)
    {
        $result = [
            'granted' => false,
            'reason' => 'dynamic_denied',
            'method' => 'dynamic',
            'metadata' => []
        ];

        // Load dynamic permission rules from database
        $dynamicRules = $this->loadDynamicRules($permission);

        foreach ($dynamicRules as $rule) {
            if ($this->evaluateDynamicRule($userId, $rule, $context)) {
                $result['granted'] = true;
                $result['reason'] = 'dynamic_rule_granted';
                $result['metadata']['rule_id'] = $rule['id'];
                $result['metadata']['rule_name'] = $rule['name'];
                break;
            }
        }

        return $result;
    }

    /**
     * Check time-based permissions
     */
    private function checkTimeBasedPermission($userId, $permission, $context)
    {
        // Example: Certain permissions only available during business hours
        $currentHour = (int) date('H');
        $businessHours = [9, 17]; // 9 AM to 5 PM

        $timeSensitivePermissions = [
            'admin.config.update',
            'system.settings.modify'
        ];

        if (in_array($permission, $timeSensitivePermissions)) {
            return $currentHour >= $businessHours[0] && $currentHour <= $businessHours[1];
        }

        return true; // No time restriction
    }

    /**
     * Check location-based permissions
     */
    private function checkLocationBasedPermission($userId, $permission, $context)
    {
        // Example: Certain permissions only available from specific locations
        if (!isset($context['ip_address'])) {
            return true;
        }

        $ip = $context['ip_address'];

        // Check if IP is from allowed countries/regions
        $allowedCountries = $this->getAllowedCountriesForPermission($permission);

        if (!empty($allowedCountries)) {
            $country = $this->getCountryFromIP($ip);
            return in_array($country, $allowedCountries);
        }

        return true;
    }

    /**
     * Check device-based permissions
     */
    private function checkDeviceBasedPermission($userId, $permission, $context)
    {
        // Example: Certain permissions require specific device types
        if (!isset($context['user_agent'])) {
            return true;
        }

        $userAgent = $context['user_agent'];

        // Admin permissions might require desktop access
        if (strpos($permission, 'admin.') === 0) {
            return !$this->isMobileDevice($userAgent);
        }

        return true;
    }

    /**
     * Check resource ownership
     */
    private function checkResourceOwnership($userId, $permission, $context)
    {
        if (!isset($context['resource_type']) || !isset($context['resource_id'])) {
            return false;
        }

        $resourceType = $context['resource_type'];
        $resourceId = $context['resource_id'];

        $ownershipQueries = [
            'user' => "SELECT id FROM users WHERE id = ? AND id = ?",
            'trip' => "SELECT id FROM trips WHERE id = ? AND user_id = ?",
            'group' => "SELECT id FROM groups WHERE id = ? AND owner_id = ?",
            'payment' => "SELECT id FROM transactions WHERE id = ? AND user_id = ?",
            'support_ticket' => "SELECT id FROM support_tickets WHERE id = ? AND user_id = ?"
        ];

        if (isset($ownershipQueries[$resourceType])) {
            $result = $this->db->fetchOne($ownershipQueries[$resourceType], [$resourceId, $userId]);
            // fetch() returns false when no row matches: that is not ownership
            return $result !== false && $result !== null;
        }

        return false;
    }

    /**
     * Check account status rules
     */
    private function checkAccountStatusRules($userId, $permission)
    {
        $user = $this->db->fetchOne(
            "SELECT is_active, email_verified FROM users WHERE id = ?",
            [$userId]
        );

        if (!$user) {
            return false;
        }

        // Account must be active
        if (!$user['is_active']) {
            return false;
        }

        // Certain permissions require email verification
        $verificationRequired = [
            'payments.create',
            'groups.create',
            'admin.access'
        ];

        if (in_array($permission, $verificationRequired) && !$user['email_verified']) {
            return false;
        }

        return true;
    }

    /**
     * Check usage limit rules
     */
    private function checkUsageLimitRules($userId, $permission, $context)
    {
        // Example: API rate limits, daily transaction limits, etc.
        $limits = [
            'trips.create' => ['daily' => 10],
            'payments.create' => ['daily' => 50],
            'support.tickets.create' => ['daily' => 5]
        ];

        if (!isset($limits[$permission])) {
            return true;
        }

        $limit = $limits[$permission];
        $today = date('Y-m-d');

        // Check daily limit
        if (isset($limit['daily'])) {
            $usageCount = $this->getDailyUsageCount($userId, $permission, $today);
            if ($usageCount >= $limit['daily']) {
                return false;
            }
        }

        return true;
    }

    /**
     * Check compliance rules
     */
    private function checkComplianceRules($userId, $permission, $context)
    {
        // Example: GDPR compliance checks
        $gdprSensitivePermissions = [
            'users.view',
            'users.export',
            'data.access'
        ];

        if (in_array($permission, $gdprSensitivePermissions)) {
            // Check if user has consented to data processing
            return $this->hasDataProcessingConsent($userId);
        }

        return true;
    }

    /**
     * Load dynamic permission rules
     */
    private function loadDynamicRules($permission)
    {
        // This would load rules from a database table
        // For now, return empty array
        return [];
    }

    /**
     * Evaluate dynamic rule
     */
    private function evaluateDynamicRule($userId, $rule, $context)
    {
        // This would evaluate custom rule logic
        // For now, return false
        return false;
    }

    /**
     * Assess risk level of permission decision
     */
    private function assessRiskLevel($userId, $permission, $context, $result)
    {
        $riskScore = 0;

        // Permission risk levels
        $highRiskPermissions = [
            'admin.config.update',
            'users.delete',
            'system.settings.modify',
            'data.export'
        ];

        if (in_array($permission, $highRiskPermissions)) {
            $riskScore += 3;
        }

        // Context risk factors
        if (isset($context['ip_address'])) {
            if ($this->isSuspiciousIP($context['ip_address'])) {
                $riskScore += 2;
            }
        }

        if (isset($context['user_agent'])) {
            if ($this->isSuspiciousUserAgent($context['user_agent'])) {
                $riskScore += 1;
            }
        }

        // User risk factors
        $userRisk = $this->getUserRiskScore($userId);
        $riskScore += $userRisk;

        // Decision confidence modifier
        if ($result['confidence'] < 0.8) {
            $riskScore += 1;
        }

        // Determine risk level
        if ($riskScore >= 5) {
            return 'high';
        } elseif ($riskScore >= 3) {
            return 'medium';
        } else {
            return 'low';
        }
    }

    /**
     * Get daily usage count
     */
    private function getDailyUsageCount($userId, $permission, $date)
    {
        // This would query audit logs to count usage
        // For now, return 0
        return 0;
    }

    /**
     * Check data processing consent
     */
    private function hasDataProcessingConsent($userId)
    {
        $consent = $this->db->fetchOne(
            "SELECT consented FROM user_consents WHERE user_id = ? AND consent_type = 'data_processing'",
            [$userId]
        );

        return $consent && $consent['consented'];
    }

    /**
     * Get allowed countries for permission
     */
    private function getAllowedCountriesForPermission($permission)
    {
        // This would load country restrictions from database
        // For now, return empty array (no restrictions)
        return [];
    }

    /**
     * Get country from IP address
     */
    private function getCountryFromIP($ip)
    {
        // This would use a GeoIP service
        // For now, return null
        return null;
    }

    /**
     * Check if device is mobile
     */
    private function isMobileDevice($userAgent)
    {
        $mobileKeywords = ['mobile', 'android', 'iphone', 'ipad', 'windows phone'];
        $userAgent = strtolower($userAgent);

        foreach ($mobileKeywords as $keyword) {
            if (strpos($userAgent, $keyword) !== false) {
                return true;
            }
        }

        return false;
    }

    /**
     * Check if IP is suspicious
     */
    private function isSuspiciousIP($ip)
    {
        // This would check against known malicious IP lists
        // For now, return false
        return false;
    }

    /**
     * Check if user agent is suspicious
     */
    private function isSuspiciousUserAgent($userAgent)
    {
        // This would check for suspicious patterns
        // For now, return false
        return false;
    }

    /**
     * Get user risk score
     */
    private function getUserRiskScore($userId)
    {
        // This would calculate risk based on user behavior
        // For now, return 0
        return 0;
    }

    /**
     * Get cache key
     */
    private function getCacheKey($userId, $permission, $context)
    {
        $contextHash = md5(json_encode($context));
        return $userId . ':' . $permission . ':' . $contextHash;
    }

    /**
     * Audit permission decision
     */
    private function auditDecision($userId, $permission, $context, $result)
    {
        $this->auditLogger->log('permission_decision', 'security', [
            'user_id' => $userId,
            'permission' => $permission,
            'context' => $context,
            'decision' => $result['granted'] ? 'granted' : 'denied',
            'reason' => $result['reason'],
            'confidence' => $result['confidence'],
            'risk_level' => $result['risk_level'],
            'processing_time_ms' => $result['processing_time_ms'],
            'method' => $result['method'] ?? 'unknown'
        ]);
    }

    /**
     * Clear permission cache
     */
    public function clearCache($userId = null)
    {
        if ($userId) {
            $this->cache = array_filter($this->cache, function($key) use ($userId) {
                return !str_starts_with($key, $userId . ':');
            }, ARRAY_FILTER_USE_KEY);
        } else {
            $this->cache = [];
        }
    }

    /**
     * Configure validator settings
     */
    public function configure($settings)
    {
        $this->config = array_merge($this->config, $settings);
    }

    /**
     * Get validator statistics
     */
    public function getStatistics()
    {
        return [
            'cache_size' => count($this->cache),
            'cache_enabled' => $this->config['cache_enabled'],
            'dynamic_permissions_enabled' => $this->config['enable_dynamic_permissions'],
            'business_rules_enabled' => $this->config['enable_business_rules'],
            'audit_enabled' => $this->config['audit_decisions']
        ];
    }

    /**
     * Validate bulk permissions
     */
    public function validateBulk($userId, $permissions, $context = [])
    {
        $results = [];

        foreach ($permissions as $permission) {
            $results[$permission] = $this->validate($userId, $permission, $context);
        }

        return $results;
    }

    /**
     * Check if user has any of the permissions
     */
    public function hasAnyPermission($userId, $permissions, $context = [])
    {
        foreach ($permissions as $permission) {
            $result = $this->validate($userId, $permission, $context);
            if ($result['granted']) {
                return true;
            }
        }

        return false;
    }

    /**
     * Check if user has all permissions
     */
    public function hasAllPermissions($userId, $permissions, $context = [])
    {
        foreach ($permissions as $permission) {
            $result = $this->validate($userId, $permission, $context);
            if (!$result['granted']) {
                return false;
            }
        }

        return true;
    }
}
