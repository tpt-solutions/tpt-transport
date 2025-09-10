<?php
namespace TPT\Core\Audit;

use TPT\Core\Database;
use TPT\Core\Logger;

/**
 * Audit Log Retention and Cleanup Management
 * Handles automatic cleanup of audit logs based on retention policies
 */
class AuditRetention
{
    private $db;
    private $logger;
    private $auditLogger;
    private $config;

    public function __construct()
    {
        $this->db = Database::getInstance();
        $this->logger = new Logger();
        $this->auditLogger = new AuditLogger();

        $this->config = [
            'enabled' => true,
            'cleanup_interval_hours' => 24, // Run cleanup daily
            'batch_size' => 1000, // Process records in batches
            'dry_run' => false, // Set to true to preview deletions without executing
            'retention_policies' => [
                'audit_logs' => 2555, // 7 years
                'data_access_logs' => 2555, // 7 years
                'api_usage_logs' => 365, // 1 year
                'file_access_logs' => 1095, // 3 years
                'security_events' => 2555, // 7 years
                'consent_audit_logs' => 2555, // 7 years
                'config_change_logs' => 2555, // 7 years
                'validation_logs' => 90, // 90 days
                'file_upload_logs' => 365, // 1 year
                'csp_violations' => 90, // 90 days
                'sql_injection_attempts' => 1095, // 3 years
                'xss_attempts' => 1095, // 3 years
                'ddos_attacks' => 1095, // 3 years
                'ip_blocks' => 365, // 1 year
                'request_queue' => 30, // 30 days
                'security_incidents' => 2555, // 7 years
                'compliance_audits' => 2555, // 7 years
                'data_anonymization_logs' => 2555, // 7 years
                'location_sharing_logs' => 2555, // 7 years
                'data_deletion_logs' => 2555, // 7 years
                'data_export_logs' => 2555, // 7 years
                'audit_retention_logs' => 2555 // 7 years
            ],
            'deletion_methods' => [
                'audit_logs' => 'delete',
                'data_access_logs' => 'delete',
                'api_usage_logs' => 'delete',
                'file_access_logs' => 'delete',
                'security_events' => 'delete',
                'consent_audit_logs' => 'delete',
                'config_change_logs' => 'delete',
                'validation_logs' => 'delete',
                'file_upload_logs' => 'delete',
                'csp_violations' => 'delete',
                'sql_injection_attempts' => 'delete',
                'xss_attempts' => 'delete',
                'ddos_attacks' => 'delete',
                'ip_blocks' => 'delete',
                'request_queue' => 'delete',
                'security_incidents' => 'delete',
                'compliance_audits' => 'delete',
                'data_anonymization_logs' => 'delete',
                'location_sharing_logs' => 'anonymize',
                'data_deletion_logs' => 'delete',
                'data_export_logs' => 'delete',
                'audit_retention_logs' => 'delete'
            ]
        ];
    }

    /**
     * Run automatic cleanup based on retention policies
     */
    public function runCleanup()
    {
        if (!$this->config['enabled']) {
            $this->logger->info('Audit retention cleanup is disabled');
            return;
        }

        $this->logger->info('Starting audit retention cleanup');

        $totalDeleted = 0;
        $totalAnonymized = 0;
        $totalArchived = 0;

        foreach ($this->config['retention_policies'] as $table => $retentionDays) {
            try {
                $result = $this->cleanupTable($table, $retentionDays);
                $totalDeleted += $result['deleted'];
                $totalAnonymized += $result['anonymized'];
                $totalArchived += $result['archived'];

                $this->logger->info("Cleaned up table {$table}", [
                    'retention_days' => $retentionDays,
                    'deleted' => $result['deleted'],
                    'anonymized' => $result['anonymized'],
                    'archived' => $result['archived']
                ]);

            } catch (\Exception $e) {
                $this->logger->error("Failed to cleanup table {$table}: " . $e->getMessage());
            }
        }

        // Log the retention activity
        $this->logRetentionActivity($totalDeleted, $totalAnonymized, $totalArchived);

        $this->logger->info('Completed audit retention cleanup', [
            'total_deleted' => $totalDeleted,
            'total_anonymized' => $totalAnonymized,
            'total_archived' => $totalArchived
        ]);
    }

