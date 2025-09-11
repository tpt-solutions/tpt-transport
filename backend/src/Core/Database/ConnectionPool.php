<?php
namespace TPT\Core\Database;

use PDO;
use PDOException;

/**
 * Database Connection Pool
 * Manages a pool of database connections for better performance
 */
class ConnectionPool
{
    private $pool = [];
    private $config;
    private $maxConnections;
    private $minConnections;
    private $connectionTimeout;
    private $available = [];
    private $inUse = [];
    private $lastUsed = [];

    public function __construct($config = [], $maxConnections = 10, $minConnections = 2)
    {
        $this->config = array_merge([
            'host' => DB_HOST ?? 'localhost',
            'port' => DB_PORT ?? 5432,
            'dbname' => DB_NAME ?? 'tpt_transport',
            'user' => DB_USER ?? 'postgres',
            'password' => DB_PASS ?? '',
            'charset' => 'utf8'
        ], $config);

        $this->maxConnections = $maxConnections;
        $this->minConnections = $minConnections;
        $this->connectionTimeout = 300; // 5 minutes

        $this->initializePool();
    }

    /**
     * Initialize the connection pool
     */
    private function initializePool()
    {
        for ($i = 0; $i < $this->minConnections; $i++) {
            $connection = $this->createConnection();
            if ($connection) {
                $this->available[] = $connection;
                $this->lastUsed[spl_object_hash($connection)] = time();
            }
        }
    }

    /**
     * Get a connection from the pool
     */
    public function getConnection()
    {
        // Try to get an available connection
        if (!empty($this->available)) {
            $connection = array_pop($this->available);
            $connectionId = spl_object_hash($connection);

            // Check if connection is still valid
            if ($this->isConnectionValid($connection)) {
                $this->inUse[$connectionId] = $connection;
                $this->lastUsed[$connectionId] = time();
                return $connection;
            } else {
                // Connection is invalid, create a new one
                unset($this->lastUsed[$connectionId]);
                return $this->createConnection(true);
            }
        }

        // Create new connection if pool is not full
        if (count($this->inUse) + count($this->available) < $this->maxConnections) {
            return $this->createConnection(true);
        }

        // Wait for an available connection
        return $this->waitForConnection();
    }

    /**
     * Return a connection to the pool
     */
    public function returnConnection($connection)
    {
        $connectionId = spl_object_hash($connection);

        if (isset($this->inUse[$connectionId])) {
            unset($this->inUse[$connectionId]);

            // Check if connection is still valid before returning to pool
            if ($this->isConnectionValid($connection)) {
                $this->available[] = $connection;
                $this->lastUsed[$connectionId] = time();
            } else {
                // Connection is invalid, don't return to pool
                unset($this->lastUsed[$connectionId]);
            }
        }
    }

    /**
     * Create a new database connection
     */
    private function createConnection($addToInUse = false)
    {
        try {
            $dsn = sprintf(
                "pgsql:host=%s;port=%s;dbname=%s",
                $this->config['host'],
                $this->config['port'],
                $this->config['dbname']
            );

            $connection = new PDO($dsn, $this->config['user'], $this->config['password'], [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES => false,
                PDO::ATTR_PERSISTENT => true
            ]);

            // Set timezone
            $connection->exec("SET TIME ZONE 'UTC'");

            // Enable PostGIS if available
            $connection->exec("CREATE EXTENSION IF NOT EXISTS postgis");

            $connectionId = spl_object_hash($connection);

            if ($addToInUse) {
                $this->inUse[$connectionId] = $connection;
            }

            $this->lastUsed[$connectionId] = time();

            return $connection;

        } catch (PDOException $e) {
            error_log('Failed to create database connection: ' . $e->getMessage());
            return null;
        }
    }

    /**
     * Check if a connection is still valid
     */
    private function isConnectionValid($connection)
    {
        try {
            $stmt = $connection->query('SELECT 1');
            return $stmt !== false;
        } catch (PDOException $e) {
            return false;
        }
    }

    /**
     * Wait for an available connection
     */
    private function waitForConnection()
    {
        $startTime = microtime(true);
        $timeout = 5.0; // 5 seconds timeout

        while ((microtime(true) - $startTime) < $timeout) {
            if (!empty($this->available)) {
                return $this->getConnection();
            }
            usleep(10000); // Sleep for 10ms
        }

        throw new PDOException('Connection pool timeout: no available connections');
    }

    /**
     * Clean up expired connections
     */
    public function cleanup()
    {
        $now = time();
        $expired = [];

        // Find expired connections
        foreach ($this->lastUsed as $connectionId => $lastUsed) {
            if (($now - $lastUsed) > $this->connectionTimeout) {
                $expired[] = $connectionId;
            }
        }

        // Remove expired connections from available pool
        foreach ($this->available as $key => $connection) {
            $connectionId = spl_object_hash($connection);
            if (in_array($connectionId, $expired)) {
                unset($this->available[$key]);
                unset($this->lastUsed[$connectionId]);
            }
        }

        // Log cleanup
        if (!empty($expired)) {
            error_log('Cleaned up ' . count($expired) . ' expired database connections');
        }
    }

    /**
     * Get pool statistics
     */
    public function getStats()
    {
        return [
            'total_connections' => count($this->inUse) + count($this->available),
            'available_connections' => count($this->available),
            'in_use_connections' => count($this->inUse),
            'max_connections' => $this->maxConnections,
            'min_connections' => $this->minConnections
        ];
    }

    /**
     * Close all connections
     */
    public function closeAll()
    {
        $this->available = [];
        $this->inUse = [];
        $this->lastUsed = [];
    }

    /**
     * Execute a query with automatic connection management
     */
    public function executeQuery($sql, $params = [])
    {
        $connection = $this->getConnection();

        try {
            $stmt = $connection->prepare($sql);
            $stmt->execute($params);
            return $stmt;
        } finally {
            $this->returnConnection($connection);
        }
    }

    /**
     * Execute a transaction with automatic connection management
     */
    public function executeTransaction(callable $callback)
    {
        $connection = $this->getConnection();

        try {
            $connection->beginTransaction();
            $result = $callback($connection);
            $connection->commit();
            return $result;
        } catch (PDOException $e) {
            $connection->rollBack();
            throw $e;
        } finally {
            $this->returnConnection($connection);
        }
    }
}
