<?php
/**
 * Contact Form Class for TPT Transport Landing Page
 * Handles contact form submissions and email sending
 */

if (!defined('ABSPATH')) {
    exit;
}

class TPT_Contact_Form {

    private $email_to;
    private $form_errors = array();
    private $form_data = array();

    public function __construct() {
        $this->email_to = get_option('tpt_contact_email', 'admin@transport.tptsolutions.co.nz');
    }

    /**
     * Initialize contact form
     */
    public function init() {
        // Handle form submission
        add_action('wp_ajax_tpt_contact_form', array($this, 'handle_form_submission'));
        add_action('wp_ajax_nopriv_tpt_contact_form', array($this, 'handle_form_submission'));

        // Add reCAPTCHA if configured
        add_action('wp_enqueue_scripts', array($this, 'enqueue_recaptcha'));
    }

    /**
     * Render contact form
     */
    public function render_form($atts = array()) {
        // Default attributes
        $atts = shortcode_atts(array(
            'class' => 'tpt-contact-form',
            'show_subject' => 'true',
            'show_phone' => 'true',
            'recaptcha' => 'false'
        ), $atts);

        ob_start();

        if (isset($_GET['contact']) && $_GET['contact'] === 'success') {
            $this->show_success_message();
        } else {
            $this->show_contact_form($atts);
        }

        return ob_get_clean();
    }

    /**
     * Show contact form
     */
    private function show_contact_form($atts) {
        $recaptcha_site_key = get_option('tpt_recaptcha_site_key', '');
        $has_recaptcha = !empty($recaptcha_site_key) && $atts['recaptcha'] === 'true';
        ?>
        <div class="tpt-contact-form-container">
            <form id="tpt-contact-form" class="<?php echo esc_attr($atts['class']); ?>" method="post">
                <?php wp_nonce_field('tpt_contact_form_nonce', 'tpt_contact_nonce'); ?>

                <div class="form-row">
                    <div class="form-group">
                        <label for="tpt-name"><?php _e('Name *', 'tpt-transport-landing'); ?></label>
                        <input type="text"
                               id="tpt-name"
                               name="name"
                               value="<?php echo esc_attr($this->get_form_value('name')); ?>"
                               required>
                        <?php $this->show_field_error('name'); ?>
                    </div>

                    <div class="form-group">
                        <label for="tpt-email"><?php _e('Email *', 'tpt-transport-landing'); ?></label>
                        <input type="email"
                               id="tpt-email"
                               name="email"
                               value="<?php echo esc_attr($this->get_form_value('email')); ?>"
                               required>
                        <?php $this->show_field_error('email'); ?>
                    </div>
                </div>

                <?php if ($atts['show_phone'] === 'true'): ?>
                <div class="form-group">
                    <label for="tpt-phone"><?php _e('Phone', 'tpt-transport-landing'); ?></label>
                    <input type="tel"
                           id="tpt-phone"
                           name="phone"
                           value="<?php echo esc_attr($this->get_form_value('phone')); ?>">
                    <?php $this->show_field_error('phone'); ?>
                </div>
                <?php endif; ?>

                <?php if ($atts['show_subject'] === 'true'): ?>
                <div class="form-group">
                    <label for="tpt-subject"><?php _e('Subject *', 'tpt-transport-landing'); ?></label>
                    <input type="text"
                           id="tpt-subject"
                           name="subject"
                           value="<?php echo esc_attr($this->get_form_value('subject')); ?>"
                           required>
                    <?php $this->show_field_error('subject'); ?>
                </div>
                <?php endif; ?>

                <div class="form-group">
                    <label for="tpt-message"><?php _e('Message *', 'tpt-transport-landing'); ?></label>
                    <textarea id="tpt-message"
                              name="message"
                              rows="5"
                              required><?php echo esc_textarea($this->get_form_value('message')); ?></textarea>
                    <?php $this->show_field_error('message'); ?>
                </div>

                <?php if ($has_recaptcha): ?>
                <div class="form-group">
                    <div class="g-recaptcha" data-sitekey="<?php echo esc_attr($recaptcha_site_key); ?>"></div>
                    <?php $this->show_field_error('recaptcha'); ?>
                </div>
                <?php endif; ?>

                <div class="form-group">
                    <button type="submit" class="tpt-submit-btn">
                        <?php _e('Send Message', 'tpt-transport-landing'); ?>
                    </button>
                </div>

                <div class="form-status" style="display: none;"></div>
            </form>
        </div>

        <script>
        jQuery(document).ready(function($) {
            $('#tpt-contact-form').on('submit', function(e) {
                e.preventDefault();

                var $form = $(this);
                var $submitBtn = $form.find('.tpt-submit-btn');
                var $status = $form.find('.form-status');

                // Disable submit button
                $submitBtn.prop('disabled', true).text('<?php _e('Sending...', 'tpt-transport-landing'); ?>');

                // Clear previous messages
                $status.removeClass('success error').hide();

                // Collect form data
                var formData = new FormData(this);
                formData.append('action', 'tpt_contact_form');
                formData.append('nonce', tptAjax.nonce);

                // Send AJAX request
                $.ajax({
                    url: tptAjax.ajaxurl,
                    type: 'POST',
                    data: formData,
                    processData: false,
                    contentType: false,
                    success: function(response) {
                        if (response.success) {
                            $status.addClass('success').text(response.data.message).show();
                            $form[0].reset();

                            // Redirect to success page or show success message
                            setTimeout(function() {
                                window.location.href = window.location.href + '?contact=success';
                            }, 2000);
                        } else {
                            $status.addClass('error').text(response.data.message).show();
                        }
                    },
                    error: function() {
                        $status.addClass('error').text('<?php _e('An error occurred. Please try again.', 'tpt-transport-landing'); ?>').show();
                    },
                    complete: function() {
                        $submitBtn.prop('disabled', false).text('<?php _e('Send Message', 'tpt-transport-landing'); ?>');
                    }
                });
            });
        });
        </script>
        <?php
    }

