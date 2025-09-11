<?php
/**
 * Download Manager Class for TPT Transport Landing Page
 * Handles software downloads and tracking
 */

if (!defined('ABSPATH')) {
    exit;
}

class TPT_Download_Manager {

    private $download_url;
    private $analytics;

    public function __construct() {
        $this->download_url = get_option('tpt_download_url', '');
        $this->analytics = new TPT_Analytics();
    }

    /**
     * Initialize download manager
     */
    public function init() {
        // Handle download requests
        add_action('wp_ajax_tpt_download', array($this, 'handle_download'));
        add_action('wp_ajax_nopriv_tpt_download', array($this, 'handle_download'));

        // Add download tracking
        add_action('wp_enqueue_scripts', array($this, 'enqueue_download_scripts'));
    }

    /**
     * Render download section
     */
    public function render_download_section($atts = array()) {
        // Default attributes
        $atts = shortcode_atts(array(
            'title' => __('Download TPT Transport', 'tpt-transport-landing'),
            'description' => __('Get the latest version of our transport platform software.', 'tpt-transport-landing'),
            'button_text' => __('Download Now', 'tpt-transport-landing'),
            'version' => '1.0.0',
            'file_size' => '50MB',
            'show_requirements' => 'true',
            'show_changelog' => 'true'
        ), $atts);

        ob_start();
        ?>
        <div class="tpt-download-section">
            <div class="download-header">
                <h2><?php echo esc_html($atts['title']); ?></h2>
                <p><?php echo esc_html($atts['description']); ?></p>
            </div>

            <div class="download-info">
                <div class="download-details">
                    <div class="detail-item">
                        <span class="label"><?php _e('Version:', 'tpt-transport-landing'); ?></span>
                        <span class="value"><?php echo esc_html($atts['version']); ?></span>
                    </div>
                    <div class="detail-item">
                        <span class="label"><?php _e('File Size:', 'tpt-transport-landing'); ?></span>
                        <span class="value"><?php echo esc_html($atts['file_size']); ?></span>
                    </div>
                    <div class="detail-item">
                        <span class="label"><?php _e('Last Updated:', 'tpt-transport-landing'); ?></span>
                        <span class="value"><?php echo esc_html(date('M j, Y')); ?></span>
                    </div>
                </div>

                <div class="download-button-container">
                    <button id="tpt-download-btn"
                            class="tpt-download-btn"
                            data-version="<?php echo esc_attr($atts['version']); ?>">
                        <span class="btn-text"><?php echo esc_html($atts['button_text']); ?></span>
                        <span class="btn-icon">↓</span>
                    </button>
                    <div class="download-progress" style="display: none;">
                        <div class="progress-bar">
                            <div class="progress-fill"></div>
                        </div>
                        <span class="progress-text"><?php _e('Preparing download...', 'tpt-transport-landing'); ?></span>
                    </div>
                </div>
            </div>

            <?php if ($atts['show_requirements'] === 'true'): ?>
            <div class="system-requirements">
                <h3><?php _e('System Requirements', 'tpt-transport-landing'); ?></h3>
                <div class="requirements-grid">
                    <div class="requirement">
                        <h4><?php _e('Server Requirements', 'tpt-transport-landing'); ?></h4>
                        <ul>
                            <li>PHP 7.4 or higher</li>
                            <li>MySQL 5.7 or higher / PostgreSQL 9.6 or higher</li>
                            <li>Apache/Nginx web server</li>
                            <li>SSL certificate (HTTPS)</li>
                            <li>2GB RAM minimum</li>
                        </ul>
                    </div>
                    <div class="requirement">
                        <h4><?php _e('Client Requirements', 'tpt-transport-landing'); ?></h4>
                        <ul>
                            <li>Modern web browser (Chrome, Firefox, Safari, Edge)</li>
                            <li>JavaScript enabled</li>
                            <li>Internet connection</li>
                            <li>GPS capability (for location services)</li>
                        </ul>
                    </div>
                </div>
            </div>
            <?php endif; ?>

            <?php if ($atts['show_changelog'] === 'true'): ?>
            <div class="changelog">
                <h3><?php _e('What\'s New in v' . $atts['version'], 'tpt-transport-landing'); ?></h3>
                <div class="changelog-content">
                    <div class="changelog-item">
                        <h4><?php _e('🚀 Performance Improvements', 'tpt-transport-landing'); ?></h4>
                        <p><?php _e('Enhanced database queries, Redis caching, and optimized frontend assets for better performance.', 'tpt-transport-landing'); ?></p>
                    </div>
                    <div class="changelog-item">
                        <h4><?php _e('🔒 Security Enhancements', 'tpt-transport-landing'); ?></h4>
                        <p><?php _e('Improved authentication, encryption, and security headers for better protection.', 'tpt-transport-landing'); ?></p>
                    </div>
                    <div class="changelog-item">
                        <h4><?php _e('📱 Mobile Optimization', 'tpt-transport-landing'); ?></h4>
                        <p><?php _e('Better mobile experience with responsive design and touch optimizations.', 'tpt-transport-landing'); ?></p>
                    </div>
                    <div class="changelog-item">
                        <h4><?php _e('🛠️ Developer Tools', 'tpt-transport-landing'); ?></h4>
                        <p><?php _e('Enhanced API documentation, testing tools, and development environment setup.', 'tpt-transport-landing'); ?></p>
                    </div>
                </div>
            </div>
            <?php endif; ?>

            <div class="download-notice">
                <p><?php _e('By downloading, you agree to our Terms of Service and Privacy Policy.', 'tpt-transport-landing'); ?></p>
            </div>
        </div>

        <script>
        jQuery(document).ready(function($) {
            $('#tpt-download-btn').on('click', function(e) {
                e.preventDefault();

                var $btn = $(this);
                var $progress = $('.download-progress');
                var $progressFill = $('.progress-fill');
                var $progressText = $('.progress-text');

                // Disable button
                $btn.prop('disabled', true);

                // Show progress
                $progress.show();
                $progressText.text('<?php _e('Preparing download...', 'tpt-transport-landing'); ?>');

                // Simulate progress
                var progress = 0;
                var interval = setInterval(function() {
                    progress += Math.random() * 15;
                    if (progress > 90) progress = 90;

                    $progressFill.css('width', progress + '%');

                    if (progress < 30) {
                        $progressText.text('<?php _e('Preparing download...', 'tpt-transport-landing'); ?>');
                    } else if (progress < 60) {
                        $progressText.text('<?php _e('Connecting to server...', 'tpt-transport-landing'); ?>');
                    } else {
                        $progressText.text('<?php _e('Starting download...', 'tpt-transport-landing'); ?>');
                    }
                }, 200);

                // Track download
                $.ajax({
                    url: tptAjax.ajaxurl,
                    type: 'POST',
                    data: {
                        action: 'tpt_track_download',
                        nonce: tptAjax.nonce,
                        download_type: 'software'
                    }
                });

                // Start download after a short delay
                setTimeout(function() {
                    clearInterval(interval);
                    $progressFill.css('width', '100%');
                    $progressText.text('<?php _e('Download starting...', 'tpt-transport-landing'); ?>');

                    // Trigger download
                    setTimeout(function() {
                        window.location.href = '<?php echo esc_url($this->get_download_url()); ?>';
                        $btn.prop('disabled', false);
                        $progress.hide();
                        $progressFill.css('width', '0%');
                    }, 500);
                }, 2000);
            });
        });
        </script>
        <?php
        return ob_get_clean();
    }

