/**
 * TPT Transport Driver App
 * Main application logic and user interface management
 */

class TPTDriverApp {
    constructor() {
        this.currentUser = null;
        this.currentTrip = null;
        this.activeTrips = [];
        this.webSocket = null;
        this.isOnline = navigator.onLine;
        this.isDriverOnline = false;
        this.locationWatchId = null;
        this.deferredPrompt = null;
        this.qrScanner = null;

        // Initialize app
        this.init();
    }

    /**
     * Initialize the application
     */
    async init() {
        try {
            // Show loading screen
            this.showLoading();

            // Check if user is authenticated
            if (apiClient.isAuthenticated()) {
                await this.loadUserData();
                this.showApp();
            } else {
                this.showLogin();
            }

            // Setup event listeners
            this.setupEventListeners();

            // Setup service worker
            this.setupServiceWorker();

            // Setup network monitoring
            this.setupNetworkMonitoring();

            // Setup PWA install prompt
            this.setupInstallPrompt();

            // Hide loading screen
            this.hideLoading();

        } catch (error) {
            console.error('App initialization failed:', error);
            this.showError('Failed to initialize app. Please refresh the page.');
        }
    }

    /**
     * Setup event listeners
     */
    setupEventListeners() {
        // Navigation
        document.getElementById('menu-btn').addEventListener('click', () => this.toggleSidebar());
        document.querySelectorAll('.nav-item').forEach(item => {
            item.addEventListener('click', (e) => this.navigateToPage(e.currentTarget.dataset.page));
        });

        // Quick actions
        document.getElementById('scan-qr-btn').addEventListener('click', () => this.showQRScanner());
        document.getElementById('start-route-btn').addEventListener('click', () => this.startRoute());
        document.getElementById('toggle-status-btn').addEventListener('click', () => this.toggleDriverStatus());
        document.getElementById('emergency-btn').addEventListener('click', () => this.showEmergencyModal());

        // Trip actions
        document.getElementById('start-trip-btn').addEventListener('click', () => this.startTrip());
        document.getElementById('end-trip-btn').addEventListener('click', () => this.endTrip());
        document.getElementById('cancel-trip-btn').addEventListener('click', () => this.cancelTrip());

        // Profile actions
        document.getElementById('update-profile-btn').addEventListener('click', () => this.updateProfile());

        // Settings actions
        document.getElementById('refresh-routes-btn').addEventListener('click', () => this.loadRoutes());

        // Logout
        document.getElementById('logout-btn').addEventListener('click', () => this.logout());

        // Modal close buttons
        document.querySelectorAll('.modal-close').forEach(btn => {
            btn.addEventListener('click', () => this.closeAllModals());
        });

        // Click outside modal to close
        document.querySelectorAll('.modal').forEach(modal => {
            modal.addEventListener('click', (e) => {
                if (e.target === modal) {
                    this.closeAllModals();
                }
            });
        });

        // Keyboard shortcuts
        document.addEventListener('keydown', (e) => this.handleKeyboard(e));
    }

    /**
     * Setup service worker
     */
    setupServiceWorker() {
        if ('serviceWorker' in navigator) {
            navigator.serviceWorker.register('/driver/sw.js')
                .then(registration => {
                    console.log('Service Worker registered:', registration);

                    // Handle updates
                    registration.addEventListener('updatefound', () => {
                        const newWorker = registration.installing;
                        newWorker.addEventListener('statechange', () => {
                            if (newWorker.state === 'installed' && navigator.serviceWorker.controller) {
                                this.showUpdatePrompt();
                            }
                        });
                    });
                })
                .catch(error => {
                    console.error('Service Worker registration failed:', error);
                });
        }
    }

    /**
     * Setup network monitoring
     */
    setupNetworkMonitoring() {
        window.addEventListener('online', () => {
            this.isOnline = true;
            this.hideOfflineIndicator();
            this.syncOfflineData();
        });

        window.addEventListener('offline', () => {
            this.isOnline = false;
            this.showOfflineIndicator();
        });
    }

    /**
     * Setup PWA install prompt
     */
    setupInstallPrompt() {
        window.addEventListener('beforeinstallprompt', (e) => {
            e.preventDefault();
            this.deferredPrompt = e;
            this.showInstallPrompt();
        });
    }