    /**
     * Show success message
     */
    private function show_success_message() {
        ?>
        <div class="tpt-contact-success">
            <div class="success-icon">✓</div>
            <h3><?php _e('Thank You!', 'tpt-transport-landing'); ?></h3>
            <p><?php _e('Your message has been sent successfully. We will get back to you soon.', 'tpt-transport-landing'); ?></p>
            <a href="<?php echo esc_url(remove_query_arg('contact')); ?>" class="back-link">
                <?php _e('Send Another Message', 'tpt-transport-landing'); ?>
            </a>
        </div>
        <?php
    }

    /**
     * Handle form submission
     */
    public function handle_form_submission() {
        try {
            // Verify nonce
            if (!wp_verify_nonce($_POST['tpt_contact_nonce'], 'tpt_contact_form_nonce')) {
                throw new Exception(__('Security check failed.', 'tpt-transport-landing'));
            }

            // Validate and sanitize form data
            $this->validate_form_data();
            $this->sanitize_form_data();

            // Verify reCAPTCHA if enabled
            $this->verify_recaptcha();

            // Send email
            $this->send_contact_email();

            // Log successful submission
            $this->log_submission();

            wp_send_json_success(array(
                'message' => __('Your message has been sent successfully!', 'tpt-transport-landing')
            ));

        } catch (Exception $e) {
            wp_send_json_error(array(
                'message' => $e->getMessage()
            ));
        }
    }

    /**
     * Validate form data
     */
    private function validate_form_data() {
        $required_fields = array('name', 'email', 'message');

        foreach ($required_fields as $field) {
            if (empty($_POST[$field])) {
                $this->form_errors[$field] = sprintf(__('The %s field is required.', 'tpt-transport-landing'), $field);
            }
        }

        // Validate email
        if (!empty($_POST['email']) && !is_email($_POST['email'])) {
            $this->form_errors['email'] = __('Please enter a valid email address.', 'tpt-transport-landing');
        }

        // Validate subject if provided
        if (isset($_POST['subject']) && empty($_POST['subject'])) {
            $this->form_errors['subject'] = __('Please enter a subject.', 'tpt-transport-landing');
        }

        if (!empty($this->form_errors)) {
            $error_messages = implode(' ', $this->form_errors);
            throw new Exception($error_messages);
        }
    }

    /**
     * Sanitize form data
     */
    private function sanitize_form_data() {
        $this->form_data = array(
            'name' => sanitize_text_field($_POST['name']),
            'email' => sanitize_email($_POST['email']),
            'phone' => isset($_POST['phone']) ? sanitize_text_field($_POST['phone']) : '',
            'subject' => isset($_POST['subject']) ? sanitize_text_field($_POST['subject']) : __('Contact Form Submission', 'tpt-transport-landing'),
            'message' => sanitize_textarea_field($_POST['message'])
        );
    }

    /**
     * Verify reCAPTCHA
     */
    private function verify_recaptcha() {
        $recaptcha_secret = get_option('tpt_recaptcha_secret_key', '');
        $recaptcha_response = $_POST['g-recaptcha-response'] ?? '';

        if (!empty($recaptcha_secret) && !empty($recaptcha_response)) {
            $response = wp_remote_post('https://www.google.com/recaptcha/api/siteverify', array(
                'body' => array(
                    'secret' => $recaptcha_secret,
                    'response' => $recaptcha_response,
                    'remoteip' => $_SERVER['REMOTE_ADDR']
                )
            ));

            if (is_wp_error($response)) {
                throw new Exception(__('reCAPTCHA verification failed.', 'tpt-transport-landing'));
            }

            $body = json_decode(wp_remote_retrieve_body($response), true);

            if (!$body['success']) {
                throw new Exception(__('Please complete the reCAPTCHA verification.', 'tpt-transport-landing'));
            }
        }
    }

