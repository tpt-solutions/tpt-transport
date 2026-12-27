<?php
/**
 * RBAC System Initialization Script
 * Initializes roles and permissions for the TPT Transport system
 */

// CLI only: this file sits in the web root, and a web request must not reinitialise RBAC.
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/config/config.php';
require_once __DIR__ . '/src/autoload.php';

use TPT\Core\Database;
use TPT\Core\RBAC;
use TPT\Core\Logger;

$logger = new Logger();
$db = Database::getInstance();
$rbac = new RBAC($db);

try {
    $logger->info('Starting RBAC system initialization...');

    // Initialize system roles and permissions
    $rbac->initializeSystemRoles();

    $logger->info('RBAC system initialization completed successfully!');
    echo "RBAC system initialized successfully!\n";

} catch (Exception $e) {
    $logger->error('RBAC initialization failed: ' . $e->getMessage());
    echo "RBAC initialization failed: " . $e->getMessage() . "\n";
    exit(1);
}
?>
