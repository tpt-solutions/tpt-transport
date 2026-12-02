<?php
namespace TPT\Core;

use TPT\Core\Middleware\DatabaseEncryptionMiddleware;

/**
 * Base Model Class
 * Provides ORM-like functionality following SOLID principles with encryption support
 */
abstract class Model
{
    protected $db;
    protected $table;
    protected $primaryKey = 'id';
    protected $fillable = [];
    protected $hidden = [];
    protected $attributes = [];
    protected $casts = [];
    protected $timestamps = true;
    protected $encryptionEnabled = true;
    protected $encryptedFields = [];
    protected $encryptionMiddleware;

    public function __construct()
    {
        $this->db = Database::getInstance();
        $this->encryptionMiddleware = new DatabaseEncryptionMiddleware();

        // Set default encrypted fields based on table name
        if (empty($this->encryptedFields)) {
            $this->setDefaultEncryptedFields();
        }
    }

    /**
     * Get table name
     */
    public function getTable()
    {
        return $this->table ?? strtolower(get_class($this)) . 's';
    }

    /**
     * Get primary key
     */
    public function getPrimaryKey()
    {
        return $this->primaryKey;
    }

    /**
     * Find record by ID
     */
    /**
     * Columns to read. Models with geometry columns override this to add GeoJSON versions
     * (see Models\Trip). Later duplicate column names win in PDO, so the override replaces the raw value.
     */
    protected function selectList()
    {
        return '*';
    }

    public function find($id)
    {
        $sql = "SELECT {$this->selectList()} FROM {$this->getTable()} WHERE {$this->primaryKey} = ?";
        $result = $this->db->fetchOne($sql, [$id]);

        if ($result) {
            return $this->hydrate($result);
        }

        return null;
    }

    /**
     * Find records by conditions
     */
    public function findBy($conditions, $params = [])
    {
        $whereClause = $this->buildWhereClause($conditions);
        $sql = "SELECT {$this->selectList()} FROM {$this->getTable()} WHERE {$whereClause}";

        $results = $this->db->fetchAll($sql, $params ?: $this->bindingsFor($conditions));
        return array_map([$this, 'hydrate'], $results);
    }

    /**
     * Find single record by conditions
     */
    public function findOneBy($conditions, $params = [])
    {
        $whereClause = $this->buildWhereClause($conditions);
        $sql = "SELECT {$this->selectList()} FROM {$this->getTable()} WHERE {$whereClause} LIMIT 1";

        $result = $this->db->fetchOne($sql, $params ?: $this->bindingsFor($conditions));

        if ($result) {
            return $this->hydrate($result);
        }

        return null;
    }

    /**
     * Values for the placeholders buildWhereClause() produces, in the same order.
     * Array values expand to one binding per element (IN lists).
     */
    protected function bindingsFor($conditions)
    {
        if (!is_array($conditions)) {
            return [];
        }

        $bindings = [];
        foreach ($conditions as $value) {
            if (is_array($value)) {
                array_push($bindings, ...array_values($value));
            } else {
                $bindings[] = $value;
            }
        }
        return $bindings;
    }

    /**
     * Start a query on this model's table, e.g. City::where('code', 'X')->first()
     */
    public static function where($column, $value)
    {
        $model = new static();
        return (new \TPT\Core\QueryBuilder($model->db, $model->getTable(), static::class))->where($column, $value);
    }

    /**
     * Rows of a related table that point at this record: $this->hasMany('city_fare_schemes', 'city_id')->get()
     */
    protected function hasMany($table, $foreignKey)
    {
        $owner = $this->{$this->getPrimaryKey()};
        return (new \TPT\Core\QueryBuilder($this->db, $table))->where($foreignKey, $owner);
    }

    /**
     * Build a model instance from a raw row (used by QueryBuilder)
     */
    public function newFromRow(array $row)
    {
        return $this->hydrate($row);
    }

