<?php
namespace TPT\Api\Controllers;

use DateTime;
use TPT\Core\Request;
use TPT\Core\Response;
use TPT\Core\SqlExpr;
use TPT\Core\Database;

/**
 * Crowdsourced Data Controller
 * Handles anonymous location data collection and aggregation for transport detection
 */
class CrowdsourcedDataController
{
    private $database;

    public function __construct($database)
    {
        $this->database = $database;
    }

    /**
     * Submit anonymous location data
     */
    public function submitLocation(Request $request)
    {
        if (!isset($request->user)) {
            return Response::unauthorized('Authentication required');
        }

        $userId = $request->user['id'];

        // Validate input
        $validation = $request->validate([
            'location' => 'required',
            'accuracy' => 'numeric',
            'speed' => 'numeric',
            'heading' => 'numeric',
            'altitude' => 'numeric',
            'transport_mode' => 'in:walking,bicycle,motorcycle,car,bus,train,ferry,unknown',
            'device_info' => 'json'
        ]);

        if (!$validation) {
            return Response::validationError($request->errors());
        }

        $location = $request->input('location');
        if (is_string($location)) {
            $location = json_decode($location, true);
        }
        if (!is_array($location) || !isset($location['lat'], $location['lng'])
            || !is_numeric($location['lat']) || !is_numeric($location['lng'])) {
            return Response::validationError(['location' => ['location must include numeric lat and lng']]);
        }
        $lat = (float) $location['lat'];
        $lng = (float) $location['lng'];
        $speed = $request->input('speed');

        $deviceInfo = $request->input('device_info');
        if ($deviceInfo !== null && !is_string($deviceInfo)) {
            $deviceInfo = json_encode($deviceInfo);
        }

        try {
            $locationData = [
                'user_id' => $userId,
                // GEOMETRY(POINT, 4326): GeoJSON coordinates are [lng, lat]
                'location' => SqlExpr::geometry(json_encode([
                    'type' => 'Point',
                    'coordinates' => [$lng, $lat],
                ])),
                'accuracy' => $request->input('accuracy'),
                'speed' => $speed,
                'heading' => $request->input('heading'),
                'altitude' => $request->input('altitude'),
                'transport_mode' => $request->input('transport_mode', 'unknown'),
                'device_info' => $deviceInfo,
                'recorded_at' => date('c'),
                'is_anonymized' => true
            ];

            $locationId = $this->database->insert('crowdsourced_locations', $locationData);

            // Check for transport detection
            $transportDetection = $this->detectTransportMode($speed, $lat, $lng);

            // Update location with detection result
            if ($transportDetection['detected']) {
                $this->database->update('crowdsourced_locations',
                    ['detected_transport' => $transportDetection['mode']],
                    'id = ?',
                    [$locationId]
                );
            }

            return Response::success([
                'location_id' => $locationId,
                'transport_detection' => $transportDetection,
                'anonymized' => true
            ], 'Location data submitted successfully');

        } catch (\Exception $e) {
            return Response::error('Location submission failed: ' . $e->getMessage(), 500);
        }
    }

    /**
     * Get aggregated transport data for an area
     */
    public function getTransportData(Request $request)
    {
        // Validate input
        $validation = $request->validate([
            'center_lat' => 'required|numeric',
            'center_lng' => 'required|numeric',
            'radius_km' => 'numeric|min:0.1|max:10',
            'time_window_minutes' => 'numeric|min:1|max:60'
        ]);

        if (!$validation) {
            return Response::validationError($request->errors());
        }

        $centerLat = $request->input('center_lat');
        $centerLng = $request->input('center_lng');
        $radiusKm = $request->input('radius_km', 1.0);
        $timeWindow = $request->input('time_window_minutes', 10);

        try {
            // Get aggregated transport data
            $transportData = $this->getAggregatedTransportData(
                $centerLat,
                $centerLng,
                $radiusKm,
                $timeWindow
            );

            // Get live transport positions
            $livePositions = $this->getLiveTransportPositions(
                $centerLat,
                $centerLng,
                $radiusKm
            );

            return Response::success([
                'center' => ['lat' => $centerLat, 'lng' => $centerLng],
                'radius_km' => $radiusKm,
                'time_window_minutes' => $timeWindow,
                'transport_data' => $transportData,
                'live_positions' => $livePositions,
                'data_quality' => $this->calculateDataQuality($transportData)
            ], 'Transport data retrieved successfully');

        } catch (\Exception $e) {
            return Response::error('Transport data retrieval failed: ' . $e->getMessage(), 500);
        }
    }

