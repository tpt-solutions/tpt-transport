<?php
namespace TPT\Core;

use TPT\Core\Cache\RedisCache;
use TPT\Core\Cache\CacheInterface;

/**
 * Database Connection Class
 * Handles PostgreSQL database connections and queries with ORM-like functionality
 */
class Database
{
    private $pdo;
    private static $instance = null;
    private $config;
    private $cache;
    private $cacheEnabled;

    private function __construct()
    {
        $this->config = [
            'host' => DB_HOST,
            'port' => DB_PORT,
            'dbname' => DB_NAME,
            'user' => DB_USER,
            'password' => DB_PASS
        ];

        $this->connect();
        $this->initializeCache();
    }

    /**
     * Get singleton instance
     */
    public static function getInstance()
    {
        if (self::$instance === null) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    /**
     * Establish database connection
     */
    private function connect()
    {
        try {
            $dsn = sprintf(
                "pgsql:host=%s;port=%s;dbname=%s",
                $this->config['host'],
                $this->config['port'],
                $this->config['dbname']
            );

            $this->pdo = new \PDO($dsn, $this->config['user'], $this->config['password'], [
                \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,
                \PDO::ATTR_DEFAULT_FETCH_MODE => \PDO::FETCH_ASSOC,
                \PDO::ATTR_EMULATE_PREPARES => false,
                \PDO::ATTR_PERSISTENT => true
            ]);

            // Set timezone
            $this->pdo->exec("SET TIME ZONE 'UTC'");

            // Enable PostGIS if available
            $this->pdo->exec("CREATE EXTENSION IF NOT EXISTS postgis");

        } catch (\PDOException $e) {
            throw new \Exception("Database connection failed: " . $e->getMessage());
        }
    }

    /**
     * Get PDO instance
     */
    public function getPdo()
    {
        return $this->pdo;
    }

    /**
     * Execute a query and return results
     */
    public function query($sql, $params = [])
    {
        try {
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute($params);
            return $stmt;
        } catch (\PDOException $e) {
            throw new \Exception("Query failed: " . $e->getMessage());
        }
    }

    /**
     * Execute a query and return all results
     */
    public function fetchAll($sql, $params = [])
    {
        return $this->query($sql, $params)->fetchAll();
    }

    /**
     * Execute a query and return single result
     */
    public function fetchOne($sql, $params = [])
    {
        return $this->query($sql, $params)->fetch();
    }

    /**
     * Execute a query and return single value
     */
    public function fetchValue($sql, $params = [])
    {
        $result = $this->fetchOne($sql, $params);
        return $result ? reset($result) : null;
    }

    /**
     * Insert data and return last insert ID
     */
    public function insert($table, $data)
    {
        $columns = implode(', ', array_keys($data));
        $placeholders = implode(', ', array_fill(0, count($data), '?'));

        $sql = "INSERT INTO {$table} ({$columns}) VALUES ({$placeholders})";

        $this->query($sql, array_values($data));

        // For PostgreSQL, get last insert ID
        return $this->pdo->lastInsertId();
    }

    /**
     * Update data
     */
    public function update($table, $data, $where, $whereParams = [])
    {
        $setParts = [];
        $params = [];

        foreach ($data as $column => $value) {
            $setParts[] = "{$column} = ?";
            $params[] = $value;
        }

        $setClause = implode(', ', $setParts);
        $sql = "UPDATE {$table} SET {$setClause} WHERE {$where}";

        $params = array_merge($params, $whereParams);

        return $this->query($sql, $params)->rowCount();
    }

    /**
     * Delete data
     */
    public function delete($table, $where, $params = [])
    {
        $sql = "DELETE FROM {$table} WHERE {$where}";
        return $this->query($sql, $params)->rowCount();
    }

    /**
     * Begin transaction
     */
    public function beginTransaction()
    {
        return $this->pdo->beginTransaction();
    }

    /**
     * Commit transaction
     */
    public function commit()
    {
        return $this->pdo->commit();
    }

    /**
     * Rollback transaction
     */
    public function rollback()
    {
        return $this->pdo->rollBack();
    }

    /**
     * Check if in transaction
     */
    public function inTransaction()
    {
        return $this->pdo->inTransaction();
    }

    /**
     * Get table columns
     */
    public function getTableColumns($table)
    {
        $sql = "SELECT column_name, data_type, is_nullable, column_default
                FROM information_schema.columns
                WHERE table_name = ? AND table_schema = 'public'
                ORDER BY ordinal_position";

        return $this->fetchAll($sql, [$table]);
    }

    /**
     * Check if table exists
     */
    public function tableExists($table)
    {
        $sql = "SELECT EXISTS (
            SELECT 1 FROM information_schema.tables
            WHERE table_name = ? AND table_schema = 'public'
        )";

        return $this->fetchValue($sql, [$table]);
    }

