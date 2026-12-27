/**
 * TPT Transport API Client
 * Handles all API communications with the backend
 */

class TPTApiClient {
    constructor(baseURL = '/api') {
        this.baseURL = baseURL;
        // The access token lives in an HttpOnly cookie set by the server, so scripts cannot read
        // it. It is kept in memory only, for the WebSocket URL.
        this.token = null;
        localStorage.removeItem('auth_token'); // copy stored by older versions
        this.refreshPromise = null;

        // Restore the session on page load: the refresh cookie yields a new access cookie.
        // A stale user_data entry is dropped if the refresh fails.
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
        let url = this.baseURL + endpoint;
        const config = {
            method: method.toUpperCase(),
            headers: {
                'Content-Type': 'application/json',
                ...options.headers
            }
        };

        // Auth travels in the HttpOnly cookie (sent with credentials: 'include'). X-Requested-With
        // marks the request as script-made, which the server requires for cookie-authenticated calls.
        config.headers['X-Requested-With'] = 'XMLHttpRequest';
        config.credentials = 'include';

        // Add request body for POST/PUT/PATCH
        if (data && ['POST', 'PUT', 'PATCH'].includes(method.toUpperCase())) {
            config.body = JSON.stringify(data);
        }

        // Add query parameters for GET requests
        // fetch() reads only its first argument, so the query string must be added to url itself
        if (data && method.toUpperCase() === 'GET') {
            const query = new URLSearchParams(data).toString();
            if (query) {
                url += (url.includes('?') ? '&' : '?') + query;
            }
        }

        try {
            const response = await fetch(url, config);
            const result = await response.json();

            // Handle authentication errors
            // A failed refresh must not try to refresh again (it would wait on itself)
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
            .then(result => {
                this.token = result.data.token;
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
        const result = await this.request('GET', '/auth/profile');
        return result.data.user;
    }

    /**
     * Update user profile
     */
    async updateProfile(updates) {
        const result = await this.request('PUT', '/auth/updateProfile', updates);
        return result.data.user;
    }

    // Trip Management
    async createTrip(tripData) {
        const result = await this.request('POST', '/trip/start', tripData);
        return result.data.trip;
    }

    async getUserTrips(params = {}) {
        const result = await this.request('GET', '/trip/history', params);
        return result.data.trips;
    }

    async getTrip(tripId) {
        const result = await this.request('GET', `/trip/show/${tripId}`);
        return result.data.trip;
    }

    async completeTrip(tripId, completionData) {
        const result = await this.request('PUT', '/trip/end', completionData);
        return result.data.trip;
    }

    // Payment System
    async getBalance() {
        const result = await this.request('GET', '/payment/getBalance');
        return result.data.balance;
    }

    async topUpBalance(amount, currency = 'USD', paymentMethod = 'credit_card') {
        const result = await this.request('POST', '/payment/addCredit', {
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
        const result = await this.request('POST', '/group/create', groupData);
        return result.data.group;
    }

    async getMyGroups() {
        const result = await this.request('GET', '/group/myGroups');
        return result.data.groups;
    }

    async getGroup(groupId) {
        const result = await this.request('GET', `/group/show/${groupId}`);
        return result.data.group;
    }

    async inviteToGroup(groupId, invitationData) {
        const result = await this.request('POST', `/group/invite/${groupId}`, invitationData);
        return result.data;
    }

    async addGroupFunds(groupId, amount, currency = 'USD') {
        const result = await this.request('POST', `/group/addFunds/${groupId}`, {
            amount,
            currency
        });
        return result.data;
    }

    async getGroupAnalytics(groupId) {
        const result = await this.request('GET', `/group/analytics/${groupId}`);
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
        // No token in the URL: the browser sends the HttpOnly auth cookie with the handshake
        const scheme = window.location.protocol === 'https:' ? 'wss' : 'ws';
        const wsUrl = `${scheme}://${window.location.host}/ws`;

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
        const result = await this.request('GET', '/support/getUserTickets', params);
        return result.data.tickets;
    }

    async getSupportTicket(ticketId) {
        const result = await this.request('GET', `/support/getTicket/${ticketId}`);
        return result.data.ticket;
    }

    async createSupportTicket(ticketData) {
        const result = await this.request('POST', '/support/createTicket', ticketData, {
            headers: {
                'Content-Type': 'multipart/form-data'
            }
        });
        return result.data.ticket;
    }

    async addSupportTicketMessage(ticketId, messageData) {
        const result = await this.request('POST', `/support/addMessage/${ticketId}`, messageData);
        return result.data.message;
    }

    async updateSupportTicketStatus(ticketId, status) {
        const result = await this.request('PUT', `/support/updateTicketStatus/${ticketId}`, { status });
        return result.data.ticket;
    }

    async rateSupportTicket(ticketId, ratingData) {
        const result = await this.request('POST', `/support/submitFeedback/${ticketId}`, ratingData);
        return result.data;
    }

    async getSupportCategories() {
        const result = await this.request('GET', '/support/getCategories');
        return result.data.categories;
    }

    async searchKnowledgeBase(query) {
        const result = await this.request('GET', '/support/getKnowledgeBase', { search: query });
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
        // The token is not readable from script, so the signed-in hint is the stored user profile.
        // The server still decides: a 401 logs the user out.
        return !!localStorage.getItem('user_data');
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

// CommonJS export for the Jest suite. Browsers have no module object, so this does nothing there.
if (typeof module !== 'undefined' && module.exports) {
    module.exports = TPTApiClient;
}
