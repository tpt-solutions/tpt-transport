<?php
/**
 * TPT Transport API
 * Main entry point for the REST API
 */

// Errors are never shown to the client (in any environment); they are logged.
// Errors never go into the response body: printed HTML ahead of a JSON body makes the API
// response unparseable, and a warning printed before headers turns error statuses into 200.
// They go to the error log instead (stderr, so `docker logs` shows them in development).
ini_set('display_errors', '0');
ini_set('display_startup_errors', '0');
ini_set('log_errors', '1');
ini_set('error_log', 'php://stderr');
error_reporting(E_ALL);

// Enable output compression
if (!defined('APP_ENV') || APP_ENV !== 'testing') {
    ini_set('zlib.output_compression', 'On');
    ini_set('zlib.output_compression_level', '6');
}

// Include configuration and autoloader
require_once __DIR__ . '/config/config.php';
require_once __DIR__ . '/config/session.php';
require_once __DIR__ . '/src/autoload.php';

// Set headers for CORS and JSON
header('Content-Type: application/json');
// Browsers apply HSTS only over HTTPS, so this is harmless on plain HTTP in development
header('Strict-Transport-Security: max-age=31536000; includeSubDomains');
// JSON API: nothing should be rendered or loaded from a response
header("Content-Security-Policy: default-src 'none'; frame-ancestors 'none'");
// CORS: only origins listed in ALLOWED_ORIGINS (comma-separated) get an Allow-Origin header.
// A literal "*" in ALLOWED_ORIGINS is honoured only when set explicitly.
$allowedOrigins = array_filter(array_map('trim', explode(',', ALLOWED_ORIGINS)));
$requestOrigin = $_SERVER['HTTP_ORIGIN'] ?? '';
if (in_array('*', $allowedOrigins, true)) {
    header('Access-Control-Allow-Origin: *');
} elseif ($requestOrigin !== '' && in_array($requestOrigin, $allowedOrigins, true)) {
    header('Access-Control-Allow-Origin: ' . $requestOrigin);
    // Lets the browser send the auth cookies cross-origin (dev servers on another port)
    header('Access-Control-Allow-Credentials: true');
    header('Vary: Origin');
}

header('Access-Control-Allow-Methods: GET, POST, PUT, DELETE, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Authorization, X-Requested-With');

// Add security headers
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header('X-XSS-Protection: 1; mode=block');
header('Referrer-Policy: strict-origin-when-cross-origin');

// Add caching headers for static resources (if applicable)
if (isset($_SERVER['REQUEST_URI']) && preg_match('/\.(css|js|png|jpg|jpeg|gif|ico|svg|woff|woff2|ttf|eot)$/', $_SERVER['REQUEST_URI'])) {
    $maxAge = 31536000; // 1 year for static assets
    header('Cache-Control: public, max-age=' . $maxAge);
    header('Expires: ' . gmdate('D, d M Y H:i:s', time() + $maxAge) . ' GMT');
} else {
    // Dynamic content - no caching by default
    header('Cache-Control: no-cache, no-store, must-revalidate');
    header('Pragma: no-cache');
    header('Expires: 0');
}

// Handle preflight OPTIONS request
if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit();
}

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

    // Set HTTP status code (Response records it; $response['status'] is a string label)
    http_response_code(\TPT\Core\Response::getHttpStatus());

    // Output JSON response
    // Paginated responses keep their pagination block; other responses send only their data
    if (is_array($response) && array_key_exists('data', $response) && isset($response['pagination'])) {
        $body = ['data' => $response['data'], 'pagination' => $response['pagination']];
    } else {
        $body = $response['data'] ?? $response;
    }
    echo is_string($response) ? $response : json_encode($body);

} catch (Throwable $e) {
    // Log the detail server-side; never expose exception messages to clients
    error_log('[TPT] Unhandled error: ' . $e->getMessage() . ' in ' . $e->getFile() . ':' . $e->getLine());
    http_response_code(500);
    echo json_encode([
        'status' => 'error',
        'message' => 'Internal server error'
    ]);
}
?>
