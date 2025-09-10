#!/bin/bash

# TPT Transport Production Environment Setup Script
# This script sets up a production-ready environment for the TPT Transport application

set -e

# Colors for output
RED='\033[0;31m'
GREEN='\033[0;32m'
YELLOW='\033[1;33m'
BLUE='\033[0;34m'
NC='\033[0m' # No Color

# Configuration variables
PROJECT_NAME="tpt-transport"
DOMAIN_NAME=${DOMAIN_NAME:-"transport.yourdomain.com"}
DB_HOST=${DB_HOST:-"localhost"}
DB_PORT=${DB_PORT:-"5432"}
DB_NAME=${DB_NAME:-"tpt_transport_prod"}
DB_USER=${DB_USER:-"tpt_user"}
REDIS_HOST=${REDIS_HOST:-"localhost"}
REDIS_PORT=${REDIS_PORT:-"6379"}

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

# Check if running as root
if [[ $EUID -eq 0 ]]; then
   print_error "This script should not be run as root"
   exit 1
fi

print_status "Starting TPT Transport production environment setup..."

# Update system packages
print_status "Updating system packages..."
sudo apt update && sudo apt upgrade -y
print_success "System packages updated"

# Install required packages
print_status "Installing required packages..."
sudo apt install -y \
    nginx \
    postgresql \
    postgresql-contrib \
    redis-server \
    php8.3 \
    php8.3-fpm \
    php8.3-pgsql \
    php8.3-redis \
    php8.3-curl \
    php8.3-gd \
    php8.3-mbstring \
    php8.3-xml \
    php8.3-zip \
    php8.3-bcmath \
    php8.3-intl \
    composer \
    nodejs \
    npm \
    certbot \
    python3-certbot-nginx \
    supervisor \
    fail2ban \
    ufw \
    htop \
    iotop \
    ncdu \
    git \
    curl \
    wget \
    unzip

print_success "Required packages installed"

# Configure PostgreSQL
print_status "Configuring PostgreSQL..."
sudo -u postgres psql -c "CREATE USER $DB_USER WITH PASSWORD '$DB_PASSWORD';"
sudo -u postgres psql -c "CREATE DATABASE $DB_NAME OWNER $DB_USER;"
sudo -u postgres psql -c "GRANT ALL PRIVILEGES ON DATABASE $DB_NAME TO $DB_USER;"

# Configure PostgreSQL for production
sudo cp /etc/postgresql/13/main/postgresql.conf /etc/postgresql/13/main/postgresql.conf.backup
sudo tee -a /etc/postgresql/13/main/postgresql.conf > /dev/null <<EOF
# Production PostgreSQL configuration
listen_addresses = 'localhost'
max_connections = 200
shared_buffers = 256MB
effective_cache_size = 1GB
maintenance_work_mem = 64MB
checkpoint_completion_target = 0.9
wal_buffers = 16MB
default_statistics_target = 100
random_page_cost = 1.1
effective_io_concurrency = 200
work_mem = 4MB
min_wal_size = 1GB
max_wal_size = 4GB
EOF

sudo systemctl restart postgresql
print_success "PostgreSQL configured"

# Configure Redis
print_status "Configuring Redis..."
sudo cp /etc/redis/redis.conf /etc/redis/redis.conf.backup
sudo tee -a /etc/redis/redis.conf > /dev/null <<EOF
# Production Redis configuration
bind 127.0.0.1
protected-mode yes
port 6379
tcp-backlog 511
timeout 0
tcp-keepalive 300
daemonize yes
supervised systemd
loglevel notice
databases 16
save 900 1
save 300 10
save 60 10000
stop-writes-on-bgsave-error yes
rdbcompression yes
rdbchecksum yes
dbfilename dump.rdb
dir /var/lib/redis
slave-serve-stale-data yes
slave-read-only yes
repl-diskless-sync no
repl-diskless-sync-delay 5
repl-disable-tcp-nodelay no
slave-priority 100
maxmemory 256mb
maxmemory-policy allkeys-lru
appendonly yes
appendfilename "appendonly.aof"
appendfsync everysec
no-appendfsync-on-rewrite no
auto-aof-rewrite-percentage 100
auto-aof-rewrite-min-size 64mb
aof-load-truncated yes
aof-use-rdb-preamble yes
lua-time-limit 5000
EOF

sudo systemctl restart redis-server
print_success "Redis configured"

