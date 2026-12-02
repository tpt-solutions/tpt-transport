<?php

namespace TPT\Core;

/**
 * Points for geometry columns (trips.start_location, trip_locations.location, ...).
 *
 * Those columns are PostGIS geometry. Writing JSON text into them fails with
 * "parse error - invalid geometry", so every write converts the input to EWKT here.
 * Reads use ST_AsGeoJSON (see Models\Trip::selectWithGeoJson).
 */
class Geo
{
    /**
     * EWKT point (SRID 4326, lng lat order) from ['lat' => .., 'lng' => ..] or
     * ['latitude' => .., 'longitude' => ..]. Returns null when the value is not a valid point.
     */
    public static function point($value): ?string
    {
        if (!is_array($value)) {
            return null;
        }
        $lat = $value['lat'] ?? $value['latitude'] ?? null;
        $lng = $value['lng'] ?? $value['longitude'] ?? null;

        if (!is_numeric($lat) || !is_numeric($lng)) {
            return null;
        }
        $lat = (float) $lat;
        $lng = (float) $lng;
        if (abs($lat) > 90 || abs($lng) > 180) {
            return null;
        }

        return sprintf('SRID=4326;POINT(%F %F)', $lng, $lat);
    }
}
