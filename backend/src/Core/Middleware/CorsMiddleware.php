<?php
namespace TPT\Core\Middleware;

use TPT\Core\Request;
use TPT\Core\Response;

/**
 * CORS Middleware
 * Handles Cross-Origin Resource Sharing
 */
class CorsMiddleware
{
    private $allowedOrigins;
    private $allowedMethods;
    private $allowedHeaders;
    private $exposedHeaders;
    private $maxAge;
    private $allowCredentials;

    public function __construct()
    {
        $this->allowedOrigins = $_ENV['CORS_ALLOWED_ORIGINS'] ?? ['http://localhost:3000', 'http://localhost:8080', 'https://app.tpt-transport.com'];
        $this->allowedMethods = $_ENV['CORS_ALLOWED_METHODS'] ?? ['GET', 'POST', 'PUT', 'DELETE', 'OPTIONS', 'PATCH'];
        $this->allowedHeaders = $_ENV['CORS_ALLOWED_HEADERS'] ?? ['Content-Type', 'Authorization', 'X-Requested-With', 'Accept', 'Origin'];
        $this->exposedHeaders = $_ENV['CORS_EXPOSED_HEADERS'] ?? ['X-RateLimit-Limit', 'X-RateLimit-Remaining', 'X-RateLimit-Reset'];
        $this->maxAge = $_ENV['CORS_MAX_AGE'] ?? 86400; // 24 hours
        $this->allowCredentials = $_ENV['CORS_ALLOW_CREDENTIALS'] ?? true;
    }

    /**
     * Handle CORS
     */
    public function handle(Request $request, $next)
    {
        $origin = $request->getHeader('Origin') ?? $request->getHeader('Referer') ?? '';

        // Handle preflight OPTIONS request
        if ($request->getMethod() === 'OPTIONS') {
            return $this->handlePreflight($request, $origin);
        }

        // Handle actual request
        $response = $next($request);

        // Add CORS headers to response
        $this->addCorsHeaders($response, $origin);

        return $response;
    }

    /**
     * Handle preflight OPTIONS request
     */
    private function handlePreflight(Request $request, $origin)
    {
        $response = new Response('', 200);

        // Check if origin is allowed
        if (!$this->isOriginAllowed($origin)) {
            return $response->withStatus(403);
        }

        // Add CORS headers for preflight
        $response = $this->addCorsHeaders($response, $origin);

        // Add preflight-specific headers
        $response = $response->withHeader('Access-Control-Allow-Methods', implode(', ', $this->allowedMethods));
        $response = $response->withHeader('Access-Control-Allow-Headers', implode(', ', $this->allowedHeaders));
        $response = $response->withHeader('Access-Control-Max-Age', (string) $this->maxAge);

        return $response;
    }

    /**
     * Add CORS headers to response
     */
    private function addCorsHeaders(Response $response, $origin)
    {
        // Set allowed origin
        if ($this->isOriginAllowed($origin)) {
            $response = $response->withHeader('Access-Control-Allow-Origin', $origin);
        } else {
            // For disallowed origins, don't set the header (browser will block)
            return $response;
        }

        // Add other CORS headers
        if ($this->allowCredentials) {
            $response = $response->withHeader('Access-Control-Allow-Credentials', 'true');
        }

        if (!empty($this->exposedHeaders)) {
            $response = $response->withHeader('Access-Control-Expose-Headers', implode(', ', $this->exposedHeaders));
        }

        return $response;
    }

    /**
     * Check if origin is allowed
     */
    private function isOriginAllowed($origin)
    {
        // If no origin specified, allow (for same-origin requests)
        if (empty($origin)) {
            return true;
        }

        // Check against allowed origins
        foreach ($this->allowedOrigins as $allowedOrigin) {
            if ($allowedOrigin === '*') {
                return true;
            }

            // Support wildcards
            if (strpos($allowedOrigin, '*') !== false) {
                $pattern = str_replace('*', '.*', preg_quote($allowedOrigin, '/'));
                if (preg_match('/^' . $pattern . '$/', $origin)) {
                    return true;
                }
            } elseif ($allowedOrigin === $origin) {
                return true;
            }
        }

        return false;
    }

    /**
     * Add allowed origin dynamically
     */
    public function addAllowedOrigin($origin)
    {
        if (!in_array($origin, $this->allowedOrigins)) {
            $this->allowedOrigins[] = $origin;
        }
    }

    /**
     * Remove allowed origin
     */
    public function removeAllowedOrigin($origin)
    {
        $this->allowedOrigins = array_filter($this->allowedOrigins, function($allowed) use ($origin) {
            return $allowed !== $origin;
        });
    }

    /**
     * Get allowed origins
     */
    public function getAllowedOrigins()
    {
        return $this->allowedOrigins;
    }
}
?>
