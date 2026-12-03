<?php

namespace TPT\Api\Controllers;

use TPT\Core\Request;
use TPT\Core\Response;
use TPT\Core\GtfsRealtimeFeed;

/**
 * GTFS-Realtime feeds. Public, like the other GET routes.
 *
 *   GET /api/gtfsrealtime/vehiclePositions/{providerCode}   protobuf FeedMessage (application/x-protobuf)
 */
class GtfsrealtimeController
{
    private $db;
    private $auth;

    public function __construct($db, $auth)
    {
        $this->db = $db;
        $this->auth = $auth;
    }

    public function vehiclePositions(Request $request, $providerCode)
    {
        $provider = $this->db->fetchOne('SELECT id FROM transport_providers WHERE code = ? AND is_active = true', [$providerCode]);
        if (!$provider) {
            return Response::notFound('Provider not found');
        }

        // Latest position per active vehicle, only if recent. Speed is stored in km/h.
        $rows = $this->db->fetchAll(
            "SELECT DISTINCT ON (v.id)
                    v.id, v.vehicle_number, r.route_code,
                    (vl.location->>'lat')::float AS latitude,
                    (vl.location->>'lng')::float AS longitude,
                    vl.speed AS speed_kmh, vl.heading, vl.recorded_at
             FROM vehicles v
             JOIN vehicle_locations vl ON vl.vehicle_id = v.id
             LEFT JOIN routes r ON r.id::text = v.route_id AND r.provider_id = v.provider_id
             WHERE v.provider_id = ? AND v.is_active = true
               AND vl.recorded_at >= NOW() - INTERVAL '" . (int) GtfsRealtimeFeed::MAX_AGE_SECONDS . " seconds'
               AND vl.location->>'lat' IS NOT NULL AND vl.location->>'lng' IS NOT NULL
             ORDER BY v.id, vl.recorded_at DESC",
            [$provider['id']]
        );

        $vehicles = [];
        foreach ($rows as $row) {
            $vehicles[] = [
                'id' => $row['id'],
                'vehicle_number' => $row['vehicle_number'],
                'route_code' => $row['route_code'],
                'latitude' => $row['latitude'],
                'longitude' => $row['longitude'],
                'speed_kmh' => $row['speed_kmh'] === null ? null : (float) $row['speed_kmh'],
                'heading' => $row['heading'] === null ? null : (float) $row['heading'],
                'recorded_at' => strtotime($row['recorded_at']),
            ];
        }

        header('Content-Type: ' . GtfsRealtimeFeed::CONTENT_TYPE);
        return GtfsRealtimeFeed::vehiclePositions($vehicles, time());
    }
}
