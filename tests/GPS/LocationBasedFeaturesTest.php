<?php

namespace Tests\GPS;

use PHPUnit\Framework\Attributes\CoversNothing;

use PHPUnit\Framework\TestCase;
use Tests\Integration\TestHelper;

/**
 * Location-Based Features Tests
 * Tests geofencing, proximity detection, and location-based services
 */
#[CoversNothing]
class LocationBasedFeaturesTest extends TestCase
{
    private $testHelper;
    private $testUser;
    private $testToken;

    protected function setUp(): void
    {
        $this->testHelper = new TestHelper();
        $this->testUser = $this->testHelper->createTestUser();
        $this->testToken = $this->testUser['token'];
    }

    protected function tearDown(): void
    {
        $this->testHelper->cleanup();
    }

    /**
     * Test transport stop proximity detection
     */
    public function testTransportStopProximityDetection()
    {
        $stops = [
            ['id' => 1, 'name' => 'Central Station', 'lat' => 40.7128, 'lng' => -74.0060],
            ['id' => 2, 'name' => 'North Station', 'lat' => 40.7228, 'lng' => -74.0160],
            ['id' => 3, 'name' => 'South Station', 'lat' => 40.7028, 'lng' => -73.9960],
        ];

        // Test proximity to multiple stops
        $userLocation = [
            'lat' => 40.7129,
            'lng' => -74.0061
        ];

        $proximityData = [
            'user_location' => $userLocation,
            'stops' => $stops,
            'max_distance' => 100 // 100 meters
        ];

        $response = $this->testHelper->makeRequest('POST', '/location/proximity/stops', $proximityData, $this->testToken);
        $this->assertEquals(200, $response['status']);
        $this->assertArrayHasKey('nearby_stops', $response['data']);
        $this->assertCount(1, $response['data']['nearby_stops']);
        $this->assertEquals('Central Station', $response['data']['nearby_stops'][0]['name']);
    }

    /**
     * Test route-based geofencing
     */
    public function testRouteBasedGeofencing()
    {
        $route = [
            ['lat' => 40.7128, 'lng' => -74.0060],
            ['lat' => 40.7130, 'lng' => -74.0062],
            ['lat' => 40.7132, 'lng' => -74.0064],
            ['lat' => 40.7134, 'lng' => -74.0066],
            ['lat' => 40.7136, 'lng' => -74.0068],
        ];

        $testLocations = [
            ['lat' => 40.7130, 'lng' => -74.0062, 'expected' => true, 'description' => 'On route'],
            ['lat' => 40.7133, 'lng' => -74.0065, 'expected' => true, 'description' => 'Near route'],
            ['lat' => 40.7200, 'lng' => -74.0100, 'expected' => false, 'description' => 'Off route'],
        ];

        foreach ($testLocations as $location) {
            $geofenceData = [
                'point' => ['lat' => $location['lat'], 'lng' => $location['lng']],
                'route' => $route,
                'tolerance' => 50 // 50 meters tolerance
            ];

            $response = $this->testHelper->makeRequest('POST', '/location/geofence/route', $geofenceData, $this->testToken);
            $this->assertEquals(200, $response['status']);
            $this->assertArrayHasKey('on_route', $response['data']);
            $this->assertEquals($location['expected'], $response['data']['on_route']);
        }
    }

