<?php
namespace TPT\Core\CDN;

use TPT\Core\Cache\RedisCache;

/**
 * CDN Manager for TPT Transport
 * Handles CDN integration for static assets and API responses
 */
class CDNManager
{
    private $cdnUrl;
    private $cache;
    private $enabled;
    private $regions;

    public function __construct()
    {
        $this->cdnUrl = getenv('CDN_URL') ?: '';
        $this->enabled = !empty($this->cdnUrl) && getenv('CDN_ENABLED') === 'true';
        $this->regions = [
            'us-east-1' => 'https://cdn-us-east.tpt-transport.com',
            'eu-west-1' => 'https://cdn-eu-west.tpt-transport.com',
            'ap-southeast-1' => 'https://cdn-ap-southeast.tpt-transport.com'
        ];

        // Initialize cache for CDN invalidation tracking
        if (class_exists('TPT\\Core\\Cache\\RedisCache')) {
            $this->cache = new RedisCache();
        }
    }

    /**
     * Check if CDN is enabled
     */
    public function isEnabled(): bool
    {
        return $this->enabled;
    }

    /**
     * Get CDN URL for a file
     */
    public function getUrl(string $path, ?string $region = null): string
    {
        if (!$this->isEnabled()) {
            return $path;
        }

        $baseUrl = $this->getRegionalUrl($region);
        $cleanPath = ltrim($path, '/');

        // Add cache busting for assets
        if ($this->isAssetFile($cleanPath)) {
            $version = $this->getAssetVersion($cleanPath);
            return $baseUrl . '/' . $cleanPath . '?v=' . $version;
        }

        return $baseUrl . '/' . $cleanPath;
    }

    /**
     * Get regional CDN URL
     */
    private function getRegionalUrl(?string $region = null): string
    {
        if ($region && isset($this->regions[$region])) {
            return $this->regions[$region];
        }

        // Auto-detect region based on user location (simplified)
        return $this->cdnUrl ?: $this->regions['us-east-1'];
    }

    /**
     * Check if file is a static asset
     */
    private function isAssetFile(string $path): bool
    {
        $assetExtensions = ['css', 'js', 'png', 'jpg', 'jpeg', 'gif', 'svg', 'webp', 'woff', 'woff2', 'ttf', 'eot'];
        $extension = strtolower(pathinfo($path, PATHINFO_EXTENSION));
        return in_array($extension, $assetExtensions);
    }

    /**
     * Get asset version for cache busting
     */
    private function getAssetVersion(string $path): string
    {
        $cacheKey = 'asset_version:' . $path;

        if ($this->cache) {
            $cached = $this->cache->get($cacheKey);
            if ($cached) {
                return $cached;
            }
        }

        // Generate version based on file modification time
        $fullPath = $_SERVER['DOCUMENT_ROOT'] . '/' . $path;
        if (file_exists($fullPath)) {
            $version = filemtime($fullPath);
        } else {
            $version = time();
        }

        if ($this->cache) {
            $this->cache->set($cacheKey, $version, 3600); // Cache for 1 hour
        }

        return $version;
    }

    /**
     * Invalidate CDN cache for specific paths
     */
    public function invalidateCache(array $paths): bool
    {
        if (!$this->isEnabled()) {
            return true;
        }

        // Track invalidation in cache
        if ($this->cache) {
            $invalidationId = 'cdn_invalidation:' . time();
            $this->cache->set($invalidationId, $paths, 3600);

            // Clear asset version cache for these paths
            foreach ($paths as $path) {
                $this->cache->delete('asset_version:' . ltrim($path, '/'));
            }
        }

        // In a real implementation, you would call the CDN's API to invalidate these paths
        // For example: CloudFront, Cloudflare, or Akamai APIs

        return true;
    }

    /**
     * Get CDN statistics
     */
    public function getStats(): array
    {
        if (!$this->cache) {
            return ['enabled' => $this->enabled];
        }

        $stats = [
            'enabled' => $this->enabled,
            'url' => $this->cdnUrl,
            'regions' => count($this->regions)
        ];

        // Get cache statistics
        $cacheStats = $this->cache->getStats();
        $stats['cache'] = $cacheStats;

        return $stats;
    }

    /**
     * Preload critical assets to CDN
     */
    public function preloadAssets(array $assets): bool
    {
        if (!$this->isEnabled()) {
            return true;
        }

        // In a real implementation, you would call the CDN's preload API
        // For example: CloudFront preload or Cloudflare preload

        return true;
    }

    /**
     * Get optimal CDN region based on user location
     */
    public function getOptimalRegion(?string $userIp = null): string
    {
        if (!$userIp) {
            $userIp = $_SERVER['REMOTE_ADDR'] ?? '';
        }

        // Simple region detection based on IP (in production, use a geo-IP service)
        if (strpos($userIp, '192.168.') === 0 || strpos($userIp, '10.') === 0) {
            return 'us-east-1'; // Local development
        }

        // Default to US East for now
        return 'us-east-1';
    }

    /**
     * Generate CDN configuration for deployment
     */
    public function generateConfig(): array
    {
        return [
            'enabled' => $this->enabled,
            'url' => $this->cdnUrl,
            'regions' => $this->regions,
            'cache_settings' => [
                'static_assets' => [
                    'max_age' => 31536000, // 1 year
                    'cache_control' => 'public, immutable'
                ],
                'dynamic_content' => [
                    'max_age' => 300, // 5 minutes
                    'cache_control' => 'public, must-revalidate'
                ]
            ],
            'compression' => [
                'gzip' => true,
                'brotli' => true,
                'min_size' => 1024
            ]
        ];
    }
}
