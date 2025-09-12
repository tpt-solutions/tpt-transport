/**
 * TPT Transport - Advanced Service Worker
 * Handles intelligent caching, offline functionality, and push notifications
 * @version 2.0.0
 */

const CACHE_NAME = 'tpt-transport-v2.0.0';
const STATIC_CACHE = 'tpt-transport-static-v2.0.0';
const DYNAMIC_CACHE = 'tpt-transport-dynamic-v2.0.0';
const APP_SHELL_CACHE = 'tpt-transport-shell-v2.0.0';
const IMAGE_CACHE = 'tpt-transport-images-v2.0.0';

// App shell files - critical for PWA functionality
const APP_SHELL_FILES = [
    '/',
    '/index.html',
    '/css/styles.css',
    '/js/app.js',
    '/js/api.js',
    '/js/notifications.js',
    '/js/performance.js',
    '/js/device-fingerprint.js',
    '/manifest.json',
    '/icons/icon-192.png',
    '/icons/icon-512.png'
];

// Static assets to cache
const STATIC_FILES = [
    '/css/styles.css',
    '/js/app.js',
    '/js/api.js',
    '/js/notifications.js',
    '/js/performance.js',
    '/js/device-fingerprint.js',
    '/manifest.json'
];

// Critical API endpoints for offline functionality
const CRITICAL_API_PATTERNS = [
    /\/api\/user\/profile/,
    /\/api\/user\/balance/,
    /\/api\/routes/,
    /\/api\/user\/preferences/
];

// Background sync tags
const SYNC_TAGS = {
    OFFLINE_DATA: 'sync-offline-data',
    ROUTE_UPDATES: 'sync-route-updates',
    USER_DATA: 'sync-user-data'
};

// Install event - cache static files with app shell
self.addEventListener('install', (event) => {
    console.log('[SW] Installing service worker');
    event.waitUntil(
        Promise.all([
            // Cache app shell files
            caches.open(APP_SHELL_CACHE).then(cache => {
                console.log('[SW] Caching app shell files');
                return cache.addAll(APP_SHELL_FILES);
            }),
            // Cache static assets
            caches.open(STATIC_CACHE).then(cache => {
                console.log('[SW] Caching static files');
                return cache.addAll(STATIC_FILES);
            })
        ]).then(() => {
            return self.skipWaiting();
        })
    );
});

// Activate event - clean up old caches
self.addEventListener('activate', (event) => {
    console.log('[SW] Activating service worker');
    event.waitUntil(
        caches.keys().then((cacheNames) => {
            return Promise.all(
                cacheNames.map((cacheName) => {
                    if (cacheName !== STATIC_CACHE && cacheName !== DYNAMIC_CACHE) {
                        console.log('[SW] Deleting old cache:', cacheName);
                        return caches.delete(cacheName);
                    }
                })
            );
        }).then(() => {
            return self.clients.claim();
        })
    );
});

// Fetch event - advanced caching strategies
self.addEventListener('fetch', (event) => {
    const { request } = event;
    const url = new URL(request.url);

    // Handle different resource types with appropriate strategies
    if (url.pathname.startsWith('/api/')) {
        event.respondWith(handleApiRequest(request));
        return;
    }

    // Handle images with dedicated cache
    if (isImageRequest(request)) {
        event.respondWith(handleImageRequest(request));
        return;
    }

    // Handle app shell files (cache-first)
    if (APP_SHELL_FILES.some(file => url.pathname.endsWith(file))) {
        event.respondWith(
            caches.match(request, { cacheName: APP_SHELL_CACHE })
                .then(response => response || fetch(request))
        );
        return;
    }

    // Handle static assets (stale-while-revalidate)
    if (STATIC_FILES.some(file => url.pathname.endsWith(file))) {
        event.respondWith(handleStaleWhileRevalidate(request));
        return;
    }

    // Default strategy: Network first with offline fallback
    event.respondWith(handleNetworkFirst(request));
});

