<?php
namespace TPT\Core\Audit;

use TPT\Core\Database;
use TPT\Core\Logger;

/**
 * Comprehensive Audit Logging System
 * Tracks all security-relevant events, user actions, and system changes
 */
class AuditLogger
{
    private $db;
    private $logger;
    private $config;
    private $buffer = [];
    private $bufferSize = 10;

    public function __construct()
    {
        $this->db = Database::getInstance();
        $this->logger = new Logger();

        $this->config = [
            'enabled' => true,
            'buffer_size' => 10,
            'async_logging' => false,
            'log_levels' => ['debug', 'info', 'warning', 'error', 'critical'],
            'sensitive_fields' => ['password', 'token', 'secret', 'key', 'ssn', 'credit_card'],
            'max_field_length' => 1000,
            'retention_days' => 2555, // 7 years
            'compliance_flags' => ['gdpr', 'ccpa', 'sox', 'pci_dss']
        ];
    }

    /**
     * Log an audit event
     */
    public function log($eventType, $eventCategory = 'user_action', $data = [])
    {
        if (!$this->config['enabled']) {
            return;
        }

        $auditData = $this->prepareAuditData($eventType, $eventCategory, $data);

        if ($this->config['async_logging']) {
            $this->bufferEvent($auditData);
        } else {
            $this->writeAuditLog($auditData);
        }

        // Also log to system logger for immediate visibility
        $this->logger->info('Audit Event', [
            'event_type' => $eventType,
            'category' => $eventCategory,
            'user_id' => $auditData['user_id'] ?? null,
            'resource_type' => $auditData['resource_type'] ?? null,
            'severity' => $auditData['severity'] ?? 'info'
        ]);
    }

    /**
     * Log user authentication events
     */
    public function logAuthEvent($event, $userId, $context = [])
    {
        $this->log($event, 'security', array_merge([
            'user_id' => $userId,
            'resource_type' => 'user',
            'resource_id' => $userId,
            'action' => $event,
            'severity' => $this->getAuthEventSeverity($event)
        ], $context));
    }

    /**
     * Log data access events (GDPR compliance)
     */
    public function logDataAccess($accessorId, $dataSubjectId, $dataCategory, $accessType, $context = [])
    {
        $this->log('data_access', 'data_access', array_merge([
            'user_id' => $accessorId,
            'accessor_id' => $accessorId,
            'data_subject_id' => $dataSubjectId,
            'data_category' => $dataCategory,
            'access_type' => $accessType,
            'resource_type' => 'user_data',
            'resource_id' => $dataSubjectId,
            'action' => $accessType,
            'severity' => 'info',
            'is_compliance_event' => true,
            'compliance_flags' => ['gdpr']
        ], $context));
    }

    /**
     * Log security incidents
     */
    public function logSecurityIncident($incidentType, $severity, $description, $context = [])
    {
        $this->log('security_incident', 'security', array_merge([
            'incident_type' => $incidentType,
            'severity' => $severity,
            'description' => $description,
            'action' => 'detected',
            'requires_review' => true
        ], $context));
    }

    /**
     * Log API access events
     */
    public function logApiAccess($userId, $endpoint, $method, $statusCode, $context = [])
    {
        $this->log('api_access', 'system', array_merge([
            'user_id' => $userId,
            'api_endpoint' => $endpoint,
            'http_method' => $method,
            'response_status' => $statusCode,
            'resource_type' => 'api_endpoint',
            'action' => 'access',
            'severity' => $statusCode >= 400 ? 'warning' : 'info'
        ], $context));
    }

    /**
     * Log configuration changes
     */
    public function logConfigChange($configKey, $oldValue, $newValue, $changedBy, $context = [])
    {
        $this->log('config_change', 'admin', array_merge([
            'resource_type' => 'configuration',
            'resource_id' => $configKey,
            'action' => 'update',
            'old_values' => ['value' => $this->sanitizeValue($oldValue)],
            'new_values' => ['value' => $this->sanitizeValue($newValue)],
            'user_id' => $changedBy,
            'severity' => 'warning',
            'requires_review' => true
        ], $context));
    }

    /**
     * Log consent changes (GDPR compliance)
     */
    public function logConsentChange($userId, $consentType, $action, $context = [])
    {
        $this->log('consent_change', 'data_access', array_merge([
            'user_id' => $userId,
            'resource_type' => 'consent',
            'resource_id' => $userId,
            'action' => $action,
            'consent_type' => $consentType,
            'severity' => 'info',
            'is_compliance_event' => true,
            'compliance_flags' => ['gdpr']
        ], $context));
    }

