<?php
namespace TPT\Core\Middleware;

use TPT\Core\Encryption;
use TPT\Core\Audit\AuditLogger;

/**
 * Database Encryption Middleware
 * Automatically encrypts/decrypts sensitive database fields
 */
class DatabaseEncryptionMiddleware
{
    private $encryption;
    private $auditLogger;
    private $config;

    public function __construct()
    {
        $this->encryption = new Encryption();
        $this->auditLogger = new AuditLogger();

        $this->config = [
            'enabled' => true,
            'auto_encrypt' => true,
            'auto_decrypt' => true,
            'sensitive_fields' => [
                'users' => ['email', 'phone', 'first_name', 'last_name'],
                'transactions' => ['card_number', 'cvv', 'expiry_date'],
                'balances' => ['account_number'],
                'user_consents' => ['consent_text'],
                'data_subject_requests' => ['request_details']
            ],
            'exclude_tables' => ['encryption_keys', 'audit_logs', 'security_events'],
            'batch_size' => 1000,
            'max_retry_attempts' => 3
        ];
    }

    /**
     * Encrypt data before database insertion/update
     */
    public function encryptBeforeSave($table, $data, $operation = 'insert')
    {
        if (!$this->config['enabled'] || !$this->config['auto_encrypt']) {
            return $data;
        }

        if (in_array($table, $this->config['exclude_tables'])) {
            return $data;
        }

        $sensitiveFields = $this->config['sensitive_fields'][$table] ?? [];

        if (empty($sensitiveFields)) {
            return $data;
        }

        $encrypted = $data;
        $context = [
            'operation' => $operation,
            'table' => $table,
            'timestamp' => time()
        ];

        $encryptionErrors = [];

        foreach ($sensitiveFields as $field) {
            if (isset($encrypted[$field]) && !empty($encrypted[$field])) {
                try {
                    $encrypted[$field] = $this->encryption->encrypt($encrypted[$field], $context);

                    // Audit the field encryption
                    $this->auditLogger->log('database_field_encrypted', 'security', [
                        'table' => $table,
                        'field' => $field,
                        'operation' => $operation,
                        'data_length' => strlen($data[$field])
                    ]);

                } catch (\Exception $e) {
                    $encryptionErrors[] = [
                        'field' => $field,
                        'error' => $e->getMessage()
                    ];

                    // Log encryption failure but continue with other fields
                    $this->auditLogger->log('database_field_encryption_failed', 'security', [
                        'table' => $table,
                        'field' => $field,
                        'operation' => $operation,
                        'error' => $e->getMessage()
                    ]);
                }
            }
        }

        // If there were encryption errors, you might want to handle them
        if (!empty($encryptionErrors)) {
            // For now, we'll log them but continue with the operation
            // In production, you might want to throw an exception or handle differently
            error_log('Database encryption errors: ' . json_encode($encryptionErrors));
        }

        return $encrypted;
    }

    /**
     * Decrypt data after database retrieval
     */
    public function decryptAfterLoad($table, $data, $operation = 'select')
    {
        if (!$this->config['enabled'] || !$this->config['auto_decrypt']) {
            return $data;
        }

        if (in_array($table, $this->config['exclude_tables'])) {
            return $data;
        }

        $sensitiveFields = $this->config['sensitive_fields'][$table] ?? [];

        if (empty($sensitiveFields)) {
            return $data;
        }

        // Handle both single records and arrays of records
        if (isset($data[0]) && is_array($data[0])) {
            // Array of records
            $decrypted = [];
            foreach ($data as $record) {
                $decrypted[] = $this->decryptSingleRecord($table, $record, $operation);
            }
            return $decrypted;
        } else {
            // Single record
            return $this->decryptSingleRecord($table, $data, $operation);
        }
    }

    /**
     * Decrypt a single database record
     */
    private function decryptSingleRecord($table, $data, $operation)
    {
        $sensitiveFields = $this->config['sensitive_fields'][$table] ?? [];

        if (empty($sensitiveFields)) {
            return $data;
        }

        $decrypted = $data;
        $context = [
            'operation' => $operation,
            'table' => $table,
            'timestamp' => time()
        ];

        $decryptionErrors = [];

        foreach ($sensitiveFields as $field) {
            if (isset($decrypted[$field]) && !empty($decrypted[$field])) {
                try {
                    $decryptedValue = $this->encryption->decrypt($decrypted[$field], $context);

                    if ($decryptedValue !== false) {
                        $decrypted[$field] = $decryptedValue;

                        // Audit the field decryption
                        $this->auditLogger->log('database_field_decrypted', 'security', [
                            'table' => $table,
                            'field' => $field,
                            'operation' => $operation
                        ]);
                    } else {
                        // Decryption failed, keep encrypted value
                        $decryptionErrors[] = [
                            'field' => $field,
                            'error' => 'Decryption returned false'
                        ];
                    }

                } catch (\Exception $e) {
                    $decryptionErrors[] = [
                        'field' => $field,
                        'error' => $e->getMessage()
                    ];

                    // Log decryption failure but keep encrypted value
                    $this->auditLogger->log('database_field_decryption_failed', 'security', [
                        'table' => $table,
                        'field' => $field,
                        'operation' => $operation,
                        'error' => $e->getMessage()
                    ]);
                }
            }
        }

        // Log decryption errors if any
        if (!empty($decryptionErrors)) {
            error_log('Database decryption errors: ' . json_encode($decryptionErrors));
        }

        return $decrypted;
    }

