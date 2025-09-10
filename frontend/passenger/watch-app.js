/**
 * TPT Transport Apple Watch App
 * Provides watchOS companion functionality for trip management
 */

class WatchApp {
    constructor() {
        this.session = null;
        this.currentTrip = null;
        this.isReachable = false;
        this.pendingMessages = [];

        this.init();
    }

    /**
     * Initialize the watch app
     */
    async init() {
        try {
            // Check if running on watchOS
            if (!this.isWatchOS()) {
                console.log('Watch app not supported on this platform');
                return;
            }

            this.setupWatchConnectivity();
            this.setupWatchUI();
            this.setupComplications();
            this.setupNotifications();

            console.log('Watch app initialized');
        } catch (error) {
            console.error('Failed to initialize watch app:', error);
        }
    }

    /**
     * Check if running on watchOS
     */
    isWatchOS() {
        return navigator.userAgent.includes('Watch') ||
               window.navigator.standalone === true ||
               /Apple Watch/i.test(navigator.userAgent);
    }

    /**
     * Setup WatchConnectivity session
     */
    setupWatchConnectivity() {
        if (!window.WatchConnectivity) {
            console.warn('WatchConnectivity not available');
            return;
        }

        this.session = new WatchConnectivity.Session();

        this.session.onReceiveMessage = (message) => {
            this.handleMessageFromiOS(message);
        };

        this.session.onReachabilityChanged = (reachable) => {
            this.isReachable = reachable;
            if (reachable && this.pendingMessages.length > 0) {
                this.sendPendingMessages();
            }
        };

        this.session.activate();
    }

    /**
     * Setup watch-specific UI
     */
    setupWatchUI() {
        // Create watch-specific UI elements
        this.createWatchInterface();

        // Setup gesture handlers for watch
        this.setupWatchGestures();

        // Setup crown interaction
        this.setupDigitalCrown();
    }

    /**
     * Create watch interface
     */
    createWatchInterface() {
        const watchContainer = document.createElement('div');
        watchContainer.id = 'watch-container';
        watchContainer.className = 'watch-container';

        watchContainer.innerHTML = `
            <div class="watch-face">
                <div class="watch-header">
                    <div class="watch-time" id="watch-time">12:00</div>
                    <div class="watch-date" id="watch-date">Mon, Jan 1</div>
                </div>

                <div class="watch-content">
                    <div class="trip-status" id="watch-trip-status">
                        <div class="status-icon">🚌</div>
                        <div class="status-text">No Active Trip</div>
                    </div>

                    <div class="quick-actions">
                        <button class="watch-btn" id="start-trip-btn" data-action="start-trip">
                            <span class="btn-icon">▶️</span>
                            <span class="btn-label">Start</span>
                        </button>
                        <button class="watch-btn" id="end-trip-btn" data-action="end-trip" disabled>
                            <span class="btn-icon">⏹️</span>
                            <span class="btn-label">End</span>
                        </button>
                        <button class="watch-btn" id="show-qr-btn" data-action="show-qr">
                            <span class="btn-icon">📱</span>
                            <span class="btn-label">QR</span>
                        </button>
                    </div>

                    <div class="trip-info" id="watch-trip-info" style="display: none;">
                        <div class="trip-route" id="watch-trip-route">Route: Loading...</div>
                        <div class="trip-time" id="watch-trip-time">Started: --:--</div>
                        <div class="trip-fare" id="watch-trip-fare">$0.00</div>
                    </div>
                </div>

                <div class="watch-footer">
                    <div class="battery-indicator" id="watch-battery">
                        <span class="battery-icon">🔋</span>
                        <span class="battery-level">85%</span>
                    </div>
                </div>
            </div>

            <div class="qr-display" id="watch-qr-display" style="display: none;">
                <div class="qr-container">
                    <canvas id="watch-qr-canvas"></canvas>
                    <div class="qr-instructions">Show this QR code to board</div>
                </div>
                <button class="watch-btn back-btn" data-action="back">
                    <span class="btn-icon">←</span>
                    <span class="btn-label">Back</span>
                </button>
            </div>
        `;

        document.body.appendChild(watchContainer);

        // Update time every minute
        this.updateWatchTime();
        setInterval(() => this.updateWatchTime(), 60000);
    }

