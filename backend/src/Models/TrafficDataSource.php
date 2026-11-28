<?php

namespace Models;

use TPT\Core\Model;

/**
 * Maps the traffic_data_sources table (database/migrations/2025_09_14_000000_create_traffic_integration_schema.php).
 * $fillable lists the columns request input may write; id and timestamps are excluded.
 */
class TrafficDataSource extends Model
{
    protected $fillable = [
        'name',
        'provider',
        'api_endpoint',
        'api_key_hash',
        'data_format',
        'update_frequency_minutes',
        'coverage_area',
        'is_active',
        'last_successful_update',
        'last_error_message',
    ];

    protected $table = 'traffic_data_sources';
}