    /**
     * Test dynamic fare zones
     */
    public function testDynamicFareZones()
    {
        $fareZones = [
            [
                'id' => 1,
                'name' => 'Downtown Zone',
                'center' => ['lat' => 40.7128, 'lng' => -74.0060],
                'radius' => 1000, // 1km
                'fare_multiplier' => 1.5
            ],
            [
                'id' => 2,
                'name' => 'Airport Zone',
                'center' => ['lat' => 40.6413, 'lng' => -73.7781],
                'radius' => 2000, // 2km
                'fare_multiplier' => 2.0
            ]
        ];

        $testLocations = [
            ['lat' => 40.7128, 'lng' => -74.0060, 'expected_zone' => 1, 'expected_multiplier' => 1.5],
            ['lat' => 40.6413, 'lng' => -73.7781, 'expected_zone' => 2, 'expected_multiplier' => 2.0],
            ['lat' => 40.7500, 'lng' => -74.0000, 'expected_zone' => null, 'expected_multiplier' => 1.0],
        ];

        foreach ($testLocations as $location) {
            $zoneData = [
                'location' => ['lat' => $location['lat'], 'lng' => $location['lng']],
                'fare_zones' => $fareZones
            ];

            $response = $this->testHelper->makeRequest('POST', '/location/fare-zones', $zoneData, $this->testToken);
            $this->assertEquals(200, $response['status']);
            $this->assertArrayHasKey('zone', $response['data']);
            $this->assertArrayHasKey('fare_multiplier', $response['data']);

            if ($location['expected_zone']) {
                $this->assertEquals($location['expected_zone'], $response['data']['zone']['id']);
                $this->assertEquals($location['expected_multiplier'], $response['data']['fare_multiplier']);
            } else {
                $this->assertNull($response['data']['zone']);
                $this->assertEquals($location['expected_multiplier'], $response['data']['fare_multiplier']);
            }
        }
    }

    /**
     * Test crowdsourced location validation
     */
    public function testCrowdsourcedLocationValidation()
    {
        // Simulate multiple users reporting the same location
        $crowdsourcedData = [
            [
                'user_id' => 1,
                'location' => ['lat' => 40.7128, 'lng' => -74.0060],
                'timestamp' => time(),
                'confidence' => 0.9
            ],
            [
                'user_id' => 2,
                'location' => ['lat' => 40.7129, 'lng' => -74.0061],
                'timestamp' => time() + 5,
                'confidence' => 0.8
            ],
            [
                'user_id' => 3,
                'location' => ['lat' => 40.7127, 'lng' => -74.0059],
                'timestamp' => time() + 10,
                'confidence' => 0.7
            ]
        ];

        $validationData = [
            'reports' => $crowdsourcedData,
            'consensus_threshold' => 0.6,
            'time_window' => 300 // 5 minutes
        ];

        $response = $this->testHelper->makeRequest('POST', '/location/crowdsourced/validate', $validationData, $this->testToken);
        $this->assertEquals(200, $response['status']);
        $this->assertArrayHasKey('validated_location', $response['data']);
        $this->assertArrayHasKey('confidence_score', $response['data']);
        $this->assertArrayHasKey('participant_count', $response['data']);
        $this->assertGreaterThan(0.6, $response['data']['confidence_score']);
    }

    /**
     * Test location-based service availability
     */
    public function testLocationBasedServiceAvailability()
    {
        $serviceAreas = [
            [
                'service_type' => 'bus',
                'coverage_area' => [
                    'center' => ['lat' => 40.7128, 'lng' => -74.0060],
                    'radius' => 5000 // 5km
                ]
            ],
            [
                'service_type' => 'train',
                'coverage_area' => [
                    'center' => ['lat' => 40.7500, 'lng' => -73.9930],
                    'radius' => 10000 // 10km
                ]
            ]
        ];

        $testLocations = [
            ['lat' => 40.7128, 'lng' => -74.0060, 'expected_services' => ['bus', 'train']],
            ['lat' => 40.7500, 'lng' => -73.9930, 'expected_services' => ['train']],
            ['lat' => 40.8000, 'lng' => -74.0500, 'expected_services' => []],
        ];

        foreach ($testLocations as $location) {
            $availabilityData = [
                'location' => ['lat' => $location['lat'], 'lng' => $location['lng']],
                'service_areas' => $serviceAreas
            ];

            $response = $this->testHelper->makeRequest('POST', '/location/services/availability', $availabilityData, $this->testToken);
            $this->assertEquals(200, $response['status']);
            $this->assertArrayHasKey('available_services', $response['data']);

            $availableServices = array_column($response['data']['available_services'], 'service_type');
            $this->assertEquals($location['expected_services'], $availableServices);
        }
    }

