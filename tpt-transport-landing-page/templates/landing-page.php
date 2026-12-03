<?php
/**
 * TPT Transport Landing Page Template
 * Main landing page template with all sections
 */

if (!defined('ABSPATH')) {
    exit;
}
?>

<div class="tpt-landing-page">
    <!-- Hero Section -->
    <section class="hero-section">
        <div class="hero-container">
            <div class="hero-content">
                <h1><?php _e('Revolutionizing Urban Transportation', 'tpt-transport-landing'); ?></h1>
                <p><?php _e('TPT Transport is a comprehensive, open-source transportation platform that connects passengers with drivers through an intuitive, secure, and efficient system.', 'tpt-transport-landing'); ?></p>
                <div class="hero-actions">
                    <a href="#download" class="btn btn-primary btn-large">
                        <?php _e('Download Now', 'tpt-transport-landing'); ?>
                    </a>
                    <a href="#features" class="btn btn-secondary btn-large">
                        <?php _e('Learn More', 'tpt-transport-landing'); ?>
                    </a>
                </div>
            </div>
            <div class="hero-image">
                <div class="phone-mockup">
                    <img src="<?php echo TPT_LANDING_PLUGIN_URL; ?>assets/images/app-screenshot.png" alt="TPT Transport App" />
                </div>
            </div>
        </div>
    </section>

    <!-- Features Section -->
    <section id="features" class="features-section">
        <div class="container">
            <div class="section-header">
                <h2><?php _e('Why Choose TPT Transport?', 'tpt-transport-landing'); ?></h2>
                <p><?php _e('Built with modern technology and security best practices', 'tpt-transport-landing'); ?></p>
            </div>

            <div class="features-grid">
                <div class="feature-card">
                    <div class="feature-icon">🚀</div>
                    <h3><?php _e('High Performance', 'tpt-transport-landing'); ?></h3>
                    <p><?php _e('Optimized database queries, Redis caching, and efficient code splitting for lightning-fast performance.', 'tpt-transport-landing'); ?></p>
                </div>

                <div class="feature-card">
                    <div class="feature-icon">🔒</div>
                    <h3><?php _e('Enterprise Security', 'tpt-transport-landing'); ?></h3>
                    <p><?php _e('Advanced encryption, secure authentication, and comprehensive security headers protect your data.', 'tpt-transport-landing'); ?></p>
                </div>

                <div class="feature-card">
                    <div class="feature-icon">📱</div>
                    <h3><?php _e('Mobile First', 'tpt-transport-landing'); ?></h3>
                    <p><?php _e('Responsive design with PWA capabilities, GPS tracking, and offline functionality.', 'tpt-transport-landing'); ?></p>
                </div>

                <div class="feature-card">
                    <div class="feature-icon">🛠️</div>
                    <h3><?php _e('Developer Friendly', 'tpt-transport-landing'); ?></h3>
                    <p><?php _e('Well-documented APIs, comprehensive testing suite, and modular architecture.', 'tpt-transport-landing'); ?></p>
                </div>

                <div class="feature-card">
                    <div class="feature-icon">🌐</div>
                    <h3><?php _e('Global Ready', 'tpt-transport-landing'); ?></h3>
                    <p><?php _e('Multi-language support, timezone handling, and scalable infrastructure.', 'tpt-transport-landing'); ?></p>
                </div>

                <div class="feature-card">
                    <div class="feature-icon">📊</div>
                    <h3><?php _e('Analytics & Insights', 'tpt-transport-landing'); ?></h3>
                    <p><?php _e('Built-in analytics dashboard with visitor tracking and performance metrics.', 'tpt-transport-landing'); ?></p>
                </div>
            </div>
        </div>
    </section>

    <!-- Screenshots Section -->
    <section class="screenshots-section">
        <div class="container">
            <div class="section-header">
                <h2><?php _e('See It In Action', 'tpt-transport-landing'); ?></h2>
                <p><?php _e('Beautiful, intuitive interface designed for both passengers and drivers', 'tpt-transport-landing'); ?></p>
            </div>

            <div class="screenshots-grid">
                <div class="screenshot-item">
                    <img src="<?php echo TPT_LANDING_PLUGIN_URL; ?>assets/images/passenger-app.png" alt="Passenger App" />
                    <h4><?php _e('Passenger Experience', 'tpt-transport-landing'); ?></h4>
                    <p><?php _e('Easy booking, real-time tracking, and secure payments', 'tpt-transport-landing'); ?></p>
                </div>

                <div class="screenshot-item">
                    <img src="<?php echo TPT_LANDING_PLUGIN_URL; ?>assets/images/driver-app.png" alt="Driver App" />
                    <h4><?php _e('Driver Dashboard', 'tpt-transport-landing'); ?></h4>
                    <p><?php _e('Manage rides, track earnings, and optimize routes', 'tpt-transport-landing'); ?></p>
                </div>

                <div class="screenshot-item">
                    <img src="<?php echo TPT_LANDING_PLUGIN_URL; ?>assets/images/admin-panel.png" alt="Admin Panel" />
                    <h4><?php _e('Admin Control', 'tpt-transport-landing'); ?></h4>
                    <p><?php _e('Comprehensive management tools and analytics', 'tpt-transport-landing'); ?></p>
                </div>
            </div>
        </div>
    </section>

    <!-- Use Cases Section -->
    <section id="use-cases" class="screenshots-section">
        <div class="container">
            <div class="section-header">
                <h2><?php _e('Build on the Platform', 'tpt-transport-landing'); ?></h2>
                <p><?php _e('Runnable starting points for the most common integrations', 'tpt-transport-landing'); ?></p>
            </div>

            <div class="screenshots-grid">
                <div class="screenshot-item">
                    <h4><?php _e('Driver check-in', 'tpt-transport-landing'); ?></h4>
                    <p><?php _e('Sign in, register a vehicle, post GPS pings, and read the location history.', 'tpt-transport-landing'); ?></p>
                    <p><a href="https://github.com/tpt-solutions/tpt-transport/tree/master/examples/driver-check-in"><?php _e('Open the recipe', 'tpt-transport-landing'); ?></a></p>
                </div>

                <div class="screenshot-item">
                    <h4><?php _e('Passenger ETA widget', 'tpt-transport-landing'); ?></h4>
                    <p><?php _e('Get a trip time between two points. The figure is a distance-based estimate, not live traffic.', 'tpt-transport-landing'); ?></p>
                    <p><a href="https://github.com/tpt-solutions/tpt-transport/tree/master/examples/passenger-eta-widget"><?php _e('Open the recipe', 'tpt-transport-landing'); ?></a></p>
                </div>

                <div class="screenshot-item">
                    <h4><?php _e('Operator webhook consumer', 'tpt-transport-landing'); ?></h4>
                    <p><?php _e('Receive platform events in your own system. Coming soon: the platform does not send outbound webhooks yet.', 'tpt-transport-landing'); ?></p>
                </div>
            </div>
        </div>
    </section>

    <!-- Download Section -->
    <section id="download" class="download-section">
        <div class="container">
            <?php echo do_shortcode('[tpt_download_section]'); ?>
        </div>
    </section>

    <!-- Testimonials Section -->
    <section class="testimonials-section">
        <div class="container">
            <div class="section-header">
                <h2><?php _e('What People Are Saying', 'tpt-transport-landing'); ?></h2>
                <p><?php _e('Trusted by transportation companies worldwide', 'tpt-transport-landing'); ?></p>
            </div>

            <div class="testimonials-grid">
                <div class="testimonial-card">
                    <div class="testimonial-content">
                        <p>"<?php _e('TPT Transport has transformed our operations. The performance improvements and security features are outstanding.', 'tpt-transport-landing'); ?>"</p>
                    </div>
                    <div class="testimonial-author">
                        <div class="author-avatar">JD</div>
                        <div class="author-info">
                            <h5><?php _e('John Doe', 'tpt-transport-landing'); ?></h5>
                            <span><?php _e('CEO, Transport Solutions Inc.', 'tpt-transport-landing'); ?></span>
                        </div>
                    </div>
                </div>

                <div class="testimonial-card">
                    <div class="testimonial-content">
                        <p>"<?php _e('The analytics and tracking features give us valuable insights into our operations. Highly recommended!', 'tpt-transport-landing'); ?>"</p>
                    </div>
                    <div class="testimonial-author">
                        <div class="author-avatar">JS</div>
                        <div class="author-info">
                            <h5><?php _e('Jane Smith', 'tpt-transport-landing'); ?></h5>
                            <span><?php _e('CTO, RideShare Pro', 'tpt-transport-landing'); ?></span>
                        </div>
                    </div>
                </div>

                <div class="testimonial-card">
                    <div class="testimonial-content">
                        <p>"<?php _e('Easy to deploy and maintain. The documentation is excellent and the community support is fantastic.', 'tpt-transport-landing'); ?>"</p>
                    </div>
                    <div class="testimonial-author">
                        <div class="author-avatar">MB</div>
                        <div class="author-info">
                            <h5><?php _e('Mike Brown', 'tpt-transport-landing'); ?></h5>
                            <span><?php _e('Lead Developer, City Transport', 'tpt-transport-landing'); ?></span>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </section>

    <!-- Contact Section -->
    <section id="contact" class="contact-section">
        <div class="container">
            <div class="contact-content">
                <div class="contact-info">
                    <h2><?php _e('Get In Touch', 'tpt-transport-landing'); ?></h2>
                    <p><?php _e('Have questions about TPT Transport? We\'d love to hear from you.', 'tpt-transport-landing'); ?></p>

                    <div class="contact-details">
                        <div class="contact-item">
                            <div class="contact-icon">📧</div>
                            <div class="contact-text">
                                <h4><?php _e('Email', 'tpt-transport-landing'); ?></h4>
                                <p>admin@transport.tptsolutions.co.nz</p>
                            </div>
                        </div>

                        <div class="contact-item">
                            <div class="contact-icon">🌐</div>
                            <div class="contact-text">
                                <h4><?php _e('Website', 'tpt-transport-landing'); ?></h4>
                                <p>https://tpt-transport.com</p>
                            </div>
                        </div>

                        <div class="contact-item">
                            <div class="contact-icon">🐙</div>
                            <div class="contact-text">
                                <h4><?php _e('GitHub', 'tpt-transport-landing'); ?></h4>
                                <p>github.com/PhillipC05/tpt-transport</p>
                            </div>
                        </div>
                    </div>
                </div>

                <div class="contact-form-container">
                    <?php echo do_shortcode('[tpt_contact_form]'); ?>
                </div>
            </div>
        </div>
    </section>

    <!-- Donation Section -->
    <section class="donation-section">
        <div class="container">
            <?php echo do_shortcode('[tpt_donation_section]'); ?>
        </div>
    </section>

    <!-- Footer -->
    <footer class="footer">
        <div class="container">
            <div class="footer-content">
                <div class="footer-brand">
                    <h3><?php _e('TPT Transport', 'tpt-transport-landing'); ?></h3>
                    <p><?php _e('Open-source transportation platform for the modern world.', 'tpt-transport-landing'); ?></p>
                </div>

                <div class="footer-links">
                    <div class="footer-column">
                        <h4><?php _e('Product', 'tpt-transport-landing'); ?></h4>
                        <ul>
                            <li><a href="#features"><?php _e('Features', 'tpt-transport-landing'); ?></a></li>
                            <li><a href="#download"><?php _e('Download', 'tpt-transport-landing'); ?></a></li>
                            <li><a href="https://github.com/PhillipC05/tpt-transport"><?php _e('GitHub', 'tpt-transport-landing'); ?></a></li>
                            <li><a href="/docs"><?php _e('Documentation', 'tpt-transport-landing'); ?></a></li>
                        </ul>
                    </div>

                    <div class="footer-column">
                        <h4><?php _e('Support', 'tpt-transport-landing'); ?></h4>
                        <ul>
                            <li><a href="#contact"><?php _e('Contact', 'tpt-transport-landing'); ?></a></li>
                            <li><a href="/docs/troubleshooting"><?php _e('Help Center', 'tpt-transport-landing'); ?></a></li>
                            <li><a href="/docs/api"><?php _e('API Docs', 'tpt-transport-landing'); ?></a></li>
                            <li><a href="/privacy"><?php _e('Privacy Policy', 'tpt-transport-landing'); ?></a></li>
                        </ul>
                    </div>

                    <div class="footer-column">
                        <h4><?php _e('Community', 'tpt-transport-landing'); ?></h4>
                        <ul>
                            <li><a href="https://github.com/PhillipC05/tpt-transport/issues"><?php _e('Report Issues', 'tpt-transport-landing'); ?></a></li>
                            <li><a href="https://github.com/PhillipC05/tpt-transport/discussions"><?php _e('Discussions', 'tpt-transport-landing'); ?></a></li>
                            <li><a href="https://github.com/PhillipC05/tpt-transport/blob/main/CONTRIBUTING.md"><?php _e('Contribute', 'tpt-transport-landing'); ?></a></li>
                            <li><a href="/donate"><?php _e('Donate', 'tpt-transport-landing'); ?></a></li>
                        </ul>
                    </div>
                </div>
            </div>

            <div class="footer-bottom">
                <div class="copyright">
                    <p>&copy; <?php echo date('Y'); ?> <?php _e('TPT Transport. Licensed under GPL v2.', 'tpt-transport-landing'); ?></p>
                </div>
                <div class="social-links">
                    <a href="https://github.com/PhillipC05/tpt-transport" target="_blank" rel="noopener">🐙 GitHub</a>
                    <a href="https://paypal.com" target="_blank" rel="noopener">💰 Donate</a>
                </div>
            </div>
        </div>
    </footer>