    /**
     * Log file access events
     */
    public function logFileAccess($userId, $fileId, $accessType, $context = [])
    {
        $this->log('file_access', 'system', array_merge([
            'user_id' => $userId,
            'resource_type' => 'file',
            'resource_id' => $fileId,
            'action' => $accessType,
            'severity' => 'info'
        ], $context));
    }

    /**
     * Log business rule violations
     */
    public function logBusinessRuleViolation($ruleName, $userId, $description, $context = [])
    {
        $this->log('business_rule_violation', 'security', array_merge([
            'user_id' => $userId,
            'resource_type' => 'business_rule',
            'action' => 'violation',
            'severity' => 'warning',
            'description' => $description,
            'rule_name' => $ruleName,
            'requires_review' => true
        ], $context));
    }

    /**
     * Prepare audit data for logging
     */
    private function prepareAuditData($eventType, $eventCategory, $data)
    {
        $auditData = [
            'event_type' => $eventType,
            'event_category' => $eventCategory,
            'severity' => $data['severity'] ?? 'info',
            'user_id' => $data['user_id'] ?? null,
            'session_id' => $data['session_id'] ?? null,
            'ip_address' => $data['ip_address'] ?? null,
            'user_agent' => $data['user_agent'] ?? null,
            'location_data' => isset($data['location_data']) ? json_encode($data['location_data']) : null,
            'device_fingerprint' => $data['device_fingerprint'] ?? null,
            'resource_type' => $data['resource_type'] ?? null,
            'resource_id' => $data['resource_id'] ?? null,
            'action' => $data['action'] ?? null,
            'old_values' => isset($data['old_values']) ? json_encode($this->sanitizeData($data['old_values'])) : null,
            'new_values' => isset($data['new_values']) ? json_encode($this->sanitizeData($data['new_values'])) : null,
            'metadata' => isset($data['metadata']) ? json_encode($data['metadata']) : null,
            'api_endpoint' => $data['api_endpoint'] ?? null,
            'http_method' => $data['http_method'] ?? null,
            'response_status' => $data['response_status'] ?? null,
            'processing_time_ms' => $data['processing_time_ms'] ?? null,
            'error_message' => $data['error_message'] ?? null,
            'compliance_flags' => isset($data['compliance_flags']) ? $data['compliance_flags'] : null,
            'retention_period_days' => $data['retention_period_days'] ?? $this->config['retention_days'],
            'is_compliance_event' => $data['is_compliance_event'] ?? false,
            'requires_review' => $data['requires_review'] ?? false,
            'reviewed_by' => $data['reviewed_by'] ?? null,
            'review_notes' => $data['review_notes'] ?? null,
            'created_at' => date('c')
        ];

        // Set expiration date based on retention policy
        if ($auditData['retention_period_days']) {
            $auditData['expires_at'] = date('c', strtotime("+{$auditData['retention_period_days']} days"));
        }

        return $auditData;
    }

    /**
     * Write audit log to database
     */
    private function writeAuditLog($auditData)
    {
        try {
            $this->db->insert('audit_logs', $auditData);
        } catch (\Exception $e) {
            // Fallback to system log if database logging fails
            $this->logger->error('Failed to write audit log to database: ' . $e->getMessage(), $auditData);
        }
    }

    /**
     * Buffer event for async processing
     */
    private function bufferEvent($auditData)
    {
        $this->buffer[] = $auditData;

        if (count($this->buffer) >= $this->config['buffer_size']) {
            $this->flushBuffer();
        }
    }

    /**
     * Flush buffered events to database
     */
    public function flushBuffer()
    {
        if (empty($this->buffer)) {
            return;
        }

        try {
            // Bulk insert for better performance
            $this->db->bulkInsert('audit_logs', $this->buffer);
            $this->buffer = [];
        } catch (\Exception $e) {
            $this->logger->error('Failed to flush audit log buffer: ' . $e->getMessage());
        }
    }

    /**
     * Sanitize sensitive data before logging
     */
    private function sanitizeData($data)
    {
        if (!is_array($data)) {
            return $this->sanitizeValue($data);
        }

        $sanitized = [];
        foreach ($data as $key => $value) {
            if (is_array($value)) {
                $sanitized[$key] = $this->sanitizeData($value);
            } else {
                $sanitized[$key] = $this->sanitizeValue($value, $key);
            }
        }

        return $sanitized;
    }

    /**
     * Sanitize individual value
     */
    private function sanitizeValue($value, $key = null)
    {
        if ($value === null) {
            return $value;
        }

        // Check if field name indicates sensitive data
        if ($key && $this->isSensitiveField($key)) {
            return '[REDACTED]';
        }

        // Limit field length
        if (is_string($value) && strlen($value) > $this->config['max_field_length']) {
            $value = substr($value, 0, $this->config['max_field_length']) . '...[TRUNCATED]';
        }

        return $value;
    }

