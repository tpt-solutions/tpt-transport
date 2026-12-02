<?php

namespace Models;

use TPT\Core\Model;

/**
 * Maps the traffic_aware_routes table (database/migrations/2025_09_14_000000_create_traffic_integration_schema.php).
 * $fillable lists the columns request input may write; id and timestamps are excluded.
 */
class TrafficAwareRoute extends Model
{
    protected $fillable = [
        'original_route_id',
        'alternative_path',
        'traffic_delay_minutes',
        'distance_km',
        'estimated_duration_minutes',
        'congestion_factor',
        'is_recommended',
        'valid_from',
        'valid_until',
    ];

    protected $table = 'traffic_aware_routes';

    /**
     * Assumptions behind the direct estimate. No live speeds exist yet, so these are fixed and
     * reported in every response; change them only with a measured basis.
     */
    const ROAD_DISTANCE_FACTOR = 1.3;   // straight-line distance to a road distance
    const ASSUMED_AVERAGE_KMH = 30;     // typical urban average, ignoring current congestion

    /**
     * Direct route estimate between two points. Not traffic-aware and not persisted: the result
     * says so in its own fields (traffic_aware, is_estimate) so no client can mistake it for data.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function findOptimalRoutes($cityId, $originLat, $originLng, $destinationLat, $destinationLng): array
    {
        $straightKm = self::haversineKm(
            (float) $originLat, (float) $originLng,
            (float) $destinationLat, (float) $destinationLng
        );
        $distanceKm = $straightKm * self::ROAD_DISTANCE_FACTOR;
        $minutes = $distanceKm / self::ASSUMED_AVERAGE_KMH * 60;

        return [[
            'route_type' => 'direct_estimate',
            'city_id' => $cityId,
            'distance_km' => round($distanceKm, 2),
            'estimated_duration_minutes' => round($minutes, 1),
            'traffic_aware' => false,
            'is_estimate' => true,
            'assumptions' => [
                'road_distance_factor' => self::ROAD_DISTANCE_FACTOR,
                'average_speed_kmh' => self::ASSUMED_AVERAGE_KMH,
            ],
            'origin' => ['lat' => (float) $originLat, 'lng' => (float) $originLng],
            'destination' => ['lat' => (float) $destinationLat, 'lng' => (float) $destinationLng],
        ]];
    }

    /** Great-circle distance in kilometres */
    public static function haversineKm($lat1, $lng1, $lat2, $lng2): float
    {
        $earthKm = 6371.0;
        $dLat = deg2rad($lat2 - $lat1);
        $dLng = deg2rad($lng2 - $lng1);
        $a = sin($dLat / 2) ** 2 + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin($dLng / 2) ** 2;
        return 2 * $earthKm * asin(min(1.0, sqrt($a)));
    }
}