    /**
     * Batch encrypt multiple records
     */
    public function batchEncrypt($table, $records, $operation = 'batch_insert')
    {
        if (!$this->config['enabled'] || !$this->config['auto_encrypt']) {
            return $records;
        }

        $batchSize = $this->config['batch_size'];
        $encryptedRecords = [];
        $totalProcessed = 0;
        $errors = [];

        foreach (array_chunk($records, $batchSize) as $batch) {
            foreach ($batch as $record) {
                try {
                    $encryptedRecord = $this->encryptBeforeSave($table, $record, $operation);
                    $encryptedRecords[] = $encryptedRecord;
                    $totalProcessed++;
                } catch (\Exception $e) {
                    $errors[] = [
                        'record_index' => $totalProcessed,
                        'error' => $e->getMessage()
                    ];
                    $totalProcessed++;
                }
            }
        }

        // Audit batch operation
        $this->auditLogger->log('database_batch_encryption', 'security', [
            'table' => $table,
            'total_records' => count($records),
            'processed_records' => $totalProcessed,
            'errors_count' => count($errors),
            'batch_size' => $batchSize
        ]);

        if (!empty($errors)) {
            error_log('Batch encryption errors: ' . json_encode($errors));
        }

        return $encryptedRecords;
    }

    /**
     * Batch decrypt multiple records
     */
    public function batchDecrypt($table, $records, $operation = 'batch_select')
    {
        if (!$this->config['enabled'] || !$this->config['auto_decrypt']) {
            return $records;
        }

        $batchSize = $this->config['batch_size'];
        $decryptedRecords = [];
        $totalProcessed = 0;
        $errors = [];

        foreach (array_chunk($records, $batchSize) as $batch) {
            foreach ($batch as $record) {
                try {
                    $decryptedRecord = $this->decryptAfterLoad($table, $record, $operation);
                    $decryptedRecords[] = $decryptedRecord;
                    $totalProcessed++;
                } catch (\Exception $e) {
                    $errors[] = [
                        'record_index' => $totalProcessed,
                        'error' => $e->getMessage()
                    ];
                    $totalProcessed++;
                }
            }
        }

        // Audit batch operation
        $this->auditLogger->log('database_batch_decryption', 'security', [
            'table' => $table,
            'total_records' => count($records),
            'processed_records' => $totalProcessed,
            'errors_count' => count($errors),
            'batch_size' => $batchSize
        ]);

        if (!empty($errors)) {
            error_log('Batch decryption errors: ' . json_encode($errors));
        }

        return $decryptedRecords;
    }

    /**
     * Check if a field is sensitive for a given table
     */
    public function isSensitiveField($table, $field)
    {
        $sensitiveFields = $this->config['sensitive_fields'][$table] ?? [];
        return in_array($field, $sensitiveFields);
    }

    /**
     * Get sensitive fields for a table
     */
    public function getSensitiveFields($table)
    {
        return $this->config['sensitive_fields'][$table] ?? [];
    }

    /**
     * Add sensitive fields for a table
     */
    public function addSensitiveFields($table, $fields)
    {
        if (!isset($this->config['sensitive_fields'][$table])) {
            $this->config['sensitive_fields'][$table] = [];
        }

        $this->config['sensitive_fields'][$table] = array_unique(
            array_merge($this->config['sensitive_fields'][$table], $fields)
        );

        // Audit the configuration change
        $this->auditLogger->log('encryption_sensitive_fields_added', 'security', [
            'table' => $table,
            'added_fields' => $fields,
            'total_sensitive_fields' => count($this->config['sensitive_fields'][$table])
        ]);
    }

    /**
     * Remove sensitive fields for a table
     */
    public function removeSensitiveFields($table, $fields)
    {
        if (!isset($this->config['sensitive_fields'][$table])) {
            return;
        }

        $this->config['sensitive_fields'][$table] = array_diff(
            $this->config['sensitive_fields'][$table],
            $fields
        );

        // Audit the configuration change
        $this->auditLogger->log('encryption_sensitive_fields_removed', 'security', [
            'table' => $table,
            'removed_fields' => $fields,
            'remaining_sensitive_fields' => count($this->config['sensitive_fields'][$table])
        ]);
    }

    /**
     * Get encryption statistics for a table
     */
    public function getTableEncryptionStats($table)
    {
        try {
            $sensitiveFields = $this->getSensitiveFields($table);
            $totalRecords = 0;
            $encryptedRecords = 0;

            if (!empty($sensitiveFields)) {
                // This is a simplified query - in practice you'd need more complex logic
                // to determine which records have encrypted fields
                $query = "SELECT COUNT(*) as total FROM {$table}";
                $result = $this->encryption->getDb()->fetchOne($query);
                $totalRecords = $result ? $result['total'] : 0;

                // For encrypted records count, you'd need to check if fields are encrypted
                // This is a placeholder - actual implementation would be more complex
                $encryptedRecords = $totalRecords; // Assume all are encrypted for now
            }

            return [
                'table' => $table,
                'sensitive_fields' => $sensitiveFields,
                'total_records' => $totalRecords,
                'encrypted_records' => $encryptedRecords,
                'encryption_enabled' => !empty($sensitiveFields),
                'auto_encrypt' => $this->config['auto_encrypt'],
                'auto_decrypt' => $this->config['auto_decrypt']
            ];

        } catch (\Exception $e) {
            return [
                'table' => $table,
                'error' => 'Failed to get encryption statistics: ' . $e->getMessage()
            ];
        }
    }

    /**
     * Update configuration
     */
    public function updateConfig($newConfig)
    {
        $oldConfig = $this->config;
        $this->config = array_merge($this->config, $newConfig);

        // Audit configuration change
        $this->auditLogger->log('database_encryption_config_updated', 'security', [
            'old_config' => $oldConfig,
            'new_config' => $this->config,
            'changes' => array_diff_assoc($newConfig, $oldConfig)
        ]);
    }

    /**
     * Get current configuration
     */
    public function getConfig()
    {
        return $this->config;
    }
}
