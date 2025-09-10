/**
 * TPT Transport Wear OS App
 * Provides Wear OS companion functionality for trip management
 */

class WearOSApp {
    constructor() {
        this.dataClient = null;
        this.messageClient = null;
        this.currentTrip = null;
        this.isReachable = false;
        this.pendingMessages = [];

        this.init();
    }

    /**
     * Initialize the Wear OS app
     */
    async init() {
        try {
            // Check if running on Wear OS
            if (!this.isWearOS()) {
                console.log('Wear OS app not supported on this platform');
                return;
            }

            this.setupWearableAPI();
            this.setupWearUI();
            this.setupComplications();
            this.setupNotifications();

            console.log('Wear OS app initialized');
        } catch (error) {
            console.error('Failed to initialize Wear OS app:', error);
        }
    }

    /**
     * Check if running on Wear OS
     */
    isWearOS() {
        return navigator.userAgent.includes('Android') &&
               (window.devicePixelRatio > 2 || window.innerWidth < 400) &&
               /Wear|Android Wear/i.test(navigator.userAgent);
    }

    /**
     * Setup Wearable Data Layer API
     */
    setupWearableAPI() {
        if (!window.WearableAPI) {
            console.warn('Wearable API not available');
            return;
        }

        // Initialize DataClient for data sync
        this.dataClient = new window.WearableAPI.DataClient();
        this.dataClient.onDataChanged = (data) => {
            this.handleDataFromPhone(data);
        };

        // Initialize MessageClient for messaging
        this.messageClient = new window.WearableAPI.MessageClient();
        this.messageClient.onMessageReceived = (message) => {
            this.handleMessageFromPhone(message);
        };

        this.messageClient.onCapabilityChanged = (capability) => {
            this.isReachable = capability.nodes.length > 0;
            if (this.isReachable && this.pendingMessages.length > 0) {
                this.sendPendingMessages();
            }
        };

        console.log('Wearable API initialized');
    }

    /**
     * Setup Wear OS-specific UI
     */
    setupWearUI() {
        // Create Wear OS-specific UI elements
        this.createWearInterface();

        // Setup gesture handlers for Wear OS
        this.setupWearGestures();

        // Setup rotary input
        this.setupRotaryInput();
    }

    /**
     * Create Wear OS interface
     */
    createWearInterface() {
        const wearContainer = document.createElement('div');
        wearContainer.id = 'wear-container';
        wearContainer.className = 'wear-container';

        wearContainer.innerHTML = `
            <div class="wear-face">
                <div class="wear-header">
                    <div class="wear-time" id="wear-time">12:00</div>
                    <div class="wear-date" id="wear-date">Mon, Jan 1</div>
                </div>

                <div class="wear-content">
                    <div class="trip-status" id="wear-trip-status">
                        <div class="status-icon">🚌</div>
                        <div class="status-text">No Active Trip</div>
                    </div>

                    <div class="quick-actions">
                        <button class="wear-btn" id="start-trip-btn" data-action="start-trip">
                            <span class="btn-icon">▶️</span>
                            <span class="btn-label">Start</span>
                        </button>
                        <button class="wear-btn" id="end-trip-btn" data-action="end-trip" disabled>
                            <span class="btn-icon">⏹️</span>
                            <span class="btn-label">End</span>
                        </button>
                        <button class="wear-btn" id="show-qr-btn" data-action="show-qr">
                            <span class="btn-icon">📱</span>
                            <span class="btn-label">QR</span>
                        </button>
                    </div>

                    <div class="trip-info" id="wear-trip-info" style="display: none;">
                        <div class="trip-route" id="wear-trip-route">Route: Loading...</div>
                        <div class="trip-time" id="wear-trip-time">Started: --:--</div>
                        <div class="trip-fare" id="wear-trip-fare">$0.00</div>
                    </div>
                </div>

                <div class="wear-footer">
                    <div class="battery-indicator" id="wear-battery">
                        <span class="battery-icon">🔋</span>
                        <span class="battery-level">85%</span>
                    </div>
                </div>
            </div>

            <div class="qr-display" id="wear-qr-display" style="display: none;">
                <div class="qr-container">
                    <canvas id="wear-qr-canvas"></canvas>
                    <div class="qr-instructions">Show this QR code to board</div>
                </div>
                <button class="wear-btn back-btn" data-action="back">
                    <span class="btn-icon">←</span>
                    <span class="btn-label">Back</span>
                </button>
            </div>
        `;

        document.body.appendChild(wearContainer);

        // Update time every minute
        this.updateWearTime();
        setInterval(() => this.updateWearTime(), 60000);
    }

