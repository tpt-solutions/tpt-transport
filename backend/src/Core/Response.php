<?php
namespace TPT\Core;

use TPT\Core\Cache\RedisCache;

/**
 * Response Helper Class
 * Handles API response formatting with caching, compression, and HTTP caching support
 */
class Response
{
    private static $cacheInstance = null;

    /** HTTP status of the most recent success()/error() call. Read by index.php. */
    private static $httpStatus = 200;

    public static function getHttpStatus()
    {
        return self::$httpStatus;
    }

    /**
     * Get cache instance with error handling
     */
    private static function getCache()
    {
        if (self::$cacheInstance === null) {
            try {
                self::$cacheInstance = new RedisCache(
                    REDIS_HOST ?? 'localhost',
                    REDIS_PORT ?? 6379
                );
            } catch (\Exception $e) {
                error_log('Failed to initialize Redis cache: ' . $e->getMessage());
                // Return a mock cache instance that does nothing
                self::$cacheInstance = new class {
                    public function get($key) { return null; }
                    public function set($key, $value, $ttl) { return true; }
                    public function delete($key) { return true; }
                    public function clear() { return true; }
                    public function getStats() { return ['enabled' => false]; }
                };
            }
        }
        return self::$cacheInstance;
    }

    /**
     * Success response with HTTP caching support
     */
    public static function success($data = null, $message = 'Success', $status = 200, $cacheOptions = null)
    {
        self::$httpStatus = (int) $status;

        $response = [
            'status' => 'success',
            'message' => $message,
            'data' => $data,
            'timestamp' => date('c')
        ];

        // Add caching headers if specified
        if ($cacheOptions) {
            self::setCacheHeaders($response, $cacheOptions);
        }

        // Check if client supports gzip compression
        if (self::shouldCompress()) {
            return self::compressResponse($response, $status);
        }

        return $response;
    }

    /**
     * Error response with compression support
     */
    public static function error($message = 'An error occurred', $status = 400, $errors = null)
    {
        // Database errors must not reach clients: controllers pass $e->getMessage() through, and
        // that text carries SQL and table names. Undefined table means the feature's schema is not
        // migrated yet: a 501, not a fault in the request.
        if ((int) $status === 500 && is_string($message) && str_contains($message, 'SQLSTATE')) {
            if (str_contains($message, 'SQLSTATE[42P01]')) {
                $status = 501;
                $message = 'This feature is not available yet: its database tables have not been created';
            } else {
                $status = 500;
                $message = 'Internal server error';
            }
        }

        self::$httpStatus = (int) $status;

        $response = [
            'status' => 'error',
            'message' => $message,
            'timestamp' => date('c')
        ];

        if ($errors) {
            $response['errors'] = $errors;
        }

        // Check if client supports gzip compression
        if (self::shouldCompress()) {
            return self::compressResponse($response, $status);
        }

        return $response;
    }

    /**
     * Raw JSON body with an explicit HTTP status: Response::json($body, $status).
     * Controllers use this form; $body is returned unchanged.
     */
    public static function json($data, $status = 200)
    {
        self::$httpStatus = (int) $status;
        return $data;
    }

    /**
     * Validation error response
     */
    public static function validationError($errors)
    {
        return self::error('Validation failed', 422, $errors);
    }

    /**
     * Unauthorized response
     */
    public static function unauthorized($message = 'Unauthorized')
    {
        return self::error($message, 401);
    }

    /**
     * Forbidden response
     */
    public static function forbidden($message = 'Forbidden')
    {
        return self::error($message, 403);
    }

    /**
     * Not found response
     */
    public static function notFound($message = 'Resource not found')
    {
        return self::error($message, 404);
    }

    /**
     * Paginated response
     */
    public static function paginated($data, $total, $page, $perPage, $message = 'Success')
    {
        return [
            'status' => 'success',
            'message' => $message,
            'data' => $data,
            'pagination' => [
                'total' => $total,
                'page' => $page,
                'per_page' => $perPage,
                'total_pages' => ceil($total / $perPage),
                'has_next' => ($page * $perPage) < $total,
                'has_prev' => $page > 1
            ],
            'timestamp' => date('c')
        ];
    }

    /**
     * Created response
     */
    public static function created($data = null, $message = 'Resource created successfully')
    {
        return self::success($data, $message, 201);
    }

    /**
     * No content response
     */
    public static function noContent($message = 'No content')
    {
        return self::success(null, $message, 204);
    }

    /**
     * Check if client supports gzip compression
     */
    private static function shouldCompress()
    {
        // Disabled: index.php enables zlib.output_compression, the single compression path.
        // Manual gzip returned binary here, which index.php then json_encode'd (corrupt body).
        return false;
        // Check if gzip compression is enabled
        if (!defined('ENABLE_GZIP_COMPRESSION') || !ENABLE_GZIP_COMPRESSION) {
            return false;
        }

        // Check if client accepts gzip encoding
        $acceptEncoding = $_SERVER['HTTP_ACCEPT_ENCODING'] ?? '';
        return strpos($acceptEncoding, 'gzip') !== false;
    }

    /**
     * Compress response data with optimized JSON serialization
     */
    private static function compressResponse($response, $status = 200)
    {
        // Optimize JSON encoding with performance flags
        $jsonOptions = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION;
        $json = json_encode($response, $jsonOptions);
        
        // Handle JSON encoding errors
        if ($json === false) {
            $jsonError = json_last_error();
            error_log('JSON encoding failed with error: ' . $jsonError . ' - ' . json_last_error_msg());
            // Fallback to basic encoding
            $json = json_encode($response);
        }
        
        if (strlen($json) > 1024) { // Only compress if response is larger than 1KB
            // Use faster compression level for better performance
            $compressionLevel = defined('GZIP_COMPRESSION_LEVEL') ? GZIP_COMPRESSION_LEVEL : 1; // Level 1 for speed
            $compressed = gzencode($json, $compressionLevel);
            if ($compressed !== false) {
                // Set compression headers
                header('Content-Encoding: gzip');
                header('Vary: Accept-Encoding');
                header('Content-Length: ' . strlen($compressed));
                return $compressed;
            }
        }
        
        return $response;
    }