    /**
     * Test location-based pricing optimization
     */
    public function testLocationBasedPricingOptimization()
    {
        $pricingData = [
            'base_fare' => 2.50,
            'location' => [
                'lat' => 40.7128,
                'lng' => -74.0060
            ],
            'demand_zones' => [
                [
                    'center' => ['lat' => 40.7128, 'lng' => -74.0060],
                    'radius' => 1000,
                    'demand_multiplier' => 1.3
                ]
            ],
            'time_of_day' => 'peak', // 8-9 AM or 5-6 PM
            'day_of_week' => 'weekday'
        ];

        $response = $this->testHelper->makeRequest('POST', '/location/pricing/optimize', $pricingData, $this->testToken);
        $this->assertEquals(200, $response['status']);
        $this->assertArrayHasKey('optimized_fare', $response['data']);
        $this->assertArrayHasKey('pricing_factors', $response['data']);
        $this->assertGreaterThan(2.50, $response['data']['optimized_fare']); // Should be higher due to demand
    }

    /**
     * Test location-based route optimization
     */
    public function testLocationBasedRouteOptimization()
    {
        $routeData = [
            'start_location' => [
                'lat' => 40.7128,
                'lng' => -74.0060
            ],
            'end_location' => [
                'lat' => 40.7589,
                'lng' => -73.9851
            ],
            'waypoints' => [
                ['lat' => 40.7228, 'lng' => -74.0060],
                ['lat' => 40.7328, 'lng' => -73.9960],
                ['lat' => 40.7428, 'lng' => -73.9860],
            ],
            'avoid_zones' => [
                [
                    'center' => ['lat' => 40.7200, 'lng' => -74.0080],
                    'radius' => 500
                ]
            ],
            'traffic_data' => [
                ['lat' => 40.7228, 'lng' => -74.0060, 'congestion_level' => 0.8],
                ['lat' => 40.7328, 'lng' => -73.9960, 'congestion_level' => 0.3],
            ]
        ];

        $response = $this->testHelper->makeRequest('POST', '/location/route/optimize', $routeData, $this->testToken);
        $this->assertEquals(200, $response['status']);
        $this->assertArrayHasKey('optimized_route', $response['data']);
        $this->assertArrayHasKey('estimated_time', $response['data']);
        $this->assertArrayHasKey('distance', $response['data']);
        $this->assertArrayHasKey('avoided_zones', $response['data']);
    }

    /**
     * Test location-based security zones
     */
    public function testLocationBasedSecurityZones()
    {
        $securityZones = [
            [
                'id' => 1,
                'name' => 'High Security Zone',
                'type' => 'restricted',
                'boundary' => [
                    'center' => ['lat' => 40.7128, 'lng' => -74.0060],
                    'radius' => 200
                ],
                'required_clearance' => 'high'
            ],
            [
                'id' => 2,
                'name' => 'Medium Security Zone',
                'type' => 'monitored',
                'boundary' => [
                    'center' => ['lat' => 40.7228, 'lng' => -74.0160],
                    'radius' => 500
                ],
                'required_clearance' => 'medium'
            ]
        ];

        $testLocations = [
            ['lat' => 40.7128, 'lng' => -74.0060, 'user_clearance' => 'high', 'expected_access' => true],
            ['lat' => 40.7128, 'lng' => -74.0060, 'user_clearance' => 'low', 'expected_access' => false],
            ['lat' => 40.7228, 'lng' => -74.0160, 'user_clearance' => 'medium', 'expected_access' => true],
            ['lat' => 40.7500, 'lng' => -74.0000, 'user_clearance' => 'low', 'expected_access' => true],
        ];

        foreach ($testLocations as $location) {
            $securityData = [
                'location' => ['lat' => $location['lat'], 'lng' => $location['lng']],
                'user_clearance' => $location['user_clearance'],
                'security_zones' => $securityZones
            ];

            $response = $this->testHelper->makeRequest('POST', '/location/security/check', $securityData, $this->testToken);
            $this->assertEquals(200, $response['status']);
            $this->assertArrayHasKey('access_granted', $response['data']);
            $this->assertEquals($location['expected_access'], $response['data']['access_granted']);
        }
    }

