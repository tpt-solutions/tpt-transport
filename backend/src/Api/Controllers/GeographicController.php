<?php
namespace TPT\Api\Controllers;

use TPT\Core\Request;
use TPT\Core\Response;
use TPT\Core\Database;

/**
 * Geographic Controller
 * Handles geographic boundaries, multi-tenant architecture, and location-based services
 */
class GeographicController
{
    private $db;

    public function __construct($db, $auth)
    {
        $this->db = $db;
    }

    /**
     * Create a new geographic region/tenant
     */
    public function createRegion(Request $request)
    {
        $validation = $request->validate([
            'name' => 'required|string|max:255',
            'code' => 'required|string|max:10|unique:regions,code',
            'type' => 'required|in:country,city,district,region',
            'parent_region_id' => 'uuid|exists:regions,id',
            'boundary' => 'required|geojson_polygon',
            'timezone' => 'required|string',
            'currency' => 'required|string|max:3',
            'languages' => 'array',
            'is_active' => 'boolean',
            'metadata' => 'array'
        ]);

        if (!$validation) {
            return Response::validationError($request->errors());
        }

        try {
            $regionData = [
                'name' => $request->input('name'),
                'code' => strtoupper($request->input('code')),
                'type' => $request->input('type'),
                'parent_region_id' => $request->input('parent_region_id'),
                'boundary' => \TPT\Core\SqlExpr::geometry($request->input('boundary')),
                'timezone' => $request->input('timezone'),
                'currency' => strtoupper($request->input('currency')),
                'languages' => json_encode($request->input('languages', ['en'])),
                'is_active' => $request->input('is_active', true),
                'metadata' => json_encode($request->input('metadata', [])),
                'created_at' => date('c'),
                'updated_at' => date('c')
            ];

            $regionId = $this->db->insert('regions', $regionData);

            // Report the GeoJSON that was sent, not the SQL expression that stored it
            $regionData['boundary'] = $request->input('boundary');
            return Response::success([
                'region_id' => $regionId,
                'region' => $regionData
            ], 'Region created successfully', 201);

        } catch (\Exception $e) {
            return Response::error('Failed to create region: ' . $e->getMessage(), 500);
        }
    }

    /**
     * Update region configuration
     */
    public function updateRegion(Request $request, $regionId)
    {
        $validation = $request->validate([
            'name' => 'string|max:255',
            'boundary' => 'geojson_polygon',
            'timezone' => 'string',
            'currency' => 'string|max:3',
            'languages' => 'array',
            'is_active' => 'boolean',
            'metadata' => 'array'
        ]);

        if (!$validation) {
            return Response::validationError($request->errors());
        }

        try {
            $updateData = ['updated_at' => date('c')];

            $optionalFields = ['name', 'boundary', 'timezone', 'currency', 'languages', 'is_active', 'metadata'];
            foreach ($optionalFields as $field) {
                if ($request->has($field)) {
                    $updateData[$field] = is_array($request->input($field))
                        ? json_encode($request->input($field))
                        : $request->input($field);
                }
            }

            if (array_key_exists('boundary', $updateData)) {
                $updateData['boundary'] = \TPT\Core\SqlExpr::geometry($request->input('boundary'));
            }
            $this->db->update('regions', $updateData, 'id = ?', [$regionId]);

            return Response::success([
                'region_id' => $regionId,
                'updated' => $updateData
            ], 'Region updated successfully');

        } catch (\Exception $e) {
            return Response::error('Failed to update region: ' . $e->getMessage(), 500);
        }
    }

