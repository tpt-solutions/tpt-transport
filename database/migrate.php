<?php
/**
 * Apply all pending database migrations (database/migrations/*.php).
 *
 * Migrations are the source of truth for the schema. database/schema.sql is a
 * snapshot and is not used by CI or the test setup.
 *
 * Usage: php database/migrate.php        (reads DB_* from the environment, see .env.example)
 * Exits non-zero if any migration fails.
 */

// Locate the backend: repo layout (database/ beside backend/) or the container layout (backend copied to /var/www/html)
$backendRoot = null;
foreach ([__DIR__ . '/../backend', '/var/www/html'] as $candidate) {
    if (file_exists($candidate . '/config/config.php')) {
        $backendRoot = $candidate;
        break;
    }
}
if ($backendRoot === null) {
    fwrite(STDERR, "Cannot find backend/config/config.php
");
    exit(1);
}

require_once $backendRoot . '/config/config.php';
require_once $backendRoot . '/src/autoload.php';

try {
    (new TPT\Core\Migration())->migrate();
    fwrite(STDOUT, "Migrations applied.\n");
    exit(0);
} catch (\Throwable $e) {
    fwrite(STDERR, 'Migration failed: ' . $e->getMessage() . "\n");
    exit(1);
}
