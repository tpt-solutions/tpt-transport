<?php

use TPT\Core\Database;

/**
 * Vehicles and their location pings, used by ProviderController (registerVehicle,
 * updateVehicleLocation, getVehicleLocations) and CrowdsourcedDataController.
 * Also adds transport_providers.contact_user_id, which ProviderController uses to find the
 * provider account for the signed-in user (no migration created it).
 *
 * route_id is stored as text without a foreign key: the controller validates it as numeric,
 * but routes.id is a UUID, so the two do not match yet. Re-running is safe.
 */
class CreateVehicleTables
{
    private function execute($sql, $params = [])
    {
        return Database::getInstance()->execute($sql, $params);
    }

    public function up()
    {
        $this->execute("
            ALTER TABLE transport_providers
                ADD COLUMN IF NOT EXISTS contact_user_id UUID REFERENCES users(id) ON DELETE SET NULL
        ");

        $this->execute("
            CREATE TABLE IF NOT EXISTS vehicles (
                id UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
                provider_id UUID NOT NULL REFERENCES transport_providers(id) ON DELETE CASCADE,
                vehicle_number VARCHAR(50) NOT NULL,
                license_plate VARCHAR(20) NOT NULL,
                vehicle_type VARCHAR(20) NOT NULL,
                capacity INTEGER NOT NULL CHECK (capacity > 0),
                route_id VARCHAR(64),
                is_active BOOLEAN NOT NULL DEFAULT true,
                status VARCHAR(32) NOT NULL DEFAULT 'inactive',
                created_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP
            )
        ");
        $this->execute("CREATE INDEX IF NOT EXISTS idx_vehicles_provider ON vehicles (provider_id)");

        $this->execute("
            CREATE TABLE IF NOT EXISTS vehicle_locations (
                id UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
                vehicle_id UUID NOT NULL REFERENCES vehicles(id) ON DELETE CASCADE,
                location JSONB NOT NULL,
                speed NUMERIC(6,2),
                heading NUMERIC(6,2),
                status VARCHAR(32),
                recorded_at TIMESTAMP WITH TIME ZONE NOT NULL DEFAULT CURRENT_TIMESTAMP
            )
        ");
        $this->execute("
            CREATE INDEX IF NOT EXISTS idx_vehicle_locations_vehicle_time
            ON vehicle_locations (vehicle_id, recorded_at DESC)
        ");
    }

    public function down()
    {
        $this->execute("DROP TABLE IF EXISTS vehicle_locations");
        $this->execute("DROP TABLE IF EXISTS vehicles");
        $this->execute("ALTER TABLE transport_providers DROP COLUMN IF EXISTS contact_user_id");
    }
}
