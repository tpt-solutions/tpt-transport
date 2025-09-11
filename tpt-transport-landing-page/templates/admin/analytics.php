<?php
/**
 * Analytics Admin Page Template
 */

if (!defined('ABSPATH')) {
    exit;
}

$analytics_data = $this->analytics->get_analytics_data('30 days');
$contact_stats = $this->contact_form->get_statistics('30 days');
$download_stats = $this->download_manager->get_download_stats('30 days');
?>

<div class="wrap tpt-analytics-wrap">
    <div class="tpt-admin-header">
        <h1><?php _e('Analytics Dashboard', 'tpt-transport-landing'); ?></h1>
        <p><?php _e('Track visitor behavior and engagement metrics', 'tpt-transport-landing'); ?></p>
    </div>

    <!-- Period Selector -->
    <div class="tpt-period-selector">
        <form method="get" action="">
            <input type="hidden" name="page" value="tpt-analytics" />
            <label for="period"><?php _e('Time Period:', 'tpt-transport-landing'); ?></label>
            <select name="period" id="period" onchange="this.form.submit()">
                <option value="7 days" <?php selected(isset($_GET['period']) ? $_GET['period'] : '30 days', '7 days'); ?>>
                    <?php _e('Last 7 Days', 'tpt-transport-landing'); ?>
                </option>
                <option value="30 days" <?php selected(isset($_GET['period']) ? $_GET['period'] : '30 days', '30 days'); ?>>
                    <?php _e('Last 30 Days', 'tpt-transport-landing'); ?>
                </option>
                <option value="90 days" <?php selected(isset($_GET['period']) ? $_GET['period'] : '30 days', '90 days'); ?>>
                    <?php _e('Last 90 Days', 'tpt-transport-landing'); ?>
                </option>
            </select>
        </form>
    </div>

    <!-- Key Metrics -->
    <div class="tpt-metrics-grid">
        <div class="tpt-metric-card">
            <div class="metric-header">
                <h3><?php _e('Total Visits', 'tpt-transport-landing'); ?></h3>
                <span class="metric-icon">👥</span>
            </div>
            <div class="metric-value"><?php echo number_format($analytics_data['total_visits'] ?? 0); ?></div>
            <div class="metric-change">
                <?php
                $prev_period = $this->analytics->get_analytics_data('60 days');
                $prev_visits = $prev_period['total_visits'] ?? 0;
                $current_visits = $analytics_data['total_visits'] ?? 0;
                if ($prev_visits > 0) {
                    $change = (($current_visits - $prev_visits) / $prev_visits) * 100;
                    $change_class = $change >= 0 ? 'positive' : 'negative';
                    $change_icon = $change >= 0 ? '↗' : '↘';
                    echo '<span class="' . $change_class . '">' . $change_icon . ' ' . abs($change) . '%</span>';
                }
                ?>
            </div>
        </div>

        <div class="tpt-metric-card">
            <div class="metric-header">
                <h3><?php _e('Unique Visitors', 'tpt-transport-landing'); ?></h3>
                <span class="metric-icon">🎯</span>
            </div>
            <div class="metric-value"><?php echo number_format($analytics_data['unique_visitors'] ?? 0); ?></div>
        </div>

        <div class="tpt-metric-card">
            <div class="metric-header">
                <h3><?php _e('Contact Forms', 'tpt-transport-landing'); ?></h3>
                <span class="metric-icon">📧</span>
            </div>
            <div class="metric-value"><?php echo number_format($contact_stats['total_submissions'] ?? 0); ?></div>
        </div>

        <div class="tpt-metric-card">
            <div class="metric-header">
                <h3><?php _e('Downloads', 'tpt-transport-landing'); ?></h3>
                <span class="metric-icon">⬇️</span>
            </div>
            <div class="metric-value"><?php echo number_format($download_stats['total_downloads'] ?? 0); ?></div>
        </div>
    </div>

    <!-- Charts Row -->
    <div class="tpt-charts-row">
        <!-- Device Breakdown -->
        <div class="tpt-chart-container">
            <h3><?php _e('Device Breakdown', 'tpt-transport-landing'); ?></h3>
            <canvas id="deviceChart" width="300" height="200"></canvas>
        </div>

        <!-- Country Breakdown -->
        <div class="tpt-chart-container">
            <h3><?php _e('Top Countries', 'tpt-transport-landing'); ?></h3>
            <canvas id="countryChart" width="300" height="200"></canvas>
        </div>
    </div>

    <!-- Daily Visits Chart -->
    <div class="tpt-chart-container full-width">
        <h3><?php _e('Daily Visits', 'tpt-transport-landing'); ?></h3>
        <canvas id="visitsChart" width="800" height="300"></canvas>
    </div>

    <!-- Download Types -->
    <div class="tpt-chart-container">
        <h3><?php _e('Download Types', 'tpt-transport-landing'); ?></h3>
        <canvas id="downloadsChart" width="300" height="200"></canvas>
    </div>

    <!-- Recent Activity -->
    <div class="tpt-activity-section">
        <h3><?php _e('Recent Activity', 'tpt-transport-landing'); ?></h3>
        <div class="tpt-activity-list">
            <?php
            global $wpdb;
            $recent_activity = $wpdb->get_results(
                $wpdb->prepare(
                    "SELECT * FROM {$wpdb->prefix}tpt_analytics
                     WHERE download_type = '' OR download_type IS NULL
                     ORDER BY visit_date DESC LIMIT 10"
                )
            );

            if ($recent_activity) {
                foreach ($recent_activity as $activity) {
                    $device_icon = $activity->device_type === 'mobile' ? '📱' : ($activity->device_type === 'tablet' ? '📱' : '💻');
                    $country = !empty($activity->country) && $activity->country !== 'Unknown' ? $activity->country : '🌍';
                    ?>
                    <div class="activity-item">
                        <div class="activity-icon"><?php echo $device_icon; ?></div>
                        <div class="activity-content">
                            <div class="activity-title">
                                <?php _e('Page Visit', 'tpt-transport-landing'); ?>
                                <span class="activity-country"><?php echo esc_html($country); ?></span>
                            </div>
                            <div class="activity-meta">
                                <?php echo esc_html($activity->page_url); ?> •
                                <?php echo human_time_diff(strtotime($activity->visit_date)); ?> ago
                            </div>
                        </div>
                    </div>
                    <?php
                }
            } else {
                echo '<p>' . __('No recent activity found.', 'tpt-transport-landing') . '</p>';
            }
            ?>
        </div>
    </div>

    <!-- Export Data -->
    <div class="tpt-export-section">
        <h3><?php _e('Export Data', 'tpt-transport-landing'); ?></h3>
        <p><?php _e('Download analytics data as CSV for further analysis.', 'tpt-transport-landing'); ?></p>
        <button id="export-analytics" class="button button-primary">
            <?php _e('Export Analytics Data', 'tpt-transport-landing'); ?>
        </button>
    </div>