    /**
     * Load user data
     */
    async loadUserData() {
        try {
            // Try to get from localStorage first
            this.currentUser = apiClient.getStoredUser();

            if (!this.currentUser) {
                // Fetch from API
                this.currentUser = await apiClient.getCurrentUser();
                apiClient.setStoredUser(this.currentUser);
            }

            this.updateUserInterface();
            this.connectWebSocket();
            await this.loadInitialData();

        } catch (error) {
            console.error('Failed to load user data:', error);
            apiClient.logout();
        }
    }

    /**
     * Load initial app data
     */
    async loadInitialData() {
        try {
            // Load driver status
            await this.loadDriverStatus();

            // Load earnings summary
            await this.loadEarningsSummary();

            // Load active trips
            await this.loadActiveTrips();

            // Load routes
            await this.loadRoutes();

            // Start location tracking if online
            if (this.isDriverOnline) {
                this.startLocationTracking();
            }

        } catch (error) {
            console.error('Failed to load initial data:', error);
        }
    }

    /**
     * Update user interface with current user data
     */
    updateUserInterface() {
        if (!this.currentUser) return;

        // Update sidebar
        const userInitials = this.getUserInitials(this.currentUser);
        document.getElementById('user-avatar').textContent = userInitials;
        document.getElementById('user-name').textContent =
            `${this.currentUser.first_name} ${this.currentUser.last_name}`;

        // Update profile form
        document.getElementById('user-initials').textContent = userInitials;
        document.getElementById('profile-first-name').value = this.currentUser.first_name || '';
        document.getElementById('profile-last-name').value = this.currentUser.last_name || '';
        document.getElementById('profile-email').value = this.currentUser.email || '';
        document.getElementById('profile-phone').value = this.currentUser.phone || '';
        document.getElementById('profile-license').value = this.currentUser.driver_license || '';
        document.getElementById('profile-vehicle').value = this.currentUser.vehicle_details || '';
    }

    /**
     * Get user initials
     */
    getUserInitials(user) {
        if (!user) return 'D';
        const first = user.first_name?.charAt(0) || '';
        const last = user.last_name?.charAt(0) || '';
        return (first + last).toUpperCase() || 'D';
    }

    /**
     * Load driver status
     */
    async loadDriverStatus() {
        try {
            const status = await apiClient.getDriverStatus();
            this.isDriverOnline = status.online;
            this.updateDriverStatusUI();
        } catch (error) {
            console.error('Failed to load driver status:', error);
        }
    }

    /**
     * Update driver status UI
     */
    updateDriverStatusUI() {
        const statusDot = document.getElementById('driver-status').querySelector('.status-dot');
        const statusText = document.getElementById('driver-status').querySelector('.status-text');
        const toggleBtn = document.getElementById('toggle-status-btn');

        if (this.isDriverOnline) {
            statusDot.classList.remove('offline');
            statusDot.classList.add('online');
            statusText.textContent = 'Online';
            toggleBtn.textContent = 'Go Offline';
            toggleBtn.classList.remove('primary');
            toggleBtn.classList.add('secondary');
        } else {
            statusDot.classList.remove('online');
            statusDot.classList.add('offline');
            statusText.textContent = 'Offline';
            toggleBtn.textContent = 'Go Online';
            toggleBtn.classList.remove('secondary');
            toggleBtn.classList.add('primary');
        }

        // Update user status in sidebar
        document.getElementById('user-status').textContent = this.isDriverOnline ? 'Online' : 'Offline';
    }

    /**
     * Toggle driver status
     */
    async toggleDriverStatus() {
        try {
            const newStatus = !this.isDriverOnline;
            await apiClient.updateDriverStatus(newStatus);
            this.isDriverOnline = newStatus;
            this.updateDriverStatusUI();

            if (newStatus) {
                this.startLocationTracking();
                this.showNotification('You are now online and visible to passengers!', 'success');
            } else {
                this.stopLocationTracking();
                this.showNotification('You are now offline', 'info');
            }

        } catch (error) {
            console.error('Failed to toggle driver status:', error);
            this.showNotification('Failed to update status. Please try again.', 'error');
        }
    }

    /**
     * Load earnings summary
     */
    async loadEarningsSummary() {
        try {
            const earnings = await apiClient.getDriverEarnings();

            document.getElementById('today-earnings').textContent = `$${earnings.today.toFixed(2)}`;
            document.getElementById('earnings-today').textContent = `$${earnings.today.toFixed(2)}`;
            document.getElementById('earnings-week').textContent = `$${earnings.week.toFixed(2)}`;
            document.getElementById('earnings-month').textContent = `$${earnings.month.toFixed(2)}`;
            document.getElementById('earnings-total').textContent = `$${earnings.total.toFixed(2)}`;

        } catch (error) {
            console.error('Failed to load earnings:', error);
        }
    }

