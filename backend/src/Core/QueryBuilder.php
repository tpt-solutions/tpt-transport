<?php
namespace TPT\Core;

/**
 * Read-only query builder: equality filters, get(), first(), count().
 * Used by Model::where() and Model::hasMany(). With a model class, rows come back as
 * model instances; without one, as plain arrays (for related tables).
 */
class QueryBuilder
{
    private $db;
    private $table;
    private $modelClass;
    private $conditions = [];
    private $params = [];

    public function __construct($db, $table, $modelClass = null)
    {
        $this->db = $db;
        $this->table = $table;
        $this->modelClass = $modelClass;
    }

    /**
     * Add an equality condition. Column names are validated; values are bound.
     */
    public function where($column, $value)
    {
        if (!preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $column)) {
            throw new \InvalidArgumentException("Invalid column name: $column");
        }
        $this->conditions[] = "$column = ?";
        $this->params[] = $value;
        return $this;
    }

    public function get()
    {
        $rows = $this->db->fetchAll($this->sql('*'), $this->params);
        return array_map([$this, 'toResult'], $rows ?: []);
    }

    public function first()
    {
        $rows = $this->db->fetchAll($this->sql('*') . ' LIMIT 1', $this->params);
        return $rows ? $this->toResult($rows[0]) : null;
    }

    public function count()
    {
        $row = $this->db->fetchOne($this->sql('COUNT(*) AS aggregate'), $this->params);
        return (int) ($row['aggregate'] ?? 0);
    }

    private function sql($select)
    {
        $sql = "SELECT {$select} FROM {$this->table}";
        if ($this->conditions) {
            $sql .= ' WHERE ' . implode(' AND ', $this->conditions);
        }
        return $sql;
    }

    private function toResult(array $row)
    {
        return $this->modelClass ? (new $this->modelClass())->newFromRow($row) : $row;
    }
}
