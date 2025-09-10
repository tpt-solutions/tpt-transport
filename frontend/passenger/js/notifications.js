/**
 * Notification Manager for TPT Passenger App
 * Handles push notifications, in-app notifications, and notification permissions
 */

class NotificationManager {
    constructor() {
        this.isSupported = 'Notification' in window && 'serviceWorker' in navigator;
        this.permission = null;
        this.registration = null;
        this.vapidPublicKey = null;
        this.notifications = [];
        this.onNotification = null;
        this.unreadCount = 0;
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

        // Register service worker if not already registered
        await this.registerServiceWorker();

        // Load stored notifications
        this.loadStoredNotifications();

        // Setup message listener for service worker communication
        this.setupMessageListener();

        console.log('Notification manager initialized');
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
            // Check if service worker is already registered
            this.registration = await navigator.serviceWorker.getRegistration('/');

            if (!this.registration) {
                this.registration = await navigator.serviceWorker.register('/sw.js');
                console.log('Service worker registered for notifications');
            }

            // Handle service worker updates
            this.registration.addEventListener('updatefound', () => {
                const newWorker = this.registration.installing;
                newWorker.addEventListener('statechange', () => {
                    if (newWorker.state === 'installed' && navigator.serviceWorker.controller) {
                        this.showUpdateNotification();
                    }
                });
            });

        } catch (error) {
            console.error('Service worker registration failed:', error);
        }
    }

    /**
     * Setup message listener for service worker communication
     */
    setupMessageListener() {
        if (!navigator.serviceWorker) return;

        navigator.serviceWorker.addEventListener('message', (event) => {
            const { type, data } = event.data;

            switch (type) {
                case 'notification-received':
                    this.handlePushMessage(data);
                    break;
                case 'offline-sync-complete':
                    this.showNotification('Offline data synced successfully', 'success');
                    break;
                case 'offline-sync-failed':
                    this.showNotification('Failed to sync offline data', 'warning');
                    break;
            }
        });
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

            // Use the API client to send subscription
            if (window.apiClient) {
                await window.apiClient.sendPushSubscription(subscriptionData);
            }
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
            type: 'info',
            duration: 5000,
            persistent: false,
            actions: [],
            ...options
        };

        // Create notification object
        const notification = {
            id: Date.now(),
            title,
            body: defaultOptions.body,
            type: defaultOptions.type,
            timestamp: new Date(),
            read: false,
            persistent: defaultOptions.persistent,
            actions: defaultOptions.actions,
            data: options.data || {}
        };

        // Store notification
        this.notifications.unshift(notification);
        this.saveStoredNotifications();

        // Update unread count
        if (!notification.read) {
            this.unreadCount++;
            this.updateNotificationBadge();
        }

        // Limit stored notifications
        if (this.notifications.length > 50) {
            this.notifications = this.notifications.slice(0, 50);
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
     * Show in-app notification UI
     */
    showInAppNotification(notification) {
        // Create notification container if it doesn't exist
        let container = document.getElementById('notification-container');
        if (!container) {
            container = document.createElement('div');
            container.id = 'notification-container';
            container.className = 'notification-container';
            document.body.appendChild(container);
        }

        // Create notification element
        const notificationElement = document.createElement('div');
        notificationElement.className = `in-app-notification ${notification.type}`;
        notificationElement.setAttribute('data-id', notification.id);

        notificationElement.innerHTML = `
            <div class="notification-content">
                <div class="notification-title">${notification.title}</div>
                <div class="notification-body">${notification.body || ''}</div>
                ${notification.actions.length > 0 ? `
                    <div class="notification-actions">
                        ${notification.actions.map(action => `
                            <button class="notification-action-btn" data-action="${action.action}">
                                ${action.title}
                            </button>
                        `).join('')}
                    </div>
                ` : ''}
            </div>
            <button class="notification-close" data-id="${notification.id}">×</button>
        `;

        // Add to container
        container.appendChild(notificationElement);

        // Setup event listeners
        notificationElement.addEventListener('click', (e) => {
            if (!e.target.classList.contains('notification-action-btn') &&
                !e.target.classList.contains('notification-close')) {
                this.handleNotificationClick(notification);
                this.markAsRead(notification.id);
                notificationElement.remove();
            }
        });

        // Action button handlers
        notificationElement.querySelectorAll('.notification-action-btn').forEach(btn => {
            btn.addEventListener('click', (e) => {
                e.stopPropagation();
                this.handleNotificationAction(notification, e.target.dataset.action);
                notificationElement.remove();
            });
        });

        // Close button handler
        notificationElement.querySelector('.notification-close').addEventListener('click', (e) => {
            e.stopPropagation();
            notificationElement.remove();
        });

        // Auto-remove after duration (unless persistent)
        if (!notification.persistent) {
            setTimeout(() => {
                if (notificationElement.parentElement) {
                    notificationElement.remove();
                }
            }, 5000);
        }

        // Add slide-in animation
        setTimeout(() => {
            notificationElement.classList.add('show');
        }, 10);
    }

    /**
     * Handle notification click
     */
    handleNotificationClick(notification) {
        // Mark as read
        this.markAsRead(notification.id);

        // Handle different notification types
        switch (notification.type) {
            case 'trip_started':
                if (window.app) {
                    window.app.navigateToPage('trips');
                }
                break;
            case 'trip_completed':
                if (window.app) {
                    window.app.navigateToPage('trips');
                    // Could show receipt modal
                }
                break;
            case 'payment_success':
                if (window.app) {
                    window.app.navigateToPage('payments');
                }
                break;
            case 'low_balance':
                if (window.app) {
                    window.app.showAddFunds();
                }
                break;
            case 'support_update':
                if (window.app) {
                    window.app.navigateToPage('support');
                }
                break;
            default:
                // Default action - navigate to home
                if (window.app) {
                    window.app.navigateToPage('home');
                }
        }
    }

    /**
     * Handle notification action
     */
    handleNotificationAction(notification, action) {
        this.markAsRead(notification.id);

        switch (action) {
            case 'view_trip':
                if (window.app) {
                    window.app.navigateToPage('trips');
                }
                break;
            case 'view_receipt':
                // Show receipt modal
                this.showReceiptModal(notification.data.tripId);
                break;
            case 'rate_trip':
                // Show rating modal
                this.showTripRatingModal(notification.data.tripId);
                break;
            case 'add_funds':
                if (window.app) {
                    window.app.showAddFunds();
                }
                break;
            case 'view_ticket':
                if (window.app) {
                    window.app.navigateToPage('support');
                }
                break;
        }
    }

    /**
     * Show update notification
     */
    showUpdateNotification() {
        this.showNotification('App Update Available', {
            body: 'A new version is available. Refresh to update.',
            type: 'info',
            persistent: true,
            actions: [
                { action: 'update', title: 'Update Now' },
                { action: 'dismiss', title: 'Later' }
            ]
        });
    }

    /**
     * Handle push message
     */
    async handlePushMessage(payload) {
        console.log('Received push message:', payload);

        const notification = {
            id: Date.now(),
            title: payload.title || 'TPT Transport',
            body: payload.body || '',
            type: payload.type || 'general',
            timestamp: new Date(),
            read: false,
            data: payload.data || {},
            actions: payload.actions || []
        };

        // Customize notification based on type
        this.customizeNotificationByType(notification, payload);

        this.showNotification(notification.title, {
            body: notification.body,
            type: notification.type,
            actions: notification.actions,
            data: notification.data
        });
    }

    /**
     * Customize notification based on type
     */
    customizeNotificationByType(notification, payload) {
        switch (payload.type) {
            case 'trip_started':
                notification.title = '🚍 Trip Started';
                notification.body = `Your trip on ${payload.routeName || 'your route'} has started`;
                notification.type = 'success';
                notification.actions = [
                    { action: 'view_trip', title: 'View Trip' }
                ];
                break;

            case 'trip_completed':
                notification.title = '✅ Trip Completed';
                notification.body = `Your trip has been completed. Fare: $${payload.fare || '0.00'}`;
                notification.type = 'success';
                notification.actions = [
                    { action: 'view_receipt', title: 'View Receipt' },
                    { action: 'rate_trip', title: 'Rate Trip' }
                ];
                break;

            case 'trip_cancelled':
                notification.title = '❌ Trip Cancelled';
                notification.body = `Your trip has been cancelled`;
                notification.type = 'warning';
                break;

            case 'payment_success':
                notification.title = '💰 Payment Successful';
                notification.body = `Payment of $${payload.amount || '0.00'} has been processed`;
                notification.type = 'success';
                notification.actions = [
                    { action: 'view_transaction', title: 'View Details' }
                ];
                break;

            case 'payment_failed':
                notification.title = '❌ Payment Failed';
                notification.body = `Payment of $${payload.amount || '0.00'} could not be processed`;
                notification.type = 'error';
                notification.actions = [
                    { action: 'retry_payment', title: 'Retry' }
                ];
                break;

            case 'low_balance':
                notification.title = '⚠️ Low Balance';
                notification.body = `Your balance is low: $${payload.balance || '0.00'}. Please add funds.`;
                notification.type = 'warning';
                notification.actions = [
                    { action: 'add_funds', title: 'Add Funds' }
                ];
                break;

            case 'route_delay':
                notification.title = '⏰ Route Delay';
                notification.body = `Your route ${payload.routeName || ''} is experiencing delays`;
                notification.type = 'warning';
                break;

            case 'support_update':
                notification.title = '🎧 Support Update';
                notification.body = `Update on your support ticket: ${payload.ticketNumber || ''}`;
                notification.type = 'info';
                notification.actions = [
                    { action: 'view_ticket', title: 'View Ticket' }
                ];
                break;

            case 'group_invitation':
                notification.title = '👥 Group Invitation';
                notification.body = `You've been invited to join ${payload.groupName || 'a group'}`;
                notification.type = 'info';
                notification.actions = [
                    { action: 'view_invitation', title: 'View Invitation' }
                ];
                break;

            case 'promotion':
                notification.title = '🎉 Special Offer';
                notification.body = payload.body || 'Check out our latest offers!';
                notification.type = 'info';
                notification.actions = [
                    { action: 'view_offer', title: 'View Offer' }
                ];
                break;
        }
    }

    /**
     * Show receipt modal (placeholder)
     */
    showReceiptModal(tripId) {
        // This would show a receipt modal
        console.log('Showing receipt for trip:', tripId);
        if (window.app) {
            window.app.showNotification('Receipt feature coming soon!', 'info');
        }
    }

    /**
     * Show trip rating modal (placeholder)
     */
    showTripRatingModal(tripId) {
        // This would show a rating modal
        console.log('Showing rating modal for trip:', tripId);
        if (window.app) {
            window.app.showNotification('Rating feature coming soon!', 'info');
        }
    }

    /**
     * Mark notification as read
     */
    markAsRead(notificationId) {
        const notification = this.notifications.find(n => n.id === notificationId);
        if (notification && !notification.read) {
            notification.read = true;
            this.unreadCount = Math.max(0, this.unreadCount - 1);
            this.updateNotificationBadge();
            this.saveStoredNotifications();
        }
    }

    /**
     * Update notification badge
     */
    updateNotificationBadge() {
        const badgeElement = document.getElementById('notification-count');
        if (badgeElement) {
            if (this.unreadCount > 0) {
                badgeElement.textContent = this.unreadCount > 99 ? '99+' : this.unreadCount;
                badgeElement.style.display = 'inline-block';
            } else {
                badgeElement.style.display = 'none';
            }
        }

        // Update document title if there are unread notifications
        const baseTitle = 'TPT Transport';
        if (this.unreadCount > 0) {
            document.title = `(${this.unreadCount}) ${baseTitle}`;
        } else {
            document.title = baseTitle;
        }
    }

    /**
     * Get notifications
     */
    getNotifications(limit = 20) {
        return this.notifications.slice(0, limit);
    }

    /**
     * Get unread notifications
     */
    getUnreadNotifications() {
        return this.notifications.filter(n => !n.read);
    }

    /**
     * Clear all notifications
     */
    clearNotifications() {
        this.notifications = [];
        this.unreadCount = 0;
        this.updateNotificationBadge();
        this.saveStoredNotifications();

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
        return this.unreadCount;
    }

    /**
     * Load stored notifications
     */
    loadStoredNotifications() {
        try {
            const stored = localStorage.getItem('tpt_notifications');
            if (stored) {
                const parsed = JSON.parse(stored);
                this.notifications = parsed.notifications || [];
                this.unreadCount = parsed.unreadCount || 0;

                // Convert timestamp strings back to Date objects
                this.notifications.forEach(n => {
                    n.timestamp = new Date(n.timestamp);
                });
            }
        } catch (error) {
            console.error('Failed to load stored notifications:', error);
            this.notifications = [];
            this.unreadCount = 0;
        }
    }

    /**
     * Save stored notifications
     */
    saveStoredNotifications() {
        try {
            const data = {
                notifications: this.notifications,
                unreadCount: this.unreadCount
            };
            localStorage.setItem('tpt_notifications', JSON.stringify(data));
        } catch (error) {
            console.error('Failed to save notifications:', error);
        }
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
     * Send test notification
     */
    sendTestNotification() {
        this.showNotification('Test Notification', {
            body: 'This is a test notification from TPT Transport',
            type: 'info'
        });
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
async function initNotificationManager(vapidPublicKey = null) {
    if (!notificationManager) {
        notificationManager = new NotificationManager();
    }
    return await notificationManager.init(vapidPublicKey);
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
 * Get notifications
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
 * Mark notification as read
 */
function markNotificationAsRead(notificationId) {
    if (notificationManager) {
        notificationManager.markAsRead(notificationId);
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
window.markNotificationAsRead = markNotificationAsRead;
window.handlePushMessage = handlePushMessage;