# Configure PHP-FPM for production
print_status "Configuring PHP-FPM..."
sudo cp /etc/php/8.3/fpm/php.ini /etc/php/8.3/fpm/php.ini.backup
sudo tee -a /etc/php/8.3/fpm/php.ini > /dev/null <<EOF
# Production PHP configuration
max_execution_time = 30
max_input_time = 60
memory_limit = 256M
error_reporting = E_ALL & ~E_DEPRECATED & ~E_STRICT
display_errors = Off
display_startup_errors = Off
log_errors = On
log_errors_max_len = 1024
ignore_repeated_errors = Off
ignore_repeated_source = Off
report_memleaks = On
track_errors = On
html_errors = On
error_log = /var/log/php/error.log
post_max_size = 8M
upload_max_filesize = 2M
max_file_uploads = 20
allow_url_fopen = On
allow_url_include = Off
default_socket_timeout = 60
EOF

# Configure PHP-FPM pool
sudo cp /etc/php/8.3/fpm/pool.d/www.conf /etc/php/8.3/fpm/pool.d/www.conf.backup
sudo tee /etc/php/8.3/fpm/pool.d/www.conf > /dev/null <<EOF
[www]

user = www-data
group = www-data

listen = /run/php/php8.3-fpm.sock
listen.owner = www-data
listen.group = www-data
listen.mode = 0660

pm = dynamic
pm.max_children = 50
pm.start_servers = 5
pm.min_spare_servers = 5
pm.max_spare_servers = 35
pm.process_idle_timeout = 10s
pm.max_requests = 500

slowlog = /var/log/php/slow.log
request_slowlog_timeout = 5s

rlimit_files = 131072
rlimit_core = unlimited

catch_workers_output = yes
EOF

sudo systemctl restart php8.3-fpm
print_success "PHP-FPM configured"

