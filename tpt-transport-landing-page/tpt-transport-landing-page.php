<?php
/**
 * Plugin Name: TPT Transport Landing Page
 * Plugin URI: https://tpt-transport.com
 * Description: A comprehensive landing page plugin for TPT Transport platform with contact forms, donations, downloads, and visitor tracking.
 * Version: 1.0.0
 * Author: TPT Solutions
 * Author URI: https://tptsolutions.co.nz
 * License: GPL v2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: tpt-transport-landing
 * Requires at least: 5.0
 * Tested up to: 6.4
 * Requires PHP: 7.4
 */

// Prevent direct access
if (!defined('ABSPATH')) {
    exit;
}

// Define plugin constants
define('TPT_LANDING_VERSION', '1.0.0');
define('TPT_LANDING_PLUGIN_DIR', plugin_dir_path(__FILE__));
define('TPT_LANDING_PLUGIN_URL', plugin_dir_url(__FILE__));
define('TPT_LANDING_PLUGIN_BASENAME', plugin_basename(__FILE__));

// Include required files
require_once TPT_LANDING_PLUGIN_DIR . 'includes/class-tpt-landing.php';
require_once TPT_LANDING_PLUGIN_DIR . 'includes/class-analytics.php';
require_once TPT_LANDING_PLUGIN_DIR . 'includes/class-contact-form.php';
require_once TPT_LANDING_PLUGIN_DIR . 'includes/class-download-manager.php';

/**
 * Main Plugin Class
 */
class TPT_Transport_Landing {

    private static $instance = null;
    private $analytics;
    private $contact_form;
    private $download_manager;

