#!/bin/bash

# TPT Transport SSL Certificate Setup Script
# This script handles SSL certificate generation and configuration

set -e

# Colors for output
RED='\033[0;31m'
GREEN='\033[0;32m'
YELLOW='\033[1;33m'
BLUE='\033[0;34m'
NC='\033[0m' # No Color

# Configuration
DOMAIN=${DOMAIN:-"tpt-transport.com"}
EMAIL=${EMAIL:-"admin@tpt-transport.com"}
WEBROOT_PATH=${WEBROOT_PATH:-"/var/www/tpt-transport/current"}
SSL_PATH=${SSL_PATH:-"/etc/ssl/tpt-transport"}
LETSENCRYPT_PATH="/etc/letsencrypt"
CERTBOT_WEBROOT="/var/www/certbot"

# Function to print colored output
print_status() {
    echo -e "${BLUE}[INFO]${NC} $1"
}

print_success() {
    echo -e "${GREEN}[SUCCESS]${NC} $1"
}

print_warning() {
    echo -e "${YELLOW}[WARNING]${NC} $1"
}

print_error() {
    echo -e "${RED}[ERROR]${NC} $1"
}

# Function to check if running as root
check_root() {
    if [ "$EUID" -ne 0 ]; then
        print_error "This script must be run as root or with sudo"
        exit 1
    fi
}

# Function to install required packages
install_packages() {
    print_status "Installing required packages..."

    # Update package list
    apt-get update

    # Install certbot and nginx
    apt-get install -y certbot python3-certbot-nginx nginx openssl

    print_success "Required packages installed"
}

# Function to create SSL directory structure
create_ssl_dirs() {
    print_status "Creating SSL directory structure..."

    mkdir -p "$SSL_PATH"
    mkdir -p "$SSL_PATH/certs"
    mkdir -p "$SSL_PATH/private"
    mkdir -p "$CERTBOT_WEBROOT"

    # Set proper permissions
    chmod 700 "$SSL_PATH/private"
    chmod 755 "$SSL_PATH/certs"

    print_success "SSL directories created"
}

# Function to generate self-signed certificate
generate_self_signed() {
    local domain="$1"

    print_status "Generating self-signed certificate for $domain..."

    # Generate private key
    openssl genrsa -out "$SSL_PATH/private/$domain.key" 2048

    # Generate certificate signing request
    cat > "$SSL_PATH/$domain.csr.cnf" << EOF
[req]
distinguished_name = req_distinguished_name
req_extensions = v3_req
prompt = no

[req_distinguished_name]
C = NZ
ST = Auckland
L = Auckland
O = TPT Transport
OU = IT Department
CN = $domain

[v3_req]
keyUsage = keyEncipherment, dataEncipherment
extendedKeyUsage = serverAuth
subjectAltName = @alt_names

[alt_names]
DNS.1 = $domain
DNS.2 = www.$domain
DNS.3 = api.$domain
EOF

    # Generate certificate
    openssl req -new -x509 -key "$SSL_PATH/private/$domain.key" \
        -out "$SSL_PATH/certs/$domain.crt" -days 365 \
        -config "$SSL_PATH/$domain.csr.cnf" \
        -extensions v3_req

    # Set proper permissions
    chmod 600 "$SSL_PATH/private/$domain.key"
    chmod 644 "$SSL_PATH/certs/$domain.crt"

    print_success "Self-signed certificate generated for $domain"
    print_warning "⚠️  WARNING: This is a self-signed certificate and will show security warnings in browsers"
    print_warning "Use Let's Encrypt certificates for production"
}

