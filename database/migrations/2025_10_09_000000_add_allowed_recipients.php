<?php

use TPT\Core\Database;

/**
 * location_privacy_settings.allowed_recipients: PrivacyController::updatePrivacySettings writes
 * it, and no earlier migration created it. Re-running is safe.
 */
class AddAllowedRecipients
{
    private function execute($sql, $params = [])
    {
        return Database::getInstance()->execute($sql, $params);
    }

    public function up()
    {
        $this->execute("ALTER TABLE location_privacy_settings ADD COLUMN IF NOT EXISTS allowed_recipients JSONB");
    }

    public function down()
    {
        $this->execute("ALTER TABLE location_privacy_settings DROP COLUMN IF EXISTS allowed_recipients");
    }
}