    /**
     * Send contact email
     */
    private function send_contact_email() {
        $subject = sprintf('[%s] %s', get_bloginfo('name'), $this->form_data['subject']);
        $message = $this->build_email_message();
        $headers = $this->build_email_headers();

        $sent = wp_mail($this->email_to, $subject, $message, $headers);

        if (!$sent) {
            throw new Exception(__('Failed to send email. Please try again later.', 'tpt-transport-landing'));
        }
    }

    /**
     * Build email message
     */
    private function build_email_message() {
        $message = sprintf("New contact form submission from %s\n\n", get_bloginfo('name'));
        $message .= "Contact Details:\n";
        $message .= "Name: " . $this->form_data['name'] . "\n";
        $message .= "Email: " . $this->form_data['email'] . "\n";

        if (!empty($this->form_data['phone'])) {
            $message .= "Phone: " . $this->form_data['phone'] . "\n";
        }

        $message .= "\nSubject: " . $this->form_data['subject'] . "\n\n";
        $message .= "Message:\n" . $this->form_data['message'] . "\n\n";

        // Add additional information
        $message .= "---\n";
        $message .= "Submitted from: " . $_SERVER['HTTP_REFERER'] . "\n";
        $message .= "IP Address: " . $_SERVER['REMOTE_ADDR'] . "\n";
        $message .= "User Agent: " . $_SERVER['HTTP_USER_AGENT'] . "\n";
        $message .= "Date/Time: " . current_time('mysql') . "\n";

        return $message;
    }

    /**
     * Build email headers
     */
    private function build_email_headers() {
        $headers = array(
            'Content-Type: text/plain; charset=UTF-8',
            'From: ' . get_bloginfo('name') . ' <' . get_option('admin_email') . '>',
            'Reply-To: ' . $this->form_data['name'] . ' <' . $this->form_data['email'] . '>'
        );

        return $headers;
    }

    /**
     * Log successful submission
     */
    private function log_submission() {
        $log_data = array(
            'timestamp' => current_time('mysql'),
            'name' => $this->form_data['name'],
            'email' => $this->form_data['email'],
            'subject' => $this->form_data['subject'],
            'ip_address' => $_SERVER['REMOTE_ADDR'],
            'user_agent' => $_SERVER['HTTP_USER_AGENT']
        );

        // Store in database for analytics
        global $wpdb;
        $wpdb->insert(
            $wpdb->prefix . 'tpt_contact_submissions',
            $log_data,
            array('%s', '%s', '%s', '%s', '%s', '%s')
        );
    }

    /**
     * Get form value
     */
    private function get_form_value($field) {
        return isset($_POST[$field]) ? sanitize_text_field($_POST[$field]) : '';
    }

    /**
     * Show field error
     */
    private function show_field_error($field) {
        if (isset($this->form_errors[$field])) {
            echo '<span class="field-error">' . esc_html($this->form_errors[$field]) . '</span>';
        }
    }

    /**
     * Enqueue reCAPTCHA script
     */
    public function enqueue_recaptcha() {
        $recaptcha_site_key = get_option('tpt_recaptcha_site_key', '');
        if (!empty($recaptcha_site_key)) {
            wp_enqueue_script(
                'recaptcha',
                'https://www.google.com/recaptcha/api.js',
                array(),
                null,
                true
            );
        }
    }

    /**
     * Get contact form statistics
     */
    public function get_statistics($period = '30 days') {
        global $wpdb;

        $table_name = $wpdb->prefix . 'tpt_contact_submissions';

        // Check if table exists
        if ($wpdb->get_var("SHOW TABLES LIKE '$table_name'") != $table_name) {
            return array(
                'total_submissions' => 0,
                'submissions_today' => 0,
                'submissions_this_week' => 0,
                'submissions_this_month' => 0
            );
        }

        $date_condition = $this->get_date_condition($period);

        return array(
            'total_submissions' => $wpdb->get_var("SELECT COUNT(*) FROM {$table_name} {$date_condition}"),
            'submissions_today' => $wpdb->get_var("SELECT COUNT(*) FROM {$table_name} WHERE DATE(timestamp) = CURDATE()"),
            'submissions_this_week' => $wpdb->get_var("SELECT COUNT(*) FROM {$table_name} WHERE YEARWEEK(timestamp) = YEARWEEK(CURDATE())"),
            'submissions_this_month' => $wpdb->get_var("SELECT COUNT(*) FROM {$table_name} WHERE MONTH(timestamp) = MONTH(CURDATE()) AND YEAR(timestamp) = YEAR(CURDATE())")
        );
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
        return $wpdb->prepare("WHERE timestamp >= %s", $start_date);
    }
}
