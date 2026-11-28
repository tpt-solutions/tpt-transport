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
}
