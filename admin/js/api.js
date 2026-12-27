/**
 * TPT Transport Admin API Client
 * Handles all API communications with the backend for admin operations
 */

class TPTAdminApiClient {
    constructor(baseURL = '/api') {
        this.baseURL = baseURL;
        // Tokens live in HttpOnly cookies. Remove any copies older versions stored, including
        // the refresh token, which must never sit in script-readable storage.
        this.token = null;
        localStorage.removeItem('admin_auth_token');
        localStorage.removeItem('admin_refresh_token');
        this.refreshPromise = null;

        // Restore the session from the refresh cookie when a profile is stored
        this.session = localStorage.getItem('admin_user_data')
            ? this.refreshToken().then((ok) => {
                if (!ok) localStorage.removeItem('admin_user_data');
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

        // Add query parameters for GET requests
        if (data && method.toUpperCase() === 'GET') {
            const params = new URLSearchParams(data);
            const separator = url.includes('?') ? '&' : '?';
            config.url = url + separator + params.toString();
        }

        try {
            const response = await fetch(url, config);
            const result = await response.json();

            // Handle authentication errors
            // skipRefresh: login and the refresh call itself. A 401 there is an answer, not an expired token.
            if (response.status === 401 && !options.skipRefresh) {
                // Try to refresh token
                if (await this.refreshToken()) {
                    // Retry once; the retry must not refresh again
                    return this.request(method, endpoint, data, { ...options, skipRefresh: true });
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
                throw new Error(result.error?.message || result.message || `HTTP ${response.status}`);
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

        // The refresh token is in an HttpOnly cookie; the server reads it and rotates it
        this.refreshPromise = this.request('POST', '/auth/refresh', null, { skipRefresh: true })
            .then(() => true)
            .catch(() => {
                return false;
            })
            .finally(() => {
                this.refreshPromise = null;
            });

        return this.refreshPromise;
    }

    /**
     * Logout admin
     */
    /**
     * Sign in with email and password. Stores the access and refresh tokens.
     */
    async login(email, password) {
        const result = await this.request('POST', '/auth/login', { email, password }, { skipRefresh: true });
        if (result.data.requires_mfa) {
            throw new Error('This account needs a second factor. The admin dashboard cannot complete it yet.');
        }
        // Tokens arrive as HttpOnly cookies; only the profile is kept for the signed-in check
        localStorage.setItem('admin_user_data', JSON.stringify(result.data.user));
        return result.data.user;
    }

    logout() {
        this.token = null;
        localStorage.removeItem('admin_user_data');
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
     * Get current admin user profile
     */
    async getCurrentUser() {
        const result = await this.request('GET', '/admin/users/me');
        return result.data.user;
    }

    /**
     * Dashboard Analytics
     */
    async getDashboardStats() {
        const result = await this.request('GET', '/admin/dashboard/stats');
        return result.data;
    }

    async getDashboardCharts(params = {}) {
        const result = await this.request('GET', '/admin/dashboard/charts', params);
        return result.data;
    }

    async getRecentActivity(limit = 20) {
        const result = await this.request('GET', '/admin/dashboard/activity', { limit });
        return result.data.activity;
    }

    /**
     * User Management
     */
    async getUsers(params = {}) {
        const result = await this.request('GET', '/admin/users', params);
        return result.data;
    }

    async getUser(userId) {
        const result = await this.request('GET', `/admin/users/${userId}`);
        return result.data;
    }

    async updateUser(userId, updates) {
        const result = await this.request('PUT', `/admin/users/${userId}`, updates);
        return result.data.user;
    }

    async suspendUser(userId, reason = '') {
        const result = await this.request('POST', `/admin/users/${userId}/suspend`, { reason });
        return result.data;
    }

    async reactivateUser(userId) {
        const result = await this.request('POST', `/admin/users/${userId}/reactivate`);
        return result.data;
    }

    /**
     * Driver Management
     */
    async getDrivers(params = {}) {
        const result = await this.request('GET', '/admin/drivers', params);
        return result.data;
    }

    async getDriver(driverId) {
        const result = await this.request('GET', `/admin/drivers/${driverId}`);
        return result.data.driver;
    }

    async approveDriver(driverId) {
        const result = await this.request('POST', `/admin/drivers/${driverId}/approve`);
        return result.data;
    }

    async rejectDriver(driverId, reason = '') {
        const result = await this.request('POST', `/admin/drivers/${driverId}/reject`, { reason });
        return result.data;
    }

    async suspendDriver(driverId, reason = '') {
        const result = await this.request('POST', `/admin/drivers/${driverId}/suspend`, { reason });
        return result.data;
    }

    /**
     * Trip Management
     */
    async getTrips(params = {}) {
        const result = await this.request('GET', '/admin/trips', params);
        return result.data;
    }

    async getTrip(tripId) {
        const result = await this.request('GET', `/admin/trips/${tripId}`);
        return result.data.trip;
    }

    /**
     * Route Management
     */
    async getRoutes(params = {}) {
        const result = await this.request('GET', '/admin/routes', params);
        return result.data;
    }

    async getRoute(routeId) {
        const result = await this.request('GET', `/admin/routes/${routeId}`);
        return result.data.route;
    }

    async createRoute(routeData) {
        const result = await this.request('POST', '/admin/routes', routeData);
        return result.data.route;
    }

    async updateRoute(routeId, updates) {
        const result = await this.request('PUT', `/admin/routes/${routeId}`, updates);
        return result.data.route;
    }

    async deleteRoute(routeId) {
        const result = await this.request('DELETE', `/admin/routes/${routeId}`);
        return result.data;
    }

    /**
     * Provider Management
     */
    async getProviders(params = {}) {
        const result = await this.request('GET', '/admin/providers', params);
        return result.data;
    }

    async getProvider(providerId) {
        const result = await this.request('GET', `/admin/providers/${providerId}`);
        return result.data.provider;
    }

    async updateProvider(providerId, updates) {
        const result = await this.request('PUT', `/admin/providers/${providerId}`, updates);
        return result.data.provider;
    }

    /**
     * Fare Scheme Management
     */
    async getFareSchemes(params = {}) {
        const result = await this.request('GET', '/admin/fare-schemes', params);
        return result.data;
    }

    async getFareScheme(schemeId) {
        const result = await this.request('GET', `/admin/fare-schemes/${schemeId}`);
        return result.data.scheme;
    }

    async updateFareScheme(schemeId, updates) {
        const result = await this.request('PUT', `/admin/fare-schemes/${schemeId}`, updates);
        return result.data.scheme;
    }

    /**
     * Payment Management
     */
    async getPayments(params = {}) {
        const result = await this.request('GET', '/admin/payments', params);
        return result.data;
    }

    async getTransactions(params = {}) {
        const result = await this.request('GET', '/admin/transactions', params);
        return result.data;
    }

    /**
     * Analytics
     */
    async getAnalytics(params = {}) {
        const result = await this.request('GET', '/admin/analytics', params);
        return result.data;
    }

    /**
     * Group Management
     */
    async getGroups(params = {}) {
        const result = await this.request('GET', '/admin/groups', params);
        return result.data;
    }

    async getGroup(groupId) {
        const result = await this.request('GET', `/admin/groups/${groupId}`);
        return result.data.group;
    }

    /**
     * Role and Permission Management
     */
    async getRoles(params = {}) {
        const result = await this.request('GET', '/admin/roles', params);
        return result.data;
    }

    async getRole(roleId) {
        const result = await this.request('GET', `/admin/roles/${roleId}`);
        return result.data.role;
    }

    /**
     * System Settings
     */
    async getSystemSettings() {
        const result = await this.request('GET', '/admin/settings');
        return result.data.settings;
    }

    async updateSystemSettings(settings) {
        const result = await this.request('PUT', '/admin/settings', settings);
        return result.data;
    }

    async getAuditLogs(params = {}) {
        const result = await this.request('GET', '/admin/logs/audit', params);
        return result.data;
    }

    async getBackups() {
        const result = await this.request('GET', '/admin/backup');
        return result.data.backups;
    }

    /**
     * Support and Ticketing
     */
    async getSupportStats() {
        // The real action is supportadmin/getAnalytics; /admin/support/stats never existed.
        // Satisfaction has no stored ratings yet, so it is null, not zero.
        const result = await this.request('GET', '/supportadmin/getAnalytics', { period: 30 });
        // supportadmin actions return their payload at the top level (no data wrapper)
        const overall = result.overall || {};
        return {
            total_tickets: overall.total_tickets || 0,
            open_tickets: overall.open_tickets || 0,
            active_agents: (result.agents || []).length,
            satisfaction_rate: null,
        };
    }

    async getSupportTickets(params = {}) {
        const result = await this.request('GET', '/admin/support/tickets', params);
        return result.data;
    }

    async getSupportTicket(ticketId) {
        const result = await this.request('GET', `/admin/support/tickets/${ticketId}`);
        return result.data.ticket;
    }

    async addSupportTicketMessage(ticketId, messageData) {
        const result = await this.request('POST', `/admin/support/tickets/${ticketId}/messages`, messageData);
        return result.data.message;
    }

    async getSupportAgents(params = {}) {
        const result = await this.request('GET', '/admin/support/agents', params);
        return result.data;
    }

    async getSupportAgent(agentId) {
        const result = await this.request('GET', `/admin/support/agents/${agentId}`);
        return result.data.agent;
    }

    async getSupportAnalytics(params = {}) {
        const result = await this.request('GET', '/admin/support/analytics', params);
        return result.data;
    }

    // Utility methods
    isAuthenticated() {
        // The token is not readable from script; the stored profile is the signed-in hint.
        return !!localStorage.getItem('admin_user_data');
    }

    getStoredUser() {
        const userData = localStorage.getItem('admin_user_data');
        return userData ? JSON.parse(userData) : null;
    }

    setStoredUser(user) {
        localStorage.setItem('admin_user_data', JSON.stringify(user));
    }

    /**
     * Cache management for offline functionality
     */
    cacheData(key, data) {
        try {
            localStorage.setItem(`admin_cache_${key}`, JSON.stringify({
                data,
                timestamp: Date.now()
            }));
        } catch (error) {
            console.error('Failed to cache data:', error);
        }
    }

    getCachedData(key, maxAge = 3600000) { // 1 hour default
        try {
            const cached = localStorage.getItem(`admin_cache_${key}`);
            if (!cached) return null;

            const parsed = JSON.parse(cached);
            const age = Date.now() - parsed.timestamp;

            if (age > maxAge) {
                localStorage.removeItem(`admin_cache_${key}`);
                return null;
            }

            return parsed.data;
        } catch (error) {
            console.error('Failed to get cached data:', error);
            return null;
        }
    }

    clearCache() {
        const keys = Object.keys(localStorage).filter(key => key.startsWith('admin_cache_'));
        keys.forEach(key => localStorage.removeItem(key));
    }
}

// Global API client instance
const apiClient = new TPTAdminApiClient();

// Export for use in other modules
window.TPTAdminApi = TPTAdminApiClient;
window.apiClient = apiClient;