    /**
     * Update Wear OS time display
     */
    updateWearTime() {
        const now = new Date();
        const timeElement = document.getElementById('wear-time');
        const dateElement = document.getElementById('wear-date');

        if (timeElement) {
            timeElement.textContent = now.toLocaleTimeString([], {
                hour: '2-digit',
                minute: '2-digit',
                hour12: false
            });
        }

        if (dateElement) {
            dateElement.textContent = now.toLocaleDateString([], {
                weekday: 'short',
                month: 'short',
                day: 'numeric'
            });
        }
    }

    /**
     * Setup Wear OS gestures
     */
    setupWearGestures() {
        let startY = 0;
        let startX = 0;

        document.addEventListener('touchstart', (e) => {
            startY = e.touches[0].clientY;
            startX = e.touches[0].clientX;
        });

        document.addEventListener('touchend', (e) => {
            if (!startY || !startX) return;

            const endY = e.changedTouches[0].clientY;
            const endX = e.changedTouches[0].clientX;
            const diffY = startY - endY;
            const diffX = startX - endX;

            // Detect swipe gestures
            if (Math.abs(diffY) > Math.abs(diffX)) {
                if (diffY > 50) {
                    this.handleSwipe('up');
                } else if (diffY < -50) {
                    this.handleSwipe('down');
                }
            } else {
                if (diffX > 50) {
                    this.handleSwipe('left');
                } else if (diffX < -50) {
                    this.handleSwipe('right');
                }
            }
        });

        // Setup button handlers
        document.addEventListener('click', (e) => {
            const button = e.target.closest('.wear-btn');
            if (button) {
                const action = button.dataset.action;
                this.handleWearAction(action);
            }
        });
    }

    /**
     * Handle swipe gestures
     */
    handleSwipe(direction) {
        switch (direction) {
            case 'up':
                // Show trip details
                this.showTripDetails();
                break;
            case 'down':
                // Hide trip details
                this.hideTripDetails();
                break;
            case 'left':
                // Next complication
                this.nextComplication();
                break;
            case 'right':
                // Previous complication
                this.previousComplication();
                break;
        }
    }

    /**
     * Handle Wear OS button actions
     */
    async handleWearAction(action) {
        switch (action) {
            case 'start-trip':
                await this.startTripOnWear();
                break;
            case 'end-trip':
                await this.endTripOnWear();
                break;
            case 'show-qr':
                this.showQRCode();
                break;
            case 'back':
                this.hideQRCode();
                break;
        }

        // Provide haptic feedback
        this.provideHapticFeedback();
    }

    /**
     * Setup rotary input (bezel rotation)
     */
    setupRotaryInput() {
        // Listen for rotary input events
        document.addEventListener('rotarydetent', (e) => {
            e.preventDefault();
            const direction = e.detail.direction; // 1 for clockwise, -1 for counter-clockwise
            this.handleRotaryInput(direction);
        });

        // Add rotary indicator
        const rotaryIndicator = document.createElement('div');
        rotaryIndicator.className = 'rotary-indicator';
        rotaryIndicator.innerHTML = '⟲';
        document.body.appendChild(rotaryIndicator);
    }

    /**
     * Handle rotary input
     */
    handleRotaryInput(direction) {
        // Use rotary input to scroll through options or adjust values
        const activeElement = document.activeElement;
        if (activeElement && activeElement.classList.contains('wear-btn')) {
            const buttons = Array.from(document.querySelectorAll('.wear-btn'));
            const currentIndex = buttons.indexOf(activeElement);
            let nextIndex = currentIndex + direction;

            if (nextIndex < 0) nextIndex = buttons.length - 1;
            if (nextIndex >= buttons.length) nextIndex = 0;

            buttons[nextIndex].focus();
        }
    }

    /**
     * Setup complications
     */
    setupComplications() {
        // Create complications for watch face
        this.complications = [
            { type: 'trip-status', label: 'Trip', icon: '🚌' },
            { type: 'balance', label: 'Balance', icon: '💰' },
            { type: 'time', label: 'Time', icon: '🕐' },
            { type: 'weather', label: 'Weather', icon: '🌤️' }
        ];

        this.currentComplication = 0;
    }

