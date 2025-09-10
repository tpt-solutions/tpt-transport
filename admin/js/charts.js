/**
 * TPT Transport Admin Panel Charts
 * Chart rendering and management for analytics
 */

class AdminCharts {
    constructor() {
        this.charts = {};
        this.chartConfigs = {};
    }

    /**
     * Initialize charts
     */
    init() {
        this.initializeChartConfigs();
        this.renderAllCharts();
    }

    /**
     * Initialize chart configurations
     */
    initializeChartConfigs() {
        // Trip activity chart
        this.chartConfigs.trips = {
            type: 'line',
            options: {
                responsive: true,
                maintainAspectRatio: false,
                plugins: {
                    legend: {
                        position: 'top',
                    },
                    title: {
                        display: true,
                        text: 'Trip Activity (Last 7 Days)'
                    }
                },
                scales: {
                    y: {
                        beginAtZero: true,
                        title: {
                            display: true,
                            text: 'Number of Trips'
                        }
                    },
                    x: {
                        title: {
                            display: true,
                            text: 'Date'
                        }
                    }
                }
            }
        };

        // Revenue chart
        this.chartConfigs.revenue = {
            type: 'bar',
            options: {
                responsive: true,
                maintainAspectRatio: false,
                plugins: {
                    legend: {
                        position: 'top',
                    },
                    title: {
                        display: true,
                        text: 'Revenue Trends'
                    }
                },
                scales: {
                    y: {
                        beginAtZero: true,
                        title: {
                            display: true,
                            text: 'Revenue ($)'
                        },
                        ticks: {
                            callback: function(value) {
                                return '$' + value.toLocaleString();
                            }
                        }
                    },
                    x: {
                        title: {
                            display: true,
                            text: 'Date'
                        }
                    }
                }
            }
        };

        // User growth chart
        this.chartConfigs.users = {
            type: 'line',
            options: {
                responsive: true,
                maintainAspectRatio: false,
                plugins: {
                    legend: {
                        position: 'top',
                    },
                    title: {
                        display: true,
                        text: 'User Growth'
                    }
                },
                scales: {
                    y: {
                        beginAtZero: true,
                        title: {
                            display: true,
                            text: 'Number of Users'
                        }
                    },
                    x: {
                        title: {
                            display: true,
                            text: 'Month'
                        }
                    }
                }
            }
        };

        // Driver performance chart
        this.chartConfigs.drivers = {
            type: 'radar',
            options: {
                responsive: true,
                maintainAspectRatio: false,
                plugins: {
                    legend: {
                        position: 'top',
                    },
                    title: {
                        display: true,
                        text: 'Driver Performance Metrics'
                    }
                },
                scales: {
                    r: {
                        beginAtZero: true
                    }
                }
            }
        };

        // Payment methods chart
        this.chartConfigs.payments = {
            type: 'doughnut',
            options: {
                responsive: true,
                maintainAspectRatio: false,
                plugins: {
                    legend: {
                        position: 'right',
                    },
                    title: {
                        display: true,
                        text: 'Payment Methods Distribution'
                    }
                }
            }
        };

        // Route popularity chart
        this.chartConfigs.routes = {
            type: 'horizontalBar',
            options: {
                responsive: true,
                maintainAspectRatio: false,
                plugins: {
                    legend: {
                        position: 'top',
                    },
                    title: {
                        display: true,
                        text: 'Most Popular Routes'
                    }
                },
                scales: {
                    x: {
                        beginAtZero: true,
                        title: {
                            display: true,
                            text: 'Number of Trips'
                        }
                    }
                }
            }
        };
    }

    /**
     * Render all charts
     */
    renderAllCharts() {
        this.renderTripsChart();
        this.renderRevenueChart();
        this.renderUsersChart();
        this.renderDriversChart();
        this.renderPaymentsChart();
        this.renderRoutesChart();
    }

    /**
     * Render trips chart
     */
    renderTripsChart() {
        const ctx = document.getElementById('trips-chart');
        if (!ctx) return;

        // Sample data - in production, this would come from API
        const data = {
            labels: this.generateDateLabels(7),
            datasets: [{
                label: 'Completed Trips',
                data: this.generateRandomData(7, 50, 200),
                borderColor: '#1976D2',
                backgroundColor: 'rgba(25, 118, 210, 0.1)',
                tension: 0.4,
                fill: true
            }, {
                label: 'Cancelled Trips',
                data: this.generateRandomData(7, 5, 30),
                borderColor: '#F44336',
                backgroundColor: 'rgba(244, 67, 54, 0.1)',
                tension: 0.4,
                fill: true
            }]
        };

        this.charts.trips = new Chart(ctx, {
            ...this.chartConfigs.trips,
            data: data
        });
    }

