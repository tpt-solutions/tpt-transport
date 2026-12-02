<?php

use TPT\Core\Database;

/**
 * Outcome columns of a data subject request (GDPRController::getRequests and the privacy
 * dashboard report them), and the retention period the processing-records report selects. Re-running is safe.
 */
class AddGdprRequestOutcomeColumns
{
    private function execute($sql, $params = [])
    {
        return Database::getInstance()->execute($sql, $params);
    }

    public function up()
    {
        $this->execute("
            ALTER TABLE data_subject_requests
                ADD COLUMN IF NOT EXISTS processed_at TIMESTAMP WITH TIME ZONE,
                ADD COLUMN IF NOT EXISTS rejection_reason TEXT
        ");
        $this->execute("
            ALTER TABLE data_processing_records
                ADD COLUMN IF NOT EXISTS retention_period_days INTEGER
        ");
    }

    public function down()
    {
        $this->execute("ALTER TABLE data_subject_requests DROP COLUMN IF EXISTS processed_at, DROP COLUMN IF EXISTS rejection_reason");
    }
}
