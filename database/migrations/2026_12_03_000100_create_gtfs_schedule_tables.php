<?php

use TPT\Core\Database;

/**
 * PROPOSAL for review. Schedule tables that GTFS static import and export need, in GTFS terms:
 *   stops                  <- stops.txt
 *   service_calendars      <- calendar.txt
 *   service_calendar_dates <- calendar_dates.txt
 *   scheduled_trips        <- trips.txt (named apart from `trips`, which holds passenger trips)
 *   stop_times             <- stop_times.txt
 *
 * Decisions in this draft (see docs/GTFS_SCHEMA.md):
 *   - Times are INTERVAL, not TIME: GTFS allows times past 24:00 for trips that run overnight.
 *   - Stops are scoped to a city, and their codes are unique within it.
 *   - Service ids are scoped to a city, the same way.
 *   - scheduled_trips.route_id points at routes.id (UUID). GTFS route_id maps to routes.route_code.
 *   - Deleting a route or city removes its schedule. A stop still used by a schedule cannot be deleted.
 *
 * Re-running is safe.
 */
class CreateGtfsScheduleTables
{
    private function execute($sql, $params = [])
    {
        return Database::getInstance()->execute($sql, $params);
    }

    public function up()
    {
        $this->execute("
            CREATE TABLE IF NOT EXISTS stops (
                id UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
                city_id UUID NOT NULL REFERENCES cities(id) ON DELETE CASCADE,
                stop_code VARCHAR(64) NOT NULL,
                stop_name VARCHAR(255) NOT NULL,
                stop_description TEXT,
                location geometry(Point, 4326) NOT NULL,
                wheelchair_boarding SMALLINT NOT NULL DEFAULT 0 CHECK (wheelchair_boarding IN (0, 1, 2)),
                is_active BOOLEAN NOT NULL DEFAULT true,
                created_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP WITH TIME ZONE,
                UNIQUE (city_id, stop_code)
            )
        ");
        $this->execute("CREATE INDEX IF NOT EXISTS idx_stops_location ON stops USING GIST (location)");

        $this->execute("
            CREATE TABLE IF NOT EXISTS service_calendars (
                id UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
                city_id UUID NOT NULL REFERENCES cities(id) ON DELETE CASCADE,
                service_code VARCHAR(64) NOT NULL,
                monday BOOLEAN NOT NULL DEFAULT false,
                tuesday BOOLEAN NOT NULL DEFAULT false,
                wednesday BOOLEAN NOT NULL DEFAULT false,
                thursday BOOLEAN NOT NULL DEFAULT false,
                friday BOOLEAN NOT NULL DEFAULT false,
                saturday BOOLEAN NOT NULL DEFAULT false,
                sunday BOOLEAN NOT NULL DEFAULT false,
                start_date DATE NOT NULL,
                end_date DATE NOT NULL,
                created_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP,
                UNIQUE (city_id, service_code),
                CHECK (end_date >= start_date)
            )
        ");

        $this->execute("
            CREATE TABLE IF NOT EXISTS service_calendar_dates (
                id UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
                service_id UUID NOT NULL REFERENCES service_calendars(id) ON DELETE CASCADE,
                service_date DATE NOT NULL,
                exception_type SMALLINT NOT NULL CHECK (exception_type IN (1, 2)),
                UNIQUE (service_id, service_date)
            )
        ");

        $this->execute("
            CREATE TABLE IF NOT EXISTS scheduled_trips (
                id UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
                route_id UUID NOT NULL REFERENCES routes(id) ON DELETE CASCADE,
                service_id UUID NOT NULL REFERENCES service_calendars(id) ON DELETE RESTRICT,
                trip_code VARCHAR(64) NOT NULL,
                headsign VARCHAR(255),
                direction_id SMALLINT CHECK (direction_id IN (0, 1)),
                block_code VARCHAR(64),
                wheelchair_accessible SMALLINT NOT NULL DEFAULT 0 CHECK (wheelchair_accessible IN (0, 1, 2)),
                created_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP,
                UNIQUE (route_id, trip_code)
            )
        ");

        $this->execute("
            CREATE TABLE IF NOT EXISTS stop_times (
                id UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
                scheduled_trip_id UUID NOT NULL REFERENCES scheduled_trips(id) ON DELETE CASCADE,
                stop_id UUID NOT NULL REFERENCES stops(id) ON DELETE RESTRICT,
                stop_sequence INTEGER NOT NULL CHECK (stop_sequence >= 0),
                arrival_time INTERVAL,
                departure_time INTERVAL,
                pickup_type SMALLINT NOT NULL DEFAULT 0 CHECK (pickup_type BETWEEN 0 AND 3),
                drop_off_type SMALLINT NOT NULL DEFAULT 0 CHECK (drop_off_type BETWEEN 0 AND 3),
                UNIQUE (scheduled_trip_id, stop_sequence)
            )
        ");
        $this->execute("CREATE INDEX IF NOT EXISTS idx_stop_times_stop ON stop_times (stop_id)");
    }

    public function down()
    {
        foreach (['stop_times', 'scheduled_trips', 'service_calendar_dates', 'service_calendars', 'stops'] as $table) {
            $this->execute("DROP TABLE IF EXISTS {$table}");
        }
    }
}