    /**
     * Get singleton instance
     */
    public static function get_instance() {
        if (null === self::$instance) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    /**
     * Constructor
     */
    private function __construct() {
        $this->init_hooks();
        $this->load_dependencies();
    }

    /**
     * Initialize hooks
     */
    private function init_hooks() {
        add_action('init', array($this, 'init'));
        add_action('admin_init', array($this, 'admin_init'));
        add_action('admin_menu', array($this, 'add_admin_menu'));
        add_action('wp_enqueue_scripts', array($this, 'enqueue_scripts'));
        add_action('admin_enqueue_scripts', array($this, 'enqueue_admin_scripts'));
        add_shortcode('tpt_landing_page', array($this, 'landing_page_shortcode'));
        add_shortcode('tpt_contact_form', array($this, 'contact_form_shortcode'));
        add_shortcode('tpt_download_section', array($this, 'download_section_shortcode'));
        add_shortcode('tpt_donation_section', array($this, 'donation_section_shortcode'));
    }

    /**
     * Load dependencies
     */
    private function load_dependencies() {
        $this->analytics = new TPT_Analytics();
        $this->contact_form = new TPT_Contact_Form();
        $this->download_manager = new TPT_Download_Manager();
    }

    /**
     * Initialize plugin
     */
    public function init() {
        // Load text domain
        load_plugin_textdomain('tpt-transport-landing', false, dirname(TPT_LANDING_PLUGIN_BASENAME) . '/languages/');

        // Initialize components
        $this->analytics->init();
        $this->contact_form->init();
        $this->download_manager->init();

        // Register custom post types if needed
        $this->register_post_types();

        // Add AJAX handlers
        add_action('wp_ajax_tpt_track_visit', array($this, 'track_visit'));
        add_action('wp_ajax_nopriv_tpt_track_visit', array($this, 'track_visit'));
        add_action('wp_ajax_tpt_track_download', array($this, 'track_download'));
        add_action('wp_ajax_nopriv_tpt_track_download', array($this, 'track_download'));
    }

    /**
     * Admin initialization
     */
    public function admin_init() {
        // Register settings
        register_setting('tpt_landing_settings', 'tpt_contact_email');
        register_setting('tpt_landing_settings', 'tpt_paypal_link');
        register_setting('tpt_landing_settings', 'tpt_download_url');
        register_setting('tpt_landing_settings', 'tpt_analytics_enabled');
        register_setting('tpt_landing_settings', 'tpt_ga_tracking_id');

        // Add settings sections
        add_settings_section(
            'tpt_general_settings',
            __('General Settings', 'tpt-transport-landing'),
            array($this, 'general_settings_callback'),
            'tpt_landing_settings'
        );

        // Add settings fields
        add_settings_field(
            'tpt_contact_email',
            __('Contact Email', 'tpt-transport-landing'),
            array($this, 'contact_email_callback'),
            'tpt_landing_settings',
            'tpt_general_settings'
        );

        add_settings_field(
            'tpt_paypal_link',
            __('PayPal Donation Link', 'tpt-transport-landing'),
            array($this, 'paypal_link_callback'),
            'tpt_landing_settings',
            'tpt_general_settings'
        );

        add_settings_field(
            'tpt_download_url',
            __('Download URL', 'tpt-transport-landing'),
            array($this, 'download_url_callback'),
            'tpt_landing_settings',
            'tpt_transport_settings'
        );

        add_settings_field(
            'tpt_analytics_enabled',
            __('Enable Analytics', 'tpt-transport-landing'),
            array($this, 'analytics_enabled_callback'),
            'tpt_landing_settings',
            'tpt_analytics_settings'
        );

        add_settings_field(
            'tpt_ga_tracking_id',
            __('Google Analytics Tracking ID', 'tpt-transport-landing'),
            array($this, 'ga_tracking_callback'),
            'tpt_landing_settings',
            'tpt_analytics_settings'
        );
    }

    /**
     * Add admin menu
     */
    public function add_admin_menu() {
        add_menu_page(
            __('TPT Transport', 'tpt-transport-landing'),
            __('TPT Transport', 'tpt-transport-landing'),
            'manage_options',
            'tpt-transport-landing',
            array($this, 'admin_page'),
            'dashicons-location-alt',
            30
        );

        add_submenu_page(
            'tpt-transport-landing',
            __('Analytics', 'tpt-transport-landing'),
            __('Analytics', 'tpt-transport-landing'),
            'manage_options',
            'tpt-analytics',
            array($this, 'analytics_page')
        );

        add_submenu_page(
            'tpt-transport-landing',
            __('Downloads', 'tpt-transport-landing'),
            __('Downloads', 'tpt-transport-landing'),
            'manage_options',
            'tpt-downloads',
            array($this, 'downloads_page')
        );
    }

    /**
     * Enqueue frontend scripts
     */
    public function enqueue_scripts() {
        wp_enqueue_style(
            'tpt-landing-styles',
            TPT_LANDING_PLUGIN_URL . 'assets/css/tpt-landing.css',
            array(),
            TPT_LANDING_VERSION
        );

        wp_enqueue_script(
            'tpt-landing-script',
            TPT_LANDING_PLUGIN_URL . 'assets/js/tpt-landing.js',
            array('jquery'),
            TPT_LANDING_VERSION,
            true
        );

        // Localize script
        wp_localize_script('tpt-landing-script', 'tptAjax', array(
            'ajaxurl' => admin_url('admin-ajax.php'),
            'nonce' => wp_create_nonce('tpt_landing_nonce')
        ));
    }

    /**
     * Enqueue admin scripts
     */
    public function enqueue_admin_scripts($hook) {
        if (strpos($hook, 'tpt-transport') === false) {
            return;
        }

        wp_enqueue_style(
            'tpt-admin-styles',
            TPT_LANDING_PLUGIN_URL . 'assets/css/tpt-admin.css',
            array(),
            TPT_LANDING_VERSION
        );

        wp_enqueue_script(
            'tpt-admin-script',
            TPT_LANDING_PLUGIN_URL . 'assets/js/tpt-admin.js',
            array('jquery'),
            TPT_LANDING_VERSION,
            true
        );

        // Enqueue Chart.js for analytics
        wp_enqueue_script(
            'chart-js',
            'https://cdn.jsdelivr.net/npm/chart.js',
            array(),
            '4.2.1',
            true
        );
    }

    /**
     * Register custom post types
     */
    private function register_post_types() {
        // Register download post type for tracking
        register_post_type('tpt_download', array(
            'labels' => array(
                'name' => __('Downloads', 'tpt-transport-landing'),
                'singular_name' => __('Download', 'tpt-transport-landing'),
            ),
            'public' => false,
            'show_ui' => true,
            'show_in_menu' => 'tpt-transport-landing',
            'supports' => array('title'),
            'capability_type' => 'post',
        ));
    }

    /**
     * Landing page shortcode
     */
    public function landing_page_shortcode($atts) {
        ob_start();
        include TPT_LANDING_PLUGIN_DIR . 'templates/landing-page.php';
        return ob_get_clean();
    }

    /**
     * Contact form shortcode
     */
    public function contact_form_shortcode($atts) {
        return $this->contact_form->render_form($atts);
    }

    /**
     * Download section shortcode
     */
    public function download_section_shortcode($atts) {
        return $this->download_manager->render_download_section($atts);
    }

    /**
     * Donation section shortcode
     */
    public function donation_section_shortcode($atts) {
        ob_start();
        ?>
        <div class="tpt-donation-section">
            <h3><?php _e('Support TPT Transport', 'tpt-transport-landing'); ?></h3>
            <p><?php _e('Help us continue developing innovative transport solutions.', 'tpt-transport-landing'); ?></p>
            <a href="https://www.paypal.com/ncp/payment/F8UD4U7R8LY9W"
               class="tpt-donation-button"
               target="_blank"
               rel="noopener noreferrer">
                <?php _e('Donate via PayPal', 'tpt-transport-landing'); ?>
            </a>
        </div>
        <?php
        return ob_get_clean();
    }

    /**
     * Track visit AJAX handler
     */
    public function track_visit() {
        check_ajax_referer('tpt_landing_nonce', 'nonce');

        $data = array(
            'ip_address' => $_SERVER['REMOTE_ADDR'],
            'user_agent' => $_SERVER['HTTP_USER_AGENT'],
            'country' => $this->get_country_from_ip($_SERVER['REMOTE_ADDR']),
            'device_type' => $this->get_device_type($_SERVER['HTTP_USER_AGENT']),
            'page_url' => sanitize_text_field($_POST['page_url']),
            'timestamp' => current_time('mysql')
        );

        $this->analytics->track_visit($data);

        wp_send_json_success();
    }

    /**
     * Track download AJAX handler
     */
    public function track_download() {
        check_ajax_referer('tpt_landing_nonce', 'nonce');

        $data = array(
            'ip_address' => $_SERVER['REMOTE_ADDR'],
            'user_agent' => $_SERVER['HTTP_USER_AGENT'],
            'country' => $this->get_country_from_ip($_SERVER['REMOTE_ADDR']),
            'device_type' => $this->get_device_type($_SERVER['HTTP_USER_AGENT']),
            'download_type' => sanitize_text_field($_POST['download_type']),
            'timestamp' => current_time('mysql')
        );

        $this->analytics->track_download($data);

        wp_send_json_success();
    }

    /**
     * Get country from IP address
     */
    private function get_country_from_ip($ip) {
        // Simple IP geolocation (in production, use a proper geolocation service)
        // For now, return 'Unknown'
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
     * Settings callbacks
     */
    public function general_settings_callback() {
        echo '<p>' . __('Configure general settings for the TPT Transport landing page.', 'tpt-transport-landing') . '</p>';
    }

    public function contact_email_callback() {
        $value = get_option('tpt_contact_email', 'admin@transport.tptsolutions.co.nz');
        echo '<input type="email" name="tpt_contact_email" value="' . esc_attr($value) . '" class="regular-text" />';
    }

    public function paypal_link_callback() {
        $value = get_option('tpt_paypal_link', 'https://www.paypal.com/ncp/payment/F8UD4U7R8LY9W');
        echo '<input type="url" name="tpt_paypal_link" value="' . esc_attr($value) . '" class="regular-text" />';
    }

    public function download_url_callback() {
        $value = get_option('tpt_download_url', '');
        echo '<input type="url" name="tpt_download_url" value="' . esc_attr($value) . '" class="regular-text" />';
        echo '<p class="description">' . __('URL to the software download ZIP file.', 'tpt-transport-landing') . '</p>';
    }

    public function analytics_enabled_callback() {
        $value = get_option('tpt_analytics_enabled', '1');
        echo '<input type="checkbox" name="tpt_analytics_enabled" value="1" ' . checked(1, $value, false) . ' />';
        echo '<label>' . __('Enable visitor analytics tracking', 'tpt-transport-landing') . '</label>';
    }

    public function ga_tracking_callback() {
        $value = get_option('tpt_ga_tracking_id', '');
        echo '<input type="text" name="tpt_ga_tracking_id" value="' . esc_attr($value) . '" class="regular-text" />';
        echo '<p class="description">' . __('Google Analytics Tracking ID (e.g., UA-XXXXXXXXX-X or G-XXXXXXXXXX)', 'tpt-transport-landing') . '</p>';
    }

    /**
     * Admin pages
     */
    public function admin_page() {
        include TPT_LANDING_PLUGIN_DIR . 'templates/admin/main.php';
    }

    public function analytics_page() {
        include TPT_LANDING_PLUGIN_DIR . 'templates/admin/analytics.php';
    }

    public function downloads_page() {
        include TPT_LANDING_PLUGIN_DIR . 'templates/admin/downloads.php';
    }

    /**
     * Activation hook
     */
    public static function activate() {
        // Create database tables
        self::create_tables();

        // Set default options
        add_option('tpt_contact_email', 'admin@transport.tptsolutions.co.nz');
        add_option('tpt_paypal_link', 'https://www.paypal.com/ncp/payment/F8UD4U7R8LY9W');
        add_option('tpt_analytics_enabled', '1');

        // Flush rewrite rules
        flush_rewrite_rules();
    }

    /**
     * Deactivation hook
     */
    public static function deactivate() {
        // Flush rewrite rules
        flush_rewrite_rules();
    }

    /**
     * Create database tables
     */
    private static function create_tables() {
        global $wpdb;

        $charset_collate = $wpdb->get_charset_collate();

        // Analytics table
        $analytics_table = $wpdb->prefix . 'tpt_analytics';
        $sql = "CREATE TABLE $analytics_table (
            id mediumint(9) NOT NULL AUTO_INCREMENT,
            visit_date datetime DEFAULT CURRENT_TIMESTAMP,
            ip_address varchar(45) NOT NULL,
            country varchar(100) DEFAULT '',
            device_type varchar(20) DEFAULT '',
            user_agent text,
            page_url varchar(500) DEFAULT '',
            download_type varchar(50) DEFAULT '',
            PRIMARY KEY (id),
            KEY visit_date (visit_date),
            KEY country (country),
            KEY device_type (device_type)
        ) $charset_collate;";

        require_once(ABSPATH . 'wp-admin/includes/upgrade.php');
        dbDelta($sql);
    }
}

// Initialize the plugin
function tpt_transport_landing() {
    return TPT_Transport_Landing::get_instance();
}

// Start the plugin
add_action('plugins_loaded', 'tpt_transport_landing');

// Activation/Deactivation hooks
register_activation_hook(__FILE__, array('TPT_Transport_Landing', 'activate'));
register_deactivation_hook(__FILE__, array('TPT_Transport_Landing', 'deactivate'));