    /**
     * Handle download request
     */
    public function handle_download() {
        try {
            // Verify nonce
            if (!wp_verify_nonce($_POST['nonce'], 'tpt_landing_nonce')) {
                throw new Exception(__('Security check failed.', 'tpt-transport-landing'));
            }

            // Track download
            $this->analytics->track_download(array(
                'ip_address' => $_SERVER['REMOTE_ADDR'],
                'user_agent' => $_SERVER['HTTP_USER_AGENT'],
                'country' => $this->get_country_from_ip($_SERVER['REMOTE_ADDR']),
                'device_type' => $this->get_device_type($_SERVER['HTTP_USER_AGENT']),
                'download_type' => sanitize_text_field($_POST['download_type'] ?? 'unknown'),
                'timestamp' => current_time('mysql')
            ));

            wp_send_json_success();

        } catch (Exception $e) {
            wp_send_json_error(array(
                'message' => $e->getMessage()
            ));
        }
    }

    /**
     * Get download URL
     */
    private function get_download_url() {
        if (!empty($this->download_url)) {
            return $this->download_url;
        }

        // Fallback to GitHub release or local file
        return 'https://github.com/PhillipC05/tpt-transport/archive/main.zip';
    }

    /**
     * Get country from IP (simplified)
     */
    private function get_country_from_ip($ip) {
        // In production, integrate with a geolocation service
        return 'Unknown';
    }

    /**
     * Get device type from user agent
     */
    private function get_device_type($user_agent) {
        if (preg_match('/mobile/i', $user_agent)) {
            return 'mobile';
        } elseif (preg_match('/tablet/i', $user_agent)) {
            return 'tablet';
        } else {
            return 'desktop';
        }
    }

