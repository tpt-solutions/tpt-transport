<?php
namespace TPT\Models;

use TPT\Core\Model;

/**
 * Trip Model
 * Handles trip data operations and GPS tracking
 */
class Trip extends Model
{
    protected $table = 'trips';
    protected $fillable = [
        'user_id',
        'group_id',
        'route_id',
        'start_location',
        'end_location',
        'start_time',
        'end_time',
        'distance_km',
        'fare_amount',
        'fare_scheme_id',
        'status',
        'checkin_method',
        'checkout_method',
        'device_info'
    ];
    protected $casts = [
        'start_location' => 'json',
        'end_location' => 'json',
        'start_time' => 'datetime',
        'end_time' => 'datetime',
        'distance_km' => 'float',
        'fare_amount' => 'float',
        'device_info' => 'json'
    ];

    /**
     * Start a new trip
     */
    public static function startTrip($userId, $data)
    {
        $data['user_id'] = $userId;
        $data['status'] = 'active';
        $data['start_time'] = date('c');
        $data['checkin_method'] = $data['checkin_method'] ?? 'manual';

        return self::create($data);
    }

    /**
     * End a trip
     */
    public function endTrip($endLocation = null, $checkoutMethod = 'manual')
    {
        $updateData = [
            'status' => 'completed',
            'end_time' => date('c'),
            'checkout_method' => $checkoutMethod
        ];

        if ($endLocation) {
            $updateData['end_location'] = json_encode($endLocation);
        }

        // Calculate distance if both locations are available
        if ($this->start_location && $endLocation) {
            $distance = $this->calculateDistance($this->start_location, $endLocation);
            $updateData['distance_km'] = $distance;
        }

        return $this->update($this->id, $updateData);
    }

    /**
     * Calculate distance between two points using Haversine formula
     */
    private function calculateDistance($start, $end)
    {
        if (!is_array($start) || !is_array($end)) {
            return 0;
        }

        $lat1 = deg2rad($start['lat'] ?? $start[1]);
        $lon1 = deg2rad($start['lng'] ?? $start[0]);
        $lat2 = deg2rad($end['lat'] ?? $end[1]);
        $lon2 = deg2rad($end['lng'] ?? $end[0]);

        $deltaLat = $lat2 - $lat1;
        $deltaLon = $lon2 - $lon1;

        $a = sin($deltaLat/2) * sin($deltaLat/2) +
             cos($lat1) * cos($lat2) * sin($deltaLon/2) * sin($deltaLon/2);

        $c = 2 * atan2(sqrt($a), sqrt(1-$a));

        // Earth's radius in kilometers
        $earthRadius = 6371;

        return $earthRadius * $c;
    }

    /**
     * Add location point to trip
     */
    public function addLocation($location, $accuracy = null, $speed = null, $heading = null)
    {
        $locationData = [
            'trip_id' => $this->id,
            'location' => json_encode($location),
            'accuracy' => $accuracy,
            'speed' => $speed,
            'heading' => $heading,
            'recorded_at' => date('c')
        ];

        return $this->db->insert('trip_locations', $locationData);
    }

