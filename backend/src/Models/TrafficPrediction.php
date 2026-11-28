<?php

namespace Models;

use TPT\Core\Model;

/**
 * Maps the traffic_predictions table (database/migrations/2025_09_14_000000_create_traffic_integration_schema.php).
 * $fillable lists the columns request input may write; id and timestamps are excluded.
 */
class TrafficPrediction extends Model
{
    protected $fillable = [
        'city_id',
        'road_segment_id',
        'prediction_time',
        'predicted_speed_kmh',
        'predicted_congestion',
        'confidence_score',
        'factors',
    ];

    protected $table = 'traffic_predictions';
}
