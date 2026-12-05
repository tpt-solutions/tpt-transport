<?php

use TPT\Core\Database;

/**
 * device_sharing_analysis: one row per device-sharing check (DeviceFingerprinting::analyzeDeviceForSharing).
 * Written by POST /api/devicefingerprinting/analyzeDevice; read by getStatistics and getUserDevices.
 * Re-running is safe (IF NOT EXISTS).
 */
class CreateDeviceSharingAnalysis
{
    private function execute($sql, $params = [])
    {
        return Database::getInstance()->execute($sql, $params);
    }

    public function up()
    {
        $this->execute("
            CREATE TABLE IF NOT EXISTS device_sharing_analysis (
                id UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
                user_id UUID NOT NULL REFERENCES users(id) ON DELETE CASCADE,
                device_fingerprint VARCHAR(255) NOT NULL,
                risk_score DECIMAL(6,3) NOT NULL DEFAULT 0,
                risk_level VARCHAR(20) NOT NULL DEFAULT 'low',
                sharing_indicators JSONB,
                recommendations JSONB,
                is_shared_account BOOLEAN NOT NULL DEFAULT FALSE,
                confidence DECIMAL(5,4) NOT NULL DEFAULT 0,
                analysis_time_ms INTEGER NOT NULL DEFAULT 0,
                analysis_metadata JSONB,
                created_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP
            )
        ");
        $this->execute("CREATE INDEX IF NOT EXISTS idx_device_sharing_fingerprint ON device_sharing_analysis (device_fingerprint)");
        $this->execute("CREATE INDEX IF NOT EXISTS idx_device_sharing_created ON device_sharing_analysis (created_at)");
    }

    public function down()
    {
        $this->execute("DROP TABLE IF EXISTS device_sharing_analysis");
    }
}
