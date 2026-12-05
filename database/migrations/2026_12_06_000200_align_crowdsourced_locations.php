<?php

use TPT\Core\Database;

/**
 * crowdsourced_locations was created with GEOMETRY location and transport_type only, but the
 * submit and read code (CrowdsourcedDataController) uses transport_mode, heading, altitude,
 * device_info, is_anonymized and detected_transport. This adds those columns. location stays
 * GEOMETRY(POINT, 4326); the controller writes it via ST_GeomFromGeoJSON.
 * Re-running is safe (IF NOT EXISTS).
 */
class AlignCrowdsourcedLocations
{
    private function execute($sql, $params = [])
    {
        return Database::getInstance()->execute($sql, $params);
    }

    public function up()
    {
        $this->execute("ALTER TABLE crowdsourced_locations ADD COLUMN IF NOT EXISTS transport_mode VARCHAR(20) DEFAULT 'unknown'");
        $this->execute("ALTER TABLE crowdsourced_locations ADD COLUMN IF NOT EXISTS detected_transport VARCHAR(20)");
        $this->execute("ALTER TABLE crowdsourced_locations ADD COLUMN IF NOT EXISTS heading DECIMAL(6,2)");
        $this->execute("ALTER TABLE crowdsourced_locations ADD COLUMN IF NOT EXISTS altitude DECIMAL(8,2)");
        $this->execute("ALTER TABLE crowdsourced_locations ADD COLUMN IF NOT EXISTS device_info JSONB");
        $this->execute("ALTER TABLE crowdsourced_locations ADD COLUMN IF NOT EXISTS is_anonymized BOOLEAN NOT NULL DEFAULT TRUE");
    }

    public function down()
    {
        $this->execute("ALTER TABLE crowdsourced_locations DROP COLUMN IF EXISTS is_anonymized");
        $this->execute("ALTER TABLE crowdsourced_locations DROP COLUMN IF EXISTS device_info");
        $this->execute("ALTER TABLE crowdsourced_locations DROP COLUMN IF EXISTS altitude");
        $this->execute("ALTER TABLE crowdsourced_locations DROP COLUMN IF EXISTS heading");
        $this->execute("ALTER TABLE crowdsourced_locations DROP COLUMN IF EXISTS detected_transport");
        $this->execute("ALTER TABLE crowdsourced_locations DROP COLUMN IF EXISTS transport_mode");
    }
}
