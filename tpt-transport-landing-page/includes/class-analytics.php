<?php
/**
 * Analytics Class for TPT Transport Landing Page
 * Handles visitor tracking and analytics
 */

if (!defined('ABSPATH')) {
    exit;
}

class TPT_Analytics {

    private $table_name;

    public function __construct() {
        global $wpdb;
        $this->table_name = $wpdb->prefix . 'tpt_analytics';
    }

    /**
     * Initialize analytics
     */
    public function init() {
        // Add tracking code to footer
        add_action('wp_footer', array($this, 'add_tracking_code'));

        // Track page visits
        add_action('wp', array($this, 'track_page_visit'));
    }

    /**
     * Track page visit
     */
    public function track_page_visit() {
        if (is_admin() || wp_doing_ajax() || wp_doing_cron()) {
            return;
        }

        // Only track if analytics is enabled
        if (!get_option('tpt_analytics_enabled', '1')) {
            return;
        }

        // Don't track bots
        if ($this->is_bot()) {
            return;
        }

        $data = array(
            'ip_address' => $this->get_client_ip(),
            'user_agent' => $_SERVER['HTTP_USER_AGENT'] ?? '',
            'country' => $this->get_country_from_ip($this->get_client_ip()),
            'device_type' => $this->get_device_type(),
            'page_url' => $this->get_current_url(),
            'visit_date' => current_time('mysql')
        );

        $this->insert_visit($data);
    }

    /**
     * Track visit with custom data
     */
    public function track_visit($data) {
        if (!get_option('tpt_analytics_enabled', '1')) {
            return false;
        }

        return $this->insert_visit($data);
    }

    /**
     * Track download
     */
    public function track_download($data) {
        if (!get_option('tpt_analytics_enabled', '1')) {
            return false;
        }

        global $wpdb;

        $result = $wpdb->insert(
            $this->table_name,
            array(
                'ip_address' => $data['ip_address'],
                'user_agent' => $data['user_agent'],
                'country' => $data['country'],
                'device_type' => $data['device_type'],
                'download_type' => $data['download_type'],
                'visit_date' => $data['timestamp']
            ),
            array('%s', '%s', '%s', '%s', '%s', '%s')
        );

        return $result !== false;
    }

    /**
     * Insert visit data
     */
    private function insert_visit($data) {
        global $wpdb;

        // Check if we should throttle tracking (avoid duplicate visits within short time)
        $recent_visit = $wpdb->get_var($wpdb->prepare(
            "SELECT id FROM {$this->table_name}
             WHERE ip_address = %s
             AND page_url = %s
             AND visit_date > DATE_SUB(NOW(), INTERVAL 1 HOUR)",
            $data['ip_address'],
            $data['page_url']
        ));

        if ($recent_visit) {
            return true; // Already tracked recently
        }

        $result = $wpdb->insert(
            $this->table_name,
            array(
                'ip_address' => $data['ip_address'],
                'user_agent' => $data['user_agent'],
                'country' => $data['country'],
                'device_type' => $data['device_type'],
                'page_url' => $data['page_url'],
                'visit_date' => $data['visit_date']
            ),
            array('%s', '%s', '%s', '%s', '%s', '%s')
        );

        return $result !== false;
    }

    /**
     * Get analytics data
     */
    public function get_analytics_data($period = '30 days') {
        global $wpdb;

        $date_condition = $this->get_date_condition($period);

        $data = array(
            'total_visits' => $this->get_total_visits($date_condition),
            'unique_visitors' => $this->get_unique_visitors($date_condition),
            'device_breakdown' => $this->get_device_breakdown($date_condition),
            'country_breakdown' => $this->get_country_breakdown($date_condition),
            'downloads' => $this->get_download_stats($date_condition),
            'daily_visits' => $this->get_daily_visits($date_condition)
        );

        return $data;
    }

