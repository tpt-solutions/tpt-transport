<?php

namespace TPT\Api\Controllers;

use TPT\Core\Request;
use TPT\Core\Response;
use Models\TrafficDataSource;
use Models\TrafficIncident;
use Models\TrafficFlowData;
use Models\TrafficAwareRoute;
use Models\CityTrafficConfig;
use Models\TrafficPrediction;
use Models\TrafficAnalytics;
use TPT\Core\Validator;

class TrafficController
{
    private $validator;

    public function __construct()
    {
        $this->validator = new Validator();
    }

    /**
     * Get traffic incidents for a city
     */
    public function getIncidents(Request $request, $cityId)
    {
        // Traffic data queries are not implemented: no ingestion populates these tables yet and the
        // models have no query methods. Answer 501 until they exist (see todo.md).
        return Response::json(['success' => false, 'error' => 'Traffic incidents is not implemented yet'], 501);
    }

    /**
     * Get traffic flow data for a city
     */
    public function getFlowData(Request $request, $cityId)
    {
        // Traffic data queries are not implemented: no ingestion populates these tables yet and the
        // models have no query methods. Answer 501 until they exist (see todo.md).
        return Response::json(['success' => false, 'error' => 'Traffic flow data is not implemented yet'], 501);
    }

    /**
     * Get traffic-aware routes
     */
    public function getRoutes(Request $request, $cityId)
    {
        try {
            $query = $request->getQuery();
            $originLat = $query['origin_lat'] ?? null;
            $originLng = $query['origin_lng'] ?? null;
            $destinationLat = $query['destination_lat'] ?? null;
            $destinationLng = $query['destination_lng'] ?? null;

            if (!$originLat || !$originLng || !$destinationLat || !$destinationLng) {
                return Response::json([
                    'success' => false,
                    'error' => 'Origin and destination coordinates are required'
                ], 422);
            }

            // Coordinates must be numbers on the globe; anything else is a bad request
            $points = ['origin_lat' => [$originLat, 90], 'origin_lng' => [$originLng, 180],
                       'destination_lat' => [$destinationLat, 90], 'destination_lng' => [$destinationLng, 180]];
            foreach ($points as $name => [$value, $limit]) {
                if (!is_numeric($value) || abs((float) $value) > $limit) {
                    return Response::json([
                        'success' => false,
                        'error' => "{$name} must be a number between -{$limit} and {$limit}"
                    ], 422);
                }
            }

            // The city must exist. cities.id is a UUID, so reject other shapes before querying.
            if (!preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', (string) $cityId)
                || !\TPT\Core\Database::getInstance()->fetchOne('SELECT id FROM cities WHERE id = ?', [$cityId])) {
                return Response::json(['success' => false, 'error' => 'City not found'], 404);
            }

            $routes = TrafficAwareRoute::findOptimalRoutes(
                $cityId,
                $originLat,
                $originLng,
                $destinationLat,
                $destinationLng
            );

            // Where enough devices agree on this journey's speed, use the observed speed for the ETA.
            // Otherwise keep the distance-based estimate. Either way the source is stated.
            $mode = $query['transport_mode'] ?? 'bus';
            if (!in_array($mode, \TPT\Core\CrowdsourcedEta::MODES, true)) {
                return Response::json(['success' => false, 'error' => 'transport_mode is not recognised'], 422);
            }
            $db = \TPT\Core\Database::getInstance();
            foreach ($routes as $i => $route) {
                $routes[$i]['source'] = 'estimate';
                $observed = \TPT\Core\CrowdsourcedEta::observedSpeed(
                    $db, (float) $originLat, (float) $originLng, (float) $destinationLat, (float) $destinationLng, $mode
                );
                if ($observed !== null && (float) $route['distance_km'] > 0) {
                    $routes[$i]['estimated_duration_minutes'] = round((float) $route['distance_km'] / $observed['speed_kmh'] * 60, 1);
                    $routes[$i]['is_estimate'] = false;
                    $routes[$i]['source'] = 'crowdsourced_observed';
                    $routes[$i]['observed'] = $observed + ['transport_mode' => $mode];
                }
            }

            return Response::json([
                'success' => true,
                'data' => $routes,
                'count' => count($routes)
            ]);
        } catch (\Exception $e) {
            return Response::json([
                'success' => false,
                'error' => 'Failed to retrieve traffic-aware routes',
                'message' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * Get traffic predictions
     */
    public function getPredictions(Request $request, $cityId)
    {
        // Traffic data queries are not implemented: no ingestion populates these tables yet and the
        // models have no query methods. Answer 501 until they exist (see todo.md).
        return Response::json(['success' => false, 'error' => 'Traffic predictions is not implemented yet'], 501);
    }

    /**
     * Get traffic analytics
     */
    public function getAnalytics(Request $request, $cityId)
    {
        // Traffic data queries are not implemented: no ingestion populates these tables yet and the
        // models have no query methods. Answer 501 until they exist (see todo.md).
        return Response::json(['success' => false, 'error' => 'Traffic analytics is not implemented yet'], 501);
    }

    /**
     * Report traffic incident
     */
    public function reportIncident(Request $request, $cityId)
    {
        try {
            $data = $request->getBody();

            $validationRules = [
                'incident_type' => 'required|string|max:50',
                'latitude' => 'required|numeric|between:-90,90',
                'longitude' => 'required|numeric|between:-180,180',
                'description' => 'required|string|max:1000',
                'severity' => 'in:minor,moderate,major,critical'
            ];

            if (!$this->validator->validate($data, $validationRules)) {
                $errors = $this->validator->getErrors();
                return Response::json([
                    'success' => false,
                    'error' => 'Validation failed',
                    'errors' => $errors
                ], 422);
            }

            $incident = TrafficIncident::createFromReport($cityId, $data, $request->getUserId());

            return Response::json([
                'success' => true,
                'data' => $incident->toArray(),
                'message' => 'Traffic incident reported successfully'
            ], 201);
        } catch (\Exception $e) {
            return Response::json([
                'success' => false,
                'error' => 'Failed to report traffic incident',
                'message' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * Update traffic data source
     */
    public function updateDataSource(Request $request, $sourceId)
    {
        try {
            $data = $request->getBody();

            $source = (new TrafficDataSource())->find($sourceId);
            if (!$source) {
                return Response::json([
                    'success' => false,
                    'error' => 'Traffic data source not found'
                ], 404);
            }

            $source->update($data);

            return Response::json([
                'success' => true,
                'data' => $source->toArray(),
                'message' => 'Traffic data source updated successfully'
            ]);
        } catch (\Exception $e) {
            return Response::json([
                'success' => false,
                'error' => 'Failed to update traffic data source',
                'message' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * Get congestion hotspots
     */
    public function getCongestionHotspots(Request $request, $cityId)
    {
        // Traffic data queries are not implemented: no ingestion populates these tables yet and the
        // models have no query methods. Answer 501 until they exist (see todo.md).
        return Response::json(['success' => false, 'error' => 'Congestion hotspots is not implemented yet'], 501);
    }

    /**
     * Get traffic status for route planning
     */
    public function getRouteStatus(Request $request, $cityId)
    {
        try {
            $query = $request->getQuery();
            $routeId = $query['route_id'] ?? null;

            if (!$routeId) {
                return Response::json([
                    'success' => false,
                    'error' => 'Route ID is required'
                ], 422);
            }

            $status = TrafficAwareRoute::getRouteStatus($cityId, $routeId);

            return Response::json([
                'success' => true,
                'data' => $status
            ]);
        } catch (\Exception $e) {
            return Response::json([
                'success' => false,
                'error' => 'Failed to retrieve route status',
                'message' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * Bulk update traffic data
     */
    public function bulkUpdateTrafficData(Request $request, $cityId)
    {
        try {
            $data = $request->getBody();
            $incidents = $data['incidents'] ?? [];
            $flowData = $data['flow_data'] ?? [];

            $results = [
                'incidents_processed' => 0,
                'flow_data_processed' => 0,
                'errors' => []
            ];

            // Process incidents
            foreach ($incidents as $incidentData) {
                try {
                    TrafficIncident::createOrUpdateFromApi($cityId, $incidentData);
                    $results['incidents_processed']++;
                } catch (\Exception $e) {
                    $results['errors'][] = [
                        'type' => 'incident',
                        'data' => $incidentData,
                        'error' => $e->getMessage()
                    ];
                }
            }

            // Process flow data
            foreach ($flowData as $flowDataItem) {
                try {
                    TrafficFlowData::createOrUpdateFromApi($cityId, $flowDataItem);
                    $results['flow_data_processed']++;
                } catch (\Exception $e) {
                    $results['errors'][] = [
                        'type' => 'flow_data',
                        'data' => $flowDataItem,
                        'error' => $e->getMessage()
                    ];
                }
            }

            return Response::json([
                'success' => true,
                'data' => $results,
                'message' => 'Traffic data updated successfully'
            ]);
        } catch (\Exception $e) {
            return Response::json([
                'success' => false,
                'error' => 'Failed to update traffic data',
                'message' => $e->getMessage()
            ], 500);
        }
    }
}