</div>

<script>
// Device Breakdown Chart
const deviceData = <?php echo json_encode($analytics_data['device_breakdown'] ?? array()); ?>;
const deviceLabels = deviceData.map(item => item.device_type.charAt(0).toUpperCase() + item.device_type.slice(1));
const deviceCounts = deviceData.map(item => item.count);

new Chart(document.getElementById('deviceChart'), {
    type: 'doughnut',
    data: {
        labels: deviceLabels,
        datasets: [{
            data: deviceCounts,
            backgroundColor: ['#3498db', '#e74c3c', '#2ecc71', '#f39c12'],
            borderWidth: 0
        }]
    },
    options: {
        responsive: true,
        plugins: {
            legend: {
                position: 'bottom'
            }
        }
    }
});

// Country Breakdown Chart
const countryData = <?php echo json_encode($analytics_data['country_breakdown'] ?? array()); ?>;
const countryLabels = countryData.map(item => item.country);
const countryCounts = countryData.map(item => item.count);

new Chart(document.getElementById('countryChart'), {
    type: 'bar',
    data: {
        labels: countryLabels,
        datasets: [{
            label: '<?php _e('Visits', 'tpt-transport-landing'); ?>',
            data: countryCounts,
            backgroundColor: '#3498db',
            borderWidth: 0
        }]
    },
    options: {
        responsive: true,
        scales: {
            y: {
                beginAtZero: true
            }
        },
        plugins: {
            legend: {
                display: false
            }
        }
    }
});

// Daily Visits Chart
const dailyData = <?php echo json_encode($analytics_data['daily_visits'] ?? array()); ?>;
const dailyLabels = dailyData.map(item => item.date);
const dailyCounts = dailyData.map(item => item.visits);

new Chart(document.getElementById('visitsChart'), {
    type: 'line',
    data: {
        labels: dailyLabels,
        datasets: [{
            label: '<?php _e('Visits', 'tpt-transport-landing'); ?>',
            data: dailyCounts,
            borderColor: '#3498db',
            backgroundColor: 'rgba(52, 152, 219, 0.1)',
            borderWidth: 2,
            fill: true,
            tension: 0.4
        }]
    },
    options: {
        responsive: true,
        scales: {
            y: {
                beginAtZero: true
            }
        }
    }
});

// Download Types Chart
const downloadData = <?php echo json_encode($download_stats['download_types'] ?? array()); ?>;
const downloadLabels = downloadData.map(item => item.download_type);
const downloadCounts = downloadData.map(item => item.count);

