# TPT Transport Landing Page Plugin

A comprehensive WordPress plugin that creates a professional landing page for the TPT Transport platform with contact forms, donations, downloads, and visitor analytics.

## Features

### 🚀 **Core Features**
- **Professional Landing Page**: Complete landing page with hero section, features, testimonials, and footer
- **Contact Form**: AJAX-powered contact form with email notifications
- **Download Management**: Software download section with progress tracking
- **PayPal Donations**: Integrated donation system
- **Visitor Analytics**: Track page visits, downloads, and user behavior
- **Device Detection**: Automatic detection of mobile, tablet, and desktop visitors
- **Country Tracking**: Geographic visitor analysis

### 📊 **Analytics & Tracking**
- Real-time visitor tracking
- Download conversion tracking
- Contact form submission analytics
- Device and browser statistics
- Geographic visitor breakdown
- Custom dashboard with charts and metrics

### 🎨 **Design & UX**
- Fully responsive design
- Modern CSS with smooth animations
- Mobile-first approach
- Accessibility compliant
- Customizable styling
- Smooth scrolling navigation

### 🔧 **Technical Features**
- AJAX-powered interactions
- WordPress security best practices
- Database optimization
- Caching support
- REST API ready
- Translation ready

## Installation

### Method 1: Upload via WordPress Admin
1. Download the plugin ZIP file
2. Go to WordPress Admin > Plugins > Add New
3. Click "Upload Plugin" and select the ZIP file
4. Click "Install Now" and then "Activate"

### Method 2: Manual Upload
1. Upload the `tpt-transport-landing-page` folder to `/wp-content/plugins/`
2. Go to WordPress Admin > Plugins
3. Find "TPT Transport Landing Page" and click "Activate"

### Method 3: Git Clone
```bash
cd wp-content/plugins
git clone https://github.com/PhillipC05/tpt-transport-landing-page.git
# Then activate through WordPress admin
```

## Configuration

### Basic Setup
1. After activation, go to **TPT Transport > Settings**
2. Configure the following:
   - **Contact Email**: Where contact form submissions are sent
   - **PayPal Donation Link**: Your PayPal donation URL
   - **Download URL**: Link to your software download
   - **Analytics Settings**: Enable/disable tracking features

### Advanced Configuration
- **Google Analytics**: Add your GA tracking ID for additional analytics
- **reCAPTCHA**: Configure reCAPTCHA for spam protection
- **Download Rate Limiting**: Prevent abuse with download limits

## Usage

### Shortcodes

#### Full Landing Page
```php
[tpt_landing_page]
```

#### Individual Components
```php
[tpt_contact_form]
[tpt_download_section]
[tpt_donation_section]
```

#### Shortcode Parameters

**Contact Form:**
```php
[tpt_contact_form show_subject="true" show_phone="true" recaptcha="false"]
```

**Download Section:**
```php
[tpt_download_section title="Download Now" version="1.0.0" file_size="50MB"]
```

### Creating a Landing Page

1. Create a new page in WordPress
2. Add the shortcode: `[tpt_landing_page]`
3. Publish the page
4. Set it as your homepage or link to it from your menu

### Custom Page Structure

You can also create custom landing pages by combining individual components:

```php
<!-- Hero Section -->
<div class="custom-hero">
    <h1>Welcome to TPT Transport</h1>
    <p>Revolutionizing urban transportation</p>
    [tpt_download_section]
</div>

<!-- Contact Section -->
<div class="custom-contact">
    [tpt_contact_form]
    [tpt_donation_section]
</div>
```

## Analytics Dashboard

Access the analytics dashboard at **TPT Transport > Analytics** to view:

- **Visitor Statistics**: Total visits, unique visitors, device breakdown
- **Contact Form Analytics**: Submission rates and trends
- **Download Tracking**: Download conversions and sources
- **Geographic Data**: Visitor locations and country breakdown
- **Real-time Activity**: Recent page visits and interactions

## Customization

### CSS Customization
Add custom CSS in your theme's `style.css` or use a custom CSS plugin:

```css
/* Custom hero background */
.tpt-landing-page .hero-section {
    background: linear-gradient(45deg, #ff6b6b, #4ecdc4);
}

/* Custom button styles */
.tpt-download-btn {
    background: #ff4757;
    box-shadow: 0 4px 15px rgba(255, 71, 87, 0.4);
}
```