    /**
     * Render revenue chart
     */
    renderRevenueChart() {
        const ctx = document.getElementById('revenue-chart');
        if (!ctx) return;

        const data = {
            labels: this.generateDateLabels(7),
            datasets: [{
                label: 'Daily Revenue',
                data: this.generateRandomData(7, 1000, 5000),
                backgroundColor: '#4CAF50',
                borderColor: '#388E3C',
                borderWidth: 1
            }]
        };

        this.charts.revenue = new Chart(ctx, {
            ...this.chartConfigs.revenue,
            data: data
        });
    }

    /**
     * Render users chart
     */
    renderUsersChart() {
        const ctx = document.getElementById('users-chart');
        if (!ctx) return;

        const data = {
            labels: this.generateMonthLabels(12),
            datasets: [{
                label: 'New Users',
                data: this.generateRandomData(12, 100, 500),
                borderColor: '#FF9800',
                backgroundColor: 'rgba(255, 152, 0, 0.1)',
                tension: 0.4,
                fill: true
            }, {
                label: 'Active Users',
                data: this.generateRandomData(12, 1000, 3000),
                borderColor: '#2196F3',
                backgroundColor: 'rgba(33, 150, 243, 0.1)',
                tension: 0.4,
                fill: true
            }]
        };

        this.charts.users = new Chart(ctx, {
            ...this.chartConfigs.users,
            data: data
        });
    }

    /**
     * Render drivers chart
     */
    renderDriversChart() {
        const ctx = document.getElementById('drivers-chart');
        if (!ctx) return;

        const data = {
            labels: ['On-Time Delivery', 'Customer Rating', 'Trip Completion', 'Safety Score', 'Efficiency'],
            datasets: [{
                label: 'Driver Performance',
                data: [85, 92, 88, 95, 87],
                borderColor: '#9C27B0',
                backgroundColor: 'rgba(156, 39, 176, 0.2)',
                pointBackgroundColor: '#9C27B0',
                pointBorderColor: '#fff',
                pointHoverBackgroundColor: '#fff',
                pointHoverBorderColor: '#9C27B0'
            }]
        };

        this.charts.drivers = new Chart(ctx, {
            ...this.chartConfigs.drivers,
            data: data
        });
    }

    /**
     * Render payments chart
     */
    renderPaymentsChart() {
        const ctx = document.getElementById('payments-chart');
        if (!ctx) return;

        const data = {
            labels: ['Credit Card', 'Cash', 'Digital Wallet', 'Bank Transfer', 'Gift Card'],
            datasets: [{
                data: [45, 25, 15, 10, 5],
                backgroundColor: [
                    '#1976D2',
                    '#4CAF50',
                    '#FF9800',
                    '#9C27B0',
                    '#F44336'
                ],
                borderWidth: 1
            }]
        };

        this.charts.payments = new Chart(ctx, {
            ...this.chartConfigs.payments,
            data: data
        });
    }

    /**
     * Render routes chart
     */
    renderRoutesChart() {
        const ctx = document.getElementById('routes-chart');
        if (!ctx) return;

        const data = {
            labels: ['Route A', 'Route B', 'Route C', 'Route D', 'Route E'],
            datasets: [{
                label: 'Trip Count',
                data: [120, 95, 80, 65, 45],
                backgroundColor: '#607D8B',
                borderColor: '#455A64',
                borderWidth: 1
            }]
        };

        this.charts.routes = new Chart(ctx, {
            ...this.chartConfigs.routes,
            data: data
        });
    }

    /**
     * Update chart data
     */
    updateChart(chartName, newData) {
        const chart = this.charts[chartName];
        if (!chart) return;

        if (newData.labels) {
            chart.data.labels = newData.labels;
        }

        if (newData.datasets) {
            chart.data.datasets.forEach((dataset, index) => {
                if (newData.datasets[index]) {
                    dataset.data = newData.datasets[index].data;
                }
            });
        }

        chart.update();
    }