    /**
     * Load active trips
     */
    async loadActiveTrips() {
        try {
            const trips = await apiClient.getActiveTrips();
            this.activeTrips = trips;

            document.getElementById('active-passengers').textContent = trips.length;

            const tripsList = document.getElementById('active-trips-list');
            tripsList.innerHTML = '';

            if (trips.length === 0) {
                tripsList.innerHTML = `
                    <div class="empty-state">
                        <span class="empty-icon">🚐</span>
                        <p>No active trips</p>
                        <p>Scan passenger QR codes to start trips</p>
                    </div>
                `;
                return;
            }

            trips.forEach(trip => {
                const tripElement = this.createTripElement(trip);
                tripsList.appendChild(tripElement);
            });

        } catch (error) {
            console.error('Failed to load active trips:', error);
        }
    }

    /**
     * Load routes
     */
    async loadRoutes() {
        try {
            const routes = await apiClient.getDriverRoutes();

            const routesList = document.getElementById('routes-list');
            routesList.innerHTML = '';

            if (routes.length === 0) {
                routesList.innerHTML = `
                    <div class="empty-state">
                        <span class="empty-icon">🛣️</span>
                        <p>No routes assigned</p>
                        <p>Contact your administrator to assign routes</p>
                    </div>
                `;
                return;
            }

            routes.forEach(route => {
                const routeElement = this.createRouteElement(route);
                routesList.appendChild(routeElement);
            });

        } catch (error) {
            console.error('Failed to load routes:', error);
        }
    }

    /**
     * Create trip element
     */
    createTripElement(trip) {
        const div = document.createElement('div');
        div.className = 'trip-item';

        const passengerName = trip.passenger ? `${trip.passenger.first_name} ${trip.passenger.last_name}` : 'Unknown Passenger';

        div.innerHTML = `
            <div class="trip-info">
                <div class="trip-route">${passengerName}</div>
                <div class="trip-time">Started: ${new Date(trip.start_time).toLocaleTimeString()}</div>
                <div class="trip-fare">$${trip.fare_amount?.toFixed(2) || '0.00'}</div>
            </div>
            <div class="trip-actions">
                <button class="btn success" onclick="app.endTrip('${trip.id}')">End Trip</button>
            </div>
        `;

        return div;
    }

    /**
     * Create route element
     */
    createRouteElement(route) {
        const div = document.createElement('div');
        div.className = 'route-item';

        div.innerHTML = `
            <div class="route-info">
                <div class="route-name">${route.name}</div>
                <div class="route-details">${route.start_location} → ${route.end_location}</div>
                <div class="route-distance">${route.distance_km} km</div>
            </div>
            <button class="btn primary" onclick="app.startRoute('${route.id}')">Start Route</button>
        `;

        return div;
    }

    /**
     * Navigation
     */
    navigateToPage(pageId) {
        // Update active navigation
        document.querySelectorAll('.nav-item').forEach(item => {
            item.classList.remove('active');
        });
        document.querySelector(`[data-page="${pageId}"]`).classList.add('active');

        // Update active page
        document.querySelectorAll('.page').forEach(page => {
            page.classList.remove('active');
        });
        document.getElementById(`${pageId}-page`).classList.add('active');

        // Close sidebar on mobile
        if (window.innerWidth < 768) {
            this.closeSidebar();
        }

        // Load page-specific data
        this.loadPageData(pageId);
    }

    /**
     * Load page-specific data
     */
    async loadPageData(pageId) {
        switch (pageId) {
            case 'trips':
                await this.loadTripHistory();
                break;
            case 'earnings':
                await this.loadEarningsHistory();
                break;
            case 'passengers':
                await this.loadCurrentPassengers();
                break;
        }
    }

    /**
     * Load trip history
     */
    async loadTripHistory() {
        try {
            const filter = document.getElementById('trip-filter').value;
            const trips = await apiClient.getDriverTrips({ period: filter });

            const tripsList = document.getElementById('trip-history-list');
            tripsList.innerHTML = '';

            if (trips.length === 0) {
                tripsList.innerHTML = `
                    <div class="empty-state">
                        <span class="empty-icon">🚐</span>
                        <p>No trips found</p>
                        <p>Your trip history will appear here</p>
                    </div>
                `;
                return;
            }

            trips.forEach(trip => {
                const tripElement = this.createTripHistoryElement(trip);
                tripsList.appendChild(tripElement);
            });

        } catch (error) {
            console.error('Failed to load trip history:', error);
        }
    }

