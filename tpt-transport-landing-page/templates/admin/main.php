<?php
/**
 * Main Admin Page Template
 */

if (!defined('ABSPATH')) {
    exit;
}
?>

<div class="wrap tpt-admin-wrap">
    <div class="tpt-admin-header">
        <h1><?php _e('TPT Transport Landing Page', 'tpt-transport-landing'); ?></h1>
        <p><?php _e('Manage your transportation platform landing page settings', 'tpt-transport-landing'); ?></p>
    </div>

    <div class="tpt-admin-content">
        <!-- Quick Stats -->
        <div class="tpt-stats-grid">
            <div class="tpt-stat-card">
                <div class="stat-icon">👥</div>
                <div class="stat-content">
                    <h3><?php echo number_format($this->analytics->get_analytics_data('30 days')['total_visits'] ?? 0); ?></h3>
                    <p><?php _e('Total Visits (30 days)', 'tpt-transport-landing'); ?></p>
                </div>
            </div>

            <div class="tpt-stat-card">
                <div class="stat-icon">📧</div>
                <div class="stat-content">
                    <h3><?php echo number_format($this->contact_form->get_statistics('30 days')['total_submissions'] ?? 0); ?></h3>
                    <p><?php _e('Contact Forms (30 days)', 'tpt-transport-landing'); ?></p>
                </div>
            </div>

            <div class="tpt-stat-card">
                <div class="stat-icon">⬇️</div>
                <div class="stat-content">
                    <h3><?php echo number_format($this->download_manager->get_download_stats('30 days')['total_downloads'] ?? 0); ?></h3>
                    <p><?php _e('Downloads (30 days)', 'tpt-transport-landing'); ?></p>
                </div>
            </div>

            <div class="tpt-stat-card">
                <div class="stat-icon">📱</div>
                <div class="stat-content">
                    <h3><?php
                        $device_data = $this->analytics->get_analytics_data('30 days')['device_breakdown'] ?? array();
                        $mobile_count = 0;
                        foreach ($device_data as $device) {
                            if ($device['device_type'] === 'mobile') {
                                $mobile_count = $device['count'];
                                break;
                            }
                        }
                        echo number_format($mobile_count);
                    ?></h3>
                    <p><?php _e('Mobile Visitors (30 days)', 'tpt-transport-landing'); ?></p>
                </div>
            </div>
        </div>

        <!-- Settings Form -->
        <div class="tpt-admin-section">
            <h2><?php _e('Settings', 'tpt-transport-landing'); ?></h2>

            <form method="post" action="options.php">
                <?php
                settings_fields('tpt_landing_settings');
                do_settings_sections('tpt_landing_settings');
                ?>

                <div class="tpt-settings-section">
                    <h3><?php _e('General Settings', 'tpt-transport-landing'); ?></h3>
                    <table class="form-table">
                        <tr>
                            <th scope="row"><?php _e('Contact Email', 'tpt-transport-landing'); ?></th>
                            <td>
                                <input type="email"
                                       name="tpt_contact_email"
                                       value="<?php echo esc_attr(get_option('tpt_contact_email', 'admin@transport.tptsolutions.co.nz')); ?>"
                                       class="regular-text" />
                                <p class="description"><?php _e('Email address where contact form submissions will be sent.', 'tpt-transport-landing'); ?></p>
                            </td>
                        </tr>

                        <tr>
                            <th scope="row"><?php _e('PayPal Donation Link', 'tpt-transport-landing'); ?></th>
                            <td>
                                <input type="url"
                                       name="tpt_paypal_link"
                                       value="<?php echo esc_attr(get_option('tpt_paypal_link', 'https://www.paypal.com/ncp/payment/F8UD4U7R8LY9W')); ?>"
                                       class="regular-text" />
                                <p class="description"><?php _e('PayPal donation link for the donation section.', 'tpt-transport-landing'); ?></p>
                            </td>
                        </tr>

                        <tr>
                            <th scope="row"><?php _e('Download URL', 'tpt-transport-landing'); ?></th>
                            <td>
                                <input type="url"
                                       name="tpt_download_url"
                                       value="<?php echo esc_attr(get_option('tpt_download_url', '')); ?>"
                                       class="regular-text" />
                                <p class="description"><?php _e('URL to the software download ZIP file.', 'tpt-transport-landing'); ?></p>
                            </td>
                        </tr>
                    </table>
                </div>

                <div class="tpt-settings-section">
                    <h3><?php _e('Analytics Settings', 'tpt-transport-landing'); ?></h3>
                    <table class="form-table">
                        <tr>
                            <th scope="row"><?php _e('Enable Analytics', 'tpt-transport-landing'); ?></th>
                            <td>
                                <label>
                                    <input type="checkbox"
                                           name="tpt_analytics_enabled"
                                           value="1"
                                           <?php checked(1, get_option('tpt_analytics_enabled', '1')); ?> />
                                    <?php _e('Enable visitor analytics tracking', 'tpt-transport-landing'); ?>
                                </label>
                                <p class="description"><?php _e('Track visitor behavior, downloads, and contact form submissions.', 'tpt-transport-landing'); ?></p>
                            </td>
                        </tr>

                        <tr>
                            <th scope="row"><?php _e('Google Analytics ID', 'tpt-transport-landing'); ?></th>
                            <td>
                                <input type="text"
                                       name="tpt_ga_tracking_id"
                                       value="<?php echo esc_attr(get_option('tpt_ga_tracking_id', '')); ?>"
                                       class="regular-text"
                                       placeholder="G-XXXXXXXXXX or UA-XXXXXXXXX-X" />
                                <p class="description"><?php _e('Google Analytics Tracking ID for additional tracking.', 'tpt-transport-landing'); ?></p>
                            </td>
                        </tr>
                    </table>
                </div>

                <div class="tpt-settings-section">
                    <h3><?php _e('Security Settings', 'tpt-transport-landing'); ?></h3>
                    <table class="form-table">
                        <tr>
                            <th scope="row"><?php _e('reCAPTCHA Site Key', 'tpt-transport-landing'); ?></th>
                            <td>
                                <input type="text"
                                       name="tpt_recaptcha_site_key"
                                       value="<?php echo esc_attr(get_option('tpt_recaptcha_site_key', '')); ?>"
                                       class="regular-text" />
                                <p class="description"><?php _e('Google reCAPTCHA site key for spam protection.', 'tpt-transport-landing'); ?></p>
                            </td>
                        </tr>

                        <tr>
                            <th scope="row"><?php _e('reCAPTCHA Secret Key', 'tpt-transport-landing'); ?></th>
                            <td>
                                <input type="password"
                                       name="tpt_recaptcha_secret_key"
                                       value="<?php echo esc_attr(get_option('tpt_recaptcha_secret_key', '')); ?>"
                                       class="regular-text" />
                                <p class="description"><?php _e('Google reCAPTCHA secret key (keep this secure).', 'tpt-transport-landing'); ?></p>
                            </td>
                        </tr>
                    </table>
                </div>

                <?php submit_button(); ?>
            </form>
        </div>

        <!-- Shortcodes Info -->
        <div class="tpt-admin-section">
            <h2><?php _e('Shortcodes', 'tpt-transport-landing'); ?></h2>
            <p><?php _e('Use these shortcodes to display different sections of the landing page:', 'tpt-transport-landing'); ?></p>

            <div class="tpt-shortcodes-grid">
                <div class="shortcode-card">
                    <h4><?php _e('Full Landing Page', 'tpt-transport-landing'); ?></h4>
                    <code>[tpt_landing_page]</code>
                    <p><?php _e('Displays the complete landing page with all sections.', 'tpt-transport-landing'); ?></p>
                </div>

                <div class="shortcode-card">
                    <h4><?php _e('Contact Form', 'tpt-transport-landing'); ?></h4>
                    <code>[tpt_contact_form]</code>
                    <p><?php _e('Displays the contact form for user inquiries.', 'tpt-transport-landing'); ?></p>
                </div>

                <div class="shortcode-card">
                    <h4><?php _e('Download Section', 'tpt-transport-landing'); ?></h4>
                    <code>[tpt_download_section]</code>
                    <p><?php _e('Displays the software download section.', 'tpt-transport-landing'); ?></p>
                </div>

                <div class="shortcode-card">
                    <h4><?php _e('Donation Section', 'tpt-transport-landing'); ?></h4>
                    <code>[tpt_donation_section]</code>
                    <p><?php _e('Displays the PayPal donation section.', 'tpt-transport-landing'); ?></p>
                </div>
            </div>
        </div>

        <!-- System Info -->
        <div class="tpt-admin-section">
            <h2><?php _e('System Information', 'tpt-transport-landing'); ?></h2>
            <div class="tpt-system-info">
                <div class="info-item">
                    <span class="label"><?php _e('Plugin Version:', 'tpt-transport-landing'); ?></span>
                    <span class="value"><?php echo TPT_LANDING_VERSION; ?></span>
                </div>
                <div class="info-item">
                    <span class="label"><?php _e('PHP Version:', 'tpt-transport-landing'); ?></span>
                    <span class="value"><?php echo PHP_VERSION; ?></span>
                </div>
                <div class="info-item">
                    <span class="label"><?php _e('WordPress Version:', 'tpt-transport-landing'); ?></span>
                    <span class="value"><?php echo get_bloginfo('version'); ?></span>
                </div>
                <div class="info-item">
                    <span class="label"><?php _e('Database Tables:', 'tpt-transport-landing'); ?></span>
                    <span class="value">
                        <?php
                        global $wpdb;
                        $tables_exist = $wpdb->get_var("SHOW TABLES LIKE '{$wpdb->prefix}tpt_analytics'") ? 'Yes' : 'No';
                        echo $tables_exist;
                        ?>
                    </span>
                </div>
            </div>
        </div>
    </div>
