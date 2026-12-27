/**
 * TPT Transport Driver API Client
 * Handles all API communications with the backend for driver operations
 */

class TPTDriverApiClient {
    constructor(baseURL = '/api') {
        this.baseURL = baseURL;
        // The access token lives in an HttpOnly cookie. Remove the copy older versions stored.
        this.token = null;
        localStorage.removeItem('auth_token');
        this.refreshPromise = null;

        // Restore the session from the refresh cookie when a profile is stored
        this.session = localStorage.getItem('user_data')
            ? this.refreshToken().then((ok) => {
                if (!ok) localStorage.removeItem('user_data');
                return ok;
            })
            : Promise.resolve(false);
    }

    /**
     * Make HTTP request to API
     */
    async request(method, endpoint, data = null, options = {}) {
        const url = this.baseURL + endpoint;
        const config = {
            method: method.toUpperCase(),
            headers: {
                'Content-Type': 'application/json',
                ...options.headers
            }
        };

        // Auth travels in the HttpOnly cookie. X-Requested-With marks a script request, which the
        // server requires for cookie-authenticated writes.
        config.headers['X-Requested-With'] = 'XMLHttpRequest';
        config.credentials = 'include';

        // Add request body for POST/PUT/PATCH
        if (data && ['POST', 'PUT', 'PATCH'].includes(method.toUpperCase())) {
            config.body = JSON.stringify(data);
        }

        // fetch() reads only its first argument, so the query string must be added to the URL
        if (data && method.toUpperCase() === 'GET') {
            const query = new URLSearchParams(data).toString();
            if (query) {
                url += (url.includes('?') ? '&' : '?') + query;
            }
        }

        try {
            const response = await fetch(url, config);
            const result = await response.json();

            // Handle authentication errors. A 401 from the refresh call itself is an answer, not
            // an expired token, so it must not start another refresh.
            if (response.status === 401 && endpoint !== '/auth/refresh') {
                // Try to refresh token
                if (await this.refreshToken()) {
                    // Retry the original request
                    return this.request(method, endpoint, data, options);
                } else {
                    // Logout user
                    this.logout();
                    throw new Error('Authentication failed');
                }
            }

            // Handle rate limiting
            if (response.status === 429) {
                const retryAfter = response.headers.get('Retry-After');
                throw new Error(`Rate limited. Try again in ${retryAfter} seconds.`);
            }

            if (!response.ok) {
                throw new Error(result.error?.message || `HTTP ${response.status}`);
            }

            return result;
        } catch (error) {
            console.error('API request failed:', error);
            throw error;
        }
    }

    /**
     * Refresh authentication token
     */
    async refreshToken() {
        if (this.refreshPromise) {
            return this.refreshPromise;
        }

        this.refreshPromise = this.request('POST', '/auth/refresh')
            .then(() => {
                // The server sets the new access cookie; nothing is stored in script
                return true;
            })
            .catch(() => {
                return false;
            })
            .finally(() => {
                this.refreshPromise = null;
            });

        return this.refreshPromise;
    }

    /**
     * Driver Authentication
     */
    async driverLogin(email, password) {
        // One login endpoint serves every role; /auth/driver/login does not exist
        const result = await this.request('POST', '/auth/login', { email, password });
        localStorage.setItem('user_data', JSON.stringify(result.data.user));
        return result.data;
    }

    async driverRegister(driverData) {
        const result = await this.request('POST', '/auth/driver/register', driverData);
        return result.data;
    }

    /**
     * Logout user
     */
    logout() {
        this.token = null;
        localStorage.removeItem('user_data');
        // The server clears the HttpOnly cookies. Reload whether or not the call succeeds.
        fetch(this.baseURL + '/auth/logout', {
            method: 'POST',
            credentials: 'include',
            headers: { 'X-Requested-With': 'XMLHttpRequest' }
        })
            .catch(() => {})
            .finally(() => window.location.reload());
    }

    /**
     * Get current user profile
     */
    async getCurrentUser() {
        const result = await this.request('GET', '/users/me');
        return result.data.user;
    }

    /**
     * Update user profile
     */
    async updateProfile(updates) {
        const result = await this.request('PUT', '/users/me', updates);
        return result.data.user;
    }

    /**
     * Driver Status Management
     */
    async getDriverStatus() {
        const result = await this.request('GET', '/driver/status');
        return result.data;
    }

    async updateDriverStatus(online) {
        const result = await this.request('PUT', '/driver/status', { online });
        return result.data;
    }

    async updateDriverLocation(locationData) {
        const result = await this.request('POST', '/driver/location', locationData);
        return result.data;
    }

    /**
     * Trip Management
     */
    async getActiveTrips() {
        const result = await this.request('GET', '/driver/trips/active');
        return result.data.trips;
    }

    async getDriverTrips(params = {}) {
        const result = await this.request('GET', '/driver/trips', params);
        return result.data.trips;
    }

    async startTrip(passengerId) {
        const result = await this.request('POST', '/driver/trips', { passenger_id: passengerId });
        return result.data.trip;
    }

    async endTrip(tripId) {
        const result = await this.request('PUT', `/driver/trips/${tripId}/end`);
        return result.data.trip;
    }

    async cancelTrip(tripId) {
        const result = await this.request('PUT', `/driver/trips/${tripId}/cancel`);
        return result.data.trip;
    }

