/**
 * TPT Transport Performance Optimization Module
 * Handles device-specific optimizations, lazy loading, and performance monitoring
 */

class PerformanceManager {
    constructor() {
        this.deviceCapabilities = {};
        this.connectionInfo = {};
        this.memoryInfo = {};
        this.isInitialized = false;

        this.init();
    }

    /**
     * Initialize performance monitoring and optimizations
     */
    async init() {
        try {
            await this.detectDeviceCapabilities();
            await this.detectConnectionInfo();
            this.setupPerformanceObservers();
            this.optimizeForDevice();
            this.setupLazyLoading();
            this.setupResourceHints();

            this.isInitialized = true;
            console.log('Performance optimization initialized:', this.deviceCapabilities);
        } catch (error) {
            console.error('Failed to initialize performance optimizations:', error);
        }
    }

    /**
     * Detect device capabilities and hardware constraints
     */
    async detectDeviceCapabilities() {
        const capabilities = {
            // Hardware capabilities
            hardwareConcurrency: navigator.hardwareConcurrency || 2,
            deviceMemory: navigator.deviceMemory || 4,
            maxTouchPoints: navigator.maxTouchPoints || 0,

            // Screen capabilities
            screenWidth: screen.width,
            screenHeight: screen.height,
            pixelRatio: window.devicePixelRatio || 1,
            colorDepth: screen.colorDepth || 24,

            // Browser capabilities
            webGL: this.detectWebGL(),
            serviceWorker: 'serviceWorker' in navigator,
            indexedDB: 'indexedDB' in window,
            webRTC: 'RTCPeerConnection' in window,
            webAssembly: typeof WebAssembly === 'object',
            webWorkers: typeof Worker !== 'undefined',

            // Storage capabilities
            localStorage: this.testStorage('localStorage'),
            sessionStorage: this.testStorage('sessionStorage'),

            // Battery API
            battery: 'getBattery' in navigator,

            // Geolocation
            geolocation: 'geolocation' in navigator,

            // Device orientation
            deviceOrientation: 'DeviceOrientationEvent' in window,

            // Vibration API
            vibration: 'vibrate' in navigator,

            // Connection API
            connection: 'connection' in navigator || 'mozConnection' in navigator || 'webkitConnection' in navigator,

            // Performance API
            performance: 'performance' in window,
            performanceObserver: 'PerformanceObserver' in window,

            // Intersection Observer
            intersectionObserver: 'IntersectionObserver' in window,

            // Resize Observer
            resizeObserver: 'ResizeObserver' in window,

            // Device type detection
            isMobile: this.isMobileDevice(),
            isTablet: this.isTabletDevice(),
            isDesktop: this.isDesktopDevice(),
            isLowEnd: this.isLowEndDevice(),
            isHighEnd: this.isHighEndDevice()
        };

        this.deviceCapabilities = capabilities;
        return capabilities;
    }

    /**
     * Detect WebGL support
     */
    detectWebGL() {
        try {
            const canvas = document.createElement('canvas');
            return !!(window.WebGLRenderingContext &&
                     canvas.getContext('webgl'));
        } catch (e) {
            return false;
        }
    }

    /**
     * Test storage availability
     */
    testStorage(type) {
        try {
            const storage = window[type];
            const testKey = '__storage_test__';
            storage.setItem(testKey, 'test');
            storage.removeItem(testKey);
            return true;
        } catch (e) {
            return false;
        }
    }

    /**
     * Detect if device is mobile
     */
    isMobileDevice() {
        return /Android|webOS|iPhone|iPad|iPod|BlackBerry|IEMobile|Opera Mini/i.test(navigator.userAgent) ||
               (window.innerWidth <= 768 && window.innerHeight <= 1024);
    }

    /**
     * Detect if device is tablet
     */
    isTabletDevice() {
        return /iPad|Android(?=.*\bMobile\b)|Tablet|PlayBook/i.test(navigator.userAgent) ||
               (window.innerWidth > 768 && window.innerWidth <= 1024);
    }

    /**
     * Detect if device is desktop
     */
    isDesktopDevice() {
        return window.innerWidth > 1024 && !this.isMobileDevice() && !this.isTabletDevice();
    }