    /**
     * Navigate to next complication
     */
    nextComplication() {
        this.currentComplication = (this.currentComplication + 1) % this.complications.length;
        this.updateComplicationDisplay();
    }

    /**
     * Navigate to previous complication
     */
    previousComplication() {
        this.currentComplication = this.currentComplication === 0 ?
            this.complications.length - 1 : this.currentComplication - 1;
        this.updateComplicationDisplay();
    }

    /**
     * Update complication display
     */
    updateComplicationDisplay() {
        const complication = this.complications[this.currentComplication];
        const statusElement = document.getElementById('wear-trip-status');

        if (statusElement) {
            statusElement.innerHTML = `
                <div class="status-icon">${complication.icon}</div>
                <div class="status-text">${complication.label}</div>
            `;
        }
    }

    /**
     * Setup Wear OS notifications
     */
    setupNotifications() {
        if ('Notification' in window) {
            // Request notification permission for Wear OS
            Notification.requestPermission().then(permission => {
                if (permission === 'granted') {
                    console.log('Wear OS notifications enabled');
                }
            });
        }
    }

    /**
     * Handle data changes from phone
     */
    handleDataFromPhone(data) {
        switch (data.type) {
            case 'trip-update':
                this.updateTripStatus(data.payload);
                break;
            case 'balance-update':
                this.updateBalance(data.payload);
                break;
            case 'user-sync':
                this.syncUserData(data.payload);
                break;
        }
    }

    /**
     * Handle messages from phone
     */
    handleMessageFromPhone(message) {
        switch (message.type) {
            case 'qr-code':
                this.displayQRCode(message.data);
                break;
            case 'notification':
                this.showWearNotification(message.data);
                break;
            case 'sync-request':
                this.sendSyncData();
                break;
        }
    }

    /**
     * Send message to phone
     */
    sendMessageToPhone(message) {
        if (this.messageClient && this.isReachable) {
            this.messageClient.sendMessage(message);
        } else {
            // Queue message for later
            this.pendingMessages.push(message);
        }
    }

    /**
     * Send pending messages
     */
    sendPendingMessages() {
        while (this.pendingMessages.length > 0 && this.isReachable) {
            const message = this.pendingMessages.shift();
            this.messageClient.sendMessage(message);
        }
    }

    /**
     * Update trip status on Wear OS
     */
    updateTripStatus(tripData) {
        this.currentTrip = tripData;

        const tripStatus = document.getElementById('wear-trip-status');
        const tripInfo = document.getElementById('wear-trip-info');
        const startBtn = document.getElementById('start-trip-btn');
        const endBtn = document.getElementById('end-trip-btn');

        if (tripData && tripData.status === 'active') {
            // Show active trip
            if (tripStatus) {
                tripStatus.innerHTML = `
                    <div class="status-icon">🚌</div>
                    <div class="status-text">Trip Active</div>
                `;
            }

            if (tripInfo) {
                document.getElementById('wear-trip-route').textContent =
                    `Route: ${tripData.route?.name || 'Unknown'}`;
                document.getElementById('wear-trip-time').textContent =
                    `Started: ${new Date(tripData.start_time).toLocaleTimeString()}`;
                document.getElementById('wear-trip-fare').textContent =
                    `$${tripData.fare_amount?.toFixed(2) || '0.00'}`;
                tripInfo.style.display = 'block';
            }

            if (startBtn) startBtn.disabled = true;
            if (endBtn) endBtn.disabled = false;

        } else {
            // Show no active trip
            if (tripStatus) {
                tripStatus.innerHTML = `
                    <div class="status-icon">🚌</div>
                    <div class="status-text">No Active Trip</div>
                `;
            }

            if (tripInfo) tripInfo.style.display = 'none';
            if (startBtn) startBtn.disabled = false;
            if (endBtn) endBtn.disabled = true;
        }
    }

    /**
     * Update balance on Wear OS
     */
    updateBalance(balanceData) {
        // Store balance for complications
        this.balance = balanceData.amount;

        // Update data layer
        if (this.dataClient) {
            this.dataClient.putDataItem('/balance', balanceData);
        }
    }

