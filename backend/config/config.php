<?php
/**
 * TPT Transport Configuration
 */

// Load the repo-root .env file, if present, before anything reads getenv().
// createImmutable never overrides a variable that is already set, so Docker Compose, the shell
// and CI always win. The file is optional: in the container the repo root is not mounted.
$vendorAutoload = __DIR__ . '/../vendor/autoload.php';
if (is_file($vendorAutoload)) {
    require_once $vendorAutoload;
}
if (class_exists(\Dotenv\Dotenv::class) && is_file(dirname(__DIR__, 2) . '/.env')) {
    // "Unsafe" here means the values are also written with putenv(), which config reads via getenv().
    // It still never overrides a variable that is already set.
    \Dotenv\Dotenv::createUnsafeImmutable(dirname(__DIR__, 2))->safeLoad();
}

/**
 * Parse a boolean env flag. "false", "0", "no", "off" and "" are false;
 * "true", "1", "yes", "on" are true. A bare getenv() ?: default would treat "false" as truthy.
 */
function env_bool(string $name, bool $default): bool
{
    $raw = getenv($name);
    if ($raw === false || trim($raw) === '') {
        return $default;
    }
    $parsed = filter_var($raw, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
    return $parsed ?? $default;
}

// Database configuration
define('DB_HOST', getenv('DB_HOST') ?: 'localhost');
define('DB_PORT', getenv('DB_PORT') ?: '5432');
define('DB_NAME', getenv('DB_NAME') ?: 'tpt_transport');
define('DB_USER', getenv('DB_USER') ?: 'postgres');
define('DB_PASS', getenv('DB_PASS') ?: '');

// JWT configuration
define('JWT_SECRET', getenv('JWT_SECRET') ?: 'your-secret-key-change-in-production');
define('JWT_EXPIRY', getenv('JWT_EXPIRY') ?: 3600); // 1 hour

// Refuse to run in production with a missing secret or a known development default.
// Each entry: env var name => the development placeholders that must never reach production.
$productionSecrets = [
    'JWT_SECRET' => ['', 'your-secret-key-change-in-production', 'dev-only-jwt-secret-change-me-0123456789abcdef'],
    'ENCRYPTION_MASTER_KEY' => ['', 'dev-only-encryption-key-change-me'],
    'QR_TICKET_SIGNING_KEY' => ['', 'dev-only-qr-key-change-me'],
    'DB_PASS' => ['postgres'],
];
if (strtolower((string) getenv('APP_ENV')) === 'production') {
    $misconfigured = [];
    foreach ($productionSecrets as $name => $placeholders) {
        $value = (string) getenv($name);
        if (in_array($value, $placeholders, true)) {
            $misconfigured[] = $name;
        }
    }
    if ($misconfigured) {
        error_log('[TPT] FATAL: these must be set to non-default values in production: ' . implode(', ', $misconfigured));
        http_response_code(500);
        header('Content-Type: application/json');
        echo json_encode(['status' => 'error', 'message' => 'Server misconfigured']);
        exit(1);
    }
}

// Application configuration
define('APP_ENV', getenv('APP_ENV') ?: 'development');
define('APP_URL', getenv('APP_URL') ?: 'http://localhost:8000');
define('API_VERSION', 'v1');

// Payment configuration
define('STRIPE_PUBLIC_KEY', getenv('STRIPE_PUBLIC_KEY') ?: '');
define('STRIPE_SECRET_KEY', getenv('STRIPE_SECRET_KEY') ?: '');
define('PAYPAL_CLIENT_ID', getenv('PAYPAL_CLIENT_ID') ?: '');
define('PAYPAL_CLIENT_SECRET', getenv('PAYPAL_CLIENT_SECRET') ?: '');

// File upload configuration
define('UPLOAD_PATH', __DIR__ . '/../storage/uploads/');
define('MAX_FILE_SIZE', 5 * 1024 * 1024); // 5MB

// Rate limiting
define('RATE_LIMIT_REQUESTS', 100); // requests per window
define('RATE_LIMIT_WINDOW', 60); // seconds

// Email configuration
define('SMTP_HOST', getenv('SMTP_HOST') ?: 'smtp.gmail.com');
define('SMTP_PORT', getenv('SMTP_PORT') ?: 587);
define('SMTP_USER', getenv('SMTP_USER') ?: '');
define('SMTP_PASS', getenv('SMTP_PASS') ?: '');

// Logging
define('LOG_LEVEL', getenv('LOG_LEVEL') ?: 'INFO');
define('LOG_FILE', __DIR__ . '/../storage/logs/app.log');

// CORS configuration
define('ALLOWED_ORIGINS', getenv('ALLOWED_ORIGINS') ?: 'http://localhost:8000'); // comma-separated; '*' only if set explicitly

// Security
define('BCRYPT_COST', 12);
define('SESSION_LIFETIME', 7200); // 2 hours
define('SESSION_DRIVER', getenv('SESSION_DRIVER') ?: 'redis');

// External APIs
define('GOOGLE_MAPS_API_KEY', getenv('GOOGLE_MAPS_API_KEY') ?: '');
define('OPENWEATHER_API_KEY', getenv('OPENWEATHER_API_KEY') ?: '');

// Feature flags
define('ENABLE_CROWDSOURCING', env_bool('ENABLE_CROWDSOURCING', true));
define('ENABLE_AUTO_CHECKIN', env_bool('ENABLE_AUTO_CHECKIN', true));
define('ENABLE_OFFLINE_MODE', env_bool('ENABLE_OFFLINE_MODE', true));

// Cache configuration
define('CACHE_DRIVER', getenv('CACHE_DRIVER') ?: 'file');
define('CACHE_TTL', getenv('CACHE_TTL') ?: 3600); // 1 hour
define('REDIS_HOST', getenv('REDIS_HOST') ?: 'localhost');
define('REDIS_PORT', getenv('REDIS_PORT') ?: 6379);
define('REDIS_PASSWORD', getenv('REDIS_PASSWORD') ?: null);
define('REDIS_DATABASE', (int) (getenv('REDIS_DATABASE') ?: 1));

// Connection pooling configuration
// Off by default: Database::getPdo() checks a connection out of the pool but nothing
// returns it, so the pool is exhausted after 20 queries per process. Enable only after
// connection release is wired up in Database.
define('USE_CONNECTION_POOL', env_bool('USE_CONNECTION_POOL', false));

// Slow query logging configuration
define('SLOW_QUERY_THRESHOLD', getenv('SLOW_QUERY_THRESHOLD') ?: 1000); // milliseconds

// HTTP compression configuration
define('ENABLE_GZIP_COMPRESSION', env_bool('ENABLE_GZIP_COMPRESSION', true));

// Queue configuration
define('QUEUE_DRIVER', getenv('QUEUE_DRIVER') ?: 'database');
define('QUEUE_CONNECTION', getenv('QUEUE_CONNECTION') ?: 'pgsql');

// CDN configuration
define('CDN_ENABLED', env_bool('CDN_ENABLED', false));
define('CDN_URL', getenv('CDN_URL') ?: '');
define('CDN_STATIC_ASSETS', env_bool('CDN_STATIC_ASSETS', true));
?>
