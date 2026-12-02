<?php
namespace TPT\Api\Controllers;

use TPT\Core\Request;
use TPT\Core\Response;
use TPT\Core\Database;
use TPT\Models\User;

/**
 * Transport Provider Integration Controller
 * Handles provider onboarding, route management, and data synchronization
 */
class ProviderController
{
    private $db;

    public function __construct($db, $auth)
    {
        $this->db = $db;
    }

    /**
     * Provider onboarding application
     */
    public function apply(Request $request)
    {
        // Validate input
        $validation = $request->validate([
            'company_name' => 'required|min:2|max:255',
            'contact_name' => 'required|min:2|max:100',
            'contact_email' => 'required|email',
            'contact_phone' => 'required|min:10|max:20',
            'business_type' => 'required|in:bus,train,ferry,taxi,ride_share,other',
            'service_area' => 'required',
            'fleet_size' => 'numeric|min:1',
            'website' => 'url|max:500',
            'description' => 'max:1000'
        ]);

        if (!$validation) {
            return Response::validationError($request->errors());
        }

        try {
            $applicationData = [
                'company_name' => $request->input('company_name'),
                'contact_name' => $request->input('contact_name'),
                'contact_email' => $request->input('contact_email'),
                'contact_phone' => $request->input('contact_phone'),
                'business_type' => $request->input('business_type'),
                'service_area' => json_encode($request->input('service_area')),
                'fleet_size' => $request->input('fleet_size'),
                'website' => $request->input('website'),
                'description' => $request->input('description'),
                'status' => 'pending',
                'applied_at' => date('c')
            ];

            $applicationId = $this->db->insert('provider_applications', $applicationData);

            return Response::created([
                'application_id' => $applicationId,
                'status' => 'pending',
                'message' => 'Application submitted successfully. We will review your application within 2-3 business days.'
            ], 'Provider application submitted successfully');

        } catch (\Exception $e) {
            return Response::error('Application submission failed: ' . $e->getMessage(), 500);
        }
    }