    /**
     * Get all records
     */
    public function all()
    {
        $sql = "SELECT {$this->selectList()} FROM {$this->getTable()} ORDER BY {$this->primaryKey}";
        $results = $this->db->fetchAll($sql);
        return array_map([$this, 'hydrate'], $results);
    }

    /**
     * Create new record
     */
    public function create($data)
    {
        $data = $this->filterFillable($data);

        if ($this->timestamps) {
            $data['created_at'] = date('c');
            $data['updated_at'] = date('c');
        }

        $id = $this->db->insert($this->getTable(), $data);

        return $this->find($id);
    }

    /**
     * Update record
     */
    public function update($id, $data)
    {
        $data = $this->filterFillable($data);

        if ($this->timestamps) {
            $data['updated_at'] = date('c');
        }

        $affected = $this->db->update(
            $this->getTable(),
            $data,
            "{$this->primaryKey} = ?",
            [$id]
        );

        if ($affected > 0) {
            return $this->find($id);
        }

        return null;
    }

    /**
     * Delete record
     */
    public function delete($id)
    {
        return $this->db->delete(
            $this->getTable(),
            "{$this->primaryKey} = ?",
            [$id]
        ) > 0;
    }

    /**
     * Save current instance
     */
    public function save()
    {
        $data = $this->toArray();

        if (isset($data[$this->primaryKey])) {
            return $this->update($data[$this->primaryKey], $data);
        } else {
            return $this->create($data);
        }
    }

    /**
     * Filter data to only fillable attributes
     */
    protected function filterFillable($data)
    {
        if (empty($this->fillable)) {
            return $data;
        }

        return array_intersect_key($data, array_flip($this->fillable));
    }

    /**
     * Build WHERE clause from conditions
     */
    protected function buildWhereClause($conditions)
    {
        if (is_string($conditions)) {
            return $conditions;
        }

        if (is_array($conditions)) {
            $parts = [];
            foreach ($conditions as $column => $value) {
                if (is_array($value)) {
                    $parts[] = "{$column} IN (" . str_repeat('?,', count($value) - 1) . "?)";
                } else {
                    $parts[] = "{$column} = ?";
                }
            }
            return implode(' AND ', $parts);
        }

        return '1=1';
    }

    /**
     * Hydrate data into model instance
     */
    protected function hydrate($data)
    {
        $instance = new static();

        foreach ($data as $key => $value) {
            if (!in_array($key, $this->hidden)) {
                $instance->attributes[$key] = $this->castAttribute($key, $value);
            }
        }

        return $instance;
    }

    /**
     * Cast attribute to appropriate type
     */
    protected function castAttribute($key, $value)
    {
        if (isset($this->casts[$key])) {
            $type = $this->casts[$key];

            switch ($type) {
                case 'int':
                case 'integer':
                    return (int) $value;
                case 'float':
                case 'double':
                    return (float) $value;
                case 'bool':
                case 'boolean':
                    return (bool) $value;
                case 'json':
                    return json_decode($value, true);
                case 'datetime':
                    // NULL stays NULL; new \DateTime(null) is a deprecation and is printed into responses
                    return $value === null || $value === '' ? null : new \DateTime($value);
                default:
                    return $value;
            }
        }

        return $value;
    }

    /**
     * Convert model to array
     */
    public function toArray()
    {
        $data = [];

        foreach ($this->attributes as $key => $value) {
            if (!in_array($key, $this->hidden)) {
                $data[$key] = $value;
            }
        }

        return $data;
    }

    /**
     * Convert model to JSON
     */
    public function toJson()
    {
        return json_encode($this->toArray());
    }

    /**
     * Magic getter
     */
    public function __get($key)
    {
        return $this->attributes[$key] ?? null;
    }

    /**
     * Magic setter
     */
    public function __set($key, $value)
    {
        $this->attributes[$key] = $value;
    }

    /**
     * Check if attribute exists
     */
    public function __isset($key)
    {
        return isset($this->attributes[$key]);
    }

