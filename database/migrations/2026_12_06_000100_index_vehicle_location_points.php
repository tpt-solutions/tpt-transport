<?php

use TPT\Core\Database;

/**
 * vehicle_locations.location is JSONB ({lat, lng}), so a GiST index on the column itself cannot exist.
 * This indexes the point the proximity query builds from it (CrowdsourcedDataController::getLiveTransportPositions),
 * as a geography expression. Re-running is safe.
 */
class IndexVehicleLocationPoints
{
    private function execute($sql, $params = [])
    {
        return Database::getInstance()->execute($sql, $params);
    }

    public function up()
    {
        $this->execute("
            CREATE INDEX IF NOT EXISTS idx_vehicle_locations_point_gist
            ON vehicle_locations USING GIST (
                (ST_SetSRID(ST_MakePoint((location->>'lng')::float, (location->>'lat')::float), 4326)::geography)
            )
        ");
    }

    public function down()
    {
        $this->execute("DROP INDEX IF EXISTS idx_vehicle_locations_point_gist");
    }
}
