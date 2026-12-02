<?php

use TPT\Core\Database;

/**
 * Regions, geofences and regional fare schemes (GeographicController). Boundaries are PostGIS
 * geometry: the controller writes them with ST_GeomFromGeoJSON (Core\SqlExpr::geometry).
 * Columns follow the controller's insert payloads. Re-running is safe.
 */
class CreateGeographicTables
{
    private function execute($sql, $params = [])
    {
        return Database::getInstance()->execute($sql, $params);
    }

    public function up()
    {
        $this->execute("
            CREATE TABLE IF NOT EXISTS regions (
                id UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
                name VARCHAR(255) NOT NULL,
                code VARCHAR(10) NOT NULL UNIQUE,
                type VARCHAR(20) NOT NULL,
                parent_region_id UUID REFERENCES regions(id) ON DELETE SET NULL,
                boundary geometry(Geometry, 4326),
                timezone VARCHAR(64),
                currency VARCHAR(3),
                languages JSONB,
                is_active BOOLEAN NOT NULL DEFAULT true,
                metadata JSONB,
                created_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP
            )
        ");
        $this->execute("CREATE INDEX IF NOT EXISTS idx_regions_boundary ON regions USING GIST (boundary)");

        $this->execute("
            CREATE TABLE IF NOT EXISTS geographic_access_rules (
                id UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
                region_id UUID NOT NULL REFERENCES regions(id) ON DELETE CASCADE,
                rule_type VARCHAR(32) NOT NULL,
                service_type VARCHAR(32),
                service_name VARCHAR(255) NOT NULL,
                conditions JSONB,
                is_active BOOLEAN NOT NULL DEFAULT true,
                priority INTEGER NOT NULL DEFAULT 50,
                created_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP
            )
        ");

        $this->execute("
            CREATE TABLE IF NOT EXISTS geofences (
                id UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
                name VARCHAR(255) NOT NULL,
                region_id UUID NOT NULL REFERENCES regions(id) ON DELETE CASCADE,
                boundary geometry(Geometry, 4326),
                geofence_type VARCHAR(32) NOT NULL,
                properties JSONB,
                is_active BOOLEAN NOT NULL DEFAULT true,
                created_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP
            )
        ");
        $this->execute("CREATE INDEX IF NOT EXISTS idx_geofences_boundary ON geofences USING GIST (boundary)");

        $this->execute("
            CREATE TABLE IF NOT EXISTS regional_fare_schemes (
                id UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
                region_id UUID NOT NULL REFERENCES regions(id) ON DELETE CASCADE,
                name VARCHAR(255) NOT NULL,
                description TEXT,
                base_fare NUMERIC(10,2) NOT NULL,
                per_km_rate NUMERIC(10,2) NOT NULL DEFAULT 0,
                per_minute_rate NUMERIC(10,2) NOT NULL DEFAULT 0,
                minimum_fare NUMERIC(10,2) NOT NULL DEFAULT 0,
                maximum_fare NUMERIC(10,2),
                currency VARCHAR(3) NOT NULL,
                is_active BOOLEAN NOT NULL DEFAULT true,
                valid_from DATE,
                valid_until DATE,
                created_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP
            )
        ");
    }

    public function down()
    {
        foreach (['regional_fare_schemes', 'geofences', 'geographic_access_rules', 'regions'] as $table) {
            $this->execute("DROP TABLE IF EXISTS {$table}");
        }
    }
}