    /**
     * Detect if device is low-end
     */
    isLowEndDevice() {
        const memory = navigator.deviceMemory || 4;
        const cores = navigator.hardwareConcurrency || 2;
        return memory <= 2 || cores <= 2 || this.isMobileDevice();
    }

    /**
     * Detect if device is high-end
     */
    isHighEndDevice() {
        const memory = navigator.deviceMemory || 4;
        const cores = navigator.hardwareConcurrency || 4;
        return memory >= 8 && cores >= 4 && this.isDesktopDevice();
    }

    /**
     * Detect connection information
     */
    async detectConnectionInfo() {
        const connection = navigator.connection ||
                          navigator.mozConnection ||
                          navigator.webkitConnection;

        if (connection) {
            this.connectionInfo = {
                effectiveType: connection.effectiveType || 'unknown',
                downlink: connection.downlink || 0,
                rtt: connection.rtt || 0,
                saveData: connection.saveData || false
            };
        } else {
            // Fallback detection
            this.connectionInfo = {
                effectiveType: this.estimateConnectionType(),
                downlink: 0,
                rtt: 0,
                saveData: false
            };
        }

        return this.connectionInfo;
    }

    /**
     * Estimate connection type based on timing
     */
    estimateConnectionType() {
        if ('performance' in window && performance.timing) {
            const timing = performance.timing;
            const loadTime = timing.loadEventEnd - timing.navigationStart;

            if (loadTime < 1000) return '4g';
            if (loadTime < 3000) return '3g';
            if (loadTime < 8000) return '2g';
            return 'slow-2g';
        }
        return 'unknown';
    }

    /**
     * Setup performance observers
     */
    setupPerformanceObservers() {
        if (!this.deviceCapabilities.performanceObserver) return;

        try {
            // Observe Largest Contentful Paint (LCP)
            const lcpObserver = new PerformanceObserver((list) => {
                const entries = list.getEntries();
                const lastEntry = entries[entries.length - 1];
                console.log('LCP:', lastEntry.startTime);
            });
            lcpObserver.observe({ entryTypes: ['largest-contentful-paint'] });

            // Observe First Input Delay (FID)
            const fidObserver = new PerformanceObserver((list) => {
                const entries = list.getEntries();
                entries.forEach((entry) => {
                    console.log('FID:', entry.processingStart - entry.startTime);
                });
            });
            fidObserver.observe({ entryTypes: ['first-input'] });

            // Observe Cumulative Layout Shift (CLS)
            const clsObserver = new PerformanceObserver((list) => {
                let clsValue = 0;
                const entries = list.getEntries();
                entries.forEach((entry) => {
                    if (!entry.hadRecentInput) {
                        clsValue += entry.value;
                    }
                });
                console.log('CLS:', clsValue);
            });
            clsObserver.observe({ entryTypes: ['layout-shift'] });

        } catch (error) {
            console.error('Failed to setup performance observers:', error);
        }
    }

    /**
     * Optimize application based on device capabilities
     */
    optimizeForDevice() {
        const { isLowEnd, isMobile, connectionInfo } = this.deviceCapabilities;

        // Low-end device optimizations
        if (isLowEnd) {
            this.applyLowEndOptimizations();
        }

        // Mobile-specific optimizations
        if (isMobile) {
            this.applyMobileOptimizations();
        }

        // Connection-based optimizations
        if (connectionInfo.effectiveType === 'slow-2g' ||
            connectionInfo.effectiveType === '2g') {
            this.applySlowConnectionOptimizations();
        }

        // Memory optimizations
        if (this.deviceCapabilities.deviceMemory <= 2) {
            this.applyMemoryOptimizations();
        }
    }

    /**
     * Apply optimizations for low-end devices
     */
    applyLowEndOptimizations() {
        // Reduce animations
        document.documentElement.style.setProperty('--animation-duration', '0.1s');
        document.documentElement.style.setProperty('--transition-duration', '0.1s');

        // Disable complex effects
        document.body.classList.add('reduced-motion');

        // Reduce image quality
        this.setupImageOptimization();

        // Limit concurrent operations
        this.maxConcurrentOperations = 2;

        console.log('Applied low-end device optimizations');
    }

