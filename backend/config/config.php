<?php
/**
 * TPT Transport Configuration
 */

// Database configuration
define('DB_HOST', getenv('DB_HOST') ?: 'localhost');
define('DB_PORT', getenv('DB_PORT') ?: '5432');
define('DB_NAME', getenv('DB_NAME') ?: 'tpt_transport');
define('DB_USER', getenv('DB_USER') ?: 'postgres');
define('DB_PASS', getenv('DB_PASS') ?: '');

// JWT configuration
define('JWT_SECRET', getenv('JWT_SECRET') ?: 'your-secret-key-change-in-production');
define('JWT_EXPIRY', getenv('JWT_EXPIRY') ?: 3600); // 1 hour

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
define('ALLOWED_ORIGINS', getenv('ALLOWED_ORIGINS') ?: '*');

// Security
define('BCRYPT_COST', 12);
define('SESSION_LIFETIME', 7200); // 2 hours
define('SESSION_DRIVER', getenv('SESSION_DRIVER') ?: 'redis');

// External APIs
define('GOOGLE_MAPS_API_KEY', getenv('GOOGLE_MAPS_API_KEY') ?: '');
define('OPENWEATHER_API_KEY', getenv('OPENWEATHER_API_KEY') ?: '');

// Feature flags
define('ENABLE_CROWDSOURCING', getenv('ENABLE_CROWDSOURCING') ?: true);
define('ENABLE_AUTO_CHECKIN', getenv('ENABLE_AUTO_CHECKIN') ?: true);
define('ENABLE_OFFLINE_MODE', getenv('ENABLE_OFFLINE_MODE') ?: true);

// Cache configuration
define('CACHE_DRIVER', getenv('CACHE_DRIVER') ?: 'file');
define('CACHE_TTL', getenv('CACHE_TTL') ?: 3600); // 1 hour
define('REDIS_HOST', getenv('REDIS_HOST') ?: 'localhost');
define('REDIS_PORT', getenv('REDIS_PORT') ?: 6379);

// Connection pooling configuration
define('USE_CONNECTION_POOL', getenv('USE_CONNECTION_POOL') ?: true);

// Slow query logging configuration
define('SLOW_QUERY_THRESHOLD', getenv('SLOW_QUERY_THRESHOLD') ?: 1000); // milliseconds

// HTTP compression configuration
define('ENABLE_GZIP_COMPRESSION', getenv('ENABLE_GZIP_COMPRESSION') ?: true);

// Queue configuration
define('QUEUE_DRIVER', getenv('QUEUE_DRIVER') ?: 'database');
define('QUEUE_CONNECTION', getenv('QUEUE_CONNECTION') ?: 'pgsql');

// CDN configuration
define('CDN_ENABLED', getenv('CDN_ENABLED') ?: false);
define('CDN_URL', getenv('CDN_URL') ?: '');
define('CDN_STATIC_ASSETS', getenv('CDN_STATIC_ASSETS') ?: true);
?>
