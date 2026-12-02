<?php

use TPT\Core\Database;

/**
 * Two columns the support code reads that no migration creates:
 *
 * - users.name: support queries join users as u.name (about 20 places in SupportController,
 *   SupportAdminController and the support Core classes). The table has first_name and
 *   last_name only. A generated column keeps those queries as written and cannot drift from
 *   the name parts.
 * - support_tickets.first_response_at: used by the SLA and agent-performance analytics.
 *
 * Re-running is safe.
 */
class SupportNameAndResponseColumns
{
    private function execute($sql, $params = [])
    {
        return Database::getInstance()->execute($sql, $params);
    }

    public function up()
    {
        $this->execute("
            ALTER TABLE users
                ADD COLUMN IF NOT EXISTS name VARCHAR(255)
                GENERATED ALWAYS AS (NULLIF(TRIM(COALESCE(first_name, '') || ' ' || COALESCE(last_name, '')), '')) STORED
        ");

        $this->execute("
            ALTER TABLE support_tickets
                ADD COLUMN IF NOT EXISTS first_response_at TIMESTAMP WITH TIME ZONE
        ");
    }

    public function down()
    {
        $this->execute("ALTER TABLE users DROP COLUMN IF EXISTS name");
        $this->execute("ALTER TABLE support_tickets DROP COLUMN IF EXISTS first_response_at");
    }
}
