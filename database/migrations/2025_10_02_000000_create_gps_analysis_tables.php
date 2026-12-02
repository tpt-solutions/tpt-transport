<?php

use TPT\Core\Database;

/**
 * Tables behind location pings and GPS spoofing checks (TripController::updateLocation and
 * Core/GPSSpoofingDetector). Without them the detector fails closed and every location ping is
 * rejected, so no trip can record a route.
 *
 * Column types follow the code: JSON written as text is TEXT; millisecond timestamps (location
 * history and analysis) and second timestamps (suspicious activity) are BIGINT. Re-running is safe.
 */
class CreateGpsAnalysisTables
{
    private function execute($sql, $params = [])
    {
        return Database::getInstance()->execute($sql, $params);
    }

    public function up()
    {
        $this->execute("
            CREATE TABLE IF NOT EXISTS location_history (
                id UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
                user_id UUID NOT NULL REFERENCES users(id) ON DELETE CASCADE,
                latitude DOUBLE PRECISION NOT NULL,
                longitude DOUBLE PRECISION NOT NULL,
                accuracy DOUBLE PRECISION,
                timestamp BIGINT NOT NULL,
                device_info TEXT,
                created_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP
            )
        ");
        $this->execute("CREATE INDEX IF NOT EXISTS idx_location_history_user_time ON location_history (user_id, timestamp DESC)");

        $this->execute("
            CREATE TABLE IF NOT EXISTS location_analysis (
                id UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
                user_id UUID NOT NULL REFERENCES users(id) ON DELETE CASCADE,
                latitude DOUBLE PRECISION NOT NULL,
                longitude DOUBLE PRECISION NOT NULL,
                accuracy DOUBLE PRECISION,
                timestamp BIGINT NOT NULL,
                risk_level VARCHAR(20),
                flags TEXT,
                confidence NUMERIC(5,2),
                is_valid BOOLEAN NOT NULL DEFAULT true,
                recommendations TEXT,
                created_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP
            )
        ");
        $this->execute("CREATE INDEX IF NOT EXISTS idx_location_analysis_user_time ON location_analysis (user_id, timestamp DESC)");

        $this->execute("
            CREATE TABLE IF NOT EXISTS suspicious_activity (
                id UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
                user_id UUID NOT NULL REFERENCES users(id) ON DELETE CASCADE,
                activity_type VARCHAR(50) NOT NULL,
                details TEXT,
                severity VARCHAR(20),
                detected_at BIGINT NOT NULL,
                created_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP
            )
        ");
        $this->execute("CREATE INDEX IF NOT EXISTS idx_suspicious_activity_detected ON suspicious_activity (detected_at DESC)");

        $this->execute("
            CREATE TABLE IF NOT EXISTS device_fingerprints (
                id UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
                user_id UUID NOT NULL REFERENCES users(id) ON DELETE CASCADE,
                fingerprint VARCHAR(128) NOT NULL,
                last_updated TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP,
                UNIQUE (user_id, fingerprint)
            )
        ");
    }

    public function down()
    {
        $this->execute("DROP TABLE IF EXISTS device_fingerprints");
        $this->execute("DROP TABLE IF EXISTS suspicious_activity");
        $this->execute("DROP TABLE IF EXISTS location_analysis");
        $this->execute("DROP TABLE IF EXISTS location_history");
    }
}
