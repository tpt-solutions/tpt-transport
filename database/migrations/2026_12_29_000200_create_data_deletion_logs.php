<?php
/**
 * Creates data_deletion_logs, the audit trail for GDPR deletions. GDPRController and
 * ComplianceManager insert into it, but no migration created it, so every deletion failed.
 *
 * user_id and performed_by have no foreign key on purpose: the record must outlive the user it
 * describes (retention is 7 years, see AuditRetention). Re-running is safe.
 */

use TPT\Core\Database;

class CreateDataDeletionLogs
{
    private function db()
    {
        return Database::getInstance();
    }

    public function up()
    {
        $this->db()->raw("
            CREATE TABLE IF NOT EXISTS data_deletion_logs (
                id UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
                user_id UUID,
                request_id VARCHAR(64),
                deletion_type VARCHAR(30) NOT NULL,
                data_categories JSONB,
                records_deleted INTEGER DEFAULT 0,
                tables_affected JSONB,
                anonymized_fields JSONB,
                deletion_reason TEXT,
                performed_by UUID,
                performed_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP,
                verification_token VARCHAR(64),
                created_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP
            )
        ");
        $this->db()->raw("CREATE INDEX IF NOT EXISTS idx_data_deletion_logs_user ON data_deletion_logs (user_id)");
        $this->db()->raw("CREATE INDEX IF NOT EXISTS idx_data_deletion_logs_performed_at ON data_deletion_logs (performed_at)");
    }

    public function down()
    {
        $this->db()->raw("DROP TABLE IF EXISTS data_deletion_logs");
    }
}
