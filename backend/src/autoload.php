<?php
/**
 * TPT Transport Autoloader
 * Simple PSR-4 autoloader implementation
 */

// Composer dependencies (firebase/php-jwt, endroid/qr-code, ...). Without this the
// app cannot resolve any third-party class at runtime.
$composerAutoload = __DIR__ . '/../vendor/autoload.php';
if (file_exists($composerAutoload)) {
    require_once $composerAutoload;
}

spl_autoload_register(function ($class) {
    // Global "Models\" namespace (e.g. Models\City) lives in src/Models/
    if (strpos($class, 'Models\\') === 0) {
        $file = __DIR__ . '/' . str_replace('\\', '/', $class) . '.php';
        if (file_exists($file)) {
            require_once $file;
        }
        return;
    }

    // Only handle TPT namespace
    if (strpos($class, 'TPT\\') !== 0) {
        return;
    }

    // Remove TPT\ prefix
    $class = substr($class, 4);

    // Convert namespace separators to directory separators
    $file = __DIR__ . '/' . str_replace('\\', '/', $class) . '.php';

    // Check if file exists
    if (file_exists($file)) {
        require_once $file;
    }
});

// Include core files that don't follow PSR-4
require_once __DIR__ . '/Core/Database.php';
require_once __DIR__ . '/Core/Model.php';
require_once __DIR__ . '/Core/Response.php';
require_once __DIR__ . '/Core/Request.php';
require_once __DIR__ . '/Core/Auth.php';
require_once __DIR__ . '/Core/Validator.php';
require_once __DIR__ . '/Core/Logger.php';
