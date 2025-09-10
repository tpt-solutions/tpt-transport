/**
 * Notification Manager for TPT Driver App
 * Handles push notifications, in-app notifications, and notification permissions
 */

class NotificationManager {
    constructor() {
        this.isSupported = 'Notification' in window;
        this.permission = null;
        this.registration = null;
        this.vapidPublicKey = null;
        this.notifications = [];
        this.onNotification = null;
    }

    /**
     * Initialize notification manager
     */
    async init(vapidPublicKey = null) {
        this.vapidPublicKey = vapidPublicKey;

        if (!this.isSupported) {
            console.warn('Notifications are not supported in this browser');
            return false;
        }

        // Check current permission status
        this.permission = Notification.permission;

        // Register service worker for push notifications
        await this.registerServiceWorker();

        return true;
    }

    /**
     * Register service worker for push notifications
     */
    async registerServiceWorker() {
        if (!('serviceWorker' in navigator)) {
            console.warn('Service workers are not supported');
            return;
        }

        try {
            this.registration = await navigator.serviceWorker.register('/driver/sw.js');

            // Handle service worker updates
            this.registration.addEventListener('updatefound', () => {
                const newWorker = this.registration.installing;
                newWorker.addEventListener('statechange', () => {
                    if (newWorker.state === 'installed' && navigator.serviceWorker.controller) {
                        this.showUpdateNotification();
                    }
                });
            });

            console.log('Service worker registered for notifications');
        } catch (error) {
            console.error('Service worker registration failed:', error);
        }
    }

    /**
     * Request notification permission
     */
    async requestPermission() {
        if (!this.isSupported) {
            throw new Error('Notifications are not supported');
        }

        try {
            this.permission = await Notification.requestPermission();

            if (this.permission === 'granted') {
                console.log('Notification permission granted');
                await this.subscribeToPush();
                return true;
            } else {
                console.log('Notification permission denied');
                return false;
            }
        } catch (error) {
            console.error('Failed to request notification permission:', error);
            return false;
        }
    }

    /**
     * Subscribe to push notifications
     */
    async subscribeToPush() {
        if (!this.registration) {
            console.error('Service worker not registered');
            return null;
        }

        try {
            const subscription = await this.registration.pushManager.subscribe({
                userVisibleOnly: true,
                applicationServerKey: this.urlBase64ToUint8Array(this.vapidPublicKey)
            });

            // Send subscription to server
            await this.sendSubscriptionToServer(subscription);

            console.log('Push subscription created');
            return subscription;
        } catch (error) {
            console.error('Failed to subscribe to push notifications:', error);
            return null;
        }
    }

    /**
     * Send push subscription to server
     */
    async sendSubscriptionToServer(subscription) {
        try {
            const subscriptionData = {
                endpoint: subscription.endpoint,
                keys: {
                    p256dh: this.arrayBufferToBase64(subscription.getKey('p256dh')),
                    auth: this.arrayBufferToBase64(subscription.getKey('auth'))
                }
            };

            await apiClient.sendPushSubscription(subscriptionData);
        } catch (error) {
            console.error('Failed to send subscription to server:', error);
        }
    }

    /**
     * Show in-app notification
     */
    showNotification(title, options = {}) {
        const defaultOptions = {
            body: '',
            icon: '/driver/icons/icon-192.png',
            badge: '/driver/icons/icon-192.png',
            tag: 'tpt-driver',
            requireInteraction: false,
            silent: false,
            ...options
        };

        // Store notification for history
        const notification = {
            id: Date.now(),
            title,
            body: defaultOptions.body,
            timestamp: new Date(),
            read: false,
            ...options
        };

        this.notifications.unshift(notification);

        // Limit stored notifications
        if (this.notifications.length > 50) {
            this.notifications = this.notifications.slice(0, 50);
        }

        // Show browser notification if permission granted
        if (this.permission === 'granted') {
            try {
                const browserNotification = new Notification(title, defaultOptions);

                browserNotification.onclick = () => {
                    this.handleNotificationClick(notification);
                    browserNotification.close();
                };

                // Auto-close after 5 seconds
                setTimeout(() => {
                    browserNotification.close();
                }, 5000);

            } catch (error) {
                console.error('Failed to show browser notification:', error);
            }
        }

        // Show in-app notification
        this.showInAppNotification(notification);

        // Call notification callback
        if (this.onNotification) {
            this.onNotification(notification);
        }

        return notification;
    }

    /**
     * Show in-app notification
     */
    showInAppNotification(notification) {
        const container = document.getElementById('notification-container');
        if (!container) {
            // Create container if it doesn't exist
            const newContainer = document.createElement('div');
            newContainer.id = 'notification-container';
            newContainer.className = 'notification-container';
            document.body.appendChild(newContainer);
        }

        const notificationElement = document.createElement('div');
        notificationElement.className = 'in-app-notification';
        notificationElement.innerHTML = `
            <div class="notification-content">
                <div class="notification-title">${notification.title}</div>
                <div class="notification-body">${notification.body || ''}</div>
            </div>
            <button class="notification-close" onclick="this.parentElement.remove()">×</button>
        `;

        // Add to container
        const containerElement = document.getElementById('notification-container');
        containerElement.appendChild(notificationElement);

        // Auto-remove after 5 seconds
        setTimeout(() => {
            if (notificationElement.parentElement) {
                notificationElement.remove();
            }
        }, 5000);

        // Add click handler
        notificationElement.addEventListener('click', () => {
            this.handleNotificationClick(notification);
            notificationElement.remove();
        });
    }

