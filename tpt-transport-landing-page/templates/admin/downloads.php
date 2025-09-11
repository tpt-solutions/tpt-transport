<?php
/**
 * Downloads Admin Page Template
 */

if (!defined('ABSPATH')) {
    exit;
}

$download_stats = $this->download_manager->get_download_stats('30 days');
?>

<div class="wrap tpt-downloads-wrap">
    <div class="tpt-admin-header">
        <h1><?php _e('Download Management', 'tpt-transport-landing'); ?></h1>
        <p><?php _e('Manage software downloads and track download statistics', 'tpt-transport-landing'); ?></p>
    </div>

    <!-- Download Stats -->
    <div class="tpt-stats-grid">
        <div class="tpt-stat-card">
            <div class="stat-icon">⬇️</div>
            <div class="stat-content">
                <h3><?php echo number_format($download_stats['total_downloads'] ?? 0); ?></h3>
                <p><?php _e('Total Downloads (30 days)', 'tpt-transport-landing'); ?></p>
            </div>
        </div>

        <div class="tpt-stat-card">
            <div class="stat-icon">📅</div>
            <div class="stat-content">
                <h3><?php echo number_format($download_stats['downloads_today'] ?? 0); ?></h3>
                <p><?php _e('Downloads Today', 'tpt-transport-landing'); ?></p>
            </div>
        </div>

        <div class="tpt-stat-card">
            <div class="stat-icon">📊</div>
            <div class="stat-content">
                <h3><?php echo number_format($download_stats['downloads_this_week'] ?? 0); ?></h3>
                <p><?php _e('Downloads This Week', 'tpt-transport-landing'); ?></p>
            </div>
        </div>

        <div class="tpt-stat-card">
            <div class="stat-icon">📈</div>
            <div class="stat-content">
                <h3><?php echo number_format($download_stats['downloads_this_month'] ?? 0); ?></h3>
                <p><?php _e('Downloads This Month', 'tpt-transport-landing'); ?></p>
            </div>
        </div>
    </div>

    <!-- Download Types Chart -->
    <div class="tpt-chart-container">
        <h3><?php _e('Download Types Distribution', 'tpt-transport-landing'); ?></h3>
        <canvas id="downloadTypesChart" width="400" height="200"></canvas>
    </div>

    <!-- Download Settings -->
    <div class="tpt-admin-section">
        <h2><?php _e('Download Settings', 'tpt-transport-landing'); ?></h2>

        <form method="post" action="options.php">
            <?php settings_fields('tpt_landing_settings'); ?>

            <table class="form-table">
                <tr>
                    <th scope="row"><?php _e('Download URL', 'tpt-transport-landing'); ?></th>
                    <td>
                        <input type="url"
                               name="tpt_download_url"
                               value="<?php echo esc_attr(get_option('tpt_download_url', '')); ?>"
                               class="regular-text"
                               placeholder="https://example.com/download.zip" />
                        <p class="description">
                            <?php _e('URL to the software download file. Leave empty to use GitHub repository.', 'tpt-transport-landing'); ?>
                        </p>
                    </td>
                </tr>

                <tr>
                    <th scope="row"><?php _e('Download Rate Limiting', 'tpt-transport-landing'); ?></th>
                    <td>
                        <label>
                            <input type="checkbox"
                                   name="tpt_download_rate_limit"
                                   value="1"
                                   <?php checked(1, get_option('tpt_download_rate_limit', '1')); ?> />
                            <?php _e('Enable download rate limiting (max 5 downloads per hour per IP)', 'tpt-transport-landing'); ?>
                        </label>
                    </td>
                </tr>

                <tr>
                    <th scope="row"><?php _e('Download Tracking', 'tpt-transport-landing'); ?></th>
                    <td>
                        <label>
                            <input type="checkbox"
                                   name="tpt_download_tracking"
                                   value="1"
                                   <?php checked(1, get_option('tpt_download_tracking', '1')); ?> />
                            <?php _e('Track download events and user information', 'tpt-transport-landing'); ?>
                        </label>
                    </td>
                </tr>
            </table>

            <?php submit_button(__('Save Download Settings', 'tpt-transport-landing')); ?>
        </form>
    </div>

    <!-- Recent Downloads -->
    <div class="tpt-admin-section">
        <h2><?php _e('Recent Downloads', 'tpt-transport-landing'); ?></h2>

        <div class="tpt-downloads-table-container">
            <table class="wp-list-table widefat fixed striped">
                <thead>
                    <tr>
                        <th><?php _e('Date', 'tpt-transport-landing'); ?></th>
                        <th><?php _e('IP Address', 'tpt-transport-landing'); ?></th>
                        <th><?php _e('Country', 'tpt-transport-landing'); ?></th>
                        <th><?php _e('Device', 'tpt-transport-landing'); ?></th>
                        <th><?php _e('Download Type', 'tpt-transport-landing'); ?></th>
                        <th><?php _e('User Agent', 'tpt-transport-landing'); ?></th>
                    </tr>
                </thead>
                <tbody>
                    <?php
                    global $wpdb;
                    $recent_downloads = $wpdb->get_results(
                        $wpdb->prepare(
                            "SELECT * FROM {$wpdb->prefix}tpt_analytics
                             WHERE download_type != ''
                             ORDER BY visit_date DESC LIMIT 50"
                        )
                    );

                    if ($recent_downloads) {
                        foreach ($recent_downloads as $download) {
                            $device_icon = $download->device_type === 'mobile' ? '📱' : ($download->device_type === 'tablet' ? '📱' : '💻');
                            $country = !empty($download->country) && $download->country !== 'Unknown' ? $download->country : '🌍';
                            ?>
                            <tr>
                                <td><?php echo esc_html(date('M j, Y H:i', strtotime($download->visit_date))); ?></td>
                                <td><?php echo esc_html($download->ip_address); ?></td>
                                <td><?php echo esc_html($country); ?></td>
                                <td><?php echo $device_icon . ' ' . esc_html(ucfirst($download->device_type)); ?></td>
                                <td><?php echo esc_html($download->download_type); ?></td>
                                <td><?php echo esc_html(substr($download->user_agent, 0, 50)) . '...'; ?></td>
                            </tr>
                            <?php
                        }
                    } else {
                        ?>
                        <tr>
                            <td colspan="6"><?php _e('No downloads found.', 'tpt-transport-landing'); ?></td>
                        </tr>
                        <?php
                    }
                    ?>
                </tbody>
            </table>
        </div>
    </div>

    <!-- Download Links Management -->
    <div class="tpt-admin-section">
        <h2><?php _e('Download Links', 'tpt-transport-landing'); ?></h2>
        <p><?php _e('Manage different download versions and links.', 'tpt-transport-landing'); ?></p>

        <div class="tpt-download-links">
            <div class="download-link-item">
                <h4><?php _e('Latest Release', 'tpt-transport-landing'); ?></h4>
                <p><?php _e('Current stable version of TPT Transport', 'tpt-transport-landing'); ?></p>
                <div class="link-info">
                    <strong><?php _e('URL:', 'tpt-transport-landing'); ?></strong>
                    <code><?php echo esc_url($this->download_manager->generate_download_url('latest')); ?></code>
                </div>
                <div class="link-actions">
                    <button class="button button-secondary" onclick="copyToClipboard('<?php echo esc_url($this->download_manager->generate_download_url('latest')); ?>')">
                        <?php _e('Copy Link', 'tpt-transport-landing'); ?>
                    </button>
                </div>
            </div>

            <div class="download-link-item">
                <h4><?php _e('GitHub Repository', 'tpt-transport-landing'); ?></h4>
                <p><?php _e('Direct link to GitHub repository for source code', 'tpt-transport-landing'); ?></p>
                <div class="link-info">
                    <strong><?php _e('URL:', 'tpt-transport-landing'); ?></strong>
                    <code>https://github.com/PhillipC05/tpt-transport</code>
                </div>
                <div class="link-actions">
                    <button class="button button-secondary" onclick="copyToClipboard('https://github.com/PhillipC05/tpt-transport')">
                        <?php _e('Copy Link', 'tpt-transport-landing'); ?>
                    </button>
                    <a href="https://github.com/PhillipC05/tpt-transport" target="_blank" class="button button-primary">
                        <?php _e('View on GitHub', 'tpt-transport-landing'); ?>
                    </a>
                </div>
            </div>
        </div>
    </div>

    <!-- Data Management -->
    <div class="tpt-admin-section">
        <h2><?php _e('Data Management', 'tpt-transport-landing'); ?></h2>

        <div class="tpt-data-actions">
            <div class="action-item">
                <h4><?php _e('Export Download Data', 'tpt-transport-landing'); ?></h4>
                <p><?php _e('Download all download tracking data as CSV file.', 'tpt-transport-landing'); ?></p>
                <button id="export-downloads" class="button button-primary">
                    <?php _e('Export CSV', 'tpt-transport-landing'); ?>
                </button>
            </div>

            <div class="action-item">
                <h4><?php _e('Clean Old Data', 'tpt-transport-landing'); ?></h4>
                <p><?php _e('Remove download tracking data older than 90 days.', 'tpt-transport-landing'); ?></p>
                <button id="cleanup-data" class="button button-secondary">
                    <?php _e('Clean Data', 'tpt-transport-landing'); ?>
                </button>
            </div>
        </div>
    </div>
