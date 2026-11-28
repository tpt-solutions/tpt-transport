<?php

namespace Models;

use TPT\Core\Model;

/**
 * Maps the traffic_analytics table (database/migrations/2025_09_14_000000_create_traffic_integration_schema.php).
 * $fillable lists the columns request input may write; id and timestamps are excluded.
 */
class TrafficAnalytics extends Model
{
    protected $fillable = [
        'city_id',
        'date',
        'avg_congestion_level',
        'peak_congestion_time',
        'total_incidents',
        'avg_speed_kmh',
        'congestion_hotspots',
        'traffic_trends',
    ];

    protected $table = 'traffic_analytics';
}
