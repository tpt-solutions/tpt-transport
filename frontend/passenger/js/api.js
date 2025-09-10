/**
 * TPT Transport API Client
 * Handles all API communications with the backend
 */

class TPTApiClient {
    constructor(baseURL = '/api') {
        this.baseURL = baseURL;
        this.token = localStorage.getItem('auth_token');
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
            .then(result => {
                this.token = result.data.token;
                localStorage.setItem('auth_token', this.token);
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
     * Login user
     */
    async login(email, password) {
        const result = await this.request('POST', '/auth/login', { email, password });
        this.token = result.data.token;
        localStorage.setItem('auth_token', this.token);
        localStorage.setItem('user_data', JSON.stringify(result.data.user));
        return result.data;
    }

    /**
     * Register new user
     */
    async register(userData) {
        const result = await this.request('POST', '/auth/register', userData);
        return result.data;
    }

    /**
     * Logout user
     */
    logout() {
        this.token = null;
        localStorage.removeItem('auth_token');
        localStorage.removeItem('user_data');
        // Redirect to login or reload app
        window.location.reload();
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

    // Trip Management
    async createTrip(tripData) {
        const result = await this.request('POST', '/trips', tripData);
        return result.data.trip;
    }

    async getUserTrips(params = {}) {
        const result = await this.request('GET', '/trips', params);
        return result.data.trips;
    }

    async getTrip(tripId) {
        const result = await this.request('GET', `/trips/${tripId}`);
        return result.data.trip;
    }

    async completeTrip(tripId, completionData) {
        const result = await this.request('PUT', `/trips/${tripId}/checkout`, completionData);
        return result.data.trip;
    }

    // Payment System
    async getBalance() {
        const result = await this.request('GET', '/payments/balance');
        return result.data.balance;
    }

    async topUpBalance(amount, currency = 'USD', paymentMethod = 'credit_card') {
        const result = await this.request('POST', '/payments/topup', {
            amount,
            currency,
            payment_method: paymentMethod
        });
        return result.data;
    }

    async sendGift(recipientEmail, amount, message = '') {
        const result = await this.request('POST', '/payments/gift', {
            recipient_email: recipientEmail,
            amount,
            message
        });
        return result.data.gift;
    }

    async redeemGift(giftCode) {
        const result = await this.request('POST', '/payments/redeem-gift', {
            gift_code: giftCode
        });
        return result.data;
    }

    // Group Management
    async createGroup(groupData) {
        const result = await this.request('POST', '/groups', groupData);
        return result.data.group;
    }

    async getMyGroups() {
        const result = await this.request('GET', '/groups/my');
        return result.data.groups;
    }

    async getGroup(groupId) {
        const result = await this.request('GET', `/groups/${groupId}`);
        return result.data.group;
    }

    async inviteToGroup(groupId, invitationData) {
        const result = await this.request('POST', `/groups/${groupId}/invite`, invitationData);
        return result.data;
    }

    async addGroupFunds(groupId, amount, currency = 'USD') {
        const result = await this.request('POST', `/groups/${groupId}/funds`, {
            amount,
            currency
        });
        return result.data;
    }

    async getGroupAnalytics(groupId) {
        const result = await this.request('GET', `/groups/${groupId}/analytics`);
        return result.data.analytics;
    }

    // Transport Data
    async getProviders() {
        const result = await this.request('GET', '/providers');
        return result.data.providers;
    }

    async getRoutes(params = {}) {
        const result = await this.request('GET', '/routes', params);
        return result.data.routes;
    }

    async getRoute(routeId) {
        const result = await this.request('GET', `/routes/${routeId}`);
        return result.data.route;
    }

    // WebSocket connection for real-time updates
    connectWebSocket(onMessage, onError, onClose) {
        const wsUrl = `ws://${window.location.host}/ws?token=${this.token}`;

        try {
            const ws = new WebSocket(wsUrl);

            ws.onopen = () => {
                console.log('WebSocket connected');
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

    // Support System
    async getSupportStats() {
        const result = await this.request('GET', '/support/stats');
        return result.data.stats;
    }

    async getSupportTickets(params = {}) {
        const result = await this.request('GET', '/support/tickets', params);
        return result.data.tickets;
    }

    async getSupportTicket(ticketId) {
        const result = await this.request('GET', `/support/tickets/${ticketId}`);
        return result.data.ticket;
    }

    async createSupportTicket(ticketData) {
        const result = await this.request('POST', '/support/tickets', ticketData, {
            headers: {
                'Content-Type': 'multipart/form-data'
            }
        });
        return result.data.ticket;
    }

    async addSupportTicketMessage(ticketId, messageData) {
        const result = await this.request('POST', `/support/tickets/${ticketId}/messages`, messageData);
        return result.data.message;
    }

    async updateSupportTicketStatus(ticketId, status) {
        const result = await this.request('PUT', `/support/tickets/${ticketId}/status`, { status });
        return result.data.ticket;
    }

    async rateSupportTicket(ticketId, ratingData) {
        const result = await this.request('POST', `/support/tickets/${ticketId}/rate`, ratingData);
        return result.data;
    }

    async getSupportCategories() {
        const result = await this.request('GET', '/support/categories');
        return result.data.categories;
    }

    async searchKnowledgeBase(query) {
        const result = await this.request('GET', '/support/kb/search', { q: query });
        return result.data.articles;
    }

    async getKnowledgeBaseArticle(articleId) {
        const result = await this.request('GET', `/support/kb/articles/${articleId}`);
        return result.data.article;
    }

    async markArticleHelpful(articleId) {
        const result = await this.request('POST', `/support/kb/articles/${articleId}/helpful`);
        return result.data;
    }

    // Push Notifications
    async sendPushSubscription(subscriptionData) {
        const result = await this.request('POST', '/notifications/subscribe', subscriptionData);
        return result.data;
    }

    // Utility methods
    isAuthenticated() {
        return !!this.token;
    }

    getStoredUser() {
        const userData = localStorage.getItem('user_data');
        return userData ? JSON.parse(userData) : null;
    }

    setStoredUser(user) {
        localStorage.setItem('user_data', JSON.stringify(user));
    }
}

// Global API client instance
const apiClient = new TPTApiClient();

// Export for use in other modules
window.TPTApi = TPTApiClient;
window.apiClient = apiClient;