    /**
     * Create trip history element
     */
    createTripHistoryElement(trip) {
        const div = document.createElement('div');
        div.className = 'trip-item';

        const passengerName = trip.passenger ? `${trip.passenger.first_name} ${trip.passenger.last_name}` : 'Unknown Passenger';
        const statusClass = trip.status === 'completed' ? 'success' : 'error';

        div.innerHTML = `
            <div class="trip-info">
                <div class="trip-route">${passengerName}</div>
                <div class="trip-time">${new Date(trip.start_time).toLocaleDateString()}</div>
                <div class="trip-fare">$${trip.fare_amount?.toFixed(2) || '0.00'}</div>
            </div>
            <span class="trip-status ${statusClass}">${trip.status}</span>
        `;

        return div;
    }

    /**
     * Load earnings history
     */
    async loadEarningsHistory() {
        try {
            const earnings = await apiClient.getDriverEarningsHistory();

            const earningsList = document.getElementById('earnings-history-list');
            earningsList.innerHTML = '';

            if (earnings.length === 0) {
                earningsList.innerHTML = `
                    <div class="empty-state">
                        <span class="empty-icon">💰</span>
                        <p>No earnings yet</p>
                        <p>Your earnings history will appear here</p>
                    </div>
                `;
                return;
            }

            earnings.forEach(earning => {
                const earningElement = this.createEarningElement(earning);
                earningsList.appendChild(earningElement);
            });

        } catch (error) {
            console.error('Failed to load earnings history:', error);
        }
    }

    /**
     * Create earning element
     */
    createEarningElement(earning) {
        const div = document.createElement('div');
        div.className = 'earning-item';

        div.innerHTML = `
            <div class="earning-info">
                <div class="earning-description">${earning.description}</div>
                <div class="earning-date">${new Date(earning.date).toLocaleDateString()}</div>
                <div class="earning-amount">$${earning.amount.toFixed(2)}</div>
            </div>
        `;

        return div;
    }

    /**
     * Load current passengers
     */
    async loadCurrentPassengers() {
        try {
            const passengers = await apiClient.getCurrentPassengers();

            const passengersList = document.getElementById('passengers-list');
            passengersList.innerHTML = '';

            if (passengers.length === 0) {
                passengersList.innerHTML = `
                    <div class="empty-state">
                        <span class="empty-icon">👥</span>
                        <p>No active passengers</p>
                        <p>Passengers will appear here when they scan their QR codes</p>
                    </div>
                `;
                return;
            }

            passengers.forEach(passenger => {
                const passengerElement = this.createPassengerElement(passenger);
                passengersList.appendChild(passengerElement);
            });

        } catch (error) {
            console.error('Failed to load current passengers:', error);
        }
    }

    /**
     * Create passenger element
     */
    createPassengerElement(passenger) {
        const div = document.createElement('div');
        div.className = 'passenger-item';

        div.innerHTML = `
            <div class="passenger-info">
                <div class="passenger-name">${passenger.first_name} ${passenger.last_name}</div>
                <div class="passenger-details">Checked in: ${new Date(passenger.checkin_time).toLocaleTimeString()}</div>
                <div class="passenger-status onboard">Onboard</div>
            </div>
            <button class="btn danger" onclick="app.checkoutPassenger('${passenger.id}')">Check Out</button>
        `;

        return div;
    }

    /**
     * QR Scanner
     */
    showQRScanner() {
        const modal = document.getElementById('qr-modal');
        modal.classList.add('show');

        // Initialize QR scanner
        this.initializeQRScanner();
    }

    initializeQRScanner() {
        // Initialize QR scanner library (would use instascan or similar)
        console.log('QR scanner would be initialized here');
        // For now, we'll use manual input
    }

    closeQRModal() {
        const modal = document.getElementById('qr-modal');
        modal.classList.remove('show');

        // Stop QR scanner
        if (this.qrScanner) {
            this.qrScanner.stop();
            this.qrScanner = null;
        }
    }

    /**
     * Process QR code
     */
    async processQRCode(qrData) {
        try {
            // Parse QR data (assuming it contains passenger ID)
            const passengerId = qrData;

            // Check in passenger
            const result = await apiClient.checkinPassenger(passengerId);

            this.closeQRModal();
            this.showNotification('Passenger checked in successfully!', 'success');

            // Refresh active trips
            await this.loadActiveTrips();

        } catch (error) {
            console.error('Failed to process QR code:', error);
            this.showNotification('Failed to check in passenger. Please try again.', 'error');
        }
    }