</div>

<style>
/* Hero Section */
.hero-section {
    background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
    color: white;
    padding: 80px 0;
    position: relative;
    overflow: hidden;
}

.hero-section::before {
    content: '';
    position: absolute;
    top: 0;
    left: 0;
    right: 0;
    bottom: 0;
    background: url('data:image/svg+xml,<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 1000 100" fill="rgba(255,255,255,0.1)"><polygon points="0,0 1000,0 1000,60 0,100"/></svg>') no-repeat center bottom;
    background-size: cover;
}

.hero-container {
    max-width: 1200px;
    margin: 0 auto;
    padding: 0 20px;
    display: grid;
    grid-template-columns: 1fr 1fr;
    gap: 60px;
    align-items: center;
    position: relative;
    z-index: 2;
}

.hero-content h1 {
    font-size: 3.5rem;
    font-weight: 700;
    margin-bottom: 1.5rem;
    line-height: 1.2;
}

.hero-content p {
    font-size: 1.25rem;
    margin-bottom: 2rem;
    opacity: 0.9;
    line-height: 1.6;
}

.hero-actions {
    display: flex;
    gap: 1rem;
    flex-wrap: wrap;
}

.btn {
    display: inline-flex;
    align-items: center;
    padding: 1rem 2rem;
    border-radius: 8px;
    text-decoration: none;
    font-weight: 600;
    transition: all 0.3s ease;
    cursor: pointer;
    border: none;
    font-size: 1rem;
}