    /**
     * Clean up a specific table based on retention policy
     */
    private function cleanupTable($table, $retentionDays)
    {
        $cutoffDate = date('Y-m-d H:i:s', strtotime("-{$retentionDays} days"));
        $deletionMethod = $this->config['deletion_methods'][$table] ?? 'delete';

        $result = [
            'deleted' => 0,
            'anonymized' => 0,
            'archived' => 0
        ];

        // Get count of records to be processed
        $countQuery = "SELECT COUNT(*) as count FROM {$table} WHERE created_at < ?";
        $count = $this->db->fetchOne($countQuery, [$cutoffDate]);

        if ($count['count'] == 0) {
            return $result;
        }

        $this->logger->info("Processing {$count['count']} records in {$table} for cleanup");

        switch ($deletionMethod) {
            case 'delete':
                $result['deleted'] = $this->deleteRecords($table, $cutoffDate);
                break;

            case 'anonymize':
                $result['anonymized'] = $this->anonymizeRecords($table, $cutoffDate);
                break;

            case 'archive':
                $result['archived'] = $this->archiveRecords($table, $cutoffDate);
                break;

            default:
                $this->logger->warning("Unknown deletion method '{$deletionMethod}' for table {$table}");
        }

        return $result;
    }

    /**
     * Delete records directly
     */
    private function deleteRecords($table, $cutoffDate)
    {
        if ($this->config['dry_run']) {
            $countQuery = "SELECT COUNT(*) as count FROM {$table} WHERE created_at < ?";
            $count = $this->db->fetchOne($countQuery, [$cutoffDate]);
            $this->logger->info("DRY RUN: Would delete {$count['count']} records from {$table}");
            return 0;
        }

        $totalDeleted = 0;
        $batchSize = $this->config['batch_size'];

        while (true) {
            // Get batch of IDs to delete
            $idsQuery = "SELECT id FROM {$table} WHERE created_at < ? LIMIT ?";
            $ids = $this->db->fetchAll($idsQuery, [$cutoffDate, $batchSize]);

            if (empty($ids)) {
                break;
            }

            $idList = array_column($ids, 'id');
            $placeholders = str_repeat('?,', count($idList) - 1) . '?';

            // Delete the batch
            $deleteQuery = "DELETE FROM {$table} WHERE id IN ({$placeholders})";
            $deleted = $this->db->execute($deleteQuery, $idList);

            $totalDeleted += $deleted;

            if ($deleted < $batchSize) {
                break; // No more records to process
            }
        }

        return $totalDeleted;
    }

    /**
     * Anonymize records instead of deleting
     */
    private function anonymizeRecords($table, $cutoffDate)
    {
        if ($this->config['dry_run']) {
            $countQuery = "SELECT COUNT(*) as count FROM {$table} WHERE created_at < ?";
            $count = $this->db->fetchOne($countQuery, [$cutoffDate]);
            $this->logger->info("DRY RUN: Would anonymize {$count['count']} records in {$table}");
            return 0;
        }

        $anonymizationRules = $this->getAnonymizationRules($table);
        $totalAnonymized = 0;
        $batchSize = $this->config['batch_size'];

        while (true) {
            // Get batch of records to anonymize
            $recordsQuery = "SELECT * FROM {$table} WHERE created_at < ? LIMIT ?";
            $records = $this->db->fetchAll($recordsQuery, [$cutoffDate, $batchSize]);

            if (empty($records)) {
                break;
            }

            foreach ($records as $record) {
                $this->anonymizeRecord($table, $record, $anonymizationRules);
                $totalAnonymized++;
            }

            if (count($records) < $batchSize) {
                break; // No more records to process
            }
        }

        return $totalAnonymized;
    }

    /**
     * Archive records to separate storage
     */
    private function archiveRecords($table, $cutoffDate)
    {
        if ($this->config['dry_run']) {
            $countQuery = "SELECT COUNT(*) as count FROM {$table} WHERE created_at < ?";
            $count = $this->db->fetchOne($countQuery, [$cutoffDate]);
            $this->logger->info("DRY RUN: Would archive {$count['count']} records from {$table}");
            return 0;
        }

        // For now, just log that archiving would happen
        // In a real implementation, you would move records to archive tables or external storage
        $countQuery = "SELECT COUNT(*) as count FROM {$table} WHERE created_at < ?";
        $count = $this->db->fetchOne($countQuery, [$cutoffDate]);

        $this->logger->info("ARCHIVE: Would archive {$count['count']} records from {$table} (not implemented yet)");

        return 0; // Return 0 since archiving is not implemented
    }

    /**
     * Get anonymization rules for a table
     */
    private function getAnonymizationRules($table)
    {
        $rules = [
            'location_sharing_logs' => [
                'shared_location' => 'POINT(0 0)', // Reset to null island
                'accuracy_shared' => 10000, // Very low accuracy
                'user_id' => null, // Remove user association
                'recipient_id' => null // Remove recipient association
            ],
            'audit_logs' => [
                'user_id' => null,
                'ip_address' => '0.0.0.0',
                'user_agent' => 'Anonymized',
                'device_fingerprint' => null,
                'old_values' => null,
                'new_values' => null,
                'metadata' => null
            ]
        ];

        return $rules[$table] ?? [];
    }

