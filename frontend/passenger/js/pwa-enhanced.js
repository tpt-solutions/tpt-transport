/**
 * Enhanced PWA Features for TPT Transport
 * Advanced offline capabilities, background sync, and performance optimizations
 * @version 2.0.0
 */

class EnhancedPWA {
    constructor() {
        this.dbName = 'TPTTransportDB';
        this.dbVersion = 1;
        this.db = null;
        this.syncQueue = [];
        this.isOnline = navigator.onLine;
        this.init();
    }

    async init() {
        await this.initIndexedDB();
        this.setupEventListeners();
        this.registerBackgroundSync();
        this.setupPeriodicSync();
        this.initPerformanceMonitoring();
        this.setupOfflineDetection();
    }

    // IndexedDB for advanced offline storage
    async initIndexedDB() {
        return new Promise((resolve, reject) => {
            const request = indexedDB.open(this.dbName, this.dbVersion);

            request.onerror = () => reject(request.error);
            request.onsuccess = () => {
                this.db = request.result;
                resolve();
            };

            request.onupgradeneeded = (event) => {
                const db = event.target.result;

                // User data store
                if (!db.objectStoreNames.contains('userData')) {
                    const userStore = db.createObjectStore('userData', { keyPath: 'id' });
                    userStore.createIndex('lastModified', 'lastModified', { unique: false });
                }

                // Trip data store
                if (!db.objectStoreNames.contains('trips')) {
                    const tripStore = db.createObjectStore('trips', { keyPath: 'id' });
                    tripStore.createIndex('userId', 'userId', { unique: false });
                    tripStore.createIndex('status', 'status', { unique: false });
                    tripStore.createIndex('startTime', 'startTime', { unique: false });
                }

                // Route data store
                if (!db.objectStoreNames.contains('routes')) {
                    const routeStore = db.createObjectStore('routes', { keyPath: 'id' });
                    routeStore.createIndex('providerId', 'providerId', { unique: false });
                    routeStore.createIndex('lastUpdated', 'lastUpdated', { unique: false });
                }

                // Offline actions queue
                if (!db.objectStoreNames.contains('offlineActions')) {
                    const actionStore = db.createObjectStore('offlineActions', { keyPath: 'id', autoIncrement: true });
                    actionStore.createIndex('timestamp', 'timestamp', { unique: false });
                    actionStore.createIndex('type', 'type', { unique: false });
                }

                // Cached API responses
                if (!db.objectStoreNames.contains('apiCache')) {
                    const cacheStore = db.createObjectStore('apiCache', { keyPath: 'url' });
                    cacheStore.createIndex('timestamp', 'timestamp', { unique: false });
                    cacheStore.createIndex('expires', 'expires', { unique: false });
                }

                // Traffic data cache
                if (!db.objectStoreNames.contains('trafficData')) {
                    const trafficStore = db.createObjectStore('trafficData', { keyPath: 'id', autoIncrement: true });
                    trafficStore.createIndex('location', 'location', { unique: false });
                    trafficStore.createIndex('timestamp', 'timestamp', { unique: false });
                }
            };
        });
    }

    setupEventListeners() {
        // Online/offline detection
        window.addEventListener('online', () => this.handleOnline());
        window.addEventListener('offline', () => this.handleOffline());

        // Page visibility changes
        document.addEventListener('visibilitychange', () => this.handleVisibilityChange());

        // Before unload - save critical data
        window.addEventListener('beforeunload', () => this.saveCriticalData());

        // Service worker messages
        if ('serviceWorker' in navigator) {
            navigator.serviceWorker.addEventListener('message', (event) => {
                this.handleServiceWorkerMessage(event);
            });
        }

        // Network information
        if ('connection' in navigator) {
            navigator.connection.addEventListener('change', () => this.handleNetworkChange());
        }
    }

    // Background sync registration
    async registerBackgroundSync() {
        if ('serviceWorker' in navigator && 'sync' in window.ServiceWorkerRegistration.prototype) {
            try {
                const registration = await navigator.serviceWorker.ready;
                await registration.sync.register('sync-offline-data');
                console.log('[PWA] Background sync registered');
            } catch (error) {
                console.log('[PWA] Background sync not supported');
            }
        }
    }

