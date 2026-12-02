<?php
namespace TPT\Core;

use TPT\Core\Cache\RedisCache;
use TPT\Core\Cache\CacheInterface;
use TPT\Core\Database\ConnectionPool;

/**
 * Database Connection Class
 * Handles PostgreSQL database connections and queries with ORM-like functionality
 * Uses connection pooling for better performance and scalability
 */
class Database
{
    private $pdo;
    private static $instance = null;
    private $config;
    private $cache;
    private $cacheEnabled;
    private $connectionPool;
    private $useConnectionPool;
    private $transactionConnection;
    /** Open transaction depth; nested begin/commit/rollback use savepoints */
    private $transactionLevel = 0;
    private $logger;
    private $slowQueryThreshold;

    private function __construct()
    {
        $this->config = [
            'host' => DB_HOST,
            'port' => DB_PORT,
            'dbname' => DB_NAME,
            'user' => DB_USER,
            'password' => DB_PASS
        ];

        // Check if connection pooling is enabled
        $this->useConnectionPool = defined('USE_CONNECTION_POOL') ? USE_CONNECTION_POOL : true;

        // Set slow query threshold (default 1000ms)
        $this->slowQueryThreshold = defined('SLOW_QUERY_THRESHOLD') ? SLOW_QUERY_THRESHOLD : 1000;

        if ($this->useConnectionPool) {
            $this->initializeConnectionPool();
        } else {
            $this->connect();
        }

        $this->initializeCache();
        $this->initializeLogger();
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
     * Initialize connection pool
     */
    private function initializeConnectionPool()
    {
        try {
            $this->connectionPool = new ConnectionPool($this->config, 20, 5);
        } catch (\Exception $e) {
            error_log('Failed to initialize connection pool, falling back to single connection: ' . $e->getMessage());
            $this->useConnectionPool = false;
            $this->connect();
        }
    }

    /**
     * Establish database connection (fallback method)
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
     * Prepare a statement (PDOStatement): ->execute($params), ->fetchAll(), ->fetch().
     * Controllers written against PDO use this; the transaction-aware helpers are on this class.
     */
    public function prepare($sql)
    {
        return $this->getPdo()->prepare($sql);
    }

    /**
     * Get PDO instance
     */
    public function getPdo()
    {
        if ($this->useConnectionPool && $this->connectionPool) {
            return $this->connectionPool->getConnection();
        }
        return $this->pdo;
    }

    /**
     * Execute a query and return results
     */
    public function query($sql, $params = [])
    {
        return $this->executeQueryWithTiming($sql, $params);
    }

    /**
     * Run a statement that does not return rows (DDL, INSERT/UPDATE/DELETE).
     * Unparameterised SQL goes through exec() so multi-statement migration files work.
     */
    public function execute($sql, $params = [])
    {
        $pdo = $this->getPdo();
        if (empty($params)) {
            return $pdo->exec($sql) !== false;
        }
        $stmt = $pdo->prepare($sql);
        return $stmt->execute($this->normalizeParams($params));
    }

    /**
     * Execute a query and return all results
     */
    public function fetchAll($sql, $params = [])
    {
        return $this->executeQueryWithTiming($sql, $params)->fetchAll();
    }

    /**
     * Execute a query and return single result
     */
    public function fetchOne($sql, $params = [])
    {
        return $this->executeQueryWithTiming($sql, $params)->fetch();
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
        $placeholders = [];
        $params = [];
        foreach ($data as $value) {
            if ($value instanceof SqlExpr) {
                $placeholders[] = $value->sql;
                array_push($params, ...$value->params);
            } else {
                $placeholders[] = '?';
                $params[] = $value;
            }
        }
        $placeholders = implode(', ', $placeholders);

        $sql = "INSERT INTO {$table} ({$columns}) VALUES ({$placeholders})";

        // Primary keys are UUIDs generated by the database, so there is no sequence for
        // lastInsertId() to read (PDO raises "lastval is not yet defined"). Use RETURNING instead.
        if ($this->tableHasIdColumn($table)) {
            return $this->query($sql . ' RETURNING id', $params)->fetchColumn();
        }

        $this->query($sql, $params);
        return null;
    }

    /**
     * Whether the table has an id column (cached per table for the process)
     */
    private function tableHasIdColumn($table)
    {
        static $cache = [];

        if (!array_key_exists($table, $cache)) {
            $cache[$table] = false;
            foreach ($this->getTableColumns($table) as $column) {
                if ($column['column_name'] === 'id') {
                    $cache[$table] = true;
                    break;
                }
            }
        }

        return $cache[$table];
    }

    /**
     * Update data
     */
    public function update($table, $data, $where, $whereParams = [])
    {
        $setParts = [];
        $params = [];

        foreach ($data as $column => $value) {
            // Several callers pass 'NOW()' as a value. Bound as text it is an invalid
            // timestamp, so the exact constants are inlined. Only code-written literals
            // match; request data is always bound.
            if ($value === 'NOW()' || $value === 'CURRENT_TIMESTAMP') {
                $setParts[] = "{$column} = {$value}";
                continue;
            }
            if ($value instanceof SqlExpr) {
                $setParts[] = "{$column} = {$value->sql}";
                array_push($params, ...$value->params);
                continue;
            }
            $setParts[] = "{$column} = ?";
            $params[] = $value;
        }

        // $where is either a SQL fragment with $whereParams, or ['column' => value] pairs.
        // Several callers (AuthManager, JWTHandler, MFAManager) pass the array form.
        if (is_array($where)) {
            $whereParts = [];
            $whereParams = [];
            foreach ($where as $column => $value) {
                $whereParts[] = "{$column} = ?";
                $whereParams[] = $value;
            }
            $where = implode(' AND ', $whereParts);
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
        // Nested begin: PDO cannot nest, so the inner unit of work becomes a savepoint.
        // Without this, PaymentManager/CreditBalance transfers (deduct + add inside one
        // transaction) failed on the first nested call.
        if ($this->transactionLevel > 0) {
            $this->txConnection()->exec('SAVEPOINT tpt_sp_' . $this->transactionLevel);
            $this->transactionLevel++;
            return true;
        }

        if ($this->useConnectionPool && $this->connectionPool) {
            $connection = $this->connectionPool->getConnection();
            $result = $connection->beginTransaction();
            // Store the connection for the duration of the transaction
            $this->transactionConnection = $connection;
        } else {
            $result = $this->pdo->beginTransaction();
        }

        if ($result) {
            $this->transactionLevel = 1;
        }
        return $result;
    }

    /**
     * Commit transaction (the outermost commit ends it; nested commits release their savepoint)
     */
    public function commit()
    {
        if ($this->transactionLevel > 1) {
            $this->transactionLevel--;
            $this->txConnection()->exec('RELEASE SAVEPOINT tpt_sp_' . $this->transactionLevel);
            return true;
        }

        $this->transactionLevel = 0;
        if ($this->useConnectionPool && $this->connectionPool && isset($this->transactionConnection)) {
            $result = $this->transactionConnection->commit();
            $this->connectionPool->returnConnection($this->transactionConnection);
            unset($this->transactionConnection);
            return $result;
        }
        return $this->pdo->commit();
    }

    /**
     * Rollback transaction. A nested rollback undoes only its own savepoint; the outermost
     * one ends the transaction. With no transaction open it does nothing (returns false).
     */
    public function rollback()
    {
        if ($this->transactionLevel > 1) {
            $this->transactionLevel--;
            $this->txConnection()->exec('ROLLBACK TO SAVEPOINT tpt_sp_' . $this->transactionLevel);
            return true;
        }

        if ($this->transactionLevel === 0) {
            return false;
        }

        $this->transactionLevel = 0;
        if ($this->useConnectionPool && $this->connectionPool && isset($this->transactionConnection)) {
            $result = $this->transactionConnection->rollBack();
            $this->connectionPool->returnConnection($this->transactionConnection);
            unset($this->transactionConnection);
            return $result;
        }
        return $this->pdo->rollBack();
    }

    /** Connection that holds the current transaction (pooled connection, or the main PDO) */
    private function txConnection()
    {
        if ($this->useConnectionPool && $this->connectionPool && isset($this->transactionConnection)) {
            return $this->transactionConnection;
        }
        return $this->pdo;
    }

    /**
     * Check if in transaction
     */
    public function inTransaction()
    {
        if ($this->useConnectionPool && $this->connectionPool && isset($this->transactionConnection)) {
            return $this->transactionConnection->inTransaction();
        }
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
     * Initialize logger
     */
    private function initializeLogger()
    {
        // Create a simple logger instance for slow query logging
        $this->logger = new class {
            public function log($level, $message, $context = []) {
                $timestamp = date('Y-m-d H:i:s');
                $contextStr = empty($context) ? '' : ' ' . json_encode($context);
                $logEntry = sprintf("[%s] %s: %s%s\n", $timestamp, $level, $message, $contextStr);
                error_log($logEntry);
            }
        };
    }

    /**
     * Log slow query
     */
    private function logSlowQuery($sql, $params, $executionTime)
    {
        if ($executionTime > $this->slowQueryThreshold) {
            $this->logger->log('WARNING', 'Slow Query Detected', [
                'query' => $sql,
                'params' => $params,
                'execution_time_ms' => $executionTime,
                'threshold_ms' => $this->slowQueryThreshold,
                'backtrace' => debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 3)
            ]);
        }
    }

    /**
     * Execute query with timing
     */
    /**
     * Bind booleans as 't'/'f'. PDO turns false into '', which PostgreSQL rejects for boolean columns.
     */
    private function normalizeParams(array $params)
    {
        return array_map(static function ($value) {
            return is_bool($value) ? ($value ? 't' : 'f') : $value;
        }, $params);
    }

    private function executeQueryWithTiming($sql, $params = [])
    {
        $params = $this->normalizeParams($params);
        $startTime = microtime(true);

        try {
            if ($this->useConnectionPool && $this->connectionPool) {
                // Use connection pool
                $connection = $this->connectionPool->getConnection();
                $stmt = $connection->prepare($sql);
                $stmt->execute($params);
                $this->connectionPool->returnConnection($connection);
            } else {
                // Use single connection
                $stmt = $this->pdo->prepare($sql);
                $stmt->execute($params);
            }
            
            $endTime = microtime(true);
            $executionTime = ($endTime - $startTime) * 1000; // Convert to milliseconds
            
            // Log slow query if needed
            $this->logSlowQuery($sql, $params, $executionTime);
            
            return $stmt;
        } catch (\PDOException $e) {
            $endTime = microtime(true);
            $executionTime = ($endTime - $startTime) * 1000;
            
            // Log failed query
            $this->logger->log('ERROR', 'Query Failed', [
                'query' => $sql,
                'params' => $params,
                'execution_time_ms' => $executionTime,
                'error' => $e->getMessage()
            ]);
            
            throw new \Exception("Query failed: " . $e->getMessage());
        }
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