    /**
     * Apply mobile-specific optimizations
     */
    applyMobileOptimizations() {
        // Touch optimizations
        this.setupTouchOptimizations();

        // Viewport optimizations
        this.setupViewportOptimizations();

        // Battery optimizations
        this.setupBatteryOptimizations();

        console.log('Applied mobile optimizations');
    }

    /**
     * Apply slow connection optimizations
     */
    applySlowConnectionOptimizations() {
        // Reduce image loading
        this.disableAutoImageLoading();

        // Defer non-critical resources
        this.deferNonCriticalResources();

        // Enable data saver mode
        document.body.classList.add('data-saver');

        console.log('Applied slow connection optimizations');
    }

    /**
     * Apply memory optimizations
     */
    applyMemoryOptimizations() {
        // Reduce cache size
        this.maxCacheSize = 50; // MB

        // Enable garbage collection hints
        this.setupMemoryMonitoring();

        // Limit stored data
        this.maxStoredItems = 100;

        console.log('Applied memory optimizations');
    }

    /**
     * Setup lazy loading for images and content
     */
    setupLazyLoading() {
        if (!this.deviceCapabilities.intersectionObserver) {
            // Fallback for browsers without IntersectionObserver
            this.setupFallbackLazyLoading();
            return;
        }

        const imageObserver = new IntersectionObserver((entries, observer) => {
            entries.forEach(entry => {
                if (entry.isIntersecting) {
                    const img = entry.target;
                    this.loadImage(img);
                    observer.unobserve(img);
                }
            });
        }, {
            rootMargin: '50px 0px',
            threshold: 0.01
        });

        // Observe all images with data-src attribute
        document.querySelectorAll('img[data-src]').forEach(img => {
            imageObserver.observe(img);
        });

        // Setup content lazy loading
        this.setupContentLazyLoading();
    }

    /**
     * Load image when it comes into view
     */
    loadImage(img) {
        const src = img.getAttribute('data-src');
        if (src) {
            img.src = src;
            img.removeAttribute('data-src');
            img.classList.add('loaded');
        }
    }

    /**
     * Setup fallback lazy loading for older browsers
     */
    setupFallbackLazyLoading() {
        // Simple scroll-based lazy loading
        const lazyImages = document.querySelectorAll('img[data-src]');

        const lazyLoad = () => {
            lazyImages.forEach(img => {
                if (this.isElementInViewport(img)) {
                    this.loadImage(img);
                }
            });
        };

        window.addEventListener('scroll', this.debounce(lazyLoad, 100));
        window.addEventListener('resize', this.debounce(lazyLoad, 100));

        // Initial load
        lazyLoad();
    }

    /**
     * Check if element is in viewport
     */
    isElementInViewport(el) {
        const rect = el.getBoundingClientRect();
        return (
            rect.top >= 0 &&
            rect.left >= 0 &&
            rect.bottom <= (window.innerHeight || document.documentElement.clientHeight) &&
            rect.right <= (window.innerWidth || document.documentElement.clientWidth)
        );
    }

    /**
     * Setup content lazy loading
     */
    setupContentLazyLoading() {
        const contentObserver = new IntersectionObserver((entries) => {
            entries.forEach(entry => {
                if (entry.isIntersecting) {
                    const content = entry.target;
                    this.loadContent(content);
                    contentObserver.unobserve(content);
                }
            });
        }, {
            rootMargin: '100px 0px',
            threshold: 0.1
        });

        // Observe content sections
        document.querySelectorAll('[data-lazy-content]').forEach(content => {
            contentObserver.observe(content);
        });
    }

    /**
     * Load content when it comes into view
     */
    async loadContent(content) {
        const contentType = content.getAttribute('data-lazy-content');
        const contentId = content.getAttribute('data-content-id');

        if (contentType && contentId) {
            try {
                const data = await this.loadContentData(contentType, contentId);
                content.innerHTML = data;
                content.classList.add('loaded');
            } catch (error) {
                console.error('Failed to load content:', error);
            }
        }
    }

    /**
     * Load content data from API
     */
    async loadContentData(type, id) {
        // This would be replaced with actual API calls
        return `<div>Lazy loaded content for ${type} ${id}</div>`;
    }