# Function to obtain Let's Encrypt certificate
obtain_letsencrypt_cert() {
    local domain="$1"

    print_status "Obtaining Let's Encrypt certificate for $domain..."

    # Create webroot directory for verification
    mkdir -p "$CERTBOT_WEBROOT/.well-known/acme-challenge"

    # Stop nginx temporarily for standalone mode (alternative approach)
    systemctl stop nginx

    # Obtain certificate
    certbot certonly --standalone \
        --email "$EMAIL" \
        --agree-tos \
        --no-eff-email \
        --domain "$domain" \
        --domain "www.$domain" \
        --domain "api.$domain"

    # Start nginx again
    systemctl start nginx

    # Create symlinks for easier access
    ln -sf "/etc/letsencrypt/live/$domain/fullchain.pem" "$SSL_PATH/certs/$domain.crt"
    ln -sf "/etc/letsencrypt/live/$domain/privkey.pem" "$SSL_PATH/private/$domain.key"

    print_success "Let's Encrypt certificate obtained for $domain"
}

# Function to setup auto-renewal
setup_auto_renewal() {
    print_status "Setting up automatic certificate renewal..."

    # Create renewal script
    cat > /etc/cron.daily/certbot-renew << 'EOF'
#!/bin/bash

# Certbot automatic renewal script
/usr/bin/certbot renew --quiet

# Reload nginx if certificates were renewed
if [ $? -eq 0 ]; then
    systemctl reload nginx
    echo "$(date): SSL certificates renewed and nginx reloaded" >> /var/log/ssl-renewal.log
fi
EOF

    # Make script executable
    chmod +x /etc/cron.daily/certbot-renew

    # Test renewal
    certbot renew --dry-run

    print_success "Auto-renewal configured"
}

# Function to generate DH parameters
generate_dh_params() {
    print_status "Generating Diffie-Hellman parameters..."

    if [ ! -f "$SSL_PATH/dhparam.pem" ]; then
        openssl dhparam -out "$SSL_PATH/dhparam.pem" 2048
        chmod 600 "$SSL_PATH/dhparam.pem"
        print_success "DH parameters generated"
    else
        print_status "DH parameters already exist"
    fi
}

# Function to create nginx SSL configuration
create_nginx_ssl_config() {
    local domain="$1"

    print_status "Creating nginx SSL configuration..."

    cat > "/etc/nginx/ssl/$domain.conf" << EOF
# SSL Configuration for $domain
ssl_certificate $SSL_PATH/certs/$domain.crt;
ssl_certificate_key $SSL_PATH/private/$domain.key;

# SSL Security Settings
ssl_protocols TLSv1.2 TLSv1.3;
ssl_ciphers ECDHE-RSA-AES128-GCM-SHA256:ECDHE-RSA-AES256-GCM-SHA384:ECDHE-RSA-AES128-SHA256:ECDHE-RSA-AES256-SHA384;
ssl_prefer_server_ciphers off;

# HSTS (uncomment when ready for production)
#add_header Strict-Transport-Security "max-age=63072000; includeSubDomains; preload" always;

# OCSP Stapling
ssl_stapling on;
ssl_stapling_verify on;
resolver 8.8.8.8 8.8.4.4 valid=300s;
resolver_timeout 5s;

# Session settings
ssl_session_cache shared:SSL:10m;
ssl_session_timeout 10m;

# Diffie-Hellman parameters
ssl_dhparam $SSL_PATH/dhparam.pem;
EOF

    print_success "Nginx SSL configuration created"
}