.btn-primary {
    background: #ff6b6b;
    color: white;
}

.btn-primary:hover {
    background: #ff5252;
    transform: translateY(-2px);
    box-shadow: 0 10px 25px rgba(255, 107, 107, 0.3);
}

.btn-secondary {
    background: rgba(255, 255, 255, 0.1);
    color: white;
    border: 2px solid rgba(255, 255, 255, 0.3);
}

.btn-secondary:hover {
    background: rgba(255, 255, 255, 0.2);
    border-color: rgba(255, 255, 255, 0.5);
}

.btn-large {
    padding: 1.25rem 3rem;
    font-size: 1.1rem;
}

.phone-mockup {
    text-align: center;
}

.phone-mockup img {
    max-width: 300px;
    height: auto;
    border-radius: 20px;
    box-shadow: 0 20px 60px rgba(0, 0, 0, 0.3);
}

/* Features Section */
.features-section {
    padding: 80px 0;
    background: #f8f9fa;
}

.container {
    max-width: 1200px;
    margin: 0 auto;
    padding: 0 20px;
}

.section-header {
    text-align: center;
    margin-bottom: 4rem;
}

.section-header h2 {
    font-size: 2.5rem;
    font-weight: 700;
    margin-bottom: 1rem;
    color: #2d3748;
}

