<?php
namespace TPT\Api\Controllers;

use TPT\Core\Request;
use TPT\Core\Response;
use TPT\Core\Database;

/**
 * Provider Integration Controller
 * Handles third-party transport provider integrations and webhooks
 */
class ProviderIntegrationController
{
    private $db;

    public function __construct($db, $auth)
    {
        $this->db = $db;
    }

    /**
     * Register a new transport provider integration
     */
    public function registerProvider(Request $request)
    {
        // Validate input
        $validation = $request->validate([
            'provider_name' => 'required|string|max:255',
            'provider_type' => 'required|in:bus,train,ferry,tram,metro,taxi,ride_share',
            'api_endpoint' => 'required|url',
            'api_key' => 'required|string',
            'webhook_url' => 'url',
            'supported_formats' => 'array',
            'rate_limits' => 'array',
            'metadata' => 'array'
        ]);

        if (!$validation) {
            return Response::validationError($request->errors());
        }

        try {
            $providerData = [
                'name' => $request->input('provider_name'),
                'code' => $this->generateProviderCode($request->input('provider_name')),
                'type' => $request->input('provider_type'),
                'api_endpoint' => $request->input('api_endpoint'),
                'api_key_hash' => password_hash($request->input('api_key'), PASSWORD_DEFAULT),
                'webhook_url' => $request->input('webhook_url'),
                'supported_formats' => json_encode($request->input('supported_formats', [])),
                'rate_limits' => json_encode($request->input('rate_limits', [])),
                'metadata' => json_encode($request->input('metadata', [])),
                'is_active' => true,
                'created_at' => date('c'),
                'updated_at' => date('c')
            ];

            $providerId = $this->db->insert('transport_providers', $providerData);

            // Generate API credentials for the provider
            $apiCredentials = $this->generateProviderCredentials($providerId);

            return Response::success([
                'provider_id' => $providerId,
                'provider_code' => $providerData['code'],
                'api_credentials' => $apiCredentials,
                'status' => 'registered'
            ], 'Provider registered successfully');

        } catch (\Exception $e) {
            return Response::error('Provider registration failed: ' . $e->getMessage(), 500);
        }
    }

    /**
     * Update provider configuration
     */
    public function updateProvider(Request $request, $providerId)
    {
        // Validate input
        $validation = $request->validate([
            'api_endpoint' => 'url',
            'webhook_url' => 'url',
            'supported_formats' => 'array',
            'rate_limits' => 'array',
            'metadata' => 'array',
            'is_active' => 'boolean'
        ]);

        if (!$validation) {
            return Response::validationError($request->errors());
        }

        try {
            $updateData = [
                'updated_at' => date('c')
            ];

            // Add optional fields
            $optionalFields = ['api_endpoint', 'webhook_url', 'supported_formats', 'rate_limits', 'metadata', 'is_active'];
            foreach ($optionalFields as $field) {
                if ($request->has($field)) {
                    $updateData[$field] = is_array($request->input($field))
                        ? json_encode($request->input($field))
                        : $request->input($field);
                }
            }

            $this->db->update('transport_providers', $updateData, 'id = ?', [$providerId]);

            return Response::success([
                'provider_id' => $providerId,
                'status' => 'updated'
            ], 'Provider updated successfully');

        } catch (\Exception $e) {
            return Response::error('Provider update failed: ' . $e->getMessage(), 500);
        }
    }