    /**
     * Get database size
     */
    public function getDatabaseSize()
    {
        $sql = "SELECT pg_size_pretty(pg_database_size(?)) as size";
        return $this->fetchValue($sql, [$this->config['dbname']]);
    }

    /**
     * Execute raw SQL
     */
    public function raw($sql)
    {
        return $this->pdo->exec($sql);
    }

    /**
     * Initialize cache system
     */
    private function initializeCache()
    {
        $this->cacheEnabled = defined('CACHE_DRIVER') && CACHE_DRIVER === 'redis';

        if ($this->cacheEnabled) {
            try {
                $this->cache = new RedisCache(
                    REDIS_HOST ?? 'localhost',
                    REDIS_PORT ?? 6379,
                    null, // password
                    0     // database
                );

                if (!$this->cache->isAvailable()) {
                    $this->cacheEnabled = false;
                    error_log('Redis cache not available, falling back to no cache');
                }
            } catch (\Exception $e) {
                $this->cacheEnabled = false;
                error_log('Failed to initialize Redis cache: ' . $e->getMessage());
            }
        }
    }

    /**
     * Execute cached query
     */
    public function fetchAllCached($sql, $params = [], $cacheKey = null, $ttl = null)
    {
        if (!$this->cacheEnabled || !$cacheKey) {
            return $this->fetchAll($sql, $params);
        }

        // Try to get from cache first
        $cached = $this->cache->get($cacheKey);
        if ($cached !== null) {
            return $cached;
        }

        // Execute query and cache result
        $result = $this->fetchAll($sql, $params);
        $this->cache->set($cacheKey, $result, $ttl ?? CACHE_TTL);

        return $result;
    }

    /**
     * Execute cached single row query
     */
    public function fetchOneCached($sql, $params = [], $cacheKey = null, $ttl = null)
    {
        if (!$this->cacheEnabled || !$cacheKey) {
            return $this->fetchOne($sql, $params);
        }

        // Try to get from cache first
        $cached = $this->cache->get($cacheKey);
        if ($cached !== null) {
            return $cached;
        }

        // Execute query and cache result
        $result = $this->fetchOne($sql, $params);
        $this->cache->set($cacheKey, $result, $ttl ?? CACHE_TTL);

        return $result;
    }

    /**
     * Execute cached value query
     */
    public function fetchValueCached($sql, $params = [], $cacheKey = null, $ttl = null)
    {
        if (!$this->cacheEnabled || !$cacheKey) {
            return $this->fetchValue($sql, $params);
        }

        // Try to get from cache first
        $cached = $this->cache->get($cacheKey);
        if ($cached !== null) {
            return $cached;
        }

        // Execute query and cache result
        $result = $this->fetchValue($sql, $params);
        $this->cache->set($cacheKey, $result, $ttl ?? CACHE_TTL);

        return $result;
    }

    /**
     * Invalidate cache by pattern
     */
    public function invalidateCache($pattern)
    {
        if (!$this->cacheEnabled) {
            return;
        }

        try {
            // Get all keys matching pattern
            $keys = $this->cache->getStats();
            // Note: This is a simplified implementation
            // In production, you might want to use Redis SCAN or KEYS with pattern matching
            $this->cache->clear(); // Clear all for now
        } catch (\Exception $e) {
            error_log('Failed to invalidate cache: ' . $e->getMessage());
        }
    }

    /**
     * Clear all cache
     */
    public function clearCache()
    {
        if ($this->cacheEnabled) {
            $this->cache->clear();
        }
    }

    /**
     * Get cache statistics
     */
    public function getCacheStats()
    {
        if (!$this->cacheEnabled) {
            return ['enabled' => false];
        }

        return array_merge(
            ['enabled' => true],
            $this->cache->getStats()
        );
    }

    /**
     * Check if cache is enabled
     */
    public function isCacheEnabled()
    {
        return $this->cacheEnabled;
    }

    /**
     * Generate cache key for query
     */
    public function generateCacheKey($sql, $params = [])
    {
        return 'query:' . md5($sql . serialize($params));
    }

    /**
     * Warm up cache for common queries
     */
    public function warmupCache()
    {
        if (!$this->cacheEnabled) {
            return;
        }

        // Warm up common queries
        try {
            // Cache active routes
            $routes = $this->fetchAllCached(
                "SELECT id, name, start_location, end_location FROM routes WHERE is_active = true",
                [],
                'routes:active',
                3600
            );

            // Cache transport providers
            $providers = $this->fetchAllCached(
                "SELECT id, name, code, type FROM transport_providers WHERE is_active = true",
                [],
                'providers:active',
                3600
            );

            // Cache fare schemes
            $fareSchemes = $this->fetchAllCached(
                "SELECT id, name, provider_id FROM fare_schemes WHERE is_active = true",
                [],
                'fare_schemes:active',
                1800
            );

            error_log('Cache warmup completed successfully');

        } catch (\Exception $e) {
            error_log('Cache warmup failed: ' . $e->getMessage());
        }
    }
}
?>