# Function to update nginx configuration
update_nginx_config() {
    local domain="$1"

    print_status "Updating nginx configuration for SSL..."

    # Backup existing config
    if [ -f "/etc/nginx/sites-available/$domain" ]; then
        cp "/etc/nginx/sites-available/$domain" "/etc/nginx/sites-available/$domain.backup.$(date +%Y%m%d_%H%M%S)"
    fi

    # Create or update nginx site configuration
    cat > "/etc/nginx/sites-available/$domain" << EOF
server {
    listen 80;
    server_name $domain www.$domain api.$domain;

    # Redirect all HTTP traffic to HTTPS
    return 301 https://\$server_name\$request_uri;
}

server {
    listen 443 ssl http2;
    server_name $domain www.$domain api.$domain;

    # Include SSL configuration
    include /etc/nginx/ssl/$domain.conf;

    # Root directory
    root $WEBROOT_PATH;
    index index.php index.html;

    # Security headers
    add_header X-Frame-Options "SAMEORIGIN" always;
    add_header X-XSS-Protection "1; mode=block" always;
    add_header X-Content-Type-Options "nosniff" always;
    add_header Referrer-Policy "no-referrer-when-downgrade" always;
    add_header Content-Security-Policy "default-src 'self' http: https: data: blob: 'unsafe-inline'" always;

    # PHP configuration
    location ~ \.php$ {
        include snippets/fastcgi-php.conf;
        fastcgi_pass unix:/var/run/php/php8.3-fpm.sock;
        fastcgi_param SCRIPT_FILENAME \$document_root\$fastcgi_script_name;
        include fastcgi_params;
    }

    # Static files
    location ~* \.(js|css|png|jpg|jpeg|gif|ico|svg)$ {
        expires 1y;
        add_header Cache-Control "public, immutable";
    }

    # API endpoints
    location /api/ {
        try_files \$uri \$uri/ /backend/index.php\$is_args\$args;
    }

    # Frontend apps
    location /passenger/ {
        alias $WEBROOT_PATH/frontend/passenger/;
        try_files \$uri \$uri/ /passenger/index.html;
    }

    location /driver/ {
        alias $WEBROOT_PATH/frontend/driver/;
        try_files \$uri \$uri/ /driver/index.html;
    }

    location /admin/ {
        alias $WEBROOT_PATH/admin/;
        try_files \$uri \$uri/ /admin/index.html;
    }

    # Health check endpoint
    location /health {
        access_log off;
        return 200 "healthy\n";
        add_header Content-Type text/plain;
    }

    # ACME challenge for Let's Encrypt
    location /.well-known/acme-challenge/ {
        alias $CERTBOT_WEBROOT/.well-known/acme-challenge/;
        try_files \$uri =404;
    }
}
EOF

    # Enable site if not already enabled
    if [ ! -L "/etc/nginx/sites-enabled/$domain" ]; then
        ln -s "/etc/nginx/sites-available/$domain" "/etc/nginx/sites-enabled/"
    fi

    print_success "Nginx configuration updated"
}

# Function to test SSL configuration
test_ssl_config() {
    print_status "Testing SSL configuration..."

    # Test nginx configuration
    nginx -t

    if [ $? -eq 0 ]; then
        print_success "Nginx configuration is valid"
    else
        print_error "Nginx configuration has errors"
        exit 1
    fi

    # Test SSL certificate
    if openssl x509 -in "$SSL_PATH/certs/$DOMAIN.crt" -text -noout > /dev/null 2>&1; then
        print_success "SSL certificate is valid"
    else
        print_error "SSL certificate is invalid"
        exit 1
    fi

    print_success "SSL configuration tests passed"
}

# Function to reload services
reload_services() {
    print_status "Reloading services..."

    # Reload nginx
    systemctl reload nginx

    # Reload PHP-FPM if needed
    systemctl reload php8.3-fpm

    print_success "Services reloaded"
}

# Function to show certificate information
show_cert_info() {
    local domain="$1"

    print_status "Certificate information for $domain:"

    if [ -f "$SSL_PATH/certs/$domain.crt" ]; then
        echo "Certificate file: $SSL_PATH/certs/$domain.crt"
        echo "Private key file: $SSL_PATH/private/$domain.key"
        echo ""
        echo "Certificate details:"
        openssl x509 -in "$SSL_PATH/certs/$domain.crt" -text -noout | grep -E "(Subject:|Issuer:|Not Before:|Not After :|Subject Alternative Name:)"
        echo ""
        echo "Certificate fingerprint:"
        openssl x509 -in "$SSL_PATH/certs/$domain.crt" -fingerprint -noout
    else
        print_error "Certificate file not found"
    fi
}

