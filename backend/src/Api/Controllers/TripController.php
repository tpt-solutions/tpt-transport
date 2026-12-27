<?php
namespace TPT\Api\Controllers;

use TPT\Core\Request;
use TPT\Core\Response;
use TPT\Core\Database;
use TPT\Models\Trip;
use TPT\Models\User;
use TPT\Core\GPSSpoofingDetector;
use TPT\Core\DeviceFingerprinting;

/**
 * Trip Controller
 * Handles trip management, GPS tracking, and location data
 */
class TripController
{
    private $db;

    public function __construct($db, $auth)
    {
        $this->db = $db;
    }

    /**
     * Start a new trip
     */
    public function start(Request $request)
    {
        if (!isset($request->user)) {
            return Response::unauthorized('Authentication required');
        }

        $userId = $request->user['id'];

        // Check if user already has an active trip
        $activeTrip = Trip::getActiveTrip($userId);
        if ($activeTrip) {
            return Response::error('User already has an active trip', 400);
        }

        // Validate input
        $validation = $request->validate([
            'start_location' => 'required',
            'route_id' => 'uuid',
            'group_id' => 'numeric',
            'checkin_method' => 'in:manual,qr,auto,nfc'
        ]);

        if (!$validation) {
            return Response::validationError($request->errors());
        }

        $startPoint = \TPT\Core\Geo::point($request->input('start_location'));
        if ($startPoint === null) {
            return Response::validationError(['start_location' => ['start_location needs numeric lat and lng']]);
        }

        try {
            $tripData = [
                'start_location' => $startPoint,
                'route_id' => $request->input('route_id'),
                'group_id' => $request->input('group_id'),
                'checkin_method' => $request->input('checkin_method', 'manual'),
                'device_info' => $request->input('device_info')
            ];

            $trip = Trip::startTrip($userId, $tripData);

            return Response::created([
                'trip' => $trip->toArray()
            ], 'Trip started successfully');

        } catch (\Exception $e) {
            return Response::error('Failed to start trip: ' . $e->getMessage(), 500);
        }
    }

    /**
     * End current trip
     */
    public function end(Request $request)
    {
        if (!isset($request->user)) {
            return Response::unauthorized('Authentication required');
        }

        $userId = $request->user['id'];

        // Get active trip
        $trip = Trip::getActiveTrip($userId);
        if (!$trip) {
            return Response::error('No active trip found', 404);
        }

        // Validate input
        $validation = $request->validate([
            'end_location' => 'required',
            'checkout_method' => 'in:manual,qr,auto,nfc'
        ]);

        if (!$validation) {
            return Response::validationError($request->errors());
        }

        try {
            $endLocation = $request->input('end_location');
            $checkoutMethod = $request->input('checkout_method', 'manual');

            // End the trip
            $updatedTrip = $trip->endTrip($endLocation, $checkoutMethod);
            self::queueWebhook($trip->id);

            if (!$updatedTrip) {
                return Response::error('Failed to end trip', 500);
            }

            // Calculate and store the fare. update() returns a fresh model, so use it
            // to report the stored values rather than the pre-fare object.
            $fare = $updatedTrip->calculateFare();
            $updatedTrip = $updatedTrip->update($updatedTrip->id, ['fare_amount' => $fare]) ?? $updatedTrip;

            return Response::success([
                'trip' => $updatedTrip->toArray(),
                'fare' => $fare,
                'fare_amount' => $fare
            ], 'Trip ended successfully');

        } catch (\Exception $e) {
            return Response::error('Failed to end trip: ' . $e->getMessage(), 500);
        }
    }

    /**
     * Get current active trip
     */
    public function current(Request $request)
    {
        if (!isset($request->user)) {
            return Response::unauthorized('Authentication required');
        }

        $userId = $request->user['id'];
        $trip = Trip::getActiveTrip($userId);

        if (!$trip) {
            return Response::success(['trip' => null], 'No active trip');
        }

        return Response::success([
            'trip' => $trip->toArray()
        ], 'Active trip retrieved successfully');
    }