    /**
     * Set default encrypted fields based on table name
     */
    protected function setDefaultEncryptedFields()
    {
        $table = $this->getTable();

        // Get sensitive fields from encryption middleware
        $this->encryptedFields = $this->encryptionMiddleware->getSensitiveFields($table);
    }

    /**
     * Create new record with encryption
     */
    public function createEncrypted($data)
    {
        if ($this->encryptionEnabled && !empty($this->encryptedFields)) {
            $data = $this->encryptionMiddleware->encryptBeforeSave($this->getTable(), $data, 'create');
        }

        return $this->create($data);
    }

    /**
     * Update record with encryption
     */
    public function updateEncrypted($id, $data)
    {
        if ($this->encryptionEnabled && !empty($this->encryptedFields)) {
            $data = $this->encryptionMiddleware->encryptBeforeSave($this->getTable(), $data, 'update');
        }

        return $this->update($id, $data);
    }

    /**
     * Find record by ID with decryption
     */
    public function findEncrypted($id)
    {
        $result = $this->find($id);

        if ($result && $this->encryptionEnabled && !empty($this->encryptedFields)) {
            $data = $result->toArray();
            $decryptedData = $this->encryptionMiddleware->decryptAfterLoad($this->getTable(), $data, 'find');

            // Update the instance with decrypted data
            foreach ($decryptedData as $key => $value) {
                if (property_exists($result, $key)) {
                    $result->$key = $value;
                }
            }
        }

        return $result;
    }

    /**
     * Find records by conditions with decryption
     */
    public function findByEncrypted($conditions, $params = [])
    {
        $results = $this->findBy($conditions, $params);

        if ($this->encryptionEnabled && !empty($this->encryptedFields)) {
            foreach ($results as $result) {
                $data = $result->toArray();
                $decryptedData = $this->encryptionMiddleware->decryptAfterLoad($this->getTable(), $data, 'find_by');

                // Update the instance with decrypted data
                foreach ($decryptedData as $key => $value) {
                    if (property_exists($result, $key)) {
                        $result->$key = $value;
                    }
                }
            }
        }

        return $results;
    }

    /**
     * Get all records with decryption
     */
    public function allEncrypted()
    {
        $results = $this->all();

        if ($this->encryptionEnabled && !empty($this->encryptedFields)) {
            foreach ($results as $result) {
                $data = $result->toArray();
                $decryptedData = $this->encryptionMiddleware->decryptAfterLoad($this->getTable(), $data, 'all');

                // Update the instance with decrypted data
                foreach ($decryptedData as $key => $value) {
                    if (property_exists($result, $key)) {
                        $result->$key = $value;
                    }
                }
            }
        }

        return $results;
    }

    /**
     * Save current instance with encryption
     */
    public function saveEncrypted()
    {
        $data = $this->toArray();

        if ($this->encryptionEnabled && !empty($this->encryptedFields)) {
            $operation = isset($data[$this->primaryKey]) ? 'update' : 'create';
            $data = $this->encryptionMiddleware->encryptBeforeSave($this->getTable(), $data, $operation);
        }

        if (isset($data[$this->primaryKey])) {
            return $this->update($data[$this->primaryKey], $data);
        } else {
            return $this->create($data);
        }
    }

    /**
     * Check if a field is encrypted
     */
    public function isFieldEncrypted($field)
    {
        return in_array($field, $this->encryptedFields);
    }

    /**
     * Get encrypted fields for this model
     */
    public function getEncryptedFields()
    {
        return $this->encryptedFields;
    }

    /**
     * Add encrypted fields
     */
    public function addEncryptedFields($fields)
    {
        if (is_array($fields)) {
            $this->encryptedFields = array_unique(array_merge($this->encryptedFields, $fields));
        } else {
            $this->encryptedFields[] = $fields;
            $this->encryptedFields = array_unique($this->encryptedFields);
        }

        // Update encryption middleware
        $this->encryptionMiddleware->addSensitiveFields($this->getTable(), $fields);
    }