    /**
     * Passenger Management
     */
    async checkinPassenger(passengerId) {
        const result = await this.request('POST', '/driver/passengers/checkin', { passenger_id: passengerId });
        return result.data;
    }

    async checkoutPassenger(passengerId) {
        const result = await this.request('POST', '/driver/passengers/checkout', { passenger_id: passengerId });
        return result.data;
    }

    async getCurrentPassengers() {
        const result = await this.request('GET', '/driver/passengers/current');
        return result.data.passengers;
    }

    /**
     * Route Management
     */
    async getDriverRoutes() {
        const result = await this.request('GET', '/driver/routes');
        return result.data.routes;
    }

    async startRoute(routeId) {
        const result = await this.request('POST', `/driver/routes/${routeId}/start`);
        return result.data;
    }

    async getRouteDetails(routeId) {
        const result = await this.request('GET', `/driver/routes/${routeId}`);
        return result.data.route;
    }

    /**
     * Earnings Management
     */
    async getDriverEarnings() {
        const result = await this.request('GET', '/driver/earnings/summary');
        return result.data.earnings;
    }

    async getDriverEarningsHistory(params = {}) {
        const result = await this.request('GET', '/driver/earnings/history', params);
        return result.data.earnings;
    }

    /**
     * Emergency Handling
     */
    async sendEmergencyAlert(emergencyData) {
        const result = await this.request('POST', '/driver/emergency', emergencyData);
        return result.data;
    }

    /**
     * QR Code Processing
     */
    async processQRCode(qrData) {
        const result = await this.request('POST', '/driver/qr/process', { qr_data: qrData });
        return result.data;
    }

    /**
     * Notifications
     */
    async getDriverNotifications() {
        const result = await this.request('GET', '/driver/notifications');
        return result.data.notifications;
    }

    async markNotificationRead(notificationId) {
        const result = await this.request('PUT', `/driver/notifications/${notificationId}/read`);
        return result.data;
    }

    /**
     * Vehicle Management
     */
    async updateVehicleInfo(vehicleData) {
        const result = await this.request('PUT', '/driver/vehicle', vehicleData);
        return result.data;
    }

    async getVehicleInfo() {
        const result = await this.request('GET', '/driver/vehicle');
        return result.data.vehicle;
    }

    /**
     * WebSocket connection for real-time updates
     */
    connectWebSocket(onMessage, onError, onClose) {
        const scheme = window.location.protocol === 'https:' ? 'wss' : 'ws';
        const wsUrl = `${scheme}://${window.location.host}/ws`;

        try {
            const ws = new WebSocket(wsUrl);

            ws.onopen = () => {
                // The auth cookie is sent with the handshake, so the socket is authenticated here
                console.log('Driver WebSocket connected');
            };

            ws.onmessage = (event) => {
                try {
                    const message = JSON.parse(event.data);
                    if (onMessage) onMessage(message);
                } catch (error) {
                    console.error('Failed to parse WebSocket message:', error);
                }
            };

            ws.onerror = (error) => {
                console.error('WebSocket error:', error);
                if (onError) onError(error);
            };

            ws.onclose = (event) => {
                console.log('WebSocket disconnected:', event.code, event.reason);
                if (onClose) onClose(event);
            };

            return ws;
        } catch (error) {
            console.error('Failed to connect to WebSocket:', error);
            return null;
        }
    }

    /**
     * Offline Data Sync
     */
    async syncOfflineData(offlineData) {
        const result = await this.request('POST', '/driver/sync', { data: offlineData });
        return result.data;
    }

    /**
     * Get driver statistics
     */
    async getDriverStats(params = {}) {
        const result = await this.request('GET', '/driver/stats', params);
        return result.data.stats;
    }

    /**
     * Report issue
     */
    async reportIssue(issueData) {
        const result = await this.request('POST', '/driver/issues', issueData);
        return result.data;
    }

    // Utility methods
    isAuthenticated() {
        // The token is not readable from script; the stored profile is the signed-in hint.
        // The server decides for real: a 401 logs the user out.
        return !!localStorage.getItem('user_data');
    }

    getStoredUser() {
        const userData = localStorage.getItem('user_data');
        return userData ? JSON.parse(userData) : null;
    }

    setStoredUser(user) {
        localStorage.setItem('user_data', JSON.stringify(user));
    }

    /**
     * Cache management for offline functionality
     */
    cacheData(key, data) {
        try {
            localStorage.setItem(`driver_cache_${key}`, JSON.stringify({
                data,
                timestamp: Date.now()
            }));
        } catch (error) {
            console.error('Failed to cache data:', error);
        }
    }

    getCachedData(key, maxAge = 3600000) { // 1 hour default
        try {
            const cached = localStorage.getItem(`driver_cache_${key}`);
            if (!cached) return null;

            const parsed = JSON.parse(cached);
            const age = Date.now() - parsed.timestamp;

            if (age > maxAge) {
                localStorage.removeItem(`driver_cache_${key}`);
                return null;
            }

            return parsed.data;
        } catch (error) {
            console.error('Failed to get cached data:', error);
            return null;
        }
    }

    clearCache() {
        const keys = Object.keys(localStorage).filter(key => key.startsWith('driver_cache_'));
        keys.forEach(key => localStorage.removeItem(key));
    }
}

// Global API client instance
const apiClient = new TPTDriverApiClient();

// Export for use in other modules
window.TPTDriverApi = TPTDriverApiClient;
window.apiClient = apiClient;