.section-header p {
    font-size: 1.25rem;
    color: #718096;
    max-width: 600px;
    margin: 0 auto;
}

.features-grid {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(350px, 1fr));
    gap: 2rem;
}

.feature-card {
    background: white;
    padding: 2rem;
    border-radius: 12px;
    box-shadow: 0 4px 6px rgba(0, 0, 0, 0.07);
    transition: transform 0.3s ease, box-shadow 0.3s ease;
    text-align: center;
}

.feature-card:hover {
    transform: translateY(-5px);
    box-shadow: 0 10px 25px rgba(0, 0, 0, 0.15);
}

.feature-icon {
    font-size: 3rem;
    margin-bottom: 1rem;
}

.feature-card h3 {
    font-size: 1.5rem;
    font-weight: 600;
    margin-bottom: 1rem;
    color: #2d3748;
}

.feature-card p {
    color: #718096;
    line-height: 1.6;
}

/* Screenshots Section */
.screenshots-section {
    padding: 80px 0;
    background: white;
}

.screenshots-grid {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(300px, 1fr));
    gap: 2rem;
}

.screenshot-item {
    text-align: center;
}

.screenshot-item img {
    width: 100%;
    max-width: 280px;
    height: auto;
    border-radius: 12px;
    box-shadow: 0 10px 30px rgba(0, 0, 0, 0.1);
    margin-bottom: 1.5rem;
}