    /**
     * Get trip locations
     */
    public function getLocations($limit = 1000)
    {
        return $this->db->fetchAll("
            SELECT * FROM trip_locations
            WHERE trip_id = ?
            ORDER BY recorded_at ASC
            LIMIT ?
        ", [$this->id, $limit]);
    }

    /**
     * Get user's active trip
     */
    public static function getActiveTrip($userId)
    {
        $instance = new static();
        return $instance->findOneBy(['user_id' => $userId, 'status' => 'active']);
    }

    /**
     * Get user's trip history
     */
    public static function getUserTrips($userId, $limit = 50, $offset = 0)
    {
        $instance = new static();
        $rows = $instance->db->fetchAll(
            "SELECT * FROM {$instance->getTable()} WHERE user_id = ? ORDER BY created_at DESC LIMIT ? OFFSET ?",
            [$userId, (int) $limit, (int) $offset]
        );
        return array_map([$instance, 'hydrate'], $rows);
    }

    /**
     * Calculate fare for trip
     */
    public function calculateFare()
    {
        // This would integrate with the fare calculation engine
        // For now, return a basic calculation
        if ($this->distance_km) {
            // Basic rate: $0.50 per km
            return round($this->distance_km * 0.50, 2);
        }

        return 0.00;
    }

    /**
     * Get trip duration in minutes
     */
    public function getDuration()
    {
        if (!$this->start_time || !$this->end_time) {
            return 0;
        }

        $start = new \DateTime($this->start_time);
        $end = new \DateTime($this->end_time);

        $interval = $start->diff($end);
        return ($interval->days * 24 * 60) + ($interval->h * 60) + $interval->i;
    }

    /**
     * Check if trip is within route bounds
     */
    public function isWithinRoute($currentLocation)
    {
        if (!$this->route_id) {
            return true; // No route specified, allow anywhere
        }

        // Get route geometry
        $route = $this->db->fetchOne("SELECT route_geometry FROM routes WHERE id = ?", [$this->route_id]);

        if (!$route || !$route['route_geometry']) {
            return true;
        }

        // Use PostGIS to check if point is within route bounds
        // This is a simplified version - in production you'd use proper spatial queries
        return true;
    }

    /**
     * Get trip statistics
     */
    public static function getTripStats($userId = null, $dateFrom = null, $dateTo = null)
    {
        $instance = new static();
        $params = [];
        $whereClause = "1=1";

        if ($userId) {
            $whereClause .= " AND user_id = ?";
            $params[] = $userId;
        }

        if ($dateFrom) {
            $whereClause .= " AND start_time >= ?";
            $params[] = $dateFrom;
        }

        if ($dateTo) {
            $whereClause .= " AND start_time <= ?";
            $params[] = $dateTo;
        }

        $stats = $instance->db->fetchOne("
            SELECT
                COUNT(*) as total_trips,
                COUNT(CASE WHEN status = 'completed' THEN 1 END) as completed_trips,
                COUNT(CASE WHEN status = 'active' THEN 1 END) as active_trips,
                SUM(distance_km) as total_distance,
                AVG(distance_km) as avg_distance,
                SUM(fare_amount) as total_fare,
                AVG(fare_amount) as avg_fare,
                SUM(EXTRACT(EPOCH FROM (end_time - start_time))/60) as total_duration_minutes
            FROM trips
            WHERE {$whereClause}
        ", $params);

        return $stats ?: [
            'total_trips' => 0,
            'completed_trips' => 0,
            'active_trips' => 0,
            'total_distance' => 0,
            'avg_distance' => 0,
            'total_fare' => 0,
            'avg_fare' => 0,
            'total_duration_minutes' => 0
        ];
    }

    /**
     * Auto-detect trip end based on location
     */
    public function shouldEndTrip($currentLocation)
    {
        // Check if user has moved away from end location
        if ($this->end_location) {
            $distance = $this->calculateDistance($this->end_location, $currentLocation);

            // If user is more than 500m from end location for 5+ minutes, end trip
            if ($distance > 0.5) {
                $lastLocation = $this->db->fetchOne("
                    SELECT recorded_at FROM trip_locations
                    WHERE trip_id = ?
                    ORDER BY recorded_at DESC
                    LIMIT 1
                ", [$this->id]);

                if ($lastLocation) {
                    $lastTime = new \DateTime($lastLocation['recorded_at']);
                    $now = new \DateTime();

                    $minutesSinceLastLocation = ($now->getTimestamp() - $lastTime->getTimestamp()) / 60;

                    if ($minutesSinceLastLocation >= 5) {
                        return true;
                    }
                }
            }
        }

        return false;
    }

    /**
     * Get route information
     */
    public function getRoute()
    {
        if (!$this->route_id) {
            return null;
        }

        return $this->db->fetchOne("
            SELECT r.*, tp.name as provider_name
            FROM routes r
            JOIN transport_providers tp ON r.provider_id = tp.id
            WHERE r.id = ?
        ", [$this->route_id]);
    }

    /**
     * Get transport provider information
     */
    public function getTransportProvider()
    {
        $route = $this->getRoute();
        return $route ? $route['provider_name'] : null;
    }
}
?>