    /**
     * Set HTTP caching headers
     */
    private static function setCacheHeaders(&$response, $cacheOptions)
    {
        if (!is_array($cacheOptions)) {
            return;
        }

        // Set ETag header
        if (isset($cacheOptions['etag'])) {
            $etag = $cacheOptions['etag'];
            header("ETag: \"$etag\"");
            
            // Check if client has cached version
            $ifNoneMatch = $_SERVER['HTTP_IF_NONE_MATCH'] ?? '';
            if ($ifNoneMatch === "\"$etag\"") {
                http_response_code(304);
                exit;
            }
        }

        // Set Last-Modified header
        if (isset($cacheOptions['last_modified'])) {
            $lastModified = $cacheOptions['last_modified'];
            header('Last-Modified: ' . gmdate('D, d M Y H:i:s', $lastModified) . ' GMT');
            
            // Check if client has cached version
            $ifModifiedSince = $_SERVER['HTTP_IF_MODIFIED_SINCE'] ?? '';
            if ($ifModifiedSince && strtotime($ifModifiedSince) >= $lastModified) {
                http_response_code(304);
                exit;
            }
        }

        // Set Cache-Control header
        if (isset($cacheOptions['max_age'])) {
            $maxAge = $cacheOptions['max_age'];
            $public = $cacheOptions['public'] ?? true;
            header('Cache-Control: ' . ($public ? 'public' : 'private') . ', max-age=' . $maxAge);
        }

        // Set Expires header
        if (isset($cacheOptions['expires'])) {
            header('Expires: ' . gmdate('D, d M Y H:i:s', $cacheOptions['expires']) . ' GMT');
        }
    }

    /**
     * Paginated response with cursor-based pagination
     */
    public static function cursorPaginated($data, $cursor, $hasNext, $message = 'Success')
    {
        return [
            'status' => 'success',
            'message' => $message,
            'data' => $data,
            'pagination' => [
                'cursor' => $cursor,
                'has_next' => $hasNext,
                'next_cursor' => $hasNext ? self::generateNextCursor($data) : null
            ],
            'timestamp' => date('c')
        ];
    }

    /**
     * Generate next cursor from data
     */
    private static function generateNextCursor($data)
    {
        if (empty($data)) {
            return null;
        }

        // Get the last item's ID or timestamp
        $lastItem = end($data);
        if (is_object($lastItem) && isset($lastItem->id)) {
            return $lastItem->id;
        } elseif (is_array($lastItem) && isset($lastItem['id'])) {
            return $lastItem['id'];
        } elseif (is_object($lastItem) && isset($lastItem->created_at)) {
            return $lastItem->created_at;
        } elseif (is_array($lastItem) && isset($lastItem['created_at'])) {
            return $lastItem['created_at'];
        }

        return null;
    }

    /**
     * Cached response with Redis caching
     */
    public static function cached($cacheKey, $data = null, $ttl = 3600, $message = 'Success', $status = 200)
    {
        $cache = self::getCache();
        
        if ($data === null) {
            // Try to get from cache
            $cached = $cache->get($cacheKey);
            if ($cached !== null) {
                $decoded = json_decode($cached, true);
                if ($decoded !== null) {
                    // Set cache headers for cached response
                    $cacheOptions = [
                        'etag' => md5($cached),
                        'max_age' => $ttl,
                        'public' => true
                    ];
                    self::setCacheHeaders($decoded, $cacheOptions);
                    return $decoded;
                }
            }
            return null;
        } else {
            // Cache the data
            $response = self::success($data, $message, $status);
            $cache->set($cacheKey, json_encode($response), $ttl);
            
            // Set cache headers for fresh response
            $cacheOptions = [
                'etag' => md5(json_encode($response)),
                'max_age' => $ttl,
                'public' => true
            ];
            self::setCacheHeaders($response, $cacheOptions);
            
            return $response;
        }
    }
    
    /**
     * Generate ETag for response data
     */
    public static function generateETag($data)
    {
        if (is_array($data) || is_object($data)) {
            return md5(json_encode($data));
        }
        return md5((string)$data);
    }
    
    /**
     * Set cache headers for static resources
     */
    public static function setStaticResourceHeaders($lastModified, $etag, $maxAge = 86400)
    {
        // Set ETag
        header("ETag: \"$etag\"");
        
        // Set Last-Modified
        header('Last-Modified: ' . gmdate('D, d M Y H:i:s', $lastModified) . ' GMT');
        
        // Set Cache-Control
        header('Cache-Control: public, max-age=' . $maxAge);
        
        // Set Expires
        header('Expires: ' . gmdate('D, d M Y H:i:s', time() + $maxAge) . ' GMT');
        
        // Check if client has cached version
        $ifNoneMatch = $_SERVER['HTTP_IF_NONE_MATCH'] ?? '';
        $ifModifiedSince = $_SERVER['HTTP_IF_MODIFIED_SINCE'] ?? '';
        
        if (($ifNoneMatch === "\"$etag\"") || 
            ($ifModifiedSince && strtotime($ifModifiedSince) >= $lastModified)) {
            http_response_code(304);
            exit;
        }
    }
}
?>