    /**
     * Anonymize a single record
     */
    private function anonymizeRecord($table, $record, $rules)
    {
        if (empty($rules)) {
            return;
        }

        $updateData = [];
        $params = [];

        foreach ($rules as $field => $value) {
            if (array_key_exists($field, $record)) {
                $updateData[] = "{$field} = ?";
                $params[] = $value;
            }
        }

        if (!empty($updateData)) {
            $params[] = $record['id'];
            $updateQuery = "UPDATE {$table} SET " . implode(', ', $updateData) . " WHERE id = ?";
            $this->db->execute($updateQuery, $params);
        }
    }

    /**
     * Log retention activity
     */
    private function logRetentionActivity($totalDeleted, $totalAnonymized, $totalArchived)
    {
        $this->db->insert('audit_retention_logs', [
            'records_deleted' => $totalDeleted,
            'records_anonymized' => $totalAnonymized,
            'records_archived' => $totalArchived,
            'data_category' => 'all_audit_logs',
            'retention_period_applied' => 0, // Multiple periods applied
            'deletion_method_used' => 'mixed',
            'execution_reason' => 'scheduled_cleanup',
            'created_at' => date('c')
        ]);
    }

    /**
     * Get retention statistics
     */
    public function getRetentionStatistics()
    {
        $stats = [];

        foreach ($this->config['retention_policies'] as $table => $retentionDays) {
            $cutoffDate = date('Y-m-d H:i:s', strtotime("-{$retentionDays} days"));

            $countQuery = "SELECT COUNT(*) as count FROM {$table} WHERE created_at < ?";
            $count = $this->db->fetchOne($countQuery, [$cutoffDate]);

            $oldestQuery = "SELECT MIN(created_at) as oldest FROM {$table}";
            $oldest = $this->db->fetchOne($oldestQuery);

            $stats[$table] = [
                'retention_days' => $retentionDays,
                'deletion_method' => $this->config['deletion_methods'][$table] ?? 'delete',
                'records_pending_cleanup' => $count['count'],
                'oldest_record' => $oldest['oldest'],
                'cutoff_date' => $cutoffDate
            ];
        }

        return $stats;
    }

    /**
     * Preview cleanup without executing
     */
    public function previewCleanup()
    {
        $originalDryRun = $this->config['dry_run'];
        $this->config['dry_run'] = true;

        $this->logger->info('Starting audit retention cleanup PREVIEW (dry run)');

        $preview = [];
        foreach ($this->config['retention_policies'] as $table => $retentionDays) {
            try {
                $result = $this->cleanupTable($table, $retentionDays);
                $preview[$table] = $result;
            } catch (\Exception $e) {
                $preview[$table] = ['error' => $e->getMessage()];
            }
        }

        $this->config['dry_run'] = $originalDryRun;

        return $preview;
    }

    /**
     * Manually cleanup specific table
     */
    public function cleanupTableManual($table, $retentionDays = null)
    {
        if (!isset($this->config['retention_policies'][$table])) {
            throw new \InvalidArgumentException("No retention policy defined for table: {$table}");
        }

        $retentionDays = $retentionDays ?? $this->config['retention_policies'][$table];

        $this->logger->info("Manual cleanup requested for table: {$table}, retention: {$retentionDays} days");

        return $this->cleanupTable($table, $retentionDays);
    }

    /**
     * Update retention policy for a table
     */
    public function updateRetentionPolicy($table, $retentionDays, $deletionMethod = null)
    {
        if (!isset($this->config['retention_policies'][$table])) {
            throw new \InvalidArgumentException("Table not found in retention policies: {$table}");
        }

        $this->config['retention_policies'][$table] = $retentionDays;

        if ($deletionMethod) {
            $this->config['deletion_methods'][$table] = $deletionMethod;
        }

        // Log the policy change
        $this->auditLogger->log('retention_policy_update', 'admin', [
            'resource_type' => 'retention_policy',
            'resource_id' => $table,
            'action' => 'update',
            'old_values' => ['retention_days' => $this->config['retention_policies'][$table]],
            'new_values' => ['retention_days' => $retentionDays, 'deletion_method' => $deletionMethod],
            'severity' => 'warning',
            'requires_review' => true
        ]);

        $this->logger->info("Updated retention policy for {$table}: {$retentionDays} days, method: {$deletionMethod}");
    }

    /**
     * Configure retention settings
     */
    public function configure($settings)
    {
        $this->config = array_merge($this->config, $settings);
    }

    /**
     * Get current configuration
     */
    public function getConfiguration()
    {
        return $this->config;
    }
}
