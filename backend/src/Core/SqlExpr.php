<?php

namespace TPT\Core;

/**
 * A SQL expression used as one value in Database::insert()/update(), such as a PostGIS
 * constructor: SqlExpr::geometry($geojson) binds the GeoJSON text through ST_GeomFromGeoJSON.
 * Plain values are still bound as parameters.
 */
class SqlExpr
{
    public string $sql;
    public array $params;

    public function __construct(string $sql, array $params = [])
    {
        $this->sql = $sql;
        $this->params = $params;
    }

    /** Geometry from GeoJSON text (array input is encoded). Null stays null. */
    public static function geometry($geojson, int $srid = 4326): ?self
    {
        if ($geojson === null || $geojson === '') {
            return null;
        }
        $text = is_string($geojson) ? $geojson : json_encode($geojson);
        return new self("ST_SetSRID(ST_GeomFromGeoJSON(?), {$srid})", [$text]);
    }
}