    /**
     * Detect transport mode from location data
     */
    private function detectTransportMode($speed, $lat, $lng)
    {
        $speed = $speed ?? 0;

        // Speed-based detection
        if ($speed < 2) {
            return ['detected' => true, 'mode' => 'walking', 'confidence' => 0.9];
        } elseif ($speed < 8) {
            return ['detected' => true, 'mode' => 'bicycle', 'confidence' => 0.8];
        } elseif ($speed < 15) {
            return ['detected' => true, 'mode' => 'motorcycle', 'confidence' => 0.7];
        } elseif ($speed < 25) {
            return ['detected' => true, 'mode' => 'car', 'confidence' => 0.6];
        }

        // Proximity-based detection (check nearby users with similar speed)
        $nearbyUsers = $this->getNearbyUsersWithSimilarSpeed(
            $lat,
            $lng,
            $speed,
            0.5 // 500m radius
        );

        if (count($nearbyUsers) >= 3) {
            // High confidence for public transport if multiple users at similar speed
            if ($speed >= 15 && $speed <= 35) {
                return ['detected' => true, 'mode' => 'bus', 'confidence' => 0.85];
            } elseif ($speed >= 25 && $speed <= 60) {
                return ['detected' => true, 'mode' => 'train', 'confidence' => 0.8];
            }
        }

        return ['detected' => false, 'mode' => 'unknown', 'confidence' => 0.0];
    }