// Advanced API request handling
function handleApiRequest(request) {
    const url = new URL(request.url);

    // Critical API endpoints - cache-first with background refresh
    if (CRITICAL_API_PATTERNS.some(pattern => pattern.test(url.pathname))) {
        return handleCacheFirstWithRefresh(request);
    }

    // User-specific data - network-first
    if (url.pathname.includes('/user/')) {
        return handleNetworkFirst(request);
    }

    // Trip data - cache with frequent updates
    if (url.pathname.includes('/trip')) {
        return handleStaleWhileRevalidate(request);
    }

    // Default API strategy
    return handleNetworkFirst(request);
}

// Handle image requests with responsive image caching
function handleImageRequest(request) {
    return caches.match(request, { cacheName: IMAGE_CACHE })
        .then(response => {
            if (response) {
                // Check if image is still fresh
                const cacheTime = new Date(response.headers.get('sw-cache-time'));
                const now = new Date();
                const age = (now - cacheTime) / 1000 / 60 / 60; // hours

                if (age < 24) { // 24 hours
                    return response;
                }
            }

            // Fetch new image
            return fetch(request).then(response => {
                if (response.status === 200) {
                    const responseClone = response.clone();
                    // Add cache timestamp
                    const headers = new Headers(responseClone.headers);
                    headers.set('sw-cache-time', new Date().toISOString());

                    const modifiedResponse = new Response(responseClone.body, {
                        status: responseClone.status,
                        statusText: responseClone.statusText,
                        headers: headers
                    });

                    caches.open(IMAGE_CACHE).then(cache => {
                        cache.put(request, modifiedResponse);
                    });
                }
                return response;
            });
        });
}

// Cache-first with background refresh strategy
function handleCacheFirstWithRefresh(request) {
    return caches.match(request).then(response => {
        if (response) {
            // Refresh cache in background
            fetch(request).then(freshResponse => {
                if (freshResponse.status === 200) {
                    caches.open(DYNAMIC_CACHE).then(cache => {
                        cache.put(request, freshResponse.clone());
                    });
                }
            }).catch(() => {
                // Background refresh failed, use cached version
            });

            return response;
        }

        // No cache, fetch from network
        return fetch(request).then(response => {
            if (response.status === 200) {
                caches.open(DYNAMIC_CACHE).then(cache => {
                    cache.put(request, response.clone());
                });
            }
            return response;
        });
    });
}

// Stale-while-revalidate strategy
function handleStaleWhileRevalidate(request) {
    return caches.match(request).then(response => {
        const fetchPromise = fetch(request).then(networkResponse => {
            if (networkResponse.status === 200) {
                caches.open(DYNAMIC_CACHE).then(cache => {
                    cache.put(request, networkResponse.clone());
                });
            }
            return networkResponse;
        });

        return response || fetchPromise;
    });
}

// Network-first strategy with offline fallback
function handleNetworkFirst(request) {
    return fetch(request)
        .then(response => {
            // Cache successful responses
            if (response.status === 200 && shouldCacheResponse(response)) {
                const responseClone = response.clone();
                caches.open(DYNAMIC_CACHE).then(cache => {
                    cache.put(request, responseClone);
                });
            }
            return response;
        })
        .catch(() => {
            // Network failed, try cache
            return caches.match(request).then(response => {
                if (response) {
                    return response;
                }
                // No cache available, return offline page
                return caches.match('/offline.html') || new Response('Offline', { status: 503 });
            });
        });
}

// Helper functions
function isImageRequest(request) {
    return request.destination === 'image' ||
           /\.(png|jpg|jpeg|gif|webp|svg|ico)$/i.test(request.url);
}

function shouldCacheResponse(response) {
    return response.status === 200 &&
           response.type === 'basic' &&
           !response.headers.get('cache-control')?.includes('no-store');
}

