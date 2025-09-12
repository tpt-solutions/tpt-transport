<?php
/**
 * Session Configuration
 * Configures PHP session handling with Redis
 */

// Check if we should use Redis for sessions
if (defined('SESSION_DRIVER') && SESSION_DRIVER === 'redis') {
    try {
        // Include the Redis session handler
        require_once __DIR__ . '/../src/Core/Session/RedisSessionHandler.php';
        
        // Create Redis session handler instance
        $sessionHandler = new TPT\Core\Session\RedisSessionHandler(
            REDIS_HOST ?? 'localhost',
            REDIS_PORT ?? 6379,
            REDIS_PASSWORD ?? null,
            REDIS_DATABASE ?? 1 // Use database 1 for sessions
        );
        
        // Register the session handler
        session_set_save_handler($sessionHandler, true);
        
        // Set session configuration
        ini_set('session.cookie_httponly', 1);
        ini_set('session.cookie_secure', APP_ENV === 'production' ? 1 : 0);
        ini_set('session.use_strict_mode', 1);
        ini_set('session.cookie_samesite', 'Lax');
        
        // Set session name
        session_name('TPTSESSID');
        
        // Start session
        if (session_status() === PHP_SESSION_NONE) {
            session_start();
        }
        
        // Extend session lifetime on activity
        if (isset($_SESSION['last_activity'])) {
            $sessionHandler->updateTtl(session_id());
            $_SESSION['last_activity'] = time();
        }
        
    } catch (Exception $e) {
        error_log('Failed to initialize Redis session handler: ' . $e->getMessage());
        // Fall back to default file-based sessions
        if (session_status() === PHP_SESSION_NONE) {
            session_start();
        }
    }
} else {
    // Use default PHP session handling
    if (session_status() === PHP_SESSION_NONE) {
        session_start();
    }
}