    /**
     * Update watch time display
     */
    updateWatchTime() {
        const now = new Date();
        const timeElement = document.getElementById('watch-time');
        const dateElement = document.getElementById('watch-date');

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
     * Setup watch gestures
     */
    setupWatchGestures() {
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
            const button = e.target.closest('.watch-btn');
            if (button) {
                const action = button.dataset.action;
                this.handleWatchAction(action);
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
     * Handle watch button actions
     */
    async handleWatchAction(action) {
        switch (action) {
            case 'start-trip':
                await this.startTripOnWatch();
                break;
            case 'end-trip':
                await this.endTripOnWatch();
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
     * Setup digital crown interaction
     */
    setupDigitalCrown() {
        // Simulate digital crown with mouse wheel
        document.addEventListener('wheel', (e) => {
            e.preventDefault();
            const delta = e.deltaY > 0 ? 1 : -1;
            this.handleCrownRotation(delta);
        });

        // Add crown indicator
        const crownIndicator = document.createElement('div');
        crownIndicator.className = 'crown-indicator';
        crownIndicator.innerHTML = '⚙️';
        document.body.appendChild(crownIndicator);
    }

    /**
     * Handle digital crown rotation
     */
    handleCrownRotation(delta) {
        // Use crown to scroll through options or adjust values
        const activeElement = document.activeElement;
        if (activeElement && activeElement.classList.contains('watch-btn')) {
            const buttons = Array.from(document.querySelectorAll('.watch-btn'));
            const currentIndex = buttons.indexOf(activeElement);
            let nextIndex = currentIndex + delta;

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
        const statusElement = document.getElementById('watch-trip-status');

        if (statusElement) {
            statusElement.innerHTML = `
                <div class="status-icon">${complication.icon}</div>
                <div class="status-text">${complication.label}</div>
            `;
        }
    }

    /**
     * Setup watch notifications
     */
    setupNotifications() {
        if ('Notification' in window) {
            // Request permission for watch notifications
            Notification.requestPermission().then(permission => {
                if (permission === 'granted') {
                    console.log('Watch notifications enabled');
                }
            });
        }
    }

    /**
     * Handle messages from iOS app
     */
    handleMessageFromiOS(message) {
        switch (message.type) {
            case 'trip-update':
                this.updateTripStatus(message.data);
                break;
            case 'balance-update':
                this.updateBalance(message.data);
                break;
            case 'qr-code':
                this.displayQRCode(message.data);
                break;
            case 'notification':
                this.showWatchNotification(message.data);
                break;
        }
    }

    /**
     * Send message to iOS app
     */
    sendMessageToiOS(message) {
        if (this.session && this.isReachable) {
            this.session.sendMessage(message);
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
            this.session.sendMessage(message);
        }
    }

    /**
     * Update trip status on watch
     */
    updateTripStatus(tripData) {
        this.currentTrip = tripData;

        const tripStatus = document.getElementById('watch-trip-status');
        const tripInfo = document.getElementById('watch-trip-info');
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
                document.getElementById('watch-trip-route').textContent =
                    `Route: ${tripData.route?.name || 'Unknown'}`;
                document.getElementById('watch-trip-time').textContent =
                    `Started: ${new Date(tripData.start_time).toLocaleTimeString()}`;
                document.getElementById('watch-trip-fare').textContent =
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
     * Update balance on watch
     */
    updateBalance(balanceData) {
        // Store balance for complications
        this.balance = balanceData.amount;
    }

    /**
     * Start trip from watch
     */
    async startTripOnWatch() {
        try {
            // Send message to iOS app to start trip
            this.sendMessageToiOS({
                type: 'start-trip',
                timestamp: new Date().toISOString()
            });

            // Show loading state
            const statusElement = document.getElementById('watch-trip-status');
            if (statusElement) {
                statusElement.innerHTML = `
                    <div class="status-icon">⏳</div>
                    <div class="status-text">Starting...</div>
                `;
            }

        } catch (error) {
            console.error('Failed to start trip from watch:', error);
            this.showWatchNotification({
                title: 'Error',
                body: 'Failed to start trip'
            });
        }
    }

    /**
     * End trip from watch
     */
    async endTripOnWatch() {
        try {
            // Send message to iOS app to end trip
            this.sendMessageToiOS({
                type: 'end-trip',
                timestamp: new Date().toISOString()
            });

            // Show loading state
            const statusElement = document.getElementById('watch-trip-status');
            if (statusElement) {
                statusElement.innerHTML = `
                    <div class="status-icon">⏳</div>
                    <div class="status-text">Ending...</div>
                `;
            }

        } catch (error) {
            console.error('Failed to end trip from watch:', error);
            this.showWatchNotification({
                title: 'Error',
                body: 'Failed to end trip'
            });
        }
    }

    /**
     * Show QR code on watch
     */
    showQRCode() {
        const watchFace = document.querySelector('.watch-face');
        const qrDisplay = document.getElementById('watch-qr-display');

        if (watchFace && qrDisplay) {
            watchFace.style.display = 'none';
            qrDisplay.style.display = 'block';

            // Request QR code from iOS app
            this.sendMessageToiOS({
                type: 'request-qr',
                timestamp: new Date().toISOString()
            });
        }
    }

    /**
     * Hide QR code display
     */
    hideQRCode() {
        const watchFace = document.querySelector('.watch-face');
        const qrDisplay = document.getElementById('watch-qr-display');

        if (watchFace && qrDisplay) {
            qrDisplay.style.display = 'none';
            watchFace.style.display = 'block';
        }
    }

    /**
     * Display QR code received from iOS
     */
    displayQRCode(qrData) {
        const canvas = document.getElementById('watch-qr-canvas');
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
        const tripInfo = document.getElementById('watch-trip-info');
        if (tripInfo && this.currentTrip) {
            tripInfo.style.display = 'block';
        }
    }

    /**
     * Hide trip details
     */
    hideTripDetails() {
        const tripInfo = document.getElementById('watch-trip-info');
        if (tripInfo) {
            tripInfo.style.display = 'none';
        }
    }

    /**
     * Show notification on watch
     */
    showWatchNotification(notificationData) {
        // Create notification element
        const notification = document.createElement('div');
        notification.className = 'watch-notification';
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
        const batteryElement = document.getElementById('watch-battery');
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
                this.refreshWatchData();
                break;
        }
    }

    /**
     * Refresh watch data
     */
    async refreshWatchData() {
        // Request latest data from iOS app
        this.sendMessageToiOS({
            type: 'request-update',
            timestamp: new Date().toISOString()
        });
    }

    /**
     * Handle watch app termination
     */
    handleTermination() {
        // Save any pending state
        if (this.currentTrip) {
            localStorage.setItem('watch_current_trip', JSON.stringify(this.currentTrip));
        }

        // Send final message to iOS app
        this.sendMessageToiOS({
            type: 'watch-terminated',
            timestamp: new Date().toISOString()
        });
    }
}

/**
 * WatchConnectivity API Simulation
 * In a real implementation, this would use the actual WatchConnectivity framework
 */
class WatchConnectivity {
    constructor() {
        this.session = null;
        this.isReachable = true;
        this.messageHandlers = [];
    }

    static get Session() {
        return WatchConnectivity;
    }

    onReceiveMessage(handler) {
        this.messageHandlers.push(handler);
    }

    onReachabilityChanged(handler) {
        // Simulate reachability changes
        setInterval(() => {
            handler(Math.random() > 0.1); // 90% reachable
        }, 30000);
    }

    sendMessage(message) {
        // In real implementation, this would send to iOS app
        console.log('Sending message to iOS:', message);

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

    activate() {
        console.log('WatchConnectivity session activated');
        this.isReachable = true;
    }
}

// Global WatchConnectivity for demo
window.WatchConnectivity = WatchConnectivity;

// Initialize watch app when DOM is loaded
document.addEventListener('DOMContentLoaded', () => {
    // Only initialize if this is a watch environment
    if (navigator.userAgent.includes('Watch') ||
        window.location.search.includes('watch=true')) {
        window.watchApp = new WatchApp();
    }
});

// Export for use in other modules
window.WatchApp = WatchApp;
