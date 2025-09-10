<?php
/**
 * TPT Transport API
 * Main entry point for the REST API
 */

// Enable error reporting for development
ini_set('display_errors', 1);
ini_set('display_startup_errors', 1);
error_reporting(E_ALL);

// Set headers for CORS and JSON
header('Content-Type: application/json');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, POST, PUT, DELETE, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Authorization, X-Requested-With');

// Handle preflight OPTIONS request
if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit();
}

// Include configuration and autoloader
require_once __DIR__ . '/config/config.php';
require_once __DIR__ . '/src/autoload.php';

// Initialize the application
$app = new TPT\Api\Application();

// Get the request method and path
$method = $_SERVER['REQUEST_METHOD'];
$requestUri = $_SERVER['REQUEST_URI'];

// Remove query string from URI
if (strpos($requestUri, '?') !== false) {
    $requestUri = substr($requestUri, 0, strpos($requestUri, '?'));
}

// Remove base path if needed
$basePath = '/api'; // Adjust based on your deployment
if (strpos($requestUri, $basePath) === 0) {
    $requestUri = substr($requestUri, strlen($basePath));
}

// Route the request
try {
    $response = $app->handleRequest($method, $requestUri);

    // Set HTTP status code
    http_response_code($response['status'] ?? 200);

    // Output JSON response
    echo json_encode($response['data'] ?? $response);

} catch (Exception $e) {
    // Handle exceptions
    http_response_code(500);
    echo json_encode([
        'error' => 'Internal Server Error',
        'message' => $e->getMessage()
    ]);
}
?>