    /**
     * Update trip location (GPS tracking)
     */
    public function updateLocation(Request $request)
    {
        if (!isset($request->user)) {
            return Response::unauthorized('Authentication required');
        }

        $userId = $request->user['id'];

        // Get active trip
        $trip = Trip::getActiveTrip($userId);
        if (!$trip) {
            return Response::error('No active trip found', 404);
        }

        // Validate input
        $validation = $request->validate([
            'location' => 'required',
            'accuracy' => 'numeric',
            'speed' => 'numeric',
            'heading' => 'numeric'
        ]);

        if (!$validation) {
            return Response::validationError($request->errors());
        }

        try {
            $location = $request->input('location');
            $accuracy = $request->input('accuracy');
            $speed = $request->input('speed');
            $heading = $request->input('heading');

            // Prepare location data for GPS spoofing detection
            $locationData = [
                'latitude' => $location['lat'],
                'longitude' => $location['lng'],
                'accuracy' => $accuracy,
                'timestamp' => time() * 1000, // Convert to milliseconds
                'device_info' => $request->input('device_info')
            ];

            // Initialize GPS spoofing detector
            $gpsDetector = new GPSSpoofingDetector($this->db);

            // Analyze location for spoofing
            $analysis = $gpsDetector->analyzeLocation($userId, $locationData);

            // Store location in history for future analysis
            $this->storeLocationHistory($userId, $locationData);

            // Check if location is valid
            if (!$analysis['isValid']) {
                return Response::error('Location validation failed', 400, [
                    'analysis' => $analysis,
                    'recommendations' => $analysis['recommendations']
                ]);
            }

            // Add location to trip
            $locationId = $trip->addLocation($location, $accuracy, $speed, $heading);

            // Check if trip should auto-end
            if ($trip->shouldEndTrip($location)) {
                $trip->endTrip($location, 'auto');
                self::queueWebhook($trip->id);
            }

            return Response::success([
                'location_id' => $locationId,
                'analysis' => $analysis
            ], 'Location updated successfully');

        } catch (\Exception $e) {
            return Response::error('Failed to update location: ' . $e->getMessage(), 500);
        }
    }

