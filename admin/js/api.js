/**
 * TPT Transport Admin API Client
 * Handles all API communications with the backend for admin operations
 */

class TPTAdminApiClient {
    constructor(baseURL = '/api') {
        this.baseURL = baseURL;
        this.token = localStorage.getItem('admin_auth_token');
        this.refreshPromise = null;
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

        // Add authorization header if token exists
        if (this.token) {
            config.headers['Authorization'] = `Bearer ${this.token}`;
        }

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
            if (response.status === 401) {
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

        this.refreshPromise = this.request('POST', '/auth/admin/refresh')
            .then(result => {
                this.token = result.data.token;
                localStorage.setItem('admin_auth_token', this.token);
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
     * Admin Authentication
     */
    async adminLogin(email, password) {
        const result = await this.request('POST', '/auth/admin/login', { email, password });
        this.token = result.data.token;
        localStorage.setItem('admin_auth_token', this.token);
        localStorage.setItem('admin_user_data', JSON.stringify(result.data.user));
        return result.data;
    }

    /**
     * Logout admin
     */
    logout() {
        this.token = null;
        localStorage.removeItem('admin_auth_token');
        localStorage.removeItem('admin_user_data');
        // Redirect to login or reload app
        window.location.reload();
    }

    /**
     * Get current admin user profile
     */
    async getCurrentUser() {
        const result = await this.request('GET', '/admin/users/me');
        return result.data.user;
    }

    /**
     * Update admin profile
     */
    async updateProfile(updates) {
        const result = await this.request('PUT', '/admin/users/me', updates);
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

    async createUser(userData) {
        const result = await this.request('POST', '/admin/users', userData);
        return result.data.user;
    }

    async updateUser(userId, updates) {
        const result = await this.request('PUT', `/admin/users/${userId}`, updates);
        return result.data.user;
    }

    async deleteUser(userId) {
        const result = await this.request('DELETE', `/admin/users/${userId}`);
        return result.data;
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

    async updateTripStatus(tripId, status, reason = '') {
        const result = await this.request('PUT', `/admin/trips/${tripId}/status`, { status, reason });
        return result.data.trip;
    }

    async refundTrip(tripId, amount, reason = '') {
        const result = await this.request('POST', `/admin/trips/${tripId}/refund`, { amount, reason });
        return result.data;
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

    async createProvider(providerData) {
        const result = await this.request('POST', '/admin/providers', providerData);
        return result.data.provider;
    }

    async updateProvider(providerId, updates) {
        const result = await this.request('PUT', `/admin/providers/${providerId}`, updates);
        return result.data.provider;
    }

    async deleteProvider(providerId) {
        const result = await this.request('DELETE', `/admin/providers/${providerId}`);
        return result.data;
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

    async createFareScheme(schemeData) {
        const result = await this.request('POST', '/admin/fare-schemes', schemeData);
        return result.data.scheme;
    }

    async updateFareScheme(schemeId, updates) {
        const result = await this.request('PUT', `/admin/fare-schemes/${schemeId}`, updates);
        return result.data.scheme;
    }

    async deleteFareScheme(schemeId) {
        const result = await this.request('DELETE', `/admin/fare-schemes/${schemeId}`);
        return result.data;
    }

    async testFareScheme(schemeId, testData) {
        const result = await this.request('POST', `/admin/fare-schemes/${schemeId}/test`, testData);
        return result.data;
    }

    /**
     * Payment Management
     */
    async getPayments(params = {}) {
        const result = await this.request('GET', '/admin/payments', params);
        return result.data;
    }

    async getPayment(paymentId) {
        const result = await this.request('GET', `/admin/payments/${paymentId}`);
        return result.data.payment;
    }

    async refundPayment(paymentId, amount, reason = '') {
        const result = await this.request('POST', `/admin/payments/${paymentId}/refund`, { amount, reason });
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

    async getRevenueReport(params = {}) {
        const result = await this.request('GET', '/admin/analytics/revenue', params);
        return result.data;
    }

    async getUserAnalytics(params = {}) {
        const result = await this.request('GET', '/admin/analytics/users', params);
        return result.data;
    }

    async getTripAnalytics(params = {}) {
        const result = await this.request('GET', '/admin/analytics/trips', params);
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

    async updateGroup(groupId, updates) {
        const result = await this.request('PUT', `/admin/groups/${groupId}`, updates);
        return result.data.group;
    }

    async deleteGroup(groupId) {
        const result = await this.request('DELETE', `/admin/groups/${groupId}`);
        return result.data;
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

    async createRole(roleData) {
        const result = await this.request('POST', '/admin/roles', roleData);
        return result.data.role;
    }

    async updateRole(roleId, updates) {
        const result = await this.request('PUT', `/admin/roles/${roleId}`, updates);
        return result.data.role;
    }

    async deleteRole(roleId) {
        const result = await this.request('DELETE', `/admin/roles/${roleId}`);
        return result.data;
    }

    async getPermissions() {
        const result = await this.request('GET', '/admin/permissions');
        return result.data.permissions;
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

    /**
     * System Logs
     */
    async getSystemLogs(params = {}) {
        const result = await this.request('GET', '/admin/logs', params);
        return result.data;
    }

    async getAuditLogs(params = {}) {
        const result = await this.request('GET', '/admin/logs/audit', params);
        return result.data;
    }

    /**
     * Backup and Restore
     */
    async createBackup(options = {}) {
        const result = await this.request('POST', '/admin/backup', options);
        return result.data;
    }

    async getBackups() {
        const result = await this.request('GET', '/admin/backup');
        return result.data.backups;
    }

    async restoreBackup(backupId) {
        const result = await this.request('POST', `/admin/backup/${backupId}/restore`);
        return result.data;
    }

    async deleteBackup(backupId) {
        const result = await this.request('DELETE', `/admin/backup/${backupId}`);
        return result.data;
    }

    /**
     * Bulk Operations
     */
    async bulkUpdateUsers(userIds, updates) {
        const result = await this.request('POST', '/admin/bulk/users', { user_ids: userIds, updates });
        return result.data;
    }

    async bulkUpdateTrips(tripIds, updates) {
        const result = await this.request('POST', '/admin/bulk/trips', { trip_ids: tripIds, updates });
        return result.data;
    }

    async exportData(type, params = {}) {
        const result = await this.request('GET', `/admin/export/${type}`, params);
        return result.data;
    }

    /**
     * Notifications
     */
    async getNotifications(params = {}) {
        const result = await this.request('GET', '/admin/notifications', params);
        return result.data;
    }

    async markNotificationRead(notificationId) {
        const result = await this.request('PUT', `/admin/notifications/${notificationId}/read`);
        return result.data;
    }

    async createNotification(notificationData) {
        const result = await this.request('POST', '/admin/notifications', notificationData);
        return result.data;
    }

    /**
     * Support and Ticketing
     */
    async getSupportStats() {
        const result = await this.request('GET', '/admin/support/stats');
        return result.data.stats;
    }

    async getSupportTickets(params = {}) {
        const result = await this.request('GET', '/admin/support/tickets', params);
        return result.data;
    }

    async getSupportTicket(ticketId) {
        const result = await this.request('GET', `/admin/support/tickets/${ticketId}`);
        return result.data.ticket;
    }

    async createSupportTicket(ticketData) {
        const result = await this.request('POST', '/admin/support/tickets', ticketData);
        return result.data.ticket;
    }

    async updateSupportTicket(ticketId, updates) {
        const result = await this.request('PUT', `/admin/support/tickets/${ticketId}`, updates);
        return result.data.ticket;
    }

    async assignSupportTicket(ticketId, agentId) {
        const result = await this.request('POST', `/admin/support/tickets/${ticketId}/assign`, { agent_id: agentId });
        return result.data.ticket;
    }

    async closeSupportTicket(ticketId, resolution = '') {
        const result = await this.request('POST', `/admin/support/tickets/${ticketId}/close`, { resolution });
        return result.data;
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

    async createSupportAgent(agentData) {
        const result = await this.request('POST', '/admin/support/agents', agentData);
        return result.data.agent;
    }

    async updateSupportAgent(agentId, updates) {
        const result = await this.request('PUT', `/admin/support/agents/${agentId}`, updates);
        return result.data.agent;
    }

    async deleteSupportAgent(agentId) {
        const result = await this.request('DELETE', `/admin/support/agents/${agentId}`);
        return result.data;
    }

    async updateAgentCapacity(agentId, capacity) {
        const result = await this.request('PUT', `/admin/support/agents/${agentId}/capacity`, { capacity });
        return result.data;
    }

    async getSupportCategories() {
        const result = await this.request('GET', '/admin/support/categories');
        return result.data.categories;
    }

    async createSupportCategory(categoryData) {
        const result = await this.request('POST', '/admin/support/categories', categoryData);
        return result.data.category;
    }

    async updateSupportCategory(categoryId, updates) {
        const result = await this.request('PUT', `/admin/support/categories/${categoryId}`, updates);
        return result.data.category;
    }

    async deleteSupportCategory(categoryId) {
        const result = await this.request('DELETE', `/admin/support/categories/${categoryId}`);
        return result.data;
    }

    async getKnowledgeBaseArticles(params = {}) {
        const result = await this.request('GET', '/admin/support/kb/articles', params);
        return result.data;
    }

    async getKnowledgeBaseArticle(articleId) {
        const result = await this.request('GET', `/admin/support/kb/articles/${articleId}`);
        return result.data.article;
    }

    async createKnowledgeBaseArticle(articleData) {
        const result = await this.request('POST', '/admin/support/kb/articles', articleData);
        return result.data.article;
    }

    async updateKnowledgeBaseArticle(articleId, updates) {
        const result = await this.request('PUT', `/admin/support/kb/articles/${articleId}`, updates);
        return result.data.article;
    }

    async deleteKnowledgeBaseArticle(articleId) {
        const result = await this.request('DELETE', `/admin/support/kb/articles/${articleId}`);
        return result.data;
    }

    async publishKnowledgeBaseArticle(articleId) {
        const result = await this.request('POST', `/admin/support/kb/articles/${articleId}/publish`);
        return result.data.article;
    }

    async unpublishKnowledgeBaseArticle(articleId) {
        const result = await this.request('POST', `/admin/support/kb/articles/${articleId}/unpublish`);
        return result.data.article;
    }

    async getSupportAnalytics(params = {}) {
        const result = await this.request('GET', '/admin/support/analytics', params);
        return result.data;
    }

    async getSupportReports(params = {}) {
        const result = await this.request('GET', '/admin/support/reports', params);
        return result.data;
    }

    async exportSupportData(type, params = {}) {
        const result = await this.request('GET', `/admin/support/export/${type}`, params);
        return result.data;
    }

    // Utility methods
    isAuthenticated() {
        return !!this.token;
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