    /**
     * Start route
     */
    async startRoute(routeId) {
        try {
            await apiClient.startRoute(routeId);
            this.showNotification('Route started successfully!', 'success');

            // Refresh routes
            await this.loadRoutes();

        } catch (error) {
            console.error('Failed to start route:', error);
            this.showNotification('Failed to start route. Please try again.', 'error');
        }
    }

    /**
     * Trip Management
     */
    async startTrip(passengerId) {
        try {
            const trip = await apiClient.startTrip(passengerId);
            this.showNotification('Trip started successfully!', 'success');

            // Refresh active trips
            await this.loadActiveTrips();

        } catch (error) {
            console.error('Failed to start trip:', error);
            this.showNotification('Failed to start trip. Please try again.', 'error');
        }
    }

    async endTrip(tripId) {
        try {
            await apiClient.endTrip(tripId);
            this.showNotification('Trip completed successfully!', 'success');

            // Refresh data
            await this.loadActiveTrips();
            await this.loadEarningsSummary();

        } catch (error) {
            console.error('Failed to end trip:', error);
            this.showNotification('Failed to end trip. Please try again.', 'error');
        }
    }

    async cancelTrip(tripId) {
        try {
            await apiClient.cancelTrip(tripId);
            this.showNotification('Trip cancelled', 'info');

            // Refresh active trips
            await this.loadActiveTrips();

        } catch (error) {
            console.error('Failed to cancel trip:', error);
            this.showNotification('Failed to cancel trip. Please try again.', 'error');
        }
    }

    /**
     * Checkout passenger
     */
    async checkoutPassenger(passengerId) {
        try {
            await apiClient.checkoutPassenger(passengerId);
            this.showNotification('Passenger checked out successfully!', 'success');

            // Refresh passengers
            await this.loadCurrentPassengers();

        } catch (error) {
            console.error('Failed to checkout passenger:', error);
            this.showNotification('Failed to checkout passenger. Please try again.', 'error');
        }
    }

    /**
     * Emergency modal
     */
    showEmergencyModal() {
        const modal = document.getElementById('emergency-modal');
        modal.classList.add('show');
    }

    closeEmergencyModal() {
        const modal = document.getElementById('emergency-modal');
        modal.classList.remove('show');
    }

    /**
     * Update Profile
     */
    async updateProfile() {
        const updates = {
            first_name: document.getElementById('profile-first-name').value,
            last_name: document.getElementById('profile-last-name').value,
            phone: document.getElementById('profile-phone').value,
            driver_license: document.getElementById('profile-license').value,
            vehicle_details: document.getElementById('profile-vehicle').value
        };

        try {
            const user = await apiClient.updateProfile(updates);
            this.currentUser = user;
            apiClient.setStoredUser(user);
            this.updateUserInterface();

            this.showNotification('Profile updated successfully!', 'success');

        } catch (error) {
            console.error('Failed to update profile:', error);
            this.showNotification('Failed to update profile. Please try again.', 'error');
        }
    }

    /**
     * Location tracking
     */
    startLocationTracking() {
        if (!navigator.geolocation) {
            console.error('Geolocation is not supported');
            return;
        }

        this.locationWatchId = navigator.geolocation.watchPosition(
            (position) => this.updateLocation(position),
            (error) => console.error('Location tracking error:', error),
            {
                enableHighAccuracy: true,
                timeout: 10000,
                maximumAge: 30000 // 30 seconds
            }
        );
    }

    stopLocationTracking() {
        if (this.locationWatchId) {
            navigator.geolocation.clearWatch(this.locationWatchId);
            this.locationWatchId = null;
        }
    }

    async updateLocation(position) {
        try {
            const locationData = {
                latitude: position.coords.latitude,
                longitude: position.coords.longitude,
                accuracy: position.coords.accuracy,
                timestamp: position.timestamp
            };

            await apiClient.updateDriverLocation(locationData);

        } catch (error) {
            console.error('Failed to update location:', error);
        }
    }

    /**
     * WebSocket Connection
     */
    connectWebSocket() {
        this.webSocket = apiClient.connectWebSocket(
            (message) => this.handleWebSocketMessage(message),
            (error) => console.error('WebSocket error:', error),
            (event) => console.log('WebSocket closed:', event)
        );
    }