    /**
     * Setup resource hints for better loading
     */
    setupResourceHints() {
        // DNS prefetch for external domains
        this.addDNSPrefetch('https://fonts.googleapis.com');
        this.addDNSPrefetch('https://fonts.gstatic.com');

        // Preconnect to important origins
        this.addPreconnect('https://api.tpt-transport.com');

        // Preload critical resources
        this.addPreload('/css/styles.css', 'style');
        this.addPreload('/js/app.js', 'script');
        this.addPreload('/js/api.js', 'script');
    }

    /**
     * Add DNS prefetch
     */
    addDNSPrefetch(url) {
        const link = document.createElement('link');
        link.rel = 'dns-prefetch';
        link.href = url;
        document.head.appendChild(link);
    }

    /**
     * Add preconnect
     */
    addPreconnect(url) {
        const link = document.createElement('link');
        link.rel = 'preconnect';
        link.href = url;
        link.crossOrigin = 'anonymous';
        document.head.appendChild(link);
    }

    /**
     * Add preload
     */
    addPreload(url, as, type = '') {
        const link = document.createElement('link');
        link.rel = 'preload';
        link.href = url;
        link.as = as;
        if (type) link.type = type;
        document.head.appendChild(link);
    }

    /**
     * Setup image optimization
     */
    setupImageOptimization() {
        // Create responsive image loader
        this.imageLoader = new ImageLoader({
            quality: this.deviceCapabilities.isLowEnd ? 'low' : 'high',
            format: this.supportsWebP() ? 'webp' : 'jpg'
        });
    }

    /**
     * Check WebP support
     */
    supportsWebP() {
        const canvas = document.createElement('canvas');
        canvas.width = 1;
        canvas.height = 1;
        return canvas.toDataURL('image/webp').indexOf('data:image/webp') === 0;
    }

    /**
     * Setup touch optimizations
     */
    setupTouchOptimizations() {
        // Prevent double-tap zoom
        let lastTouchEnd = 0;
        document.addEventListener('touchend', (event) => {
            const now = Date.now();
            if (now - lastTouchEnd <= 300) {
                event.preventDefault();
            }
            lastTouchEnd = now;
        }, false);

        // Improve touch responsiveness
        document.addEventListener('touchstart', () => {}, { passive: true });
        document.addEventListener('touchmove', () => {}, { passive: true });
    }

    /**
     * Setup viewport optimizations
     */
    setupViewportOptimizations() {
        // Prevent horizontal scroll
        document.body.style.overflowX = 'hidden';

        // Optimize for mobile viewport
        const viewport = document.querySelector('meta[name="viewport"]');
        if (viewport) {
            viewport.setAttribute('content',
                'width=device-width, initial-scale=1.0, maximum-scale=5.0, user-scalable=yes, viewport-fit=cover');
        }
    }

    /**
     * Setup battery optimizations
     */
    async setupBatteryOptimizations() {
        if (!this.deviceCapabilities.battery) return;

        try {
            const battery = await navigator.getBattery();

            const updateBatteryOptimizations = () => {
                if (battery.level <= 0.2 && !battery.charging) {
                    // Low battery mode
                    document.body.classList.add('low-battery');
                    this.applyLowBatteryOptimizations();
                } else {
                    document.body.classList.remove('low-battery');
                }
            };

            battery.addEventListener('levelchange', updateBatteryOptimizations);
            battery.addEventListener('chargingchange', updateBatteryOptimizations);

            updateBatteryOptimizations();
        } catch (error) {
            console.error('Failed to setup battery optimizations:', error);
        }
    }

    /**
     * Apply low battery optimizations
     */
    applyLowBatteryOptimizations() {
        // Reduce animations
        document.documentElement.style.setProperty('--animation-duration', '0s');

        // Disable background location tracking
        if (window.locationManager) {
            window.locationManager.setLowPowerMode(true);
        }

        // Reduce update frequency
        this.updateInterval = 30000; // 30 seconds instead of 10

        console.log('Applied low battery optimizations');
    }