# Function to setup SSL monitoring
setup_ssl_monitoring() {
    print_status "Setting up SSL certificate monitoring..."

    # Create monitoring script
    cat > /usr/local/bin/ssl-monitor.sh << 'EOF'
#!/bin/bash

DOMAIN="tpt-transport.com"
CERT_FILE="/etc/ssl/tpt-transport/certs/$DOMAIN.crt"
WARNING_DAYS=30
CRITICAL_DAYS=7

# Check if certificate exists
if [ ! -f "$CERT_FILE" ]; then
    echo "CRITICAL: Certificate file not found"
    exit 2
fi

# Get certificate expiry date
expiry_date=$(openssl x509 -in "$CERT_FILE" -enddate -noout | sed 's/notAfter=//')
expiry_epoch=$(date -d "$expiry_date" +%s)
current_epoch=$(date +%s)
days_left=$(( (expiry_epoch - current_epoch) / 86400 ))

if [ $days_left -le $CRITICAL_DAYS ]; then
    echo "CRITICAL: Certificate expires in $days_left days"
    exit 2
elif [ $days_left -le $WARNING_DAYS ]; then
    echo "WARNING: Certificate expires in $days_left days"
    exit 1
else
    echo "OK: Certificate expires in $days_left days"
    exit 0
fi
EOF

    # Make script executable
    chmod +x /usr/local/bin/ssl-monitor.sh

    # Add to cron for daily checks
    cat > /etc/cron.daily/ssl-monitor << 'EOF'
#!/bin/bash
/usr/local/bin/ssl-monitor.sh >> /var/log/ssl-monitor.log 2>&1
EOF

    chmod +x /etc/cron.daily/ssl-monitor

    print_success "SSL monitoring configured"
}

# Function to create SSL summary
create_ssl_summary() {
    print_status "Creating SSL setup summary..."

    cat > "$SSL_PATH/ssl-setup-summary.txt" << EOF
TPT Transport SSL Certificate Setup Summary
==========================================

Setup Date: $(date)
Domain: $DOMAIN
SSL Path: $SSL_PATH

Certificate Details:
$(openssl x509 -in "$SSL_PATH/certs/$DOMAIN.crt" -text -noout 2>/dev/null | grep -E "(Subject:|Issuer:|Not Before:|Not After :)" || echo "Certificate not found")

File Locations:
- Certificate: $SSL_PATH/certs/$DOMAIN.crt
- Private Key: $SSL_PATH/private/$DOMAIN.key
- DH Parameters: $SSL_PATH/dhparam.pem
- Nginx Config: /etc/nginx/ssl/$DOMAIN.conf

Nginx Configuration:
- Site Config: /etc/nginx/sites-available/$DOMAIN
- SSL Config: /etc/nginx/ssl/$DOMAIN.conf

Monitoring:
- SSL Monitor Script: /usr/local/bin/ssl-monitor.sh
- Daily Cron Job: /etc/cron.daily/ssl-monitor
- Auto-renewal: /etc/cron.daily/certbot-renew

Next Steps:
1. Test your website: https://$DOMAIN
2. Check SSL rating: https://www.ssllabs.com/ssltest/
3. Monitor certificate expiry
4. Set up alerts for certificate renewal

For Let's Encrypt certificates:
- Certificates auto-renew every 90 days
- Renewal happens automatically via cron
- Check renewal status: certbot certificates

Troubleshooting:
- Check nginx error logs: tail -f /var/log/nginx/error.log
- Check SSL monitor logs: tail -f /var/log/ssl-monitor.log
- Test SSL configuration: openssl s_client -connect $DOMAIN:443

==========================================
EOF

    print_success "SSL setup summary created: $SSL_PATH/ssl-setup-summary.txt"
}

