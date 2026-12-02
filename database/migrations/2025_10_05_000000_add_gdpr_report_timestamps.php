<?php

use TPT\Core\Database;

/**
 * Timestamps the GDPR and privacy reports order and average by (GDPRController::getRequests,
 * getPrivacyDashboard; PrivacyController::getAnonymizationHistory). Separate from the table
 * migration because that one has already run in some databases. Re-running is safe.
 */
class AddGdprReportTimestamps
{
    private function execute($sql, $params = [])
    {
        return Database::getInstance()->execute($sql, $params);
    }

    public function up()
    {
        $this->execute("
            ALTER TABLE data_subject_requests
                ADD COLUMN IF NOT EXISTS requested_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP
        ");
        $this->execute("
            ALTER TABLE data_anonymization_logs
                ADD COLUMN IF NOT EXISTS anonymized_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP
        ");
    }

    public function down()
    {
        $this->execute("ALTER TABLE data_subject_requests DROP COLUMN IF EXISTS requested_at");
        $this->execute("ALTER TABLE data_anonymization_logs DROP COLUMN IF EXISTS anonymized_at");
    }
}
