<?php

namespace TPT\Api\Controllers;

use TPT\Core\Request;
use TPT\Core\Response;
use Models\City;
use Models\CityConfiguration;
use Models\CityFareScheme;
use Models\CityServiceArea;
use Models\CityTransportProvider;
use Models\CityRoute;
use Models\CityUserGroup;
use Models\CityOnboardingTemplate;
use Models\CityDeploymentStatus;
use TPT\Core\Validator;

class CityController
{
    private $validator;

    public function __construct()
    {
        $this->validator = new Validator();
    }

    /**
     * Get all cities
     */
    public function index(Request $request)
    {
        try {
            $cities = City::getActive();

            $result = [];
            foreach ($cities as $city) {
                $result[] = $this->formatCityResponse($city);
            }

            return Response::json([
                'success' => true,
                'data' => $result,
                'count' => count($result)
            ]);
        } catch (\Exception $e) {
            return Response::json([
                'success' => false,
                'error' => 'Failed to retrieve cities',
                'message' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * Get city by ID
     */
    public function show(Request $request, $id)
    {
        try {
            $city = City::findById($id);

            if (!$city) {
                return Response::json([
                    'success' => false,
                    'error' => 'City not found'
                ], 404);
            }

            return Response::json([
                'success' => true,
                'data' => $this->formatCityResponse($city, true)
            ]);
        } catch (\Exception $e) {
            return Response::json([
                'success' => false,
                'error' => 'Failed to retrieve city',
                'message' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * Create new city
     */
    public function store(Request $request)
    {
        try {
            $data = $request->getBody();
            $validationRules = [
                'name' => 'required|string|max:255',
                'code' => 'required|string|max:10|unique:cities,code',
                'country' => 'required|string|max:100',
                'state_province' => 'nullable|string|max:100',
                'timezone' => 'required|string|max:50',
                'currency' => 'required|string|size:3',
                'population' => 'nullable|integer|min:0',
                'area_sq_km' => 'nullable|numeric|min:0',
                'is_active' => 'boolean'
            ];

            if (!$this->validator->validate($data, $validationRules)) {
                $errors = $this->validator->getErrors();
                return Response::json([
                    'success' => false,
                    'error' => 'Validation failed',
                    'errors' => $errors
                ], 422);
            }

            $city = City::createCity($data);

            return Response::json([
                'success' => true,
                'data' => $this->formatCityResponse($city),
                'message' => 'City created successfully'
            ], 201);
        } catch (\Exception $e) {
            return Response::json([
                'success' => false,
                'error' => 'Failed to create city',
                'message' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * Update city
     */
    public function update(Request $request, $id)
    {
        try {
            $city = City::findById($id);

            if (!$city) {
                return Response::json([
                    'success' => false,
                    'error' => 'City not found'
                ], 404);
            }

            $data = $request->getBody();
            $validationRules = [
                'name' => 'required|string|max:255',
                'code' => 'required|string|max:10',
                'country' => 'required|string|max:100',
                'state_province' => 'nullable|string|max:100',
                'timezone' => 'required|string|max:50',
                'currency' => 'required|string|size:3',
                'population' => 'nullable|integer|min:0',
                'area_sq_km' => 'nullable|numeric|min:0',
                'is_active' => 'boolean'
            ];

            if (!$this->validator->validate($data, $validationRules)) {
                $errors = $this->validator->getErrors();
                return Response::json([
                    'success' => false,
                    'error' => 'Validation failed',
                    'errors' => $errors
                ], 422);
            }

            $city->updateCity($data);

            return Response::json([
                'success' => true,
                'data' => $this->formatCityResponse($city),
                'message' => 'City updated successfully'
            ]);
        } catch (\Exception $e) {
            return Response::json([
                'success' => false,
                'error' => 'Failed to update city',
                'message' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * Delete city (soft delete)
     */
    public function destroy(Request $request, $id)
    {
        try {
            $city = City::findById($id);

            if (!$city) {
                return Response::json([
                    'success' => false,
                    'error' => 'City not found'
                ], 404);
            }

            $city->deactivate();

            return Response::json([
                'success' => true,
                'message' => 'City deactivated successfully'
            ]);
        } catch (\Exception $e) {
            return Response::json([
                'success' => false,
                'error' => 'Failed to deactivate city',
                'message' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * Get city configurations
     */
    public function getConfigurations(Request $request, $id)
    {
        try {
            $city = City::findById($id);

            if (!$city) {
                return Response::json([
                    'success' => false,
                    'error' => 'City not found'
                ], 404);
            }

            $configs = CityConfiguration::getActiveByCity($id);

            return Response::json([
                'success' => true,
                'data' => $configs->toArray(),
                'count' => $configs->count()
            ]);
        } catch (\Exception $e) {
            return Response::json([
                'success' => false,
                'error' => 'Failed to retrieve city configurations',
                'message' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * Update city configurations
     */
    public function updateConfigurations(Request $request, $id)
    {
        try {
            $city = City::findById($id);

            if (!$city) {
                return Response::json([
                    'success' => false,
                    'error' => 'City not found'
                ], 404);
            }

            $data = $request->getBody();
            $configs = $data['configurations'] ?? [];

            $updated = CityConfiguration::bulkUpdate($id, $configs, $request->getUserId());

            return Response::json([
                'success' => true,
                'data' => [
                    'updated_keys' => $updated,
                    'count' => count($updated)
                ],
                'message' => 'City configurations updated successfully'
            ]);
        } catch (\Exception $e) {
            return Response::json([
                'success' => false,
                'error' => 'Failed to update city configurations',
                'message' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * Get city fare schemes
     */
    public function getFareSchemes(Request $request, $id)
    {
        try {
            $city = City::findById($id);

            if (!$city) {
                return Response::json([
                    'success' => false,
                    'error' => 'City not found'
                ], 404);
            }

            $schemes = $city->fareSchemes()->where('is_active', true)->get();

            return Response::json([
                'success' => true,
                'data' => $schemes->toArray(),
                'count' => $schemes->count()
            ]);
        } catch (\Exception $e) {
            return Response::json([
                'success' => false,
                'error' => 'Failed to retrieve city fare schemes',
                'message' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * Get city statistics
     */
    public function getStatistics(Request $request, $id)
    {
        try {
            $city = City::findById($id);

            if (!$city) {
                return Response::json([
                    'success' => false,
                    'error' => 'City not found'
                ], 404);
            }

            $stats = $city->getStatistics();

            return Response::json([
                'success' => true,
                'data' => $stats
            ]);
        } catch (\Exception $e) {
            return Response::json([
                'success' => false,
                'error' => 'Failed to retrieve city statistics',
                'message' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * Check if point is within city boundary
     */
    public function checkPoint(Request $request, $id)
    {
        try {
            $city = City::findById($id);

            if (!$city) {
                return Response::json([
                    'success' => false,
                    'error' => 'City not found'
                ], 404);
            }

            $data = $request->getBody();
            $longitude = $data['longitude'] ?? null;
            $latitude = $data['latitude'] ?? null;

            if ($longitude === null || $latitude === null) {
                return Response::json([
                    'success' => false,
                    'error' => 'Longitude and latitude are required'
                ], 422);
            }

            $isWithin = $city->containsPoint($longitude, $latitude);

            return Response::json([
                'success' => true,
                'data' => [
                    'is_within_city' => $isWithin,
                    'city_id' => $id,
                    'city_name' => $city->name,
                    'coordinates' => [
                        'longitude' => (float) $longitude,
                        'latitude' => (float) $latitude
                    ]
                ]
            ]);
        } catch (\Exception $e) {
            return Response::json([
                'success' => false,
                'error' => 'Failed to check point',
                'message' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * Get cities by country
     */
    public function getByCountry(Request $request)
    {
        try {
            $country = $request->getQuery('country');

            if (!$country) {
                return Response::json([
                    'success' => false,
                    'error' => 'Country parameter is required'
                ], 422);
            }

            $cities = City::getByCountry($country);

            $result = [];
            foreach ($cities as $city) {
                $result[] = $this->formatCityResponse($city);
            }

            return Response::json([
                'success' => true,
                'data' => $result,
                'count' => count($result),
                'country' => $country
            ]);
        } catch (\Exception $e) {
            return Response::json([
                'success' => false,
                'error' => 'Failed to retrieve cities by country',
                'message' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * Format city response
     */
    private function formatCityResponse(City $city, $includeDetails = false)
    {
        $response = [
            'id' => $city->id,
            'name' => $city->name,
            'code' => $city->code,
            'country' => $city->country,
            'state_province' => $city->state_province,
            'timezone' => $city->timezone,
            'currency' => $city->currency,
            'population' => $city->population,
            'area_sq_km' => $city->area_sq_km,
            'is_active' => $city->is_active,
            'created_at' => $city->created_at,
            'updated_at' => $city->updated_at
        ];

        if ($includeDetails) {
            $response['center_point'] = $city->getCenterCoordinates();
            $response['statistics'] = $city->getStatistics();
            $response['active_providers_count'] = $city->getActiveProvidersCount();
        }

        return $response;
    }
}