    /**
     * Disable auto image loading for slow connections
     */
    disableAutoImageLoading() {
        // Convert all images to lazy loading
        document.querySelectorAll('img:not([data-src])').forEach(img => {
            if (img.src && !img.hasAttribute('data-src')) {
                img.setAttribute('data-src', img.src);
                img.src = 'data:image/svg+xml;base64,PHN2ZyB3aWR0aD0iMTAwIiBoZWlnaHQ9IjEwMCIgdmlld0JveD0iMCAwIDEwMCAxMDAiIGZpbGw9Im5vbmUiIHhtbG5zPSJodHRwOi8vd3d3LnczLm9yZy8yMDAwL3N2ZyI+CjxyZWN0IHdpZHRoPSIxMDAiIGhlaWdodD0iMTAwIiBmaWxsPSIjRjVGNUY1Ii8+Cjwvc3ZnPgo=';
            }
        });
    }

    /**
     * Defer non-critical resources
     */
    deferNonCriticalResources() {
        // Defer non-critical scripts
        const scripts = document.querySelectorAll('script[data-defer]');
        scripts.forEach(script => {
            const src = script.src;
            script.removeAttribute('src');
            script.setAttribute('data-src', src);
        });

        // Load deferred scripts when needed
        this.loadDeferredScripts();
    }

    /**
     * Load deferred scripts
     */
    loadDeferredScripts() {
        const deferredScripts = document.querySelectorAll('script[data-src]');
        deferredScripts.forEach(script => {
            if (this.shouldLoadScript(script)) {
                const src = script.getAttribute('data-src');
                script.src = src;
                script.removeAttribute('data-src');
            }
        });
    }

    /**
     * Determine if script should be loaded
     */
    shouldLoadScript(script) {
        const priority = script.getAttribute('data-priority') || 'normal';

        if (priority === 'critical') return true;
        if (this.deviceCapabilities.isLowEnd && priority === 'high') return false;
        if (this.connectionInfo.effectiveType === 'slow-2g' && priority !== 'critical') return false;

        return true;
    }

    /**
     * Setup memory monitoring
     */
    setupMemoryMonitoring() {
        if ('memory' in performance) {
            setInterval(() => {
                const memory = performance.memory;
                const usedPercent = (memory.usedJSHeapSize / memory.totalJSHeapSize) * 100;

                if (usedPercent > 80) {
                    console.warn('High memory usage detected:', usedPercent.toFixed(1) + '%');
                    this.performMemoryCleanup();
                }
            }, 30000);
        }
    }

    /**
     * Perform memory cleanup
     */
    performMemoryCleanup() {
        // Clear unused caches
        if ('caches' in window) {
            caches.keys().then(names => {
                names.forEach(name => {
                    if (name.includes('temp') || name.includes('old')) {
                        caches.delete(name);
                    }
                });
            });
        }

        // Clear old localStorage items
        this.clearOldLocalStorage();

        // Force garbage collection if available
        if (window.gc) {
            window.gc();
        }

        console.log('Memory cleanup performed');
    }

    /**
     * Clear old localStorage items
     */
    clearOldLocalStorage() {
        const keys = Object.keys(localStorage);
        const now = Date.now();
        const maxAge = 7 * 24 * 60 * 60 * 1000; // 7 days

        keys.forEach(key => {
            if (key.startsWith('temp_') || key.startsWith('cache_')) {
                try {
                    const item = JSON.parse(localStorage.getItem(key));
                    if (item.timestamp && (now - item.timestamp) > maxAge) {
                        localStorage.removeItem(key);
                    }
                } catch (e) {
                    // Remove invalid items
                    localStorage.removeItem(key);
                }
            }
        });
    }

    /**
     * Debounce function for performance
     */
    debounce(func, wait) {
        let timeout;
        return function executedFunction(...args) {
            const later = () => {
                clearTimeout(timeout);
                func(...args);
            };
            clearTimeout(timeout);
            timeout = setTimeout(later, wait);
        };
    }

    /**
     * Throttle function for performance
     */
    throttle(func, limit) {
        let inThrottle;
        return function() {
            const args = arguments;
            const context = this;
            if (!inThrottle) {
                func.apply(context, args);
                inThrottle = true;
                setTimeout(() => inThrottle = false, limit);
            }
        };
    }

