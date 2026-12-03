<?php

use TPT\Core\Database;

/**
 * GTFS routes.txt needs route_type and route_color. Defaults: 3 (bus), no colour.
 * Re-running is safe.
 */
class AddGtfsRouteColumns
{
    private function execute($sql, $params = [])
    {
        return Database::getInstance()->execute($sql, $params);
    }

    public function up()
    {
        $this->execute("ALTER TABLE routes ADD COLUMN IF NOT EXISTS route_type SMALLINT NOT NULL DEFAULT 3");
        $this->execute("ALTER TABLE routes ADD COLUMN IF NOT EXISTS route_color VARCHAR(6)");
        $this->execute("
            DO \$\$ BEGIN
                ALTER TABLE routes ADD CONSTRAINT routes_route_type_check CHECK (route_type BETWEEN 0 AND 7);
            EXCEPTION WHEN duplicate_object THEN NULL;
            END \$\$
        ");
    }

    public function down()
    {
        $this->execute("ALTER TABLE routes DROP CONSTRAINT IF EXISTS routes_route_type_check");
        $this->execute("ALTER TABLE routes DROP COLUMN IF EXISTS route_color");
        $this->execute("ALTER TABLE routes DROP COLUMN IF EXISTS route_type");
    }
}
