<?php
/**
 * support_ticket_attachments.uploaded_by referenced users(id) with no ON DELETE action, so a user
 * who had uploaded any attachment (including on someone else's ticket) could not be deleted.
 *
 * The attachment is kept when its uploader is deleted: uploaded_by becomes NULL. Deleting the
 * ticket still removes its attachments (ticket_id is ON DELETE CASCADE). Re-running is safe.
 */

use TPT\Core\Database;

class SetNullOnAttachmentUploaderDelete
{
    private function db()
    {
        return Database::getInstance();
    }

    public function up()
    {
        $this->db()->raw("ALTER TABLE support_ticket_attachments DROP CONSTRAINT IF EXISTS support_ticket_attachments_uploaded_by_fkey");
        $this->db()->raw(
            "ALTER TABLE support_ticket_attachments
             ADD CONSTRAINT support_ticket_attachments_uploaded_by_fkey
             FOREIGN KEY (uploaded_by) REFERENCES users(id) ON DELETE SET NULL"
        );
        $this->db()->raw("ALTER TABLE support_ticket_attachments ALTER COLUMN uploaded_by DROP NOT NULL");
    }

    /**
     * Fails if any attachment has lost its uploader (uploaded_by IS NULL) since up() ran.
     */
    public function down()
    {
        $this->db()->raw("ALTER TABLE support_ticket_attachments DROP CONSTRAINT IF EXISTS support_ticket_attachments_uploaded_by_fkey");
        $this->db()->raw(
            "ALTER TABLE support_ticket_attachments
             ADD CONSTRAINT support_ticket_attachments_uploaded_by_fkey
             FOREIGN KEY (uploaded_by) REFERENCES users(id)"
        );
        $this->db()->raw("ALTER TABLE support_ticket_attachments ALTER COLUMN uploaded_by SET NOT NULL");
    }
}