    /**
     * Sync user data
     */
    syncUserData(userData) {
        this.userData = userData;

        // Update data layer
        if (this.dataClient) {
            this.dataClient.putDataItem('/user', userData);
        }
    }

    /**
     * Start trip from Wear OS
     */
    async startTripOnWear() {
        try {
            // Send message to phone app to start trip
            this.sendMessageToPhone({
                type: 'start-trip',
                timestamp: new Date().toISOString()
            });

            // Show loading state
            const statusElement = document.getElementById('wear-trip-status');
            if (statusElement) {
                statusElement.innerHTML = `
                    <div class="status-icon">⏳</div>
                    <div class="status-text">Starting...</div>
                `;
            }

        } catch (error) {
            console.error('Failed to start trip from Wear OS:', error);
            this.showWearNotification({
                title: 'Error',
                body: 'Failed to start trip'
            });
        }
    }

    /**
     * End trip from Wear OS
     */
    async endTripOnWear() {
        try {
            // Send message to phone app to end trip
            this.sendMessageToPhone({
                type: 'end-trip',
                timestamp: new Date().toISOString()
            });

            // Show loading state
            const statusElement = document.getElementById('wear-trip-status');
            if (statusElement) {
                statusElement.innerHTML = `
                    <div class="status-icon">⏳</div>
                    <div class="status-text">Ending...</div>
                `;
            }

        } catch (error) {
            console.error('Failed to end trip from Wear OS:', error);
            this.showWearNotification({
                title: 'Error',
                body: 'Failed to end trip'
            });
        }
    }

    /**
     * Show QR code on Wear OS
     */
    showQRCode() {
        const wearFace = document.querySelector('.wear-face');
        const qrDisplay = document.getElementById('wear-qr-display');

        if (wearFace && qrDisplay) {
            wearFace.style.display = 'none';
            qrDisplay.style.display = 'block';

            // Request QR code from phone app
            this.sendMessageToPhone({
                type: 'request-qr',
                timestamp: new Date().toISOString()
            });
        }
    }

    /**
     * Hide QR code display
     */
    hideQRCode() {
        const wearFace = document.querySelector('.wear-face');
        const qrDisplay = document.getElementById('wear-qr-display');

        if (wearFace && qrDisplay) {
            qrDisplay.style.display = 'none';
            wearFace.style.display = 'block';
        }
    }

    /**
     * Display QR code received from phone
     */
    displayQRCode(qrData) {
        const canvas = document.getElementById('wear-qr-canvas');
        if (!canvas || !qrData) return;

        // Generate QR code on canvas
        this.generateQRCode(canvas, qrData.code);
    }

    /**
     * Generate QR code on canvas
     */
    generateQRCode(canvas, text) {
        // Simple QR code generation (in real implementation, use a library)
        const ctx = canvas.getContext('2d');
        const size = Math.min(canvas.width, canvas.height);

        // Clear canvas
        ctx.clearRect(0, 0, canvas.width, canvas.height);

        // Draw placeholder QR code pattern
        ctx.fillStyle = '#000';
        const blockSize = size / 10;

        for (let i = 0; i < 10; i++) {
            for (let j = 0; j < 10; j++) {
                if (Math.random() > 0.5) {
                    ctx.fillRect(i * blockSize, j * blockSize, blockSize, blockSize);
                }
            }
        }

        // Add text label
        ctx.fillStyle = '#000';
        ctx.font = '12px Arial';
        ctx.textAlign = 'center';
        ctx.fillText('QR Code', size / 2, size + 20);
    }

    /**
     * Show trip details
     */
    showTripDetails() {
        const tripInfo = document.getElementById('wear-trip-info');
        if (tripInfo && this.currentTrip) {
            tripInfo.style.display = 'block';
        }
    }

    /**
     * Hide trip details
     */
    hideTripDetails() {
        const tripInfo = document.getElementById('wear-trip-info');
        if (tripInfo) {
            tripInfo.style.display = 'none';
        }
    }

    /**
     * Show notification on Wear OS
     */
    showWearNotification(notificationData) {
        // Create notification element
        const notification = document.createElement('div');
        notification.className = 'wear-notification';
        notification.innerHTML = `
            <div class="notification-header">
                <div class="notification-title">${notificationData.title}</div>
                <div class="notification-time">${new Date().toLocaleTimeString()}</div>
            </div>
            <div class="notification-body">${notificationData.body}</div>
        `;

        document.body.appendChild(notification);

        // Auto-remove after 5 seconds
        setTimeout(() => {
            if (notification.parentElement) {
                notification.remove();
            }
        }, 5000);

        // Provide haptic feedback
        this.provideHapticFeedback();
    }

