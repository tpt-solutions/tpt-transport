<?php

namespace Models;

use TPT\Core\Model;

/**
 * Maps the traffic_flow_data table (database/migrations/2025_09_14_000000_create_traffic_integration_schema.php).
 * $fillable lists the columns request input may write; id and timestamps are excluded.
 */
class TrafficFlowData extends Model
{
    protected $fillable = [
        'data_source_id',
        'road_segment_id',
        'location_from',
        'location_to',
        'road_name',
        'speed_kmh',
        'free_flow_speed_kmh',
        'congestion_level',
        'travel_time_minutes',
        'free_flow_travel_time_minutes',
        'confidence',
        'recorded_at',
        'expires_at',
        'metadata',
    ];

    protected $table = 'traffic_flow_data';
}
