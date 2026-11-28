<?php
namespace TPT\Core;

/**
 * Database Migration System
 * Handles incremental database schema changes
 */
class Migration
{
    private $db;
    private $logger;
    private $migrationsPath;

    public function __construct()
    {
        $this->db = Database::getInstance();
        $this->logger = new Logger();
        // backend/src/Core -> repo root in the repo layout, /var/www in the container layout
        $this->migrationsPath = __DIR__ . '/../../../database/migrations/';
    }

    /**
     * Run all pending migrations
     */
    public function migrate()
    {
        $this->logger->info('Starting database migrations...');

        // Create migrations table if it doesn't exist
        $this->createMigrationsTable();

        // Get executed migrations
        $executedMigrations = $this->getExecutedMigrations();

        // Get all migration files
        $migrationFiles = $this->getMigrationFiles();

        // Run pending migrations
        foreach ($migrationFiles as $file) {
            $migrationName = basename($file, '.php');

            if (!in_array($migrationName, $executedMigrations)) {
                $this->logger->info("Running migration: {$migrationName}");

                try {
                    $this->runMigration($file, $migrationName);
                    $this->logger->info("Migration completed: {$migrationName}");
                } catch (\Exception $e) {
                    $this->logger->error("Migration failed: {$migrationName} - " . $e->getMessage());
                    throw $e;
                }
            }
        }

        $this->logger->info('All migrations completed');
    }

    /**
     * Rollback last migration
     */
    public function rollback($steps = 1)
    {
        $this->logger->info("Rolling back {$steps} migration(s)...");

        // Get executed migrations in reverse order
        $executedMigrations = $this->getExecutedMigrations(true);

        for ($i = 0; $i < $steps && $i < count($executedMigrations); $i++) {
            $migrationName = $executedMigrations[$i]['migration'];
            $batch = $executedMigrations[$i]['batch'];

            $this->logger->info("Rolling back migration: {$migrationName}");

            try {
                $this->rollbackMigration($migrationName);
                $this->db->execute("DELETE FROM migrations WHERE migration = ?", [$migrationName]);
                $this->logger->info("Rollback completed: {$migrationName}");
            } catch (\Exception $e) {
                $this->logger->error("Rollback failed: {$migrationName} - " . $e->getMessage());
                throw $e;
            }
        }

        $this->logger->info('Rollback completed');
    }

    /**
     * Create migrations table
     */
    private function createMigrationsTable()
    {
        $sql = "
            CREATE TABLE IF NOT EXISTS migrations (
                id SERIAL PRIMARY KEY,
                migration VARCHAR(255) NOT NULL UNIQUE,
                batch INTEGER NOT NULL,
                executed_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP
            );
        ";

        $this->db->execute($sql);
    }

    /**
     * Get list of executed migrations
     */
    private function getExecutedMigrations($withBatch = false)
    {
        $sql = $withBatch
            ? "SELECT migration, batch FROM migrations ORDER BY id DESC"
            : "SELECT migration FROM migrations ORDER BY id";

        $result = $this->db->fetchAll($sql);

        return $withBatch ? $result : array_column($result, 'migration');
    }

    /**
     * Get migration files
     */
    private function getMigrationFiles()
    {
        // A missing directory must not look like "no pending migrations"
        if (!is_dir($this->migrationsPath)) {
            throw new \Exception("Migrations directory not found: {$this->migrationsPath}");
        }

        $files = glob($this->migrationsPath . '*.php');
        sort($files);

        return $files;
    }

    /**
     * Run a single migration
     */
    private function runMigration($file, $migrationName)
    {
        require_once $file;

        $className = $this->getMigrationClassName($migrationName);

        if (!class_exists($className)) {
            throw new \Exception("Migration class {$className} not found in {$file}");
        }

        $migration = new $className();

        if (!method_exists($migration, 'up')) {
            throw new \Exception("Migration class {$className} must have an 'up' method");
        }

        // Run the migration
        $migration->up();

        // Record the migration
        $batch = $this->getNextBatch();
        $this->db->execute("INSERT INTO migrations (migration, batch) VALUES (?, ?)", [$migrationName, $batch]);
    }

    /**
     * Rollback a single migration
     */
    private function rollbackMigration($migrationName)
    {
        $file = $this->migrationsPath . $migrationName . '.php';

        if (!file_exists($file)) {
            throw new \Exception("Migration file not found: {$file}");
        }

        require_once $file;

        $className = $this->getMigrationClassName($migrationName);

        if (!class_exists($className)) {
            throw new \Exception("Migration class {$className} not found in {$file}");
        }

        $migration = new $className();

        if (method_exists($migration, 'down')) {
            $migration->down();
        } else {
            $this->logger->warning("Migration {$migrationName} does not have a 'down' method");
        }
    }

    /**
     * Get migration class name from file name
     */
    private function getMigrationClassName($migrationName)
    {
        // Drop the timestamp prefix (2025_09_09_000000_) so the class name starts with a letter,
        // then convert snake_case to PascalCase: create_initial_schema -> CreateInitialSchema
        $name = preg_replace('/^\d+(_\d+)*_/', '', $migrationName);
        $parts = explode('_', $name);
        $className = '';

        foreach ($parts as $part) {
            $className .= ucfirst($part);
        }

        return $className;
    }

    /**
     * Get next batch number
     */
    private function getNextBatch()
    {
        $result = $this->db->fetchOne("SELECT MAX(batch) as max_batch FROM migrations");

        return ($result['max_batch'] ?? 0) + 1;
    }

    /**
     * Create a new migration file
     */
    public function createMigration($name)
    {
        $timestamp = date('Y_m_d_H_i_s');
        $filename = $timestamp . '_' . $name . '.php';
        $filepath = $this->migrationsPath . $filename;

        if (!is_dir($this->migrationsPath)) {
            mkdir($this->migrationsPath, 0755, true);
        }

        $className = $this->getMigrationClassName($timestamp . '_' . $name);

        $template = "<?php\n\n" .
            "use TPT\\Core\\Database;\n\n" .
            "class {$className}\n" .
            "{\n" .
            "    private \$db;\n\n" .
            "    public function __construct()\n" .
            "    {\n" .
            "        \$this->db = Database::getInstance();\n" .
            "    }\n\n" .
            "    public function up()\n" .
            "    {\n" .
            "        // Add your migration SQL here\n" .
            "        \$sql = \"\n" .
            "            -- Your migration SQL\n" .
            "        \";\n\n" .
            "        \$this->db->execute(\$sql);\n" .
            "    }\n\n" .
            "    public function down()\n" .
            "    {\n" .
            "        // Add your rollback SQL here\n" .
            "        \$sql = \"\n" .
            "            -- Your rollback SQL\n" .
            "        \";\n\n" .
            "        \$this->db->execute(\$sql);\n" .
            "    }\n" .
            "}\n";

        file_put_contents($filepath, $template);

        $this->logger->info("Migration created: {$filename}");

        return $filepath;
    }

    /**
     * Get migration status
     */
    public function status()
    {
        $executed = $this->getExecutedMigrations();
        $files = $this->getMigrationFiles();

        $status = [];

        foreach ($files as $file) {
            $migrationName = basename($file, '.php');
            $status[] = [
                'migration' => $migrationName,
                'status' => in_array($migrationName, $executed) ? 'executed' : 'pending'
            ];
        }

        return $status;
    }
}
?>