    /**
     * Provide haptic feedback
     */
    provideHapticFeedback() {
        // Use vibration API for haptic feedback
        if ('vibrate' in navigator) {
            navigator.vibrate(50);
        }
    }

    /**
     * Update battery level display
     */
    updateBatteryLevel(level) {
        const batteryElement = document.getElementById('wear-battery');
        if (batteryElement) {
            const levelElement = batteryElement.querySelector('.battery-level');
            if (levelElement) {
                levelElement.textContent = `${Math.round(level)}%`;
            }
        }
    }

    /**
     * Handle app lifecycle events
     */
    handleAppLifecycle(state) {
        switch (state) {
            case 'background':
                // Reduce update frequency when in background
                this.backgroundMode = true;
                break;
            case 'foreground':
                // Resume normal updates
                this.backgroundMode = false;
                this.refreshWearData();
                break;
        }
    }

    /**
     * Refresh Wear OS data
     */
    async refreshWearData() {
        // Request latest data from phone app
        this.sendMessageToPhone({
            type: 'request-update',
            timestamp: new Date().toISOString()
        });
    }

    /**
     * Send sync data to phone
     */
    sendSyncData() {
        const syncData = {
            user: this.userData,
            currentTrip: this.currentTrip,
            timestamp: new Date().toISOString()
        };

        this.sendMessageToPhone({
            type: 'sync-data',
            data: syncData
        });
    }

    /**
     * Handle Wear OS app termination
     */
    handleTermination() {
        // Save any pending state
        if (this.currentTrip) {
            localStorage.setItem('wear_current_trip', JSON.stringify(this.currentTrip));
        }

        // Send final message to phone app
        this.sendMessageToPhone({
            type: 'wear-terminated',
            timestamp: new Date().toISOString()
        });
    }
}

/**
 * Wearable API Simulation
 * In a real implementation, this would use the actual Wearable Data Layer API
 */
class WearableAPI {
    constructor() {
        this.dataItems = new Map();
        this.messageHandlers = [];
        this.capabilityHandlers = [];
        this.isReachable = true;
    }

    static get DataClient() {
        return WearableAPI;
    }

    static get MessageClient() {
        return WearableAPI;
    }

    onDataChanged(handler) {
        this.dataHandlers = this.dataHandlers || [];
        this.dataHandlers.push(handler);
    }

    onMessageReceived(handler) {
        this.messageHandlers.push(handler);
    }

    onCapabilityChanged(handler) {
        this.capabilityHandlers.push(handler);
    }

    putDataItem(path, data) {
        this.dataItems.set(path, data);
        console.log('Data item stored:', path, data);

        // Simulate data sync
        setTimeout(() => {
            if (this.dataHandlers) {
                this.dataHandlers.forEach(handler => {
                    handler({ type: path.substring(1), payload: data });
                });
            }
        }, 100);
    }

    sendMessage(message) {
        // In real implementation, this would send to phone app
        console.log('Sending message to phone:', message);

        // Simulate response for demo
        setTimeout(() => {
            if (message.type === 'request-qr') {
                this.receiveMessage({
                    type: 'qr-code',
                    data: { code: 'DEMO_QR_CODE_' + Date.now() }
                });
            }
        }, 1000);
    }

    receiveMessage(message) {
        this.messageHandlers.forEach(handler => {
            handler(message);
        });
    }

    // Simulate capability changes
    simulateCapabilityChange() {
        const capability = {
            nodes: this.isReachable ? [{ id: 'phone' }] : []
        };

        this.capabilityHandlers.forEach(handler => {
            handler(capability);
        });
    }
}

// Global Wearable API for demo
window.WearableAPI = WearableAPI;

// Initialize Wear OS app when DOM is loaded
document.addEventListener('DOMContentLoaded', () => {
    // Only initialize if this is a Wear OS environment
    if (navigator.userAgent.includes('Android') &&
        (window.devicePixelRatio > 2 || window.innerWidth < 400)) {
        window.wearOSApp = new WearOSApp();
    }
});

// Export for use in other modules
window.WearOSApp = WearOSApp;