    /**
     * Remove encrypted fields
     */
    public function removeEncryptedFields($fields)
    {
        if (is_array($fields)) {
            $this->encryptedFields = array_diff($this->encryptedFields, $fields);
        } else {
            $this->encryptedFields = array_diff($this->encryptedFields, [$fields]);
        }

        // Update encryption middleware
        $this->encryptionMiddleware->removeSensitiveFields($this->getTable(), $fields);
    }

    /**
     * Enable encryption for this model
     */
    public function enableEncryption()
    {
        $this->encryptionEnabled = true;
    }

    /**
     * Disable encryption for this model
     */
    public function disableEncryption()
    {
        $this->encryptionEnabled = false;
    }

    /**
     * Check if encryption is enabled
     */
    public function isEncryptionEnabled()
    {
        return $this->encryptionEnabled;
    }

    /**
     * Get encryption statistics for this model
     */
    public function getEncryptionStats()
    {
        return $this->encryptionMiddleware->getTableEncryptionStats($this->getTable());
    }

    /**
     * Encrypt specific field value
     */
    public function encryptField($field, $value, $context = null)
    {
        if (!$this->isFieldEncrypted($field)) {
            return $value;
        }

        $encryption = new \TPT\Core\Encryption();
        return $encryption->encrypt($value, $context);
    }

    /**
     * Decrypt specific field value
     */
    public function decryptField($field, $value, $context = null)
    {
        if (!$this->isFieldEncrypted($field)) {
            return $value;
        }

        $encryption = new \TPT\Core\Encryption();

        try {
            return $encryption->decrypt($value, $context);
        } catch (\Exception $e) {
            // Return original value if decryption fails
            return $value;
        }
    }

    /**
     * Get decrypted value for a field
     */
    public function getDecryptedField($field)
    {
        $value = $this->$field;

        if ($value && $this->isFieldEncrypted($field)) {
            return $this->decryptField($field, $value);
        }

        return $value;
    }

    /**
     * Set encrypted value for a field
     */
    public function setEncryptedField($field, $value, $context = null)
    {
        if ($this->isFieldEncrypted($field)) {
            $this->$field = $this->encryptField($field, $value, $context);
        } else {
            $this->$field = $value;
        }
    }

    /**
     * Batch encrypt multiple records
     */
    public function batchCreateEncrypted($records)
    {
        if (!$this->encryptionEnabled || empty($this->encryptedFields)) {
            // Use regular batch insert
            $ids = [];
            foreach ($records as $record) {
                $result = $this->create($record);
                $ids[] = $result ? $result->{$this->primaryKey} : null;
            }
            return $ids;
        }

        // Encrypt records in batch
        $encryptedRecords = $this->encryptionMiddleware->batchEncrypt($this->getTable(), $records, 'batch_create');

        // Insert encrypted records
        $ids = [];
        foreach ($encryptedRecords as $record) {
            $result = $this->create($record);
            $ids[] = $result ? $result->{$this->primaryKey} : null;
        }

        return $ids;
    }

    /**
     * Batch decrypt multiple records
     */
    public function batchFindEncrypted($conditions, $params = [])
    {
        $results = $this->findBy($conditions, $params);

        if (!$this->encryptionEnabled || empty($this->encryptedFields)) {
            return $results;
        }

        // Convert results to arrays for batch decryption
        $resultArrays = array_map(function($result) {
            return $result->toArray();
        }, $results);

        // Batch decrypt
        $decryptedArrays = $this->encryptionMiddleware->batchDecrypt($this->getTable(), $resultArrays, 'batch_find');

        // Update instances with decrypted data
        foreach ($results as $index => $result) {
            if (isset($decryptedArrays[$index])) {
                foreach ($decryptedArrays[$index] as $key => $value) {
                    if (property_exists($result, $key)) {
                        $result->$key = $value;
                    }
                }
            }
        }

        return $results;
    }
}
?>