new Chart(document.getElementById('downloadsChart'), {
    type: 'pie',
    data: {
        labels: downloadLabels,
        datasets: [{
            data: downloadCounts,
            backgroundColor: ['#3498db', '#e74c3c', '#2ecc71', '#f39c12', '#9b59b6'],
            borderWidth: 0
        }]
    },
    options: {
        responsive: true,
        plugins: {
            legend: {
                position: 'bottom'
            }
        }
    }
});

// Export functionality
document.getElementById('export-analytics').addEventListener('click', function() {
    const period = document.getElementById('period').value;
    window.location.href = ajaxurl + '?action=tpt_export_analytics&period=' + encodeURIComponent(period) + '&nonce=' + tptAjax.nonce;
});
</script>

<style>
.tpt-analytics-wrap {
    margin: 20px 0 0 0;
}

.tpt-period-selector {
    background: #fff;
    padding: 20px;
    border-radius: 8px;
    box-shadow: 0 2px 4px rgba(0,0,0,0.1);
    margin-bottom: 30px;
}

.tpt-period-selector form {
    display: flex;
    align-items: center;
    gap: 15px;
}

.tpt-period-selector label {
    font-weight: 600;
    color: #2c3e50;
}

.tpt-period-selector select {
    padding: 8px 12px;
    border: 1px solid #ddd;
    border-radius: 4px;
    background: #fff;
}

.tpt-metrics-grid {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(250px, 1fr));
    gap: 20px;
    margin-bottom: 30px;
}

.tpt-metric-card {
    background: #fff;
    padding: 25px;
    border-radius: 8px;
    box-shadow: 0 2px 4px rgba(0,0,0,0.1);
}

.metric-header {
    display: flex;
    justify-content: space-between;
    align-items: center;
    margin-bottom: 15px;
}

.metric-header h3 {
    margin: 0;
    color: #2c3e50;
    font-size: 1.1em;
}

.metric-icon {
    font-size: 1.5em;
}

.metric-value {
    font-size: 2.5em;
    font-weight: 700;
    color: #3498db;
    margin-bottom: 10px;
}

.metric-change {
    font-size: 0.9em;
}

.metric-change .positive {
    color: #27ae60;
}

.metric-change .negative {
    color: #e74c3c;
}

.tpt-charts-row {
    display: grid;
    grid-template-columns: 1fr 1fr;
    gap: 30px;
    margin-bottom: 30px;
}

.tpt-chart-container {
    background: #fff;
    padding: 25px;
    border-radius: 8px;
    box-shadow: 0 2px 4px rgba(0,0,0,0.1);
}

.tpt-chart-container h3 {
    margin: 0 0 20px 0;
    color: #2c3e50;
    font-size: 1.2em;
}

.tpt-chart-container.full-width {
    grid-column: 1 / -1;
}

.tpt-activity-section {
    background: #fff;
    padding: 25px;
    border-radius: 8px;
    box-shadow: 0 2px 4px rgba(0,0,0,0.1);
    margin-bottom: 30px;
}

.tpt-activity-section h3 {
    margin: 0 0 20px 0;
    color: #2c3e50;
    font-size: 1.2em;
}

.tpt-activity-list {
    max-height: 400px;
    overflow-y: auto;
}

.activity-item {
    display: flex;
    align-items: center;
    gap: 15px;
    padding: 15px 0;
    border-bottom: 1px solid #f1f1f1;
}

.activity-item:last-child {
    border-bottom: none;
}

.activity-icon {
    font-size: 1.5em;
    width: 40px;
    text-align: center;
}

.activity-content {
    flex: 1;
}

.activity-title {
    font-weight: 600;
    color: #2c3e50;
    margin-bottom: 5px;
}

.activity-country {
    font-weight: normal;
    color: #7f8c8d;
    font-size: 0.9em;
}

.activity-meta {
    color: #7f8c8d;
    font-size: 0.9em;
}

.tpt-export-section {
    background: #fff;
    padding: 25px;
    border-radius: 8px;
    box-shadow: 0 2px 4px rgba(0,0,0,0.1);
}

.tpt-export-section h3 {
    margin: 0 0 10px 0;
    color: #2c3e50;
    font-size: 1.2em;
}

.tpt-export-section p {
    margin: 0 0 20px 0;
    color: #7f8c8d;
}

@media (max-width: 768px) {
    .tpt-metrics-grid {
        grid-template-columns: 1fr;
    }

    .tpt-charts-row {
        grid-template-columns: 1fr;
    }

    .tpt-period-selector form {
        flex-direction: column;
        align-items: flex-start;
        gap: 10px;
    }

    .activity-item {
        flex-direction: column;
        align-items: flex-start;
        gap: 10px;
    }
}
</style>