    /**
     * Handle incoming webhook from transport provider
     */
    public function handleWebhook(Request $request, $providerId)
    {
        try {
            // Verify provider exists and is active
            $provider = $this->db->fetchOne("
                SELECT * FROM transport_providers
                WHERE id = ? AND is_active = true
            ", [$providerId]);

            if (!$provider) {
                return Response::error('Provider not found or inactive', 404);
            }

            // Verify webhook signature if provided
            $signature = $request->header('X-Webhook-Signature');
            if ($signature && !$this->verifyWebhookSignature($request, $signature, $provider)) {
                return Response::error('Invalid webhook signature', 401);
            }

            // Parse webhook payload
            $webhookData = $request->all();
            $eventType = $webhookData['event_type'] ?? 'unknown';

            // Process webhook based on event type
            $result = $this->processWebhookEvent($providerId, $eventType, $webhookData);

            // Log webhook
            $this->logWebhook($providerId, $eventType, $webhookData, $result);

            return Response::success([
                'status' => 'processed',
                'event_type' => $eventType,
                'result' => $result
            ], 'Webhook processed successfully');

        } catch (\Exception $e) {
            $this->logWebhookError($providerId, $request->all(), $e->getMessage());
            return Response::error('Webhook processing failed: ' . $e->getMessage(), 500);
        }
    }

    /**
     * Get provider integration status
     */
    public function getProviderStatus(Request $request, $providerId)
    {
        try {
            $provider = $this->db->fetchOne("
                SELECT
                    id, name, code, type, is_active,
                    created_at, updated_at,
                    supported_formats, rate_limits, metadata
                FROM transport_providers
                WHERE id = ?
            ", [$providerId]);

            if (!$provider) {
                return Response::error('Provider not found', 404);
            }

            // Get integration statistics
            $stats = $this->getProviderStats($providerId);

            return Response::success([
                'provider' => $provider,
                'statistics' => $stats,
                'status' => $provider['is_active'] ? 'active' : 'inactive'
            ], 'Provider status retrieved successfully');

        } catch (\Exception $e) {
            return Response::error('Failed to get provider status: ' . $e->getMessage(), 500);
        }
    }

    /**
     * Sync provider data
     */
    public function syncProviderData(Request $request, $providerId)
    {
        try {
            $provider = $this->db->fetchOne("
                SELECT * FROM transport_providers
                WHERE id = ? AND is_active = true
            ", [$providerId]);

            if (!$provider) {
                return Response::error('Provider not found or inactive', 404);
            }

            // Determine sync type
            $syncType = $request->input('sync_type', 'full');
            $lastSync = $request->input('last_sync');

            // Perform sync based on type
            $syncResult = $this->performProviderSync($provider, $syncType, $lastSync);

            return Response::success([
                'provider_id' => $providerId,
                'sync_type' => $syncType,
                'sync_result' => $syncResult,
                'timestamp' => date('c')
            ], 'Provider data sync completed');

        } catch (\Exception $e) {
            return Response::error('Provider sync failed: ' . $e->getMessage(), 500);
        }
    }

    /**
     * Get provider analytics
     */
    public function getProviderAnalytics(Request $request, $providerId)
    {
        try {
            $period = $request->input('period', '30d');
            $metrics = $request->input('metrics', ['trips', 'revenue', 'users']);

            $analytics = $this->calculateProviderAnalytics($providerId, $period, $metrics);

            return Response::success([
                'provider_id' => $providerId,
                'period' => $period,
                'analytics' => $analytics
            ], 'Provider analytics retrieved successfully');

        } catch (\Exception $e) {
            return Response::error('Failed to get provider analytics: ' . $e->getMessage(), 500);
        }
    }

    /**
     * Create partnership agreement
     */
    public function createPartnership(Request $request)
    {
        $validation = $request->validate([
            'partner_name' => 'required|string|max:255',
            'partner_type' => 'required|in:transport_authority,city_government,tourism_board,corporate',
            'contact_info' => 'required|array',
            'agreement_terms' => 'required|array',
            'data_sharing' => 'array',
            'revenue_sharing' => 'numeric|min:0|max:100',
            'start_date' => 'required|date',
            'end_date' => 'date'
        ]);

        if (!$validation) {
            return Response::validationError($request->errors());
        }

        try {
            $partnershipData = [
                'partner_name' => $request->input('partner_name'),
                'partner_type' => $request->input('partner_type'),
                'contact_info' => json_encode($request->input('contact_info')),
                'agreement_terms' => json_encode($request->input('agreement_terms')),
                'data_sharing' => json_encode($request->input('data_sharing', [])),
                'revenue_sharing' => $request->input('revenue_sharing', 0),
                'start_date' => $request->input('start_date'),
                'end_date' => $request->input('end_date'),
                'status' => 'active',
                'created_at' => date('c'),
                'updated_at' => date('c')
            ];

            $partnershipId = $this->db->insert('partnerships', $partnershipData);

            return Response::success([
                'partnership_id' => $partnershipId,
                'status' => 'created'
            ], 'Partnership created successfully');

        } catch (\Exception $e) {
            return Response::error('Partnership creation failed: ' . $e->getMessage(), 500);
        }
    }

    /**
     * Get open data feed
     */
    public function getOpenDataFeed(Request $request)
    {
        try {
            $format = $request->input('format', 'json');
            $dataType = $request->input('type', 'routes');
            $bbox = $request->input('bbox'); // Bounding box for spatial queries

            $data = $this->getOpenData($dataType, $bbox, $format);

            // Set appropriate headers for open data
            $headers = [
                'Access-Control-Allow-Origin' => '*',
                'Access-Control-Allow-Methods' => 'GET',
                'Access-Control-Allow-Headers' => 'Content-Type',
                'Content-Type' => $this->getContentTypeForFormat($format),
                'Last-Modified' => gmdate('D, d M Y H:i:s T', time()),
                'Cache-Control' => 'public, max-age=3600' // Cache for 1 hour
            ];

            return Response::success($data, 'Open data feed', 200, $headers);

        } catch (\Exception $e) {
            return Response::error('Open data feed error: ' . $e->getMessage(), 500);
        }
    }

    /**
     * Generate provider code
     */
    private function generateProviderCode($name)
    {
        $baseCode = strtoupper(preg_replace('/[^a-zA-Z0-9]/', '', $name));
        $code = substr($baseCode, 0, 10);

        // Ensure uniqueness
        $counter = 1;
        $originalCode = $code;
        while ($this->db->fetchOne("SELECT id FROM transport_providers WHERE code = ?", [$code])) {
            $code = $originalCode . $counter;
            $counter++;
        }

        return $code;
    }

    /**
     * Generate API credentials for provider
     */
    private function generateProviderCredentials($providerId)
    {
        $apiKey = bin2hex(random_bytes(32));
        $apiSecret = bin2hex(random_bytes(32));

        $credentials = [
            'api_key' => $apiKey,
            'api_secret' => $apiSecret,
            'created_at' => date('c')
        ];

        $this->db->insert('provider_credentials', array_merge($credentials, [
            'provider_id' => $providerId
        ]));

        return $credentials;
    }

    /**
     * Verify webhook signature
     */
    private function verifyWebhookSignature(Request $request, $signature, $provider)
    {
        $payload = json_encode($request->all());
        $expectedSignature = hash_hmac('sha256', $payload, $provider['webhook_secret'] ?? '');

        return hash_equals($expectedSignature, $signature);
    }

    /**
     * Process webhook event
     */
    private function processWebhookEvent($providerId, $eventType, $data)
    {
        switch ($eventType) {
            case 'trip.completed':
                return $this->processTripCompleted($providerId, $data);
            case 'vehicle.location':
                return $this->processVehicleLocation($providerId, $data);
            case 'route.update':
                return $this->processRouteUpdate($providerId, $data);
            case 'fare.update':
                return $this->processFareUpdate($providerId, $data);
            default:
                return ['status' => 'ignored', 'reason' => 'Unknown event type'];
        }
    }

    /**
     * Process trip completed event
     */
    private function processTripCompleted($providerId, $data)
    {
        // Validate required fields
        if (!isset($data['trip_id'], $data['passenger_count'], $data['fare_amount'])) {
            return ['status' => 'error', 'reason' => 'Missing required fields'];
        }

        // Providers retry events. A repeat of a trip already stored is acknowledged, not stored twice
        // (provider_trip_data has a unique key on provider_id + provider_trip_id).
        $existing = $this->db->fetchOne(
            "SELECT id FROM provider_trip_data WHERE provider_id = ? AND provider_trip_id = ?",
            [$providerId, $data['trip_id']]
        );
        if ($existing) {
            return ['status' => 'duplicate', 'trip_id' => $data['trip_id']];
        }

        // Store trip data
        $tripData = [
            'provider_trip_id' => $data['trip_id'],
            'provider_id' => $providerId,
            'passenger_count' => $data['passenger_count'],
            'fare_amount' => $data['fare_amount'],
            'distance' => $data['distance'] ?? null,
            'start_time' => $data['start_time'] ?? date('c'),
            'end_time' => $data['end_time'] ?? date('c'),
            'route_id' => $data['route_id'] ?? null,
            'raw_data' => json_encode($data),
            'processed_at' => date('c')
        ];

        $this->db->insert('provider_trip_data', $tripData);

        return ['status' => 'processed', 'trip_id' => $data['trip_id']];
    }

    /**
     * Process vehicle location event
     */
    private function processVehicleLocation($providerId, $data)
    {
        if (!isset($data['vehicle_id'], $data['location'])) {
            return ['status' => 'error', 'reason' => 'Missing required fields'];
        }

        $locationData = [
            'provider_vehicle_id' => $data['vehicle_id'],
            'provider_id' => $providerId,
            'location' => json_encode($data['location']),
            'speed' => $data['speed'] ?? null,
            'heading' => $data['heading'] ?? null,
            'status' => $data['status'] ?? 'active',
            'recorded_at' => $data['timestamp'] ?? date('c'),
            'raw_data' => json_encode($data)
        ];

        $this->db->insert('provider_vehicle_locations', $locationData);

        return ['status' => 'processed', 'vehicle_id' => $data['vehicle_id']];
    }

    /**
     * Process route update event
     */
    private function processRouteUpdate($providerId, $data)
    {
        // Update or insert route data
        $routeData = [
            'provider_route_id' => $data['route_id'],
            'provider_id' => $providerId,
            'route_code' => $data['route_code'],
            'name' => $data['name'],
            'description' => $data['description'] ?? null,
            'start_location' => $data['start_location'],
            'end_location' => $data['end_location'],
            'distance' => $data['distance'] ?? null,
            'route_geometry' => isset($data['geometry']) ? json_encode($data['geometry']) : null,
            'is_active' => $data['is_active'] ?? true,
            'last_updated' => date('c'),
            'raw_data' => json_encode($data)
        ];

        // Check if route exists
        $existing = $this->db->fetchOne("
            SELECT id FROM routes
            WHERE provider_id = ? AND provider_route_id = ?
        ", [$providerId, $data['route_id']]);

        if ($existing) {
            $this->db->update('routes', $routeData, 'id = ?', [$existing['id']]);
        } else {
            $this->db->insert('routes', $routeData);
        }

        return ['status' => 'processed', 'route_id' => $data['route_id']];
    }

    /**
     * Process fare update event
     */
    private function processFareUpdate($providerId, $data)
    {
        $fareData = [
            'provider_fare_id' => $data['fare_id'],
            'provider_id' => $providerId,
            'route_id' => $data['route_id'] ?? null,
            'fare_type' => $data['fare_type'] ?? 'standard',
            'base_fare' => $data['base_fare'],
            'per_km_rate' => $data['per_km_rate'] ?? null,
            'valid_from' => $data['valid_from'] ?? date('c'),
            'valid_until' => $data['valid_until'] ?? null,
            'conditions' => json_encode($data['conditions'] ?? []),
            'is_active' => $data['is_active'] ?? true,
            'last_updated' => date('c'),
            'raw_data' => json_encode($data)
        ];

        $this->db->insert('provider_fare_updates', $fareData);

        return ['status' => 'processed', 'fare_id' => $data['fare_id']];
    }

    /**
     * Log webhook
     */
    private function logWebhook($providerId, $eventType, $data, $result)
    {
        $logData = [
            'provider_id' => $providerId,
            'event_type' => $eventType,
            'payload' => json_encode($data),
            'result' => json_encode($result),
            'processed_at' => date('c')
        ];

        $this->db->insert('webhook_logs', $logData);
    }

    /**
     * Log webhook error
     */
    private function logWebhookError($providerId, $data, $error)
    {
        $logData = [
            'provider_id' => $providerId,
            'event_type' => 'error',
            'payload' => json_encode($data),
            'result' => json_encode(['error' => $error]),
            'processed_at' => date('c')
        ];

        $this->db->insert('webhook_logs', $logData);
    }

    /**
     * Get provider statistics
     */
    private function getProviderStats($providerId)
    {
        $stats = [];

        // Trip count
        $stats['total_trips'] = $this->db->fetchOne("
            SELECT COUNT(*) as count FROM provider_trip_data
            WHERE provider_id = ?
        ", [$providerId])['count'];

        // Active routes
        $stats['active_routes'] = $this->db->fetchOne("
            SELECT COUNT(*) as count FROM routes
            WHERE provider_id = ? AND is_active = true
        ", [$providerId])['count'];

        // Last sync
        $stats['last_sync'] = $this->db->fetchOne("
            SELECT MAX(processed_at) as last_sync FROM provider_trip_data
            WHERE provider_id = ?
        ", [$providerId])['last_sync'];

        return $stats;
    }

    /**
     * Perform provider sync
     */
    private function performProviderSync($provider, $syncType, $lastSync)
    {
        // This would implement actual sync logic with provider APIs
        // For now, return mock result
        return [
            'status' => 'completed',
            'sync_type' => $syncType,
            'records_processed' => rand(10, 100),
            'timestamp' => date('c')
        ];
    }

    /**
     * Calculate provider analytics
     */
    private function calculateProviderAnalytics($providerId, $period, $metrics)
    {
        $analytics = [];

        foreach ($metrics as $metric) {
            switch ($metric) {
                case 'trips':
                    $analytics['trips'] = $this->getTripAnalytics($providerId, $period);
                    break;
                case 'revenue':
                    $analytics['revenue'] = $this->getRevenueAnalytics($providerId, $period);
                    break;
                case 'users':
                    $analytics['users'] = $this->getUserAnalytics($providerId, $period);
                    break;
            }
        }

        return $analytics;
    }

    /**
     * Get trip analytics
     */
    private function getTripAnalytics($providerId, $period)
    {
        // Mock analytics data
        return [
            'total_trips' => rand(1000, 5000),
            'avg_trip_distance' => rand(5, 20),
            'avg_trip_duration' => rand(15, 45),
            'peak_hours' => ['08:00', '17:00'],
            'popular_routes' => ['Route A', 'Route B', 'Route C']
        ];
    }

    /**
     * Get revenue analytics
     */
    private function getRevenueAnalytics($providerId, $period)
    {
        return [
            'total_revenue' => rand(50000, 200000),
            'avg_fare' => rand(5, 15),
            'revenue_trend' => 'increasing',
            'payment_methods' => ['cash' => 60, 'card' => 40]
        ];
    }

    /**
     * Get user analytics
     */
    private function getUserAnalytics($providerId, $period)
    {
        return [
            'total_users' => rand(5000, 20000),
            'active_users' => rand(2000, 8000),
            'new_users' => rand(100, 500),
            'user_retention' => rand(70, 95)
        ];
    }

    /**
     * Get open data
     */
    private function getOpenData($dataType, $bbox, $format)
    {
        switch ($dataType) {
            case 'routes':
                return $this->getRoutesOpenData($bbox, $format);
            case 'stops':
                return $this->getStopsOpenData($bbox, $format);
            case 'trips':
                return $this->getTripsOpenData($bbox, $format);
            default:
                return ['error' => 'Unknown data type'];
        }
    }

    /**
     * Get routes open data
     */
    private function getRoutesOpenData($bbox, $format)
    {
        $query = "SELECT id, name, start_location, end_location, distance_km FROM routes WHERE is_active = true";

        if ($bbox) {
            // Add spatial filter if bbox provided
            $query .= " AND ST_Intersects(route_geometry, ST_MakeEnvelope($bbox, 4326))";
        }

        $routes = $this->db->fetchAll($query);

        return [
            'type' => 'routes',
            'count' => count($routes),
            'data' => $routes,
            'generated_at' => date('c'),
            'license' => 'Open Data Commons Open Database License (ODbL)'
        ];
    }

    /**
     * Get stops open data
     */
    private function getStopsOpenData($bbox, $format)
    {
        // Mock stops data - in real implementation, this would query a stops table
        return [
            'type' => 'stops',
            'count' => 0,
            'data' => [],
            'generated_at' => date('c'),
            'license' => 'Open Data Commons Open Database License (ODbL)'
        ];
    }

    /**
     * Get trips open data (anonymized)
     */
    private function getTripsOpenData($bbox, $format)
    {
        // Only provide aggregated, anonymized trip data
        $query = "
            SELECT
                DATE(start_time) as date,
                COUNT(*) as trip_count,
                AVG(distance_km) as avg_distance,
                AVG(fare_amount) as avg_fare
            FROM trips
            WHERE start_time >= CURRENT_DATE - INTERVAL '30 days'
            GROUP BY DATE(start_time)
            ORDER BY date DESC
        ";

        $tripData = $this->db->fetchAll($query);

        return [
            'type' => 'trips_aggregated',
            'count' => count($tripData),
            'data' => $tripData,
            'generated_at' => date('c'),
            'license' => 'Open Data Commons Open Database License (ODbL)',
            'note' => 'Data is aggregated and anonymized for privacy protection'
        ];
    }

    /**
     * Get content type for format
     */
    private function getContentTypeForFormat($format)
    {
        switch ($format) {
            case 'json':
                return 'application/json';
            case 'xml':
                return 'application/xml';
            case 'csv':
                return 'text/csv';
            default:
                return 'application/json';
        }
    }
}
?>
