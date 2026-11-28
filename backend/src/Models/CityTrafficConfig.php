<?php

namespace Models;

use TPT\Core\Model;

/**
 * Maps the city_traffic_configs table (database/migrations/2025_09_14_000000_create_traffic_integration_schema.php).
 * $fillable lists the columns request input may write; id and timestamps are excluded.
 */
class CityTrafficConfig extends Model
{
    protected $fillable = [
        'city_id',
        'enable_traffic_integration',
        'traffic_provider_priority',
        'congestion_threshold',
        'detour_max_distance_km',
        'real_time_updates_enabled',
        'historical_data_retention_days',
        'traffic_prediction_enabled',
        'prediction_horizon_hours',
    ];

    protected $table = 'city_traffic_configs';
}