    /**
     * Generate date labels
     */
    generateDateLabels(days) {
        const labels = [];
        const today = new Date();

        for (let i = days - 1; i >= 0; i--) {
            const date = new Date(today);
            date.setDate(today.getDate() - i);
            labels.push(date.toLocaleDateString());
        }

        return labels;
    }

    /**
     * Generate month labels
     */
    generateMonthLabels(months) {
        const labels = [];
        const today = new Date();

        for (let i = months - 1; i >= 0; i--) {
            const date = new Date(today);
            date.setMonth(today.getMonth() - i);
            labels.push(date.toLocaleDateString('en-US', { month: 'short', year: 'numeric' }));
        }

        return labels;
    }

    /**
     * Generate random data for demo purposes
     */
    generateRandomData(count, min, max) {
        const data = [];
        for (let i = 0; i < count; i++) {
            data.push(Math.floor(Math.random() * (max - min + 1)) + min);
        }
        return data;
    }

    /**
     * Destroy all charts
     */
    destroyAllCharts() {
        Object.values(this.charts).forEach(chart => {
            if (chart) {
                chart.destroy();
            }
        });
        this.charts = {};
    }

    /**
     * Resize all charts
     */
    resizeAllCharts() {
        Object.values(this.charts).forEach(chart => {
            if (chart) {
                chart.resize();
            }
        });
    }

    /**
     * Export chart as image
     */
    exportChart(chartName, filename) {
        const chart = this.charts[chartName];
        if (!chart) return null;

        const link = document.createElement('a');
        link.download = filename || `${chartName}-chart.png`;
        link.href = chart.toBase64Image();
        link.click();

        return link.href;
    }

    /**
     * Get chart data as JSON
     */
    getChartData(chartName) {
        const chart = this.charts[chartName];
        if (!chart) return null;

        return {
            labels: chart.data.labels,
            datasets: chart.data.datasets.map(dataset => ({
                label: dataset.label,
                data: dataset.data,
                backgroundColor: dataset.backgroundColor,
                borderColor: dataset.borderColor
            }))
        };
    }

    /**
     * Set chart theme
     */
    setTheme(theme) {
        const themes = {
            light: {
                backgroundColor: '#FFFFFF',
                borderColor: '#E0E0E0',
                textColor: '#212121'
            },
            dark: {
                backgroundColor: '#1E1E1E',
                borderColor: '#404040',
                textColor: '#FFFFFF'
            }
        };

        const selectedTheme = themes[theme] || themes.light;

        // Update chart configurations
        Object.values(this.chartConfigs).forEach(config => {
            if (config.options.scales) {
                Object.values(config.options.scales).forEach(scale => {
                    if (scale.grid) {
                        scale.grid.color = selectedTheme.borderColor;
                    }
                    if (scale.ticks) {
                        scale.ticks.color = selectedTheme.textColor;
                    }
                });
            }
            if (config.options.plugins?.legend?.labels) {
                config.options.plugins.legend.labels.color = selectedTheme.textColor;
            }
            if (config.options.plugins?.title) {
                config.options.plugins.title.color = selectedTheme.textColor;
            }
        });

        // Re-render all charts
        this.destroyAllCharts();
        this.renderAllCharts();
    }
}

// Global charts instance
let adminCharts = null;

/**
 * Initialize admin charts
 */
function initAdminCharts() {
    adminCharts = new AdminCharts();
    adminCharts.init();
    return adminCharts;
}

/**
 * Update chart data
 */
function updateChart(chartName, data) {
    if (adminCharts) {
        adminCharts.updateChart(chartName, data);
    }
}

/**
 * Export chart
 */
function exportChart(chartName, filename) {
    if (adminCharts) {
        return adminCharts.exportChart(chartName, filename);
    }
    return null;
}

/**
 * Get chart data
 */
function getChartData(chartName) {
    if (adminCharts) {
        return adminCharts.getChartData(chartName);
    }
    return null;
}

/**
 * Set chart theme
 */
function setChartTheme(theme) {
    if (adminCharts) {
        adminCharts.setTheme(theme);
    }
}

/**
 * Resize charts on window resize
 */
window.addEventListener('resize', () => {
    if (adminCharts) {
        setTimeout(() => {
            adminCharts.resizeAllCharts();
        }, 250);
    }
});

// Export for use in other modules
window.AdminCharts = AdminCharts;
window.initAdminCharts = initAdminCharts;
window.updateChart = updateChart;
window.exportChart = exportChart;
window.getChartData = getChartData;
window.setChartTheme = setChartTheme;
