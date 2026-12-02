<?php

use TPT\Core\Database;

/**
 * GDPRController and ComplianceManager read and write user_consents.withdrawn_at, which
 * 2025_09_18 did not create. Consent withdrawal and the consent summaries all failed on it.
 * Re-running is safe.
 */
class AddConsentWithdrawnAt
{
    private function execute($sql, $params = [])
    {
        return Database::getInstance()->execute($sql, $params);
    }

    public function up()
    {
        $this->execute("
            ALTER TABLE user_consents
                ADD COLUMN IF NOT EXISTS withdrawn_at TIMESTAMP WITH TIME ZONE
        ");
    }

    public function down()
    {
        $this->execute("ALTER TABLE user_consents DROP COLUMN IF EXISTS withdrawn_at");
    }
}