    /**
     * Get provider application status
     */
    public function getApplicationStatus(Request $request, $params)
    {
        $applicationId = $params[0] ?? null;

        if (!$applicationId) {
            return Response::error('Application ID is required', 400);
        }

        $application = $this->db->fetchOne("
            SELECT * FROM provider_applications
            WHERE id = ?
        ", [$applicationId]);

        if (!$application) {
            return Response::notFound('Application not found');
        }

        return Response::success([
            'application' => $application,
            'status' => $application['status'],
            'submitted_at' => $application['applied_at']
        ], 'Application status retrieved successfully');
    }

    /**
     * Provider dashboard (for approved providers)
     */
    public function dashboard(Request $request)
    {
        if (!isset($request->user)) {
            return Response::unauthorized('Authentication required');
        }

        $userId = $request->user['id'];

        // Get provider information
        $provider = $this->db->fetchOne("
            SELECT tp.*, u.email, u.first_name, u.last_name
            FROM transport_providers tp
            JOIN users u ON tp.contact_user_id = u.id
            WHERE tp.contact_user_id = ? AND tp.is_active = true
        ", [$userId]);

        if (!$provider) {
            return Response::error('Provider account not found or inactive', 404);
        }

        // Get provider statistics
        $stats = $this->getProviderStats($provider['id']);

        return Response::success([
            'provider' => $provider,
            'stats' => $stats
        ], 'Provider dashboard retrieved successfully');
    }

    /**
     * Get provider statistics
     */
    private function getProviderStats($providerId)
    {
        return [
            'total_routes' => $this->db->fetchValue("SELECT COUNT(*) FROM routes WHERE provider_id = ?", [$providerId]),
            'active_routes' => $this->db->fetchValue("SELECT COUNT(*) FROM routes WHERE provider_id = ? AND is_active = true", [$providerId]),
            'total_trips' => $this->db->fetchValue("
                SELECT COUNT(*) FROM trips t
                JOIN routes r ON t.route_id = r.id
                WHERE r.provider_id = ?
            ", [$providerId]),
            'completed_trips' => $this->db->fetchValue("
                SELECT COUNT(*) FROM trips t
                JOIN routes r ON t.route_id = r.id
                WHERE r.provider_id = ? AND t.status = 'completed'
            ", [$providerId]),
            'total_revenue' => $this->db->fetchValue("
                SELECT COALESCE(SUM(t.fare_amount), 0) FROM trips t
                JOIN routes r ON t.route_id = r.id
                WHERE r.provider_id = ? AND t.status = 'completed'
            ", [$providerId]),
            'active_vehicles' => $this->db->fetchValue("SELECT COUNT(*) FROM vehicles WHERE provider_id = ? AND is_active = true", [$providerId])
        ];
    }

    /**
     * Create/update route
     */
    public function createRoute(Request $request)
    {
        if (!isset($request->user)) {
            return Response::unauthorized('Authentication required');
        }

        $userId = $request->user['id'];

        // Get provider
        $provider = $this->db->fetchOne("
            SELECT * FROM transport_providers
            WHERE contact_user_id = ? AND is_active = true
        ", [$userId]);

        if (!$provider) {
            return Response::error('Provider account not found or inactive', 404);
        }

        // Validate input
        $validation = $request->validate([
            'route_code' => 'required|min:1|max:20',
            'name' => 'required|min:2|max:255',
            'description' => 'max:1000',
            'start_location' => 'required',
            'end_location' => 'required',
            'distance_km' => 'required|numeric|min:0',
            'estimated_duration_minutes' => 'required|numeric|min:1',
            'schedule' => 'json',
            'fare_zones' => 'json'
        ]);

        if (!$validation) {
            return Response::validationError($request->errors());
        }

        try {
            $routeData = [
                'provider_id' => $provider['id'],
                'route_code' => $request->input('route_code'),
                'name' => $request->input('name'),
                'description' => $request->input('description'),
                'start_location' => $request->input('start_location'),
                'end_location' => $request->input('end_location'),
                'distance_km' => $request->input('distance_km'),
                'estimated_duration_minutes' => $request->input('estimated_duration_minutes'),
                'schedule' => $request->input('schedule'),
                'fare_zones' => $request->input('fare_zones'),
                'is_active' => true
            ];

            $routeId = $this->db->insert('routes', $routeData);

            return Response::created([
                'route_id' => $routeId,
                'route' => $routeData
            ], 'Route created successfully');

        } catch (\Exception $e) {
            return Response::error('Route creation failed: ' . $e->getMessage(), 500);
        }
    }

    /**
     * Update route
     */
    public function updateRoute(Request $request, $params)
    {
        if (!isset($request->user)) {
            return Response::unauthorized('Authentication required');
        }

        $routeId = $params[0] ?? null;
        $userId = $request->user['id'];

        if (!$routeId) {
            return Response::error('Route ID is required', 400);
        }

        // Verify route ownership
        $route = $this->db->fetchOne("
            SELECT r.* FROM routes r
            JOIN transport_providers tp ON r.provider_id = tp.id
            WHERE r.id = ? AND tp.contact_user_id = ?
        ", [$routeId, $userId]);

        if (!$route) {
            return Response::notFound('Route not found or access denied');
        }

        // Validate input
        $validation = $request->validate([
            'name' => 'min:2|max:255',
            'description' => 'max:1000',
            'start_location' => 'required',
            'end_location' => 'required',
            'distance_km' => 'numeric|min:0',
            'estimated_duration_minutes' => 'numeric|min:1',
            'schedule' => 'json',
            'fare_zones' => 'json',
            'is_active' => 'boolean'
        ]);

        if (!$validation) {
            return Response::validationError($request->errors());
        }

        try {
            $updateData = array_filter([
                'name' => $request->input('name'),
                'description' => $request->input('description'),
                'start_location' => $request->input('start_location'),
                'end_location' => $request->input('end_location'),
                'distance_km' => $request->input('distance_km'),
                'estimated_duration_minutes' => $request->input('estimated_duration_minutes'),
                'schedule' => $request->input('schedule'),
                'fare_zones' => $request->input('fare_zones'),
                'is_active' => $request->input('is_active')
            ]);

            if (empty($updateData)) {
                return Response::error('No valid fields to update', 400);
            }

            $this->db->update('routes', $updateData, 'id = ?', [$routeId]);

            return Response::success([], 'Route updated successfully');

        } catch (\Exception $e) {
            return Response::error('Route update failed: ' . $e->getMessage(), 500);
        }
    }

    /**
     * Get provider routes
     */
    public function getRoutes(Request $request)
    {
        if (!isset($request->user)) {
            return Response::unauthorized('Authentication required');
        }

        $userId = $request->user['id'];

        // Get provider
        $provider = $this->db->fetchOne("
            SELECT * FROM transport_providers
            WHERE contact_user_id = ? AND is_active = true
        ", [$userId]);

        if (!$provider) {
            return Response::error('Provider account not found or inactive', 404);
        }

        $routes = $this->db->fetchAll("
            SELECT * FROM routes
            WHERE provider_id = ?
            ORDER BY created_at DESC
        ", [$provider['id']]);

        return Response::success([
            'routes' => $routes,
            'count' => count($routes)
        ], 'Routes retrieved successfully');
    }

    /**
     * Register vehicle
     */
    public function registerVehicle(Request $request)
    {
        if (!isset($request->user)) {
            return Response::unauthorized('Authentication required');
        }

        $userId = $request->user['id'];

        // Get provider
        $provider = $this->db->fetchOne("
            SELECT * FROM transport_providers
            WHERE contact_user_id = ? AND is_active = true
        ", [$userId]);

        if (!$provider) {
            return Response::error('Provider account not found or inactive', 404);
        }

        // Validate input
        $validation = $request->validate([
            'vehicle_number' => 'required|min:1|max:50',
            'license_plate' => 'required|min:1|max:20',
            'vehicle_type' => 'required|in:bus,train,ferry,taxi,van,other',
            'capacity' => 'required|numeric|min:1',
            'route_id' => 'numeric'
        ]);

        if (!$validation) {
            return Response::validationError($request->errors());
        }

        try {
            $vehicleData = [
                'provider_id' => $provider['id'],
                'vehicle_number' => $request->input('vehicle_number'),
                'license_plate' => $request->input('license_plate'),
                'vehicle_type' => $request->input('vehicle_type'),
                'capacity' => $request->input('capacity'),
                'route_id' => $request->input('route_id'),
                'is_active' => true
            ];

            $vehicleId = $this->db->insert('vehicles', $vehicleData);

            return Response::created([
                'vehicle_id' => $vehicleId,
                'vehicle' => $vehicleData
            ], 'Vehicle registered successfully');

        } catch (\Exception $e) {
            return Response::error('Vehicle registration failed: ' . $e->getMessage(), 500);
        }
    }

    /**
     * Update vehicle location (real-time tracking)
     */
    public function updateVehicleLocation(Request $request)
    {
        if (!isset($request->user)) {
            return Response::unauthorized('Authentication required');
        }

        $userId = $request->user['id'];

        // Validate input
        $validation = $request->validate([
            'vehicle_id' => 'required', // vehicles.id is a UUID
            'location' => 'required',
            'speed' => 'numeric',
            'heading' => 'numeric',
            'status' => 'in:active,inactive,maintenance,out_of_service'
        ]);

        if (!$validation) {
            return Response::validationError($request->errors());
        }

        $vehicleId = $request->input('vehicle_id');

        // Verify vehicle ownership
        $vehicle = $this->db->fetchOne("
            SELECT v.* FROM vehicles v
            JOIN transport_providers tp ON v.provider_id = tp.id
            WHERE v.id = ? AND tp.contact_user_id = ?
        ", [$vehicleId, $userId]);

        if (!$vehicle) {
            return Response::notFound('Vehicle not found or access denied');
        }

        try {
            $locationData = [
                'vehicle_id' => $vehicleId,
                'location' => json_encode($request->input('location')),
                'speed' => $request->input('speed'),
                'heading' => $request->input('heading'),
                'status' => $request->input('status', 'active'),
                'recorded_at' => date('c')
            ];

            $locationId = $this->db->insert('vehicle_locations', $locationData);

            // Update vehicle status
            if ($request->has('status')) {
                $this->db->update('vehicles',
                    ['status' => $request->input('status')],
                    'id = ?',
                    [$vehicleId]
                );
            }

            return Response::success([
                'location_id' => $locationId,
                'vehicle_id' => $vehicleId
            ], 'Vehicle location updated successfully');

        } catch (\Exception $e) {
            return Response::error('Location update failed: ' . $e->getMessage(), 500);
        }
    }

    /**
     * Get vehicle locations
     */
    public function getVehicleLocations(Request $request, $params)
    {
        if (!isset($request->user)) {
            return Response::unauthorized('Authentication required');
        }

        $vehicleId = $params[0] ?? null;
        $userId = $request->user['id'];

        if (!$vehicleId) {
            return Response::error('Vehicle ID is required', 400);
        }

        // Verify vehicle ownership
        $vehicle = $this->db->fetchOne("
            SELECT v.* FROM vehicles v
            JOIN transport_providers tp ON v.provider_id = tp.id
            WHERE v.id = ? AND tp.contact_user_id = ?
        ", [$vehicleId, $userId]);

        if (!$vehicle) {
            return Response::notFound('Vehicle not found or access denied');
        }

        $limit = (int) $request->getQueryParam('limit', 100);
        $locations = $this->db->fetchAll("
            SELECT * FROM vehicle_locations
            WHERE vehicle_id = ?
            ORDER BY recorded_at DESC
            LIMIT ?
        ", [$vehicleId, $limit]);

        return Response::success([
            'vehicle_id' => $vehicleId,
            'locations' => $locations,
            'count' => count($locations)
        ], 'Vehicle locations retrieved successfully');
    }

    /**
     * Sync trip data from provider system
     */
    public function syncTrips(Request $request)
    {
        if (!isset($request->user)) {
            return Response::unauthorized('Authentication required');
        }

        $userId = $request->user['id'];

        // Get provider
        $provider = $this->db->fetchOne("
            SELECT * FROM transport_providers
            WHERE contact_user_id = ? AND is_active = true
        ", [$userId]);

        if (!$provider) {
            return Response::error('Provider account not found or inactive', 404);
        }

        // Validate input
        $validation = $request->validate([
            'trips' => 'required'
        ]);

        if (!$validation) {
            return Response::validationError($request->errors());
        }

        $trips = $request->input('trips');
        $synced = 0;
        $errors = [];

        foreach ($trips as $tripData) {
            try {
                // Validate trip data
                if (!isset($tripData['external_id']) || !isset($tripData['route_id'])) {
                    $errors[] = 'Missing required fields for trip: ' . json_encode($tripData);
                    continue;
                }

                // Check if trip already exists
                $existingTrip = $this->db->fetchOne("
                    SELECT id FROM trips
                    WHERE external_trip_id = ? AND route_id IN (
                        SELECT id FROM routes WHERE provider_id = ?
                    )
                ", [$tripData['external_id'], $provider['id']]);

                if ($existingTrip) {
                    // Update existing trip
                    $updateData = [
                        'start_time' => $tripData['start_time'] ?? null,
                        'end_time' => $tripData['end_time'] ?? null,
                        'status' => $tripData['status'] ?? 'completed',
                        'passenger_count' => $tripData['passenger_count'] ?? 1,
                        'updated_at' => date('c')
                    ];

                    $this->db->update('trips', $updateData, 'id = ?', [$existingTrip['id']]);
                } else {
                    // Create new trip
                    $newTripData = [
                        'external_trip_id' => $tripData['external_id'],
                        'route_id' => $tripData['route_id'],
                        'start_time' => $tripData['start_time'] ?? date('c'),
                        'end_time' => $tripData['end_time'] ?? null,
                        'status' => $tripData['status'] ?? 'completed',
                        'passenger_count' => $tripData['passenger_count'] ?? 1,
                        'created_at' => date('c')
                    ];

                    $this->db->insert('trips', $newTripData);
                }

                $synced++;

            } catch (\Exception $e) {
                $errors[] = 'Failed to sync trip ' . ($tripData['external_id'] ?? 'unknown') . ': ' . $e->getMessage();
            }
        }

        return Response::success([
            'synced' => $synced,
            'errors' => $errors,
            'total_processed' => count($trips)
        ], 'Trip synchronization completed');
    }

    /**
     * Get provider analytics
     */
    public function getAnalytics(Request $request)
    {
        if (!isset($request->user)) {
            return Response::unauthorized('Authentication required');
        }

        $userId = $request->user['id'];

        // Get provider
        $provider = $this->db->fetchOne("
            SELECT * FROM transport_providers
            WHERE contact_user_id = ? AND is_active = true
        ", [$userId]);

        if (!$provider) {
            return Response::error('Provider account not found or inactive', 404);
        }

        $dateFrom = $request->getQueryParam('from');
        $dateTo = $request->getQueryParam('to');

        $analytics = [
            'revenue' => $this->getRevenueAnalytics($provider['id'], $dateFrom, $dateTo),
            'ridership' => $this->getRidershipAnalytics($provider['id'], $dateFrom, $dateTo),
            'performance' => $this->getPerformanceAnalytics($provider['id'], $dateFrom, $dateTo),
            'routes' => $this->getRouteAnalytics($provider['id'], $dateFrom, $dateTo)
        ];

        return Response::success($analytics, 'Provider analytics retrieved successfully');
    }

    /**
     * Get revenue analytics
     */
    private function getRevenueAnalytics($providerId, $dateFrom, $dateTo)
    {
        $params = [$providerId];
        $whereClause = "r.provider_id = ? AND t.status = 'completed'";

        if ($dateFrom) {
            $whereClause .= " AND t.start_time >= ?";
            $params[] = $dateFrom;
        }

        if ($dateTo) {
            $whereClause .= " AND t.start_time <= ?";
            $params[] = $dateTo;
        }

        return $this->db->fetchOne("
            SELECT
                COUNT(*) as total_trips,
                SUM(t.fare_amount) as total_revenue,
                AVG(t.fare_amount) as avg_fare,
                SUM(t.distance_km) as total_distance
            FROM trips t
            JOIN routes r ON t.route_id = r.id
            WHERE {$whereClause}
        ", $params);
    }

    /**
     * Get ridership analytics
     */
    private function getRidershipAnalytics($providerId, $dateFrom, $dateTo)
    {
        $params = [$providerId];
        $whereClause = "r.provider_id = ?";

        if ($dateFrom) {
            $whereClause .= " AND t.start_time >= ?";
            $params[] = $dateFrom;
        }

        if ($dateTo) {
            $whereClause .= " AND t.start_time <= ?";
            $params[] = $dateTo;
        }

        return $this->db->fetchAll("
            SELECT
                DATE(t.start_time) as date,
                COUNT(*) as trips,
                SUM(t.passenger_count) as passengers
            FROM trips t
            JOIN routes r ON t.route_id = r.id
            WHERE {$whereClause}
            GROUP BY DATE(t.start_time)
            ORDER BY date DESC
            LIMIT 30
        ", $params);
    }

    /**
     * Get performance analytics
     */
    private function getPerformanceAnalytics($providerId, $dateFrom, $dateTo)
    {
        $params = [$providerId];
        $whereClause = "r.provider_id = ? AND t.status = 'completed'";

        if ($dateFrom) {
            $whereClause .= " AND t.start_time >= ?";
            $params[] = $dateFrom;
        }

        if ($dateTo) {
            $whereClause .= " AND t.start_time <= ?";
            $params[] = $dateTo;
        }

        return $this->db->fetchOne("
            SELECT
                AVG(EXTRACT(EPOCH FROM (t.end_time - t.start_time))/60) as avg_trip_duration,
                AVG(t.distance_km / (EXTRACT(EPOCH FROM (t.end_time - t.start_time))/3600)) as avg_speed,
                COUNT(CASE WHEN t.end_time > r.estimated_duration_minutes * INTERVAL '1 minute' + t.start_time THEN 1 END) as delayed_trips
            FROM trips t
            JOIN routes r ON t.route_id = r.id
            WHERE {$whereClause}
        ", $params);
    }

    /**
     * Get route analytics
     */
    private function getRouteAnalytics($providerId, $dateFrom, $dateTo)
    {
        $params = [$providerId];
        $whereClause = "r.provider_id = ?";

        if ($dateFrom) {
            $whereClause .= " AND t.start_time >= ?";
            $params[] = $dateFrom;
        }

        if ($dateTo) {
            $whereClause .= " AND t.start_time <= ?";
            $params[] = $dateTo;
        }

        return $this->db->fetchAll("
            SELECT
                r.id,
                r.name,
                r.route_code,
                COUNT(t.id) as trips,
                SUM(t.fare_amount) as revenue,
                AVG(t.fare_amount) as avg_fare
            FROM routes r
            LEFT JOIN trips t ON r.id = t.route_id AND t.status = 'completed'
            WHERE {$whereClause}
            GROUP BY r.id, r.name, r.route_code
            ORDER BY revenue DESC
        ", $params);
    }
}
?>
