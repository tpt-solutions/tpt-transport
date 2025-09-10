<?php
namespace TPT\Core\Middleware;

use TPT\Core\Request;
use TPT\Core\Response;

/**
 * Security Headers Middleware
 * Adds security headers to prevent common web vulnerabilities
 */
class SecurityHeadersMiddleware
{
    private $headers;

    public function __construct()
    {
        $this->headers = [
            // Prevent clickjacking
            'X-Frame-Options' => 'DENY',

            // Prevent MIME type sniffing
            'X-Content-Type-Options' => 'nosniff',

            // Enable XSS protection
            'X-XSS-Protection' => '1; mode=block',

            // Referrer policy
            'Referrer-Policy' => 'strict-origin-when-cross-origin',

            // Content Security Policy (customizable)
            'Content-Security-Policy' => $this->getCSP(),

            // HSTS (HTTP Strict Transport Security)
            'Strict-Transport-Security' => 'max-age=31536000; includeSubDomains; preload',

            // Prevent caching of sensitive content
            'Cache-Control' => 'no-cache, no-store, must-revalidate',
            'Pragma' => 'no-cache',
            'Expires' => '0',

            // Feature policy / Permissions policy
            'Permissions-Policy' => $this->getPermissionsPolicy(),

            // Cross-Origin policies
            'Cross-Origin-Embedder-Policy' => 'require-corp',
            'Cross-Origin-Opener-Policy' => 'same-origin',
            'Cross-Origin-Resource-Policy' => 'same-origin',
        ];
    }

    /**
     * Handle security headers
     */
    public function handle(Request $request, $next)
    {
        $response = $next($request);

        // Add security headers to response
        foreach ($this->headers as $name => $value) {
            if ($value !== null) {
                $response = $response->withHeader($name, $value);
            }
        }

        // Add rate limit headers if available
        $response = $this->addRateLimitHeaders($request, $response);

        return $response;
    }

    /**
     * Get Content Security Policy
     */
    private function getCSP()
    {
        $csp = [
            "default-src 'self'",
            "script-src 'self' 'unsafe-inline' 'unsafe-eval' https://cdn.jsdelivr.net https://code.jquery.com",
            "style-src 'self' 'unsafe-inline' https://fonts.googleapis.com https://cdn.jsdelivr.net",
            "font-src 'self' https://fonts.gstatic.com",
            "img-src 'self' data: https: blob:",
            "connect-src 'self' wss: https:",
            "media-src 'self'",
            "object-src 'none'",
            "frame-src 'none'",
            "base-uri 'self'",
            "form-action 'self'",
            "frame-ancestors 'none'"
        ];

        return implode('; ', $csp);
    }

    /**
     * Get Permissions Policy
     */
    private function getPermissionsPolicy()
    {
        $policies = [
            'camera=()',
            'microphone=()',
            'geolocation=(self)',
            'gyroscope=()',
            'magnetometer=()',
            'payment=()',
            'usb=()',
            'autoplay=()',
            'fullscreen=(self)',
            'accelerometer=()',
            'ambient-light-sensor=()',
            'bluetooth=()',
            'browsing-topics=()',
            'display-capture=()',
            'document-domain=()',
            'encrypted-media=()',
            'gamepad=()',
            'hid=()',
            'identity-credentials-get=()',
            'idle-detection=()',
            'local-fonts=()',
            'midi=()',
            'otp-credentials=()',
            'screen-wake-lock=()',
            'serial=()',
            'speaker-selection=()',
            'storage-access=()',
            'web-share=()',
            'window-management=()',
            'xr-spatial-tracking=()'
        ];

        return implode(', ', $policies);
    }

    /**
     * Add rate limit headers to response
     */
    private function addRateLimitHeaders(Request $request, Response $response)
    {
        // Check if rate limiting middleware was used
        if (isset($request->rateLimitStatus)) {
            $status = $request->rateLimitStatus;

            $response = $response->withHeader('X-RateLimit-Limit', (string) $status['limit']);
            $response = $response->withHeader('X-RateLimit-Remaining', (string) $status['remaining']);
            $response = $response->withHeader('X-RateLimit-Reset', (string) $status['reset']);

            if ($status['retry_after'] > 0) {
                $response = $response->withHeader('Retry-After', (string) $status['retry_after']);
            }
        }

        return $response;
    }

    /**
     * Customize CSP for specific needs
     */
    public function setCSP($csp)
    {
        $this->headers['Content-Security-Policy'] = $csp;
    }

    /**
     * Add custom security header
     */
    public function addHeader($name, $value)
    {
        $this->headers[$name] = $value;
    }

    /**
     * Remove security header
     */
    public function removeHeader($name)
    {
        unset($this->headers[$name]);
    }

    /**
     * Get all security headers
     */
    public function getHeaders()
    {
        return $this->headers;
    }

    /**
     * Disable HSTS for development
     */
    public function disableHSTS()
    {
        unset($this->headers['Strict-Transport-Security']);
    }

    /**
     * Allow framing for specific use cases
     */
    public function allowFraming($origin = 'SAMEORIGIN')
    {
        $this->headers['X-Frame-Options'] = $origin;
        $this->headers['Content-Security-Policy'] = str_replace(
            "frame-ancestors 'none'",
            "frame-ancestors 'self'",
            $this->headers['Content-Security-Policy']
        );
    }
}
?>