</div>

<style>
.tpt-admin-wrap {
    margin: 20px 0 0 0;
}

.tpt-admin-header {
    background: #fff;
    padding: 30px;
    border-radius: 8px;
    box-shadow: 0 2px 4px rgba(0,0,0,0.1);
    margin-bottom: 30px;
}

.tpt-admin-header h1 {
    margin: 0 0 10px 0;
    color: #2c3e50;
    font-size: 2em;
}

.tpt-admin-header p {
    margin: 0;
    color: #7f8c8d;
    font-size: 1.1em;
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

.tpt-settings-section {
    margin-bottom: 30px;
}

.tpt-settings-section h3 {
    margin: 0 0 15px 0;
    color: #34495e;
    font-size: 1.2em;
}

.tpt-shortcodes-grid {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(250px, 1fr));
    gap: 20px;
}

.shortcode-card {
    background: #f8f9fa;
    padding: 20px;
    border-radius: 6px;
    border-left: 4px solid #3498db;
}

.shortcode-card h4 {
    margin: 0 0 10px 0;
    color: #2c3e50;
}

.shortcode-card code {
    background: #e9ecef;
    padding: 5px 8px;
    border-radius: 3px;
    font-family: monospace;
    display: block;
    margin-bottom: 10px;
}

.shortcode-card p {
    margin: 0;
    color: #6c757d;
    font-size: 0.9em;
}

.tpt-system-info {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(200px, 1fr));
    gap: 15px;
}

.info-item {
    display: flex;
    justify-content: space-between;
    padding: 10px 0;
    border-bottom: 1px solid #eee;
}

.info-item:last-child {
    border-bottom: none;
}

.label {
    font-weight: 600;
    color: #2c3e50;
}

.value {
    color: #3498db;
}

@media (max-width: 768px) {
    .tpt-stats-grid,
    .tpt-shortcodes-grid,
    .tpt-system-info {
        grid-template-columns: 1fr;
    }

    .tpt-stat-card {
        flex-direction: column;
        text-align: center;
        gap: 15px;
    }

    .tpt-admin-header {
        padding: 20px;
    }

    .tpt-admin-section {
        padding: 20px;
    }
}
</style>