    // Periodic sync for data updates
    async setupPeriodicSync() {
        if ('serviceWorker' in navigator && 'periodicSync' in window.ServiceWorkerRegistration.prototype) {
            try {
                const registration = await navigator.serviceWorker.ready;
                await registration.periodicSync.register('update-routes', {
                    minInterval: 24 * 60 * 60 * 1000 // 24 hours
                });
                console.log('[PWA] Periodic sync registered');
            } catch (error) {
                console.log('[PWA] Periodic sync not supported');
            }
        }
    }

    // Performance monitoring
    initPerformanceMonitoring() {
        if ('PerformanceObserver' in window) {
            // Monitor Core Web Vitals
            this.monitorCoreWebVitals();

            // Monitor navigation timing
            this.monitorNavigationTiming();

            // Monitor resource loading
            this.monitorResourceLoading();
        }
    }

    monitorCoreWebVitals() {
        // Largest Contentful Paint (LCP)
        const lcpObserver = new PerformanceObserver((list) => {
            const entries = list.getEntries();
            const lastEntry = entries[entries.length - 1];
            this.reportMetric('LCP', lastEntry.startTime);
        });
        lcpObserver.observe({ entryTypes: ['largest-contentful-paint'] });

        // First Input Delay (FID)
        const fidObserver = new PerformanceObserver((list) => {
            const entries = list.getEntries();
            entries.forEach((entry) => {
                this.reportMetric('FID', entry.processingStart - entry.startTime);
            });
        });
        fidObserver.observe({ entryTypes: ['first-input'] });

        // Cumulative Layout Shift (CLS)
        let clsValue = 0;
        const clsObserver = new PerformanceObserver((list) => {
            const entries = list.getEntries();
            entries.forEach((entry) => {
                if (!entry.hadRecentInput) {
                    clsValue += entry.value;
                }
            });
            this.reportMetric('CLS', clsValue);
        });
        clsObserver.observe({ entryTypes: ['layout-shift'] });
    }

    monitorNavigationTiming() {
        const navigationObserver = new PerformanceObserver((list) => {
            list.getEntries().forEach((entry) => {
                const metrics = {
                    'DNS Lookup': entry.domainLookupEnd - entry.domainLookupStart,
                    'TCP Connect': entry.connectEnd - entry.connectStart,
                    'Server Response': entry.responseEnd - entry.requestStart,
                    'Page Load': entry.loadEventEnd - entry.navigationStart,
                    'DOM Processing': entry.domContentLoadedEventEnd - entry.responseEnd
                };

                Object.entries(metrics).forEach(([name, value]) => {
                    if (value > 0) {
                        this.reportMetric(name, value);
                    }
                });
            });
        });
        navigationObserver.observe({ entryTypes: ['navigation'] });
    }

    monitorResourceLoading() {
        const resourceObserver = new PerformanceObserver((list) => {
            list.getEntries().forEach((entry) => {
                if (entry.duration > 1000) { // Resources taking more than 1 second
                    this.reportMetric(`Slow Resource: ${entry.name}`, entry.duration);
                }
            });
        });
        resourceObserver.observe({ entryTypes: ['resource'] });
    }

    reportMetric(name, value) {
        console.log(`[Performance] ${name}: ${value}ms`);

        // Store metrics for offline analysis
        this.storeMetric({
            name,
            value,
            timestamp: Date.now(),
            url: window.location.href,
            userAgent: navigator.userAgent,
            connection: navigator.connection?.effectiveType || 'unknown'
        });
    }

    async storeMetric(metric) {
        if (!this.db) return;

        const transaction = this.db.transaction(['metrics'], 'readwrite');
        const store = transaction.objectStore('metrics');
        await store.add(metric);
    }