</div>

<script>
// Download Types Chart
const downloadTypeData = <?php echo json_encode($download_stats['download_types'] ?? array()); ?>;
const downloadTypeLabels = downloadTypeData.map(item => item.download_type);
const downloadTypeCounts = downloadTypeData.map(item => item.count);

if (downloadTypeData.length > 0) {
    new Chart(document.getElementById('downloadTypesChart'), {
        type: 'bar',
        data: {
            labels: downloadTypeLabels,
            datasets: [{
                label: '<?php _e('Downloads', 'tpt-transport-landing'); ?>',
                data: downloadTypeCounts,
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
}

// Copy to clipboard function
function copyToClipboard(text) {
    navigator.clipboard.writeText(text).then(function() {
        // Show success message
        const notification = document.createElement('div');
        notification.className = 'notice notice-success is-dismissible';
        notification.innerHTML = '<p><?php _e('Link copied to clipboard!', 'tpt-transport-landing'); ?></p>';
        document.querySelector('.wrap').insertBefore(notification, document.querySelector('.wrap').firstChild);

        setTimeout(() => {
            notification.remove();
        }, 3000);
    });
}

// Export downloads
document.getElementById('export-downloads').addEventListener('click', function() {
    window.location.href = ajaxurl + '?action=tpt_export_downloads&nonce=' + tptAjax.nonce;
});

// Cleanup data
document.getElementById('cleanup-data').addEventListener('click', function() {
    if (confirm('<?php _e('Are you sure you want to delete old download data? This action cannot be undone.', 'tpt-transport-landing'); ?>')) {
        fetch(ajaxurl, {
            method: 'POST',
            headers: {
                'Content-Type': 'application/x-www-form-urlencoded',
            },
            body: 'action=tpt_cleanup_download_data&nonce=' + tptAjax.nonce
        })
        .then(response => response.json())
        .then(data => {
            if (data.success) {
                location.reload();
            } else {
                alert('<?php _e('Error cleaning data.', 'tpt-transport-landing'); ?>');
            }
        });
    }
});
</script>

<style>
.tpt-downloads-wrap {
    margin: 20px 0 0 0;
}

.tpt-stats-grid {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(250px, 1fr));
    gap: 20px;
    margin-bottom: 30px;
}

.tpt-stat-card {
    background: #fff;
    padding: 25px;
    border-radius: 8px;
    box-shadow: 0 2px 4px rgba(0,0,0,0.1);
    display: flex;
    align-items: center;
    gap: 20px;
}

.stat-icon {
    font-size: 2.5em;
    width: 60px;
    text-align: center;
}

.stat-content h3 {
    margin: 0 0 5px 0;
    font-size: 2em;
    color: #2c3e50;
}

.stat-content p {
    margin: 0;
    color: #7f8c8d;
    font-size: 0.9em;
}

.tpt-chart-container {
    background: #fff;
    padding: 25px;
    border-radius: 8px;
    box-shadow: 0 2px 4px rgba(0,0,0,0.1);
    margin-bottom: 30px;
}

.tpt-chart-container h3 {
    margin: 0 0 20px 0;
    color: #2c3e50;
    font-size: 1.2em;
}

.tpt-admin-section {
    background: #fff;
    padding: 30px;
    border-radius: 8px;
    box-shadow: 0 2px 4px rgba(0,0,0,0.1);
    margin-bottom: 30px;
}

.tpt-admin-section h2 {
    margin: 0 0 20px 0;
    color: #2c3e50;
    font-size: 1.5em;
}

.tpt-downloads-table-container {
    overflow-x: auto;
}

.tpt-download-links {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(400px, 1fr));
    gap: 20px;
}

.download-link-item {
    background: #f8f9fa;
    padding: 20px;
    border-radius: 6px;
    border-left: 4px solid #3498db;
}

.download-link-item h4 {
    margin: 0 0 10px 0;
    color: #2c3e50;
}

.download-link-item p {
    margin: 0 0 15px 0;
    color: #6c757d;
}

.link-info {
    margin-bottom: 15px;
}

.link-info code {
    background: #e9ecef;
    padding: 5px 8px;
    border-radius: 3px;
    font-family: monospace;
    word-break: break-all;
    display: block;
    margin-top: 5px;
}

.link-actions {
    display: flex;
    gap: 10px;
    flex-wrap: wrap;
}

.tpt-data-actions {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(300px, 1fr));
    gap: 20px;
}

.action-item {
    background: #f8f9fa;
    padding: 20px;
    border-radius: 6px;
}

.action-item h4 {
    margin: 0 0 10px 0;
    color: #2c3e50;
}

.action-item p {
    margin: 0 0 15px 0;
    color: #6c757d;
}

@media (max-width: 768px) {
    .tpt-stats-grid {
        grid-template-columns: 1fr;
    }

    .tpt-download-links {
        grid-template-columns: 1fr;
    }

    .tpt-data-actions {
        grid-template-columns: 1fr;
    }

    .tpt-stat-card {
        flex-direction: column;
        text-align: center;
        gap: 15px;
    }

    .link-actions {
        flex-direction: column;
    }

    .link-actions .button {
        width: 100%;
    }
}
</style>