    /**
     * Get region by location
     */
    public function getRegionByLocation(Request $request)
    {
        $validation = $request->validate([
            'latitude' => 'required|numeric|between:-90,90',
            'longitude' => 'required|numeric|between:-180,180',
            'type' => 'in:country,city,district,region'
        ]);

        if (!$validation) {
            return Response::validationError($request->errors());
        }

        try {
            $latitude = $request->input('latitude');
            $longitude = $request->input('longitude');
            $type = $request->input('type', 'city');

            $point = "POINT($longitude $latitude)";

            $region = $this->db->fetchOne("
                SELECT * FROM regions
                WHERE type = ? AND is_active = true
                AND ST_Contains(boundary, ST_GeomFromText(?, 4326))
                ORDER BY type DESC
                LIMIT 1
            ", [$type, $point]);

            if (!$region) {
                return Response::error('No region found for the specified location', 404);
            }

            return Response::success([
                'region' => $region,
                'location' => ['latitude' => $latitude, 'longitude' => $longitude]
            ], 'Region found successfully');

        } catch (\Exception $e) {
            return Response::error('Failed to find region: ' . $e->getMessage(), 500);
        }
    }

    /**
     * Get region hierarchy
     */
    public function getRegionHierarchy(Request $request, $regionId)
    {
        try {
            $hierarchy = $this->buildRegionHierarchy($regionId);

            return Response::success([
                'region_id' => $regionId,
                'hierarchy' => $hierarchy
            ], 'Region hierarchy retrieved successfully');

        } catch (\Exception $e) {
            return Response::error('Failed to get region hierarchy: ' . $e->getMessage(), 500);
        }
    }

    /**
     * Create geographic access rule
     */
    public function createAccessRule(Request $request)
    {
        $validation = $request->validate([
            'region_id' => 'required|uuid|exists:regions,id',
            'rule_type' => 'required|in:allow,deny,service_restriction',
            'service_type' => 'required|in:transport,payment,feature',
            'service_name' => 'required|string',
            'conditions' => 'array',
            'is_active' => 'boolean',
            'priority' => 'integer|min:1|max:100'
        ]);

        if (!$validation) {
            return Response::validationError($request->errors());
        }

        try {
            $ruleData = [
                'region_id' => $request->input('region_id'),
                'rule_type' => $request->input('rule_type'),
                'service_type' => $request->input('service_type'),
                'service_name' => $request->input('service_name'),
                'conditions' => json_encode($request->input('conditions', [])),
                'is_active' => $request->input('is_active', true),
                'priority' => $request->input('priority', 50),
                'created_at' => date('c'),
                'updated_at' => date('c')
            ];

            $ruleId = $this->db->insert('geographic_access_rules', $ruleData);

            return Response::success([
                'rule_id' => $ruleId,
                'rule' => $ruleData
            ], 'Access rule created successfully', 201);

        } catch (\Exception $e) {
            return Response::error('Failed to create access rule: ' . $e->getMessage(), 500);
        }
    }

    /**
     * Check geographic access for a service
     */
    public function checkAccess(Request $request)
    {
        $validation = $request->validate([
            'latitude' => 'required|numeric|between:-90,90',
            'longitude' => 'required|numeric|between:-180,180',
            'service_type' => 'required|in:transport,payment,feature',
            'service_name' => 'required|string',
            'user_id' => 'uuid'
        ]);

        if (!$validation) {
            return Response::validationError($request->errors());
        }

        try {
            $latitude = $request->input('latitude');
            $longitude = $request->input('longitude');
            $serviceType = $request->input('service_type');
            $serviceName = $request->input('service_name');
            $userId = $request->input('user_id');

            $point = "POINT($longitude $latitude)";

            // Find applicable regions
            $regions = $this->db->fetchAll("
                SELECT r.*, ST_AsGeoJSON(r.boundary) as boundary_json
                FROM regions r
                WHERE r.is_active = true
                AND ST_Contains(r.boundary, ST_GeomFromText(?, 4326))
                ORDER BY r.type DESC
            ", [$point]);

            $accessResult = [
                'allowed' => true,
                'restrictions' => [],
                'regions' => array_map(function($region) {
                    return [
                        'id' => $region['id'],
                        'name' => $region['name'],
                        'type' => $region['type'],
                        'code' => $region['code']
                    ];
                }, $regions)
            ];

            // Check access rules for each region
            foreach ($regions as $region) {
                $rules = $this->db->fetchAll("
                    SELECT * FROM geographic_access_rules
                    WHERE region_id = ? AND service_type = ? AND service_name = ?
                    AND is_active = true
                    ORDER BY priority DESC
                ", [$region['id'], $serviceType, $serviceName]);

                foreach ($rules as $rule) {
                    $conditions = json_decode($rule['conditions'], true);
                    if ($this->evaluateRuleConditions($conditions, $userId)) {
                        if ($rule['rule_type'] === 'deny') {
                            $accessResult['allowed'] = false;
                            $accessResult['restrictions'][] = [
                                'region' => $region['name'],
                                'rule_type' => $rule['rule_type'],
                                'reason' => 'Service access denied in this region'
                            ];
                        } elseif ($rule['rule_type'] === 'service_restriction') {
                            $accessResult['restrictions'][] = [
                                'region' => $region['name'],
                                'rule_type' => $rule['rule_type'],
                                'restrictions' => $conditions
                            ];
                        }
                    }
                }
            }

            return Response::success($accessResult, 'Access check completed');

        } catch (\Exception $e) {
            return Response::error('Failed to check access: ' . $e->getMessage(), 500);
        }
    }

    /**
     * Create geofence
     */
    public function createGeofence(Request $request)
    {
        $validation = $request->validate([
            'name' => 'required|string|max:255',
            'region_id' => 'required|uuid|exists:regions,id',
            'boundary' => 'required|geojson_polygon',
            'geofence_type' => 'required|in:service_area,restricted_area,pricing_zone',
            'properties' => 'array',
            'is_active' => 'boolean'
        ]);

        if (!$validation) {
            return Response::validationError($request->errors());
        }

        try {
            $geofenceData = [
                'name' => $request->input('name'),
                'region_id' => $request->input('region_id'),
                'boundary' => \TPT\Core\SqlExpr::geometry($request->input('boundary')),
                'geofence_type' => $request->input('geofence_type'),
                'properties' => json_encode($request->input('properties', [])),
                'is_active' => $request->input('is_active', true),
                'created_at' => date('c'),
                'updated_at' => date('c')
            ];

            $geofenceId = $this->db->insert('geofences', $geofenceData);

            return Response::success([
                'geofence_id' => $geofenceId,
                'geofence' => $geofenceData
            ], 'Geofence created successfully', 201);

        } catch (\Exception $e) {
            return Response::error('Failed to create geofence: ' . $e->getMessage(), 500);
        }
    }

    /**
     * Get geofences for a location
     */
    public function getGeofencesForLocation(Request $request)
    {
        $validation = $request->validate([
            'latitude' => 'required|numeric|between:-90,90',
            'longitude' => 'required|numeric|between:-180,180',
            'geofence_type' => 'in:service_area,restricted_area,pricing_zone'
        ]);

        if (!$validation) {
            return Response::validationError($request->errors());
        }

        try {
            $latitude = $request->input('latitude');
            $longitude = $request->input('longitude');
            $geofenceType = $request->input('geofence_type');

            $point = "POINT($longitude $latitude)";

            $query = "
                SELECT g.*, r.name as region_name, r.code as region_code
                FROM geofences g
                JOIN regions r ON g.region_id = r.id
                WHERE g.is_active = true
                AND ST_Contains(g.boundary, ST_GeomFromText(?, 4326))
            ";

            $params = [$point];

            if ($geofenceType) {
                $query .= " AND g.geofence_type = ?";
                $params[] = $geofenceType;
            }

            $geofences = $this->db->fetchAll($query, $params);

            return Response::success([
                'location' => ['latitude' => $latitude, 'longitude' => $longitude],
                'geofences' => $geofences,
                'count' => count($geofences)
            ], 'Geofences retrieved successfully');

        } catch (\Exception $e) {
            return Response::error('Failed to get geofences: ' . $e->getMessage(), 500);
        }
    }

    /**
     * Create regional fare scheme
     */
    public function createRegionalFareScheme(Request $request)
    {
        $validation = $request->validate([
            'region_id' => 'required|uuid|exists:regions,id',
            'name' => 'required|string|max:255',
            'description' => 'string',
            'base_fare' => 'required|numeric|min:0',
            'per_km_rate' => 'numeric|min:0',
            'per_minute_rate' => 'numeric|min:0',
            'minimum_fare' => 'numeric|min:0',
            'maximum_fare' => 'numeric|min:0',
            'currency' => 'required|string|max:3',
            'is_active' => 'boolean',
            'valid_from' => 'date',
            'valid_until' => 'date'
        ]);

        if (!$validation) {
            return Response::validationError($request->errors());
        }

        try {
            $schemeData = [
                'region_id' => $request->input('region_id'),
                'name' => $request->input('name'),
                'description' => $request->input('description'),
                'base_fare' => $request->input('base_fare'),
                'per_km_rate' => $request->input('per_km_rate', 0),
                'per_minute_rate' => $request->input('per_minute_rate', 0),
                'minimum_fare' => $request->input('minimum_fare', 0),
                'maximum_fare' => $request->input('maximum_fare'),
                'currency' => strtoupper($request->input('currency')),
                'is_active' => $request->input('is_active', true),
                'valid_from' => $request->input('valid_from', date('Y-m-d')),
                'valid_until' => $request->input('valid_until'),
                'created_at' => date('c'),
                'updated_at' => date('c')
            ];

            $schemeId = $this->db->insert('regional_fare_schemes', $schemeData);

            return Response::success([
                'scheme_id' => $schemeId,
                'scheme' => $schemeData
            ], 'Regional fare scheme created successfully', 201);

        } catch (\Exception $e) {
            return Response::error('Failed to create regional fare scheme: ' . $e->getMessage(), 500);
        }
    }

    /**
     * Get regional fare scheme for location
     */
    public function getRegionalFareScheme(Request $request)
    {
        $validation = $request->validate([
            'latitude' => 'required|numeric|between:-90,90',
            'longitude' => 'required|numeric|between:-180,180'
        ]);

        if (!$validation) {
            return Response::validationError($request->errors());
        }

        try {
            $latitude = $request->input('latitude');
            $longitude = $request->input('longitude');

            $point = "POINT($longitude $latitude)";

            $scheme = $this->db->fetchOne("
                SELECT rfs.*, r.name as region_name, r.code as region_code
                FROM regional_fare_schemes rfs
                JOIN regions r ON rfs.region_id = r.id
                WHERE rfs.is_active = true
                AND r.is_active = true
                AND rfs.valid_from <= CURRENT_DATE
                AND (rfs.valid_until IS NULL OR rfs.valid_until >= CURRENT_DATE)
                AND ST_Contains(r.boundary, ST_GeomFromText(?, 4326))
                ORDER BY r.type DESC
                LIMIT 1
            ", [$point]);

            if (!$scheme) {
                return Response::error('No fare scheme found for the specified location', 404);
            }

            return Response::success([
                'fare_scheme' => $scheme,
                'location' => ['latitude' => $latitude, 'longitude' => $longitude]
            ], 'Regional fare scheme retrieved successfully');

        } catch (\Exception $e) {
            return Response::error('Failed to get regional fare scheme: ' . $e->getMessage(), 500);
        }
    }

    /**
     * Get regional analytics
     */
    public function getRegionalAnalytics(Request $request, $regionId)
    {
        try {
            $period = $request->input('period', '30d');

            // Calculate date range
            $endDate = date('Y-m-d');
            $startDate = date('Y-m-d', strtotime("-{$period}"));

            $analytics = $this->db->fetchOne("
                SELECT
                    COUNT(DISTINCT t.id) as total_trips,
                    COUNT(DISTINCT t.user_id) as unique_users,
                    SUM(t.fare_amount) as total_revenue,
                    AVG(t.fare_amount) as avg_fare,
                    AVG(t.distance_km) as avg_distance,
                    COUNT(DISTINCT tp.id) as active_providers,
                    COUNT(DISTINCT r.id) as active_routes
                FROM trips t
                LEFT JOIN transport_providers tp ON t.route_id IN (
                    SELECT id FROM routes WHERE provider_id = tp.id
                )
                LEFT JOIN routes r ON t.route_id = r.id
                WHERE t.start_time >= ? AND t.start_time <= ?
                AND ST_Contains(
                    (SELECT boundary FROM regions WHERE id = ?),
                    t.start_location
                )
            ", [$startDate, $endDate, $regionId]);

            return Response::success([
                'region_id' => $regionId,
                'period' => $period,
                'analytics' => $analytics
            ], 'Regional analytics retrieved successfully');

        } catch (\Exception $e) {
            return Response::error('Failed to get regional analytics: ' . $e->getMessage(), 500);
        }
    }

    /**
     * Build region hierarchy
     */
    private function buildRegionHierarchy($regionId, $depth = 0, $maxDepth = 5)
    {
        if ($depth >= $maxDepth) {
            return null;
        }

        $region = $this->db->fetchOne("
            SELECT id, name, code, type, parent_region_id
            FROM regions
            WHERE id = ? AND is_active = true
        ", [$regionId]);

        if (!$region) {
            return null;
        }

        $hierarchy = [
            'id' => $region['id'],
            'name' => $region['name'],
            'code' => $region['code'],
            'type' => $region['type']
        ];

        // Get parent hierarchy
        if ($region['parent_region_id']) {
            $hierarchy['parent'] = $this->buildRegionHierarchy($region['parent_region_id'], $depth + 1, $maxDepth);
        }

        // Get children
        $children = $this->db->fetchAll("
            SELECT id FROM regions
            WHERE parent_region_id = ? AND is_active = true
            ORDER BY name
        ", [$regionId]);

        if (!empty($children)) {
            $hierarchy['children'] = array_map(function($child) use ($depth, $maxDepth) {
                return $this->buildRegionHierarchy($child['id'], $depth + 1, $maxDepth);
            }, $children);
        }

        return $hierarchy;
    }

    /**
     * Evaluate rule conditions
     */
    private function evaluateRuleConditions($conditions, $userId = null)
    {
        if (empty($conditions)) {
            return true;
        }

        foreach ($conditions as $condition) {
            $field = $condition['field'] ?? '';
            $operator = $condition['operator'] ?? 'equals';
            $value = $condition['value'] ?? '';

            switch ($field) {
                case 'user_id':
                    if (!$userId) return false;
                    if (!$this->evaluateCondition($userId, $operator, $value)) return false;
                    break;
                case 'user_role':
                    if (!$userId) return false;
                    $userRole = $this->getUserRole($userId);
                    if (!$this->evaluateCondition($userRole, $operator, $value)) return false;
                    break;
                case 'time_of_day':
                    $currentHour = (int)date('H');
                    if (!$this->evaluateCondition($currentHour, $operator, (int)$value)) return false;
                    break;
                case 'day_of_week':
                    $currentDay = (int)date('w');
                    if (!$this->evaluateCondition($currentDay, $operator, (int)$value)) return false;
                    break;
            }
        }

        return true;
    }

    /**
     * Evaluate a single condition
     */
    private function evaluateCondition($actualValue, $operator, $expectedValue)
    {
        switch ($operator) {
            case 'equals':
                return $actualValue == $expectedValue;
            case 'not_equals':
                return $actualValue != $expectedValue;
            case 'greater_than':
                return $actualValue > $expectedValue;
            case 'less_than':
                return $actualValue < $expectedValue;
            case 'in':
                return in_array($actualValue, (array)$expectedValue);
            case 'not_in':
                return !in_array($actualValue, (array)$expectedValue);
            default:
                return false;
        }
    }

    /**
     * Get user role
     */
    private function getUserRole($userId)
    {
        $role = $this->db->fetchOne("
            SELECT r.name
            FROM user_roles ur
            JOIN roles r ON ur.role_id = r.id
            WHERE ur.user_id = ?
            ORDER BY r.name
            LIMIT 1
        ", [$userId]);

        return $role ? $role['name'] : 'user';
    }
}
?>