# Configure Nginx
print_status "Configuring Nginx..."
sudo cp /etc/nginx/nginx.conf /etc/nginx/nginx.conf.backup
sudo tee /etc/nginx/nginx.conf > /dev/null <<EOF
user www-data;
worker_processes auto;
pid /run/nginx.pid;
include /etc/nginx/modules-enabled/*.conf;

events {
    worker_connections 1024;
    use epoll;
    multi_accept on;
}

http {
    sendfile on;
    tcp_nopush on;
    tcp_nodelay on;
    keepalive_timeout 65;
    types_hash_max_size 2048;
    client_max_body_size 16M;

    include /etc/nginx/mime.types;
    default_type application/octet-stream;

    # Logging
    log_format main '\$remote_addr - \$remote_user [\$time_local] "\$request" '
                    '\$status \$body_bytes_sent "\$http_referer" '
                    '"\$http_user_agent" "\$http_x_forwarded_for"';

    access_log /var/log/nginx/access.log main;
    error_log /var/log/nginx/error.log;

    # Gzip compression
    gzip on;
    gzip_vary on;
    gzip_min_length 1024;
    gzip_proxied expired no-cache no-store private must-revalidate auth;
    gzip_types
        text/plain
        text/css
        text/xml
        text/javascript
        application/javascript
        application/xml+rss
        application/json;

    # Security headers
    add_header X-Frame-Options "SAMEORIGIN" always;
    add_header X-XSS-Protection "1; mode=block" always;
    add_header X-Content-Type-Options "nosniff" always;
    add_header Referrer-Policy "no-referrer-when-downgrade" always;
    add_header Content-Security-Policy "default-src 'self' http: https: data: blob: 'unsafe-inline'" always;

    # Rate limiting
    limit_req_zone \$binary_remote_addr zone=api:10m rate=10r/s;
    limit_req_zone \$binary_remote_addr zone=auth:10m rate=5r/m;

    include /etc/nginx/conf.d/*.conf;
    include /etc/nginx/sites-enabled/*;
}
EOF

# Create Nginx site configuration
sudo tee /etc/nginx/sites-available/$PROJECT_NAME > /dev/null <<EOF
server {
    listen 80;
    server_name $DOMAIN_NAME www.$DOMAIN_NAME;
    root /var/www/$PROJECT_NAME;
    index index.php index.html;

    # Security
    location ~ /\. {
        deny all;
    }

    location ~ \.(env|git) {
        deny all;
    }

    # PHP files
    location ~ \.php\$ {
        include snippets/fastcgi-php.conf;
        fastcgi_pass unix:/run/php/php8.3-fpm.sock;
        fastcgi_param SCRIPT_FILENAME \$document_root\$fastcgi_script_name;
        include fastcgi_params;
    }

    # Static files
    location ~* \.(js|css|png|jpg|jpeg|gif|ico|svg|woff|woff2|ttf|eot)\$ {
        expires 1y;
        add_header Cache-Control "public, immutable";
        access_log off;
    }

    # API endpoints
    location /api/ {
        try_files \$uri \$uri/ /backend/index.php?\$query_string;

        # Rate limiting for API
        limit_req zone=api burst=20 nodelay;

        location ~ \.php\$ {
            include snippets/fastcgi-php.conf;
            fastcgi_pass unix:/run/php/php8.3-fpm.sock;
            fastcgi_param SCRIPT_FILENAME \$document_root\$fastcgi_script_name;
            include fastcgi_params;
        }
    }

    # Admin panel
    location /admin/ {
        alias /var/www/$PROJECT_NAME/admin/;
        try_files \$uri \$uri/ /admin/index.html;

        # Rate limiting for admin
        limit_req zone=auth burst=10 nodelay;
    }

    # Frontend apps
    location /passenger/ {
        alias /var/www/$PROJECT_NAME/frontend/passenger/;
        try_files \$uri \$uri/ /passenger/index.html;
    }

    location /driver/ {
        alias /var/www/$PROJECT_NAME/frontend/driver/;
        try_files \$uri \$uri/ /driver/index.html;
    }

    # WebSocket
    location /ws {
        proxy_pass http://127.0.0.1:8080;
        proxy_http_version 1.1;
        proxy_set_header Upgrade \$http_upgrade;
        proxy_set_header Connection "upgrade";
        proxy_set_header Host \$host;
        proxy_set_header X-Real-IP \$remote_addr;
        proxy_set_header X-Forwarded-For \$proxy_add_x_forwarded_for;
        proxy_set_header X-Forwarded-Proto \$scheme;
    }

    # Health check
    location /health {
        access_log off;
        return 200 "healthy\n";
        add_header Content-Type text/plain;
    }
}
EOF

sudo ln -sf /etc/nginx/sites-available/$PROJECT_NAME /etc/nginx/sites-enabled/
sudo rm -f /etc/nginx/sites-enabled/default
sudo systemctl restart nginx
print_success "Nginx configured"

# Configure UFW firewall
print_status "Configuring UFW firewall..."
sudo ufw default deny incoming
sudo ufw default allow outgoing
sudo ufw allow ssh
sudo ufw allow 'Nginx Full'
sudo ufw --force enable
print_success "UFW firewall configured"

# Configure fail2ban
print_status "Configuring fail2ban..."
sudo cp /etc/fail2ban/jail.conf /etc/fail2ban/jail.local
sudo tee -a /etc/fail2ban/jail.local > /dev/null <<EOF
[sshd]
enabled = true
port = ssh
filter = sshd
logpath = /var/log/auth.log
maxretry = 3
bantime = 3600

[nginx-http-auth]
enabled = true
port = http,https
filter = nginx-http-auth
logpath = /var/log/nginx/error.log
maxretry = 3
bantime = 3600

[nginx-noscript]
enabled = true
port = http,https
filter = nginx-noscript
logpath = /var/log/nginx/access.log
maxretry = 6
bantime = 3600

[nginx-badbots]
enabled = true
port = http,https
filter = nginx-badbots
logpath = /var/log/nginx/access.log
maxretry = 2
bantime = 3600

[nginx-noproxy]
enabled = true
port = http,https
filter = nginx-noproxy
logpath = /var/log/nginx/access.log
maxretry = 2
bantime = 3600
EOF

sudo systemctl restart fail2ban
print_success "fail2ban configured"

# Create application directory structure
print_status "Creating application directory structure..."
sudo mkdir -p /var/www/$PROJECT_NAME
sudo chown -R www-data:www-data /var/www/$PROJECT_NAME
sudo chmod -R 755 /var/www/$PROJECT_NAME

# Create log directories
sudo mkdir -p /var/log/php
sudo mkdir -p /var/log/$PROJECT_NAME
sudo chown -R www-data:www-data /var/log/php
sudo chown -R www-data:www-data /var/log/$PROJECT_NAME

print_success "Application directory structure created"

# Create production environment file
print_status "Creating production environment configuration..."
sudo tee /var/www/$PROJECT_NAME/.env.production > /dev/null <<EOF
# Production Environment Configuration
APP_ENV=production
APP_DEBUG=false
APP_URL=https://$DOMAIN_NAME

# Database
DB_CONNECTION=pgsql
DB_HOST=$DB_HOST
DB_PORT=$DB_PORT
DB_DATABASE=$DB_NAME
DB_USERNAME=$DB_USER
DB_PASSWORD=$DB_PASSWORD

# Redis
REDIS_HOST=$REDIS_HOST
REDIS_PORT=$REDIS_PORT
REDIS_PASSWORD=

# JWT
JWT_SECRET=$JWT_SECRET
JWT_TTL=3600

# Payment Gateways
STRIPE_PUBLISHABLE_KEY=$STRIPE_PUBLISHABLE_KEY
STRIPE_SECRET_KEY=$STRIPE_SECRET_KEY
PAYPAL_CLIENT_ID=$PAYPAL_CLIENT_ID
PAYPAL_CLIENT_SECRET=$PAYPAL_CLIENT_SECRET

# Email
MAIL_MAILER=smtp
MAIL_HOST=$MAIL_HOST
MAIL_PORT=587
MAIL_USERNAME=$MAIL_USERNAME
MAIL_PASSWORD=$MAIL_PASSWORD
MAIL_ENCRYPTION=tls
MAIL_FROM_ADDRESS=noreply@$DOMAIN_NAME
MAIL_FROM_NAME="TPT Transport"

# File Storage
FILESYSTEM_DISK=local
AWS_ACCESS_KEY_ID=$AWS_ACCESS_KEY_ID
AWS_SECRET_ACCESS_KEY=$AWS_SECRET_ACCESS_KEY
AWS_DEFAULT_REGION=us-east-1
AWS_BUCKET=$AWS_BUCKET

# Monitoring
SENTRY_DSN=$SENTRY_DSN
LOG_LEVEL=error

# Security
APP_KEY=$APP_KEY
CORS_ALLOWED_ORIGINS=https://$DOMAIN_NAME,https://www.$DOMAIN_NAME
EOF

print_success "Production environment configuration created"

# Create SSL certificate setup script
print_status "Creating SSL certificate setup script..."
sudo tee /var/www/$PROJECT_NAME/setup-ssl.sh > /dev/null <<EOF
#!/bin/bash
# SSL Certificate Setup Script

DOMAIN="$DOMAIN_NAME"
EMAIL="admin@$DOMAIN"

# Obtain SSL certificate
sudo certbot --nginx -d \$DOMAIN -d www.\$DOMAIN --email \$EMAIL --agree-tos --non-interactive

# Set up auto-renewal
sudo crontab -l | { cat; echo "0 12 * * * /usr/bin/certbot renew --quiet"; } | sudo crontab -

echo "SSL certificate setup complete!"
echo "Certificate will auto-renew monthly"
EOF

sudo chmod +x /var/www/$PROJECT_NAME/setup-ssl.sh
print_success "SSL setup script created"

# Create backup script
print_status "Creating backup script..."
sudo tee /var/www/$PROJECT_NAME/backup.sh > /dev/null <<EOF
#!/bin/bash
# Database and Files Backup Script

BACKUP_DIR="/var/backups/$PROJECT_NAME"
DATE=\$(date +%Y%m%d_%H%M%S)
BACKUP_NAME="\$DATE"

# Create backup directory
mkdir -p \$BACKUP_DIR

# Database backup
print_status "Backing up database..."
pg_dump -h $DB_HOST -p $DB_PORT -U $DB_USER -d $DB_NAME > \$BACKUP_DIR/\$BACKUP_NAME.sql

# Compress database backup
gzip \$BACKUP_DIR/\$BACKUP_NAME.sql

# Files backup
print_status "Backing up application files..."
tar -czf \$BACKUP_DIR/\$BACKUP_NAME-files.tar.gz -C /var/www $PROJECT_NAME

# Redis backup (if using RDB persistence)
if [ -f /var/lib/redis/dump.rdb ]; then
    cp /var/lib/redis/dump.rdb \$BACKUP_DIR/\$BACKUP_NAME-redis.rdb
fi

# Clean up old backups (keep last 30 days)
find \$BACKUP_DIR -name "*.gz" -mtime +30 -delete
find \$BACKUP_DIR -name "*.rdb" -mtime +30 -delete

print_success "Backup completed: \$BACKUP_NAME"
EOF

sudo chmod +x /var/www/$PROJECT_NAME/backup.sh
print_success "Backup script created"

# Create log rotation configuration
print_status "Configuring log rotation..."
sudo tee /etc/logrotate.d/$PROJECT_NAME > /dev/null <<EOF
/var/log/$PROJECT_NAME/*.log {
    daily
    missingok
    rotate 52
    compress
    delaycompress
    notifempty
    create 644 www-data www-data
    postrotate
        systemctl reload nginx
    endscript
}
EOF

print_success "Log rotation configured"

# Create monitoring script
print_status "Creating monitoring script..."
sudo tee /var/www/$PROJECT_NAME/monitor.sh > /dev/null <<EOF
#!/bin/bash
# System and Application Monitoring Script

LOG_FILE="/var/log/$PROJECT_NAME/monitor.log"
TIMESTAMP=\$(date '+%Y-%m-%d %H:%M:%S')

echo "\$TIMESTAMP - Starting system monitoring" >> \$LOG_FILE

# Check system resources
echo "=== System Resources ===" >> \$LOG_FILE
echo "CPU Usage: \$(top -bn1 | grep "Cpu(s)" | sed "s/.*, *\([0-9.]*\)%* id.*/\1/" | awk '{print 100 - \$1"%"}')" >> \$LOG_FILE
echo "Memory Usage: \$(free | grep Mem | awk '{printf "%.2f%%", \$3/\$2 * 100.0}')" >> \$LOG_FILE
echo "Disk Usage: \$(df / | tail -1 | awk '{print \$5}')" >> \$LOG_FILE