.screenshot-item h4 {
    font-size: 1.25rem;
    font-weight: 600;
    margin-bottom: 0.5rem;
    color: #2d3748;
}

.screenshot-item p {
    color: #718096;
    line-height: 1.6;
}

/* Download Section */
.download-section {
    padding: 80px 0;
    background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
    color: white;
}

/* Contact Section */
.contact-section {
    padding: 80px 0;
    background: #f8f9fa;
}

.contact-content {
    display: grid;
    grid-template-columns: 1fr 1fr;
    gap: 4rem;
    align-items: start;
}

.contact-info h2 {
    font-size: 2.5rem;
    font-weight: 700;
    margin-bottom: 1rem;
    color: #2d3748;
}

.contact-info p {
    font-size: 1.25rem;
    color: #718096;
    margin-bottom: 2rem;
}

.contact-details {
    display: flex;
    flex-direction: column;
    gap: 1.5rem;
}

.contact-item {
    display: flex;
    align-items: center;
    gap: 1rem;
}

.contact-icon {
    font-size: 2rem;
    width: 50px;
    text-align: center;
}

.contact-text h4 {
    font-weight: 600;
    margin-bottom: 0.25rem;
    color: #2d3748;
}

.contact-text p {
    color: #718096;
    margin: 0;
}

/* Footer */
.footer {
    background: #2d3748;
    color: white;
    padding: 60px 0 30px;
}

.footer-content {
    display: grid;
    grid-template-columns: 2fr 3fr;
    gap: 4rem;
    margin-bottom: 2rem;
}

.footer-brand h3 {
    font-size: 1.5rem;
    font-weight: 700;
    margin-bottom: 1rem;
}

.footer-brand p {
    color: #a0aec0;
    line-height: 1.6;
}

.footer-links {
    display: grid;
    grid-template-columns: repeat(3, 1fr);
    gap: 2rem;
}

.footer-column h4 {
    font-weight: 600;
    margin-bottom: 1rem;
}

.footer-column ul {
    list-style: none;
    padding: 0;
    margin: 0;
}

.footer-column li {
    margin-bottom: 0.5rem;
}

.footer-column a {
    color: #a0aec0;
    text-decoration: none;
    transition: color 0.3s ease;
}

.footer-column a:hover {
    color: #ff6b6b;
}

.footer-bottom {
    display: flex;
    justify-content: space-between;
    align-items: center;
    padding-top: 2rem;
    border-top: 1px solid #4a5568;
}

.copyright p {
    margin: 0;
    color: #a0aec0;
}

.social-links {
    display: flex;
    gap: 1rem;
}

.social-links a {
    color: #a0aec0;
    text-decoration: none;
    transition: color 0.3s ease;
}

.social-links a:hover {
    color: #ff6b6b;
}

/* Responsive Design */
@media (max-width: 768px) {
    .hero-container {
        grid-template-columns: 1fr;
        gap: 2rem;
        text-align: center;
    }

    .hero-content h1 {
        font-size: 2.5rem;
    }

    .hero-actions {
        justify-content: center;
    }

    .features-grid {
        grid-template-columns: 1fr;
    }

    .screenshots-grid {
        grid-template-columns: 1fr;
    }

    .contact-content {
        grid-template-columns: 1fr;
        gap: 2rem;
    }

    .footer-content {
        grid-template-columns: 1fr;
        gap: 2rem;
    }

    .footer-links {
        grid-template-columns: 1fr;
        gap: 1rem;
    }

    .footer-bottom {
        flex-direction: column;
        gap: 1rem;
        text-align: center;
    }
}
</style>
