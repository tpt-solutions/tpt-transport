<?php

namespace Models;

use TPT\Core\Model;

/**
 * Maps the traffic_incidents table (database/migrations/2025_09_14_000000_create_traffic_integration_schema.php).
 * $fillable lists the columns request input may write; id and timestamps are excluded.
 */
class TrafficIncident extends Model
{
    protected $fillable = [
        'external_id',
        'data_source_id',
        'incident_type',
        'severity',
        'description',
        'location',
        'start_time',
        'end_time',
        'estimated_end_time',
        'affected_roads',
        'delay_minutes',
        'is_active',
        'metadata',
    ];

    protected $table = 'traffic_incidents';
}