// Handle API requests with different strategies
function handleApiRequest(request) {
    const url = new URL(request.url);

    // Cache-first for read-only data
    if (request.method === 'GET' && API_CACHE_PATTERNS.some(pattern => pattern.test(url.pathname))) {
        return caches.match(request)
            .then((response) => {
                if (response) {
                    return response;
                }
                return fetch(request)
                    .then((response) => {
                        if (response.status === 200) {
                            const responseClone = response.clone();
                            caches.open(DYNAMIC_CACHE)
                                .then((cache) => {
                                    cache.put(request, responseClone);
                                });
                        }
                        return response;
                    });
            });
    }

    // Network-first for dynamic data
    return fetch(request)
        .then((response) => {
            if (response.status === 200) {
                const responseClone = response.clone();
                caches.open(DYNAMIC_CACHE)
                    .then((cache) => {
                        cache.put(request, responseClone);
                    });
            }
            return response;
        })
        .catch(() => {
            return caches.match(request);
        });
}

// Push notification event
self.addEventListener('push', (event) => {
    console.log('[SW] Push received:', event);

    let data = {};

    if (event.data) {
        data = event.data.json();
    }

    const options = {
        body: data.body || 'You have a new notification',
        icon: '/icons/icon-192.png',
        badge: '/icons/icon-192.png',
        vibrate: [100, 50, 100],
        data: {
            dateOfArrival: Date.now(),
            primaryKey: data.id || 1,
            type: data.type || 'general',
            tripId: data.tripId,
            userId: data.userId
        },
        actions: [
            {
                action: 'view',
                title: 'View',
                icon: '/icons/icon-192.png'
            },
            {
                action: 'dismiss',
                title: 'Dismiss'
            }
        ],
        requireInteraction: true,
        silent: false
    };

    // Customize notification based on type
    switch (data.type) {
        case 'trip_started':
            options.title = '🚍 Trip Started';
            options.body = `Your trip on ${data.routeName || 'Route'} has started`;
            options.actions = [
                {
                    action: 'track',
                    title: 'Track Trip',
                    icon: '/icons/icon-192.png'
                },
                {
                    action: 'dismiss',
                    title: 'Dismiss'
                }
            ];
            break;

        case 'trip_completed':
            options.title = '✅ Trip Completed';
            options.body = `Your trip has been completed. Fare: $${data.fare || '0.00'}`;
            options.actions = [
                {
                    action: 'view_receipt',
                    title: 'View Receipt',
                    icon: '/icons/icon-192.png'
                },
                {
                    action: 'rate_trip',
                    title: 'Rate Trip'
                }
            ];
            break;

        case 'payment_received':
            options.title = '💰 Payment Received';
            options.body = `Payment of $${data.amount || '0.00'} has been processed`;
            break;

        case 'low_balance':
            options.title = '⚠️ Low Balance Warning';
            options.body = `Your balance is low: $${data.balance || '0.00'}. Please top up.`;
            options.actions = [
                {
                    action: 'add_funds',
                    title: 'Add Funds',
                    icon: '/icons/icon-192.png'
                }
            ];
            break;

        case 'route_delay':
            options.title = '⏰ Route Delay';
            options.body = `Your route ${data.routeName || ''} is experiencing delays`;
            break;

        case 'support_update':
            options.title = '🎧 Support Update';
            options.body = `Update on your support ticket: ${data.ticketNumber || ''}`;
            options.actions = [
                {
                    action: 'view_ticket',
                    title: 'View Ticket',
                    icon: '/icons/icon-192.png'
                }
            ];
            break;

        default:
            options.title = data.title || 'TPT Transport';
    }

    event.waitUntil(
        self.registration.showNotification(options.title, options)
    );
});

// Notification click event
self.addEventListener('notificationclick', (event) => {
    console.log('[SW] Notification click received:', event);

    event.notification.close();

    const action = event.action;
    const data = event.notification.data;

    // Handle different actions
    switch (action) {
        case 'view':
        case 'track':
        case 'view_receipt':
        case 'view_ticket':
            event.waitUntil(
                clients.openWindow('/?action=' + action + (data.tripId ? '&tripId=' + data.tripId : ''))
            );
            break;

        case 'rate_trip':
            event.waitUntil(
                clients.openWindow('/?action=rate_trip&tripId=' + (data.tripId || ''))
            );
            break;

        case 'add_funds':
            event.waitUntil(
                clients.openWindow('/?action=add_funds')
            );
            break;

        default:
            // Default action - open the app
            event.waitUntil(
                clients.openWindow('/')
            );
    }
});

