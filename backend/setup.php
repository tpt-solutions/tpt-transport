<?php
/**
 * TPT Transport Database Setup Script
 * Initializes PostgreSQL database and runs schema
 */

require_once __DIR__ . '/config/config.php';
require_once __DIR__ . '/src/autoload.php';

use TPT\Core\Database;
use TPT\Core\Logger;

class DatabaseSetup
{
    private $db;
    private $logger;

    public function __construct()
    {
        $this->logger = new Logger();
        $this->db = null;
    }

    /**
     * Run database setup
     */
    public function run()
    {
        try {
            $this->logger->info('Starting database setup...');

            // Check PostgreSQL connection
            $this->checkPostgresConnection();

            // Create database if it doesn't exist
            $this->createDatabaseIfNotExists();

            // Connect to the database
            $this->connectToDatabase();

            // Run schema
            $this->runSchema();

            // Run seed data
            $this->runSeedData();

            // Initialize RBAC system
            $this->initializeRBAC();

            $this->logger->info('Database setup completed successfully!');
            echo "Database setup completed successfully!\n";

        } catch (Exception $e) {
            $this->logger->error('Database setup failed: ' . $e->getMessage());
            echo "Database setup failed: " . $e->getMessage() . "\n";
            exit(1);
        }
    }

    /**
     * Check PostgreSQL connection
     */
    private function checkPostgresConnection()
    {
        $this->logger->info('Checking PostgreSQL connection...');

        $dsn = "pgsql:host=" . DB_HOST . ";port=" . DB_PORT . ";dbname=postgres";
        $pdo = new PDO($dsn, DB_USER, DB_PASS);
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

        $this->logger->info('PostgreSQL connection successful');
    }

    /**
     * Create database if it doesn't exist
     */
    private function createDatabaseIfNotExists()
    {
        $this->logger->info('Checking if database exists...');

        $dsn = "pgsql:host=" . DB_HOST . ";port=" . DB_PORT . ";dbname=postgres";
        $pdo = new PDO($dsn, DB_USER, DB_PASS);
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

        $stmt = $pdo->query("SELECT 1 FROM pg_database WHERE datname = '" . DB_NAME . "'");
        $exists = $stmt->fetchColumn();

        if (!$exists) {
            $this->logger->info('Creating database: ' . DB_NAME);
            $pdo->exec("CREATE DATABASE " . DB_NAME);
            echo "Database '" . DB_NAME . "' created.\n";
        } else {
            $this->logger->info('Database already exists: ' . DB_NAME);
        }
    }

    /**
     * Connect to the database
     */
    private function connectToDatabase()
    {
        $this->logger->info('Connecting to database: ' . DB_NAME);
        $this->db = Database::getInstance();
    }

    /**
     * Run database migrations
     */
    private function runSchema()
    {
        $this->logger->info('Running database migrations...');

        $migration = new \TPT\Core\Migration();
        $migration->migrate();

        $this->logger->info('Migrations completed');
    }

    /**
     * Run seed data
     */
    private function runSeedData()
    {
        $this->logger->info('Running seed data...');

        $seedPath = __DIR__ . '/../database/seed.php';

        if (file_exists($seedPath)) {
            require_once $seedPath;
            echo "Seed data loaded.\n";
        } else {
            $this->logger->warning('Seed file not found: ' . $seedPath);
        }
    }

    /**
     * Initialize RBAC system
     */
    private function initializeRBAC()
    {
        $this->logger->info('Initializing RBAC system...');

        try {
            $rbac = new \TPT\Core\RBAC($this->db);
            $rbac->initializeSystemRoles();
            echo "RBAC system initialized.\n";
        } catch (\Exception $e) {
            $this->logger->warning('RBAC initialization failed: ' . $e->getMessage());
            echo "Warning: RBAC initialization failed.\n";
        }
    }
}

// Run setup only from the command line. The web root is backend/, so this file is also
// reachable over HTTP; a web request must never create the schema or seed default accounts.
if (PHP_SAPI === 'cli' && basename(__FILE__) === basename($_SERVER['PHP_SELF'] ?? __FILE__)) {
    $setup = new DatabaseSetup();
    $setup->run();
} elseif (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
?>