    /**
     * Handle notification click
     */
    handleNotificationClick(notification) {
        // Mark as read
        notification.read = true;

        // Focus window
        window.focus();

        // Handle different notification types
        switch (notification.type) {
            case 'trip_request':
                // Navigate to dashboard
                if (window.driverApp) {
                    window.driverApp.navigateToPage('dashboard');
                }
                break;
            case 'passenger_checkin':
                // Navigate to passengers page
                if (window.driverApp) {
                    window.driverApp.navigateToPage('passengers');
                }
                break;
            case 'emergency':
                // Show emergency modal
                if (window.driverApp) {
                    window.driverApp.showEmergencyModal();
                }
                break;
            default:
                // Navigate to dashboard
                if (window.driverApp) {
                    window.driverApp.navigateToPage('dashboard');
                }
        }
    }

    /**
     * Show update notification
     */
    showUpdateNotification() {
        this.showNotification('App Update Available', {
            body: 'A new version is available. Refresh to update.',
            icon: '/driver/icons/icon-192.png',
            tag: 'app-update',
            requireInteraction: true,
            actions: [
                { action: 'update', title: 'Update Now' },
                { action: 'dismiss', title: 'Later' }
            ]
        });
    }

    /**
     * Get notification history
     */
    getNotifications(limit = 20) {
        return this.notifications.slice(0, limit);
    }

    /**
     * Mark notification as read
     */
    markAsRead(notificationId) {
        const notification = this.notifications.find(n => n.id === notificationId);
        if (notification) {
            notification.read = true;
        }
    }

    /**
     * Clear all notifications
     */
    clearNotifications() {
        this.notifications = [];

        // Clear in-app notifications
        const container = document.getElementById('notification-container');
        if (container) {
            container.innerHTML = '';
        }
    }

    /**
     * Get unread count
     */
    getUnreadCount() {
        return this.notifications.filter(n => !n.read).length;
    }

    /**
     * Handle push message
     */
    async handlePushMessage(payload) {
        console.log('Received push message:', payload);

        const notification = {
            id: Date.now(),
            title: payload.title || 'TPT Driver',
            body: payload.body || '',
            type: payload.type || 'general',
            data: payload.data || {},
            timestamp: new Date(),
            read: false
        };

        this.showNotification(notification.title, {
            body: notification.body,
            tag: payload.tag || 'tpt-driver',
            data: notification.data
        });
    }

    /**
     * Send test notification
     */
    sendTestNotification() {
        this.showNotification('Test Notification', {
            body: 'This is a test notification from TPT Driver',
            icon: '/driver/icons/icon-192.png'
        });
    }

    /**
     * Check notification support
     */
    isNotificationSupported() {
        return this.isSupported;
    }

    /**
     * Get permission status
     */
    getPermissionStatus() {
        return this.permission;
    }

    /**
     * Utility: Convert VAPID key
     */
    urlBase64ToUint8Array(base64String) {
        const padding = '='.repeat((4 - base64String.length % 4) % 4);
        const base64 = (base64String + padding)
            .replace(/-/g, '+')
            .replace(/_/g, '/');

        const rawData = window.atob(base64);
        const outputArray = new Uint8Array(rawData.length);

        for (let i = 0; i < rawData.length; ++i) {
            outputArray[i] = rawData.charCodeAt(i);
        }
        return outputArray;
    }

    /**
     * Utility: Convert ArrayBuffer to base64
     */
    arrayBufferToBase64(buffer) {
        const bytes = new Uint8Array(buffer);
        let binary = '';
        for (let i = 0; i < bytes.byteLength; i++) {
            binary += String.fromCharCode(bytes[i]);
        }
        return window.btoa(binary);
    }
}

// Global notification manager instance
let notificationManager = null;

/**
 * Initialize notification manager
 */
function initNotificationManager(vapidPublicKey = null) {
    notificationManager = new NotificationManager();
    return notificationManager.init(vapidPublicKey);
}

/**
 * Request notification permission
 */
async function requestNotificationPermission() {
    if (!notificationManager) {
        console.error('Notification manager not initialized');
        return false;
    }

    return await notificationManager.requestPermission();
}

/**
 * Show notification
 */
function showNotification(title, options = {}) {
    if (!notificationManager) {
        console.error('Notification manager not initialized');
        return null;
    }

    return notificationManager.showNotification(title, options);
}

/**
 * Get notification history
 */
function getNotifications(limit = 20) {
    if (!notificationManager) {
        return [];
    }

    return notificationManager.getNotifications(limit);
}

/**
 * Get unread notification count
 */
function getUnreadNotificationCount() {
    if (!notificationManager) {
        return 0;
    }

    return notificationManager.getUnreadCount();
}

/**
 * Clear all notifications
 */
function clearNotifications() {
    if (notificationManager) {
        notificationManager.clearNotifications();
    }
}

/**
 * Handle incoming push message
 */
function handlePushMessage(payload) {
    if (notificationManager) {
        notificationManager.handlePushMessage(payload);
    }
}

// Service Worker message handler
if ('serviceWorker' in navigator) {
    navigator.serviceWorker.addEventListener('message', (event) => {
        if (event.data && event.data.type === 'push') {
            handlePushMessage(event.data.payload);
        }
    });
}

// Export for use in other modules
window.NotificationManager = NotificationManager;
window.initNotificationManager = initNotificationManager;
window.requestNotificationPermission = requestNotificationPermission;
window.showNotification = showNotification;
window.getNotifications = getNotifications;
window.getUnreadNotificationCount = getUnreadNotificationCount;
window.clearNotifications = clearNotifications;
window.handlePushMessage = handlePushMessage;