// Background sync for offline data
self.addEventListener('sync', (event) => {
    console.log('[SW] Background sync triggered:', event.tag);

    if (event.tag === 'sync-offline-data') {
        event.waitUntil(syncOfflineData());
    }
});

// Periodic background sync
self.addEventListener('periodicsync', (event) => {
    console.log('[SW] Periodic sync triggered:', event.tag);

    if (event.tag === 'update-routes') {
        event.waitUntil(updateCachedRoutes());
    }
});

// Message event for communication with main thread
self.addEventListener('message', (event) => {
    console.log('[SW] Message received:', event.data);

    const { type, data } = event.data;

    switch (type) {
        case 'SKIP_WAITING':
            self.skipWaiting();
            break;

        case 'GET_VERSION':
            event.ports[0].postMessage({
                version: '1.0.0',
                cacheName: CACHE_NAME
            });
            break;

        case 'CLEAR_CACHE':
            clearAllCaches();
            break;

        case 'UPDATE_CACHE':
            updateCache(data.urls);
            break;
    }
});

// Sync offline data
async function syncOfflineData() {
    try {
        console.log('[SW] Syncing offline data...');

        // Get offline data from IndexedDB or localStorage
        const offlineData = await getOfflineData();

        if (!offlineData || offlineData.length === 0) {
            console.log('[SW] No offline data to sync');
            return;
        }

        // Send data to server
        const response = await fetch('/api/sync-offline', {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json'
            },
            body: JSON.stringify({
                data: offlineData,
                device_info: getDeviceInfo()
            })
        });

        if (response.ok) {
            // Clear synced data
            await clearOfflineData();
            console.log('[SW] Offline data synced successfully');

            // Notify clients
            notifyClients('offline-sync-complete', { success: true });
        } else {
            console.error('[SW] Failed to sync offline data');
            notifyClients('offline-sync-failed', { error: 'Server error' });
        }

    } catch (error) {
        console.error('[SW] Error syncing offline data:', error);
        notifyClients('offline-sync-failed', { error: error.message });
    }
}

// Update cached routes
async function updateCachedRoutes() {
    try {
        console.log('[SW] Updating cached routes...');

        const response = await fetch('/api/routes?cache=true');
        if (response.ok) {
            const routes = await response.json();

            // Cache routes in IndexedDB
            await cacheRoutes(routes);

            console.log('[SW] Routes updated successfully');
        }
    } catch (error) {
        console.error('[SW] Error updating routes:', error);
    }
}

// Clear all caches
async function clearAllCaches() {
    const cacheNames = await caches.keys();
    await Promise.all(
        cacheNames.map(cacheName => caches.delete(cacheName))
    );
    console.log('[SW] All caches cleared');
}

// Update cache with new URLs
async function updateCache(urls) {
    const cache = await caches.open(DYNAMIC_CACHE);
    await cache.addAll(urls);
    console.log('[SW] Cache updated with new URLs');
}

// Get offline data (placeholder - would use IndexedDB in production)
async function getOfflineData() {
    // This would typically get data from IndexedDB
    return [];
}

// Clear offline data
async function clearOfflineData() {
    // This would typically clear IndexedDB data
    console.log('[SW] Offline data cleared');
}

// Cache routes
async function cacheRoutes(routes) {
    // This would typically store in IndexedDB
    console.log('[SW] Routes cached');
}

// Get device info
function getDeviceInfo() {
    return {
        userAgent: navigator.userAgent,
        platform: navigator.platform,
        language: navigator.language,
        online: navigator.onLine
    };
}

// Notify all clients
async function notifyClients(type, data) {
    const clients = await self.clients.matchAll();
    clients.forEach(client => {
        client.postMessage({
            type: type,
            data: data
        });
    });
}

// Error handling
self.addEventListener('error', (event) => {
    console.error('[SW] Error:', event.error);
});

self.addEventListener('unhandledrejection', (event) => {
    console.error('[SW] Unhandled rejection:', event.reason);
});
