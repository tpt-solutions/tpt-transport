<?php
/**
 * Repairs a performance index that 2026_12_06_000000 could not create.
 *
 * That migration referenced support_tickets.assigned_to, which does not exist (the column is
 * assigned_agent_id). Its error was swallowed, so databases that ran it have no index. The
 * original file is corrected for fresh installs; this migration adds the index where it is
 * missing. Re-running is safe (IF NOT EXISTS).
 */

use TPT\Core\Database;

class RepairSupportTicketAssignedIndex
{
    private function db()
    {
        return Database::getInstance();
    }

    public function up()
    {
        $this->db()->raw(
            "CREATE INDEX CONCURRENTLY IF NOT EXISTS idx_support_tickets_assigned_priority
             ON support_tickets(assigned_agent_id, priority)
             WHERE assigned_agent_id IS NOT NULL"
        );
    }

    public function down()
    {
        $this->db()->raw("DROP INDEX CONCURRENTLY IF EXISTS idx_support_tickets_assigned_priority");
    }
}