    // Offline detection and handling
    setupOfflineDetection() {
        this.updateOnlineStatus();

        // Detect slow connections
        if ('connection' in navigator) {
            const connection = navigator.connection;
            if (connection.saveData) {
                document.body.classList.add('save-data');
            }

            if (connection.effectiveType === 'slow-2g' || connection.effectiveType === '2g') {
                document.body.classList.add('slow-connection');
            }
        }
    }

    updateOnlineStatus() {
        this.isOnline = navigator.onLine;
        document.body.classList.toggle('offline', !this.isOnline);

        if (this.isOnline) {
            this.syncOfflineData();
        }
    }

    handleOnline() {
        console.log('[PWA] Connection restored');
        this.updateOnlineStatus();
        this.showNotification('Connection restored', 'You are back online');
    }

    handleOffline() {
        console.log('[PWA] Connection lost');
        this.updateOnlineStatus();
        this.showNotification('Connection lost', 'You are offline. Some features may be limited.');
    }

    handleVisibilityChange() {
        if (document.hidden) {
            // Page is hidden, save any pending data
            this.saveCriticalData();
        } else {
            // Page is visible again, refresh data if needed
            if (this.isOnline) {
                this.refreshData();
            }
        }
    }

    handleNetworkChange() {
        const connection = navigator.connection;
        console.log(`[PWA] Network changed: ${connection.effectiveType}`);

        // Adjust behavior based on connection type
        if (connection.saveData) {
            // Reduce data usage
            this.enableDataSaverMode();
        }

        if (connection.effectiveType === '4g') {
            // High bandwidth, enable rich features
            this.enableHighBandwidthFeatures();
        }
    }

    handleServiceWorkerMessage(event) {
        const { type, data } = event.data;

        switch (type) {
            case 'offline-sync-complete':
                this.showNotification('Sync Complete', 'Your offline data has been synchronized');
                break;

            case 'offline-sync-failed':
                this.showNotification('Sync Failed', 'Failed to sync offline data. Will retry later.');
                break;

            case 'cache-updated':
                this.showNotification('App Updated', 'The app has been updated with the latest features');
                break;
        }
    }

    // Data management
    async saveCriticalData() {
        const criticalData = {
            userPreferences: this.getUserPreferences(),
            currentTrip: this.getCurrentTripData(),
            pendingActions: this.getPendingActions(),
            timestamp: Date.now()
        };

        try {
            localStorage.setItem('tpt-critical-data', JSON.stringify(criticalData));
        } catch (error) {
            console.error('[PWA] Failed to save critical data:', error);
        }
    }

    async storeOfflineAction(action) {
        if (!this.db) return;

        const transaction = this.db.transaction(['offlineActions'], 'readwrite');
        const store = transaction.objectStore('offlineActions');

        const offlineAction = {
            ...action,
            timestamp: Date.now(),
            synced: false
        };

        await store.add(offlineAction);
        this.syncQueue.push(offlineAction);
    }