    /**
     * Get trip history
     */
    public function history(Request $request)
    {
        if (!isset($request->user)) {
            return Response::unauthorized('Authentication required');
        }

        $userId = $request->user['id'];

        // Check if cursor-based pagination is requested
        $cursor = $request->getQueryParam('cursor');
        $limit = (int) $request->getQueryParam('limit', 20);

        if ($cursor) {
            // Cursor-based pagination
            $trips = $this->db->fetchAll("
                SELECT * FROM trips 
                WHERE user_id = ? AND created_at < ? 
                ORDER BY created_at DESC 
                LIMIT ?
            ", [$userId, $cursor, $limit + 1]);

            $hasNext = count($trips) > $limit;
            if ($hasNext) {
                array_pop($trips); // Remove the extra item
            }

            return Response::cursorPaginated(
                array_map(function($trip) { return $trip; }, $trips),
                $cursor,
                $hasNext,
                'Trip history retrieved successfully'
            );
        } else {
            // Traditional pagination
            $page = (int) $request->getQueryParam('page', 1);
            $perPage = (int) $request->getQueryParam('per_page', 20);
            $offset = ($page - 1) * $perPage;

            // Get user's trips
            $trips = Trip::getUserTrips($userId, $perPage, $offset);

            // Get total count
            $total = $this->db->fetchValue("SELECT COUNT(*) FROM trips WHERE user_id = ?", [$userId]);

            return Response::paginated(
                array_map(function($trip) { return $trip->toArray(); }, $trips),
                $total,
                $page,
                $perPage,
                'Trip history retrieved successfully'
            );
        }
    }

    /**
     * Get trip details by ID
     */
    public function show(Request $request, $params)
    {
        if (!isset($request->user)) {
            return Response::unauthorized('Authentication required');
        }

        $tripId = $params[0] ?? null;
        $userId = $request->user['id'];

        if (!$tripId) {
            return Response::error('Trip ID is required', 400);
        }

        // Get trip
        $trip = (new Trip())->find($tripId);

        if (!$trip) {
            return Response::notFound('Trip not found');
        }

        // Check if user owns this trip or has admin permissions
        $userModel = new User();
        // trips.view is granted to passengers and drivers (own trips); reading someone else's trip needs the admin permission
        if ($trip->user_id !== $userId && !$userModel->hasPermission($userId, 'admin.trips.view')) {
            return Response::forbidden('Access denied');
        }

        // Get trip locations
        $locations = $trip->getLocations();

        // Get route information
        $route = $trip->getRoute();

        return Response::success([
            'trip' => $trip->toArray(),
            'locations' => $locations,
            'route' => $route,
            'duration' => $trip->getDuration()
        ], 'Trip details retrieved successfully');
    }

    /**
     * Get trip locations
     */
    public function locations(Request $request, $params)
    {
        if (!isset($request->user)) {
            return Response::unauthorized('Authentication required');
        }

        $tripId = $params[0] ?? null;
        $userId = $request->user['id'];

        if (!$tripId) {
            return Response::error('Trip ID is required', 400);
        }

        // Get trip
        $trip = (new Trip())->find($tripId);

        if (!$trip) {
            return Response::notFound('Trip not found');
        }

        // Check permissions
        $userModel = new User();
        // trips.view is granted to passengers and drivers (own trips); reading someone else's trip needs the admin permission
        if ($trip->user_id !== $userId && !$userModel->hasPermission($userId, 'admin.trips.view')) {
            return Response::forbidden('Access denied');
        }

        $limit = (int) $request->getQueryParam('limit', 1000);
        $locations = $trip->getLocations($limit);

        return Response::success([
            'trip_id' => $tripId,
            'locations' => $locations,
            'count' => count($locations)
        ], 'Trip locations retrieved successfully');
    }

    /**
     * Get trip statistics
     */
    public function stats(Request $request)
    {
        if (!isset($request->user)) {
            return Response::unauthorized('Authentication required');
        }

        $userId = $request->user['id'];

        // Check if user has permission to view stats
        $userModel = new User();
        if (!$userModel->hasPermission($userId, 'analytics.view')) {
            return Response::forbidden('Insufficient permissions');
        }

        $dateFrom = $request->getQueryParam('from');
        $dateTo = $request->getQueryParam('to');

        // Generate cache key based on parameters
        $cacheKey = 'trip_stats_' . $userId . '_' . ($dateFrom ?: 'all') . '_' . ($dateTo ?: 'all') . '_' . date('Y-m-d-H');
        $ttl = 600; // Cache for 10 minutes

        // Try to get cached response
        $cachedResponse = Response::cached($cacheKey, null, $ttl);
        if ($cachedResponse !== null) {
            return $cachedResponse;
        }

        $stats = Trip::getTripStats($userId, $dateFrom, $dateTo);

        // Cache and return response
        return Response::cached($cacheKey, ['stats' => $stats], $ttl, 'Trip statistics retrieved successfully');
    }

    /**
     * Cancel active trip
     */
    public function cancel(Request $request)
    {
        if (!isset($request->user)) {
            return Response::unauthorized('Authentication required');
        }

        $userId = $request->user['id'];

        // Get active trip
        $trip = Trip::getActiveTrip($userId);
        if (!$trip) {
            return Response::error('No active trip found', 404);
        }

        // Update trip status to cancelled
        $updated = $trip->update($trip->id, [
            'status' => 'cancelled',
            'end_time' => date('c')
        ]);

        if (!$updated) {
            return Response::error('Failed to cancel trip', 500);
        }

        return Response::success([
            'trip' => $updated->toArray()
        ], 'Trip cancelled successfully');
    }

    /**
     * Auto-detect trip start based on location and speed
     */
    public function autoDetect(Request $request)
    {
        if (!isset($request->user)) {
            return Response::unauthorized('Authentication required');
        }

        $userId = $request->user['id'];

        // Check if user already has an active trip
        $activeTrip = Trip::getActiveTrip($userId);
        if ($activeTrip) {
            return Response::success([
                'trip' => $activeTrip->toArray(),
                'action' => 'existing_trip'
            ], 'User already has active trip');
        }

        // Validate input
        $validation = $request->validate([
            'location' => 'required',
            'speed' => 'required|numeric'
        ]);

        if (!$validation) {
            return Response::validationError($request->errors());
        }

        $location = $request->input('location');
        $speed = $request->input('speed');

        // Check if speed indicates public transport (10+ km/h)
        if ($speed < 10) {
            return Response::success([
                'action' => 'speed_too_low',
                'speed' => $speed
            ], 'Speed too low for auto-detection');
        }

        // Check proximity to other users (crowdsourced detection)
        $nearbyUsers = $this->getNearbyUsers($location, $userId);

        if (count($nearbyUsers) < 2) {
            return Response::success([
                'action' => 'insufficient_users',
                'nearby_count' => count($nearbyUsers)
            ], 'Not enough nearby users for auto-detection');
        }

        try {
            // Start trip automatically
            $tripData = [
                'start_location' => \TPT\Core\Geo::point($location),
                'checkin_method' => 'auto',
                'device_info' => $request->input('device_info')
            ];

            $trip = Trip::startTrip($userId, $tripData);

            return Response::created([
                'trip' => $trip->toArray(),
                'action' => 'trip_started'
            ], 'Trip auto-detected and started');

        } catch (\Exception $e) {
            return Response::error('Failed to auto-start trip: ' . $e->getMessage(), 500);
        }
    }

    /**
     * Get nearby users for crowdsourced detection
     */
    private function getNearbyUsers($location, $excludeUserId, $radiusKm = 0.5)
    {
        // This would use PostGIS for spatial queries
        // Simplified version for now
        return $this->db->fetchAll("
            SELECT DISTINCT tl.user_id
            FROM trip_locations tl
            WHERE tl.user_id != ?
            AND tl.recorded_at >= NOW() - INTERVAL '5 minutes'
            AND ST_DWithin(
                tl.location::geography,
                ST_SetSRID(ST_MakePoint(?, ?), 4326)::geography,
                ?
            )
        ", [$excludeUserId, $location['lng'], $location['lat'], $radiusKm * 1000]);
    }

    /**
     * Update trip route (if user changes route)
     */
    public function updateRoute(Request $request, $params)
    {
        if (!isset($request->user)) {
            return Response::unauthorized('Authentication required');
        }

        $tripId = $params[0] ?? null;
        $userId = $request->user['id'];

        if (!$tripId) {
            return Response::error('Trip ID is required', 400);
        }

        // Get trip
        $trip = (new Trip())->find($tripId);

        if (!$trip || $trip->user_id !== $userId) {
            return Response::notFound('Trip not found');
        }

        if ($trip->status !== 'active') {
            return Response::error('Can only update route for active trips', 400);
        }

        // Validate input
        $validation = $request->validate([
            'route_id' => 'required|uuid'
        ]);

        if (!$validation) {
            return Response::validationError($request->errors());
        }

        $routeId = $request->input('route_id');

        // Update trip route
        $updated = $trip->update($tripId, ['route_id' => $routeId]);

        if (!$updated) {
            return Response::error('Failed to update trip route', 500);
        }

        return Response::success([
            'trip' => $updated->toArray()
        ], 'Trip route updated successfully');
    }

    /**
     * Store location in history for GPS spoofing detection
     */
    private function storeLocationHistory($userId, $locationData)
    {
        try {
            $this->db->insert('location_history', [
                'user_id' => $userId,
                'latitude' => $locationData['latitude'],
                'longitude' => $locationData['longitude'],
                'accuracy' => $locationData['accuracy'],
                'timestamp' => $locationData['timestamp'],
                'device_info' => json_encode($locationData['device_info'])
            ]);

            // Clean up old location history (keep last 1000 per user)
            $this->db->execute("
                DELETE FROM location_history
                WHERE user_id = ? AND id NOT IN (
                    SELECT id FROM (
                        SELECT id FROM location_history
                        WHERE user_id = ?
                        ORDER BY timestamp DESC
                        LIMIT 1000
                    ) latest
                )
            ", [$userId, $userId]);

        } catch (\Exception $e) {
            // Log error but don't fail the request
            error_log('Failed to store location history: ' . $e->getMessage());
        }
    }

    /**
     * Queue the operator webhook for a completed trip. Never fails the request: the trip has already ended,
     * and a webhook problem is logged for the operator to see.
     */
    private static function queueWebhook($tripId)
    {
        try {
            \TPT\Core\WebhookDispatcher::enqueueTripCompleted(Database::getInstance(), (string) $tripId);
        } catch (\Throwable $e) {
            error_log('[TPT] Could not queue trip.completed webhook: ' . $e->getMessage());
        }
    }
}
?>
