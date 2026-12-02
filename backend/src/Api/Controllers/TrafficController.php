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
        try {
            $query = $request->getQuery();
            $bounds = $query['bounds'] ?? null; // Format: "lng1,lat1,lng2,lat2"
            $severity = $query['severity'] ?? null;
            $type = $query['type'] ?? null;
            $activeOnly = $query['active_only'] ?? true;

            $incidents = TrafficIncident::getByCity($cityId, [
                'bounds' => $bounds,
                'severity' => $severity,
                'type' => $type,
                'active_only' => $activeOnly
            ]);

            return Response::json([
                'success' => true,
                'data' => $incidents->toArray(),
                'count' => $incidents->count()
            ]);
        } catch (\Exception $e) {
            return Response::json([
                'success' => false,
                'error' => 'Failed to retrieve traffic incidents',
                'message' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * Get traffic flow data for a city
     */
    public function getFlowData(Request $request, $cityId)
    {
        try {
            $query = $request->getQuery();
            $bounds = $query['bounds'] ?? null;
            $minSpeed = $query['min_speed'] ?? null;
            $maxCongestion = $query['max_congestion'] ?? null;

            $flowData = TrafficFlowData::getByCity($cityId, [
                'bounds' => $bounds,
                'min_speed' => $minSpeed,
                'max_congestion' => $maxCongestion
            ]);

            return Response::json([
                'success' => true,
                'data' => $flowData->toArray(),
                'count' => $flowData->count()
            ]);
        } catch (\Exception $e) {
            return Response::json([
                'success' => false,
                'error' => 'Failed to retrieve traffic flow data',
                'message' => $e->getMessage()
            ], 500);
        }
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

            // Route planning is not implemented yet. Say so with 501; calling the missing method
            // throws an Error that the Exception handler below does not catch.
            if (!method_exists(TrafficAwareRoute::class, 'findOptimalRoutes')) {
                return Response::json([
                    'success' => false,
                    'error' => 'Traffic-aware route planning is not implemented yet'
                ], 501);
            }

            $routes = TrafficAwareRoute::findOptimalRoutes(
                $cityId,
                $originLat,
                $originLng,
                $destinationLat,
                $destinationLng
            );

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
        try {
            $query = $request->getQuery();
            $hours = (int) ($query['hours'] ?? 2);
            $roadSegment = $query['road_segment'] ?? null;

            $predictions = TrafficPrediction::getByCity($cityId, [
                'hours' => $hours,
                'road_segment' => $roadSegment
            ]);

            return Response::json([
                'success' => true,
                'data' => $predictions->toArray(),
                'count' => $predictions->count()
            ]);
        } catch (\Exception $e) {
            return Response::json([
                'success' => false,
                'error' => 'Failed to retrieve traffic predictions',
                'message' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * Get traffic analytics
     */
    public function getAnalytics(Request $request, $cityId)
    {
        try {
            $query = $request->getQuery();
            $dateFrom = $query['date_from'] ?? null;
            $dateTo = $query['date_to'] ?? null;

            $analytics = TrafficAnalytics::getByCity($cityId, [
                'date_from' => $dateFrom,
                'date_to' => $dateTo
            ]);

            return Response::json([
                'success' => true,
                'data' => $analytics->toArray(),
                'count' => $analytics->count()
            ]);
        } catch (\Exception $e) {
            return Response::json([
                'success' => false,
                'error' => 'Failed to retrieve traffic analytics',
                'message' => $e->getMessage()
            ], 500);
        }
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

            $source = TrafficDataSource::find($sourceId);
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
        try {
            $query = $request->getQuery();
            $threshold = (float) ($query['threshold'] ?? 0.7);
            $limit = (int) ($query['limit'] ?? 10);

            $hotspots = TrafficFlowData::getCongestionHotspots($cityId, $threshold, $limit);

            return Response::json([
                'success' => true,
                'data' => $hotspots,
                'count' => count($hotspots)
            ]);
        } catch (\Exception $e) {
            return Response::json([
                'success' => false,
                'error' => 'Failed to retrieve congestion hotspots',
                'message' => $e->getMessage()
            ], 500);
        }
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
