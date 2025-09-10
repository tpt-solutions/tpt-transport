<?php
namespace TPT\Core;

/**
 * Database Connection Class
 * Handles PostgreSQL database connections and queries with ORM-like functionality
 */
class Database
{
    private $pdo;
    private static $instance = null;
    private $config;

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
}
?>
