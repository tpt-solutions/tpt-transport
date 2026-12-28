<?php

use TPT\Core\Database;

/**
 * FileAttachmentManager writes stored_filename, file_hash and thumbnail_path, and reads
 * stored_filename when it deletes or looks up files. The original table only had filename,
 * so every attachment insert failed. This adds the missing columns and copies filename into
 * stored_filename for rows that already exist. Re-running is safe.
 */
class AddAttachmentColumnsToSupportTicketAttachments
{
    private function execute($sql, $params = [])
    {
        return Database::getInstance()->execute($sql, $params);
    }

    public function up()
    {
        $this->execute("ALTER TABLE support_ticket_attachments ADD COLUMN IF NOT EXISTS stored_filename VARCHAR(255)");
        $this->execute("ALTER TABLE support_ticket_attachments ADD COLUMN IF NOT EXISTS file_hash VARCHAR(64)");
        $this->execute("ALTER TABLE support_ticket_attachments ADD COLUMN IF NOT EXISTS thumbnail_path VARCHAR(500)");
        $this->execute("UPDATE support_ticket_attachments SET stored_filename = filename WHERE stored_filename IS NULL");
        // The app writes stored_filename now; the legacy filename column must not block inserts
        $this->execute("ALTER TABLE support_ticket_attachments ALTER COLUMN filename DROP NOT NULL");
        $this->execute("CREATE INDEX IF NOT EXISTS idx_support_ticket_attachments_stored_filename ON support_ticket_attachments (stored_filename)");
    }

    public function down()
    {
        $this->execute("DROP INDEX IF EXISTS idx_support_ticket_attachments_stored_filename");
        $this->execute("ALTER TABLE support_ticket_attachments DROP COLUMN IF EXISTS thumbnail_path");
        $this->execute("ALTER TABLE support_ticket_attachments DROP COLUMN IF EXISTS file_hash");
        $this->execute("ALTER TABLE support_ticket_attachments DROP COLUMN IF EXISTS stored_filename");
    }
}
