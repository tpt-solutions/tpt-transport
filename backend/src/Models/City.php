<?php

namespace Models;

use TPT\Core\Model;

class City extends Model
{
    protected $table = 'cities';
    protected $fillable = [
        'name',
        'code',
        'country',
        'state_province',
        'timezone',
        'currency',
        'population',
        'area_sq_km',
        'is_active',
        'boundary',
        'center_point',
        'metadata'
    ];

    protected $casts = [
        'population' => 'integer',
        'area_sq_km' => 'decimal:2',
        'is_active' => 'boolean',
        'metadata' => 'json',
        'created_at' => 'datetime',
        'updated_at' => 'datetime'
    ];

    /**
     * Get city configurations
     */
    public function configurations()
    {
        return $this->hasMany('city_configurations', 'city_id');
    }

    /**
     * Get city fare schemes
     */
    public function fareSchemes()
    {
        return $this->hasMany('city_fare_schemes', 'city_id');
    }

    /**
     * Get city service areas
     */
    public function serviceAreas()
    {
        return $this->hasMany('city_service_areas', 'city_id');
    }

    /**
     * Get city transport providers
     */
    public function transportProviders()
    {
        return $this->hasMany('city_transport_providers', 'city_id');
    }

    /**
     * Get city routes
     */
    public function routes()
    {
        return $this->hasMany('city_routes', 'city_id');
    }

    /**
     * Get city user groups
     */
    public function userGroups()
    {
        return $this->hasMany('city_user_groups', 'city_id');
    }

    /**
     * Get city onboarding templates
     */
    public function onboardingTemplates()
    {
        return $this->hasMany('city_onboarding_templates', 'city_id');
    }

    /**
     * Get city deployment status
     */
    public function deploymentStatus()
    {
        return $this->hasMany('city_deployment_status', 'city_id');
    }

    /**
     * Find city by code
     */
    public static function findById($id)
    {
        return (new static())->find($id);
    }

    public static function findByCode($code)
    {
        return static::where('code', $code)->first();
    }

    /**
     * Get active cities
     */
    public static function getActive()
    {
        return static::where('is_active', true)->get();
    }

    /**
     * Get cities by country
     */
    public static function getByCountry($country)
    {
        return static::where('country', $country)->get();
    }

    /**
     * Check if point is within city boundary
     */
    public function containsPoint($longitude, $latitude)
    {
        if (!$this->boundary) {
            return false;
        }

        $point = "POINT($longitude $latitude)";
        $query = "SELECT ST_Contains(boundary, ST_GeomFromText(?, 4326)) as contains FROM cities WHERE id = ?";

        $result = $this->db->query($query, [$point, $this->id])->fetch();

        return $result && $result['contains'];
    }

    /**
     * Get city center coordinates
     */
    public function getCenterCoordinates()
    {
        if (!$this->center_point) {
            return null;
        }

        $query = "SELECT ST_X(center_point) as longitude, ST_Y(center_point) as latitude FROM cities WHERE id = ?";
        $result = $this->db->query($query, [$this->id])->fetch();

        return $result ? [
            'latitude' => (float) $result['latitude'],
            'longitude' => (float) $result['longitude']
        ] : null;
    }

    /**
     * Calculate distance from city center to a point
     */
    public function distanceToPoint($longitude, $latitude)
    {
        if (!$this->center_point) {
            return null;
        }

        $point = "POINT($longitude $latitude)";
        $query = "SELECT ST_Distance(center_point, ST_GeomFromText(?, 4326)) as distance FROM cities WHERE id = ?";

        $result = $this->db->query($query, [$point, $this->id])->fetch();

        return $result ? (float) $result['distance'] : null;
    }

    /**
     * Get city statistics
     */
    public function getStatistics()
    {
        return [
            'total_users' => $this->getTotalUsers(),
            'total_trips' => $this->getTotalTrips(),
            'total_revenue' => $this->getTotalRevenue(),
            'active_providers' => $this->getActiveProvidersCount(),
            'service_area_coverage' => $this->getServiceAreaCoverage()
        ];
    }

    /**
     * Get total users in city
     */
    private function getTotalUsers()
    {
        // This would require a users table with city information
        // For now, return 0
        return 0;
    }

    /**
     * Get total trips in city
     */
    private function getTotalTrips()
    {
        // This would require trip location analysis
        // For now, return 0
        return 0;
    }

    /**
     * Get total revenue for city
     */
    private function getTotalRevenue()
    {
        // This would require transaction analysis
        // For now, return 0.00
        return 0.00;
    }

    /**
     * Get active providers count
     */
    public function getActiveProvidersCount()
    {
        return $this->transportProviders()->where('is_active', true)->count();
    }

    /**
     * Get service area coverage percentage
     */
    private function getServiceAreaCoverage()
    {
        // This would calculate the percentage of city area covered by service areas
        // For now, return 0
        return 0;
    }

    /**
     * Create city with validation
     */
    public static function createCity($data)
    {
        // Validate required fields
        if (empty($data['name']) || empty($data['code']) || empty($data['country'])) {
            throw new \Exception('Name, code, and country are required');
        }

        // Check if code already exists
        if (static::findByCode($data['code'])) {
            throw new \Exception('City code already exists');
        }

        // Set defaults
        $data['is_active'] = $data['is_active'] ?? true;
        $data['timezone'] = $data['timezone'] ?? 'UTC';
        $data['currency'] = $data['currency'] ?? 'USD';

        return (new static())->create($data);
    }

    /**
     * Update city with validation
     */
    public function updateCity($data)
    {
        // Validate code uniqueness if changing
        if (isset($data['code']) && $data['code'] !== $this->code) {
            if (static::findByCode($data['code'])) {
                throw new \Exception('City code already exists');
            }
        }

        return $this->update($this->{$this->getPrimaryKey()}, $data);
    }

    /**
     * Soft delete city
     */
    public function deactivate()
    {
        return $this->update($this->{$this->getPrimaryKey()}, ['is_active' => false]);
    }

    /**
     * Reactivate city
     */
    public function activate()
    {
        return $this->update($this->{$this->getPrimaryKey()}, ['is_active' => true]);
    }
}
