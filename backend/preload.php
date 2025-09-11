<?php
/**
 * OPcache Preload Script for TPT Transport
 * Preloads commonly used classes to improve performance
 */

// Only run in production or when explicitly enabled
if (!defined('APP_ENV') || APP_ENV !== 'production') {
    if (!isset($_SERVER['OPCACHE_PRELOAD']) || $_SERVER['OPCACHE_PRELOAD'] !== '1') {
        return;
    }
}

// Core classes that are always needed
$criticalClasses = [
    // Core framework classes
    'TPT\\Core\\Database',
    'TPT\\Core\\Auth',
    'TPT\\Core\\Request',
    'TPT\\Core\\Response',
    'TPT\\Core\\Validator',
    'TPT\\Core\\Logger',

    // Cache classes
    'TPT\\Core\\Cache\\RedisCache',
    'TPT\\Core\\Cache\\CacheInterface',

    // Database connection pool
    'TPT\\Core\\Database\\ConnectionPool',

    // Common models
    'TPT\\Models\\User',
    'TPT\\Models\\Trip',

    // API Application
    'TPT\\Api\\Application',

    // Common controllers
    'TPT\\Api\\Controllers\\AuthController',
    'TPT\\Api\\Controllers\\UserController',
    'TPT\\Api\\Controllers\\TripController',

    // Core middleware
    'TPT\\Core\\Middleware\\AuthMiddleware',
    'TPT\\Core\\Middleware\\CorsMiddleware',
    'TPT\\Core\\Middleware\\RateLimitMiddleware',
];

// Load critical classes
foreach ($criticalClasses as $class) {
    if (class_exists($class, false)) {
        continue;
    }

    $file = __DIR__ . '/src/' . str_replace('\\', '/', $class) . '.php';
    if (file_exists($file)) {
        require_once $file;
    }
}

// Preload commonly used functions and constants
require_once __DIR__ . '/config/config.php';
require_once __DIR__ . '/src/autoload.php';

// Initialize core components that benefit from preloading
try {
    // Pre-warm database connection pool
    if (class_exists('TPT\\Core\\Database\\ConnectionPool')) {
        // Create a small pool for preloading
        $preloadPool = new TPT\Core\Database\ConnectionPool([], 2, 1);
        // The pool will be cleaned up automatically
    }

    // Pre-warm cache if available
    if (defined('CACHE_DRIVER') && CACHE_DRIVER === 'redis' && class_exists('TPT\\Core\\Cache\\RedisCache')) {
        $preloadCache = new TPT\Core\Cache\RedisCache();
        // Test cache connectivity
        $preloadCache->set('preload_test', 'ok', 60);
    }

} catch (Exception $e) {
    // Log preload errors but don't fail
    error_log('OPcache preload error: ' . $e->getMessage());
}

// Clean up preload variables
unset($criticalClasses, $class, $file, $preloadPool, $preloadCache);

echo "OPcache preload completed successfully\n";
