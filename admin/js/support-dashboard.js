// TPT Transport - Support Dashboard JavaScript
// Follows WordPress coding standards and best practices

(function() {
    'use strict';

    // Configuration
    const CONFIG = {
        API_BASE: '/api/v1',
        WS_URL: 'ws://localhost:8080',
        REFRESH_INTERVAL: 30000, // 30 seconds
        MAX_FILE_SIZE: 5 * 1024 * 1024, // 5MB
        ITEMS_PER_PAGE: 25
    };

    // State management
    const state = {
        currentPage: 'dashboard',
        currentUser: null,
        tickets: [],
        agents: [],
        filters: {
            status: 'all',
            priority: 'all',
            category: 'all',
            agent: 'all',
            search: '',
            dateFrom: '',
            dateTo: ''
        },
        pagination: {
            current: 1,
            total: 0,
            perPage: CONFIG.ITEMS_PER_PAGE
        },
        selectedTickets: new Set(),
        isOnline: navigator.onLine
    };

    // DOM elements cache
    const elements = {};

    // Initialize the application
    function init() {
        cacheElements();
        setupEventListeners();
        loadInitialData();
        setupWebSocket();
        setupPeriodicRefresh();
        setupOfflineDetection();

        // Show the app
        document.getElementById('loading-screen').style.display = 'none';
        document.getElementById('app').style.display = 'flex';
    }

    // Cache DOM elements for performance
    function cacheElements() {
        // Main navigation
        elements.sidebar = document.getElementById('sidebar');
        elements.mainContent = document.querySelector('main');
        elements.menuBtn = document.getElementById('menu-btn');

        // Pages
        elements.pages = {
            dashboard: document.getElementById('dashboard-page'),
            tickets: document.getElementById('tickets-page'),
            'my-tickets': document.getElementById('my-tickets-page'),
            queue: document.getElementById('queue-page'),
            analytics: document.getElementById('analytics-page'),
            team: document.getElementById('team-page'),
            knowledge: document.getElementById('knowledge-page'),
            settings: document.getElementById('settings-page')
        };

        // Dashboard elements
        elements.dashboard = {
            metrics: {
                totalTickets: document.getElementById('total-tickets'),
                openTickets: document.getElementById('open-tickets'),
                resolvedTickets: document.getElementById('resolved-tickets'),
                avgSatisfaction: document.getElementById('avg-satisfaction'),
                avgResponseTime: document.getElementById('avg-response-time'),
                urgentTickets: document.getElementById('urgent-tickets')
            },
            charts: {
                volume: document.getElementById('volume-chart'),
                status: document.getElementById('status-chart')
            }
        };

        // Tickets table
        elements.ticketsTable = document.getElementById('tickets-table');
        elements.ticketsTbody = document.getElementById('tickets-tbody');
        elements.selectAll = document.getElementById('select-all');

        // Filters
        elements.filters = {
            status: document.getElementById('status-filter'),
            priority: document.getElementById('priority-filter'),
            category: document.getElementById('category-filter'),
            agent: document.getElementById('agent-filter'),
            search: document.getElementById('search-input'),
            dateFrom: document.getElementById('date-from'),
            dateTo: document.getElementById('date-to')
        };

        // Modals
        elements.modals = {
            ticketDetail: document.getElementById('ticket-detail-modal'),
            bulkActions: document.getElementById('bulk-actions-modal'),
            assign: document.getElementById('assign-modal')
        };
    }

    // Setup event listeners
    function setupEventListeners() {
        // Navigation
        document.querySelectorAll('.nav-item').forEach(item => {
            item.addEventListener('click', handleNavigation);
        });

        // Menu toggle
        elements.menuBtn.addEventListener('click', toggleSidebar);

        // Filters
        Object.values(elements.filters).forEach(filter => {
            if (filter) {
                filter.addEventListener('change', handleFilterChange);
                filter.addEventListener('input', handleFilterChange);
            }
        });

        document.getElementById('apply-filters-btn').addEventListener('click', applyFilters);
        document.getElementById('clear-filters-btn').addEventListener('click', clearFilters);

        // Bulk actions
        elements.selectAll.addEventListener('change', handleSelectAll);
        document.getElementById('bulk-actions-btn').addEventListener('click', showBulkActionsModal);

        // Pagination
        document.getElementById('prev-page').addEventListener('click', () => changePage(-1));
        document.getElementById('next-page').addEventListener('click', () => changePage(1));

        // Modal close handlers
        document.querySelectorAll('.modal-close').forEach(closeBtn => {
            closeBtn.addEventListener('click', closeAllModals);
        });

        // Click outside modal to close
        document.querySelectorAll('.modal').forEach(modal => {
            modal.addEventListener('click', (e) => {
                if (e.target === modal) closeAllModals();
            });
        });

        // Keyboard shortcuts
        document.addEventListener('keydown', handleKeyboardShortcuts);

        // Window resize
        window.addEventListener('resize', handleResize);
    }

    // Navigation handler
    function handleNavigation(e) {
        e.preventDefault();
        const page = e.currentTarget.dataset.page;

        if (page && elements.pages[page]) {
            switchPage(page);
        }
    }

    // Switch between pages
    function switchPage(pageName) {
        // Update navigation
        document.querySelectorAll('.nav-item').forEach(item => {
            item.classList.remove('active');
        });
        document.querySelector(`[data-page="${pageName}"]`).classList.add('active');

        // Hide all pages
        Object.values(elements.pages).forEach(page => {
            if (page) page.classList.remove('active');
        });

        // Show selected page
        if (elements.pages[pageName]) {
            elements.pages[pageName].classList.add('active');
        }

        state.currentPage = pageName;

        // Load page-specific data
        loadPageData(pageName);
    }

    // Load page-specific data
    function loadPageData(pageName) {
        switch (pageName) {
            case 'dashboard':
                loadDashboardData();
                break;
            case 'tickets':
                loadTickets();
                break;
            case 'my-tickets':
                loadMyTickets();
                break;
            case 'queue':
                loadQueue();
                break;
            case 'analytics':
                loadAnalytics();
                break;
            case 'team':
                loadTeam();
                break;
            case 'knowledge':
                loadKnowledgeBase();
                break;
        }
    }

    // Load initial data
    function loadInitialData() {
        Promise.all([
            loadCurrentUser(),
            loadAgents(),
            loadDashboardData()
        ]).catch(error => {
            console.error('Failed to load initial data:', error);
            showError('Failed to load application data. Please refresh the page.');
        });
    }

    // Load current user
    async function loadCurrentUser() {
        try {
            const response = await apiCall('/auth/me');
            state.currentUser = response.data;
            updateUserInfo();
        } catch (error) {
            console.error('Failed to load user:', error);
            // Redirect to login if not authenticated
            window.location.href = '/admin/login.html';
        }
    }

    // Update user info in UI
    function updateUserInfo() {
        if (!state.currentUser) return;

        const { name, role, avatar } = state.currentUser;

        // Update sidebar
        document.getElementById('sidebar-name').textContent = name;
        document.getElementById('sidebar-role').textContent = role;
        document.getElementById('sidebar-initials').textContent = getInitials(name);

        // Update header
        document.getElementById('user-name').textContent = name;
        document.getElementById('user-avatar').textContent = getInitials(name);
    }

    // Load agents list with workload data
    async function loadAgents() {
        try {
            const response = await apiCall('/support/agents');
            state.agents = response.data || [];

            // Load workload data for each agent
            await loadAgentsWorkload();

            updateAgentFilters();
            updateWorkloadVisualization();
        } catch (error) {
            console.error('Failed to load agents:', error);
        }
    }

    // Load detailed workload data for agents
    async function loadAgentsWorkload() {
        try {
            const workloadPromises = state.agents.map(agent =>
                apiCall(`/support/agents/${agent.id}/workload`)
                    .then(response => ({
                        agentId: agent.id,
                        ...response.data
                    }))
                    .catch(error => {
                        console.error(`Failed to load workload for agent ${agent.id}:`, error);
                        return {
                            agentId: agent.id,
                            activeTickets: 0,
                            workload: 0,
                            capacity: 100,
                            performance: {}
                        };
                    })
            );

            const workloadData = await Promise.all(workloadPromises);

            // Merge workload data with agents
            state.agents = state.agents.map(agent => {
                const workload = workloadData.find(w => w.agentId === agent.id);
                return {
                    ...agent,
                    ...workload,
                    workloadPercentage: calculateWorkloadPercentage(workload)
                };
            });

        } catch (error) {
            console.error('Failed to load agents workload:', error);
        }
    }

    // Calculate workload percentage
    function calculateWorkloadPercentage(workload) {
        if (!workload || workload.capacity === 0) return 0;

        // Workload based on active tickets vs capacity
        const ticketLoad = (workload.activeTickets / workload.capacity) * 100;

        // Consider priority tickets (urgent/high = higher weight)
        const priorityMultiplier = workload.priorityTickets ?
            1 + (workload.priorityTickets / workload.activeTickets) * 0.5 : 1;

        return Math.min(ticketLoad * priorityMultiplier, 150); // Cap at 150% for visual purposes
    }

    // Update agent filter options
    function updateAgentFilters() {
        const agentFilter = document.getElementById('agent-filter');
        const assignAgent = document.getElementById('assign-agent');

        // Clear existing options (keep "All Agents" and "Unassigned")
        [agentFilter, assignAgent].forEach(select => {
            if (!select) return;
            const options = select.querySelectorAll('option');
            options.forEach(option => {
                if (option.value !== 'all' && option.value !== 'unassigned') {
                    option.remove();
                }
            });
        });

        // Add agent options
        state.agents.forEach(agent => {
            const option1 = document.createElement('option');
            option1.value = agent.id;
            option1.textContent = agent.name;

            const option2 = option1.cloneNode(true);

            if (agentFilter) agentFilter.appendChild(option1);
            if (assignAgent) assignAgent.appendChild(option2);
        });
    }

    // Load dashboard data
    async function loadDashboardData() {
        try {
            const response = await apiCall('/support/dashboard/metrics');
            updateDashboardMetrics(response.data);
            loadRecentActivity();
            loadUnassignedQueue();
        } catch (error) {
            console.error('Failed to load dashboard data:', error);
        }
    }

    // Update dashboard metrics
    function updateDashboardMetrics(data) {
        const metrics = elements.dashboard.metrics;

        if (metrics.totalTickets) metrics.totalTickets.textContent = data.totalTickets || 0;
        if (metrics.openTickets) metrics.openTickets.textContent = data.openTickets || 0;
        if (metrics.resolvedTickets) metrics.resolvedTickets.textContent = data.resolvedToday || 0;
        if (metrics.avgSatisfaction) metrics.avgSatisfaction.textContent = `${data.avgSatisfaction || 0}%`;
        if (metrics.avgResponseTime) metrics.avgResponseTime.textContent = formatTime(data.avgResponseTime || 0);
        if (metrics.urgentTickets) metrics.urgentTickets.textContent = data.urgentTickets || 0;

        // Update changes
        updateMetricChanges(data.changes || {});
    }

    // Update metric changes
    function updateMetricChanges(changes) {
        const changeElements = {
            total: document.getElementById('total-change'),
            open: document.getElementById('open-change'),
            resolved: document.getElementById('resolved-change'),
            satisfaction: document.getElementById('satisfaction-change'),
            response: document.getElementById('response-change'),
            urgent: document.getElementById('urgent-change')
        };

        Object.keys(changeElements).forEach(key => {
            const element = changeElements[key];
            const change = changes[key];
            if (element && change !== undefined) {
                const isPositive = key === 'satisfaction' || key === 'resolved' ? change > 0 : change < 0;
                element.textContent = formatChange(change);
                element.classList.toggle('positive', isPositive);
                element.classList.toggle('negative', !isPositive);
            }
        });
    }

    // Load tickets with filters
    async function loadTickets() {
        try {
            const params = new URLSearchParams({
                page: state.pagination.current,
                per_page: state.pagination.perPage,
                ...state.filters
            });

            const response = await apiCall(`/support/tickets?${params}`);
            state.tickets = response.data.tickets || [];
            state.pagination.total = response.data.total || 0;

            renderTicketsTable();
            updatePagination();
        } catch (error) {
            console.error('Failed to load tickets:', error);
            showError('Failed to load tickets. Please try again.');
        }
    }

    // Render tickets table
    function renderTicketsTable() {
        const tbody = elements.ticketsTbody;
        tbody.innerHTML = '';

        if (state.tickets.length === 0) {
            const emptyRow = document.createElement('tr');
            emptyRow.innerHTML = `
                <td colspan="11" class="empty-row">
                    <div class="empty-state">
                        <span class="empty-icon">🎫</span>
                        <p>No tickets found matching your criteria</p>
                        <p>Try adjusting your filters or search terms</p>
                    </div>
                </td>
            `;
            tbody.appendChild(emptyRow);
            return;
        }

        state.tickets.forEach(ticket => {
            const row = createTicketRow(ticket);
            tbody.appendChild(row);
        });
    }

    // Create ticket row
    function createTicketRow(ticket) {
        const row = document.createElement('tr');
        row.dataset.ticketId = ticket.id;

        const isSelected = state.selectedTickets.has(ticket.id);
        const priorityClass = getPriorityClass(ticket.priority);
        const statusClass = getStatusClass(ticket.status);

        row.innerHTML = `
            <td>
                <input type="checkbox" class="ticket-checkbox"
                       data-ticket-id="${ticket.id}" ${isSelected ? 'checked' : ''}>
            </td>
            <td>${ticket.id}</td>
            <td>
                <div class="ticket-subject">
                    <a href="#" onclick="openTicketDetail(${ticket.id})" class="ticket-link">
                        ${escapeHtml(ticket.subject)}
                    </a>
                    ${ticket.has_attachments ? '<span class="attachment-icon">📎</span>' : ''}
                </div>
            </td>
            <td>${escapeHtml(ticket.customer_name)}</td>
            <td><span class="status-badge ${statusClass}">${formatStatus(ticket.status)}</span></td>
            <td><span class="priority-badge ${priorityClass}">${formatPriority(ticket.priority)}</span></td>
            <td>${escapeHtml(ticket.category)}</td>
            <td>${ticket.agent_name ? escapeHtml(ticket.agent_name) : '<em>Unassigned</em>'}</td>
            <td>${formatDate(ticket.created_at)}</td>
            <td>${formatDate(ticket.updated_at)}</td>
            <td>
                <div class="action-buttons">
                    <button onclick="openTicketDetail(${ticket.id})" class="btn-icon" title="View Details">
                        👁️
                    </button>
                    <button onclick="assignTicket(${ticket.id})" class="btn-icon" title="Assign">
                        👤
                    </button>
                    <button onclick="updateTicketStatus(${ticket.id})" class="btn-icon" title="Update Status">
                        📝
                    </button>
                </div>
            </td>
        `;

        // Add checkbox event listener
        const checkbox = row.querySelector('.ticket-checkbox');
        checkbox.addEventListener('change', handleTicketSelection);

        return row;
    }

    // Handle ticket selection
    function handleTicketSelection(e) {
        const ticketId = parseInt(e.target.dataset.ticketId);
        if (e.target.checked) {
            state.selectedTickets.add(ticketId);
        } else {
            state.selectedTickets.delete(ticketId);
        }
        updateBulkActionsState();
    }

    // Handle select all
    function handleSelectAll(e) {
        const checkboxes = document.querySelectorAll('.ticket-checkbox');
        checkboxes.forEach(checkbox => {
            checkbox.checked = e.target.checked;
            const ticketId = parseInt(checkbox.dataset.ticketId);
            if (e.target.checked) {
                state.selectedTickets.add(ticketId);
            } else {
                state.selectedTickets.delete(ticketId);
            }
        });
        updateBulkActionsState();
    }

    // Update bulk actions state
    function updateBulkActionsState() {
        const bulkBtn = document.getElementById('bulk-actions-btn');
        const selectedCount = document.getElementById('selected-count');

        if (selectedCount) {
            selectedCount.textContent = `${state.selectedTickets.size} tickets selected`;
        }

        if (bulkBtn) {
            bulkBtn.disabled = state.selectedTickets.size === 0;
        }
    }

    // Filter handling
    function handleFilterChange() {
        // Debounce filter changes
        clearTimeout(state.filterTimeout);
        state.filterTimeout = setTimeout(() => {
            updateFiltersFromUI();
            if (state.currentPage === 'tickets') {
                state.pagination.current = 1;
                loadTickets();
            }
        }, 300);
    }

    function applyFilters() {
        updateFiltersFromUI();
        state.pagination.current = 1;
        loadTickets();
    }

    function clearFilters() {
        // Reset filter inputs
        Object.values(elements.filters).forEach(filter => {
            if (filter) {
                if (filter.type === 'text' || filter.type === 'date') {
                    filter.value = '';
                } else {
                    filter.value = 'all';
                }
            }
        });

        // Reset state
        state.filters = {
            status: 'all',
            priority: 'all',
            category: 'all',
            agent: 'all',
            search: '',
            dateFrom: '',
            dateTo: ''
        };

        state.pagination.current = 1;
        loadTickets();
    }

    function updateFiltersFromUI() {
        state.filters = {
            status: elements.filters.status?.value || 'all',
            priority: elements.filters.priority?.value || 'all',
            category: elements.filters.category?.value || 'all',
            agent: elements.filters.agent?.value || 'all',
            search: elements.filters.search?.value || '',
            dateFrom: elements.filters.dateFrom?.value || '',
            dateTo: elements.filters.dateTo?.value || ''
        };
    }

    // Pagination
    function changePage(direction) {
        const newPage = state.pagination.current + direction;
        if (newPage >= 1 && newPage <= Math.ceil(state.pagination.total / state.pagination.perPage)) {
            state.pagination.current = newPage;
            loadTickets();
        }
    }

    function updatePagination() {
        const totalPages = Math.ceil(state.pagination.total / state.pagination.perPage);
        const current = state.pagination.current;

        document.getElementById('pagination-info').textContent =
            `Showing ${(current - 1) * state.pagination.perPage + 1}-${Math.min(current * state.pagination.perPage, state.pagination.total)} of ${state.pagination.total} tickets`;

        document.getElementById('prev-page').disabled = current === 1;
        document.getElementById('next-page').disabled = current === totalPages;

        renderPageNumbers(totalPages, current);
    }

    function renderPageNumbers(totalPages, current) {
        const container = document.getElementById('page-numbers');
        container.innerHTML = '';

        const maxVisible = 5;
        let start = Math.max(1, current - Math.floor(maxVisible / 2));
        let end = Math.min(totalPages, start + maxVisible - 1);

        if (end - start + 1 < maxVisible) {
            start = Math.max(1, end - maxVisible + 1);
        }

        // Previous button
        if (start > 1) {
            const prevBtn = document.createElement('button');
            prevBtn.textContent = '...';
            prevBtn.disabled = true;
            container.appendChild(prevBtn);
        }

        // Page numbers
        for (let i = start; i <= end; i++) {
            const pageBtn = document.createElement('button');
            pageBtn.textContent = i;
            pageBtn.classList.toggle('active', i === current);
            pageBtn.addEventListener('click', () => {
                state.pagination.current = i;
                loadTickets();
            });
            container.appendChild(pageBtn);
        }

        // Next button
        if (end < totalPages) {
            const nextBtn = document.createElement('button');
            nextBtn.textContent = '...';
            nextBtn.disabled = true;
            container.appendChild(nextBtn);
        }
    }

    // Modal functions
    function showBulkActionsModal() {
        if (state.selectedTickets.size === 0) return;

        elements.modals.bulkActions.style.display = 'block';
        document.body.classList.add('modal-open');
    }

    function closeAllModals() {
        document.querySelectorAll('.modal').forEach(modal => {
            modal.style.display = 'none';
        });
        document.body.classList.remove('modal-open');
    }

    // Utility functions
    function getInitials(name) {
        return name.split(' ').map(n => n[0]).join('').toUpperCase().slice(0, 2);
    }

    function getPriorityClass(priority) {
        const classes = {
            'urgent': 'urgent',
            'high': 'high',
            'medium': 'medium',
            'low': 'low'
        };
        return classes[priority] || 'medium';
    }

    function getStatusClass(status) {
        const classes = {
            'open': 'open',
            'in_progress': 'in-progress',
            'waiting': 'waiting',
            'resolved': 'resolved',
            'closed': 'closed'
        };
        return classes[status] || 'open';
    }

    function formatStatus(status) {
        const labels = {
            'open': 'Open',
            'in_progress': 'In Progress',
            'waiting': 'Waiting',
            'resolved': 'Resolved',
            'closed': 'Closed'
        };
        return labels[status] || status;
    }

    function formatPriority(priority) {
        const labels = {
            'urgent': 'Urgent',
            'high': 'High',
            'medium': 'Medium',
            'low': 'Low'
        };
        return labels[priority] || priority;
    }

    function formatDate(dateString) {
        const date = new Date(dateString);
        return date.toLocaleDateString() + ' ' + date.toLocaleTimeString([], {hour: '2-digit', minute:'2-digit'});
    }

    function formatTime(minutes) {
        if (minutes < 60) return `${minutes}m`;
        const hours = Math.floor(minutes / 60);
        const mins = minutes % 60;
        return `${hours}h ${mins}m`;
    }

    function formatChange(change) {
        const sign = change >= 0 ? '+' : '';
        return `${sign}${change}%`;
    }

    function escapeHtml(text) {
        const div = document.createElement('div');
        div.textContent = text;
        return div.innerHTML;
    }

    function showError(message) {
        // Create error notification
        const errorDiv = document.createElement('div');
        errorDiv.className = 'error-notification';
        errorDiv.innerHTML = `
            <span class="error-icon">⚠️</span>
            <span class="error-message">${message}</span>
            <button onclick="this.parentElement.remove()" class="error-close">×</button>
        `;

        document.body.appendChild(errorDiv);

        // Auto remove after 5 seconds
        setTimeout(() => {
            if (errorDiv.parentElement) {
                errorDiv.remove();
            }
        }, 5000);
    }

    // Support routes the dashboard calls, mapped onto the real /api/supportadmin/{action} routes.
    // Each entry: the dashboard path (match), the real path, a body transform (optional) and an
    // adapter that turns the API response into the { data } shape the dashboard reads.
    // Paths not listed here are sent as before (they 404 until their backend action exists).
    const SUPPORT_ROUTES = [
        // ---- Analytics page (period query is passed through) ----
        {
            match: /^\/support\/analytics\/performance\?(.*)$/,
            method: 'GET',
            path: (m) => `/supportadmin/getAnalyticsPerformance?${m[1]}`,
            adapt: (r) => ({ data: r })
        },
        {
            match: /^\/support\/analytics\/trends\?(.*)$/,
            method: 'GET',
            path: (m) => `/supportadmin/getAnalyticsTrends?${m[1]}`,
            adapt: (r) => ({ data: r })
        },
        {
            match: /^\/support\/analytics\/agent-performance\?(.*)$/,
            method: 'GET',
            path: (m) => `/supportadmin/getAnalyticsAgentPerformance?${m[1]}`,
            adapt: (r) => ({ data: r.agents || [] })
        },
        {
            match: /^\/support\/analytics\/sla-compliance\?(.*)$/,
            method: 'GET',
            path: (m) => `/supportadmin/getAnalyticsSla?${m[1]}`,
            adapt: (r) => ({ data: r })
        },
        {
            match: /^\/support\/analytics\/satisfaction\?(.*)$/,
            method: 'GET',
            path: (m) => `/supportadmin/getAnalyticsSatisfaction?${m[1]}`,
            adapt: (r) => ({ data: r })
        },
        {
            match: /^\/support\/analytics\/export\?(.*)$/,
            method: 'POST',
            path: (m) => `/supportadmin/exportAnalytics?${m[1]}`,
            adapt: (r) => ({ success: true, data: { downloadUrl: r.downloadUrl } })
        },
        {
            match: /^\/support\/analytics\/(performance-log|interaction-log)$/,
            method: 'POST',
            path: (m) => `/supportadmin/recordTelemetry?kind=${m[1] === 'performance-log' ? 'performance' : 'interaction'}`,
            adapt: (r) => ({ data: r })
        },

        // ---- Escalation ----
        {
            match: /^\/support\/escalation\/auto-check$/,
            method: 'GET',
            path: () => '/supportadmin/getRecentEscalations',
            adapt: (r) => ({ data: r.escalations || [] })
        },
        {
            match: /^\/support\/tickets\/([0-9a-fA-F-]{36})\/escalation-history$/,
            method: 'GET',
            path: (m) => `/supportadmin/getTicketEscalations/${m[1]}`,
            adapt: (r) => ({ data: r.history || [] })
        },
        {
            match: /^\/support\/tickets\/escalate$/,
            method: 'POST',
            path: () => '/supportadmin/escalateTicket',
            adapt: (r) => ({ success: true, data: r })
        },

        // ---- Bulk ticket operations (one action, with the field each call sends as its value) ----
        {
            match: /^\/support\/tickets\/bulk-status-update$/,
            method: 'POST',
            path: () => '/supportadmin/bulkUpdateTickets',
            body: (b) => ({ ticket_ids: b.ticket_ids, action: 'status_update', value: b.status }),
            adapt: (r) => ({ success: true, data: r })
        },
        {
            match: /^\/support\/tickets\/bulk-priority-update$/,
            method: 'POST',
            path: () => '/supportadmin/bulkUpdateTickets',
            body: (b) => ({ ticket_ids: b.ticket_ids, action: 'priority_update', value: b.priority }),
            adapt: (r) => ({ success: true, data: r })
        },
        {
            match: /^\/support\/tickets\/bulk-assign$/,
            method: 'POST',
            path: () => '/supportadmin/bulkUpdateTickets',
            body: (b) => {
                // The dashboard sends the support_agents row id; tickets store the agent's user id
                const agent = (state.agents || []).find((a) => a.id === b.agent_id);
                return { ticket_ids: b.ticket_ids, action: 'assign', value: agent ? agent.user_id : b.agent_id };
            },
            adapt: (r) => ({ success: true, data: r })
        },
        {
            match: /^\/support\/tickets\/bulk-unassign$/,
            method: 'POST',
            path: () => '/supportadmin/bulkUpdateTickets',
            body: (b) => ({ ticket_ids: b.ticket_ids, action: 'unassign', value: true }),
            adapt: (r) => ({ success: true, data: r })
        },
        {
            match: /^\/support\/tickets\/bulk-archive$/,
            method: 'POST',
            path: () => '/supportadmin/bulkUpdateTickets',
            body: (b) => ({ ticket_ids: b.ticket_ids, action: 'archive', value: true }),
            adapt: (r) => ({ success: true, data: r })
        },
        {
            match: /^\/support\/tickets\/bulk-tag-update$/,
            method: 'POST',
            path: () => '/supportadmin/bulkUpdateTickets',
            body: (b) => ({ ticket_ids: b.ticket_ids, action: 'tags', value: b.tags || [] }),
            adapt: (r) => ({ success: true, data: r })
        },
        {
            match: /^\/support\/tickets\/bulk-message$/,
            method: 'POST',
            path: () => '/supportadmin/bulkUpdateTickets',
            body: (b) => ({ ticket_ids: b.ticket_ids, action: 'message', value: b.content, is_internal: !!b.is_internal }),
            adapt: (r) => ({ success: true, data: r })
        },
        {
            match: /^\/support\/tickets\/bulk-export$/,
            method: 'POST',
            path: () => '/supportadmin/exportTickets',
            adapt: (r) => ({ success: true, data: { download_url: r.downloadUrl } })
        },
        {
            match: /^\/support\/tickets\/select-by-criteria$/,
            method: 'POST',
            path: () => '/supportadmin/selectTicketsByCriteria',
            adapt: (r) => ({ success: true, data: r })
        },

        // ---- Assignment ----
        {
            match: /^\/support\/queue\/auto-assign$/,
            method: 'POST',
            path: () => '/supportadmin/autoAssign',
            adapt: (r) => ({ success: true, data: r })
        },
        {
            match: /^\/support\/assignment\/priority-rules$/,
            method: 'POST',
            path: () => '/supportadmin/applyPriorityAssignment',
            adapt: (r) => ({ success: true, data: r })
        },

        // ---- Team ----
        {
            match: /^\/support\/team\/stats$/,
            method: 'GET',
            path: () => '/supportadmin/getTeamStats',
            adapt: (r) => ({ data: r })
        },
        {
            match: /^\/support\/team\/members\/([0-9a-fA-F-]{36})$/,
            method: 'GET',
            path: (m) => `/supportadmin/getAgent/${m[1]}`,
            adapt: (r) => ({ data: r.member })
        },
        {
            match: /^\/support\/team\/members\/([0-9a-fA-F-]{36})$/,
            method: 'DELETE',
            path: (m) => `/supportadmin/deactivateAgent/${m[1]}`,
            adapt: (r) => ({ success: true, data: r })
        },
        {
            match: /^\/support\/agents\/([0-9a-fA-F-]{36})\/workload$/,
            method: 'GET',
            path: (m) => `/supportadmin/getAgentWorkload?agent_id=${m[1]}`,
            adapt: (r) => ({ data: (r.agents || [])[0] || {} })
        },
        {
            match: /^\/support\/agents$/,
            path: () => '/supportadmin/getAgents',
            adapt: (r) => ({ data: r.agents || [] })
        },
        {
            match: /^\/support\/team\/members$/,
            method: 'GET',
            path: () => '/supportadmin/getAgents',
            adapt: (r) => ({ data: r.agents || [] })
        },
        {
            match: /^\/support\/knowledge-base$/,
            method: 'GET',
            path: () => '/support/getKnowledgeBase',
            adapt: (r) => ({
                data: (r.articles || []).map((a) => ({
                    ...a,
                    // The table stores content only; the list shows a short summary
                    summary: (a.content || '').slice(0, 200)
                }))
            })
        },
        {
            match: /^\/support\/team\/schedules$/,
            method: 'GET',
            path: () => '/supportadmin/getTeamSchedules',
            adapt: (r) => ({ data: r.schedules || [] })
        },
        {
            match: /^\/support\/sla\/configuration$/,
            method: 'GET',
            path: () => '/supportadmin/getSlaPolicies',
            adapt: (r) => ({ data: { policies: r.policies || [] } })
        },
        {
            match: /^\/support\/sla\/policies\/([^/]+)$/,
            method: 'PUT',
            path: (m) => `/supportadmin/updateSlaPolicy/${m[1]}`,
            adapt: (r) => ({ data: r })
        },
        {
            match: /^\/support\/team\/performance$/,
            method: 'GET',
            path: () => '/supportadmin/getTeamPerformance',
            adapt: (r) => ({ data: r.performance ?? null })
        },
        {
            match: /^\/support\/team\/roles$/,
            method: 'GET',
            path: () => '/supportadmin/getTeamRoles',
            adapt: (r) => ({ data: r.roles || [] })
        },
        {
            match: /^\/support\/queue\/unassigned$/,
            method: 'GET',
            path: () => '/supportadmin/getUnassignedQueue',
            adapt: (r) => ({ data: r.tickets || [] })
        },
        {
            match: /^\/support\/agents\/workload$/,
            method: 'GET',
            path: () => '/supportadmin/getAgentWorkload',
            adapt: (r) => ({ data: r.agents || [] })
        },
        {
            match: /^\/support\/sla\/metrics$/,
            method: 'GET',
            path: () => '/supportadmin/getSlaCompliance',
            adapt: (r) => ({
                data: {
                    overall_compliance: r.overall,
                    first_response_compliance: r.first_response_compliance,
                    resolution_compliance: r.resolution_compliance,
                },
            })
        },
        {
            match: /^\/support\/sla\/trends$/,
            method: 'GET',
            path: () => '/supportadmin/getSlaTrends',
            adapt: (r) => ({ data: r })
        },
        {
            match: /^\/support\/sla\/compliance$/,
            method: 'GET',
            path: () => '/supportadmin/getSlaCompliance',
            adapt: (r) => ({ data: r })
        },
        {
            match: /^\/support\/sla\/breaches$/,
            method: 'GET',
            path: () => '/supportadmin/getSlaBreaches',
            adapt: (r) => ({ data: r.breaches || [] })
        },
        {
            match: /^\/support\/tickets\?(.*)$/,
            path: (m) => `/supportadmin/getAllTickets?${m[1]}`,
            adapt: (r) => ({ data: { tickets: r.tickets || [], total: (r.pagination || {}).total || 0 } })
        },
        {
            match: /^\/support\/tickets\/([0-9a-fA-F-]{36})$/,
            method: 'GET',
            path: (m) => `/supportadmin/getTicket/${m[1]}`,
            adapt: (r) => ({ data: { ...r.ticket, messages: r.messages || [], tags: r.tags || [] } })
        },
        {
            match: /^\/support\/tickets\/([0-9a-fA-F-]{36})\/messages$/,
            method: 'GET',
            path: (m) => `/supportadmin/getTicket/${m[1]}`,
            adapt: (r) => ({ data: r.messages || [] })
        },
        {
            match: /^\/support\/tickets\/([0-9a-fA-F-]{36})\/messages$/,
            method: 'POST',
            path: (m) => `/supportadmin/addMessage/${m[1]}`,
            body: (b) => ({ message: b.content, is_internal: false }),
            adapt: (r) => ({ data: r })
        },
        {
            match: /^\/support\/tickets\/([0-9a-fA-F-]{36})\/priority$/,
            method: 'PUT',
            path: (m) => `/supportadmin/updatePriority/${m[1]}`,
            body: (b) => ({ priority: b.priority }),
            adapt: (r) => ({ data: r })
        },
        {
            match: /^\/support\/tickets\/([0-9a-fA-F-]{36})\/assign$/,
            method: 'POST',
            path: (m) => `/supportadmin/assignTicket/${m[1]}`,
            // The dashboard passes the support_agents row id; the ticket stores the agent's user id
            body: (b) => {
                const agent = (state.agents || []).find((a) => a.id === b.agent_id);
                return { agent_id: agent ? agent.user_id : b.agent_id, reason: b.note };
            },
            adapt: (r) => ({ data: r })
        },
        {
            match: /^\/support\/dashboard\/metrics$/,
            path: () => '/supportadmin/getAnalytics',
            adapt: (r) => {
                const o = r.overall || {};
                const urgent = (r.priorities || []).find((p) => p.priority === 'urgent');
                return {
                    data: {
                        totalTickets: o.total_tickets || 0,
                        openTickets: o.open_tickets || 0,
                        resolvedToday: o.resolved_today || 0,
                        // The API reports hours; the dashboard formats minutes
                        avgResponseTime: Math.round((o.avg_response_time_hours || 0) * 60),
                        urgentTickets: urgent ? urgent.count : 0
                    }
                };
            }
        }
    ];

    function matchSupportRoute(endpoint, method) {
        for (const route of SUPPORT_ROUTES) {
            if (route.method && route.method !== method) continue;
            const m = endpoint.match(route.match);
            if (m) return { route, m };
        }
        return null;
    }

    // API call helper
    async function apiCall(endpoint, options = {}) {
        // Auth is the HttpOnly cookie (credentials: 'include'); X-Requested-With marks a script request
        const defaultOptions = {
            credentials: 'include',
            headers: {
                'Content-Type': 'application/json',
                'X-Requested-With': 'XMLHttpRequest'
            }
        };

        const method = (options.method || 'GET').toUpperCase();
        const mapped = matchSupportRoute(endpoint, method);
        let path = endpoint;
        let callOptions = options;
        if (mapped) {
            path = mapped.route.path(mapped.m);
            if (mapped.route.body && options.body) {
                callOptions = { ...options, body: JSON.stringify(mapped.route.body(JSON.parse(options.body))) };
            }
        }

        const response = await fetch(CONFIG.API_BASE + path, {
            ...defaultOptions,
            ...callOptions,
            headers: {
                ...defaultOptions.headers,
                ...callOptions.headers
            }
        });

        if (!response.ok) {
            throw new Error(`API call failed: ${response.status} ${response.statusText}`);
        }

        const json = await response.json();
        return mapped ? mapped.route.adapt(json) : json;
    }

    // WebSocket setup
    function setupWebSocket() {
        if (!state.isOnline) return;

        try {
            const ws = new WebSocket(CONFIG.WS_URL);

            ws.onopen = () => {
                console.log('WebSocket connected');
                ws.send(JSON.stringify({
                    type: 'subscribe',
                    channels: ['tickets', 'notifications']
                }));
            };

            ws.onmessage = (event) => {
                const data = JSON.parse(event.data);
                handleWebSocketMessage(data);
            };

            ws.onclose = () => {
                console.log('WebSocket disconnected');
                // Reconnect after delay
                setTimeout(setupWebSocket, 5000);
            };

            ws.onerror = (error) => {
                console.error('WebSocket error:', error);
            };

        } catch (error) {
            console.error('Failed to setup WebSocket:', error);
        }
    }

    // Handle WebSocket messages
    function handleWebSocketMessage(data) {
        switch (data.type) {
            case 'ticket_update':
                handleTicketUpdate(data.ticket);
                break;
            case 'new_ticket':
                handleNewTicket(data.ticket);
                break;
            case 'notification':
                handleNotification(data.notification);
                break;
        }
    }

    // Handle ticket updates
    function handleTicketUpdate(ticket) {
        // Update ticket in state
        const index = state.tickets.findIndex(t => t.id === ticket.id);
        if (index !== -1) {
            state.tickets[index] = ticket;
            renderTicketsTable();
        }

        // Update dashboard if on dashboard page
        if (state.currentPage === 'dashboard') {
            loadDashboardData();
        }
    }

    // Handle new ticket
    function handleNewTicket(ticket) {
        // Refresh current view
        if (state.currentPage === 'tickets') {
            loadTickets();
        } else if (state.currentPage === 'queue') {
            loadQueue();
        }

        // Show notification
        showNotification(`New ticket: ${ticket.subject}`, 'info');
    }

    // Handle notifications
    function handleNotification(notification) {
        showNotification(notification.message, notification.type || 'info');
    }

    // Show notification
    function showNotification(message, type = 'info') {
        const notification = document.createElement('div');
        notification.className = `notification ${type}`;
        notification.innerHTML = `
            <span class="notification-icon">${getNotificationIcon(type)}</span>
            <span class="notification-message">${message}</span>
            <button onclick="this.parentElement.remove()" class="notification-close">×</button>
        `;

        document.body.appendChild(notification);

        // Auto remove after 5 seconds
        setTimeout(() => {
            if (notification.parentElement) {
                notification.remove();
            }
        }, 5000);
    }

    function getNotificationIcon(type) {
        const icons = {
            'success': '✅',
            'error': '❌',
            'warning': '⚠️',
            'info': 'ℹ️'
        };
        return icons[type] || 'ℹ️';
    }

    // Periodic refresh
    function setupPeriodicRefresh() {
        setInterval(() => {
            if (state.isOnline && document.visibilityState === 'visible') {
                refreshCurrentView();
            }
        }, CONFIG.REFRESH_INTERVAL);
    }

    function refreshCurrentView() {
        switch (state.currentPage) {
            case 'dashboard':
                loadDashboardData();
                break;
            case 'tickets':
                loadTickets();
                break;
            case 'queue':
                loadQueue();
                break;
        }
    }

    // Offline detection
    function setupOfflineDetection() {
        window.addEventListener('online', () => {
            state.isOnline = true;
            document.getElementById('offline-indicator').style.display = 'none';
            setupWebSocket();
            refreshCurrentView();
        });

        window.addEventListener('offline', () => {
            state.isOnline = false;
            document.getElementById('offline-indicator').style.display = 'flex';
        });
    }

    // Keyboard shortcuts
    function handleKeyboardShortcuts(e) {
        // Ctrl/Cmd + K: Focus search
        if ((e.ctrlKey || e.metaKey) && e.key === 'k') {
            e.preventDefault();
            const searchInput = document.getElementById('search-input');
            if (searchInput) {
                searchInput.focus();
            }
        }

        // Escape: Close modals
        if (e.key === 'Escape') {
            closeAllModals();
        }
    }

    // Handle window resize
    function handleResize() {
        // Close sidebar on mobile when window is resized to desktop
        if (window.innerWidth > 768) {
            elements.sidebar.classList.remove('mobile-open');
        }
    }

    // Toggle sidebar
    function toggleSidebar() {
        elements.sidebar.classList.toggle('mobile-open');
    }

    // Drag and Drop functionality for ticket assignment
    let draggedTicket = null;
    let dragStartTime = 0;

    function initDragAndDrop() {
        // Make tickets draggable
        document.addEventListener('dragstart', handleDragStart);
        document.addEventListener('dragend', handleDragEnd);
        document.addEventListener('dragover', handleDragOver);
        document.addEventListener('drop', handleDrop);

        // Add visual feedback for drag zones
        setupDragZones();
    }

    function handleDragStart(e) {
        if (!e.target.classList.contains('ticket-row') && !e.target.closest('.ticket-row')) return;

        const ticketRow = e.target.classList.contains('ticket-row') ? e.target : e.target.closest('.ticket-row');
        if (!ticketRow) return;

        draggedTicket = {
            id: ticketRow.dataset.ticketId,
            element: ticketRow,
            originalAgent: ticketRow.dataset.agentId
        };

        dragStartTime = Date.now();

        // Add dragging class for visual feedback
        ticketRow.classList.add('dragging');

        // Set drag data
        e.dataTransfer.setData('text/plain', draggedTicket.id);
        e.dataTransfer.effectAllowed = 'move';

        // Create custom drag image
        const dragImage = createDragImage(ticketRow);
        e.dataTransfer.setDragImage(dragImage, 10, 10);
    }

    function handleDragEnd(e) {
        if (!draggedTicket) return;

        // Remove dragging class
        draggedTicket.element.classList.remove('dragging');

        // Reset drag state
        draggedTicket = null;
        dragStartTime = 0;

        // Remove drag zones highlight
        document.querySelectorAll('.drag-zone').forEach(zone => {
            zone.classList.remove('drag-over');
        });
    }

    function handleDragOver(e) {
        e.preventDefault();
        e.dataTransfer.dropEffect = 'move';

        // Highlight drop zones
        const dropZone = e.target.closest('.drag-zone');
        if (dropZone) {
            document.querySelectorAll('.drag-zone').forEach(zone => {
                zone.classList.remove('drag-over');
            });
            dropZone.classList.add('drag-over');
        }
    }

    function handleDrop(e) {
        e.preventDefault();

        if (!draggedTicket) return;

        const dropZone = e.target.closest('.drag-zone');
        if (!dropZone) return;

        const targetAgentId = dropZone.dataset.agentId;
        const ticketId = draggedTicket.id;

        // Don't assign to same agent
        if (targetAgentId === draggedTicket.originalAgent) {
            showNotification('Ticket is already assigned to this agent', 'warning');
            return;
        }

        // Confirm assignment for urgent tickets
        const ticketRow = draggedTicket.element;
        const isUrgent = ticketRow.querySelector('.priority-badge.urgent');

        if (isUrgent && dragStartTime && (Date.now() - dragStartTime) < 1000) {
            // Quick drag on urgent ticket - show confirmation
            if (!confirm('This is an urgent ticket. Are you sure you want to reassign it?')) {
                return;
            }
        }

        // Perform assignment
        assignTicketToAgent(ticketId, targetAgentId, dropZone.dataset.agentName);
    }

    function createDragImage(ticketRow) {
        const dragImage = ticketRow.cloneNode(true);
        dragImage.style.width = '300px';
        dragImage.style.opacity = '0.8';
        dragImage.style.transform = 'rotate(2deg)';
        dragImage.style.position = 'absolute';
        dragImage.style.top = '-1000px';
        document.body.appendChild(dragImage);

        setTimeout(() => document.body.removeChild(dragImage), 0);

        return dragImage;
    }

    function setupDragZones() {
        // Create drag zones for each agent in the team view
        const teamContainer = document.getElementById('team-members-list');
        if (!teamContainer) return;

        // This will be enhanced when we implement the team view
        // For now, we'll add drag zones to agent assignment areas
    }

    async function assignTicketToAgent(ticketId, agentId, agentName) {
        try {
            const response = await apiCall(`/support/tickets/${ticketId}/assign`, {
                method: 'POST',
                body: JSON.stringify({
                    agent_id: agentId,
                    assigned_by: state.currentUser.id,
                    note: `Assigned via drag-and-drop to ${agentName}`
                })
            });

            if (response.success) {
                showNotification(`Ticket assigned to ${agentName}`, 'success');

                // Update UI
                updateTicketAssignment(ticketId, agentId, agentName);

                // Refresh relevant views
                if (state.currentPage === 'tickets') {
                    loadTickets();
                } else if (state.currentPage === 'queue') {
                    loadQueue();
                }

                // Update dashboard metrics
                if (state.currentPage === 'dashboard') {
                    loadDashboardData();
                }
            } else {
                throw new Error(response.message || 'Assignment failed');
            }
        } catch (error) {
            console.error('Failed to assign ticket:', error);
            showNotification('Failed to assign ticket. Please try again.', 'error');
        }
    }

    function updateTicketAssignment(ticketId, agentId, agentName) {
        // Update ticket in state
        const ticketIndex = state.tickets.findIndex(t => t.id == ticketId);
        if (ticketIndex !== -1) {
            state.tickets[ticketIndex].agent_id = agentId;
            state.tickets[ticketIndex].agent_name = agentName;
        }

        // Update UI elements
        const ticketRow = document.querySelector(`[data-ticket-id="${ticketId}"]`);
        if (ticketRow) {
            const agentCell = ticketRow.querySelector('td:nth-child(8)');
            if (agentCell) {
                agentCell.innerHTML = agentName ? escapeHtml(agentName) : '<em>Unassigned</em>';
            }
            ticketRow.dataset.agentId = agentId;
        }
    }

    // Enhanced ticket assignment with drag zones
    function createAgentDragZone(agent) {
        const zone = document.createElement('div');
        zone.className = 'agent-drag-zone drag-zone';
        zone.dataset.agentId = agent.id;
        zone.dataset.agentName = agent.name;

        zone.innerHTML = `
            <div class="agent-zone-header">
                <div class="agent-avatar">
                    <span class="agent-initials">${getInitials(agent.name)}</span>
                </div>
                <div class="agent-info">
                    <div class="agent-name">${escapeHtml(agent.name)}</div>
                    <div class="agent-status ${agent.available ? 'available' : 'busy'}">
                        ${agent.available ? 'Available' : 'Busy'}
                    </div>
                </div>
                <div class="agent-workload">
                    <div class="workload-bar">
                        <div class="workload-fill" style="width: ${agent.workload || 0}%"></div>
                    </div>
                    <span class="workload-text">${agent.activeTickets || 0} active</span>
                </div>
            </div>
            <div class="agent-tickets-list">
                <div class="drop-indicator">
                    <span class="drop-icon">📋</span>
                    <span class="drop-text">Drop ticket here to assign</span>
                </div>
            </div>
        `;

        return zone;
    }

    // Enhanced Bulk Operations System
    async function bulkAssign() {
        if (state.selectedTickets.size === 0) return;

        const agentSelect = document.getElementById('assign-agent');
        const agentId = agentSelect?.value;
        const agentName = agentSelect?.options[agentSelect.selectedIndex]?.text;

        if (!agentId) {
            showNotification('Please select an agent', 'warning');
            return;
        }

        try {
            const response = await apiCall('/support/tickets/bulk-assign', {
                method: 'POST',
                body: JSON.stringify({
                    ticket_ids: Array.from(state.selectedTickets),
                    agent_id: agentId,
                    assigned_by: state.currentUser.id
                })
            });

            if (response.success) {
                showNotification(`${state.selectedTickets.size} tickets assigned to ${agentName}`, 'success');

                // Clear selection
                state.selectedTickets.clear();
                updateBulkActionsState();

                // Refresh current view
                if (state.currentPage === 'tickets') {
                    loadTickets();
                } else if (state.currentPage === 'queue') {
                    loadQueue();
                }

                // Close modal
                closeAllModals();
            } else {
                throw new Error(response.message || 'Bulk assignment failed');
            }
        } catch (error) {
            console.error('Failed to bulk assign tickets:', error);
            showNotification('Failed to assign tickets. Please try again.', 'error');
        }
    }

    // Advanced Bulk Selection
    function selectAllTickets() {
        const checkboxes = document.querySelectorAll('.ticket-checkbox');
        const allSelected = Array.from(checkboxes).every(cb => cb.checked);

        checkboxes.forEach(checkbox => {
            const ticketId = parseInt(checkbox.dataset.ticketId);
            if (allSelected) {
                // Deselect all
                checkbox.checked = false;
                state.selectedTickets.delete(ticketId);
            } else {
                // Select all
                checkbox.checked = true;
                state.selectedTickets.add(ticketId);
            }
        });

        updateBulkActionsState();
    }

    function selectByCriteria() {
        const criteriaModal = `
            <div id="select-criteria-modal" class="modal">
                <div class="modal-content large">
                    <div class="modal-header">
                        <h3>Select Tickets by Criteria</h3>
                        <button class="modal-close" onclick="closeSelectCriteriaModal()">×</button>
                    </div>
                    <div class="modal-body">
                        <form id="select-criteria-form" class="criteria-form">
                            <div class="criteria-section">
                                <h4>Status</h4>
                                <div class="checkbox-group">
                                    <label><input type="checkbox" name="status" value="open"> Open</label>
                                    <label><input type="checkbox" name="status" value="in_progress"> In Progress</label>
                                    <label><input type="checkbox" name="status" value="waiting"> Waiting</label>
                                    <label><input type="checkbox" name="status" value="resolved"> Resolved</label>
                                </div>
                            </div>

                            <div class="criteria-section">
                                <h4>Priority</h4>
                                <div class="checkbox-group">
                                    <label><input type="checkbox" name="priority" value="urgent"> Urgent</label>
                                    <label><input type="checkbox" name="priority" value="high"> High</label>
                                    <label><input type="checkbox" name="priority" value="medium"> Medium</label>
                                    <label><input type="checkbox" name="priority" value="low"> Low</label>
                                </div>
                            </div>

                            <div class="criteria-section">
                                <h4>Age</h4>
                                <div class="radio-group">
                                    <label><input type="radio" name="age" value="1h"> Last hour</label>
                                    <label><input type="radio" name="age" value="24h"> Last 24 hours</label>
                                    <label><input type="radio" name="age" value="7d"> Last 7 days</label>
                                    <label><input type="radio" name="age" value="30d"> Last 30 days</label>
                                </div>
                            </div>

                            <div class="criteria-section">
                                <h4>Assignment</h4>
                                <div class="radio-group">
                                    <label><input type="radio" name="assignment" value="unassigned"> Unassigned</label>
                                    <label><input type="radio" name="assignment" value="assigned"> Assigned</label>
                                    <label><input type="radio" name="assignment" value="mine"> Assigned to me</label>
                                </div>
                            </div>

                            <div class="criteria-actions">
                                <button type="button" onclick="closeSelectCriteriaModal()" class="btn secondary">Cancel</button>
                                <button type="submit" class="btn primary">Select Tickets</button>
                            </div>
                        </form>
                    </div>
                </div>
            </div>
        `;

        document.body.insertAdjacentHTML('beforeend', criteriaModal);
        document.getElementById('select-criteria-modal').style.display = 'block';
        document.body.classList.add('modal-open');

        document.getElementById('select-criteria-form').addEventListener('submit', handleSelectByCriteria);
    }

    async function handleSelectByCriteria(e) {
        e.preventDefault();

        const formData = new FormData(e.target);
        const criteria = {
            status: formData.getAll('status'),
            priority: formData.getAll('priority'),
            age: formData.get('age'),
            assignment: formData.get('assignment')
        };

        try {
            const response = await apiCall('/support/tickets/select-by-criteria', {
                method: 'POST',
                body: JSON.stringify(criteria)
            });

            if (response.success && response.data.ticket_ids) {
                // Update selection
                state.selectedTickets.clear();
                response.data.ticket_ids.forEach(id => state.selectedTickets.add(id));

                // Update UI checkboxes
                document.querySelectorAll('.ticket-checkbox').forEach(checkbox => {
                    const ticketId = parseInt(checkbox.dataset.ticketId);
                    checkbox.checked = state.selectedTickets.has(ticketId);
                });

                updateBulkActionsState();

                showNotification(`Selected ${response.data.ticket_ids.length} tickets`, 'success');
                closeSelectCriteriaModal();
            } else {
                throw new Error(response.message || 'Failed to select tickets');
            }
        } catch (error) {
            console.error('Failed to select tickets by criteria:', error);
            showNotification('Failed to select tickets', 'error');
        }
    }

    function closeSelectCriteriaModal() {
        const modal = document.getElementById('select-criteria-modal');
        if (modal) {
            modal.remove();
            document.body.classList.remove('modal-open');
        }
    }

    function invertSelection() {
        const checkboxes = document.querySelectorAll('.ticket-checkbox');
        checkboxes.forEach(checkbox => {
            const ticketId = parseInt(checkbox.dataset.ticketId);
            checkbox.checked = !checkbox.checked;

            if (checkbox.checked) {
                state.selectedTickets.add(ticketId);
            } else {
                state.selectedTickets.delete(ticketId);
            }
        });

        updateBulkActionsState();
    }

    // Enhanced Bulk Actions Modal
    function showBulkActionsModal() {
        if (state.selectedTickets.size === 0) return;

        const bulkModal = `
            <div id="bulk-actions-modal" class="modal">
                <div class="modal-content large">
                    <div class="modal-header">
                        <h3>Bulk Actions (${state.selectedTickets.size} tickets selected)</h3>
                        <button class="modal-close" onclick="closeBulkActionsModal()">×</button>
                    </div>
                    <div class="modal-body">
                        <div class="bulk-actions-grid">
                            <div class="bulk-action-group">
                                <h4>Assignment</h4>
                                <div class="action-item">
                                    <button onclick="showBulkAssignModal()" class="btn secondary">
                                        👤 Assign to Agent
                                    </button>
                                </div>
                                <div class="action-item">
                                    <button onclick="bulkUnassign()" class="btn secondary">
                                        🚫 Unassign Tickets
                                    </button>
                                </div>
                            </div>

                            <div class="bulk-action-group">
                                <h4>Status</h4>
                                <div class="action-item">
                                    <button onclick="showBulkStatusModal()" class="btn secondary">
                                        📝 Update Status
                                    </button>
                                </div>
                                <div class="action-item">
                                    <button onclick="bulkCloseTickets()" class="btn warning">
                                        ✅ Close Tickets
                                    </button>
                                </div>
                                <div class="action-item">
                                    <button onclick="bulkReopenTickets()" class="btn secondary">
                                        🔄 Reopen Tickets
                                    </button>
                                </div>
                            </div>

                            <div class="bulk-action-group">
                                <h4>Priority</h4>
                                <div class="action-item">
                                    <button onclick="bulkUpdatePriority('urgent')" class="btn danger small">
                                        🚨 Set Urgent
                                    </button>
                                </div>
                                <div class="action-item">
                                    <button onclick="bulkUpdatePriority('high')" class="btn warning small">
                                        ⚡ Set High
                                    </button>
                                </div>
                                <div class="action-item">
                                    <button onclick="bulkUpdatePriority('medium')" class="btn secondary small">
                                        ➖ Set Medium
                                    </button>
                                </div>
                                <div class="action-item">
                                    <button onclick="bulkUpdatePriority('low')" class="btn secondary small">
                                        ➖ Set Low
                                    </button>
                                </div>
                            </div>

                            <div class="bulk-action-group">
                                <h4>Tags & Categories</h4>
                                <div class="action-item">
                                    <button onclick="showBulkTagModal()" class="btn secondary">
                                        🏷️ Add Tags
                                    </button>
                                </div>
                                <div class="action-item">
                                    <button onclick="showBulkCategoryModal()" class="btn secondary">
                                        📁 Change Category
                                    </button>
                                </div>
                            </div>

                            <div class="bulk-action-group">
                                <h4>Communication</h4>
                                <div class="action-item">
                                    <button onclick="showBulkMessageModal()" class="btn secondary">
                                        💬 Send Message
                                    </button>
                                </div>
                                <div class="action-item">
                                    <button onclick="showBulkEmailModal()" class="btn secondary">
                                        📧 Send Email
                                    </button>
                                </div>
                            </div>

                            <div class="bulk-action-group">
                                <h4>Advanced</h4>
                                <div class="action-item">
                                    <button onclick="showBulkEscalateModal()" class="btn warning">
                                        ⬆️ Escalate
                                    </button>
                                </div>
                                <div class="action-item">
                                    <button onclick="bulkExport()" class="btn secondary">
                                        📤 Export
                                    </button>
                                </div>
                                <div class="action-item">
                                    <button onclick="bulkArchive()" class="btn danger">
                                        📦 Archive
                                    </button>
                                </div>
                            </div>
                        </div>

                        <div class="bulk-actions-footer">
                            <div class="selection-info">
                                <span>${state.selectedTickets.size} tickets selected</span>
                                <button onclick="clearSelection()" class="btn-link">Clear selection</button>
                            </div>
                            <div class="bulk-actions-buttons">
                                <button onclick="closeBulkActionsModal()" class="btn secondary">Cancel</button>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        `;

        document.body.insertAdjacentHTML('beforeend', bulkModal);
        document.getElementById('bulk-actions-modal').style.display = 'block';
        document.body.classList.add('modal-open');
    }

    function closeBulkActionsModal() {
        const modal = document.getElementById('bulk-actions-modal');
        if (modal) {
            modal.remove();
            document.body.classList.remove('modal-open');
        }
    }

    function clearSelection() {
        state.selectedTickets.clear();
        document.querySelectorAll('.ticket-checkbox').forEach(cb => cb.checked = false);
        updateBulkActionsState();
        closeBulkActionsModal();
    }

    // Bulk Status Operations
    function showBulkStatusModal() {
        const statusModal = `
            <div id="bulk-status-modal" class="modal">
                <div class="modal-content">
                    <div class="modal-header">
                        <h3>Update Status (${state.selectedTickets.size} tickets)</h3>
                        <button class="modal-close" onclick="closeBulkStatusModal()">×</button>
                    </div>
                    <div class="modal-body">
                        <form id="bulk-status-form">
                            <div class="form-group">
                                <label for="bulk-status">New Status</label>
                                <select id="bulk-status" class="form-input" required>
                                    <option value="">Select status</option>
                                    <option value="open">Open</option>
                                    <option value="in_progress">In Progress</option>
                                    <option value="waiting">Waiting for Customer</option>
                                    <option value="resolved">Resolved</option>
                                    <option value="closed">Closed</option>
                                </select>
                            </div>
                            <div class="form-group">
                                <label for="bulk-status-note">Status Update Note</label>
                                <textarea id="bulk-status-note" class="form-input" rows="3"
                                          placeholder="Optional note for status change..."></textarea>
                            </div>
                            <div class="form-actions">
                                <button type="button" onclick="closeBulkStatusModal()" class="btn secondary">Cancel</button>
                                <button type="submit" class="btn primary">Update Status</button>
                            </div>
                        </form>
                    </div>
                </div>
            </div>
        `;

        document.body.insertAdjacentHTML('beforeend', statusModal);
        document.getElementById('bulk-status-modal').style.display = 'block';
        document.body.classList.add('modal-open');

        document.getElementById('bulk-status-form').addEventListener('submit', handleBulkStatusUpdate);
    }

    async function handleBulkStatusUpdate(e) {
        e.preventDefault();

        const status = document.getElementById('bulk-status').value;
        const note = document.getElementById('bulk-status-note').value;

        if (!status) {
            showNotification('Please select a status', 'warning');
            return;
        }

        try {
            const response = await apiCall('/support/tickets/bulk-status-update', {
                method: 'POST',
                body: JSON.stringify({
                    ticket_ids: Array.from(state.selectedTickets),
                    status: status,
                    note: note,
                    updated_by: state.currentUser.id
                })
            });

            if (response.success) {
                showNotification(`Updated ${state.selectedTickets.size} tickets to ${formatStatus(status)}`, 'success');
                closeBulkStatusModal();
                closeBulkActionsModal();

                // Clear selection and refresh
                state.selectedTickets.clear();
                updateBulkActionsState();
                loadTickets();
            } else {
                throw new Error(response.message || 'Bulk status update failed');
            }
        } catch (error) {
            console.error('Failed to update ticket status:', error);
            showNotification('Failed to update ticket status', 'error');
        }
    }

    function closeBulkStatusModal() {
        const modal = document.getElementById('bulk-status-modal');
        if (modal) {
            modal.remove();
            document.body.classList.remove('modal-open');
        }
    }

    // Bulk Priority Operations
    async function bulkUpdatePriority(newPriority) {
        if (state.selectedTickets.size === 0) return;

        try {
            const response = await apiCall('/support/tickets/bulk-priority-update', {
                method: 'POST',
                body: JSON.stringify({
                    ticket_ids: Array.from(state.selectedTickets),
                    priority: newPriority,
                    updated_by: state.currentUser.id
                })
            });

            if (response.success) {
                showNotification(`Updated ${state.selectedTickets.size} tickets to ${formatPriority(newPriority)} priority`, 'success');

                // Clear selection and refresh
                state.selectedTickets.clear();
                updateBulkActionsState();
                closeBulkActionsModal();
                loadTickets();
            } else {
                throw new Error(response.message || 'Bulk priority update failed');
            }
        } catch (error) {
            console.error('Failed to update ticket priority:', error);
            showNotification('Failed to update ticket priority', 'error');
        }
    }

    // Bulk Tag Operations
    function showBulkTagModal() {
        const tagModal = `
            <div id="bulk-tag-modal" class="modal">
                <div class="modal-content">
                    <div class="modal-header">
                        <h3>Add Tags (${state.selectedTickets.size} tickets)</h3>
                        <button class="modal-close" onclick="closeBulkTagModal()">×</button>
                    </div>
                    <div class="modal-body">
                        <form id="bulk-tag-form">
                            <div class="form-group">
                                <label for="bulk-tags">Tags (comma-separated)</label>
                                <input type="text" id="bulk-tags" class="form-input"
                                       placeholder="e.g., billing, urgent, follow-up">
                            </div>
                            <div class="form-group">
                                <label>
                                    <input type="checkbox" id="bulk-tag-replace">
                                    Replace existing tags (uncheck to add to existing tags)
                                </label>
                            </div>
                            <div class="form-actions">
                                <button type="button" onclick="closeBulkTagModal()" class="btn secondary">Cancel</button>
                                <button type="submit" class="btn primary">Add Tags</button>
                            </div>
                        </form>
                    </div>
                </div>
            </div>
        `;

        document.body.insertAdjacentHTML('beforeend', tagModal);
        document.getElementById('bulk-tag-modal').style.display = 'block';
        document.body.classList.add('modal-open');

        document.getElementById('bulk-tag-form').addEventListener('submit', handleBulkTagUpdate);
    }

    async function handleBulkTagUpdate(e) {
        e.preventDefault();

        const tagsInput = document.getElementById('bulk-tags').value;
        const replaceTags = document.getElementById('bulk-tag-replace').checked;

        const tags = tagsInput.split(',').map(tag => tag.trim()).filter(tag => tag);

        if (tags.length === 0) {
            showNotification('Please enter at least one tag', 'warning');
            return;
        }

        try {
            const response = await apiCall('/support/tickets/bulk-tag-update', {
                method: 'POST',
                body: JSON.stringify({
                    ticket_ids: Array.from(state.selectedTickets),
                    tags: tags,
                    replace_existing: replaceTags,
                    updated_by: state.currentUser.id
                })
            });

            if (response.success) {
                showNotification(`Added ${tags.length} tags to ${state.selectedTickets.size} tickets`, 'success');
                closeBulkTagModal();
                closeBulkActionsModal();

                // Clear selection and refresh
                state.selectedTickets.clear();
                updateBulkActionsState();
                loadTickets();
            } else {
                throw new Error(response.message || 'Bulk tag update failed');
            }
        } catch (error) {
            console.error('Failed to update ticket tags:', error);
            showNotification('Failed to update ticket tags', 'error');
        }
    }

    function closeBulkTagModal() {
        const modal = document.getElementById('bulk-tag-modal');
        if (modal) {
            modal.remove();
            document.body.classList.remove('modal-open');
        }
    }

    // Bulk Communication
    function showBulkMessageModal() {
        const messageModal = `
            <div id="bulk-message-modal" class="modal">
                <div class="modal-content large">
                    <div class="modal-header">
                        <h3>Send Bulk Message (${state.selectedTickets.size} tickets)</h3>
                        <button class="modal-close" onclick="closeBulkMessageModal()">×</button>
                    </div>
                    <div class="modal-body">
                        <form id="bulk-message-form">
                            <div class="form-group">
                                <label for="bulk-message-subject">Subject</label>
                                <input type="text" id="bulk-message-subject" class="form-input" required>
                            </div>
                            <div class="form-group">
                                <label for="bulk-message-content">Message</label>
                                <textarea id="bulk-message-content" class="form-input" rows="6" required
                                          placeholder="Enter your message..."></textarea>
                            </div>
                            <div class="form-group">
                                <label>
                                    <input type="checkbox" id="bulk-message-internal" checked>
                                    Internal note (visible only to agents)
                                </label>
                            </div>
                            <div class="form-actions">
                                <button type="button" onclick="closeBulkMessageModal()" class="btn secondary">Cancel</button>
                                <button type="submit" class="btn primary">Send Message</button>
                            </div>
                        </form>
                    </div>
                </div>
            </div>
        `;

        document.body.insertAdjacentHTML('beforeend', messageModal);
        document.getElementById('bulk-message-modal').style.display = 'block';
        document.body.classList.add('modal-open');

        document.getElementById('bulk-message-form').addEventListener('submit', handleBulkMessage);
    }

    async function handleBulkMessage(e) {
        e.preventDefault();

        const subject = document.getElementById('bulk-message-subject').value;
        const content = document.getElementById('bulk-message-content').value;
        const isInternal = document.getElementById('bulk-message-internal').checked;

        if (!subject || !content) {
            showNotification('Please fill in both subject and message', 'warning');
            return;
        }

        try {
            const response = await apiCall('/support/tickets/bulk-message', {
                method: 'POST',
                body: JSON.stringify({
                    ticket_ids: Array.from(state.selectedTickets),
                    subject: subject,
                    content: content,
                    is_internal: isInternal,
                    sent_by: state.currentUser.id
                })
            });

            if (response.success) {
                showNotification(`Message sent to ${state.selectedTickets.size} tickets`, 'success');
                closeBulkMessageModal();
                closeBulkActionsModal();

                // Clear selection
                state.selectedTickets.clear();
                updateBulkActionsState();
            } else {
                throw new Error(response.message || 'Bulk message failed');
            }
        } catch (error) {
            console.error('Failed to send bulk message:', error);
            showNotification('Failed to send bulk message', 'error');
        }
    }

    function closeBulkMessageModal() {
        const modal = document.getElementById('bulk-message-modal');
        if (modal) {
            modal.remove();
            document.body.classList.remove('modal-open');
        }
    }

    // Bulk Export and Archive
    async function bulkExport() {
        if (state.selectedTickets.size === 0) return;

        try {
            const response = await apiCall('/support/tickets/bulk-export', {
                method: 'POST',
                body: JSON.stringify({
                    ticket_ids: Array.from(state.selectedTickets),
                    format: 'csv',
                    include_messages: true
                })
            });

            if (response.success) {
                // Trigger download
                const link = document.createElement('a');
                link.href = response.data.download_url;
                link.download = `tickets-export-${new Date().toISOString().split('T')[0]}.csv`;
                document.body.appendChild(link);
                link.click();
                document.body.removeChild(link);

                showNotification('Tickets exported successfully', 'success');
                closeBulkActionsModal();
            } else {
                throw new Error(response.message || 'Export failed');
            }
        } catch (error) {
            console.error('Failed to export tickets:', error);
            showNotification('Failed to export tickets', 'error');
        }
    }

    async function bulkArchive() {
        if (state.selectedTickets.size === 0) return;

        if (!confirm(`Are you sure you want to archive ${state.selectedTickets.size} tickets? This action cannot be undone.`)) {
            return;
        }

        try {
            const response = await apiCall('/support/tickets/bulk-archive', {
                method: 'POST',
                body: JSON.stringify({
                    ticket_ids: Array.from(state.selectedTickets),
                    archived_by: state.currentUser.id
                })
            });

            if (response.success) {
                showNotification(`${state.selectedTickets.size} tickets archived successfully`, 'success');

                // Clear selection and refresh
                state.selectedTickets.clear();
                updateBulkActionsState();
                closeBulkActionsModal();
                loadTickets();
            } else {
                throw new Error(response.message || 'Bulk archive failed');
            }
        } catch (error) {
            console.error('Failed to archive tickets:', error);
            showNotification('Failed to archive tickets', 'error');
        }
    }

    // Quick Bulk Actions
    async function bulkCloseTickets() {
        if (state.selectedTickets.size === 0) return;

        if (!confirm(`Are you sure you want to close ${state.selectedTickets.size} tickets?`)) {
            return;
        }

        try {
            const response = await apiCall('/support/tickets/bulk-status-update', {
                method: 'POST',
                body: JSON.stringify({
                    ticket_ids: Array.from(state.selectedTickets),
                    status: 'closed',
                    note: 'Bulk closed by agent',
                    updated_by: state.currentUser.id
                })
            });

            if (response.success) {
                showNotification(`${state.selectedTickets.size} tickets closed successfully`, 'success');

                // Clear selection and refresh
                state.selectedTickets.clear();
                updateBulkActionsState();
                closeBulkActionsModal();
                loadTickets();
            } else {
                throw new Error(response.message || 'Bulk close failed');
            }
        } catch (error) {
            console.error('Failed to close tickets:', error);
            showNotification('Failed to close tickets', 'error');
        }
    }

    async function bulkReopenTickets() {
        if (state.selectedTickets.size === 0) return;

        try {
            const response = await apiCall('/support/tickets/bulk-status-update', {
                method: 'POST',
                body: JSON.stringify({
                    ticket_ids: Array.from(state.selectedTickets),
                    status: 'open',
                    note: 'Bulk reopened by agent',
                    updated_by: state.currentUser.id
                })
            });

            if (response.success) {
                showNotification(`${state.selectedTickets.size} tickets reopened successfully`, 'success');

                // Clear selection and refresh
                state.selectedTickets.clear();
                updateBulkActionsState();
                closeBulkActionsModal();
                loadTickets();
            } else {
                throw new Error(response.message || 'Bulk reopen failed');
            }
        } catch (error) {
            console.error('Failed to reopen tickets:', error);
            showNotification('Failed to reopen tickets', 'error');
        }
    }

    async function bulkUnassign() {
        if (state.selectedTickets.size === 0) return;

        try {
            const response = await apiCall('/support/tickets/bulk-unassign', {
                method: 'POST',
                body: JSON.stringify({
                    ticket_ids: Array.from(state.selectedTickets),
                    unassigned_by: state.currentUser.id
                })
            });

            if (response.success) {
                showNotification(`${state.selectedTickets.size} tickets unassigned successfully`, 'success');

                // Clear selection and refresh
                state.selectedTickets.clear();
                updateBulkActionsState();
                closeBulkActionsModal();
                loadTickets();
            } else {
                throw new Error(response.message || 'Bulk unassign failed');
            }
        } catch (error) {
            console.error('Failed to unassign tickets:', error);
            showNotification('Failed to unassign tickets', 'error');
        }
    }

    // Bulk Operations Progress Tracking
    function showBulkProgress(operation, total, completed) {
        const progress = (completed / total) * 100;

        // Update or create progress notification
        let progressNotification = document.getElementById('bulk-progress-notification');
        if (!progressNotification) {
            progressNotification = document.createElement('div');
            progressNotification.id = 'bulk-progress-notification';
            progressNotification.className = 'bulk-progress-notification';
            document.body.appendChild(progressNotification);
        }

        progressNotification.innerHTML = `
            <div class="progress-header">
                <span class="progress-title">${operation}</span>
                <span class="progress-count">${completed}/${total}</span>
            </div>
            <div class="progress-bar">
                <div class="progress-fill" style="width: ${progress}%"></div>
            </div>
        `;

        if (completed >= total) {
            setTimeout(() => {
                if (progressNotification.parentElement) {
                    progressNotification.remove();
                }
            }, 3000);
        }
    }

    // Bulk Operations History
    async function showBulkOperationsHistory() {
        try {
            // Bulk operations are not recorded yet, so there is no history to show
            const history = [];

            showBulkHistoryModal(history);
        } catch (error) {
            console.error('Failed to load bulk operations history:', error);
            showNotification('Failed to load bulk operations history', 'error');
        }
    }

    function showBulkHistoryModal(history) {
        const modalHtml = `
            <div id="bulk-history-modal" class="modal">
                <div class="modal-content large">
                    <div class="modal-header">
                        <h3>Bulk Operations History</h3>
                        <button class="modal-close" onclick="closeBulkHistoryModal()">×</button>
                    </div>
                    <div class="modal-body">
                        ${history.length === 0 ?
                            '<div class="no-history">No bulk operations found</div>' :
                            `
                                <div class="bulk-history-list">
                                    ${history.map(operation => `
                                        <div class="bulk-history-item">
                                            <div class="history-header">
                                                <span class="operation-type">${formatBulkOperationType(operation.type)}</span>
                                                <span class="operation-date">${formatDate(operation.created_at)}</span>
                                            </div>
                                            <div class="history-details">
                                                <div class="operation-stats">
                                                    <span class="affected-count">${operation.affected_count} tickets affected</span>
                                                    <span class="operation-by">by ${escapeHtml(operation.performed_by_name)}</span>
                                                </div>
                                                ${operation.details ? `
                                                    <div class="operation-details">
                                                        ${escapeHtml(operation.details)}
                                                    </div>
                                                ` : ''}
                                            </div>
                                        </div>
                                    `).join('')}
                                </div>
                            `
                        }
                    </div>
                </div>
            </div>
        `;

        document.body.insertAdjacentHTML('beforeend', modalHtml);
        document.getElementById('bulk-history-modal').style.display = 'block';
        document.body.classList.add('modal-open');
    }

    function formatBulkOperationType(type) {
        const types = {
            'assign': 'Bulk Assignment',
            'status_update': 'Bulk Status Update',
            'priority_update': 'Bulk Priority Update',
            'tag_update': 'Bulk Tag Update',
            'message': 'Bulk Message',
            'archive': 'Bulk Archive',
            'export': 'Bulk Export'
        };
        return types[type] || type;
    }

    function closeBulkHistoryModal() {
        const modal = document.getElementById('bulk-history-modal');
        if (modal) {
            modal.remove();
            document.body.classList.remove('modal-open');
        }
    }

    // Initialize bulk operations features
    function initBulkOperations() {
        // Add bulk selection controls to the tickets table
        addBulkSelectionControls();

        // Set up keyboard shortcuts for bulk operations
        setupBulkKeyboardShortcuts();
    }

    function addBulkSelectionControls() {
        const tableHeader = document.querySelector('#tickets-table thead tr');
        if (tableHeader && !document.getElementById('bulk-selection-controls')) {
            const controlsCell = document.createElement('th');
            controlsCell.id = 'bulk-selection-controls';
            controlsCell.innerHTML = `
                <div class="bulk-selection-controls">
                    <button onclick="selectAllTickets()" class="btn-icon small" title="Select All">
                        ☑️
                    </button>
                    <button onclick="selectByCriteria()" class="btn-icon small" title="Select by Criteria">
                        🔍
                    </button>
                    <button onclick="invertSelection()" class="btn-icon small" title="Invert Selection">
                        🔄
                    </button>
                </div>
            `;
            tableHeader.insertBefore(controlsCell, tableHeader.firstChild);
        }
    }

    function setupBulkKeyboardShortcuts() {
        document.addEventListener('keydown', (e) => {
            // Ctrl/Cmd + A: Select all
            if ((e.ctrlKey || e.metaKey) && e.key === 'a' && state.currentPage === 'tickets') {
                e.preventDefault();
                selectAllTickets();
            }

            // Ctrl/Cmd + Shift + A: Invert selection
            if ((e.ctrlKey || e.metaKey) && e.shiftKey && e.key === 'A' && state.currentPage === 'tickets') {
                e.preventDefault();
                invertSelection();
            }

            // Escape: Clear selection
            if (e.key === 'Escape' && state.selectedTickets.size > 0) {
                clearSelection();
            }
        });
    }

    // Enhanced queue management with drag-and-drop
    function loadQueue() {
        // Load unassigned tickets with drag zones
        loadUnassignedTicketsWithDragZones();
        loadAgentWorkloads();
    }

    async function loadUnassignedTicketsWithDragZones() {
        try {
            const response = await apiCall('/support/queue/unassigned');
            const unassignedTickets = response.data || [];

            const queueContainer = document.getElementById('queue-list');
            if (!queueContainer) return;

            // Create drag zones layout
            const layout = createQueueDragLayout(unassignedTickets);
            queueContainer.innerHTML = layout;

            // Make tickets draggable
            queueContainer.querySelectorAll('.ticket-card').forEach(card => {
                card.draggable = true;
                card.addEventListener('dragstart', handleDragStart);
            });

        } catch (error) {
            console.error('Failed to load unassigned tickets:', error);
        }
    }

    function createQueueDragLayout(tickets) {
        let layout = '<div class="queue-drag-layout">';

        // Unassigned tickets column
        layout += `
            <div class="queue-column unassigned-column">
                <div class="column-header">
                    <h3>🎫 Unassigned Tickets</h3>
                    <span class="ticket-count">${tickets.length}</span>
                </div>
                <div class="tickets-container drag-zone" data-agent-id="" data-agent-name="Unassigned">
        `;

        tickets.forEach(ticket => {
            layout += createDraggableTicketCard(ticket);
        });

        layout += `
                </div>
            </div>
        `;

        // Agent columns (placeholder - will be populated when agents are loaded)
        layout += '<div class="queue-columns agents-columns" id="agents-columns"></div>';

        layout += '</div>';
        return layout;
    }

    function createDraggableTicketCard(ticket) {
        const priorityClass = getPriorityClass(ticket.priority);
        const statusClass = getStatusClass(ticket.status);

        return `
            <div class="ticket-card draggable" data-ticket-id="${ticket.id}" data-agent-id="${ticket.agent_id || ''}" draggable="true">
                <div class="ticket-header">
                    <span class="ticket-id">#${ticket.id}</span>
                    <span class="priority-badge ${priorityClass}">${formatPriority(ticket.priority)}</span>
                </div>
                <div class="ticket-subject">${escapeHtml(ticket.subject)}</div>
                <div class="ticket-meta">
                    <span class="customer">${escapeHtml(ticket.customer_name)}</span>
                    <span class="category">${escapeHtml(ticket.category)}</span>
                </div>
                <div class="ticket-footer">
                    <span class="created-time">${formatDate(ticket.created_at)}</span>
                    ${ticket.has_attachments ? '<span class="attachment-icon">📎</span>' : ''}
                </div>
            </div>
        `;
    }

    async function loadAgentWorkloads() {
        try {
            const response = await apiCall('/support/agents/workload');
            const agents = response.data || [];

            const agentsColumns = document.getElementById('agents-columns');
            if (!agentsColumns) return;

            let columnsHtml = '';

            agents.forEach(agent => {
                columnsHtml += `
                    <div class="queue-column agent-column">
                        <div class="column-header">
                            <div class="agent-info">
                                <span class="agent-avatar">${getInitials(agent.name)}</span>
                                <div class="agent-details">
                                    <span class="agent-name">${escapeHtml(agent.name)}</span>
                                    <span class="agent-status ${agent.available ? 'available' : 'busy'}">
                                        ${agent.available ? 'Available' : 'Busy'}
                                    </span>
                                </div>
                            </div>
                            <div class="workload-indicator">
                                <div class="workload-bar">
                                    <div class="workload-fill" style="width: ${agent.workload || 0}%"></div>
                                </div>
                                <span class="workload-count">${agent.active_tickets || 0}</span>
                            </div>
                        </div>
                        <div class="tickets-container drag-zone" data-agent-id="${agent.id}" data-agent-name="${escapeHtml(agent.name)}">
                            <div class="drop-indicator">
                                <span class="drop-icon">👤</span>
                                <span class="drop-text">Drop tickets here</span>
                            </div>
                        </div>
                    </div>
                `;
            });

            agentsColumns.innerHTML = columnsHtml;

        } catch (error) {
            console.error('Failed to load agent workloads:', error);
        }
    }

    // Auto assignment functionality
    async function autoAssign() {
        try {
            const response = await apiCall('/support/queue/auto-assign', {
                method: 'POST',
                body: JSON.stringify({
                    triggered_by: state.currentUser.id
                })
            });

            if (response.success) {
                const assignedCount = response.data.assigned_count || 0;
                showNotification(`Auto-assigned ${assignedCount} tickets`, 'success');

                // Refresh queue
                loadQueue();

                // Update dashboard
                if (state.currentPage === 'dashboard') {
                    loadDashboardData();
                }
            } else {
                throw new Error(response.message || 'Auto-assignment failed');
            }
        } catch (error) {
            console.error('Failed to auto-assign tickets:', error);
            showNotification('Failed to auto-assign tickets. Please try again.', 'error');
        }
    }

    // Enhanced ticket detail modal with drag-and-drop context
    function openTicketDetail(id) {
        // Load ticket details and show modal
        loadTicketDetail(id);
    }

    async function loadTicketDetail(ticketId) {
        try {
            const response = await apiCall(`/support/tickets/${ticketId}`);
            const ticket = response.data;

            // Populate modal with ticket details
            populateTicketDetailModal(ticket);

            // Show modal
            document.getElementById('ticket-detail-modal').style.display = 'block';
            document.body.classList.add('modal-open');

        } catch (error) {
            console.error('Failed to load ticket detail:', error);
            showNotification('Failed to load ticket details', 'error');
        }
    }

    function populateTicketDetailModal(ticket) {
        const modal = document.getElementById('ticket-detail-modal');
        const title = modal.querySelector('#ticket-detail-title');
        const content = modal.querySelector('#ticket-detail-content');

        title.textContent = `Ticket #${ticket.id}: ${ticket.subject}`;

        content.innerHTML = `
            <div class="ticket-detail-header">
                <div class="ticket-info">
                    <div class="info-row">
                        <span class="label">Status:</span>
                        <span class="value status-badge ${getStatusClass(ticket.status)}">${formatStatus(ticket.status)}</span>
                    </div>
                    <div class="info-row">
                        <span class="label">Priority:</span>
                        <span class="value priority-badge ${getPriorityClass(ticket.priority)}">${formatPriority(ticket.priority)}</span>
                    </div>
                    <div class="info-row">
                        <span class="label">Category:</span>
                        <span class="value">${escapeHtml(ticket.category)}</span>
                    </div>
                    <div class="info-row">
                        <span class="label">Customer:</span>
                        <span class="value">${escapeHtml(ticket.customer_name)}</span>
                    </div>
                    <div class="info-row">
                        <span class="label">Assigned to:</span>
                        <span class="value">${ticket.agent_name ? escapeHtml(ticket.agent_name) : 'Unassigned'}</span>
                    </div>
                    <div class="info-row">
                        <span class="label">Created:</span>
                        <span class="value">${formatDate(ticket.created_at)}</span>
                    </div>
                    <div class="info-row">
                        <span class="label">Last Updated:</span>
                        <span class="value">${formatDate(ticket.updated_at)}</span>
                    </div>
                </div>
                <div class="ticket-actions">
                    <button onclick="assignTicket(${ticket.id})" class="btn secondary">Assign</button>
                    <button onclick="updateTicketStatus(${ticket.id})" class="btn secondary">Update Status</button>
                    <button onclick="escalateTicket(${ticket.id})" class="btn warning">Escalate</button>
                </div>
            </div>

            <div class="ticket-description">
                <h4>Description</h4>
                <div class="description-content">${escapeHtml(ticket.description)}</div>
            </div>

            ${ticket.attachments && ticket.attachments.length > 0 ? `
                <div class="ticket-attachments">
                    <h4>Attachments</h4>
                    <div class="attachments-list">
                        ${ticket.attachments.map(att => `
                            <div class="attachment-item">
                                <span class="attachment-icon">📎</span>
                                <a href="${att.url}" target="_blank">${escapeHtml(att.filename)}</a>
                                <span class="attachment-size">(${formatFileSize(att.size)})</span>
                            </div>
                        `).join('')}
                    </div>
                </div>
            ` : ''}

            <div class="ticket-messages">
                <h4>Conversation</h4>
                <div class="messages-list" id="ticket-messages">
                    <!-- Messages will be loaded here -->
                </div>
                <div class="message-form">
                    <textarea id="new-message" placeholder="Type your reply..." rows="3"></textarea>
                    <button onclick="sendMessage(${ticket.id})" class="btn primary">Send Reply</button>
                </div>
            </div>
        `;

        // Load messages
        loadTicketMessages(ticketId);
    }

    async function loadTicketMessages(ticketId) {
        try {
            const response = await apiCall(`/support/tickets/${ticketId}/messages`);
            const messages = response.data || [];

            const messagesContainer = document.getElementById('ticket-messages');
            if (!messagesContainer) return;

            if (messages.length === 0) {
                messagesContainer.innerHTML = '<p class="no-messages">No messages yet</p>';
                return;
            }

            messagesContainer.innerHTML = messages.map(message => `
                <div class="message-item ${message.is_agent ? 'agent' : 'customer'}">
                    <div class="message-header">
                        <span class="message-author">${escapeHtml(message.author_name)}</span>
                        <span class="message-time">${formatDate(message.created_at)}</span>
                        <span class="message-role">${message.is_agent ? 'Support Agent' : 'Customer'}</span>
                    </div>
                    <div class="message-content">${escapeHtml(message.content)}</div>
                    ${message.attachments ? `
                        <div class="message-attachments">
                            ${message.attachments.map(att => `
                                <a href="${att.url}" target="_blank" class="attachment-link">
                                    📎 ${escapeHtml(att.filename)}
                                </a>
                            `).join('')}
                        </div>
                    ` : ''}
                </div>
            `).join('');

        } catch (error) {
            console.error('Failed to load ticket messages:', error);
        }
    }

    async function sendMessage(ticketId) {
        const messageInput = document.getElementById('new-message');
        const content = messageInput?.value?.trim();

        if (!content) {
            showNotification('Please enter a message', 'warning');
            return;
        }

        try {
            const response = await apiCall(`/support/tickets/${ticketId}/messages`, {
                method: 'POST',
                body: JSON.stringify({
                    content: content,
                    author_id: state.currentUser.id,
                    is_agent: true
                })
            });

            if (response.success) {
                messageInput.value = '';
                loadTicketMessages(ticketId);
                showNotification('Message sent', 'success');
            } else {
                throw new Error(response.message || 'Failed to send message');
            }
        } catch (error) {
            console.error('Failed to send message:', error);
            showNotification('Failed to send message. Please try again.', 'error');
        }
    }

    function closeTicketDetailModal() {
        document.getElementById('ticket-detail-modal').style.display = 'none';
        document.body.classList.remove('modal-open');
    }

    // Utility functions
    function formatFileSize(bytes) {
        if (bytes === 0) return '0 Bytes';
        const k = 1024;
        const sizes = ['Bytes', 'KB', 'MB', 'GB'];
        const i = Math.floor(Math.log(bytes) / Math.log(k));
        return parseFloat((bytes / Math.pow(k, i)).toFixed(2)) + ' ' + sizes[i];
    }

    // Enhanced Ticket Escalation and Priority Management
    async function escalateTicket(ticketId) {
        // Load ticket details first
        try {
            const response = await apiCall(`/support/tickets/${ticketId}`);
            const ticket = response.data;

            showEscalationModal(ticket);
        } catch (error) {
            console.error('Failed to load ticket for escalation:', error);
            showNotification('Failed to load ticket details', 'error');
        }
    }

    function showEscalationModal(ticket) {
        const escalationLevels = [
            { id: 'level1', name: 'Level 1 - Standard Support', description: 'Initial support level' },
            { id: 'level2', name: 'Level 2 - Senior Agent', description: 'Experienced agent escalation' },
            { id: 'level3', name: 'Level 3 - Supervisor', description: 'Management level support' },
            { id: 'level4', name: 'Level 4 - Executive', description: 'Executive level escalation' }
        ];

        const currentLevel = getCurrentEscalationLevel(ticket);
        const availableLevels = escalationLevels.filter(level =>
            getEscalationLevelValue(level.id) > getEscalationLevelValue(currentLevel)
        );

        if (availableLevels.length === 0) {
            showNotification('Ticket is already at maximum escalation level', 'warning');
            return;
        }

        const modalHtml = `
            <div id="escalation-modal" class="modal">
                <div class="modal-content large">
                    <div class="modal-header">
                        <h3>Escalate Ticket #${ticket.id}</h3>
                        <button class="modal-close" onclick="closeEscalationModal()">×</button>
                    </div>
                    <div class="modal-body">
                        <div class="escalation-info">
                            <div class="ticket-summary">
                                <h4>${escapeHtml(ticket.subject)}</h4>
                                <div class="ticket-meta">
                                    <span class="current-level">Current Level: ${getEscalationLevelName(currentLevel)}</span>
                                    <span class="priority">Priority: ${formatPriority(ticket.priority)}</span>
                                    <span class="age">Age: ${getTicketAge(ticket.created_at)}</span>
                                </div>
                            </div>

                            <div class="escalation-reasons">
                                <h4>Escalation Reason *</h4>
                                <div class="reason-options">
                                    <label class="reason-option">
                                        <input type="radio" name="escalation-reason" value="complex_issue" checked>
                                        <span>Complex technical issue</span>
                                    </label>
                                    <label class="reason-option">
                                        <input type="radio" name="escalation-reason" value="customer_frustration">
                                        <span>High customer frustration</span>
                                    </label>
                                    <label class="reason-option">
                                        <input type="radio" name="escalation-reason" value="sla_breach">
                                        <span>SLA breach risk</span>
                                    </label>
                                    <label class="reason-option">
                                        <input type="radio" name="escalation-reason" value="business_impact">
                                        <span>Business impact</span>
                                    </label>
                                    <label class="reason-option">
                                        <input type="radio" name="escalation-reason" value="other">
                                        <span>Other</span>
                                    </label>
                                </div>
                            </div>

                            <div class="escalation-levels">
                                <h4>Select Escalation Level *</h4>
                                <div class="level-options">
                                    ${availableLevels.map(level => `
                                        <div class="level-option ${level.id === availableLevels[0].id ? 'recommended' : ''}"
                                             data-level="${level.id}">
                                            <div class="level-header">
                                                <div class="level-radio">
                                                    <input type="radio" name="escalation-level"
                                                           value="${level.id}"
                                                           ${level.id === availableLevels[0].id ? 'checked' : ''}>
                                                </div>
                                                <div class="level-info">
                                                    <h5>${level.name}</h5>
                                                    <p>${level.description}</p>
                                                </div>
                                                ${level.id === availableLevels[0].id ? '<span class="recommended-badge">Recommended</span>' : ''}
                                            </div>
                                            <div class="level-details">
                                                <div class="response-time">Expected response: ${getLevelResponseTime(level.id)}</div>
                                                <div class="escalation-benefits">${getLevelBenefits(level.id)}</div>
                                            </div>
                                        </div>
                                    `).join('')}
                                </div>
                            </div>

                            <div class="escalation-details">
                                <h4>Additional Details</h4>
                                <div class="form-group">
                                    <label for="escalation-notes">Escalation Notes *</label>
                                    <textarea id="escalation-notes" class="form-input" rows="4"
                                              placeholder="Provide details about why this ticket needs escalation..."></textarea>
                                </div>

                                <div class="form-group">
                                    <label>
                                        <input type="checkbox" id="urgent-escalation" onchange="toggleUrgentOptions()">
                                        This is an urgent escalation requiring immediate attention
                                    </label>
                                </div>

                                <div id="urgent-options" class="urgent-options" style="display: none;">
                                    <div class="form-group">
                                        <label for="contact-method">Preferred Contact Method</label>
                                        <select id="contact-method" class="form-input">
                                            <option value="email">Email</option>
                                            <option value="phone">Phone</option>
                                            <option value="chat">Live Chat</option>
                                        </select>
                                    </div>
                                    <div class="form-group">
                                        <label for="business-impact">Business Impact</label>
                                        <select id="business-impact" class="form-input">
                                            <option value="low">Low</option>
                                            <option value="medium">Medium</option>
                                            <option value="high">High</option>
                                            <option value="critical">Critical</option>
                                        </select>
                                    </div>
                                </div>
                            </div>
                        </div>

                        <div class="escalation-actions">
                            <button type="button" onclick="closeEscalationModal()" class="btn secondary">Cancel</button>
                            <button type="button" onclick="confirmEscalation(${ticket.id})" class="btn primary">
                                Escalate Ticket
                            </button>
                        </div>
                    </div>
                </div>
            </div>
        `;

        document.body.insertAdjacentHTML('beforeend', modalHtml);
        document.getElementById('escalation-modal').style.display = 'block';
        document.body.classList.add('modal-open');
    }

    function getCurrentEscalationLevel(ticket) {
        // Determine current escalation level based on ticket properties
        if (ticket.escalation_level) {
            return ticket.escalation_level;
        }

        // Default logic based on assignment and priority
        if (ticket.priority === 'urgent') return 'level2';
        if (ticket.agent_name && ticket.priority === 'high') return 'level1';
        return 'level1';
    }

    function getEscalationLevelValue(level) {
        const values = { 'level1': 1, 'level2': 2, 'level3': 3, 'level4': 4 };
        return values[level] || 1;
    }

    function getEscalationLevelName(level) {
        const names = {
            'level1': 'Standard Support',
            'level2': 'Senior Agent',
            'level3': 'Supervisor',
            'level4': 'Executive'
        };
        return names[level] || 'Unknown';
    }

    function getLevelResponseTime(level) {
        const times = {
            'level1': '< 4 hours',
            'level2': '< 2 hours',
            'level3': '< 1 hour',
            'level4': '< 30 minutes'
        };
        return times[level] || 'TBD';
    }

    function getLevelBenefits(level) {
        const benefits = {
            'level1': 'Experienced agent with specialized knowledge',
            'level2': 'Senior agent with advanced troubleshooting skills',
            'level3': 'Management oversight and resource allocation',
            'level4': 'Executive level attention and priority handling'
        };
        return benefits[level] || '';
    }

    function getTicketAge(createdAt) {
        const now = new Date();
        const created = new Date(createdAt);
        const diffMs = now - created;
        const diffHours = Math.floor(diffMs / (1000 * 60 * 60));
        const diffDays = Math.floor(diffHours / 24);

        if (diffDays > 0) {
            return `${diffDays} day${diffDays > 1 ? 's' : ''} ago`;
        } else if (diffHours > 0) {
            return `${diffHours} hour${diffHours > 1 ? 's' : ''} ago`;
        } else {
            const diffMinutes = Math.floor(diffMs / (1000 * 60));
            return `${diffMinutes} minute${diffMinutes > 1 ? 's' : ''} ago`;
        }
    }

    function toggleUrgentOptions() {
        const urgentOptions = document.getElementById('urgent-options');
        const isUrgent = document.getElementById('urgent-escalation').checked;

        if (urgentOptions) {
            urgentOptions.style.display = isUrgent ? 'block' : 'none';
        }
    }

    async function confirmEscalation(ticketId) {
        const reason = document.querySelector('input[name="escalation-reason"]:checked')?.value;
        const level = document.querySelector('input[name="escalation-level"]:checked')?.value;
        const notes = document.getElementById('escalation-notes')?.value?.trim();
        const isUrgent = document.getElementById('urgent-escalation')?.checked;
        const contactMethod = document.getElementById('contact-method')?.value;
        const businessImpact = document.getElementById('business-impact')?.value;

        // Validation
        if (!reason) {
            showNotification('Please select an escalation reason', 'warning');
            return;
        }

        if (!level) {
            showNotification('Please select an escalation level', 'warning');
            return;
        }

        if (!notes) {
            showNotification('Please provide escalation notes', 'warning');
            return;
        }

        const escalationData = {
            ticket_id: ticketId,
            reason: reason,
            target_level: level,
            notes: notes,
            is_urgent: isUrgent,
            contact_method: isUrgent ? contactMethod : null,
            business_impact: isUrgent ? businessImpact : null,
            escalated_by: state.currentUser.id
        };

        try {
            const response = await apiCall('/support/tickets/escalate', {
                method: 'POST',
                body: JSON.stringify(escalationData)
            });

            if (response.success) {
                showNotification(`Ticket escalated to ${getEscalationLevelName(level)}`, 'success');
                closeEscalationModal();

                // Refresh current view
                if (state.currentPage === 'tickets') {
                    loadTickets();
                }

                // Send notification to escalated agent/manager
                if (response.data.notified_agents) {
                    showNotification(`Notification sent to ${response.data.notified_agents.length} agent(s)`, 'info');
                }
            } else {
                throw new Error(response.message || 'Escalation failed');
            }
        } catch (error) {
            console.error('Failed to escalate ticket:', error);
            showNotification('Failed to escalate ticket. Please try again.', 'error');
        }
    }

    function closeEscalationModal() {
        const modal = document.getElementById('escalation-modal');
        if (modal) {
            modal.remove();
            document.body.classList.remove('modal-open');
        }
    }

    // Priority Management
    async function updateTicketPriority(ticketId, newPriority) {
        try {
            const response = await apiCall(`/support/tickets/${ticketId}/priority`, {
                method: 'PUT',
                body: JSON.stringify({
                    priority: newPriority,
                    updated_by: state.currentUser.id
                })
            });

            if (response.success) {
                showNotification(`Priority updated to ${formatPriority(newPriority)}`, 'success');

                // Update UI
                updateTicketPriorityUI(ticketId, newPriority);

                // Refresh current view
                if (state.currentPage === 'tickets') {
                    loadTickets();
                }
            } else {
                throw new Error(response.message || 'Priority update failed');
            }
        } catch (error) {
            console.error('Failed to update priority:', error);
            showNotification('Failed to update priority', 'error');
        }
    }

    function updateTicketPriorityUI(ticketId, newPriority) {
        const ticketRow = document.querySelector(`[data-ticket-id="${ticketId}"]`);
        if (ticketRow) {
            const priorityCell = ticketRow.querySelector('td:nth-child(6)');
            if (priorityCell) {
                priorityCell.innerHTML = `<span class="priority-badge ${getPriorityClass(newPriority)}">${formatPriority(newPriority)}</span>`;
            }
        }
    }

    // Enhanced SLA Monitoring and Alerts System
    async function loadSLAMonitoring() {
        try {
            // Load SLA data in parallel
            const [
                slaMetrics,
                slaBreaches,
                slaCompliance,
                slaTrends,
                slaConfig
            ] = await Promise.all([
                loadSLAMetrics(),
                loadSLABreaches(),
                loadSLACompliance(),
                loadSLATrends(),
                loadSLAConfiguration()
            ]);

            // Update UI with SLA data
            renderSLAMetrics(slaMetrics);
            renderSLABreaches(slaBreaches);
            renderSLACompliance(slaCompliance);
            renderSLATrends(slaTrends);
            renderSLAConfiguration(slaConfig);

        } catch (error) {
            console.error('Failed to load SLA monitoring data:', error);
            showError('Failed to load SLA monitoring data');
        }
    }

    async function loadSLAMetrics() {
        const response = await apiCall('/support/sla/metrics');
        return response.data;
    }

    async function loadSLABreaches() {
        const response = await apiCall('/support/sla/breaches');
        return response.data;
    }

    async function loadSLACompliance() {
        const response = await apiCall('/support/sla/compliance');
        return response.data;
    }

    async function loadSLATrends() {
        const response = await apiCall('/support/sla/trends');
        return response.data;
    }

    async function loadSLAConfiguration() {
        const response = await apiCall('/support/sla/configuration');
        return response.data;
    }

    function renderSLAMetrics(metrics) {
        const container = document.getElementById('sla-metrics');
        if (!container) return;

        const metricsHtml = `
            <div class="sla-metrics-grid">
                <div class="sla-metric-card">
                    <div class="metric-header">
                        <h4>Overall SLA Compliance</h4>
                        <div class="metric-value ${getComplianceClass(metrics.overall_compliance)}">
                            ${Math.round(metrics.overall_compliance * 100)}%
                        </div>
                    </div>
                    <div class="metric-details">
                        <div class="compliance-breakdown">
                            <div class="compliance-item">
                                <span class="label">First Response:</span>
                                <span class="value ${getComplianceClass(metrics.first_response_compliance)}">
                                    ${Math.round(metrics.first_response_compliance * 100)}%
                                </span>
                            </div>
                            <div class="compliance-item">
                                <span class="label">Resolution:</span>
                                <span class="value ${getComplianceClass(metrics.resolution_compliance)}">
                                    ${Math.round(metrics.resolution_compliance * 100)}%
                                </span>
                            </div>
                            <div class="compliance-item">
                                <span class="label">Update Frequency:</span>
                                <span class="value ${getComplianceClass(metrics.update_compliance)}">
                                    ${Math.round(metrics.update_compliance * 100)}%
                                </span>
                            </div>
                        </div>
                    </div>
                </div>

                <div class="sla-metric-card">
                    <div class="metric-header">
                        <h4>Active SLA Breaches</h4>
                        <div class="metric-value ${metrics.active_breaches > 0 ? 'breach' : 'good'}">
                            ${metrics.active_breaches}
                        </div>
                    </div>
                    <div class="metric-details">
                        <div class="breach-breakdown">
                            <div class="breach-item">
                                <span class="label">Critical:</span>
                                <span class="value">${metrics.critical_breaches}</span>
                            </div>
                            <div class="breach-item">
                                <span class="label">Warning:</span>
                                <span class="value">${metrics.warning_breaches}</span>
                            </div>
                            <div class="breach-item">
                                <span class="label">At Risk:</span>
                                <span class="value">${metrics.at_risk_breaches}</span>
                            </div>
                        </div>
                    </div>
                </div>

                <div class="sla-metric-card">
                    <div class="metric-header">
                        <h4>Average Response Time</h4>
                        <div class="metric-value">
                            ${formatTime(metrics.avg_response_time)}
                        </div>
                    </div>
                    <div class="metric-details">
                        <div class="response-breakdown">
                            <div class="response-item">
                                <span class="label">Target:</span>
                                <span class="value">${formatTime(metrics.target_response_time)}</span>
                            </div>
                            <div class="response-item">
                                <span class="label">Status:</span>
                                <span class="value ${metrics.avg_response_time <= metrics.target_response_time ? 'good' : 'breach'}">
                                    ${metrics.avg_response_time <= metrics.target_response_time ? 'On Target' : 'Behind'}
                                </span>
                            </div>
                        </div>
                    </div>
                </div>

                <div class="sla-metric-card">
                    <div class="metric-header">
                        <h4>Average Resolution Time</h4>
                        <div class="metric-value">
                            ${formatTime(metrics.avg_resolution_time)}
                        </div>
                    </div>
                    <div class="metric-details">
                        <div class="resolution-breakdown">
                            <div class="resolution-item">
                                <span class="label">Target:</span>
                                <span class="value">${formatTime(metrics.target_resolution_time)}</span>
                            </div>
                            <div class="resolution-item">
                                <span class="label">Status:</span>
                                <span class="value ${metrics.avg_resolution_time <= metrics.target_resolution_time ? 'good' : 'breach'}">
                                    ${metrics.avg_resolution_time <= metrics.target_resolution_time ? 'On Target' : 'Behind'}
                                </span>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        `;

        container.innerHTML = metricsHtml;
    }

    function getComplianceClass(compliance) {
        if (compliance >= 0.95) return 'excellent';
        if (compliance >= 0.90) return 'good';
        if (compliance >= 0.80) return 'warning';
        return 'breach';
    }

    function renderSLABreaches(breaches) {
        const container = document.getElementById('sla-breaches');
        if (!container) return;

        if (!breaches || breaches.length === 0) {
            container.innerHTML = '<div class="no-breaches">No active SLA breaches</div>';
            return;
        }

        const breachesHtml = `
            <div class="sla-breaches-list">
                ${breaches.map(breach => `
                    <div class="sla-breach-item ${breach.severity}" data-ticket-id="${breach.ticket_id}">
                        <div class="breach-header">
                            <div class="breach-info">
                                <span class="ticket-id">Ticket #${breach.ticket_id}</span>
                                <span class="breach-type">${formatBreachType(breach.breach_type)}</span>
                                <span class="breach-severity">${breach.severity}</span>
                            </div>
                            <div class="breach-time">
                                <span class="breached-since">${getTimeSinceBreach(breach.breach_time)}</span>
                            </div>
                        </div>

                        <div class="breach-details">
                            <div class="breach-subject">${escapeHtml(breach.subject)}</div>
                            <div class="breach-metrics">
                                <div class="metric">
                                    <span class="label">Target:</span>
                                    <span class="value">${formatTime(breach.target_time)}</span>
                                </div>
                                <div class="metric">
                                    <span class="label">Elapsed:</span>
                                    <span class="value">${formatTime(breach.elapsed_time)}</span>
                                </div>
                                <div class="metric">
                                    <span class="label">Overdue:</span>
                                    <span class="value">${formatTime(breach.overdue_time)}</span>
                                </div>
                            </div>
                        </div>

                        <div class="breach-actions">
                            <button onclick="viewTicketDetail(${breach.ticket_id})" class="btn secondary small">View Ticket</button>
                            <button onclick="escalateTicket(${breach.ticket_id})" class="btn warning small">Escalate</button>
                            <button onclick="acknowledgeBreach(${breach.id})" class="btn primary small">Acknowledge</button>
                        </div>
                    </div>
                `).join('')}
            </div>
        `;

        container.innerHTML = breachesHtml;
    }

    function formatBreachType(type) {
        const types = {
            'first_response': 'First Response',
            'resolution': 'Resolution',
            'update_frequency': 'Update Frequency',
            'escalation': 'Escalation'
        };
        return types[type] || type;
    }

    function getTimeSinceBreach(breachTime) {
        const now = new Date();
        const breach = new Date(breachTime);
        const diffMs = now - breach;
        const diffHours = Math.floor(diffMs / (1000 * 60 * 60));
        const diffMinutes = Math.floor((diffMs % (1000 * 60 * 60)) / (1000 * 60));

        if (diffHours > 0) {
            return `${diffHours}h ${diffMinutes}m overdue`;
        } else {
            return `${diffMinutes}m overdue`;
        }
    }

    function renderSLACompliance(compliance) {
        const container = document.getElementById('sla-compliance');
        if (!container) return;

        const complianceHtml = `
            <div class="sla-compliance-overview">
                <div class="compliance-chart">
                    <div class="compliance-gauge">
                        <div class="gauge-background"></div>
                        <div class="gauge-fill" style="transform: rotate(${(compliance.overall * 180) - 90}deg)"></div>
                        <div class="gauge-value">${Math.round(compliance.overall * 100)}%</div>
                    </div>
                    <div class="compliance-label">Overall Compliance</div>
                </div>

                <div class="compliance-breakdown">
                    <div class="compliance-category">
                        <h5>By Priority</h5>
                        <div class="category-metrics">
                            ${Object.entries(compliance.by_priority).map(([priority, value]) => `
                                <div class="category-item">
                                    <span class="category-name">${formatPriority(priority)}</span>
                                    <span class="category-value ${getComplianceClass(value)}">
                                        ${Math.round(value * 100)}%
                                    </span>
                                </div>
                            `).join('')}
                        </div>
                    </div>

                    <div class="compliance-category">
                        <h5>By Category</h5>
                        <div class="category-metrics">
                            ${Object.entries(compliance.by_category).slice(0, 5).map(([category, value]) => `
                                <div class="category-item">
                                    <span class="category-name">${escapeHtml(category)}</span>
                                    <span class="category-value ${getComplianceClass(value)}">
                                        ${Math.round(value * 100)}%
                                    </span>
                                </div>
                            `).join('')}
                        </div>
                    </div>

                    <div class="compliance-category">
                        <h5>By Agent</h5>
                        <div class="category-metrics">
                            ${Object.entries(compliance.by_agent).slice(0, 5).map(([agent, value]) => `
                                <div class="category-item">
                                    <span class="category-name">${escapeHtml(agent)}</span>
                                    <span class="category-value ${getComplianceClass(value)}">
                                        ${Math.round(value * 100)}%
                                    </span>
                                </div>
                            `).join('')}
                        </div>
                    </div>
                </div>
            </div>
        `;

        container.innerHTML = complianceHtml;
    }

    function renderSLATrends(trends) {
        const container = document.getElementById('sla-trends');
        if (!container) return;

        if (!trends || !trends.points || trends.points.length === 0) {
            container.innerHTML = '<div class="empty-state"><p>No tracked tickets in the last 30 days</p></div>';
            return;
        }

        const trendsHtml = `
            <div class="sla-trends-chart">
                <div class="trends-header">
                    <h4>SLA Compliance Trends</h4>
                    <div class="trends-period-selector">
                        <button onclick="changeTrendsPeriod('7d')" class="period-btn active" data-period="7d">7 Days</button>
                        <button onclick="changeTrendsPeriod('30d')" class="period-btn" data-period="30d">30 Days</button>
                        <button onclick="changeTrendsPeriod('90d')" class="period-btn" data-period="90d">90 Days</button>
                    </div>
                </div>

                <div class="trends-chart-container">
                    <div class="compliance-trend-line">
                        <div class="trend-points">
                            ${trends.points.map((point, index) => `
                                <div class="trend-point"
                                     style="left: ${(index / (trends.points.length - 1)) * 100}%;
                                            bottom: ${point.compliance * 100}%"
                                     title="${point.date}: ${Math.round(point.compliance * 100)}%">
                                    <div class="point-value">${Math.round(point.compliance * 100)}%</div>
                                </div>
                            `).join('')}
                        </div>
                        <svg class="trend-line" viewBox="0 0 100 100" preserveAspectRatio="none">
                            <polyline
                                fill="none"
                                stroke="#2196F3"
                                stroke-width="2"
                                points="${trends.points.map((point, index) =>
                                    `${(index / (trends.points.length - 1)) * 100},${100 - (point.compliance * 100)}`
                                ).join(' ')}"
                            />
                        </svg>
                    </div>

                    <div class="trend-metrics">
                        <div class="trend-metric">
                            <span class="metric-label">Trend:</span>
                            <span class="metric-value ${trends.overall_trend > 0 ? 'positive' : 'negative'}">${trends.overall_trend === null ? '—' : (trends.overall_trend > 0 ? '↗' : '↘') + ' ' + Math.abs(trends.overall_trend) + '%'}</span>
                        </div>
                        <div class="trend-metric">
                            <span class="metric-label">Best Day:</span>
                            <span class="metric-value">${trends.best_day === null ? '—' : Math.round(trends.best_day * 100) + '%'}</span>
                        </div>
                        <div class="trend-metric">
                            <span class="metric-label">Worst Day:</span>
                            <span class="metric-value">${trends.worst_day === null ? '—' : Math.round(trends.worst_day * 100) + '%'}</span>
                        </div>
                    </div>
                </div>
            </div>
        `;

        container.innerHTML = trendsHtml;
    }

    // SLA policies: one row per category and priority. Only the two targets are editable; the
    // escalation, update-frequency and alert sections were removed because the backend has no
    // data for them.
    function renderSLAConfiguration(config) {
        const container = document.getElementById('sla-configuration');
        if (!container) return;

        const policies = (config && config.policies) || [];
        if (policies.length === 0) {
            container.innerHTML = '<div class="empty-state"><p>No SLA policies defined</p></div>';
            return;
        }

        const rows = policies.map(p => `
            <tr data-policy-id="${p.id}">
                <td>${escapeHtml(p.category_name)}</td>
                <td>${formatPriority(p.priority)}</td>
                <td><input type="number" class="config-input" data-field="response_time_hours"
                           data-original="${p.response_time_hours}" value="${p.response_time_hours}" min="1" max="720"></td>
                <td><input type="number" class="config-input" data-field="resolution_time_hours"
                           data-original="${p.resolution_time_hours}" value="${p.resolution_time_hours}" min="1" max="2160"></td>
            </tr>`).join('');

        container.innerHTML = `
            <div class="sla-config-editor">
                <div class="config-header">
                    <h4>SLA Targets</h4>
                    <button onclick="saveSLAConfiguration()" class="btn primary small">Save Changes</button>
                </div>
                <div class="config-status" id="sla-config-status"></div>
                <table class="sla-policy-table">
                    <thead>
                        <tr><th>Category</th><th>Priority</th><th>Response (hours)</th><th>Resolution (hours)</th></tr>
                    </thead>
                    <tbody>${rows}</tbody>
                </table>
            </div>`;
    }

    // Save only the rows whose values changed. Each row is one policy; the API rejects a
    // resolution time shorter than the response time, and the message says so.
    async function saveSLAConfiguration() {
        const status = document.getElementById('sla-config-status');
        const setStatus = (text) => { if (status) status.textContent = text; };

        const changed = [...document.querySelectorAll('[data-policy-id]')].map(row => {
            const body = {};
            let dirty = false;
            row.querySelectorAll('input[data-field]').forEach(input => {
                body[input.dataset.field] = Number(input.value);
                if (String(input.value) !== input.dataset.original) dirty = true;
            });
            return dirty ? { id: row.dataset.policyId, body } : null;
        }).filter(Boolean);

        if (changed.length === 0) {
            setStatus('No changes to save.');
            return;
        }

        try {
            for (const { id, body } of changed) {
                await apiCall(`/support/sla/policies/${id}`, { method: 'PUT', body: JSON.stringify(body) });
            }
            setStatus(`Saved ${changed.length} SLA ${changed.length === 1 ? 'policy' : 'policies'}.`);
            await loadSLAConfiguration().then(renderSLAConfiguration);
        } catch (error) {
            console.error('Failed to save SLA configuration:', error);
            setStatus('Could not save. Check that resolution time is not shorter than response time.');
        }
    }
    window.saveSLAConfiguration = saveSLAConfiguration;

    // SLA Alert Management
    function setupSLAAlerts() {
        // Set up real-time SLA breach monitoring
        if (state.isOnline) {
            setupSLAWebSocket();
        }

        // Check for SLA breaches every 5 minutes
        setInterval(checkSLABreaches, 5 * 60 * 1000);

        // Initial check
        checkSLABreaches();
    }

    function setupSLAWebSocket() {
        // WebSocket setup for real-time SLA alerts
        // Implementation would establish WebSocket connection for real-time SLA monitoring
    }

    async function checkSLABreaches() {
        try {
            const response = await apiCall('/support/sla/breaches');
            const breaches = response.data || [];

            if (breaches.length > 0) {
                handleSLABreaches(breaches);
            }

            // Update SLA metrics
            updateSLAMetricsDisplay();
        } catch (error) {
            console.error('Failed to check SLA breaches:', error);
        }
    }

    function handleSLABreaches(breaches) {
        breaches.forEach(breach => {
            // Show urgent notification for SLA breaches
            showSLABreachNotification(breach);

            // Update ticket status in UI if visible
            updateTicketSLABreach(breach.ticket_id, breach);

            // Add to active breaches list
            addToActiveBreaches(breach);
        });
    }

    function showSLABreachNotification(breach) {
        const severity = breach.severity || 'warning';
        const title = `SLA Breach: ${formatBreachType(breach.breach_type)}`;
        const message = `Ticket #${breach.ticket_id} - ${breach.subject}`;

        showNotification(`${title}: ${message}`, severity);

        // Play alert sound for critical breaches
        if (severity === 'critical') {
            playAlertSound();
        }
    }

    function playAlertSound() {
        // Short two-tone beep for critical SLA breaches (Web Audio; no embedded audio data)
        try {
            const Ctx = window.AudioContext || window.webkitAudioContext;
            if (!Ctx) return;
            const ctx = new Ctx();
            [0, 0.25].forEach(offset => {
                const osc = ctx.createOscillator();
                const gain = ctx.createGain();
                osc.type = 'sine';
                osc.frequency.value = 880;
                gain.gain.value = 0.15;
                osc.connect(gain).connect(ctx.destination);
                osc.start(ctx.currentTime + offset);
                osc.stop(ctx.currentTime + offset + 0.15);
            });
        } catch (error) {
            console.warn('Alert sound unavailable:', error);
        }
    }

    // Automated Escalation Rules
    function setupAutomatedEscalation() {
        // Check for tickets that need automatic escalation
        setInterval(checkAutomatedEscalation, 15 * 60 * 1000); // Every 15 minutes

        // Initial check
        checkAutomatedEscalation();
    }

    async function checkAutomatedEscalation() {
        try {
            const response = await apiCall('/support/escalation/auto-check');
            const escalations = response.data || [];

            escalations.forEach(escalation => {
                showNotification(
                    `Auto-escalated: Ticket #${escalation.ticket_id} to ${getEscalationLevelName(escalation.level)}`,
                    'warning'
                );
            });

            // Refresh data if there were escalations
            if (escalations.length > 0) {
                if (state.currentPage === 'tickets') {
                    loadTickets();
                } else if (state.currentPage === 'queue') {
                    loadQueue();
                }
            }
        } catch (error) {
            console.error('Failed to check automated escalation:', error);
        }
    }

    // Priority-based Assignment Rules
    async function applyPriorityAssignmentRules() {
        try {
            const response = await apiCall('/support/assignment/priority-rules', {
                method: 'POST'
            });

            if (response.success) {
                const assignments = response.data.assigned_tickets || [];
                if (assignments.length > 0) {
                    showNotification(`Auto-assigned ${assignments.length} high-priority tickets`, 'info');

                    // Refresh current view
                    if (state.currentPage === 'tickets') {
                        loadTickets();
                    } else if (state.currentPage === 'queue') {
                        loadQueue();
                    }
                }
            }
        } catch (error) {
            console.error('Failed to apply priority assignment rules:', error);
        }
    }

    // Escalation History and Tracking
    async function viewEscalationHistory(ticketId) {
        try {
            const response = await apiCall(`/support/tickets/${ticketId}/escalation-history`);
            const history = response.data || [];

            showEscalationHistoryModal(ticketId, history);
        } catch (error) {
            console.error('Failed to load escalation history:', error);
            showNotification('Failed to load escalation history', 'error');
        }
    }

    function showEscalationHistoryModal(ticketId, history) {
        const modalHtml = `
            <div id="escalation-history-modal" class="modal">
                <div class="modal-content large">
                    <div class="modal-header">
                        <h3>Escalation History - Ticket #${ticketId}</h3>
                        <button class="modal-close" onclick="closeEscalationHistoryModal()">×</button>
                    </div>
                    <div class="modal-body">
                        ${history.length === 0 ?
                            '<div class="no-history">No escalation history available</div>' :
                            `
                                <div class="escalation-timeline">
                                    ${history.map((item, index) => `
                                        <div class="timeline-item">
                                            <div class="timeline-marker ${item.level}"></div>
                                            <div class="timeline-content">
                                                <div class="timeline-header">
                                                    <span class="escalation-level">${getEscalationLevelName(item.level)}</span>
                                                    <span class="escalation-date">${formatDate(item.created_at)}</span>
                                                </div>
                                                <div class="timeline-details">
                                                    <div class="escalation-reason">
                                                        <strong>Reason:</strong> ${formatEscalationReason(item.reason)}
                                                    </div>
                                                    <div class="escalation-notes">
                                                        <strong>Notes:</strong> ${escapeHtml(item.notes)}
                                                    </div>
                                                    <div class="escalation-by">
                                                        <strong>Escalated by:</strong> ${escapeHtml(item.escalated_by_name)}
                                                    </div>
                                                    ${item.is_urgent ? '<span class="urgent-badge">Urgent</span>' : ''}
                                                </div>
                                            </div>
                                        </div>
                                    `).join('')}
                                </div>
                            `
                        }
                    </div>
                </div>
            </div>
        `;

        document.body.insertAdjacentHTML('beforeend', modalHtml);
        document.getElementById('escalation-history-modal').style.display = 'block';
        document.body.classList.add('modal-open');
    }

    function formatEscalationReason(reason) {
        const reasons = {
            'complex_issue': 'Complex Technical Issue',
            'customer_frustration': 'High Customer Frustration',
            'sla_breach': 'SLA Breach Risk',
            'business_impact': 'Business Impact',
            'other': 'Other'
        };
        return reasons[reason] || reason;
    }

    function closeEscalationHistoryModal() {
        const modal = document.getElementById('escalation-history-modal');
        if (modal) {
            modal.remove();
            document.body.classList.remove('modal-open');
        }
    }

    // Initialize escalation and priority management features
    function initEscalationManagement() {
        setupSLAMonitoring();
        setupAutomatedEscalation();

        // Apply priority rules on initialization
        setTimeout(applyPriorityAssignmentRules, 2000);
    }

    // Initialize drag and drop when DOM is ready
    function init() {
        cacheElements();
        setupEventListeners();
        loadInitialData();
        setupWebSocket();
        setupPeriodicRefresh();
        setupOfflineDetection();

        // Initialize drag and drop
        initDragAndDrop();

        // Show the app
        document.getElementById('loading-screen').style.display = 'none';
        document.getElementById('app').style.display = 'flex';
    }

    // Enhanced Analytics and Performance Metrics
    async function loadAnalytics() {
        try {
            const period = document.getElementById('analytics-period')?.value || '30d';

            // Load multiple analytics datasets in parallel
            const [
                performanceData,
                trendsData,
                agentMetrics,
                slaData,
                satisfactionData
            ] = await Promise.all([
                loadPerformanceMetrics(period),
                loadTicketTrends(period),
                loadAgentPerformanceMetrics(period),
                loadSLAAnalytics(period),
                loadSatisfactionAnalytics(period)
            ]);

            // Update UI with analytics data
            updatePerformanceMetrics(performanceData);
            renderTrendsChart(trendsData);
            renderAgentPerformanceTable(agentMetrics);
            updateSLACompliance(slaData);
            renderSatisfactionChart(satisfactionData);

        } catch (error) {
            console.error('Failed to load analytics:', error);
            showError('Failed to load analytics data');
        }
    }

    async function loadPerformanceMetrics(period) {
        const response = await apiCall(`/support/analytics/performance?period=${period}`);
        return response.data;
    }

    async function loadTicketTrends(period) {
        const response = await apiCall(`/support/analytics/trends?period=${period}`);
        return response.data;
    }

    async function loadAgentPerformanceMetrics(period) {
        const response = await apiCall(`/support/analytics/agent-performance?period=${period}`);
        return response.data;
    }

    async function loadSLAAnalytics(period) {
        const response = await apiCall(`/support/analytics/sla-compliance?period=${period}`);
        return response.data;
    }

    async function loadSatisfactionAnalytics(period) {
        const response = await apiCall(`/support/analytics/satisfaction?period=${period}`);
        return response.data;
    }

    function updatePerformanceMetrics(data) {
        // Update key performance indicators
        updateMetric('avg-first-response', data.avgFirstResponse, 'minutes');
        updateMetric('resolution-rate', data.resolutionRate, '%');
        updateMetric('csat-score', data.csatScore, '%');

        // Update trend indicators
        updateTrend('response-trend', data.responseTrend);
        updateTrend('resolution-trend', data.resolutionTrend);
        updateTrend('csat-trend', data.csatTrend);
    }

    function updateMetric(elementId, value, unit = '') {
        const element = document.getElementById(elementId);
        if (element) {
            element.textContent = formatMetricValue(value, unit);
        }
    }

    function updateTrend(elementId, trend) {
        const element = document.getElementById(elementId);
        if (element) {
            const target = trend.target ? `Target: ${trend.target}` : '';
            const status = trend.status || 'neutral';
            element.textContent = target;
            element.className = `metric-trend ${status}`;
        }
    }

    function formatMetricValue(value, unit) {
        if (typeof value !== 'number') return value;

        switch (unit) {
            case 'minutes':
                return value < 60 ? `${Math.round(value)}m` : `${Math.round(value / 60)}h ${Math.round(value % 60)}m`;
            case '%':
                return `${Math.round(value * 100)}%`;
            default:
                return value.toLocaleString();
        }
    }

    function renderTrendsChart(data) {
        const chartContainer = document.getElementById('trends-chart');
        if (!chartContainer) return;

        // Create a simple SVG chart for ticket trends
        const chartHtml = createTrendsChartSVG(data);
        chartContainer.innerHTML = chartHtml;
    }

    function createTrendsChartSVG(data) {
        const width = 800;
        const height = 300;
        const padding = 40;

        if (!data || !data.points || data.points.length === 0) {
            return '<div class="chart-placeholder">No trend data available</div>';
        }

        const points = data.points;
        const maxValue = Math.max(...points.map(p => p.value));
        const minValue = Math.min(...points.map(p => p.value));

        // Create SVG path for the trend line
        let pathData = '';
        points.forEach((point, index) => {
            const x = padding + (index / (points.length - 1)) * (width - 2 * padding);
            const y = height - padding - ((point.value - minValue) / (maxValue - minValue)) * (height - 2 * padding);

            if (index === 0) {
                pathData += `M ${x} ${y}`;
            } else {
                pathData += ` L ${x} ${y}`;
            }
        });

        return `
            <svg width="${width}" height="${height}" class="trends-chart">
                <defs>
                    <linearGradient id="trendGradient" x1="0%" y1="0%" x2="0%" y2="100%">
                        <stop offset="0%" style="stop-color:#2196F3;stop-opacity:0.3" />
                        <stop offset="100%" style="stop-color:#2196F3;stop-opacity:0.1" />
                    </linearGradient>
                </defs>

                <!-- Grid lines -->
                <g class="grid">
                    ${Array.from({length: 5}, (_, i) => {
                        const y = padding + (i * (height - 2 * padding) / 4);
                        return `<line x1="${padding}" y1="${y}" x2="${width - padding}" y2="${y}" stroke="#e0e0e0" stroke-width="1"/>`;
                    }).join('')}
                </g>

                <!-- Area under the curve -->
                <path d="${pathData} L ${width - padding} ${height - padding} L ${padding} ${height - padding} Z"
                      fill="url(#trendGradient)" />

                <!-- Trend line -->
                <path d="${pathData}" fill="none" stroke="#2196F3" stroke-width="3" />

                <!-- Data points -->
                ${points.map((point, index) => {
                    const x = padding + (index / (points.length - 1)) * (width - 2 * padding);
                    const y = height - padding - ((point.value - minValue) / (maxValue - minValue)) * (height - 2 * padding);
                    return `<circle cx="${x}" cy="${y}" r="4" fill="#2196F3" />`;
                }).join('')}

                <!-- Y-axis labels -->
                <g class="y-labels">
                    ${Array.from({length: 5}, (_, i) => {
                        const value = maxValue - (i * (maxValue - minValue) / 4);
                        const y = padding + (i * (height - 2 * padding) / 4);
                        return `<text x="${padding - 10}" y="${y + 5}" text-anchor="end" font-size="12">${Math.round(value)}</text>`;
                    }).join('')}
                </g>
            </svg>
        `;
    }

    function renderAgentPerformanceTable(data) {
        const tbody = document.getElementById('agent-performance-tbody');
        if (!tbody) return;

        if (!data || data.length === 0) {
            tbody.innerHTML = '<tr><td colspan="5" class="empty-row">No agent performance data available</td></tr>';
            return;
        }

        tbody.innerHTML = data.map(agent => `
            <tr>
                <td>${escapeHtml(agent.name)}</td>
                <td>${agent.ticketsResolved || 0}</td>
                <td>${formatTime(agent.avgResponseTime || 0)}</td>
                <td>${Math.round((agent.csatScore || 0) * 100)}%</td>
                <td>${Math.round((agent.resolutionRate || 0) * 100)}%</td>
            </tr>
        `).join('');
    }

    function updateSLACompliance(data) {
        // Update SLA compliance indicators
        const urgentSLA = document.getElementById('urgent-sla');
        const highSLA = document.getElementById('high-sla');
        const mediumSLA = document.getElementById('medium-sla');
        const lowSLA = document.getElementById('low-sla');

        if (urgentSLA && data.urgent) {
            urgentSLA.value = data.urgent.targetHours;
            urgentSLA.nextElementSibling.textContent = `${Math.round(data.urgent.compliance * 100)}% compliance`;
        }

        if (highSLA && data.high) {
            highSLA.value = data.high.targetHours;
            highSLA.nextElementSibling.textContent = `${Math.round(data.high.compliance * 100)}% compliance`;
        }

        if (mediumSLA && data.medium) {
            mediumSLA.value = data.medium.targetHours;
            mediumSLA.nextElementSibling.textContent = `${Math.round(data.medium.compliance * 100)}% compliance`;
        }

        if (lowSLA && data.low) {
            lowSLA.value = data.low.targetHours;
            lowSLA.nextElementSibling.textContent = `${Math.round(data.low.compliance * 100)}% compliance`;
        }
    }

    function renderSatisfactionChart(data) {
        const chartContainer = document.getElementById('satisfaction-chart');
        if (!chartContainer) return;

        if (!data || !data.distribution) {
            chartContainer.innerHTML = '<div class="chart-placeholder">No satisfaction data available</div>';
            return;
        }

        const total = Object.values(data.distribution).reduce((sum, count) => sum + count, 0);
        const ratings = [5, 4, 3, 2, 1];

        const chartHtml = `
            <div class="satisfaction-chart">
                ${ratings.map(rating => {
                    const count = data.distribution[rating] || 0;
                    const percentage = total > 0 ? (count / total) * 100 : 0;
                    return `
                        <div class="satisfaction-bar">
                            <div class="rating-label">${rating} ⭐</div>
                            <div class="bar-container">
                                <div class="bar-fill" style="width: ${percentage}%"></div>
                            </div>
                            <div class="count-label">${count}</div>
                        </div>
                    `;
                }).join('')}
            </div>
        `;

        chartContainer.innerHTML = chartHtml;
    }

    // Real-time analytics updates
    function setupRealTimeAnalytics() {
        if (!state.isOnline) return;

        // Update analytics every 5 minutes
        setInterval(() => {
            if (state.currentPage === 'analytics' && document.visibilityState === 'visible') {
                loadAnalytics();
            }
        }, 5 * 60 * 1000); // 5 minutes
    }

    // Export analytics data
    async function exportAnalytics() {
        try {
            const period = document.getElementById('analytics-period')?.value || '30d';
            const response = await apiCall(`/support/analytics/export?period=${period}`, {
                method: 'POST',
                body: JSON.stringify({
                    format: 'csv',
                    includeCharts: true
                })
            });

            if (response.success) {
                // Trigger download
                const link = document.createElement('a');
                link.href = response.data.downloadUrl;
                link.download = `support-analytics-${period}-${new Date().toISOString().split('T')[0]}.csv`;
                document.body.appendChild(link);
                link.click();
                document.body.removeChild(link);

                showNotification('Analytics report exported successfully', 'success');
            }
        } catch (error) {
            console.error('Failed to export analytics:', error);
            showNotification('Failed to export analytics report', 'error');
        }
    }

    // Performance monitoring
    function setupPerformanceMonitoring() {
        // Monitor page load times
        window.addEventListener('load', () => {
            const loadTime = performance.now();
            console.log(`Page loaded in ${loadTime}ms`);

            // Send performance data to analytics
            if (state.currentUser) {
                apiCall('/support/analytics/performance-log', {
                    method: 'POST',
                    body: JSON.stringify({
                        user_id: state.currentUser.id,
                        page: state.currentPage,
                        load_time: loadTime,
                        timestamp: new Date().toISOString()
                    })
                }).catch(error => {
                    console.error('Failed to log performance:', error);
                });
            }
        });

        // Monitor user interactions
        let interactionCount = 0;
        document.addEventListener('click', () => {
            interactionCount++;
        });

        // Send interaction data every minute
        setInterval(() => {
            if (interactionCount > 0 && state.currentUser) {
                apiCall('/support/analytics/interaction-log', {
                    method: 'POST',
                    body: JSON.stringify({
                        user_id: state.currentUser.id,
                        page: state.currentPage,
                        interactions: interactionCount,
                        timestamp: new Date().toISOString()
                    })
                }).catch(error => {
                    console.error('Failed to log interactions:', error);
                });
                interactionCount = 0;
            }
        }, 60000); // 1 minute
    }

    // Predictive analytics
    async function loadPredictiveAnalytics() {
        try {
            // No prediction model exists yet, so there is nothing to show
            const predictions = {};

            if (predictions.ticketVolume) {
                renderVolumePrediction(predictions.ticketVolume);
            }

            if (predictions.agentWorkload) {
                renderWorkloadPrediction(predictions.agentWorkload);
            }

        } catch (error) {
            console.error('Failed to load predictive analytics:', error);
        }
    }

    function renderVolumePrediction(data) {
        const container = document.getElementById('volume-prediction');
        if (!container) return;

        const predictionHtml = `
            <div class="prediction-card">
                <h4>Ticket Volume Forecast</h4>
                <div class="prediction-metrics">
                    <div class="metric">
                        <span class="label">Next Hour:</span>
                        <span class="value">${data.nextHour || 0}</span>
                    </div>
                    <div class="metric">
                        <span class="label">Next Day:</span>
                        <span class="value">${data.nextDay || 0}</span>
                    </div>
                    <div class="metric">
                        <span class="label">Peak Hours:</span>
                        <span class="value">${data.peakHours || 'N/A'}</span>
                    </div>
                </div>
                <div class="prediction-confidence">
                    Confidence: ${Math.round((data.confidence || 0) * 100)}%
                </div>
            </div>
        `;

        container.innerHTML = predictionHtml;
    }

    function renderWorkloadPrediction(data) {
        const container = document.getElementById('workload-prediction');
        if (!container) return;

        const predictionHtml = `
            <div class="prediction-card">
                <h4>Agent Workload Forecast</h4>
                <div class="workload-prediction">
                    ${data.agents.map(agent => `
                        <div class="agent-workload-prediction">
                            <span class="agent-name">${escapeHtml(agent.name)}</span>
                            <div class="workload-indicator ${agent.predictedWorkload > 100 ? 'overloaded' : 'normal'}">
                                <div class="workload-fill" style="width: ${Math.min(agent.predictedWorkload, 100)}%"></div>
                            </div>
                            <span class="workload-value">${Math.round(agent.predictedWorkload)}%</span>
                        </div>
                    `).join('')}
                </div>
            </div>
        `;

        container.innerHTML = predictionHtml;
    }

    // Initialize analytics features
    function initAnalytics() {
        setupRealTimeAnalytics();
        setupPerformanceMonitoring();
        loadPredictiveAnalytics();
    }

    // Enhanced Team Management Interface
    async function loadTeam() {
        try {
            // Load team data in parallel
            const [
                teamMembers,
                teamStats,
                roles,
                schedules,
                performance
            ] = await Promise.all([
                loadTeamMembers(),
                loadTeamStats(),
                loadRolesAndPermissions(),
                loadTeamSchedules(),
                loadTeamPerformance()
            ]);

            // Update UI with team data
            renderTeamMembers(teamMembers);
            updateTeamStats(teamStats);
            renderRolesAndPermissions(roles);
            renderTeamSchedules(schedules);
            renderTeamPerformance(performance);

        } catch (error) {
            console.error('Failed to load team data:', error);
            showError('Failed to load team data');
        }
    }

    async function loadTeamMembers() {
        const response = await apiCall('/support/team/members');
        return response.data;
    }

    async function loadTeamStats() {
        const response = await apiCall('/support/team/stats');
        return response.data;
    }

    async function loadRolesAndPermissions() {
        const response = await apiCall('/support/team/roles');
        return response.data;
    }

    async function loadTeamSchedules() {
        const response = await apiCall('/support/team/schedules');
        return response.data;
    }

    async function loadTeamPerformance() {
        const response = await apiCall('/support/team/performance');
        return response.data;
    }

    function renderTeamMembers(members) {
        const container = document.getElementById('team-members-list');
        if (!container) return;

        if (!members || members.length === 0) {
            container.innerHTML = '<div class="empty-state"><span class="empty-icon">👥</span><p>No team members found</p></div>';
            return;
        }

        container.innerHTML = members.map(member => `
            <div class="team-member-card" data-member-id="${member.id}">
                <div class="member-header">
                    <div class="member-avatar">
                        <span class="member-initials">${getInitials(member.name)}</span>
                        <div class="member-status ${member.online ? 'online' : 'offline'}"></div>
                    </div>
                    <div class="member-info">
                        <h4 class="member-name">${escapeHtml(member.name)}</h4>
                        <p class="member-role">${escapeHtml(member.role)}</p>
                        <p class="member-email">${escapeHtml(member.email)}</p>
                    </div>
                    <div class="member-actions">
                        <button onclick="editTeamMember(${member.id})" class="btn-icon" title="Edit">
                            ✏️
                        </button>
                        <button onclick="viewMemberPerformance(${member.id})" class="btn-icon" title="Performance">
                            📊
                        </button>
                        <button onclick="manageMemberSchedule(${member.id})" class="btn-icon" title="Schedule">
                            📅
                        </button>
                    </div>
                </div>

                <div class="member-stats">
                    <div class="stat-item">
                        <span class="stat-label">Active Tickets</span>
                        <span class="stat-value">${member.active_tickets || 0}</span>
                    </div>
                    <div class="stat-item">
                        <span class="stat-label">Resolved Today</span>
                        <span class="stat-value">${member.resolved_today || 0}</span>
                    </div>
                    <div class="stat-item">
                        <span class="stat-label">Avg Response</span>
                        <span class="stat-value">${formatTime(member.avg_response_time || 0)}</span>
                    </div>
                    <div class="stat-item">
                        <span class="stat-label">CSAT Score</span>
                        <span class="stat-value">${Math.round((member.csat_score || 0) * 100)}%</span>
                    </div>
                </div>

                <div class="member-workload">
                    <div class="workload-label">Current Workload</div>
                    <div class="workload-bar">
                        <div class="workload-fill" style="width: ${member.workload_percentage || 0}%"></div>
                    </div>
                    <div class="workload-text">${member.workload_percentage || 0}%</div>
                </div>

                <div class="member-skills">
                    ${member.skills ? member.skills.map(skill => `
                        <span class="skill-tag">${escapeHtml(skill)}</span>
                    `).join('') : ''}
                </div>
            </div>
        `).join('');
    }

    function updateTeamStats(stats) {
        const totalAgents = document.getElementById('total-agents');
        const availableAgents = document.getElementById('available-agents');
        const avgWorkload = document.getElementById('avg-workload');

        if (totalAgents) totalAgents.textContent = stats.total_agents || 0;
        if (availableAgents) availableAgents.textContent = stats.available_agents || 0;
        if (avgWorkload) avgWorkload.textContent = `${Math.round(stats.avg_workload || 0)}%`;
    }

    function renderRolesAndPermissions(roles) {
        const container = document.getElementById('roles-permissions-list');
        if (!container) return;

        if (!roles || roles.length === 0) {
            container.innerHTML = '<div class="empty-state"><p>No roles defined</p></div>';
            return;
        }

        container.innerHTML = roles.map(role => `
            <div class="role-card" data-role-id="${role.id}">
                <div class="role-header">
                    <h4 class="role-name">${escapeHtml(role.name)}</h4>
                    <div class="role-actions">
                        <button onclick="editRole(${role.id})" class="btn secondary small">Edit</button>
                        <button onclick="duplicateRole(${role.id})" class="btn secondary small">Duplicate</button>
                        <button onclick="deleteRole(${role.id})" class="btn danger small">Delete</button>
                    </div>
                </div>

                <div class="role-description">
                    <p>${escapeHtml(role.description || 'No description')}</p>
                </div>

                <div class="role-members">
                    <h5>Members (${role.members_count || 0})</h5>
                    <div class="role-member-avatars">
                        ${role.members ? role.members.slice(0, 5).map(member => `
                            <div class="member-avatar small" title="${escapeHtml(member.name)}">
                                <span class="member-initials">${getInitials(member.name)}</span>
                            </div>
                        `).join('') : ''}
                        ${role.members && role.members.length > 5 ? `
                            <div class="member-avatar small more">
                                <span>+${role.members.length - 5}</span>
                            </div>
                        ` : ''}
                    </div>
                </div>

                <div class="role-permissions">
                    <h5>Permissions</h5>
                    <div class="permissions-list">
                        ${role.permissions ? role.permissions.map(permission => `
                            <span class="permission-tag">${escapeHtml(permission)}</span>
                        `).join('') : ''}
                    </div>
                </div>
            </div>
        `).join('');
    }

    function renderTeamSchedules(schedules) {
        const container = document.getElementById('team-schedules');
        if (!container) return;

        if (!schedules || schedules.length === 0) {
            container.innerHTML = '<div class="empty-state"><p>No schedules found</p></div>';
            return;
        }

        const scheduleHtml = `
            <div class="schedule-calendar">
                <div class="calendar-header">
                    <button onclick="previousWeek()" class="nav-btn">◀</button>
                    <h3 id="current-week">Current Week</h3>
                    <button onclick="nextWeek()" class="nav-btn">▶</button>
                </div>

                <div class="calendar-grid">
                    <div class="time-column">
                        ${Array.from({length: 24}, (_, i) => `
                            <div class="time-slot">${i}:00</div>
                        `).join('')}
                    </div>

                    <div class="days-columns">
                        ${['Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun'].map(day => `
                            <div class="day-column">
                                <div class="day-header">${day}</div>
                                <div class="day-slots" data-day="${day.toLowerCase()}">
                                    ${Array.from({length: 24}, (_, hour) => `
                                        <div class="hour-slot" data-hour="${hour}"></div>
                                    `).join('')}
                                </div>
                            </div>
                        `).join('')}
                    </div>
                </div>
            </div>

            <div class="schedule-legend">
                <div class="legend-item">
                    <div class="legend-color available"></div>
                    <span>Available</span>
                </div>
                <div class="legend-item">
                    <div class="legend-color busy"></div>
                    <span>Busy</span>
                </div>
                <div class="legend-item">
                    <div class="legend-color off-duty"></div>
                    <span>Off Duty</span>
                </div>
            </div>
        `;

        container.innerHTML = scheduleHtml;

        // Populate schedule with data
        populateSchedule(schedules);
    }

    function populateSchedule(schedules) {
        schedules.forEach(schedule => {
            const daySlots = document.querySelector(`[data-day="${schedule.day}"]`);
            if (!daySlots) return;

            schedule.shifts.forEach(shift => {
                for (let hour = shift.start_hour; hour < shift.end_hour; hour++) {
                    const slot = daySlots.querySelector(`[data-hour="${hour}"]`);
                    if (slot) {
                        slot.className = `hour-slot ${shift.type}`;
                        slot.title = `${schedule.agent_name}: ${shift.start_hour}:00 - ${shift.end_hour}:00`;
                    }
                }
            });
        });
    }

    function renderTeamPerformance(performance) {
        const container = document.getElementById('team-performance');
        if (!container) return;

        if (!performance || performance.length === 0) {
            container.innerHTML = '<div class="empty-state"><p>No performance data available</p></div>';
            return;
        }

        // Missing values show as a dash; a trend with no history is left out, not shown as 0%
        const pct = (v) => (v === null || v === undefined) ? '—' : `${Math.round(v * 100)}%`;
        const time = (v) => (v === null || v === undefined) ? '—' : formatTime(v);
        const trend = (v) => (v === null || v === undefined) ? '' : `
                        <div class="metric-trend ${v > 0 ? 'positive' : 'negative'}">
                            ${v > 0 ? '↗' : '↘'} ${Math.abs(v)}%
                        </div>`;

        const performanceHtml = `
            <div class="performance-overview">
                <div class="performance-metrics">
                    <div class="metric-card">
                        <h4>Team Average Response Time</h4>
                        <div class="metric-value">${time(performance.avg_response_time)}</div>
                        ${trend(performance.response_trend)}
                    </div>

                    <div class="metric-card">
                        <h4>Team Resolution Rate</h4>
                        <div class="metric-value">${pct(performance.resolution_rate)}</div>
                        ${trend(performance.resolution_trend)}
                    </div>

                    <div class="metric-card">
                        <h4>Team CSAT Score</h4>
                        <div class="metric-value">${pct(performance.csat_score)}</div>
                        ${trend(performance.csat_trend)}
                    </div>
                </div>

                <div class="performance-table">
                    <table>
                        <thead>
                            <tr>
                                <th>Agent</th>
                                <th>Tickets Resolved</th>
                                <th>Avg Response Time</th>
                                <th>Resolution Rate</th>
                                <th>CSAT Score</th>
                                <th>Performance Rating</th>
                            </tr>
                        </thead>
                        <tbody>
                            ${performance.agents.map(agent => `
                                <tr>
                                    <td>${escapeHtml(agent.name)}</td>
                                    <td>${agent.tickets_resolved}</td>
                                    <td>${time(agent.avg_response_time)}</td>
                                    <td>${pct(agent.resolution_rate)}</td>
                                    <td>${pct(agent.csat_score)}</td>
                                    <td>
                                        <div class="performance-rating">
                                            <div class="rating-stars">
                                                ${Array.from({length: 5}, (_, i) => `
                                                    <span class="star ${i < agent.rating ? 'filled' : ''}">★</span>
                                                `).join('')}
                                            </div>
                                            <span class="rating-text">${getPerformanceRating(agent.rating)}</span>
                                        </div>
                                    </td>
                                </tr>
                            `).join('')}
                        </tbody>
                    </table>
                </div>
            </div>
        `;

        container.innerHTML = performanceHtml;
    }

    function getPerformanceRating(rating) {
        const ratings = ['Poor', 'Below Average', 'Average', 'Good', 'Excellent'];
        return ratings[Math.floor(rating) - 1] || 'Not Rated';
    }

    // Team Management Functions
    async function addTeamMember() {
        const modalHtml = `
            <div id="add-member-modal" class="modal">
                <div class="modal-content large">
                    <div class="modal-header">
                        <h3>Add Team Member</h3>
                        <button class="modal-close" onclick="closeAddMemberModal()">×</button>
                    </div>
                    <div class="modal-body">
                        <form id="add-member-form" class="member-form">
                            <div class="form-row">
                                <div class="form-group">
                                    <label for="member-first-name">First Name *</label>
                                    <input type="text" id="member-first-name" class="form-input" required>
                                </div>
                                <div class="form-group">
                                    <label for="member-last-name">Last Name *</label>
                                    <input type="text" id="member-last-name" class="form-input" required>
                                </div>
                            </div>

                            <div class="form-group">
                                <label for="member-email">Email *</label>
                                <input type="email" id="member-email" class="form-input" required>
                            </div>

                            <div class="form-group">
                                <label for="member-role">Role *</label>
                                <select id="member-role" class="form-input" required>
                                    <option value="">Select a role</option>
                                    <option value="support_agent">Support Agent</option>
                                    <option value="senior_agent">Senior Agent</option>
                                    <option value="team_lead">Team Lead</option>
                                    <option value="supervisor">Supervisor</option>
                                    <option value="manager">Manager</option>
                                </select>
                            </div>

                            <div class="form-group">
                                <label for="member-skills">Skills (comma-separated)</label>
                                <input type="text" id="member-skills" class="form-input"
                                       placeholder="e.g., Technical Support, Billing, Account Issues">
                            </div>

                            <div class="form-group">
                                <label for="member-capacity">Daily Capacity (tickets)</label>
                                <input type="number" id="member-capacity" class="form-input" value="20" min="1" max="50">
                            </div>

                            <div class="form-group">
                                <label>
                                    <input type="checkbox" id="member-notifications" checked>
                                    Enable email notifications
                                </label>
                            </div>

                            <div class="form-actions">
                                <button type="button" onclick="closeAddMemberModal()" class="btn secondary">Cancel</button>
                                <button type="submit" class="btn primary">Add Member</button>
                            </div>
                        </form>
                    </div>
                </div>
            </div>
        `;

        document.body.insertAdjacentHTML('beforeend', modalHtml);
        document.getElementById('add-member-modal').style.display = 'block';
        document.body.classList.add('modal-open');

        // Handle form submission
        document.getElementById('add-member-form').addEventListener('submit', handleAddMember);
    }

    async function handleAddMember(e) {
        e.preventDefault();

        const formData = {
            first_name: document.getElementById('member-first-name').value,
            last_name: document.getElementById('member-last-name').value,
            email: document.getElementById('member-email').value,
            role: document.getElementById('member-role').value,
            skills: document.getElementById('member-skills').value.split(',').map(s => s.trim()).filter(s => s),
            capacity: parseInt(document.getElementById('member-capacity').value),
            notifications_enabled: document.getElementById('member-notifications').checked
        };

        try {
            throw new Error('Adding a team member needs an invitation email, which is not configured yet');

            if (response.success) {
                showNotification('Team member added successfully', 'success');
                closeAddMemberModal();
                loadTeam(); // Refresh team data
            } else {
                throw new Error(response.message || 'Failed to add team member');
            }
        } catch (error) {
            console.error('Failed to add team member:', error);
            showNotification('Failed to add team member. Please try again.', 'error');
        }
    }

    function closeAddMemberModal() {
        const modal = document.getElementById('add-member-modal');
        if (modal) {
            modal.remove();
            document.body.classList.remove('modal-open');
        }
    }

    async function editTeamMember(memberId) {
        try {
            const response = await apiCall(`/support/team/members/${memberId}`);
            const member = response.data;

            // Populate edit form with member data
            populateEditMemberForm(member);
        } catch (error) {
            console.error('Failed to load member data:', error);
            showNotification('Failed to load member data', 'error');
        }
    }

    function populateEditMemberForm(member) {
        // Similar to add member form but pre-populated
        const modalHtml = `
            <div id="edit-member-modal" class="modal">
                <div class="modal-content large">
                    <div class="modal-header">
                        <h3>Edit Team Member</h3>
                        <button class="modal-close" onclick="closeEditMemberModal()">×</button>
                    </div>
                    <div class="modal-body">
                        <form id="edit-member-form" class="member-form" data-member-id="${member.id}">
                            <!-- Form fields similar to add member form -->
                            <div class="form-actions">
                                <button type="button" onclick="closeEditMemberModal()" class="btn secondary">Cancel</button>
                                <button type="submit" class="btn primary">Update Member</button>
                                <button type="button" onclick="deleteTeamMember(${member.id})" class="btn danger">Delete Member</button>
                            </div>
                        </form>
                    </div>
                </div>
            </div>
        `;

        document.body.insertAdjacentHTML('beforeend', modalHtml);
        // Populate form fields with member data
        // Implementation would populate the form fields here
    }

    async function deleteTeamMember(memberId) {
        if (!confirm('Are you sure you want to remove this team member? This action cannot be undone.')) {
            return;
        }

        try {
            const response = await apiCall(`/support/team/members/${memberId}`, {
                method: 'DELETE'
            });

            if (response.success) {
                showNotification('Team member removed successfully', 'success');
                closeEditMemberModal();
                loadTeam();
            } else {
                throw new Error(response.message || 'Failed to remove team member');
            }
        } catch (error) {
            console.error('Failed to remove team member:', error);
            showNotification('Failed to remove team member', 'error');
        }
    }

    function closeEditMemberModal() {
        const modal = document.getElementById('edit-member-modal');
        if (modal) {
            modal.remove();
            document.body.classList.remove('modal-open');
        }
    }

    // Team Communication Tools
    async function sendTeamMessage() {
        const messageInput = document.getElementById('team-message-input');
        const recipients = document.getElementById('message-recipients').value;
        const content = messageInput?.value?.trim();

        if (!content) {
            showNotification('Please enter a message', 'warning');
            return;
        }

        try {
            throw new Error('Team messages are not available yet');

            if (response.success) {
                messageInput.value = '';
                showNotification('Message sent to team', 'success');
                loadTeamMessages();
            } else {
                throw new Error(response.message || 'Failed to send message');
            }
        } catch (error) {
            console.error('Failed to send team message:', error);
            showNotification('Failed to send message', 'error');
        }
    }

    async function loadTeamMessages() {
        try {
            // There is no team message store yet
            const messages = [];

            renderTeamMessages(messages);
        } catch (error) {
            console.error('Failed to load team messages:', error);
        }
    }

    function renderTeamMessages(messages) {
        const container = document.getElementById('team-messages');
        if (!container) return;

        if (messages.length === 0) {
            container.innerHTML = '<div class="no-messages">No team messages</div>';
            return;
        }

        container.innerHTML = messages.map(message => `
            <div class="team-message">
                <div class="message-header">
                    <span class="message-author">${escapeHtml(message.author_name)}</span>
                    <span class="message-time">${formatDate(message.created_at)}</span>
                </div>
                <div class="message-content">${escapeHtml(message.content)}</div>
                ${message.recipients ? `
                    <div class="message-recipients">
                        To: ${escapeHtml(message.recipients)}
                    </div>
                ` : ''}
            </div>
        `).join('');
    }

    // Training and Onboarding Management
    async function assignTraining(memberId, trainingId) {
        try {
            throw new Error('Training is not available yet');

            if (response.success) {
                showNotification('Training assigned successfully', 'success');
                loadTeamTraining();
            } else {
                throw new Error(response.message || 'Failed to assign training');
            }
        } catch (error) {
            console.error('Failed to assign training:', error);
            showNotification('Failed to assign training', 'error');
        }
    }

    async function loadTeamTraining() {
        try {
            // There are no training modules yet
            const training = [];

            renderTeamTraining(training);
        } catch (error) {
            console.error('Failed to load team training:', error);
        }
    }

    function renderTeamTraining(training) {
        const container = document.getElementById('team-training');
        if (!container) return;

        if (training.length === 0) {
            container.innerHTML = '<div class="empty-state"><p>No training programs available</p></div>';
            return;
        }

        container.innerHTML = training.map(program => `
            <div class="training-program">
                <div class="program-header">
                    <h4 class="program-title">${escapeHtml(program.title)}</h4>
                    <span class="program-status ${program.status}">${escapeHtml(program.status)}</span>
                </div>

                <div class="program-description">
                    <p>${escapeHtml(program.description)}</p>
                </div>

                <div class="program-details">
                    <div class="detail-item">
                        <span class="label">Duration:</span>
                        <span class="value">${program.duration} hours</span>
                    </div>
                    <div class="detail-item">
                        <span class="label">Enrolled:</span>
                        <span class="value">${program.enrolled_count} members</span>
                    </div>
                    <div class="detail-item">
                        <span class="label">Completed:</span>
                        <span class="value">${program.completed_count} members</span>
                    </div>
                </div>

                <div class="program-actions">
                    <button onclick="viewTrainingDetails(${program.id})" class="btn secondary small">View Details</button>
                    <button onclick="assignTrainingToTeam(${program.id})" class="btn primary small">Assign to Team</button>
                </div>
            </div>
        `).join('');
    }

    // Initialize team management features
    function initTeamManagement() {
        setupTeamCommunication();
        setupTrainingManagement();
        setupScheduleManagement();
    }

    function setupTeamCommunication() {
        // Set up real-time team messaging
        if (state.isOnline) {
            setupTeamWebSocket();
        }
    }

    function setupTeamWebSocket() {
        // WebSocket setup for team communication
        // Implementation would establish WebSocket connection for real-time messaging
    }

    function setupTrainingManagement() {
        // Set up training program management
        loadTeamTraining();
    }

    function setupScheduleManagement() {
        // Set up schedule management features
        // Implementation would include drag-and-drop scheduling, shift management, etc.
    }

    // ---- Dashboard panels (previously stubs) ----
    // Endpoint paths follow the paths this file already uses elsewhere.

    function renderPanelMessage(el, message) {
        el.innerHTML = `<p class="muted">${escapeHtml(message)}</p>`;
    }

    async function loadRecentActivity() {
        const el = document.getElementById('recent-activity');
        if (!el) return;
        try {
            const response = await apiCall('/support/tickets?sort_by=last_activity_at&sort_order=DESC&limit=10');
            const tickets = response.data || [];
            if (!tickets.length) return renderPanelMessage(el, 'No recent activity.');
            el.innerHTML = tickets.map(t => `
                <div class="activity-item">
                    <strong>#${escapeHtml(String(t.id))}</strong> ${escapeHtml(t.subject || '')}
                    <span class="muted">${escapeHtml(t.status || '')}</span>
                </div>`).join('');
        } catch (error) {
            console.error('Failed to load recent activity:', error);
            renderPanelMessage(el, 'Could not load recent activity.');
        }
    }

    async function loadUnassignedQueue() {
        const el = document.getElementById('unassigned-queue');
        if (!el) return;
        try {
            const response = await apiCall('/support/queue/unassigned');
            const tickets = response.data || [];
            if (!tickets.length) return renderPanelMessage(el, 'No unassigned tickets.');
            el.innerHTML = tickets.map(createDraggableTicketCard).join('');
            el.querySelectorAll('.ticket-card').forEach(card => {
                card.draggable = true;
                card.addEventListener('dragstart', handleDragStart);
            });
        } catch (error) {
            console.error('Failed to load unassigned queue:', error);
            renderPanelMessage(el, 'Could not load the unassigned queue.');
        }
    }

    async function loadMyTickets() {
        const el = document.getElementById('my-tickets-list');
        if (!el) return;
        const myId = state.currentUser && state.currentUser.id;
        if (!myId) return renderPanelMessage(el, 'Sign in to see your tickets.');
        try {
            const response = await apiCall(`/support/tickets?assigned_to=${encodeURIComponent(myId)}`);
            const tickets = response.data || [];
            const count = document.getElementById('my-tickets-count');
            if (count) count.textContent = tickets.length;
            if (!tickets.length) return renderPanelMessage(el, 'No tickets are assigned to you.');
            el.innerHTML = tickets.map(createDraggableTicketCard).join('');
        } catch (error) {
            console.error('Failed to load my tickets:', error);
            renderPanelMessage(el, 'Could not load your tickets.');
        }
    }

    async function loadKnowledgeBase() {
        const page = document.getElementById('knowledge-page');
        if (!page) return;
        let list = document.getElementById('knowledge-list');
        if (!list) {
            list = document.createElement('div');
            list.id = 'knowledge-list';
            page.appendChild(list);
        }
        try {
            const response = await apiCall('/support/knowledge-base');
            const articles = response.data || [];
            if (!articles.length) return renderPanelMessage(list, 'No knowledge base articles yet.');
            list.innerHTML = articles.map(a => `
                <article class="kb-article">
                    <h4>${escapeHtml(a.title || 'Untitled')}</h4>
                    <p>${escapeHtml(a.summary || '')}</p>
                </article>`).join('');
        } catch (error) {
            console.error('Failed to load knowledge base:', error);
            renderPanelMessage(list, 'Could not load the knowledge base.');
        }
    }

    // Assignment modal (support.html calls these)
    let pendingAssignTicketId = null;

    function openAssignModal(ticketId) {
        pendingAssignTicketId = ticketId;
        const modal = document.getElementById('assign-modal');
        if (modal) modal.style.display = 'flex';
    }

    function closeAssignModal() {
        pendingAssignTicketId = null;
        const modal = document.getElementById('assign-modal');
        if (modal) modal.style.display = 'none';
    }

    async function confirmAssignment() {
        const select = document.getElementById('assign-agent');
        const noteEl = document.getElementById('assign-note');
        const ticketId = pendingAssignTicketId;
        const agentId = select ? select.value : '';

        if (!ticketId) return showNotification('No ticket selected', 'warning');
        if (!agentId) return showNotification('Choose an agent first', 'warning');

        const agentName = select.options[select.selectedIndex].text;
        const note = (noteEl && noteEl.value.trim()) || `Assigned to ${agentName}`;

        try {
            const response = await apiCall(`/support/tickets/${ticketId}/assign`, {
                method: 'POST',
                body: JSON.stringify({
                    agent_id: agentId,
                    assigned_by: state.currentUser.id,
                    note
                })
            });
            if (!response.success) throw new Error(response.message || 'Assignment failed');
            showNotification(`Ticket assigned to ${agentName}`, 'success');
            updateTicketAssignment(ticketId, agentId, agentName);
            closeAssignModal();
        } catch (error) {
            console.error('Assignment failed:', error);
            showNotification('Assignment failed', 'error');
        }
    }
    function viewMemberPerformance(id) { console.log('View member performance:', id); }
    function manageMemberSchedule(id) { console.log('Manage member schedule:', id); }
    function editRole(id) { console.log('Edit role:', id); }
    function duplicateRole(id) { console.log('Duplicate role:', id); }
    function deleteRole(id) { console.log('Delete role:', id); }
    function previousWeek() { console.log('Previous week'); }
    function nextWeek() { console.log('Next week'); }
    function viewTrainingDetails(id) { console.log('View training details:', id); }
    function assignTrainingToTeam(id) { console.log('Assign training to team:', id); }

    // Initialize when DOM is ready
    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else {
        init();
    }

    // Export functions for global access
    window.SupportDashboard = {
        switchPage,
        openTicketDetail,
        assignTicket,
        updateTicketStatus,
        toggleAvailability: () => console.log('Toggle availability'),
        logout: () => {
            localStorage.removeItem('auth_token');
            window.location.href = '/admin/login.html';
        }
    };

})();
