<?php

namespace Models;

use TPT\Core\Model;

class CityConfiguration extends Model
{
    protected $table = 'city_configurations';
    protected $fillable = [
        'city_id',
        'config_key',
        'config_value',
        'config_type',
        'is_active',
        'description',
        'created_by'
    ];

    protected $casts = [
        'config_value' => 'json',
        'is_active' => 'boolean',
        'created_at' => 'datetime',
        'updated_at' => 'datetime'
    ];

    /**
     * Get the city this configuration belongs to
     */
    public function city()
    {
        return $this->belongsTo(City::class, 'city_id');
    }

    /**
     * Get the user who created this configuration
     */
    public function creator()
    {
        return $this->belongsTo(\TPT\Models\User::class, 'created_by');
    }

    /**
     * Find configuration by city and key
     */
    public static function findByCityAndKey($cityId, $key)
    {
        return static::where('city_id', $cityId)
                    ->where('config_key', $key)
                    ->first();
    }

    /**
     * Get all active configurations for a city
     */
    public static function getActiveByCity($cityId)
    {
        return static::where('city_id', $cityId)
                    ->where('is_active', true)
                    ->get();
    }

    /**
     * Get configurations by type
     */
    public static function getByType($cityId, $type)
    {
        return static::where('city_id', $cityId)
                    ->where('config_type', $type)
                    ->where('is_active', true)
                    ->get();
    }

    /**
     * Set configuration value
     */
    public static function setConfig($cityId, $key, $value, $type = 'setting', $description = null, $userId = null)
    {
        $config = static::findByCityAndKey($cityId, $key);

        if ($config) {
            return $config->update([
                'config_value' => $value,
                'config_type' => $type,
                'description' => $description,
                'is_active' => true
            ]);
        } else {
            return static::create([
                'city_id' => $cityId,
                'config_key' => $key,
                'config_value' => $value,
                'config_type' => $type,
                'is_active' => true,
                'description' => $description,
                'created_by' => $userId
            ]);
        }
    }

    /**
     * Get configuration value
     */
    public static function getConfig($cityId, $key, $default = null)
    {
        $config = static::findByCityAndKey($cityId, $key);

        return $config && $config->is_active ? $config->config_value : $default;
    }

    /**
     * Delete configuration
     */
    public static function deleteConfig($cityId, $key)
    {
        $config = static::findByCityAndKey($cityId, $key);

        if ($config) {
            return $config->update(['is_active' => false]);
        }

        return false;
    }

    /**
     * Get all configuration keys for a city
     */
    public static function getConfigKeys($cityId)
    {
        return static::where('city_id', $cityId)
                    ->where('is_active', true)
                    ->pluck('config_key')
                    ->toArray();
    }

    /**
     * Bulk update configurations
     */
    public static function bulkUpdate($cityId, $configs, $userId = null)
    {
        $updated = [];

        foreach ($configs as $key => $configData) {
            if (is_array($configData)) {
                $value = $configData['value'] ?? null;
                $type = $configData['type'] ?? 'setting';
                $description = $configData['description'] ?? null;
            } else {
                $value = $configData;
                $type = 'setting';
                $description = null;
            }

            $result = static::setConfig($cityId, $key, $value, $type, $description, $userId);
            if ($result) {
                $updated[] = $key;
            }
        }

        return $updated;
    }

    /**
     * Validate configuration value based on type
     */
    public function validateValue()
    {
        switch ($this->config_type) {
            case 'feature_flag':
                return is_bool($this->config_value);
            case 'limit':
                return is_numeric($this->config_value) && $this->config_value >= 0;
            case 'pricing':
                return is_numeric($this->config_value) && $this->config_value >= 0;
            default:
                return true; // Allow any value for settings
        }
    }

    /**
     * Get configuration as array
     */
    public function toArray()
    {
        return [
            'id' => $this->id,
            'city_id' => $this->city_id,
            'config_key' => $this->config_key,
            'config_value' => $this->config_value,
            'config_type' => $this->config_type,
            'is_active' => $this->is_active,
            'description' => $this->description,
            'created_by' => $this->created_by,
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at
        ];
    }
}