### Template Customization
Copy template files to your theme to customize:

```php
// Copy from: wp-content/plugins/tpt-transport-landing-page/templates/
// To: wp-content/themes/your-theme/tpt-transport/
```

### Hooks and Filters

#### Available Filters
```php
// Modify contact form fields
add_filter('tpt_contact_form_fields', 'custom_contact_fields');

// Modify download URL
add_filter('tpt_download_url', 'custom_download_url');

// Modify analytics data
add_filter('tpt_analytics_data', 'custom_analytics_data');
```

#### Available Actions
```php
// After contact form submission
add_action('tpt_contact_form_submitted', 'custom_form_handler');

// After download tracking
add_action('tpt_download_tracked', 'custom_download_handler');

// After page visit tracking
add_action('tpt_page_visit_tracked', 'custom_visit_handler');
```

## API Endpoints

### AJAX Endpoints
- `wp-admin/admin-ajax.php?action=tpt_track_visit` - Track page visits
- `wp-admin/admin-ajax.php?action=tpt_track_download` - Track downloads
- `wp-admin/admin-ajax.php?action=tpt_contact_form` - Handle contact form

### REST API (Future)
REST API endpoints will be available in future versions for external integrations.

## Security Features

- **Nonce Verification**: All AJAX requests are protected
- **Input Sanitization**: All user inputs are sanitized
- **SQL Injection Protection**: Prepared statements used
- **XSS Protection**: Output escaping and validation
- **Rate Limiting**: Download rate limiting to prevent abuse
- **reCAPTCHA Integration**: Optional spam protection

## Performance Optimization

- **Database Indexing**: Optimized queries with proper indexing
- **Caching**: Built-in caching for analytics data
- **Lazy Loading**: Images and assets loaded on demand
- **Minified Assets**: Optimized CSS and JavaScript
- **CDN Ready**: Compatible with CDN services

## Browser Support

- Chrome 70+
- Firefox 65+
- Safari 12+
- Edge 79+
- Mobile browsers (iOS Safari, Chrome Mobile)

## Troubleshooting

### Common Issues

**Contact form not sending emails:**
- Check your WordPress email configuration
- Verify the contact email setting in plugin settings
- Check server mail logs

**Analytics not tracking:**
- Ensure analytics is enabled in settings
- Check browser console for JavaScript errors
- Verify AJAX endpoints are accessible

**Download not working:**
- Check download URL configuration
- Verify file permissions
- Check server logs for 404 errors

### Debug Mode
Enable WordPress debug mode to see detailed error messages:

```php
// In wp-config.php
define('WP_DEBUG', true);
define('WP_DEBUG_LOG', true);
```

## Contributing

We welcome contributions! Please see our [Contributing Guide](CONTRIBUTING.md) for details.

### Development Setup
```bash
# Clone the repository
git clone https://github.com/PhillipC05/tpt-transport-landing-page.git

# Install dependencies (if any)
npm install

# Build assets
npm run build
```

## Changelog

### Version 1.0.0
- Initial release
- Complete landing page functionality
- Contact form with email notifications
- Download tracking and analytics
- PayPal donation integration
- Responsive design
- Admin dashboard with analytics

## License

This plugin is licensed under the GPL v2 or later.

```
TPT Transport Landing Page Plugin
Copyright (C) 2025 TPT Solutions

This program is free software; you can redistribute it and/or modify
it under the terms of the GNU General Public License as published by
the Free Software Foundation; either version 2 of the License, or
(at your option) any later version.

This program is distributed in the hope that it will be useful,
but WITHOUT ANY WARRANTY; without even the implied warranty of
MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE. See the
GNU General Public License for more details.
```

## Support

For support, please:
1. Check the [Documentation](docs/)
2. Search existing [Issues](https://github.com/PhillipC05/tpt-transport-landing-page/issues)
3. Create a new issue if needed

## Credits

- **Developer**: TPT Solutions
- **Icons**: Heroicons, Font Awesome
- **Charts**: Chart.js
- **Styling**: Custom CSS with modern techniques

---

**Made with ❤️ by TPT Solutions**

*Transforming transportation, one innovation at a time.*