# Main SSL setup function
setup_ssl() {
    print_status "Starting TPT Transport SSL setup..."

    # Check if running as root
    check_root

    # Install required packages
    install_packages

    # Create SSL directory structure
    create_ssl_dirs

    # Generate DH parameters
    generate_dh_params

    # Setup SSL certificates
    if [ "$USE_LETSENCRYPT" = true ]; then
        obtain_letsencrypt_cert "$DOMAIN"
        setup_auto_renewal
    else
        generate_self_signed "$DOMAIN"
    fi

    # Create nginx SSL configuration
    create_nginx_ssl_config "$DOMAIN"

    # Update nginx configuration
    update_nginx_config "$DOMAIN"

    # Test configuration
    test_ssl_config

    # Reload services
    reload_services

    # Setup monitoring
    setup_ssl_monitoring

    # Create summary
    create_ssl_summary

    # Show certificate information
    show_cert_info "$DOMAIN"

    print_success "SSL setup completed successfully!"
    print_status "Your website is now available at: https://$DOMAIN"
    print_status "Check the summary file: $SSL_PATH/ssl-setup-summary.txt"
}

# Function to show usage
show_usage() {
    cat << EOF
TPT Transport SSL Certificate Setup Script

Usage: $0 [OPTIONS]

Options:
    --domain DOMAIN     Domain name [default: tpt-transport.com]
    --email EMAIL       Email for Let's Encrypt [default: admin@tpt-transport.com]
    --letsencrypt       Use Let's Encrypt certificates (recommended for production)
    --selfsigned        Generate self-signed certificates (for development/testing)
    --webroot PATH      Web root path [default: /var/www/tpt-transport/current]
    --ssl-path PATH     SSL certificates path [default: /etc/ssl/tpt-transport]
    --help, -h          Show this help message

Environment Variables:
    DOMAIN              Domain name
    EMAIL               Email address
    USE_LETSENCRYPT     Set to 'true' to use Let's Encrypt
    WEBROOT_PATH        Web root directory
    SSL_PATH            SSL certificates directory

Examples:
    # Production setup with Let's Encrypt
    $0 --domain example.com --email admin@example.com --letsencrypt

    # Development setup with self-signed certificates
    $0 --domain localhost --selfsigned

    # Custom paths
    $0 --domain example.com --webroot /var/www/myapp --ssl-path /etc/ssl/myapp

SSL Certificate Types:
    Let's Encrypt: Free, trusted certificates with auto-renewal (recommended)
    Self-signed: Free, but browsers will show security warnings (development only)

Requirements:
    - Root or sudo access
    - Domain pointing to this server
    - Nginx web server installed
    - Port 80 accessible for Let's Encrypt verification

Post-Setup:
    1. Test HTTPS: curl -I https://yourdomain.com
    2. Check SSL: https://www.ssllabs.com/ssltest/
    3. Monitor expiry: /usr/local/bin/ssl-monitor.sh
EOF
}

# Main script logic
main() {
    # Parse command line arguments
    while [[ $# -gt 0 ]]; do
        case $1 in
            --domain)
                DOMAIN="$2"
                shift 2
                ;;
            --email)
                EMAIL="$2"
                shift 2
                ;;
            --letsencrypt)
                USE_LETSENCRYPT=true
                shift
                ;;
            --selfsigned)
                USE_LETSENCRYPT=false
                shift
                ;;
            --webroot)
                WEBROOT_PATH="$2"
                shift 2
                ;;
            --ssl-path)
                SSL_PATH="$2"
                shift 2
                ;;
            --help|-h)
                show_usage
                exit 0
                ;;
            *)
                print_error "Unknown option: $1"
                show_usage
                exit 1
                ;;
        esac
    done

    # Validate arguments
    if [ -z "$DOMAIN" ]; then
        print_error "Domain is required. Use --domain or set DOMAIN environment variable"
        exit 1
    fi

    # Default to Let's Encrypt if not specified
    if [ -z "$USE_LETSENCRYPT" ]; then
        USE_LETSENCRYPT=true
    fi

    # Run SSL setup
    setup_ssl
}

# Run main function
main "$@"