    /**
     * Get performance metrics
     */
    getPerformanceMetrics() {
        if (!this.deviceCapabilities.performance) return null;

        const timing = performance.timing;
        const navigation = performance.getEntriesByType('navigation')[0];

        return {
            // Core Web Vitals
            lcp: this.getLCP(),
            fid: this.getFID(),
            cls: this.getCLS(),

            // Traditional metrics
            domContentLoaded: timing.domContentLoadedEventEnd - timing.navigationStart,
            loadComplete: timing.loadEventEnd - timing.navigationStart,
            firstPaint: this.getFirstPaint(),
            firstContentfulPaint: this.getFirstContentfulPaint(),

            // Resource metrics
            totalResources: performance.getEntriesByType('resource').length,
            totalResourceSize: this.getTotalResourceSize(),

            // Device info
            deviceCapabilities: this.deviceCapabilities,
            connectionInfo: this.connectionInfo
        };
    }

    /**
     * Get Largest Contentful Paint
     */
    getLCP() {
        const entries = performance.getEntriesByType('largest-contentful-paint');
        return entries.length > 0 ? entries[entries.length - 1].startTime : null;
    }

    /**
     * Get First Input Delay
     */
    getFID() {
        const entries = performance.getEntriesByType('first-input');
        return entries.length > 0 ? entries[0].processingStart - entries[0].startTime : null;
    }

    /**
     * Get Cumulative Layout Shift
     */
    getCLS() {
        const entries = performance.getEntriesByType('layout-shift');
        return entries.reduce((total, entry) => {
            return entry.hadRecentInput ? total : total + entry.value;
        }, 0);
    }

    /**
     * Get First Paint
     */
    getFirstPaint() {
        const entries = performance.getEntriesByType('paint');
        const fp = entries.find(entry => entry.name === 'first-paint');
        return fp ? fp.startTime : null;
    }

    /**
     * Get First Contentful Paint
     */
    getFirstContentfulPaint() {
        const entries = performance.getEntriesByType('paint');
        const fcp = entries.find(entry => entry.name === 'first-contentful-paint');
        return fcp ? fcp.startTime : null;
    }

    /**
     * Get total resource size
     */
    getTotalResourceSize() {
        const resources = performance.getEntriesByType('resource');
        return resources.reduce((total, resource) => {
            return total + (resource.transferSize || 0);
        }, 0);
    }

    /**
     * Report performance metrics
     */
    reportPerformanceMetrics() {
        const metrics = this.getPerformanceMetrics();
        if (metrics) {
            console.log('Performance Metrics:', metrics);

            // Send to analytics if available
            if (window.gtag) {
                gtag('event', 'performance_metrics', {
                    custom_map: {
                        lcp: metrics.lcp,
                        fid: metrics.fid,
                        cls: metrics.cls
                    }
                });
            }
        }
    }
}

/**
 * Image Loader Class for optimized image loading
 */
class ImageLoader {
    constructor(options = {}) {
        this.quality = options.quality || 'high';
        this.format = options.format || 'jpg';
        this.sizes = options.sizes || [320, 640, 1024, 1920];
    }

    /**
     * Load responsive image
     */
    loadResponsiveImage(img, src) {
        const srcset = this.generateSrcSet(src);
        const sizes = this.generateSizes();

        img.srcset = srcset;
        img.sizes = sizes;
        img.src = this.getFallbackSrc(src);
    }

    /**
     * Generate srcset for responsive images
     */
    generateSrcSet(src) {
        return this.sizes.map(size => {
            const url = this.getOptimizedImageUrl(src, size);
            return `${url} ${size}w`;
        }).join(', ');
    }

    /**
     * Generate sizes attribute
     */
    generateSizes() {
        return '(max-width: 320px) 280px, (max-width: 640px) 600px, (max-width: 1024px) 1000px, 1920px';
    }

    /**
     * Get optimized image URL
     */
    getOptimizedImageUrl(src, width) {
        // This would integrate with an image optimization service
        const quality = this.quality === 'low' ? 70 : 90;
        return `${src}?width=${width}&quality=${quality}&format=${this.format}`;
    }

    /**
     * Get fallback image source
     */
    getFallbackSrc(src) {
        return this.getOptimizedImageUrl(src, 640);
    }
}

// Global performance manager instance
window.performanceManager = new PerformanceManager();

// Export for use in other modules
window.PerformanceManager = PerformanceManager;
window.ImageLoader = ImageLoader;