# Check services
echo "=== Service Status ===" >> \$LOG_FILE
echo "Nginx: \$(systemctl is-active nginx)" >> \$LOG_FILE
echo "PHP-FPM: \$(systemctl is-active php8.3-fpm)" >> \$LOG_FILE
echo "PostgreSQL: \$(systemctl is-active postgresql)" >> \$LOG_FILE
echo "Redis: \$(systemctl is-active redis-server)" >> \$LOG_FILE

# Check application health
echo "=== Application Health ===" >> \$LOG_FILE
HTTP_STATUS=\$(curl -s -o /dev/null -w "%{http_code}" http://localhost/health)
echo "HTTP Status: \$HTTP_STATUS" >> \$LOG_FILE

if [ "\$HTTP_STATUS" != "200" ]; then
    echo "WARNING: Application health check failed!" >> \$LOG_FILE
    # Send alert (you can integrate with monitoring service here)
fi

# Check database connections
echo "=== Database Connections ===" >> \$LOG_FILE
DB_CONNECTIONS=\$(psql -h $DB_HOST -p $DB_PORT -U $DB_USER -d $DB_NAME -t -c "SELECT count(*) FROM pg_stat_activity WHERE state = 'active';")
echo "Active DB Connections: \$DB_CONNECTIONS" >> \$LOG_FILE

echo "\$TIMESTAMP - Monitoring completed" >> \$LOG_FILE
echo "" >> \$LOG_FILE
EOF

sudo chmod +x /var/www/$PROJECT_NAME/monitor.sh
print_success "Monitoring script created"

# Set up automated tasks
print_status "Setting up automated tasks..."
sudo tee /etc/cron.d/$PROJECT_NAME > /dev/null <<EOF
# TPT Transport Production Tasks

# Daily backup at 2 AM
0 2 * * * www-data /var/www/$PROJECT_NAME/backup.sh

# System monitoring every 5 minutes
*/5 * * * * root /var/www/$PROJECT_NAME/monitor.sh

# Log rotation (handled by logrotate)

# SSL certificate renewal (handled by certbot)
EOF

sudo chmod 644 /etc/cron.d/$PROJECT_NAME
print_success "Automated tasks configured"

print_success "🎉 Production environment setup completed!"
print_warning "Next steps:"
echo "1. Run: sudo /var/www/$PROJECT_NAME/setup-ssl.sh"
echo "2. Deploy your application code to /var/www/$PROJECT_NAME"
echo "3. Update environment variables in .env.production"
echo "4. Run database migrations"
echo "5. Test the application"
echo "6. Set up monitoring alerts (optional)"

print_status "Production server is ready for deployment!"