    async syncOfflineData() {
        if (!this.db || this.syncQueue.length === 0) return;

        try {
            const transaction = this.db.transaction(['offlineActions'], 'readonly');
            const store = transaction.objectStore('offlineActions');
            const index = store.index('timestamp');

            const actions = await index.getAll();

            if (actions.length > 0) {
                const response = await fetch('/api/sync-offline-actions', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({ actions })
                });

                if (response.ok) {
                    // Mark actions as synced
                    const deleteTransaction = this.db.transaction(['offlineActions'], 'readwrite');
                    const deleteStore = deleteTransaction.objectStore('offlineActions');

                    for (const action of actions) {
                        await deleteStore.delete(action.id);
                    }

                    this.syncQueue = [];
                    console.log('[PWA] Offline actions synced successfully');
                }
            }
        } catch (error) {
            console.error('[PWA] Failed to sync offline data:', error);
        }
    }

    async cacheApiResponse(url, data, ttl = 300000) { // 5 minutes default TTL
        if (!this.db) return;

        const transaction = this.db.transaction(['apiCache'], 'readwrite');
        const store = transaction.objectStore('apiCache');

        const cacheEntry = {
            url,
            data,
            timestamp: Date.now(),
            expires: Date.now() + ttl
        };

        await store.put(cacheEntry);
    }

    async getCachedApiResponse(url) {
        if (!this.db) return null;

        const transaction = this.db.transaction(['apiCache'], 'readonly');
        const store = transaction.objectStore('apiCache');

        const entry = await store.get(url);

        if (entry && entry.expires > Date.now()) {
            return entry.data;
        }

        // Remove expired entry
        if (entry) {
            const deleteTransaction = this.db.transaction(['apiCache'], 'readwrite');
            const deleteStore = deleteTransaction.objectStore('apiCache');
            await deleteStore.delete(url);
        }

        return null;
    }

    // UI enhancements
    enableDataSaverMode() {
        document.body.classList.add('data-saver');
        // Disable auto-loading of images, reduce animations, etc.
        console.log('[PWA] Data saver mode enabled');
    }

    enableHighBandwidthFeatures() {
        document.body.classList.remove('data-saver');
        // Enable high-quality images, animations, etc.
        console.log('[PWA] High bandwidth features enabled');
    }

    showNotification(title, body, actions = []) {
        if ('Notification' in window && Notification.permission === 'granted') {
            const notification = new Notification(title, {
                body,
                icon: '/icons/icon-192.png',
                badge: '/icons/icon-192.png',
                actions
            });

            notification.onclick = () => {
                window.focus();
                notification.close();
            };
        }
    }

    // Utility methods
    getUserPreferences() {
        return {
            theme: localStorage.getItem('theme') || 'light',
            language: localStorage.getItem('language') || 'en',
            notifications: JSON.parse(localStorage.getItem('notifications') || '{}')
        };
    }

    getCurrentTripData() {
        // Return current trip data from app state
        return window.currentTrip || null;
    }

    getPendingActions() {
        // Return any pending user actions
        return [];
    }

    async refreshData() {
        // Refresh critical data when page becomes visible
        console.log('[PWA] Refreshing data...');

        // Emit custom event for app to handle
        window.dispatchEvent(new CustomEvent('pwa-data-refresh'));
    }

    // Install prompt handling
    setupInstallPrompt() {
        let deferredPrompt;

        window.addEventListener('beforeinstallprompt', (e) => {
            e.preventDefault();
            deferredPrompt = e;

            // Show custom install button
            this.showInstallPrompt(deferredPrompt);
        });

        window.addEventListener('appinstalled', () => {
            console.log('[PWA] App installed successfully');
            deferredPrompt = null;
        });
    }

    showInstallPrompt(deferredPrompt) {
        const installButton = document.createElement('button');
        installButton.textContent = 'Install App';
        installButton.className = 'install-button';
        installButton.onclick = async () => {
            deferredPrompt.prompt();
            const { outcome } = await deferredPrompt.userChoice;
            console.log(`[PWA] Install outcome: ${outcome}`);
            deferredPrompt = null;
            installButton.remove();
        };

        document.body.appendChild(installButton);

        // Auto-hide after 10 seconds
        setTimeout(() => {
            if (installButton.parentNode) {
                installButton.remove();
            }
        }, 10000);
    }

    // Error handling and recovery
    setupErrorHandling() {
        window.addEventListener('error', (event) => {
            this.handleError('JavaScript Error', event.error);
        });

        window.addEventListener('unhandledrejection', (event) => {
            this.handleError('Unhandled Promise Rejection', event.reason);
        });
    }

    handleError(type, error) {
        console.error(`[PWA] ${type}:`, error);

        // Store error for offline analysis
        this.storeError({
            type,
            message: error.message,
            stack: error.stack,
            url: window.location.href,
            timestamp: Date.now(),
            userAgent: navigator.userAgent
        });
    }

    async storeError(error) {
        if (!this.db) return;

        const transaction = this.db.transaction(['errors'], 'readwrite');
        const store = transaction.objectStore('errors');
        await store.add(error);
    }
}

// Initialize enhanced PWA features
if ('serviceWorker' in navigator) {
    window.enhancedPWA = new EnhancedPWA();
}
