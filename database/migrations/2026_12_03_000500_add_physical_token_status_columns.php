<?php

use TPT\Core\Database;

/**
 * Columns TokenController writes to physical_tokens that no migration added: suspension (lost or stolen
 * reports), deactivation, reader scans, last authentication, and printed-QR data.
 * Not added: batch_id, which needs token_batches (an operator tool, still missing).
 * Re-running is safe.
 */
class AddPhysicalTokenStatusColumns
{
    private function execute($sql, $params = [])
    {
        return Database::getInstance()->execute($sql, $params);
    }

    public function up()
    {
        $columns = [
            'suspended_at' => 'TIMESTAMP WITH TIME ZONE',
            'suspension_reason' => 'VARCHAR(64)',
            'deactivated_at' => 'TIMESTAMP WITH TIME ZONE',
            'deactivation_reason' => 'VARCHAR(64)',
            'deactivation_notes' => 'TEXT',
            'last_accessed_at' => 'TIMESTAMP WITH TIME ZONE',
            'last_reader_id' => 'VARCHAR(128)',
            'last_authenticated_at' => 'TIMESTAMP WITH TIME ZONE',
            'qr_code_url' => 'TEXT',
            'qr_data' => 'TEXT',
        ];
        foreach ($columns as $name => $type) {
            $this->execute("ALTER TABLE physical_tokens ADD COLUMN IF NOT EXISTS {$name} {$type}");
        }
    }

    public function down()
    {
        foreach (['suspended_at', 'suspension_reason', 'deactivated_at', 'deactivation_reason', 'deactivation_notes',
                  'last_accessed_at', 'last_reader_id', 'last_authenticated_at', 'qr_code_url', 'qr_data'] as $name) {
            $this->execute("ALTER TABLE physical_tokens DROP COLUMN IF EXISTS {$name}");
        }
    }
}
