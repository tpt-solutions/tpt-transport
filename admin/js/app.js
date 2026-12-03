// Escape text before it goes into HTML or an attribute. Driver and vehicle fields are user-entered.
function escapeHtml(value) {
    return String(value ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
}
const escapeAttr = escapeHtml;

/**
 * TPT Transport Admin Panel
 * Main application logic and user interface management
 */

class TPTAdminApp {
    constructor() {
        this.currentUser = null;
        this.currentPage = 'dashboard';
        this.currentFilters = {};
        this.currentPagination = { page: 1, limit: 25 };
        this.charts = {};
        this.notifications = [];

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

            // Check if admin is authenticated
            if (apiClient.isAuthenticated()) {
                await this.loadUserData();
                this.showApp();
            } else {
                this.showLogin();
            }

            // Setup event listeners
            this.setupEventListeners();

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
        document.querySelectorAll('.nav-item').forEach(item => {
            item.addEventListener('click', (e) => this.navigateToPage(e.currentTarget.dataset.page));
        });

        // Sidebar toggle
        document.getElementById('sidebar-toggle').addEventListener('click', () => this.toggleSidebar());

        // User menu
        document.getElementById('user-menu-btn').addEventListener('click', () => this.toggleUserMenu());

        // Search
        document.getElementById('global-search').addEventListener('input', (e) => this.handleGlobalSearch(e.target.value));
        document.getElementById('global-search').addEventListener('keypress', (e) => {
            if (e.key === 'Enter') {
                this.handleGlobalSearch(e.target.value);
            }
        });

        // Filters
        this.setupFilterListeners();

        // Pagination
        document.getElementById('prev-page').addEventListener('click', () => this.changePage(-1));
        document.getElementById('next-page').addEventListener('click', () => this.changePage(1));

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
     * Setup filter listeners
     */
    setupFilterListeners() {
        // User filters
        document.getElementById('user-status-filter')?.addEventListener('change', () => this.applyFilters());
        document.getElementById('user-role-filter')?.addEventListener('change', () => this.applyFilters());
        document.getElementById('user-search')?.addEventListener('input', (e) => this.debouncedSearch(e.target.value));

        // Trip filters
        document.getElementById('trip-status-filter')?.addEventListener('change', () => this.applyFilters());
        document.getElementById('trip-date-filter')?.addEventListener('change', () => this.applyFilters());
        document.getElementById('trip-search')?.addEventListener('input', (e) => this.debouncedSearch(e.target.value));
    }

    /**
     * Debounced search function
     */
    debouncedSearch(query) {
        clearTimeout(this.searchTimeout);
        this.searchTimeout = setTimeout(() => {
            this.currentFilters.search = query;
            this.applyFilters();
        }, 300);
    }

    /**
     * Load user data
     */
    async loadUserData() {
        try {
            this.currentUser = apiClient.getStoredUser();

            if (!this.currentUser) {
                this.currentUser = await apiClient.getCurrentUser();
                apiClient.setStoredUser(this.currentUser);
            }

            this.updateUserInterface();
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
            // Load dashboard data
            await this.loadDashboardData();

            // Load notifications
            await this.loadNotifications();

        } catch (error) {
            console.error('Failed to load initial data:', error);
        }
    }

    /**
     * Update user interface with current user data
     */
    updateUserInterface() {
        if (!this.currentUser) return;

        // Update user menu
        const userInitials = this.getUserInitials(this.currentUser);
        document.getElementById('user-avatar').textContent = userInitials;
        document.getElementById('user-name').textContent = this.currentUser.name || 'Admin';
    }

    /**
     * Get user initials
     */
    getUserInitials(user) {
        if (!user) return 'A';
        const name = user.name || user.email || 'Admin';
        const parts = name.split(' ');
        if (parts.length >= 2) {
            return (parts[0].charAt(0) + parts[1].charAt(0)).toUpperCase();
        }
        return name.charAt(0).toUpperCase();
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

        // Update page title
        document.getElementById('page-title').textContent = this.getPageTitle(pageId);

        // Reset pagination
        this.currentPagination.page = 1;

        // Load page-specific data
        this.loadPageData(pageId);

        // Close sidebar on mobile
        if (window.innerWidth < 1024) {
            this.closeSidebar();
        }
    }

    /**
     * Get page title
     */
    getPageTitle(pageId) {
        const titles = {
            dashboard: 'Dashboard',
            users: 'Users',
            drivers: 'Drivers',
            groups: 'Groups',
            roles: 'Roles & Permissions',
            trips: 'Trips',
            routes: 'Routes',
            providers: 'Providers',
            schemes: 'Fare Schemes',
            payments: 'Payments',
            transactions: 'Transactions',
            analytics: 'Analytics',
            settings: 'System Settings',
            logs: 'System Logs',
            backup: 'Backup & Restore',
            'support-dashboard': 'Support Dashboard',
            'support-tickets': 'Support Tickets',
            'support-agents': 'Support Agents',
            'support-kb': 'Knowledge Base',
            'support-analytics': 'Support Analytics'
        };
        return titles[pageId] || 'Admin Panel';
    }

    /**
     * Load page-specific data
     */
    async loadPageData(pageId) {
        this.currentPage = pageId;

        switch (pageId) {
            case 'dashboard':
                await this.loadDashboardData();
                break;
            case 'users':
                await this.loadUsers();
                break;
            case 'drivers':
                await this.loadDrivers();
                break;
            case 'providers':
                await this.loadProviders();
                break;
            case 'roles':
                await this.loadRoles();
                break;
            case 'cities':
                await this.loadCities();
                break;
            case 'analytics':
                await this.loadAnalytics();
                break;
            case 'groups':
                await this.loadGroups();
                break;
            case 'backup':
                await this.loadBackup();
                break;
            case 'payments':
                await this.loadLedger('payments');
                break;
            case 'transactions':
                await this.loadLedger('transactions');
                break;
            case 'trips':
                await this.loadTrips();
                break;
            case 'routes':
                await this.loadRoutes();
                break;
            case 'schemes':
                await this.loadFareSchemes();
                break;
            case 'settings':
                await this.loadSystemSettings();
                break;
            case 'logs':
                await this.loadSystemLogs();
                break;
            case 'support-dashboard':
                await this.loadSupportDashboard();
                break;
            case 'support-tickets':
                await this.loadSupportTickets();
                break;
            case 'support-agents':
                await this.loadSupportAgents();
                break;
            case 'support-kb':
                await this.loadKnowledgeBase();
                break;
            case 'support-analytics':
                await this.loadSupportAnalytics();
                break;
        }
    }

    /**
     * Load dashboard data
     */
    async loadDashboardData() {
        try {
            // Load stats
            const stats = await apiClient.getDashboardStats();
            this.updateDashboardStats(stats);

            // Load charts
            const charts = await apiClient.getDashboardCharts();
            this.updateDashboardCharts(charts);

            // Load recent activity
            const activity = await apiClient.getRecentActivity();
            this.updateRecentActivity(activity);

        } catch (error) {
            console.error('Failed to load dashboard data:', error);
        }
    }

    /**
     * Update dashboard stats
     */
    updateDashboardStats(stats) {
        document.getElementById('total-users').textContent = stats.total_users || 0;
        document.getElementById('active-drivers').textContent = stats.active_drivers || 0;
        document.getElementById('today-trips').textContent = stats.today_trips || 0;
        document.getElementById('today-revenue').textContent = `$${stats.today_revenue?.toFixed(2) || '0.00'}`;
    }

    /**
     * Update dashboard charts
     */
    updateDashboardCharts(charts) {
        // Initialize charts if not already done
        if (!this.charts.trips) {
            this.initializeCharts();
        }

        // Update chart data
        if (this.charts.trips && charts.tripData) {
            this.charts.trips.data.labels = charts.tripData.labels;
            this.charts.trips.data.datasets[0].data = charts.tripData.data;
            this.charts.trips.update();
        }

        if (this.charts.revenue && charts.revenueData) {
            this.charts.revenue.data.labels = charts.revenueData.labels;
            this.charts.revenue.data.datasets[0].data = charts.revenueData.data;
            this.charts.revenue.update();
        }
    }

    /**
     * Initialize charts
     */
    initializeCharts() {
        const tripsCtx = document.getElementById('trips-chart');
        const revenueCtx = document.getElementById('revenue-chart');

        if (tripsCtx) {
            this.charts.trips = new Chart(tripsCtx, {
                type: 'line',
                data: {
                    labels: [],
                    datasets: [{
                        label: 'Trips',
                        data: [],
                        borderColor: '#1976D2',
                        backgroundColor: 'rgba(25, 118, 210, 0.1)',
                        tension: 0.4
                    }]
                },
                options: {
                    responsive: true,
                    maintainAspectRatio: false,
                    scales: {
                        y: {
                            beginAtZero: true
                        }
                    }
                }
            });
        }

        if (revenueCtx) {
            this.charts.revenue = new Chart(revenueCtx, {
                type: 'bar',
                data: {
                    labels: [],
                    datasets: [{
                        label: 'Revenue ($)',
                        data: [],
                        backgroundColor: '#4CAF50',
                        borderColor: '#388E3C',
                        borderWidth: 1
                    }]
                },
                options: {
                    responsive: true,
                    maintainAspectRatio: false,
                    scales: {
                        y: {
                            beginAtZero: true
                        }
                    }
                }
            });
        }
    }

    /**
     * Update recent activity
     */
    updateRecentActivity(activity) {
        const activityFeed = document.getElementById('activity-feed');
        activityFeed.innerHTML = '';

        if (!activity || activity.length === 0) {
            activityFeed.innerHTML = '<p>No recent activity</p>';
            return;
        }

        activity.forEach(item => {
            const activityElement = document.createElement('div');
            activityElement.className = 'activity-item';

            activityElement.innerHTML = `
                <div class="activity-icon">${this.getActivityIcon(item.type)}</div>
                <div class="activity-content">
                    <div class="activity-text">${item.description}</div>
                    <div class="activity-time">${this.formatTimeAgo(item.timestamp)}</div>
                </div>
            `;

            activityFeed.appendChild(activityElement);
        });
    }

    /**
     * Get activity icon
     */
    getActivityIcon(type) {
        const icons = {
            user_registered: '👤',
            trip_completed: '🚌',
            payment_received: '💰',
            driver_online: '🚗',
            system_alert: '⚠️'
        };
        return icons[type] || '📝';
    }

    /**
     * Format time ago
     */
    formatTimeAgo(timestamp) {
        const now = new Date();
        const time = new Date(timestamp);
        const diff = now - time;

        const minutes = Math.floor(diff / 60000);
        const hours = Math.floor(diff / 3600000);
        const days = Math.floor(diff / 86400000);

        if (minutes < 1) return 'Just now';
        if (minutes < 60) return `${minutes}m ago`;
        if (hours < 24) return `${hours}h ago`;
        return `${days}d ago`;
    }

    /**
     * Load users
     */
    async loadUsers() {
        try {
            const params = {
                ...this.currentFilters,
                page: this.currentPagination.page,
                limit: this.currentPagination.limit
            };

            const result = await apiClient.getUsers(params);
            this.updateUsersTable(result.users);
            this.updatePagination(result.pagination);

        } catch (error) {
            console.error('Failed to load users:', error);
        }
    }

    /**
     * Update users table
     */
    updateUsersTable(users) {
        const tbody = document.querySelector('#users-table tbody');
        if (!tbody) return;
        tbody.innerHTML = '';

        if (!users || users.length === 0) {
            tbody.innerHTML = '<tr><td colspan="8" class="loading-cell">No users found</td></tr>';
            return;
        }

        users.forEach(user => {
            const row = document.createElement('tr');
            const id = escapeAttr(user.id);
            const statusButton = user.status === 'suspended'
                ? `<button class="btn primary small" data-user-action="reactivate" data-id="${id}">Reactivate</button>`
                : `<button class="btn secondary small" data-user-action="suspend" data-id="${id}">Suspend</button>`;

            row.innerHTML = `
                <td>${escapeHtml(user.id)}</td>
                <td>${escapeHtml(user.first_name)} ${escapeHtml(user.last_name)}</td>
                <td>${escapeHtml(user.email)}</td>
                <td><span class="status-badge ${escapeAttr(user.role)}">${escapeHtml(user.role)}</span></td>
                <td><span class="status-badge ${escapeAttr(user.status)}">${escapeHtml(user.status)}</span></td>
                <td>$${escapeHtml(Number(user.balance || 0).toFixed(2))}</td>
                <td>${user.last_login ? escapeHtml(new Date(user.last_login).toLocaleDateString()) : 'Never'}</td>
                <td class="action-buttons">
                    <button class="btn secondary small" data-user-action="view" data-id="${id}">View</button>
                    ${statusButton}
                </td>
            `;
            tbody.appendChild(row);
        });

        tbody.onclick = (event) => {
            const button = event.target.closest('[data-user-action]');
            if (!button) return;
            this.userAction(button.dataset.userAction, button.dataset.id);
        };
    }

    /**
     * View a user, or suspend or reactivate one. Suspension asks for a reason and ends the user's sessions.
     */
    async userAction(action, userId) {
        try {
            if (action === 'view') {
                return this.viewUser(userId);
            }
            if (action === 'reactivate') {
                await apiClient.reactivateUser(userId);
            } else {
                const reason = (window.prompt('Reason for suspending this account (the user will be signed out):') || '').trim();
                if (!reason) return;
                await apiClient.suspendUser(userId, reason);
            }
            this.showNotification('User updated', 'success');
            await this.loadUsers();
        } catch (error) {
            this.showNotification(error.message || 'Could not update the user', 'error');
        }
    }

    /**
     * Load drivers
     */
    async loadDrivers() {
        try {
            // The shared pager belongs to the users list, so drivers load one page of up to 100
            const status = document.getElementById('driver-status-filter')?.value || 'all';
            const params = { limit: 100 };
            if (status !== 'all') params.status = status;

            const result = await apiClient.getDrivers(params);
            this.updateDriversTable(result.drivers);

        } catch (error) {
            console.error('Failed to load drivers:', error);
        }
    }

    /**
     * Update drivers table
     */
    updateDriversTable(drivers) {
        const tbody = document.querySelector('#drivers-table tbody');
        if (!tbody) return;

        tbody.innerHTML = '';

        if (!drivers || drivers.length === 0) {
            tbody.innerHTML = '<tr><td colspan="7" class="loading-cell">No drivers found</td></tr>';
            return;
        }

        drivers.forEach(driver => {
            const row = document.createElement('tr');
            // Only the actions the status allows. Ids are UUIDs, so they are quoted as strings.
            const actions = {
                pending: `<button class="btn primary small" data-driver-action="approve" data-id="${escapeAttr(driver.id)}">Approve</button>
                          <button class="btn secondary small" data-driver-action="reject" data-id="${escapeAttr(driver.id)}">Reject</button>`,
                approved: `<button class="btn secondary small" data-driver-action="suspend" data-id="${escapeAttr(driver.id)}">Suspend</button>`,
                suspended: `<button class="btn primary small" data-driver-action="approve" data-id="${escapeAttr(driver.id)}">Reinstate</button>`,
                rejected: '',
            }[driver.status] || '';

            row.innerHTML = `
                <td>${escapeHtml(driver.id)}</td>
                <td>${escapeHtml(driver.first_name)} ${escapeHtml(driver.last_name)}</td>
                <td>${escapeHtml(driver.email)}</td>
                <td><span class="status-badge ${escapeAttr(driver.status)}">${escapeHtml(driver.status)}</span></td>
                <td>${escapeHtml(driver.vehicle_make || '')} ${escapeHtml(driver.vehicle_model || '')}</td>
                <td>${escapeHtml(driver.total_trips || 0)}</td>
                <td class="action-buttons">${actions}</td>
            `;
            tbody.appendChild(row);
        });

        // One listener for all rows, so no inline handlers carry data into the page
        tbody.onclick = (event) => {
            const button = event.target.closest('[data-driver-action]');
            if (!button) return;
            this.driverAction(button.dataset.driverAction, button.dataset.id);
        };
    }

    /**
     * Approve, reject or suspend a driver. Reject and suspend ask for a reason.
     */
    async driverAction(action, driverId) {
        try {
            if (action === 'approve') {
                await apiClient.approveDriver(driverId);
            } else {
                const reason = (window.prompt(action === 'reject' ? 'Reason for rejecting this application:' : 'Reason for suspending this driver:') || '').trim();
                if (!reason) return;
                if (action === 'reject') {
                    await apiClient.rejectDriver(driverId, reason);
                } else {
                    await apiClient.suspendDriver(driverId, reason);
                }
            }
            this.showNotification('Driver updated', 'success');
            await this.loadDrivers();
        } catch (error) {
            this.showNotification(error.message || 'Could not update the driver', 'error');
        }
    }

    /**
     * Payments and transactions both read the ledger (admin/transactions). One loader fills either table.
     */
    async loadLedger(page) {
        const tableId = page === 'payments' ? 'payments-table' : 'transactions-table';
        const tbody = document.querySelector(`#${tableId} tbody`);
        if (!tbody) return;
        const type = document.getElementById(`${page}-type-filter`)?.value || 'all';
        const status = document.getElementById(`${page}-status-filter`)?.value || 'all';
        const params = {};
        if (type !== 'all') params.type = type;
        if (status !== 'all') params.status = status;

        try {
            const result = await apiClient.getTransactions(params);
            const rows = result.transactions || [];
            tbody.innerHTML = '';
            if (rows.length === 0) {
                tbody.innerHTML = '<tr><td colspan="7" class="loading-cell">No transactions found</td></tr>';
                return;
            }
            rows.forEach((t) => {
                const amount = `${escapeHtml(t.amount)} ${escapeHtml(t.currency || '')}`;
                const row = document.createElement('tr');
                row.innerHTML = `
                    <td>${escapeHtml(t.id)}</td>
                    <td>${escapeHtml(new Date(t.created_at).toLocaleString())}</td>
                    <td>${escapeHtml(t.user_email || t.user_id)}</td>
                    <td>${escapeHtml(t.type)}</td>
                    <td>${amount}</td>
                    <td>${escapeHtml(t.payment_method || '')}</td>
                    <td><span class="status-badge ${escapeAttr(t.status)}">${escapeHtml(t.status)}</span></td>`;
                tbody.appendChild(row);
            });
        } catch (error) {
            tbody.innerHTML = '<tr><td colspan="7" class="loading-cell">Could not load transactions</td></tr>';
            this.showNotification(error.message || 'Could not load transactions', 'error');
        }
    }

    /**
     * Transport providers: list, and activate or deactivate. Secrets are never sent to the page.
     */
    async loadProviders() {
        const tbody = document.querySelector('#providers-table tbody');
        if (!tbody) return;
        try {
            const result = await apiClient.getProviders({});
            const providers = result.providers || [];
            tbody.innerHTML = '';
            if (providers.length === 0) {
                tbody.innerHTML = '<tr><td colspan="8" class="loading-cell">No providers found</td></tr>';
                return;
            }
            providers.forEach((p) => {
                const row = document.createElement('tr');
                const id = escapeAttr(p.id);
                const toggle = p.is_active
                    ? `<button class="btn secondary small" data-provider-action="deactivate" data-id="${id}">Deactivate</button>`
                    : `<button class="btn primary small" data-provider-action="activate" data-id="${id}">Activate</button>`;
                row.innerHTML = `
                    <td>${escapeHtml(p.code)}</td>
                    <td>${escapeHtml(p.name)}</td>
                    <td>${escapeHtml(p.type || '')}</td>
                    <td>${escapeHtml(p.routes_count ?? 0)}</td>
                    <td>${escapeHtml(p.trips_count ?? 0)}</td>
                    <td>${p.webhook_configured ? 'Configured' : 'Not set'}</td>
                    <td><span class="status-badge ${p.is_active ? 'active' : 'suspended'}">${p.is_active ? 'active' : 'inactive'}</span></td>
                    <td class="action-buttons">${toggle}</td>`;
                tbody.appendChild(row);
            });
            tbody.onclick = async (event) => {
                const button = event.target.closest('[data-provider-action]');
                if (!button) return;
                try {
                    await apiClient.updateProvider(button.dataset.id, { is_active: button.dataset.providerAction === 'activate' });
                    this.showNotification('Provider updated', 'success');
                    await this.loadProviders();
                } catch (error) {
                    this.showNotification(error.message || 'Could not update the provider', 'error');
                }
            };
        } catch (error) {
            tbody.innerHTML = '<tr><td colspan="8" class="loading-cell">Could not load providers</td></tr>';
            this.showNotification(error.message || 'Could not load providers', 'error');
        }
    }

    /**
     * Read-only admin screens: roles, groups and backup. Writes are not offered; the server refuses them.
     */
    async loadRoles() {
        await this.fillReadOnlyTable('#roles-table', 5, async () => {
            const result = await apiClient.request('GET', '/admin/roles');
            return (result.data.roles || []).map((r) => [
                escapeHtml(r.name), escapeHtml(r.description || ''), escapeHtml(r.permissions_count),
                escapeHtml(r.users_count), escapeHtml(r.hierarchy_level ?? '-'),
            ]);
        }, 'No roles found');
    }

    async loadGroups() {
        await this.fillReadOnlyTable('#groups-table', 5, async () => {
            const result = await apiClient.request('GET', '/admin/groups', { limit: 50 });
            return (result.data.groups || []).map((g) => [
                escapeHtml(g.name), escapeHtml(g.type || ''), escapeHtml(g.owner_email || ''),
                escapeHtml(`${g.members_count ?? 0} / ${g.max_members ?? '-'}`),
                escapeHtml(g.is_active ? 'active' : 'inactive'),
            ]);
        }, 'No groups found');
    }

    async loadBackup() {
        await this.fillReadOnlyTable('#backup-table', 4, async () => {
            const result = await apiClient.request('GET', '/admin/backup');
            return (result.data.backups || []).map((b) => [
                escapeHtml(b.name || ''), escapeHtml(b.created_at || ''), escapeHtml(b.size || ''), escapeHtml(b.status || ''),
            ]);
        }, 'No backups are configured');
    }

    /** Fill a read-only table with rows of pre-escaped cells. */
    async fillReadOnlyTable(selector, columns, buildRows, emptyText) {
        const tbody = document.querySelector(`${selector} tbody`);
        if (!tbody) return;
        try {
            const rows = await buildRows();
            tbody.innerHTML = '';
            if (rows.length === 0) {
                tbody.innerHTML = `<tr><td colspan="${columns}" class="loading-cell">${escapeHtml(emptyText)}</td></tr>`;
                return;
            }
            rows.forEach((cells) => {
                const row = document.createElement('tr');
                row.innerHTML = cells.map((c) => `<td>${c}</td>`).join('');
                tbody.appendChild(row);
            });
        } catch (error) {
            tbody.innerHTML = `<tr><td colspan="${columns}" class="loading-cell">Could not load this list</td></tr>`;
            this.showNotification(error.message || 'Could not load this list', 'error');
        }
    }

    /**
     * Add a city from a pasted city file. The server checks it with the same rules as validate-city.php.
     */
    bindCityForm() {
        const addBtn = document.getElementById('add-city-btn');
        const panel = document.getElementById('city-form-panel');
        const form = document.getElementById('city-form');
        if (!addBtn || !panel || !form || form.dataset.bound) return;
        form.dataset.bound = '1';
        addBtn.onclick = () => { panel.hidden = !panel.hidden; };
        document.getElementById('city-form-cancel').onclick = () => { panel.hidden = true; };
        form.addEventListener('submit', async (event) => {
            event.preventDefault();
            let body;
            try {
                body = JSON.parse(document.getElementById('city-json').value);
            } catch (error) {
                this.showNotification('The city file is not valid JSON', 'error');
                return;
            }
            try {
                await apiClient.request('POST', '/admin/cities', body);
                this.showNotification('City added', 'success');
                document.getElementById('city-json').value = '';
                panel.hidden = true;
                await this.loadCities();
            } catch (error) {
                this.showNotification(error.message || 'Could not add the city', 'error');
            }
        });
    }

    /**
     * Cities, read only. Adding cities is done with the starter template and validate-city script.
     */
    async loadCities() {
        const tbody = document.querySelector('#cities-table tbody');
        if (!tbody) return;
        this.bindCityForm();
        const params = { page: this.citiesPage || 1, limit: 25 };
        const search = document.getElementById('city-search')?.value.trim();
        const status = document.getElementById('city-status-filter')?.value;
        if (search) params.search = search;
        if (status && status !== 'all') params.status = status;
        try {
            const result = await apiClient.request('GET', '/admin/cities', params);
            const cities = result.data.cities || [];
            tbody.innerHTML = '';
            if (cities.length === 0) {
                tbody.innerHTML = '<tr><td colspan="9" class="loading-cell">No cities found</td></tr>';
            }
            cities.forEach((c) => {
                const row = document.createElement('tr');
                row.innerHTML = `
                    <td>${escapeHtml(c.id)}</td>
                    <td>${escapeHtml(c.code)}</td>
                    <td>${escapeHtml(c.name)}</td>
                    <td>${escapeHtml(c.country)}</td>
                    <td>${escapeHtml(c.state_province || '')}</td>
                    <td>${escapeHtml(c.population ?? '')}</td>
                    <td>${escapeHtml(c.currency || '')}</td>
                    <td><span class="status-badge ${c.is_active ? 'active' : 'suspended'}">${c.is_active ? 'active' : 'inactive'}</span></td>
                    <td class="action-buttons"><button class="btn secondary small" data-city-action="${c.is_active ? 'deactivate' : 'activate'}" data-id="${escapeAttr(c.id)}">${c.is_active ? 'Deactivate' : 'Activate'}</button></td>`;
                tbody.appendChild(row);
            });
            tbody.onclick = async (event) => {
                const button = event.target.closest('[data-city-action]');
                if (!button) return;
                try {
                    await apiClient.request('PUT', `/admin/cities/${encodeURIComponent(button.dataset.id)}`,
                        { is_active: button.dataset.cityAction === 'activate' });
                    this.showNotification('City updated', 'success');
                    await this.loadCities();
                } catch (error) {
                    this.showNotification(error.message || 'Could not update the city', 'error');
                }
            };
            const p = result.data.pagination;
            this.citiesPage = p.page;
            const info = document.getElementById('cities-page-info');
            if (info) info.textContent = `Page ${p.page} of ${p.total_pages}`;
            const prev = document.getElementById('cities-prev-page');
            const next = document.getElementById('cities-next-page');
            if (prev) prev.disabled = p.page <= 1;
            if (next) next.disabled = p.page >= p.total_pages;
            if (prev) prev.onclick = () => { this.citiesPage = Math.max(1, p.page - 1); this.loadCities(); };
            if (next) next.onclick = () => { this.citiesPage = p.page + 1; this.loadCities(); };
        } catch (error) {
            tbody.innerHTML = '<tr><td colspan="9" class="loading-cell">Could not load cities</td></tr>';
            this.showNotification(error.message || 'Could not load cities', 'error');
        }
    }

    /**
     * Platform overview (read only).
     */
    async loadAnalytics() {
        try {
            const result = await apiClient.request('GET', '/admin/analytics');
            const a = result.data;
            const set = (id, text) => { const el = document.getElementById(id); if (el) el.textContent = text; };
            set('an-users', String(a.users.total));
            set('an-users-new', `${a.users.new} new in 30 days`);
            set('an-trips', String(a.trips.completed));
            set('an-revenue', `$${Number(a.revenue.trip_fares).toFixed(2)}`);
            set('an-providers', String(a.providers.active));
            set('an-drivers', String(a.drivers.applications_pending));
            const routeTbody = document.querySelector('#an-routes-table tbody');
            if (routeTbody) {
                const routes = a.routes_breakdown || [];
                routeTbody.innerHTML = routes.length
                    ? routes.map((r) => `<tr><td>${escapeHtml(r.route_code)} ${escapeHtml(r.name)}</td><td>${escapeHtml(r.provider_code)}</td><td>${escapeHtml(r.trips)}</td><td>$${escapeHtml(Number(r.fares).toFixed(2))}</td></tr>`).join('')
                    : '<tr><td colspan="4" class="loading-cell">No completed trips on routes in the last 30 days</td></tr>';
            }
            const provTbody = document.querySelector('#an-providers-table tbody');
            if (provTbody) {
                const rows = a.providers_breakdown || [];
                provTbody.innerHTML = rows.length
                    ? rows.map((p) => `<tr><td>${escapeHtml(p.name)} (${escapeHtml(p.code)})</td><td>${escapeHtml(p.trips)}</td><td>$${escapeHtml(Number(p.fares).toFixed(2))}</td></tr>`).join('')
                    : '<tr><td colspan="3" class="loading-cell">No providers</td></tr>';
            }
            const tbody = document.querySelector('#an-days-table tbody');
            if (tbody) {
                const days = a.trips_by_day || [];
                tbody.innerHTML = days.length
                    ? days.map((d) => `<tr><td>${escapeHtml(d.day)}</td><td>${escapeHtml(d.trips)}</td><td>$${escapeHtml(Number(d.fares).toFixed(2))}</td></tr>`).join('')
                    : '<tr><td colspan="3" class="loading-cell">No completed trips in the last 14 days</td></tr>';
            }
        } catch (error) {
            this.showNotification(error.message || 'Could not load analytics', 'error');
        }
    }

    /**
     * Load trips
     */
    async loadTrips() {
        try {
            // The shared pager belongs to the users list, so trips show the most recent 100 in the period
            const result = await apiClient.getTrips({ limit: 100 });
            this.updateTripsTable(result.trips);

        } catch (error) {
            console.error('Failed to load trips:', error);
        }
    }

    /**
     * Update trips table
     */
    updateTripsTable(trips) {
        const tbody = document.querySelector('#trips-table tbody');
        if (!tbody) return;
        tbody.innerHTML = '';

        if (!trips || trips.length === 0) {
            tbody.innerHTML = '<tr><td colspan="9" class="loading-cell">No trips found</td></tr>';
            return;
        }

        const personName = (p) => (p ? [p.first_name, p.last_name].filter(Boolean).join(' ') : '');
        trips.forEach(trip => {
            const row = document.createElement('tr');
            row.innerHTML = `
                <td>${escapeHtml(trip.id)}</td>
                <td>${escapeHtml(personName(trip.user) || trip.user?.email || '')}</td>
                <td>${escapeHtml(trip.driver?.name || '')}</td>
                <td>${escapeHtml(trip.route?.name || '')}</td>
                <td><span class="status-badge ${escapeAttr(trip.status)}">${escapeHtml(trip.status)}</span></td>
                <td>$${escapeHtml(Number(trip.fare_amount || 0).toFixed(2))}</td>
                <td>${escapeHtml(trip.start_time ? new Date(trip.start_time).toLocaleString() : '-')}</td>
                <td>${escapeHtml(trip.end_time ? new Date(trip.end_time).toLocaleString() : '-')}</td>
                <td class="action-buttons">
                    <button class="btn secondary small" data-trip-action="view" data-id="${escapeAttr(trip.id)}">View</button>
                </td>
            `;
            tbody.appendChild(row);
        });

        tbody.onclick = (event) => {
            const button = event.target.closest('[data-trip-action="view"]');
            if (button) this.viewTrip(button.dataset.id);
        };
    }

    /**
     * Load routes
     */
    async loadRoutes() {
        try {
            // The shared pager belongs to the users list, so routes show up to 100 at once
            const result = await apiClient.getRoutes({ limit: 100 });
            this.updateRoutesTable(result.routes);

        } catch (error) {
            console.error('Failed to load routes:', error);
        }
    }

    /**
     * Update routes table
     */
    updateRoutesTable(routes) {
        const tbody = document.querySelector('#routes-table tbody');
        if (!tbody) return;
        tbody.innerHTML = '';

        if (!routes || routes.length === 0) {
            tbody.innerHTML = '<tr><td colspan="6" class="loading-cell">No routes found</td></tr>';
            return;
        }

        routes.forEach(route => {
            const row = document.createElement('tr');
            const id = escapeAttr(route.id);
            // Routes are deactivated, not deleted: trips and fares refer to them
            const toggle = route.is_active
                ? `<button class="btn secondary small" data-route-action="deactivate" data-id="${id}">Deactivate</button>`
                : `<button class="btn primary small" data-route-action="activate" data-id="${id}">Activate</button>`;

            row.innerHTML = `
                <td>${escapeHtml(route.provider?.code || '')} ${escapeHtml(route.route_code || '')}</td>
                <td>${escapeHtml(route.name)}</td>
                <td>${escapeHtml(route.start_location)}</td>
                <td>${escapeHtml(route.end_location)}</td>
                <td>${escapeHtml(route.distance_km ?? '-')} km</td>
                <td><span class="status-badge ${route.is_active ? 'active' : 'suspended'}">${route.is_active ? 'active' : 'inactive'}</span></td>
                <td class="action-buttons">${toggle}</td>
            `;
            tbody.appendChild(row);
        });

        tbody.onclick = (event) => {
            const button = event.target.closest('[data-route-action]');
            if (!button) return;
            this.routeAction(button.dataset.routeAction, button.dataset.id);
        };
    }

    /**
     * Activate or deactivate a route.
     */
    async routeAction(action, routeId) {
        try {
            await apiClient.updateRoute(routeId, { is_active: action === 'activate' });
            this.showNotification(action === 'activate' ? 'Route activated' : 'Route deactivated', 'success');
            await this.loadRoutes();
        } catch (error) {
            this.showNotification(error.message || 'Could not update the route', 'error');
        }
    }

    /**
     * Load fare schemes
     */
    async loadFareSchemes() {
        const tbody = document.querySelector('#schemes-table tbody');
        if (!tbody) return;
        try {
            // The shared pager belongs to the users list, so schemes show the most recent 200
            const result = await apiClient.getFareSchemes({});
            this.updateFareSchemesTable(result.schemes || []);
        } catch (error) {
            tbody.innerHTML = '<tr><td colspan="6" class="loading-cell">Could not load fare schemes</td></tr>';
            this.showNotification(error.message || 'Could not load fare schemes', 'error');
        }
    }

    /**
     * Fare schemes: list, and activate or deactivate. Rules are not edited here.
     */
    updateFareSchemesTable(schemes) {
        const tbody = document.querySelector('#schemes-table tbody');
        if (!tbody) return;
        tbody.innerHTML = '';

        if (!schemes || schemes.length === 0) {
            tbody.innerHTML = '<tr><td colspan="6" class="loading-cell">No fare schemes found</td></tr>';
            return;
        }

        const date = (v) => (v ? new Date(v).toLocaleDateString() : 'open');
        schemes.forEach(scheme => {
            const row = document.createElement('tr');
            const id = escapeAttr(scheme.id);
            const toggle = scheme.is_active
                ? `<button class="btn secondary small" data-scheme-action="deactivate" data-id="${id}">Deactivate</button>`
                : `<button class="btn primary small" data-scheme-action="activate" data-id="${id}">Activate</button>`;
            row.innerHTML = `
                <td>${escapeHtml(scheme.name)}</td>
                <td>${escapeHtml(scheme.scope || '')}</td>
                <td>${escapeHtml(date(scheme.valid_from))} to ${escapeHtml(date(scheme.valid_until))}</td>
                <td>${escapeHtml(scheme.rules_count ?? 0)}</td>
                <td><span class="status-badge ${scheme.is_active ? 'active' : 'suspended'}">${scheme.is_active ? 'active' : 'inactive'}</span></td>
                <td class="action-buttons">${toggle}</td>`;
            tbody.appendChild(row);
        });

        tbody.onclick = async (event) => {
            const button = event.target.closest('[data-scheme-action]');
            if (!button) return;
            try {
                await apiClient.updateFareScheme(button.dataset.id, { is_active: button.dataset.schemeAction === 'activate' });
                this.showNotification('Fare scheme updated', 'success');
                await this.loadFareSchemes();
            } catch (error) {
                this.showNotification(error.message || 'Could not update the scheme', 'error');
            }
        };
    }

    /**
     * Load system settings
     */
    async loadSystemSettings() {
        const tbody = document.querySelector('#settings-table tbody');
        if (!tbody) return;
        try {
            const settings = await apiClient.getSystemSettings();
            this.updateSystemSettingsForm(settings);
        } catch (error) {
            tbody.innerHTML = '<tr><td colspan="2" class="loading-cell">Could not load settings</td></tr>';
            this.showNotification(error.message || 'Could not load settings', 'error');
        }
    }

    /**
     * Show each configured or missing setting as a row. Values are shown only where they are not secret.
     */
    updateSystemSettingsForm(settings) {
        const tbody = document.querySelector('#settings-table tbody');
        if (!tbody) return;
        const label = (key) => key.replace(/_/g, ' ');
        const show = (value) => (typeof value === 'boolean' ? (value ? 'yes' : 'no') : String(value));
        const rows = [];
        Object.entries(settings || {}).forEach(([section, values]) => {
            Object.entries(values || {}).forEach(([key, value]) => {
                rows.push(`<tr><td>${escapeHtml(section)}: ${escapeHtml(label(key))}</td><td>${escapeHtml(show(value))}</td></tr>`);
            });
        });
        tbody.innerHTML = rows.length
            ? rows.join('')
            : '<tr><td colspan="2" class="loading-cell">No settings to show</td></tr>';
    }

    /**
     * Load system logs
     */
    async loadSystemLogs() {
        const tbody = document.querySelector('#logs-table tbody');
        if (!tbody) return;
        try {
            // The audit trail is what the database holds; system logs are in the server log
            const params = { limit: 100 };
            const severity = document.getElementById('log-severity-filter')?.value || 'all';
            if (severity !== 'all') params.severity = severity;
            const source = document.getElementById('log-source-filter')?.value || 'audit';
            if (source === 'compliance') params.source = 'compliance';
            const result = await apiClient.getAuditLogs(params);
            this.updateLogsTable((result.logs || []).map((a) => ({
                timestamp: a.created_at,
                level: a.severity,
                category: a.event_category,
                message: [a.event_type, a.action, a.resource_type].filter(Boolean).join(' · '),
                user: a.user_email || null,
            })));
        } catch (error) {
            tbody.innerHTML = '<tr><td colspan="5" class="loading-cell">Could not load the audit log</td></tr>';
            this.showNotification(error.message || 'Could not load the audit log', 'error');
        }
    }

    /**
     * Audit log rows. Every field is escaped: event names and user text come from the database.
     */
    updateLogsTable(logs) {
        const tbody = document.querySelector('#logs-table tbody');
        if (!tbody) return;
        tbody.innerHTML = '';

        if (!logs || logs.length === 0) {
            tbody.innerHTML = '<tr><td colspan="5" class="loading-cell">No log entries found</td></tr>';
            return;
        }

        logs.forEach(log => {
            const row = document.createElement('tr');
            row.innerHTML = `
                <td>${escapeHtml(log.timestamp ? new Date(log.timestamp).toLocaleString() : '')}</td>
                <td><span class="log-level ${escapeAttr(log.level)}">${escapeHtml(log.level)}</span></td>
                <td>${escapeHtml(log.category || '')}</td>
                <td>${escapeHtml(log.message || '')}</td>
                <td>${escapeHtml(log.user || 'System')}</td>`;
            tbody.appendChild(row);
        });
    }

    /**
     * Update pagination
     */
    updatePagination(pagination) {
        if (!pagination) return;

        const pageInfo = document.getElementById('page-info');
        const prevBtn = document.getElementById('prev-page');
        const nextBtn = document.getElementById('next-page');

        pageInfo.textContent = `Page ${pagination.page} of ${pagination.total_pages}`;
        prevBtn.disabled = pagination.page <= 1;
        nextBtn.disabled = pagination.page >= pagination.total_pages;

        this.currentPagination = {
            page: pagination.page,
            limit: pagination.limit,
            total: pagination.total,
            total_pages: pagination.total_pages
        };
    }

    /**
     * Change page
     */
    changePage(delta) {
        const newPage = this.currentPagination.page + delta;
        if (newPage >= 1 && newPage <= this.currentPagination.total_pages) {
            this.currentPagination.page = newPage;
            this.loadPageData(this.currentPage);
        }
    }

    /**
     * Apply filters
     */
    applyFilters() {
        // Collect filter values
        this.currentFilters = {};

        // Get filter values based on current page
        switch (this.currentPage) {
            case 'users':
                this.currentFilters.status = document.getElementById('user-status-filter')?.value;
                this.currentFilters.role = document.getElementById('user-role-filter')?.value;
                break;
            case 'trips':
                this.currentFilters.status = document.getElementById('trip-status-filter')?.value;
                this.currentFilters.date = document.getElementById('trip-date-filter')?.value;
                break;
        }

        // Reset to first page when filters change
        this.currentPagination.page = 1;

        // Reload data
        this.loadPageData(this.currentPage);
    }

    /**
     * Handle global search
     */
    handleGlobalSearch(query) {
        this.currentFilters.search = query;
        this.currentPagination.page = 1;
        this.loadPageData(this.currentPage);
    }

    /**
     * Load notifications
     */
    async loadNotifications() {
        try {
            const result = await apiClient.getNotifications({ limit: 10 });
            this.notifications = result.notifications;
            this.updateNotificationBadge();

        } catch (error) {
            console.error('Failed to load notifications:', error);
        }
    }

    /**
     * Update notification badge
     */
    updateNotificationBadge() {
        const badge = document.getElementById('notification-count');
        const unreadCount = this.notifications.filter(n => !n.read).length;

        if (unreadCount > 0) {
            badge.textContent = unreadCount > 99 ? '99+' : unreadCount;
            badge.style.display = 'inline';
        } else {
            badge.style.display = 'none';
        }
    }

    /**
     * Toggle sidebar
     */
    toggleSidebar() {
        const sidebar = document.getElementById('sidebar');
        sidebar.classList.toggle('open');
    }

    /**
     * Close sidebar
     */
    closeSidebar() {
        const sidebar = document.getElementById('sidebar');
        sidebar.classList.remove('open');
    }

    /**
     * Toggle user menu
     */
    toggleUserMenu() {
        const dropdown = document.getElementById('user-dropdown');
        dropdown.style.display = dropdown.style.display === 'block' ? 'none' : 'block';
    }

    /**
     * Close all modals
     */
    closeAllModals() {
        document.querySelectorAll('.modal').forEach(modal => {
            modal.classList.remove('show');
        });
    }

    /**
     * Show loading screen
     */
    showLoading() {
        document.getElementById('loading-screen').style.display = 'flex';
        document.getElementById('app').style.display = 'none';
    }

    /**
     * Hide loading screen
     */
    hideLoading() {
        document.getElementById('loading-screen').style.display = 'none';
        document.getElementById('app').style.display = 'block';
    }

    /**
     * Show app
     */
    showApp() {
        document.getElementById('loading-screen').style.display = 'none';
        document.getElementById('app').style.display = 'block';
    }

    /**
     * Show login screen
     */
    showLogin() {
        document.getElementById('loading-screen').style.display = 'none';
        document.getElementById('login-screen').style.display = 'flex';
        document.getElementById('app').style.display = 'none';
    }

    /**
     * Show error
     */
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
     * Show notification
     */
    showNotification(message, type = 'info') {
        const notification = document.createElement('div');
        notification.className = `in-app-notification ${type}`;
        notification.innerHTML = `
            <div class="notification-content">
                <div class="notification-title">${message}</div>
            </div>
            <button class="notification-close" onclick="this.parentElement.remove()">×</button>
        `;

        const container = document.getElementById('notification-container');
        container.appendChild(notification);

        setTimeout(() => {
            if (notification.parentElement) {
                notification.remove();
            }
        }, 5000);
    }

    /**
     * Handle keyboard shortcuts
     */
    handleKeyboard(e) {
        // Escape key closes modals and dropdowns
        if (e.key === 'Escape') {
            this.closeAllModals();
            document.getElementById('user-dropdown').style.display = 'none';
        }

        // Ctrl/Cmd + K focuses search
        if ((e.ctrlKey || e.metaKey) && e.key === 'k') {
            e.preventDefault();
            document.getElementById('global-search').focus();
        }
    }

    /**
     * Logout
     */
    logout() {
        apiClient.logout();
    }

    /**
     * View user details
     */
    async viewUser(userId) {
        try {
            const user = await apiClient.getUser(userId);
            this.showUserModal(user);
        } catch (error) {
            console.error('Failed to load user:', error);
            this.showNotification('Failed to load user details', 'error');
        }
    }

    /**
     * Show user modal
     */
    showUserModal(user) {
        const modal = document.getElementById('user-modal');
        const content = document.getElementById('user-details-content');

        content.innerHTML = `
            <div class="user-details">
                <div class="detail-row">
                    <label>ID:</label>
                    <span>${user.id}</span>
                </div>
                <div class="detail-row">
                    <label>Name:</label>
                    <span>${user.first_name} ${user.last_name}</span>
                </div>
                <div class="detail-row">
                    <label>Email:</label>
                    <span>${user.email}</span>
                </div>
                <div class="detail-row">
                    <label>Role:</label>
                    <span>${user.role}</span>
                </div>
                <div class="detail-row">
                    <label>Status:</label>
                    <span>${user.status}</span>
                </div>
                <div class="detail-row">
                    <label>Balance:</label>
                    <span>$${user.balance?.toFixed(2) || '0.00'}</span>
                </div>
                <div class="detail-row">
                    <label>Created:</label>
                    <span>${new Date(user.created_at).toLocaleString()}</span>
                </div>
                <div class="detail-row">
                    <label>Last Login:</label>
                    <span>${user.last_login ? new Date(user.last_login).toLocaleString() : 'Never'}</span>
                </div>
            </div>
        `;

        modal.classList.add('show');
    }

    /**
     * View trip details
     */
    async viewTrip(tripId) {
        try {
            const trip = await apiClient.getTrip(tripId);
            this.showTripModal(trip);
        } catch (error) {
            console.error('Failed to load trip:', error);
            this.showNotification('Failed to load trip details', 'error');
        }
    }

    /**
     * Show trip modal
     */
    showTripModal(trip) {
        const modal = document.getElementById('trip-modal');
        const content = document.getElementById('trip-details-content');

        content.innerHTML = `
            <div class="trip-details">
                <div class="detail-row">
                    <label>Trip ID:</label>
                    <span>${trip.id}</span>
                </div>
                <div class="detail-row">
                    <label>User:</label>
                    <span>${trip.user?.first_name} ${trip.user?.last_name}</span>
                </div>
                <div class="detail-row">
                    <label>Driver:</label>
                    <span>${trip.driver?.first_name} ${trip.driver?.last_name}</span>
                </div>
                <div class="detail-row">
                    <label>Route:</label>
                    <span>${trip.route?.name}</span>
                </div>
                <div class="detail-row">
                    <label>Status:</label>
                    <span>${trip.status}</span>
                </div>
                <div class="detail-row">
                    <label>Fare:</label>
                    <span>$${trip.fare_amount?.toFixed(2) || '0.00'}</span>
                </div>
                <div class="detail-row">
                    <label>Start Time:</label>
                    <span>${new Date(trip.start_time).toLocaleString()}</span>
                </div>
                <div class="detail-row">
                    <label>End Time:</label>
                    <span>${trip.end_time ? new Date(trip.end_time).toLocaleString() : '-'}</span>
                </div>
            </div>
        `;

        modal.classList.add('show');
    }

    /**
     * Save system settings
     */
    async saveSystemSettings() {
        try {
            const settings = {};

            // Collect form data
            const formElements = document.querySelectorAll('#settings-page input, #settings-page select, #settings-page textarea');
            formElements.forEach(element => {
                if (element.type === 'checkbox') {
                    settings[element.id] = element.checked;
                } else {
                    settings[element.id] = element.value;
                }
            });

            await apiClient.updateSystemSettings(settings);
            this.showNotification('Settings saved successfully!', 'success');

        } catch (error) {
            console.error('Failed to save settings:', error);
            this.showNotification('Failed to save settings', 'error');
        }
    }

    /**
     * Load support dashboard
     */
    async loadSupportDashboard() {
        try {
            // Load support stats
            const stats = await apiClient.getSupportStats();
            this.updateSupportDashboardStats(stats);

            // Load support activity
            const activity = await apiClient.getSupportTickets({ limit: 10 });
            this.updateSupportActivity(activity.tickets);

            // Load agent performance
            const agents = await apiClient.getSupportAgents({ limit: 5 });
            this.updateAgentPerformance(agents.agents);

        } catch (error) {
            console.error('Failed to load support dashboard:', error);
        }
    }

    /**
     * Update support dashboard stats
     */
    updateSupportDashboardStats(stats) {
        document.getElementById('total-support-tickets').textContent = stats.total_tickets || 0;
        document.getElementById('open-support-tickets').textContent = stats.open_tickets || 0;
        document.getElementById('active-support-agents').textContent = stats.active_agents || 0;
        document.getElementById('avg-satisfaction-rate').textContent = `${stats.satisfaction_rate || 0}%`;
    }

    /**
     * Update support activity
     */
    updateSupportActivity(tickets) {
        const activityFeed = document.getElementById('support-activity-feed');
        activityFeed.innerHTML = '';

        if (!tickets || tickets.length === 0) {
            activityFeed.innerHTML = '<p>No recent support activity</p>';
            return;
        }

        tickets.forEach(ticket => {
            const activityElement = document.createElement('div');
            activityElement.className = 'activity-item';

            activityElement.innerHTML = `
                <div class="activity-icon">🎫</div>
                <div class="activity-content">
                    <div class="activity-text">${ticket.subject}</div>
                    <div class="activity-time">${this.formatTimeAgo(ticket.created_at)}</div>
                </div>
            `;

            activityFeed.appendChild(activityElement);
        });
    }

    /**
     * Update agent performance
     */
    updateAgentPerformance(agents) {
        const performanceList = document.getElementById('agent-performance-list');
        performanceList.innerHTML = '';

        if (!agents || agents.length === 0) {
            performanceList.innerHTML = '<p>No agent performance data</p>';
            return;
        }

        agents.forEach(agent => {
            const performanceElement = document.createElement('div');
            performanceElement.className = 'performance-item';

            performanceElement.innerHTML = `
                <div class="agent-name">${agent.first_name} ${agent.last_name}</div>
                <div class="agent-stats">
                    <span class="stat">${agent.current_tickets || 0} tickets</span>
                    <span class="stat">${agent.resolution_rate || 0}% resolved</span>
                </div>
            `;

            performanceList.appendChild(performanceElement);
        });
    }

    /**
     * Load support tickets
     */
    async loadSupportTickets() {
        const tbody = document.querySelector('#support-tickets-table tbody');
        if (!tbody) return;
        try {
            // Support's own list (the support dashboard uses it too). Shows the most recent 50.
            const result = await apiClient.getSupportTickets({ limit: 50 });
            this.updateSupportTicketsTable(result.tickets || []);
        } catch (error) {
            tbody.innerHTML = '<tr><td colspan="10" class="loading-cell">Could not load support tickets</td></tr>';
            this.showNotification(error.message || 'Could not load support tickets', 'error');
        }
    }

    /**
     * Update support tickets table
     */
    /**
     * One support ticket, read only: its details and every message, internal notes marked.
     */
    async loadSupportTicketDetail(ticketId) {
        const panel = document.getElementById('support-ticket-detail');
        if (!panel) return;
        try {
            const result = await apiClient.request('GET', `/admin/support/tickets/${encodeURIComponent(ticketId)}`);
            const t = result.data.ticket;
            const messages = result.data.messages || [];
            const when = (v) => (v ? escapeHtml(new Date(v).toLocaleString()) : '-');
            document.getElementById('std-title').textContent = `${t.ticket_number}: ${t.subject}`;
            document.getElementById('std-meta').innerHTML =
                `${escapeHtml(t.user_name || t.user_email || '')} · ${escapeHtml(t.status)} · ${escapeHtml(t.priority)} · ` +
                `assigned to ${escapeHtml(t.assigned_agent_name || 'nobody')} · opened ${when(t.created_at)}` +
                (t.is_overdue ? ' · <strong>overdue</strong>' : '');
            document.getElementById('std-description').textContent = t.description || '';
            document.getElementById('std-ticket-id').value = t.id;
            const replyForm = document.getElementById('std-reply-form');
            if (replyForm && !replyForm.dataset.bound) {
                replyForm.dataset.bound = '1';
                replyForm.addEventListener('submit', async (event) => {
                    event.preventDefault();
                    const ticketId = document.getElementById('std-ticket-id').value;
                    const text = document.getElementById('std-reply-text').value.trim();
                    if (!text) return;
                    try {
                        await apiClient.request('POST', `/admin/support/tickets/${encodeURIComponent(ticketId)}/messages`, {
                            message: text,
                            is_internal: document.getElementById('std-reply-internal').checked,
                        });
                        document.getElementById('std-reply-text').value = '';
                        document.getElementById('std-reply-internal').checked = false;
                        this.showNotification('Reply sent', 'success');
                        await this.loadSupportTicketDetail(ticketId);
                    } catch (error) {
                        this.showNotification(error.message || 'Could not send the reply', 'error');
                    }
                });
            }
            document.getElementById('std-messages').innerHTML = messages.length
                ? messages.map((m) => `
                    <div class="ticket-message${m.is_internal ? ' internal' : ''}">
                        <div class="ticket-message-head">${escapeHtml(m.author_name || m.author_email || m.author_type || 'unknown')}
                            ${m.is_internal ? '<em>(internal note)</em>' : ''} · ${when(m.created_at)}</div>
                        <div>${escapeHtml(m.message || '')}</div>
                    </div>`).join('')
                : '<p class="hint">No messages.</p>';
            panel.hidden = false;
            panel.scrollIntoView({ behavior: 'smooth', block: 'start' });
        } catch (error) {
            this.showNotification(error.message || 'Could not load the ticket', 'error');
        }
    }

    /**
     * Support tickets, read only. Fields are the ones the support list returns; everything is escaped.
     */
    updateSupportTicketsTable(tickets) {
        const tbody = document.querySelector('#support-tickets-table tbody');
        if (!tbody) return;
        tbody.innerHTML = '';

        if (!tickets || tickets.length === 0) {
            tbody.innerHTML = '<tr><td colspan="10" class="loading-cell">No support tickets found</td></tr>';
            return;
        }

        const day = (v) => (v ? escapeHtml(new Date(v).toLocaleDateString()) : '-');
        tickets.forEach(ticket => {
            const row = document.createElement('tr');
            row.dataset.ticketId = ticket.id;
            row.classList.add('clickable');
            row.innerHTML = `
                <td>${escapeHtml(ticket.ticket_number || ticket.id)}</td>
                <td>${escapeHtml(ticket.subject)}</td>
                <td>${escapeHtml(ticket.user_name || ticket.user_email || '')}</td>
                <td>${escapeHtml(ticket.category_name || '')}</td>
                <td><span class="priority-badge ${escapeAttr(ticket.priority)}">${escapeHtml(ticket.priority)}</span></td>
                <td><span class="status-badge ${escapeAttr(ticket.status)}">${escapeHtml(ticket.status)}</span></td>
                <td>${escapeHtml(ticket.assigned_agent_name || 'Unassigned')}</td>
                <td>${day(ticket.created_at)}</td>
                <td>${day(ticket.last_activity_at)}</td>
                <td class="action-buttons">${ticket.is_overdue ? '<span class="status-badge escalated">overdue</span>' : ''}</td>`;
            tbody.appendChild(row);
        });
        tbody.onclick = (event) => {
            const row = event.target.closest('tr[data-ticket-id]');
            if (row) this.loadSupportTicketDetail(row.dataset.ticketId);
        };
    }

    /**
     * Load support agents
     */
    async loadSupportAgents() {
        const tbody = document.querySelector('#support-agents-table tbody');
        if (!tbody) return;
        try {
            const result = await apiClient.getSupportAgents({});
            this.updateSupportAgentsTable(result.agents || []);
        } catch (error) {
            tbody.innerHTML = '<tr><td colspan="9" class="loading-cell">Could not load support agents</td></tr>';
            this.showNotification(error.message || 'Could not load support agents', 'error');
        }
    }

    /**
     * Update agents overview
     */
    updateAgentsOverview(stats) {
        document.getElementById('total-agents').textContent = stats.total_agents || 0;
        document.getElementById('active-agents').textContent = stats.active_agents || 0;
        document.getElementById('avg-workload').textContent = `${stats.avg_workload || 0}%`;
        document.getElementById('available-capacity').textContent = stats.available_capacity || 0;
    }

    /**
     * Update support agents table
     */
    /**
     * Support agents, read only. Satisfaction is shown only where the platform has recorded it.
     */
    updateSupportAgentsTable(agents) {
        const tbody = document.querySelector('#support-agents-table tbody');
        if (!tbody) return;
        tbody.innerHTML = '';

        if (!agents || agents.length === 0) {
            tbody.innerHTML = '<tr><td colspan="9" class="loading-cell">No support agents found</td></tr>';
            return;
        }

        agents.forEach(agent => {
            const row = document.createElement('tr');
            const rating = agent.satisfaction_rating === null || agent.satisfaction_rating === undefined
                ? 'not measured'
                : `${escapeHtml(agent.satisfaction_rating)} / 5`;
            row.dataset.agentId = agent.id;
            row.classList.add('clickable');
            row.innerHTML = `
                <td>${escapeHtml(agent.id)}</td>
                <td>${escapeHtml(agent.name)}</td>
                <td>${escapeHtml(agent.email || '')}</td>
                <td><span class="status-badge ${agent.is_active ? 'active' : 'suspended'}">${agent.is_active ? 'active' : 'inactive'}</span></td>
                <td>${escapeHtml(agent.current_ticket_count ?? 0)}</td>
                <td>${escapeHtml(agent.max_concurrent_tickets ?? 0)}</td>
                <td>${rating}</td>
                <td>${escapeHtml(agent.total_tickets_handled ?? 0)} handled</td>
                <td class="action-buttons"></td>`;
            tbody.appendChild(row);
        });
        tbody.onclick = (event) => {
            const row = event.target.closest('tr[data-agent-id]');
            if (row) this.loadSupportAgentDetail(row.dataset.agentId);
        };
    }

    /**
     * One support agent, read only: their record and open tickets.
     */
    async loadSupportAgentDetail(agentId) {
        const panel = document.getElementById('support-agent-detail');
        if (!panel) return;
        try {
            const result = await apiClient.request('GET', `/admin/support/agents/${encodeURIComponent(agentId)}`);
            const a = result.data;
            document.getElementById('sad-title').textContent = a.name || a.email || 'Agent';
            document.getElementById('sad-meta').textContent =
                `${a.email || ''} · ${a.is_active ? 'active' : 'inactive'} · ${a.current_ticket_count ?? 0} of ${a.max_concurrent_tickets ?? '-'} tickets · ` +
                `${a.total_tickets_handled ?? 0} handled · satisfaction ${a.satisfaction_rating ?? 'not measured'}`;
            const tickets = a.open_tickets || [];
            document.getElementById('sad-tickets').innerHTML = tickets.length
                ? '<ul>' + tickets.map((t) => `<li>${escapeHtml(t.ticket_number)} · ${escapeHtml(t.subject)} · ${escapeHtml(t.status)} · ${escapeHtml(t.priority)}</li>`).join('') + '</ul>'
                : '<p class="hint">No open tickets.</p>';
            panel.hidden = false;
            panel.scrollIntoView({ behavior: 'smooth', block: 'start' });
        } catch (error) {
            this.showNotification(error.message || 'Could not load the agent', 'error');
        }
    }

    /**
     * Load knowledge base
     */
    async loadKnowledgeBase() {
        try {
            const params = {
                ...this.currentFilters,
                page: this.currentPagination.page,
                limit: this.currentPagination.limit
            };

            const result = await apiClient.getKnowledgeBaseArticles(params);
            this.updateKnowledgeBaseTable(result.articles);
            this.updatePagination(result.pagination);

            // Update overview cards
            this.updateKBOverview(result.stats);

        } catch (error) {
            console.error('Failed to load knowledge base:', error);
        }
    }

    /**
     * Update KB overview
     */
    updateKBOverview(stats) {
        document.getElementById('total-articles').textContent = stats.total_articles || 0;
        document.getElementById('published-articles').textContent = stats.published_articles || 0;
        document.getElementById('draft-articles').textContent = stats.draft_articles || 0;
        document.getElementById('helpful-rate').textContent = `${stats.helpful_rate || 0}%`;
    }

    /**
     * Update knowledge base table
     */
    updateKnowledgeBaseTable(articles) {
        const tbody = document.querySelector('#kb-articles-table tbody');
        tbody.innerHTML = '';

        if (!articles || articles.length === 0) {
            tbody.innerHTML = '<tr><td colspan="9" class="loading-cell">No knowledge base articles found</td></tr>';
            return;
        }

        articles.forEach(article => {
            const row = document.createElement('tr');

            row.innerHTML = `
                <td>${article.id}</td>
                <td>${article.title}</td>
                <td>${article.category}</td>
                <td><span class="status-badge ${article.status}">${article.status}</span></td>
                <td>${article.views || 0}</td>
                <td>${article.helpful_votes || 0}</td>
                <td>${article.author?.first_name} ${article.author?.last_name}</td>
                <td>${new Date(article.last_updated).toLocaleDateString()}</td>
                <td class="action-buttons">
                    <button class="btn secondary small" onclick="adminApp.viewKBArticle(${article.id})">View</button>
                    <button class="btn primary small" onclick="adminApp.editKBArticle(${article.id})">Edit</button>
                </td>
            `;

            tbody.appendChild(row);
        });
    }

    /**
     * Load support analytics
     */
    async loadSupportAnalytics() {
        try {
            const timeframe = document.getElementById('analytics-timeframe')?.value || '30d';
            const analytics = await apiClient.getSupportAnalytics({ timeframe });
            this.updateSupportAnalytics(analytics);
        } catch (error) {
            this.showNotification(error.message || 'Could not load support analytics', 'error');
        }
    }

    /**
     * Support KPIs. A value the data cannot give is shown as "not measured", not as zero.
     * Trends and charts are not drawn yet: the server returns null for them.
     */
    updateSupportAnalytics(analytics) {
        const show = (value, unit) => (value === null || value === undefined ? 'not measured' : `${value}${unit}`);
        document.getElementById('avg-response-time').textContent = show(analytics.avg_response_time, ' min');
        document.getElementById('avg-resolution-time').textContent = show(analytics.avg_resolution_time, ' h');
        document.getElementById('first-contact-resolution').textContent = show(analytics.first_contact_resolution, '%');
        document.getElementById('customer-satisfaction').textContent = show(analytics.customer_satisfaction, '%');
        ['response-time-trend', 'resolution-time-trend', 'fcr-trend', 'csat-trend'].forEach((id) => {
            const el = document.getElementById(id);
            if (el) el.textContent = 'no history yet';
        });
        const sla = document.getElementById('support-sla-line');
        if (sla) {
            sla.textContent = `SLA met: ${show(analytics.sla_compliance, '%')} · Opened: ${analytics.opened} · Resolved: ${analytics.resolved} · Open now: ${analytics.open_now} (overdue: ${analytics.overdue_now})`;
        }
    }

    /**
     * Update trend indicators
     */
    updateTrendIndicators(trends) {
        const trendsMap = {
            'response-time-trend': trends.response_time,
            'resolution-time-trend': trends.resolution_time,
            'fcr-trend': trends.first_contact_resolution,
            'csat-trend': trends.customer_satisfaction
        };

        Object.entries(trendsMap).forEach(([elementId, trend]) => {
            const element = document.getElementById(elementId);
            if (element && trend) {
                element.textContent = trend > 0 ? `↗️ +${trend}%` : trend < 0 ? `↘️ ${trend}%` : '→ 0%';
            }
        });
    }

    /**
     * Update support charts
     */
    updateSupportCharts(charts) {
        // Initialize charts if not already done
        if (!this.charts.ticketVolume) {
            this.initializeSupportCharts();
        }

        // Update chart data
        if (this.charts.ticketVolume && charts.ticketVolume) {
            this.charts.ticketVolume.data.labels = charts.ticketVolume.labels;
            this.charts.ticketVolume.data.datasets[0].data = charts.ticketVolume.data;
            this.charts.ticketVolume.update();
        }

        if (this.charts.agentPerformance && charts.agentPerformance) {
            this.charts.agentPerformance.data.labels = charts.agentPerformance.labels;
            this.charts.agentPerformance.data.datasets[0].data = charts.agentPerformance.data;
            this.charts.agentPerformance.update();
        }

        if (this.charts.statusDistribution && charts.statusDistribution) {
            this.charts.statusDistribution.data.labels = charts.statusDistribution.labels;
            this.charts.statusDistribution.data.datasets[0].data = charts.statusDistribution.data;
            this.charts.statusDistribution.update();
        }

        if (this.charts.peakHours && charts.peakHours) {
            this.charts.peakHours.data.labels = charts.peakHours.labels;
            this.charts.peakHours.data.datasets[0].data = charts.peakHours.data;
            this.charts.peakHours.update();
        }
    }

    /**
     * Initialize support charts
     */
    initializeSupportCharts() {
        // Ticket volume chart
        const ticketVolumeCtx = document.getElementById('ticket-volume-chart');
        if (ticketVolumeCtx) {
            this.charts.ticketVolume = new Chart(ticketVolumeCtx, {
                type: 'line',
                data: {
                    labels: [],
                    datasets: [{
                        label: 'Tickets',
                        data: [],
                        borderColor: '#1976D2',
                        backgroundColor: 'rgba(25, 118, 210, 0.1)',
                        tension: 0.4
                    }]
                },
                options: {
                    responsive: true,
                    maintainAspectRatio: false
                }
            });
        }

        // Agent performance chart
        const agentPerformanceCtx = document.getElementById('agent-performance-chart');
        if (agentPerformanceCtx) {
            this.charts.agentPerformance = new Chart(agentPerformanceCtx, {
                type: 'bar',
                data: {
                    labels: [],
                    datasets: [{
                        label: 'Resolution Rate (%)',
                        data: [],
                        backgroundColor: '#4CAF50'
                    }]
                },
                options: {
                    responsive: true,
                    maintainAspectRatio: false
                }
            });
        }

        // Status distribution chart
        const statusDistributionCtx = document.getElementById('status-distribution-chart');
        if (statusDistributionCtx) {
            this.charts.statusDistribution = new Chart(statusDistributionCtx, {
                type: 'doughnut',
                data: {
                    labels: [],
                    datasets: [{
                        data: [],
                        backgroundColor: ['#FF6384', '#36A2EB', '#FFCE56', '#4BC0C0']
                    }]
                },
                options: {
                    responsive: true,
                    maintainAspectRatio: false
                }
            });
        }

        // Peak hours chart
        const peakHoursCtx = document.getElementById('peak-hours-chart');
        if (peakHoursCtx) {
            this.charts.peakHours = new Chart(peakHoursCtx, {
                type: 'bar',
                data: {
                    labels: [],
                    datasets: [{
                        label: 'Tickets',
                        data: [],
                        backgroundColor: '#FF9800'
                    }]
                },
                options: {
                    responsive: true,
                    maintainAspectRatio: false
                }
            });
        }
    }

    /**
     * View support ticket details
     */
    async viewSupportTicket(ticketId) {
        try {
            const ticket = await apiClient.getSupportTicket(ticketId);
            this.showSupportTicketModal(ticket);
        } catch (error) {
            console.error('Failed to load support ticket:', error);
            this.showNotification('Failed to load ticket details', 'error');
        }
    }

    /**
     * Show support ticket modal
     */
    showSupportTicketModal(ticket) {
        const modal = document.getElementById('support-ticket-modal');
        const content = document.getElementById('support-ticket-details');

        content.innerHTML = `
            <div class="ticket-details">
                <div class="detail-row">
                    <label>Ticket ID:</label>
                    <span>${ticket.id}</span>
                </div>
                <div class="detail-row">
                    <label>Subject:</label>
                    <span>${ticket.subject}</span>
                </div>
                <div class="detail-row">
                    <label>User:</label>
                    <span>${ticket.user?.first_name} ${ticket.user?.last_name}</span>
                </div>
                <div class="detail-row">
                    <label>Category:</label>
                    <span>${ticket.category}</span>
                </div>
                <div class="detail-row">
                    <label>Priority:</label>
                    <span>${ticket.priority}</span>
                </div>
                <div class="detail-row">
                    <label>Status:</label>
                    <span>${ticket.status}</span>
                </div>
                <div class="detail-row">
                    <label>Agent:</label>
                    <span>${ticket.agent?.first_name} ${ticket.agent?.last_name || 'Unassigned'}</span>
                </div>
                <div class="detail-row">
                    <label>Created:</label>
                    <span>${new Date(ticket.created_at).toLocaleString()}</span>
                </div>
                <div class="detail-row">
                    <label>Last Update:</label>
                    <span>${ticket.last_update ? new Date(ticket.last_update).toLocaleString() : '-'}</span>
                </div>
                <div class="detail-row">
                    <label>Description:</label>
                    <span>${ticket.description}</span>
                </div>
            </div>
        `;

        modal.classList.add('show');
    }

    /**
     * View support agent details
     */
    async viewSupportAgent(agentId) {
        try {
            const agent = await apiClient.getSupportAgent(agentId);
            this.showSupportAgentModal(agent);
        } catch (error) {
            console.error('Failed to load support agent:', error);
            this.showNotification('Failed to load agent details', 'error');
        }
    }

    /**
     * Show support agent modal
     */
    showSupportAgentModal(agent) {
        const modal = document.getElementById('support-agent-modal');
        const content = document.getElementById('support-agent-details');

        content.innerHTML = `
            <div class="agent-details">
                <div class="detail-row">
                    <label>ID:</label>
                    <span>${agent.id}</span>
                </div>
                <div class="detail-row">
                    <label>Name:</label>
                    <span>${agent.first_name} ${agent.last_name}</span>
                </div>
                <div class="detail-row">
                    <label>Email:</label>
                    <span>${agent.email}</span>
                </div>
                <div class="detail-row">
                    <label>Status:</label>
                    <span>${agent.status}</span>
                </div>
                <div class="detail-row">
                    <label>Current Tickets:</label>
                    <span>${agent.current_tickets || 0}</span>
                </div>
                <div class="detail-row">
                    <label>Capacity:</label>
                    <span>${agent.capacity || 0}</span>
                </div>
                <div class="detail-row">
                    <label>Performance Score:</label>
                    <span>${agent.performance_score || 0}%</span>
                </div>
                <div class="detail-row">
                    <label>Last Active:</label>
                    <span>${agent.last_active ? new Date(agent.last_active).toLocaleString() : 'Never'}</span>
                </div>
            </div>
        `;

        modal.classList.add('show');
    }

    /**
     * View KB article details
     */
    async viewKBArticle(articleId) {
        try {
            const article = await apiClient.getKnowledgeBaseArticle(articleId);
            this.showKBArticleModal(article);
        } catch (error) {
            console.error('Failed to load KB article:', error);
            this.showNotification('Failed to load article details', 'error');
        }
    }

    /**
     * Show KB article modal
     */
    showKBArticleModal(article) {
        const modal = document.getElementById('kb-article-modal');
        const content = document.getElementById('kb-article-content');

        content.innerHTML = `
            <div class="article-details">
                <div class="detail-row">
                    <label>Title:</label>
                    <span>${article.title}</span>
                </div>
                <div class="detail-row">
                    <label>Category:</label>
                    <span>${article.category}</span>
                </div>
                <div class="detail-row">
                    <label>Status:</label>
                    <span>${article.status}</span>
                </div>
                <div class="detail-row">
                    <label>Views:</label>
                    <span>${article.views || 0}</span>
                </div>
                <div class="detail-row">
                    <label>Helpful Votes:</label>
                    <span>${article.helpful_votes || 0}</span>
                </div>
                <div class="detail-row">
                    <label>Author:</label>
                    <span>${article.author?.first_name} ${article.author?.last_name}</span>
                </div>
                <div class="detail-row">
                    <label>Last Updated:</label>
                    <span>${new Date(article.last_updated).toLocaleString()}</span>
                </div>
                <div class="detail-row">
                    <label>Content:</label>
                    <div class="article-content">${article.content}</div>
                </div>
            </div>
        `;

        modal.classList.add('show');
    }
}

// Global functions for HTML event handlers
function navigateTo(page) {
    if (window.adminApp) window.adminApp.navigateToPage(page);
}

function logout() {
    if (window.adminApp) window.adminApp.logout();
}

function closeUserModal() {
    if (window.adminApp) window.adminApp.closeAllModals();
}

function closeTripModal() {
    if (window.adminApp) window.adminApp.closeAllModals();
}

function closeSupportTicketModal() {
    if (window.adminApp) window.adminApp.closeAllModals();
}

function closeSupportAgentModal() {
    if (window.adminApp) window.adminApp.closeAllModals();
}

function closeKBArticleModal() {
    if (window.adminApp) window.adminApp.closeAllModals();
}

// Initialize app when DOM is loaded
document.addEventListener('DOMContentLoaded', () => {
    window.adminApp = new TPTAdminApp();
});

// Export for use in other modules
window.TPTAdminApp = TPTAdminApp;