    /**
     * Test location-based notification triggers
     */
    public function testLocationBasedNotificationTriggers()
    {
        $notificationRules = [
            [
                'id' => 1,
                'name' => 'Welcome to Station',
                'trigger_type' => 'enter_zone',
                'zone' => [
                    'center' => ['lat' => 40.7128, 'lng' => -74.0060],
                    'radius' => 100
                ],
                'message' => 'Welcome to Central Station!'
            ],
            [
                'id' => 2,
                'name' => 'Exit Zone Warning',
                'trigger_type' => 'exit_zone',
                'zone' => [
                    'center' => ['lat' => 40.7228, 'lng' => -74.0160],
                    'radius' => 200
                ],
                'message' => 'You are leaving the service area'
            ]
        ];

        $locationHistory = [
            ['lat' => 40.7200, 'lng' => -74.0100, 'timestamp' => time()],
            ['lat' => 40.7128, 'lng' => -74.0060, 'timestamp' => time() + 60], // Enter zone 1
            ['lat' => 40.7228, 'lng' => -74.0160, 'timestamp' => time() + 120], // Enter zone 2
            ['lat' => 40.7300, 'lng' => -74.0200, 'timestamp' => time() + 180], // Exit zone 2
        ];

        $notificationData = [
            'location_history' => $locationHistory,
            'notification_rules' => $notificationRules
        ];

        $response = $this->testHelper->makeRequest('POST', '/location/notifications/trigger', $notificationData, $this->testToken);
        $this->assertEquals(200, $response['status']);
        $this->assertArrayHasKey('triggered_notifications', $response['data']);
        $this->assertCount(2, $response['data']['triggered_notifications']); // Should trigger 2 notifications
    }

    /**
     * Test location-based analytics
     */
    public function testLocationBasedAnalytics()
    {
        $analyticsData = [
            'time_range' => [
                'start' => time() - 86400, // 24 hours ago
                'end' => time()
            ],
            'location_data' => [
                ['lat' => 40.7128, 'lng' => -74.0060, 'timestamp' => time() - 3600, 'user_count' => 150],
                ['lat' => 40.7228, 'lng' => -74.0160, 'timestamp' => time() - 1800, 'user_count' => 200],
                ['lat' => 40.7328, 'lng' => -73.9960, 'timestamp' => time() - 900, 'user_count' => 180],
            ],
            'analysis_type' => 'crowd_density'
        ];

        $response = $this->testHelper->makeRequest('POST', '/location/analytics/crowd-density', $analyticsData, $this->testToken);
        $this->assertEquals(200, $response['status']);
        $this->assertArrayHasKey('density_analysis', $response['data']);
        $this->assertArrayHasKey('peak_times', $response['data']);
        $this->assertArrayHasKey('congestion_zones', $response['data']);
    }

    /**
     * Test location-based emergency services
     */
    public function testLocationBasedEmergencyServices()
    {
        $emergencyData = [
            'incident_location' => [
                'lat' => 40.7128,
                'lng' => -74.0060,
                'accuracy' => 10
            ],
            'incident_type' => 'medical_emergency',
            'severity' => 'high',
            'affected_users' => [
                ['user_id' => 1, 'distance' => 50],
                ['user_id' => 2, 'distance' => 100],
                ['user_id' => 3, 'distance' => 200],
            ],
            'emergency_services' => [
                [
                    'type' => 'ambulance',
                    'location' => ['lat' => 40.7100, 'lng' => -74.0080],
                    'response_time' => 300 // 5 minutes
                ],
                [
                    'type' => 'police',
                    'location' => ['lat' => 40.7150, 'lng' => -74.0040],
                    'response_time' => 180 // 3 minutes
                ]
            ]
        ];

        $response = $this->testHelper->makeRequest('POST', '/location/emergency/response', $emergencyData, $this->testToken);
        $this->assertEquals(200, $response['status']);
        $this->assertArrayHasKey('emergency_response', $response['data']);
        $this->assertArrayHasKey('nearest_services', $response['data']);
        $this->assertArrayHasKey('evacuation_zones', $response['data']);
        $this->assertArrayHasKey('affected_users_count', $response['data']);
    }
}