    handleWebSocketMessage(message) {
        switch (message.type) {
            case 'trip.request':
                this.handleTripRequest(message.data);
                break;
            case 'passenger.checkin':
                this.handlePassengerCheckin(message.data);
                break;
            case 'emergency.alert':
                this.handleEmergencyAlert(message.data);
                break;
        }
    }

    handleTripRequest(data) {
        this.showNotification(`New trip request from ${data.passenger_name}`, 'info');
        // Could show a modal for accepting/rejecting the trip
    }

    handlePassengerCheckin(data) {
        this.showNotification(`Passenger ${data.passenger_name} checked in`, 'success');
        // Refresh active trips
        this.loadActiveTrips();
    }

    handleEmergencyAlert(data) {
        this.showNotification('Emergency alert received!', 'error');
        // Could show emergency modal automatically
    }

    /**
     * UI Utilities
     */
    toggleSidebar() {
        const sidebar = document.getElementById('sidebar');
        const mainContent = document.getElementById('main-content');

        sidebar.classList.toggle('open');
        mainContent.classList.toggle('sidebar-open');
    }

    closeSidebar() {
        const sidebar = document.getElementById('sidebar');
        const mainContent = document.getElementById('main-content');

        sidebar.classList.remove('open');
        mainContent.classList.remove('sidebar-open');
    }

    closeAllModals() {
        document.querySelectorAll('.modal').forEach(modal => {
            modal.classList.remove('show');
        });
    }

    showLoading() {
        document.getElementById('loading-screen').style.display = 'flex';
        document.getElementById('app').style.display = 'none';
    }

    hideLoading() {
        document.getElementById('loading-screen').style.display = 'none';
        document.getElementById('app').style.display = 'block';
    }

    showApp() {
        document.getElementById('loading-screen').style.display = 'none';
        document.getElementById('app').style.display = 'block';
    }

    showLogin() {
        // Would show login/register forms
        console.log('Login screen would be shown here');
    }

    showOfflineIndicator() {
        document.getElementById('offline-indicator').style.display = 'flex';
    }

    hideOfflineIndicator() {
        document.getElementById('offline-indicator').style.display = 'none';
    }

    showUpdatePrompt() {
        document.getElementById('update-prompt').style.display = 'block';
    }

    showInstallPrompt() {
        // Would show PWA install prompt
        console.log('Install prompt would be shown here');
    }

    showNotification(message, type = 'info') {
        // Simple notification - could be enhanced with a proper notification system
        const notification = document.createElement('div');
        notification.className = `notification ${type}`;
        notification.textContent = message;

        document.body.appendChild(notification);

        setTimeout(() => {
            notification.remove();
        }, 3000);
    }

    showError(message) {
        const errorDiv = document.createElement('div');
        errorDiv.className = 'error-message';
        errorDiv.innerHTML = `
            <h3>Error</h3>
            <p>${message}</p>
            <button onclick="location.reload()">Refresh Page</button>
        `;

        document.body.appendChild(errorDiv);
    }

    /**
     * Keyboard shortcuts
     */
    handleKeyboard(e) {
        // Escape key closes modals
        if (e.key === 'Escape') {
            this.closeAllModals();
        }

        // Ctrl/Cmd + Q opens QR scanner
        if ((e.ctrlKey || e.metaKey) && e.key === 'q') {
            e.preventDefault();
            this.showQRScanner();
        }
    }

    /**
     * Logout
     */
    logout() {
        this.stopLocationTracking();
        apiClient.logout();
    }

    /**
     * Sync offline data when back online
     */
    async syncOfflineData() {
        // Would sync any offline actions with the server
        console.log('Syncing offline data...');
    }
}

// Global functions for HTML event handlers
function closeQRModal() {
    if (window.driverApp) window.driverApp.closeQRModal();
}

function closeTripModal() {
    if (window.driverApp) window.driverApp.closeTripModal();
}

function closeEmergencyModal() {
    if (window.driverApp) window.driverApp.closeEmergencyModal();
}

function processManualQRCode() {
    const code = document.getElementById('manual-qr-code').value;
    if (code && window.driverApp) {
        window.driverApp.processQRCode(code);
    }
}

function updateApp() {
    if (window.driverApp) {
        window.location.reload();
    }
}

function dismissUpdate() {
    document.getElementById('update-prompt').style.display = 'none';
}

// Initialize app when DOM is loaded
document.addEventListener('DOMContentLoaded', () => {
    window.driverApp = new TPTDriverApp();
});

// Export for use in other modules
window.TPTDriverApp = TPTDriverApp;