    /**
     * Check if field contains sensitive data
     */
    private function isSensitiveField($fieldName)
    {
        $fieldName = strtolower($fieldName);
        foreach ($this->config['sensitive_fields'] as $sensitiveField) {
            if (strpos($fieldName, $sensitiveField) !== false) {
                return true;
            }
        }
        return false;
    }

    /**
     * Get severity level for authentication events
     */
    private function getAuthEventSeverity($event)
    {
        $severityMap = [
            'login_success' => 'info',
            'login_failure' => 'warning',
            'logout' => 'info',
            'password_change' => 'warning',
            'password_reset_request' => 'warning',
            'password_reset' => 'warning',
            'account_lockout' => 'error',
            'account_unlock' => 'info',
            'mfa_enabled' => 'info',
            'mfa_disabled' => 'warning',
            'mfa_verification_failure' => 'warning',
            'suspicious_login' => 'error',
            'brute_force_attempt' => 'critical'
        ];

        return $severityMap[$event] ?? 'info';
    }

    /**
     * Search audit logs
     */
    public function search($filters = [], $limit = 100, $offset = 0)
    {
        $where = [];
        $params = [];

        if (!empty($filters['event_type'])) {
            $where[] = 'event_type = ?';
            $params[] = $filters['event_type'];
        }

        if (!empty($filters['event_category'])) {
            $where[] = 'event_category = ?';
            $params[] = $filters['event_category'];
        }

        if (!empty($filters['user_id'])) {
            $where[] = 'user_id = ?';
            $params[] = $filters['user_id'];
        }

        if (!empty($filters['resource_type'])) {
            $where[] = 'resource_type = ?';
            $params[] = $filters['resource_type'];
        }

        if (!empty($filters['severity'])) {
            $where[] = 'severity = ?';
            $params[] = $filters['severity'];
        }

        if (!empty($filters['date_from'])) {
            $where[] = 'created_at >= ?';
            $params[] = $filters['date_from'];
        }

        if (!empty($filters['date_to'])) {
            $where[] = 'created_at <= ?';
            $params[] = $filters['date_to'];
        }

        if (!empty($filters['ip_address'])) {
            $where[] = 'ip_address = ?';
            $params[] = $filters['ip_address'];
        }

        $whereClause = !empty($where) ? 'WHERE ' . implode(' AND ', $where) : '';

        $sql = "SELECT * FROM audit_logs {$whereClause} ORDER BY created_at DESC LIMIT ? OFFSET ?";
        $params[] = $limit;
        $params[] = $offset;

        return $this->db->fetchAll($sql, $params);
    }

    /**
     * Get audit statistics
     */
    public function getStatistics($dateFrom = null, $dateTo = null)
    {
        $params = [];
        $dateFilter = '';

        if ($dateFrom && $dateTo) {
            $dateFilter = 'WHERE created_at BETWEEN ? AND ?';
            $params = [$dateFrom, $dateTo];
        } elseif ($dateFrom) {
            $dateFilter = 'WHERE created_at >= ?';
            $params = [$dateFrom];
        } elseif ($dateTo) {
            $dateFilter = 'WHERE created_at <= ?';
            $params = [$dateTo];
        }

        $sql = "
            SELECT
                event_category,
                event_type,
                severity,
                COUNT(*) as count
            FROM audit_logs
            {$dateFilter}
            GROUP BY event_category, event_type, severity
            ORDER BY count DESC
        ";

        return $this->db->fetchAll($sql, $params);
    }

    /**
     * Export audit logs for compliance
     */
    public function export($filters = [], $format = 'json')
    {
        $logs = $this->search($filters, 10000); // Export up to 10k records

        switch ($format) {
            case 'json':
                return json_encode($logs, JSON_PRETTY_PRINT);

            case 'csv':
                return $this->exportToCSV($logs);

            default:
                return json_encode($logs);
        }
    }

    /**
     * Export to CSV format
     */
    private function exportToCSV($logs)
    {
        if (empty($logs)) {
            return '';
        }

        $output = fopen('php://temp', 'r+');

        // Write CSV header
        fputcsv($output, array_keys($logs[0]));

        // Write data rows
        foreach ($logs as $log) {
            fputcsv($output, $log);
        }

        rewind($output);
        $csv = stream_get_contents($output);
        fclose($output);

        return $csv;
    }

    /**
     * Configure audit logging settings
     */
    public function configure($settings)
    {
        $this->config = array_merge($this->config, $settings);
        $this->bufferSize = $this->config['buffer_size'];
    }

    /**
     * Destructor - flush any remaining buffered events
     */
    public function __destruct()
    {
        $this->flushBuffer();
    }
}