    /**
     * Get nearby users with similar speed
     */
    private function getNearbyUsersWithSimilarSpeed($lat, $lng, $speed, $radiusKm)
    {
        $speedTolerance = 5; // km/h tolerance
        $timeWindow = 5; // minutes

        return $this->database->fetchAll("
            SELECT DISTINCT cl.user_id
            FROM crowdsourced_locations cl
            WHERE cl.recorded_at >= NOW() - INTERVAL '{$timeWindow} minutes'
            AND ABS(cl.speed - ?) <= ?
            AND ST_DWithin(
                cl.location::geography,
                ST_SetSRID(ST_MakePoint(?, ?), 4326)::geography,
                ?
            )
        ", [$speed, $speedTolerance, $lng, $lat, $radiusKm * 1000]);
    }

    /**
     * Get aggregated transport data
     */
    private function getAggregatedTransportData($centerLat, $centerLng, $radiusKm, $timeWindow)
    {
        $data = $this->database->fetchAll("
            SELECT
                detected_transport as transport_mode,
                COUNT(*) as count,
                AVG(speed) as avg_speed,
                MIN(speed) as min_speed,
                MAX(speed) as max_speed,
                AVG(accuracy) as avg_accuracy
            FROM crowdsourced_locations
            WHERE recorded_at >= NOW() - INTERVAL '{$timeWindow} minutes'
            AND detected_transport IS NOT NULL
            AND ST_DWithin(
                location::geography,
                ST_SetSRID(ST_MakePoint(?, ?), 4326)::geography,
                ?
            )
            GROUP BY detected_transport
            ORDER BY count DESC
        ", [$centerLng, $centerLat, $radiusKm * 1000]);

        return $data;
    }

    /**
     * Get live transport positions
     */
    private function getLiveTransportPositions($centerLat, $centerLng, $radiusKm)
    {
        // Get live vehicle positions from provider data
        $vehiclePositions = $this->database->fetchAll("
            SELECT
                v.id as vehicle_id,
                v.vehicle_number,
                v.vehicle_type,
                vl.location,
                vl.speed,
                vl.heading,
                vl.status,
                vl.recorded_at,
                r.name as route_name,
                tp.name as provider_name
            FROM vehicle_locations vl
            JOIN vehicles v ON vl.vehicle_id = v.id
            JOIN transport_providers tp ON v.provider_id = tp.id
            LEFT JOIN routes r ON v.route_id = r.id::text
            WHERE vl.recorded_at >= NOW() - INTERVAL '5 minutes'
            AND vl.location->>'lat' IS NOT NULL AND vl.location->>'lng' IS NOT NULL
            -- location is JSONB ({lat, lng}); build the point from it. Matches the expression index
            -- idx_vehicle_locations_point_gist (migration 2026_12_06_000100).
            AND ST_DWithin(
                ST_SetSRID(ST_MakePoint((vl.location->>'lng')::float, (vl.location->>'lat')::float), 4326)::geography,
                ST_SetSRID(ST_MakePoint(?, ?), 4326)::geography,
                ?
            )
            ORDER BY vl.recorded_at DESC
        ", [$centerLng, $centerLat, $radiusKm * 1000]);

        return $vehiclePositions;
    }

    /**
     * Calculate data quality score
     */
    private function calculateDataQuality($transportData)
    {
        if (empty($transportData)) {
            return ['score' => 0, 'level' => 'poor', 'description' => 'No data available'];
        }

        $totalPoints = array_sum(array_column($transportData, 'count'));
        $avgAccuracy = array_sum(array_map(function($item) {
            return $item['avg_accuracy'] * $item['count'];
        }, $transportData)) / $totalPoints;

        // Quality scoring algorithm
        $score = 0;

        // Data volume (0-40 points)
        if ($totalPoints >= 100) $score += 40;
        elseif ($totalPoints >= 50) $score += 30;
        elseif ($totalPoints >= 20) $score += 20;
        elseif ($totalPoints >= 5) $score += 10;

        // Accuracy (0-40 points)
        if ($avgAccuracy <= 10) $score += 40;
        elseif ($avgAccuracy <= 25) $score += 30;
        elseif ($avgAccuracy <= 50) $score += 20;
        elseif ($avgAccuracy <= 100) $score += 10;

        // Diversity (0-20 points)
        $transportTypes = count($transportData);
        if ($transportTypes >= 4) $score += 20;
        elseif ($transportTypes >= 3) $score += 15;
        elseif ($transportTypes >= 2) $score += 10;
        elseif ($transportTypes >= 1) $score += 5;

        // Determine quality level
        if ($score >= 80) {
            $level = 'excellent';
            $description = 'High confidence data with good coverage';
        } elseif ($score >= 60) {
            $level = 'good';
            $description = 'Reliable data with moderate coverage';
        } elseif ($score >= 40) {
            $level = 'fair';
            $description = 'Acceptable data with limited coverage';
        } else {
            $level = 'poor';
            $description = 'Limited data availability';
        }

        return [
            'score' => $score,
            'level' => $level,
            'description' => $description,
            'metrics' => [
                'total_points' => $totalPoints,
                'avg_accuracy' => round($avgAccuracy, 2),
                'transport_types' => $transportTypes
            ]
        ];
    }

    /**
     * Submit trajectory data for route validation
     */
    public function submitTrajectory(Request $request)
    {
        if (!isset($request->user)) {
            return Response::unauthorized('Authentication required');
        }

        $userId = $request->user['id'];

        // Validate input
        $validation = $request->validate([
            'trajectory' => 'required',
            'start_time' => 'required',
            'end_time' => 'required',
            'transport_mode' => 'in:walking,bicycle,motorcycle,car,bus,train,ferry',
            'route_id' => 'uuid'
        ]);

        if (!$validation) {
            return Response::validationError($request->errors());
        }

        // Points are {lat, lng} in order. The table stores a LineString, so build it here and reject bad input.
        $points = $request->input('trajectory');
        if (!is_array($points) || count($points) < 2) {
            return Response::error('A trajectory needs at least two {lat, lng} points', 422);
        }
        $coords = [];
        foreach ($points as $point) {
            $lat = $point['lat'] ?? null;
            $lng = $point['lng'] ?? null;
            if (!is_numeric($lat) || !is_numeric($lng) || abs((float) $lat) > 90 || abs((float) $lng) > 180) {
                return Response::error('Every trajectory point needs numeric lat (-90..90) and lng (-180..180)', 422);
            }
            $coords[] = [(float) $lng, (float) $lat];
        }

        $startTs = strtotime((string) $request->input('start_time'));
        $endTs = strtotime((string) $request->input('end_time'));
        if (!$startTs || !$endTs || $endTs <= $startTs) {
            return Response::error('end_time must be after start_time', 422);
        }
        $routeId = $request->input('route_id');
        if ($routeId !== null && !$this->database->fetchOne('SELECT id FROM routes WHERE id = ?', [$routeId])) {
            return Response::error('Unknown route_id', 422);
        }

        try {
            $distanceKm = $this->calculateTrajectoryDistance($points);
            $trajectoryData = [
                'user_id' => $userId,
                'trajectory' => json_encode($points),
                'start_time' => date('c', $startTs),
                'end_time' => date('c', $endTs),
                'transport_mode' => $request->input('transport_mode'),
                'route_id' => $routeId,
                'is_anonymized' => true,
                'submitted_at' => date('c')
            ];

            $trajectoryId = $this->database->insert('crowdsourced_trajectories', [
                'user_id' => $userId,
                'trajectory' => SqlExpr::geometry(json_encode(['type' => 'LineString', 'coordinates' => $coords])),
                'start_time' => $trajectoryData['start_time'],
                'end_time' => $trajectoryData['end_time'],
                'duration_seconds' => $endTs - $startTs,
                'distance_km' => round($distanceKm, 3),
                'transport_mode' => $trajectoryData['transport_mode'],
                'route_id' => $routeId,
                'is_anonymized' => true,
                'submitted_at' => $trajectoryData['submitted_at'],
            ]);

            // Validate trajectory against known routes
            $validation = $this->validateTrajectory($trajectoryData);

            return Response::success([
                'trajectory_id' => $trajectoryId,
                'validation' => $validation,
                'anonymized' => true
            ], 'Trajectory data submitted successfully');

        } catch (\Exception $e) {
            return Response::error('Trajectory submission failed: ' . $e->getMessage(), 500);
        }
    }

    /**
     * Validate trajectory against known routes
     */
    private function validateTrajectory($trajectoryData)
    {
        if (!$trajectoryData['route_id']) {
            return [
                'is_valid' => false,
                'confidence' => 0.0,
                'reason' => 'No route specified'
            ];
        }

        // Get route geometry
        $route = $this->database->fetchOne("
            SELECT route_geometry FROM routes WHERE id = ?
        ", [$trajectoryData['route_id']]);

        if (!$route || !$route['route_geometry']) {
            return [
                'is_valid' => false,
                'confidence' => 0.0,
                'reason' => 'Route geometry not available'
            ];
        }

        // Simplified trajectory validation
        // In production, this would use proper spatial analysis
        $trajectory = json_decode($trajectoryData['trajectory'], true);

        if (count($trajectory) < 2) {
            return [
                'is_valid' => false,
                'confidence' => 0.0,
                'reason' => 'Insufficient trajectory points'
            ];
        }

        // Calculate trajectory statistics
        $totalDistance = $this->calculateTrajectoryDistance($trajectory);
        $avgSpeed = $this->calculateAverageSpeed($trajectory, $trajectoryData['start_time'], $trajectoryData['end_time']);

        // Basic validation logic
        $isValid = $totalDistance > 0.1 && $avgSpeed > 0; // At least 100m and some movement
        $confidence = $isValid ? min(0.9, count($trajectory) / 10) : 0.0;

        return [
            'is_valid' => $isValid,
            'confidence' => $confidence,
            'reason' => $isValid ? 'Trajectory validated' : 'Invalid trajectory',
            'metrics' => [
                'total_distance_km' => round($totalDistance, 2),
                'avg_speed_kmh' => round($avgSpeed, 2),
                'points_count' => count($trajectory)
            ]
        ];
    }

    /**
     * Calculate trajectory distance
     */
    private function calculateTrajectoryDistance($trajectory)
    {
        $totalDistance = 0;

        $trajectoryCount = count($trajectory);
        for ($i = 1; $i < $trajectoryCount; $i++) {
            $point1 = $trajectory[$i - 1];
            $point2 = $trajectory[$i];

            $distance = $this->calculateHaversineDistance(
                $point1['lat'], $point1['lng'],
                $point2['lat'], $point2['lng']
            );

            $totalDistance += $distance;
        }

        return $totalDistance;
    }

    /**
     * Calculate average speed
     */
    private function calculateAverageSpeed($trajectory, $startTime, $endTime)
    {
        $start = new DateTime($startTime);
        $end = new DateTime($endTime);
        $durationHours = ($end->getTimestamp() - $start->getTimestamp()) / 3600;

        if ($durationHours <= 0) {
            return 0;
        }

        $totalDistance = $this->calculateTrajectoryDistance($trajectory);
        return $totalDistance / $durationHours;
    }

    /**
     * Calculate Haversine distance between two points
     */
    private function calculateHaversineDistance($lat1, $lng1, $lat2, $lng2)
    {
        $earthRadius = 6371; // km

        $latDelta = deg2rad($lat2 - $lat1);
        $lngDelta = deg2rad($lng2 - $lng1);

        $haversineA = sin($latDelta / 2) * sin($latDelta / 2) +
            cos(deg2rad($lat1)) * cos(deg2rad($lat2)) *
            sin($lngDelta / 2) * sin($lngDelta / 2);

        $angularDistance = 2 * atan2(sqrt($haversineA), sqrt(1 - $haversineA));

        return $earthRadius * $angularDistance;
    }

    /**
     * Get crowdsourced route suggestions
     */
    public function getRouteSuggestions(Request $request)
    {
        // Validate input
        $validation = $request->validate([
            'start_lat' => 'required|numeric',
            'start_lng' => 'required|numeric',
            'end_lat' => 'required|numeric',
            'end_lng' => 'required|numeric',
            'transport_mode' => 'in:walking,bicycle,motorcycle,car,bus,train,ferry'
        ]);

        if (!$validation) {
            return Response::validationError($request->errors());
        }

        $startLat = $request->input('start_lat');
        $startLng = $request->input('start_lng');
        $endLat = $request->input('end_lat');
        $endLng = $request->input('end_lng');
        $transportMode = $request->input('transport_mode');

        try {
            // Find similar trajectories from crowdsourced data
            $similarTrajectories = $this->findSimilarTrajectories(
                $startLat, $startLng, $endLat, $endLng, $transportMode
            );

            // Generate route suggestions based on crowdsourced data
            $suggestions = $this->generateRouteSuggestions($similarTrajectories);

            return Response::success([
                'start' => ['lat' => $startLat, 'lng' => $startLng],
                'end' => ['lat' => $endLat, 'lng' => $endLng],
                'transport_mode' => $transportMode,
                'suggestions' => $suggestions,
                'data_quality' => $this->calculateTrajectoryDataQuality($similarTrajectories)
            ], 'Route suggestions retrieved successfully');

        } catch (\Exception $e) {
            return Response::error('Route suggestions failed: ' . $e->getMessage(), 500);
        }
    }

    /**
     * Find similar trajectories
     */
    private function findSimilarTrajectories($startLat, $startLng, $endLat, $endLng, $transportMode)
    {
        $tolerance = 0.5; // 500m tolerance for start/end points

        return $this->database->fetchAll("
            SELECT
                ct.*,
                ST_AsGeoJSON(ct.trajectory) as trajectory_geojson
            FROM crowdsourced_trajectories ct
            WHERE ct.transport_mode = ?
            AND ST_DWithin(
                ST_StartPoint(ct.trajectory::geometry),
                ST_SetSRID(ST_MakePoint(?, ?), 4326),
                ?
            )
            AND ST_DWithin(
                ST_EndPoint(ct.trajectory::geometry),
                ST_SetSRID(ST_MakePoint(?, ?), 4326),
                ?
            )
            AND ct.submitted_at >= NOW() - INTERVAL '30 days'
            ORDER BY ct.submitted_at DESC
            LIMIT 20
        ", [$transportMode, $startLng, $startLat, $tolerance * 1000, $endLng, $endLat, $tolerance * 1000]);
    }

    /**
     * Generate route suggestions from trajectories
     */
    private function generateRouteSuggestions($trajectories)
    {
        if (empty($trajectories)) {
            return [];
        }

        // Group trajectories by similarity
        $routeGroups = $this->groupSimilarTrajectories($trajectories);

        $suggestions = [];
        foreach ($routeGroups as $group) {
            $suggestions[] = [
                'route_id' => 'crowdsourced_' . md5(json_encode($group['centroid'])),
                'name' => 'Crowdsourced Route ' . (count($suggestions) + 1),
                'trajectory' => $group['centroid'],
                'confidence' => $group['confidence'],
                'sample_size' => $group['count'],
                'avg_duration_minutes' => $group['avg_duration'],
                'source' => 'crowdsourced'
            ];
        }

        return $suggestions;
    }

    /**
     * Group similar trajectories
     */
    private function groupSimilarTrajectories($trajectories)
    {
        // Simplified grouping - in production, use proper trajectory clustering
        $groups = [];

        foreach ($trajectories as $trajectory) {
            $trajectoryData = json_decode($trajectory['trajectory'], true);
            $duration = $this->calculateTrajectoryDuration($trajectory['start_time'], $trajectory['end_time']);

            // Simple grouping by trajectory length
            $length = count($trajectoryData);
            $groupKey = floor($length / 10) * 10; // Group by 10-point intervals

            if (!isset($groups[$groupKey])) {
                $groups[$groupKey] = [
                    'trajectories' => [],
                    'total_duration' => 0,
                    'count' => 0
                ];
            }

            $groups[$groupKey]['trajectories'][] = $trajectoryData;
            $groups[$groupKey]['total_duration'] += $duration;
            $groups[$groupKey]['count']++;
        }

        $result = [];
        foreach ($groups as $group) {
            $result[] = [
                'centroid' => $this->calculateTrajectoryCentroid($group['trajectories']),
                'confidence' => min(0.9, $group['count'] / 10),
                'count' => $group['count'],
                'avg_duration' => $group['total_duration'] / $group['count']
            ];
        }

        return $result;
    }

    /**
     * Calculate trajectory centroid
     */
    private function calculateTrajectoryCentroid($trajectories)
    {
        if (empty($trajectories)) {
            return [];
        }

        $maxLength = max(array_map('count', $trajectories));
        $centroid = [];

        for ($i = 0; $i < $maxLength; $i++) {
            $latSum = 0;
            $lngSum = 0;
            $count = 0;

            foreach ($trajectories as $trajectory) {
                if (isset($trajectory[$i])) {
                    $latSum += $trajectory[$i]['lat'];
                    $lngSum += $trajectory[$i]['lng'];
                    $count++;
                }
            }

            if ($count > 0) {
                $centroid[] = [
                    'lat' => $latSum / $count,
                    'lng' => $lngSum / $count
                ];
            }
        }

        return $centroid;
    }

    /**
     * Calculate trajectory duration
     */
    private function calculateTrajectoryDuration($startTime, $endTime)
    {
        $start = new DateTime($startTime);
        $end = new DateTime($endTime);
        return ($end->getTimestamp() - $start->getTimestamp()) / 60; // minutes
    }

    /**
     * Calculate trajectory data quality
     */
    private function calculateTrajectoryDataQuality($trajectories)
    {
        if (empty($trajectories)) {
            return ['score' => 0, 'level' => 'poor', 'description' => 'No trajectory data available'];
        }

        $count = count($trajectories);
        $avgLength = array_sum(array_map(function($trajectoryRow) {
            return count(json_decode($trajectoryRow['trajectory'], true));
        }, $trajectories)) / $count;

        // Quality scoring
        $score = 0;

        // Data volume (0-40 points)
        if ($count >= 20) $score += 40;
        elseif ($count >= 10) $score += 30;
        elseif ($count >= 5) $score += 20;
        elseif ($count >= 1) $score += 10;

        // Trajectory quality (0-40 points)
        if ($avgLength >= 50) $score += 40;
        elseif ($avgLength >= 25) $score += 30;
        elseif ($avgLength >= 10) $score += 20;
        elseif ($avgLength >= 5) $score += 10;

        // Recency (0-20 points) - assuming trajectories are from last 30 days
        $score += 20;

        // Determine quality level
        if ($score >= 80) {
            $level = 'excellent';
            $description = 'High confidence trajectory data';
        } elseif ($score >= 60) {
            $level = 'good';
            $description = 'Reliable trajectory data';
        } elseif ($score >= 40) {
            $level = 'fair';
            $description = 'Acceptable trajectory data';
        } else {
            $level = 'poor';
            $description = 'Limited trajectory data';
        }

        return [
            'score' => $score,
            'level' => $level,
            'description' => $description,
            'metrics' => [
                'trajectory_count' => $count,
                'avg_points' => round($avgLength, 1)
            ]
        ];
    }

    /**
     * Get user privacy settings
     */
    public function getPrivacySettings(Request $request)
    {
        if (!isset($request->user)) {
            return Response::unauthorized('Authentication required');
        }

        $userId = $request->user['id'];

        $settings = $this->database->fetchOne("
            SELECT * FROM user_privacy_settings
            WHERE user_id = ?
        ", [$userId]);

        if (!$settings) {
            // Default settings
            $settings = [
                'user_id' => $userId,
                'location_sharing' => true,
                'anonymize_data' => true,
                'transport_detection' => true,
                'crowdsourced_contribution' => true,
                'data_retention_days' => 90
            ];
        }

        return Response::success([
            'privacy_settings' => $settings
        ], 'Privacy settings retrieved successfully');
    }

    /**
     * Update user privacy settings
     */
    public function updatePrivacySettings(Request $request)
    {
        if (!isset($request->user)) {
            return Response::unauthorized('Authentication required');
        }

        $userId = $request->user['id'];

        // Validate input
        $validation = $request->validate([
            'location_sharing' => 'boolean',
            'anonymize_data' => 'boolean',
            'transport_detection' => 'boolean',
            'crowdsourced_contribution' => 'boolean',
            'data_retention_days' => 'numeric|min:1|max:365'
        ]);

        if (!$validation) {
            return Response::validationError($request->errors());
        }

        try {
            $settings = [
                'user_id' => $userId,
                'location_sharing' => $request->input('location_sharing', true),
                'anonymize_data' => $request->input('anonymize_data', true),
                'transport_detection' => $request->input('transport_detection', true),
                'crowdsourced_contribution' => $request->input('crowdsourced_contribution', true),
                'data_retention_days' => $request->input('data_retention_days', 90),
                'updated_at' => date('c')
            ];

            // Check if settings exist
            $existing = $this->database->fetchOne("
                SELECT id FROM user_privacy_settings WHERE user_id = ?
            ", [$userId]);

            if ($existing) {
                $this->database->update('user_privacy_settings', $settings, 'user_id = ?', [$userId]);
            } else {
                $this->database->insert('user_privacy_settings', $settings);
            }

            return Response::success([
                'privacy_settings' => $settings
            ], 'Privacy settings updated successfully');

        } catch (\Exception $e) {
            return Response::error('Privacy settings update failed: ' . $e->getMessage(), 500);
        }
    }
}
?>