    /**
     * Get total visits
     */
    private function get_total_visits($date_condition) {
        global $wpdb;

        return $wpdb->get_var("
            SELECT COUNT(*) FROM {$this->table_name}
            WHERE download_type = '' {$date_condition}
        ");
    }

    /**
     * Get unique visitors
     */
    private function get_unique_visitors($date_condition) {
        global $wpdb;

        return $wpdb->get_var("
            SELECT COUNT(DISTINCT ip_address) FROM {$this->table_name}
            WHERE download_type = '' {$date_condition}
        ");
    }

    /**
     * Get device breakdown
     */
    private function get_device_breakdown($date_condition) {
        global $wpdb;

        $results = $wpdb->get_results("
            SELECT device_type, COUNT(*) as count
            FROM {$this->table_name}
            WHERE device_type != '' {$date_condition}
            GROUP BY device_type
            ORDER BY count DESC
        ", ARRAY_A);

        return $results ?: array();
    }

    /**
     * Get country breakdown
     */
    private function get_country_breakdown($date_condition) {
        global $wpdb;

        $results = $wpdb->get_results("
            SELECT country, COUNT(*) as count
            FROM {$this->table_name}
            WHERE country != '' AND country != 'Unknown' {$date_condition}
            GROUP BY country
            ORDER BY count DESC
            LIMIT 10
        ", ARRAY_A);

        return $results ?: array();
    }

    /**
     * Get download stats
     */
    private function get_download_stats($date_condition) {
        global $wpdb;

        $results = $wpdb->get_results("
            SELECT download_type, COUNT(*) as count
            FROM {$this->table_name}
            WHERE download_type != '' {$date_condition}
            GROUP BY download_type
            ORDER BY count DESC
        ", ARRAY_A);

        return $results ?: array();
    }

    /**
     * Get daily visits
     */
    private function get_daily_visits($date_condition) {
        global $wpdb;

        $results = $wpdb->get_results("
            SELECT DATE(visit_date) as date, COUNT(*) as visits
            FROM {$this->table_name}
            WHERE download_type = '' {$date_condition}
            GROUP BY DATE(visit_date)
            ORDER BY date ASC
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
     * Get client IP address
     */
    private function get_client_ip() {
        $ip_headers = array(
            'HTTP_CF_CONNECTING_IP',
            'HTTP_CLIENT_IP',
            'HTTP_X_FORWARDED_FOR',
            'HTTP_X_FORWARDED',
            'HTTP_X_CLUSTER_CLIENT_IP',
            'HTTP_FORWARDED_FOR',
            'HTTP_FORWARDED',
            'REMOTE_ADDR'
        );

        foreach ($ip_headers as $header) {
            if (!empty($_SERVER[$header])) {
                $ip = $_SERVER[$header];

                // Handle comma-separated IPs (from X-Forwarded-For)
                if (strpos($ip, ',') !== false) {
                    $ip = trim(explode(',', $ip)[0]);
                }

                // Validate IP
                if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
                    return $ip;
                }
            }
        }

        return $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1';
    }

    /**
     * Get country from IP (simplified - use a proper geolocation service in production)
     */
    private function get_country_from_ip($ip) {
        // For production, integrate with a geolocation service like:
        // - MaxMind GeoIP
        // - ipapi.co
        // - ipinfo.io

        // For now, return 'Unknown'
        return 'Unknown';
    }

    /**
     * Get device type from user agent
     */
    private function get_device_type() {
        $user_agent = $_SERVER['HTTP_USER_AGENT'] ?? '';

        if (preg_match('/(tablet|ipad|playbook)|(android(?!.*(mobi|opera mini)))/i', $user_agent)) {
            return 'tablet';
        }

        if (preg_match('/(up.browser|up.link|mmp|symbian|smartphone|midp|wap|phone|android|iemobile)/i', $user_agent)) {
            return 'mobile';
        }

        if (preg_match('/(ipad|ipod|iphone)/i', $user_agent)) {
            return 'mobile';
        }

        return 'desktop';
    }

    /**
     * Get current URL
     */
    private function get_current_url() {
        if (isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] === 'on') {
            $protocol = 'https://';
        } else {
            $protocol = 'http://';
        }

        $host = $_SERVER['HTTP_HOST'] ?? 'localhost';
        $uri = $_SERVER['REQUEST_URI'] ?? '/';

        return $protocol . $host . $uri;
    }

    /**
     * Check if visitor is a bot
     */
    private function is_bot() {
        $user_agent = $_SERVER['HTTP_USER_AGENT'] ?? '';

        $bots = array(
            'googlebot', 'bingbot', 'slurp', 'duckduckbot', 'baiduspider',
            'yandexbot', 'sogou', 'exabot', 'facebookexternalhit', 'twitterbot',
            'linkedinbot', 'whatsapp', 'telegrambot', 'discordbot'
        );

        $user_agent_lower = strtolower($user_agent);

        foreach ($bots as $bot) {
            if (strpos($user_agent_lower, $bot) !== false) {
                return true;
            }
        }

        return false;
    }

    /**
     * Add tracking code to footer
     */
    public function add_tracking_code() {
        if (!get_option('tpt_analytics_enabled', '1')) {
            return;
        }

        // Add Google Analytics if configured
        $ga_id = get_option('tpt_ga_tracking_id');
        if (!empty($ga_id)) {
            $this->add_google_analytics($ga_id);
        }

        // Add custom tracking code
        ?>
        <script>
        jQuery(document).ready(function($) {
            // Track page view
            $.ajax({
                url: tptAjax.ajaxurl,
                type: 'POST',
                data: {
                    action: 'tpt_track_visit',
                    nonce: tptAjax.nonce,
                    page_url: window.location.href
                }
            });

            // Track downloads
            $('a[href*=".zip"], a[href*=".exe"], a[href*=".dmg"], a[href*="download"]').on('click', function(e) {
                var downloadType = $(this).attr('href').split('.').pop();
                $.ajax({
                    url: tptAjax.ajaxurl,
                    type: 'POST',
                    data: {
                        action: 'tpt_track_download',
                        nonce: tptAjax.nonce,
                        download_type: downloadType
                    }
                });
            });
        });
        </script>
        <?php
    }

    /**
     * Add Google Analytics code
     */
    private function add_google_analytics($ga_id) {
        if (strpos($ga_id, 'G-') === 0) {
            // GA4
            ?>
            <!-- Google Analytics (GA4) -->
            <script async src="https://www.googletagmanager.com/gtag/js?id=<?php echo esc_attr($ga_id); ?>"></script>
            <script>
            window.dataLayer = window.dataLayer || [];
            function gtag(){dataLayer.push(arguments);}
            gtag('js', new Date());
            gtag('config', '<?php echo esc_attr($ga_id); ?>');
            </script>
            <?php
        } elseif (strpos($ga_id, 'UA-') === 0) {
            // Universal Analytics
            ?>
            <!-- Google Analytics (Universal) -->
            <script>
            (function(i,s,o,g,r,a,m){i['GoogleAnalyticsObject']=r;i[r]=i[r]||function(){
            (i[r].q=i[r].q||[]).push(arguments)},i[r].l=1*new Date();a=s.createElement(o),
            m=s.getElementsByTagName(o)[0];a.async=1;a.src=g;m.parentNode.insertBefore(a,m)
            })(window,document,'script','https://www.google-analytics.com/analytics.js','ga');
            ga('create', '<?php echo esc_attr($ga_id); ?>', 'auto');
            ga('send', 'pageview');
            </script>
            <?php
        }
    }

    /**
     * Clean up old analytics data
     */
    public function cleanup_old_data($days = 90) {
        global $wpdb;

        $wpdb->query($wpdb->prepare(
            "DELETE FROM {$this->table_name} WHERE visit_date < DATE_SUB(NOW(), INTERVAL %d DAY)",
            $days
        ));

        return $wpdb->rows_affected;
    }
}