    /**
     * Enqueue download scripts
     */
    public function enqueue_download_scripts() {
        wp_enqueue_script(
            'tpt-download-script',
            TPT_LANDING_PLUGIN_URL . 'assets/js/download.js',
            array('jquery'),
            TPT_LANDING_VERSION,
            true
        );
    }

    /**
     * Get download statistics
     */
    public function get_download_stats($period = '30 days') {
        global $wpdb;

        $table_name = $wpdb->prefix . 'tpt_analytics';

        // Check if table exists
        if ($wpdb->get_var("SHOW TABLES LIKE '$table_name'") != $table_name) {
            return array(
                'total_downloads' => 0,
                'downloads_today' => 0,
                'downloads_this_week' => 0,
                'downloads_this_month' => 0,
                'download_types' => array()
            );
        }

        $date_condition = $this->get_date_condition($period);

        $stats = array(
            'total_downloads' => $wpdb->get_var("SELECT COUNT(*) FROM {$table_name} WHERE download_type != '' {$date_condition}"),
            'downloads_today' => $wpdb->get_var("SELECT COUNT(*) FROM {$table_name} WHERE download_type != '' AND DATE(visit_date) = CURDATE()"),
            'downloads_this_week' => $wpdb->get_var("SELECT COUNT(*) FROM {$table_name} WHERE download_type != '' AND YEARWEEK(visit_date) = YEARWEEK(CURDATE())"),
            'downloads_this_month' => $wpdb->get_var("SELECT COUNT(*) FROM {$table_name} WHERE download_type != '' AND MONTH(visit_date) = MONTH(CURDATE()) AND YEAR(visit_date) = YEAR(CURDATE())"),
            'download_types' => $this->get_download_types($date_condition)
        );

        return $stats;
    }

    /**
     * Get download types breakdown
     */
    private function get_download_types($date_condition) {
        global $wpdb;

        $results = $wpdb->get_results("
            SELECT download_type, COUNT(*) as count
            FROM {$wpdb->prefix}tpt_analytics
            WHERE download_type != '' {$date_condition}
            GROUP BY download_type
            ORDER BY count DESC
        ", ARRAY_A);

        return $results ?: array();
    }

    /**
     * Get date condition for SQL queries
     */
    private function get_date_condition($period) {
        $now = current_time('timestamp');

        switch ($period) {
            case '7 days':
                $days = 7;
                break;
            case '30 days':
                $days = 30;
                break;
            case '90 days':
                $days = 90;
                break;
            default:
                $days = 30;
        }

        $start_date = date('Y-m-d H:i:s', strtotime("-{$days} days", $now));
        return $wpdb->prepare("AND visit_date >= %s", $start_date);
    }

    /**
     * Generate download URL for specific version
     */
    public function generate_download_url($version = 'latest') {
        if ($version === 'latest') {
            return $this->get_download_url();
        }

        // For specific versions, you could have different URLs
        return $this->get_download_url() . '?version=' . urlencode($version);
    }

    /**
     * Check if download is allowed for current user/IP
     */
    public function is_download_allowed($ip_address = null) {
        if (!$ip_address) {
            $ip_address = $_SERVER['REMOTE_ADDR'];
        }

        // Basic rate limiting - max 5 downloads per hour per IP
        global $wpdb;
        $table_name = $wpdb->prefix . 'tpt_analytics';

        $hour_ago = date('Y-m-d H:i:s', strtotime('-1 hour'));
        $recent_downloads = $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM {$table_name}
             WHERE ip_address = %s
             AND download_type != ''
             AND visit_date > %s",
            $ip_address,
            $hour_ago
        ));

        return $recent_downloads < 5;
    }

    /**
     * Log download attempt
     */
    public function log_download_attempt($ip_address, $user_agent, $version = 'latest', $allowed = true) {
        $log_data = array(
            'timestamp' => current_time('mysql'),
            'ip_address' => $ip_address,
            'user_agent' => $user_agent,
            'version' => $version,
            'allowed' => $allowed ? 1 : 0
        );

        // Store in database
        global $wpdb;
        $wpdb->insert(
            $wpdb->prefix . 'tpt_download_attempts',
            $log_data,
            array('%s', '%s', '%s', '%s', '%d')
        );
    }

    /**
     * Clean up old download logs
     */
    public function cleanup_old_logs($days = 90) {
        global $wpdb;

        $wpdb->query($wpdb->prepare(
            "DELETE FROM {$wpdb->prefix}tpt_download_attempts WHERE timestamp < DATE_SUB(NOW(), INTERVAL %d DAY)",
            $days
        ));

        return $wpdb->rows_affected;
    }
}
