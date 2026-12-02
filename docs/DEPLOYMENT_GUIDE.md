# TPT Transport Deployment Guide

This guide provides comprehensive instructions for deploying the TPT Transport platform to various environments, from development to production.

> **Status:** The Docker commands, migrations, seed and health check in this guide match the repository (`make up`, `make seed`, `database/migrate.php`). The server hosting sections (Ubuntu packages, nginx sites, Let's Encrypt, scaling) have not been run against a real host and may be out of date.

## Table of Contents

1. [Prerequisites](#prerequisites)
2. [Local Development Setup](#local-development-setup)
3. [Staging Deployment](#staging-deployment)
4. [Production Deployment](#production-deployment)
5. [Cloud Deployment](#cloud-deployment)
6. [Monitoring and Maintenance](#monitoring-and-maintenance)
7. [Backup and Recovery](#backup-and-recovery)
8. [Scaling](#scaling)
9. [Security Hardening](#security-hardening)

## Prerequisites

### System Requirements

#### Minimum Requirements
- **CPU**: 2 cores
- **RAM**: 4GB
- **Storage**: 20GB SSD
- **Network**: 100 Mbps

#### Recommended Requirements
- **CPU**: 4+ cores
- **RAM**: 8GB+
- **Storage**: 50GB+ SSD
- **Network**: 1 Gbps

### Software Dependencies

#### Backend Requirements
- **PHP**: 8.4+
- **PostgreSQL**: 13+
- **Redis**: 6+
- **Composer**: 2+
- **Node.js**: 18+ (for frontend builds)

#### Frontend Requirements
- **Node.js**: 18+
- **npm**: 8+
- **Web server**: Nginx/Apache

#### System Packages (Ubuntu/Debian)
```bash
sudo apt update
sudo apt install -y \
    php8.4 php8.4-cli php8.4-fpm php8.4-pgsql php8.4-redis php8.4-curl \
    php8.4-mbstring php8.4-xml php8.4-zip php8.4-gd php8.4-bcmath \
    postgresql postgresql-contrib redis-server \
    nginx certbot python3-certbot-nginx \
    git curl wget unzip
```

## Local Development Setup

### Docker Development Environment

1. **Clone the repository:**
   ```bash
   git clone https://github.com/tpt-solutions/tpt-transport.git
   cd tpt-transport
   ```

2. **Start development environment** (builds the images and applies migrations):
   ```bash
   make up
   ```

3. **Load the demo seed data:**
   ```bash
   make seed
   ```

4. **Access the applications:**
   - Backend API: http://localhost:8000/api/health
   - Passenger app: http://localhost:8000/passenger/
   - API docs (Swagger UI): http://localhost:8000/api-docs/
   - Database: localhost:5432

### Local Manual Setup

1. **Set up PostgreSQL:**
   ```bash
   sudo -u postgres createdb tpt_transport_dev
   sudo -u postgres createuser tpt_dev_user
   sudo -u postgres psql -c "ALTER USER tpt_dev_user PASSWORD 'dev_password';"
   sudo -u postgres psql -c "GRANT ALL PRIVILEGES ON DATABASE tpt_transport_dev TO tpt_dev_user;"
   ```

2. **Configure PHP:**
   ```bash
   # Install PHP extensions
   sudo apt install php8.4-pgsql php8.4-redis php8.4-curl

   # Configure PHP-FPM
   sudo cp /etc/php/8.4/fpm/pool.d/www.conf /etc/php/8.4/fpm/pool.d/tpt.conf
   sudo sed -i 's/\[www\]/[tpt]/g' /etc/php/8.4/fpm/pool.d/tpt.conf
   sudo sed -i 's/user = www-data/user = tpt/g' /etc/php/8.4/fpm/pool.d/tpt.conf
   sudo sed -i 's/group = www-data/group = tpt/g' /etc/php/8.4/fpm/pool.d/tpt.conf
   ```

3. **Set up Redis:**
   ```bash
   sudo systemctl enable redis-server
   sudo systemctl start redis-server
   ```

4. **Configure Nginx:**
   ```nginx
   server {
       listen 80;
       server_name localhost;
       root /var/www/tpt-transport/frontend/passenger;
       index index.html;

       location / {
           try_files $uri $uri/ /index.html;
       }

       location /api/ {
           proxy_pass http://127.0.0.1:8000;
           proxy_set_header Host $host;
           proxy_set_header X-Real-IP $remote_addr;
           proxy_set_header X-Forwarded-For $proxy_add_x_forwarded_for;
           proxy_set_header X-Forwarded-Proto $scheme;
       }
   }
   ```

## Staging Deployment

### Server Preparation

1. **Create staging server:**
   ```bash
   # Update system
   sudo apt update && sudo apt upgrade -y

   # Install required packages
   sudo apt install -y curl wget git unzip ufw

   # Configure firewall
   sudo ufw allow ssh
   sudo ufw allow 80
   sudo ufw allow 443
   sudo ufw --force enable
   ```

2. **Create deployment user:**
   ```bash
   sudo adduser deploy
   sudo usermod -aG sudo deploy
   sudo mkdir -p /home/deploy/.ssh
   sudo chown deploy:deploy /home/deploy/.ssh
   ```

3. **Set up SSH keys:**
   ```bash
   # On your local machine
   ssh-keygen -t rsa -b 4096 -C "deploy@tpt-transport.com"
   ssh-copy-id deploy@staging-server-ip

   # On staging server
   sudo -u deploy mkdir -p /home/deploy/.ssh
   sudo -u deploy touch /home/deploy/.ssh/authorized_keys
   # Add your public key to authorized_keys
   ```

### Application Deployment

1. **Clone repository:**
   ```bash
   sudo -u deploy git clone https://github.com/tpt-solutions/tpt-transport.git /var/www/tpt-transport
   cd /var/www/tpt-transport
   ```

2. **Set up environment:**
   ```bash
   # Copy environment files
   cp backend/config/config.example.php backend/config/config.php
   cp frontend/passenger/.env.example frontend/passenger/.env

   # Edit configuration files with staging values
   nano backend/config/config.php
   nano frontend/passenger/.env
   ```

3. **Install dependencies:**
   ```bash
   # Backend
   cd backend
   composer install --no-dev --optimize-autoloader

   # Frontend
   cd ../frontend/passenger
   npm ci
   npm run build
   ```

4. **Set up database:**
   ```bash
   sudo -u postgres createdb tpt_transport_staging
   sudo -u postgres createuser tpt_staging_user
   sudo -u postgres psql -c "ALTER USER tpt_staging_user PASSWORD 'staging_password';"
   sudo -u postgres psql -c "GRANT ALL PRIVILEGES ON DATABASE tpt_transport_staging TO tpt_staging_user;"

   # Run migrations (from the repository root, with .env in place)
   php database/migrate.php
   ```

5. **Configure web server:**
   ```nginx
   server {
       listen 80;
       server_name staging.tpt-transport.com;
       root /var/www/tpt-transport/frontend/passenger/dist;
       index index.html;

       # Security headers
       add_header X-Frame-Options "SAMEORIGIN" always;
       add_header X-XSS-Protection "1; mode=block" always;
       add_header X-Content-Type-Options "nosniff" always;
       add_header Referrer-Policy "no-referrer-when-downgrade" always;
       add_header Content-Security-Policy "default-src 'self' http: https: data: blob: 'unsafe-inline'" always;

       # Gzip compression
       gzip on;
       gzip_vary on;
       gzip_min_length 1024;
       gzip_types text/plain text/css text/xml text/javascript application/javascript application/xml+rss application/json;

       location / {
           try_files $uri $uri/ /index.html;
           expires 1y;
           add_header Cache-Control "public, immutable";
       }

       location /api/ {
           proxy_pass http://127.0.0.1:8000;
           proxy_set_header Host $host;
           proxy_set_header X-Real-IP $remote_addr;
           proxy_set_header X-Forwarded-For $proxy_add_x_forwarded_for;
           proxy_set_header X-Forwarded-Proto $scheme;
           proxy_read_timeout 300;
           proxy_connect_timeout 300;
       }

       location ~* \.(js|css|png|jpg|jpeg|gif|ico|svg)$ {
           expires 1y;
           add_header Cache-Control "public, immutable";
       }
   }
   ```

6. **Backend process:** nginx hands PHP requests to PHP-FPM (the `pool.d` setup above). There is no
   long-running backend process for the HTTP API, so no supervisor program is needed for it.
   `backend/websocket.php` is a separate long-running process if you enable real-time features.

7. **Start services:**
   ```bash
   sudo systemctl reload nginx
   sudo systemctl restart php8.4-fpm
   ```

## Production Deployment

### Production Server Setup

1. **Server provisioning:**
   ```bash
   # Use a cloud provider (AWS, GCP, Azure) or dedicated server
   # Minimum: 4 CPU cores, 8GB RAM, 50GB SSD
   ```

2. **Security hardening:**
   ```bash
   # Disable root login
   sudo sed -i 's/#PermitRootLogin yes/PermitRootLogin no/' /etc/ssh/sshd_config
   sudo systemctl reload sshd

   # Set up fail2ban
   sudo apt install fail2ban
   sudo systemctl enable fail2ban
   sudo systemctl start fail2ban

   # Configure automatic security updates
   sudo apt install unattended-upgrades
   sudo dpkg-reconfigure --priority=low unattended-upgrades
   ```

3. **SSL certificate setup:**
   ```bash
   # Using Let's Encrypt
   sudo certbot --nginx -d api.tpt-transport.com -d app.tpt-transport.com
   sudo certbot renew --dry-run
   ```

### Production Configuration

1. **Environment variables:**
   ```bash
   # .env file
   APP_ENV=production
   APP_DEBUG=false
   APP_URL=https://app.tpt-transport.com

   DB_HOST=localhost
   DB_PORT=5432
   DB_DATABASE=tpt_transport_prod
   DB_USERNAME=tpt_prod_user
   DB_PASSWORD=secure_production_password

   REDIS_HOST=localhost
   REDIS_PORT=6379
   REDIS_PASSWORD=

   JWT_SECRET=your-production-jwt-secret-here
   JWT_TTL=3600

   STRIPE_PUBLISHABLE_KEY=pk_live_...
   STRIPE_SECRET_KEY=sk_live_...

   MAIL_MAILER=smtp
   MAIL_HOST=smtp.sendgrid.net
   MAIL_PORT=587
   MAIL_USERNAME=apikey
   MAIL_PASSWORD=your_sendgrid_api_key

   SENTRY_DSN=https://your-sentry-dsn@sentry.io/project-id
   ```

2. **Database optimization:**
   ```sql
   -- Production PostgreSQL configuration
   ALTER SYSTEM SET shared_buffers = '256MB';
   ALTER SYSTEM SET effective_cache_size = '1GB';
   ALTER SYSTEM SET maintenance_work_mem = '64MB';
   ALTER SYSTEM SET checkpoint_completion_target = 0.9;
   ALTER SYSTEM SET wal_buffers = '16MB';
   ALTER SYSTEM SET default_statistics_target = 100;
   ```

3. **Redis configuration:**
   ```redis
   # /etc/redis/redis.conf
   maxmemory 256mb
   maxmemory-policy allkeys-lru
   tcp-keepalive 300
   ```

### Production Deployment Script

```bash
#!/bin/bash
# deploy.sh

set -e

echo "🚀 Starting TPT Transport deployment..."

# Colors for output
RED='\033[0;31m'
GREEN='\033[0;32m'
YELLOW='\033[1;33m'
NC='\033[0m' # No Color

# Configuration
APP_DIR="/var/www/tpt-transport"
BACKUP_DIR="/var/backups/tpt-transport"
TIMESTAMP=$(date +"%Y%m%d_%H%M%S")

echo -e "${YELLOW}📦 Creating backup...${NC}"
mkdir -p $BACKUP_DIR
pg_dump tpt_transport_prod > $BACKUP_DIR/backup_$TIMESTAMP.sql

echo -e "${YELLOW}📥 Pulling latest changes...${NC}"
cd $APP_DIR
git pull origin main

echo -e "${YELLOW}📦 Installing backend dependencies...${NC}"
cd backend
composer install --no-dev --optimize-autoloader

echo -e "${YELLOW}📦 Building frontend...${NC}"
cd ../frontend/passenger
npm ci
npm run build

echo -e "${YELLOW}🗄️ Running database migrations...${NC}"
cd ../..
php database/migrate.php

echo -e "${YELLOW}🔄 Reloading services...${NC}"
sudo systemctl reload nginx
sudo systemctl restart php8.4-fpm

echo -e "${YELLOW}🏥 Running health checks...${NC}"
sleep 10

# Health check
if curl -f http://localhost/api/health > /dev/null 2>&1; then
    echo -e "${GREEN}✅ Deployment successful!${NC}"
else
    echo -e "${RED}❌ Health check failed! Rolling back...${NC}"

    # Rollback logic
    echo -e "${YELLOW}🔄 Rolling back...${NC}"
    git reset --hard HEAD~1
    composer install --no-dev --optimize-autoloader
    # The migrator has no rollback: restore the database taken before migrating
    psql tpt_transport_prod < "$BACKUP_DIR/backup_$TIMESTAMP.sql"
    sudo systemctl reload nginx
    sudo systemctl restart php8.4-fpm

    echo -e "${RED}❌ Rollback completed${NC}"
    exit 1
fi

echo -e "${GREEN}🎉 Deployment completed successfully!${NC}"
```

## Cloud Deployment

### AWS Deployment

#### EC2 Setup

1. **Launch EC2 instance:**
   - AMI: Ubuntu 22.04 LTS
   - Instance type: t3.medium (2 vCPU, 4GB RAM)
   - Storage: 50GB gp3 SSD

2. **Security groups:**
   ```
   SSH (22) - Your IP only
   HTTP (80) - 0.0.0.0/0
   HTTPS (443) - 0.0.0.0/0
   PostgreSQL (5432) - VPC only
   Redis (6379) - VPC only
   ```

3. **RDS PostgreSQL setup:**
   ```bash
   # Create RDS instance
   aws rds create-db-instance \
     --db-instance-identifier tpt-transport-prod \
     --db-instance-class db.t3.micro \
     --engine postgres \
     --engine-version 15.3 \
     --allocated-storage 20 \
     --master-username tpt_prod_user \
     --master-user-password secure_password \
     --vpc-security-group-ids sg-your-security-group \
     --db-subnet-group-name your-subnet-group
   ```

4. **ElastiCache Redis setup:**
   ```bash
   aws elasticache create-cache-cluster \
     --cache-cluster-id tpt-transport-redis \
     --cache-node-type cache.t3.micro \
     --engine redis \
     --num-cache-nodes 1 \
     --security-group-ids sg-your-security-group
   ```

#### Load Balancing with ALB

```hcl
# main.tf
resource "aws_lb" "tpt_transport" {
  name               = "tpt-transport-lb"
  internal           = false
  load_balancer_type = "application"
  security_groups    = [aws_security_group.lb_sg.id]
  subnets            = aws_subnet.public.*.id

  enable_deletion_protection = true
}

resource "aws_lb_target_group" "tpt_transport" {
  name     = "tpt-transport-tg"
  port     = 80
  protocol = "HTTP"
  vpc_id   = aws_vpc.main.id

  health_check {
    enabled             = true
    healthy_threshold   = 2
    interval            = 30
    matcher             = "200"
    path                = "/api/health"
    port                = "traffic-port"
    protocol            = "HTTP"
    timeout             = 5
    unhealthy_threshold = 2
  }
}

resource "aws_lb_listener" "tpt_transport" {
  load_balancer_arn = aws_lb.tpt_transport.arn
  port              = "443"
  protocol          = "HTTPS"
  ssl_policy        = "ELBSecurityPolicy-2016-08"
  certificate_arn   = aws_acm_certificate.tpt_transport.arn

  default_action {
    type             = "forward"
    target_group_arn = aws_lb_target_group.tpt_transport.arn
  }
}
```

### Google Cloud Platform Deployment

#### GKE (Kubernetes) Setup

1. **Create GKE cluster:**
   ```bash
   gcloud container clusters create tpt-transport \
     --num-nodes=3 \
     --machine-type=e2-medium \
     --zone=us-central1-a
   ```

2. **Deploy with Helm:**
   ```yaml
   # values.yaml
   backend:
     image:
       repository: gcr.io/your-project/tpt-transport-backend
       tag: latest
     env:
       - name: DB_HOST
         value: your-cloud-sql-instance
       - name: REDIS_HOST
         value: your-redis-instance

   frontend:
     image:
       repository: gcr.io/your-project/tpt-transport-frontend
       tag: latest

   database:
     enabled: false  # Using Cloud SQL

   redis:
     enabled: false  # Using Memorystore
   ```

3. **Apply configuration:**
   ```bash
   helm install tpt-transport ./helm/tpt-transport
   ```

### Docker Swarm Deployment

```yaml
# Example Swarm stack file (not included in this repository; adapt before use)
version: '3.8'

services:
  backend:
    image: tpt-transport/backend:latest
    environment:
      - APP_ENV=production
      - DB_HOST=db
      - REDIS_HOST=redis
    deploy:
      replicas: 3
      restart_policy:
        condition: on-failure
      resources:
        limits:
          cpus: '1.0'
          memory: 512M
        reservations:
          cpus: '0.5'
          memory: 256M
    networks:
      - tpt-network

  frontend:
    image: tpt-transport/frontend:latest
    deploy:
      replicas: 2
      restart_policy:
        condition: on-failure
    networks:
      - tpt-network

  db:
    image: postgres:15
    environment:
      - POSTGRES_DB=tpt_transport_prod
      - POSTGRES_USER=tpt_prod_user
      - POSTGRES_PASSWORD=secure_password
    volumes:
      - postgres_data:/var/lib/postgresql/data
    deploy:
      placement:
        constraints:
          - node.role == manager
    networks:
      - tpt-network

  redis:
    image: redis:7-alpine
    volumes:
      - redis_data:/data
    deploy:
      replicas: 1
    networks:
      - tpt-network

  nginx:
    image: nginx:alpine
    ports:
      - "80:80"
      - "443:443"
    volumes:
      - ./nginx.conf:/etc/nginx/nginx.conf
      - ./ssl:/etc/ssl/certs
    depends_on:
      - backend
      - frontend
    deploy:
      replicas: 2
    networks:
      - tpt-network

networks:
  tpt-network:
    driver: overlay

volumes:
  postgres_data:
  redis_data:
```

## Monitoring and Maintenance

### Application Monitoring

#### Prometheus + Grafana Setup

1. **Install Prometheus:**
   ```bash
   sudo apt install prometheus
   sudo systemctl enable prometheus
   sudo systemctl start prometheus
   ```

2. **Configure Prometheus:**
   ```yaml
   # /etc/prometheus/prometheus.yml
   global:
     scrape_interval: 15s

   scrape_configs:
     - job_name: 'tpt-transport-backend'
       static_configs:
         - targets: ['localhost:8000']
       metrics_path: '/metrics'

     - job_name: 'nginx'
       static_configs:
         - targets: ['localhost:9113']
   ```

3. **Install Grafana:**
   ```bash
   sudo apt install grafana
   sudo systemctl enable grafana-server
   sudo systemctl start grafana-server
   ```

#### Application Metrics

```php
// Prometheus metrics in PHP
use Prometheus\CollectorRegistry;
use Prometheus\Gauge;
use Prometheus\Counter;

$registry = CollectorRegistry::getDefault();

$activeUsers = $registry->getOrRegisterGauge(
    'tpt_transport',
    'active_users',
    'Number of active users'
);

$tripCounter = $registry->getOrRegisterCounter(
    'tpt_transport',
    'trips_total',
    'Total number of trips'
);

// Update metrics
$activeUsers->set($activeUserCount);
$tripCounter->inc();
```

### Log Management

#### ELK Stack Setup

1. **Install Elasticsearch:**
   ```bash
   wget -qO - https://artifacts.elastic.co/GPG-KEY-elasticsearch | sudo apt-key add -
   echo "deb https://artifacts.elastic.co/packages/7.x/apt stable main" | sudo tee /etc/apt/sources.list.d/elastic-7.x.list
   sudo apt update
   sudo apt install elasticsearch
   sudo systemctl enable elasticsearch
   sudo systemctl start elasticsearch
   ```

2. **Install Logstash:**
   ```bash
   sudo apt install logstash
   ```

3. **Configure Logstash:**
   ```conf
   # /etc/logstash/conf.d/tpt-transport.conf
   input {
     file {
       path => "/var/log/tpt-transport/*.log"
       start_position => "beginning"
     }
   }

   filter {
     grok {
       match => { "message" => "%{TIMESTAMP_ISO8601:timestamp} %{LOGLEVEL:level} %{DATA:class} %{GREEDYDATA:message}" }
     }
   }

   output {
     elasticsearch {
       hosts => ["localhost:9200"]
       index => "tpt-transport-%{+YYYY.MM.dd}"
     }
   }
   ```

4. **Install Kibana:**
   ```bash
   sudo apt install kibana
   sudo systemctl enable kibana
   sudo systemctl start kibana
   ```

### Performance Monitoring

#### New Relic Setup

```php
// Install New Relic PHP agent
sudo apt install php-newrelic
echo "newrelic.license=your_license_key" | sudo tee -a /etc/php/8.4/fpm/conf.d/newrelic.ini
echo "newrelic.appname=TPT Transport API" | sudo tee -a /etc/php/8.4/fpm/conf.d/newrelic.ini
sudo systemctl restart php8.4-fpm
```

#### Blackfire.io Setup

```bash
# Install Blackfire PHP probe
wget -q -O - https://packages.blackfire.io/gpg.key | sudo apt-key add -
echo "deb http://packages.blackfire.io/debian any main" | sudo tee /etc/apt/sources.list.d/blackfire.list
sudo apt update
sudo apt install blackfire-php
sudo blackfire-agent -register
sudo systemctl enable blackfire-agent
sudo systemctl start blackfire-agent
```

## Backup and Recovery

### Database Backup Strategy

#### Automated PostgreSQL Backups

```bash
#!/bin/bash
# backup.sh

BACKUP_DIR="/var/backups/tpt-transport"
TIMESTAMP=$(date +"%Y%m%d_%H%M%S")
DB_NAME="tpt_transport_prod"
DB_USER="tpt_prod_user"

# Create backup directory
mkdir -p $BACKUP_DIR

# Full database backup
pg_dump -U $DB_USER -h localhost $DB_NAME > $BACKUP_DIR/full_backup_$TIMESTAMP.sql

# Compress backup
gzip $BACKUP_DIR/full_backup_$TIMESTAMP.sql

# Keep only last 7 days of backups
find $BACKUP_DIR -name "full_backup_*.sql.gz" -mtime +7 -delete

# Upload to cloud storage (optional)
# aws s3 cp $BACKUP_DIR/full_backup_$TIMESTAMP.sql.gz s3://tpt-transport-backups/
```

#### Point-in-Time Recovery

```sql
-- Create base backup
SELECT pg_start_backup('backup_label');

-- Copy data directory
cp -r /var/lib/postgresql/15/main /var/backups/tpt-transport/base_backup

-- Stop backup mode
SELECT pg_stop_backup();

-- WAL archiving setup
ALTER SYSTEM SET archive_mode = on;
ALTER SYSTEM SET archive_command = 'cp %p /var/lib/postgresql/15/archive/%f';
```

### Application Backup

#### File System Backup

```bash
#!/bin/bash
# app_backup.sh

APP_DIR="/var/www/tpt-transport"
BACKUP_DIR="/var/backups/tpt-transport"
TIMESTAMP=$(date +"%Y%m%d_%H%M%S")

# Backup application files
tar -czf $BACKUP_DIR/app_backup_$TIMESTAMP.tar.gz \
    --exclude='*.log' \
    --exclude='node_modules' \
    --exclude='.git' \
    $APP_DIR

# Backup configuration files
tar -czf $BACKUP_DIR/config_backup_$TIMESTAMP.tar.gz \
    /etc/nginx/sites-available/tpt-transport \
    $APP_DIR/backend/config/config.php
```

### Disaster Recovery

#### Recovery Procedures

1. **Database Recovery:**
   ```bash
   # Stop application
   sudo systemctl stop nginx

   # Restore database
   gunzip /var/backups/tpt-transport/full_backup_20250115_120000.sql.gz
   psql -U tpt_prod_user -d tpt_transport_prod < /var/backups/tpt-transport/full_backup_20250115_120000.sql

   # Start application
   sudo systemctl start nginx
   ```

2. **Application Recovery:**
   ```bash
   # Restore application files
   cd /var/www
   tar -xzf /var/backups/tpt-transport/app_backup_20250115_120000.tar.gz

   # Restore configuration
   tar -xzf /var/backups/tpt-transport/config_backup_20250115_120000.tar.gz

   # Restart services
   sudo systemctl reload nginx
   sudo systemctl restart php8.4-fpm
   ```

## Scaling

### Horizontal Scaling

#### Load Balancer Configuration

```nginx
# /etc/nginx/sites-available/tpt-transport
upstream backend_servers {
    least_conn;
    server 10.0.1.10:8000 weight=1;
    server 10.0.1.11:8000 weight=1;
    server 10.0.1.12:8000 weight=1;
}

server {
    listen 80;
    server_name api.tpt-transport.com;

    location / {
        proxy_pass http://backend_servers;
        proxy_set_header Host $host;
        proxy_set_header X-Real-IP $remote_addr;
        proxy_set_header X-Forwarded-For $proxy_add_x_forwarded_for;
        proxy_set_header X-Forwarded-Proto $scheme;
    }
}
```

#### Database Read Replicas

```sql
-- Create read replica
CREATE PUBLICATION tpt_transport_pub FOR ALL TABLES;
CREATE SUBSCRIPTION tpt_transport_sub
    CONNECTION 'host=primary-db port=5432 user=replica_user dbname=tpt_transport_prod'
    PUBLICATION tpt_transport_pub;
```

#### Redis Cluster Setup

```redis
# redis.conf for cluster
cluster-enabled yes
cluster-config-file nodes.conf
cluster-node-timeout 5000
appendonly yes
```

### Vertical Scaling

#### Database Optimization

```sql
-- Partition large tables
CREATE TABLE trips_y2025m01 PARTITION OF trips
    FOR VALUES FROM ('2025-01-01') TO ('2025-02-01');

-- Add indexes for performance
CREATE INDEX CONCURRENTLY idx_trips_user_created ON trips(user_id, created_at DESC);
CREATE INDEX CONCURRENTLY idx_trips_status_location ON trips(status, start_location);

-- Optimize queries
EXPLAIN (ANALYZE, BUFFERS)
SELECT * FROM trips
WHERE user_id = $1 AND created_at >= $2
ORDER BY created_at DESC
LIMIT 20;
```

#### Caching Strategy

```php
// Multi-level caching
$cacheKey = "user:{$userId}:trips:{$page}";

$userTrips = Cache::tags(['user', 'trips'])
    ->remember($cacheKey, 300, function () use ($userId, $page) {
        return Trip::where('user_id', $userId)
            ->orderBy('created_at', 'desc')
            ->paginate(20, ['*'], 'page', $page);
    });
```

### Auto Scaling

#### AWS Auto Scaling

```hcl
resource "aws_autoscaling_group" "tpt_transport" {
  name                 = "tpt-transport-asg"
  min_size             = 2
  max_size             = 10
  desired_capacity     = 3
  vpc_zone_identifier  = aws_subnet.private.*.id
  target_group_arns    = [aws_lb_target_group.tpt_transport.arn]

  launch_template {
    id      = aws_launch_template.tpt_transport.id
    version = "$Latest"
  }

  tag {
    key                 = "Name"
    value               = "TPT Transport Backend"
    propagate_at_launch = true
  }
}

resource "aws_autoscaling_policy" "cpu_scaling" {
  name                   = "cpu-scaling"
  autoscaling_group_name = aws_autoscaling_group.tpt_transport.name
  policy_type           = "TargetTrackingScaling"

  target_tracking_configuration {
    predefined_metric_specification {
      predefined_metric_type = "ASGAverageCPUUtilization"
    }
    target_value = 70.0
  }
}
```

## Security Hardening

### Server Security

#### SSH Hardening

```bash
# /etc/ssh/sshd_config
PermitRootLogin no
PasswordAuthentication no
PubkeyAuthentication yes
PermitEmptyPasswords no
ChallengeResponseAuthentication no
UsePAM yes
X11Forwarding no
PrintMotd no
AcceptEnv LANG LC_*
Subsystem sftp /usr/lib/openssh/sftp-server
```

#### Firewall Configuration

```bash
# UFW rules
sudo ufw default deny incoming
sudo ufw default allow outgoing
sudo ufw allow ssh
sudo ufw allow 80
sudo ufw allow 443
sudo ufw --force enable

# Advanced iptables rules
sudo iptables -A INPUT -p tcp --dport 22 -m conntrack --ctstate NEW,ESTABLISHED -j ACCEPT
sudo iptables -A OUTPUT -p tcp --sport 22 -m conntrack --ctstate ESTABLISHED -j ACCEPT
```

### Application Security

#### Security Headers

```nginx
# /etc/nginx/sites-available/tpt-transport
add_header X-Frame-Options "SAMEORIGIN" always;
add_header X-XSS-Protection "1; mode=block" always;
add_header X-Content-Type-Options "nosniff" always;
add_header Referrer-Policy "strict-origin-when-cross-origin" always;
add_header Content-Security-Policy "default-src 'self'; script-src 'self' 'unsafe-inline'; style-src 'self' 'unsafe-inline';" always;
add_header Strict-Transport-Security "max-age=31536000; includeSubDomains; preload" always;
```

#### Rate Limiting

```nginx
# Rate limiting configuration
limit_req_zone $binary_remote_addr zone=api:10m rate=10r/s;
limit_req_zone $binary_remote_addr zone=auth:10m rate=5r/m;

server {
    location /api/ {
        limit_req zone=api burst=20 nodelay;
        # API endpoints
    }

    location /auth/ {
        limit_req zone=auth burst=5 nodelay;
        # Authentication endpoints
    }
}
```

### Database Security

#### PostgreSQL Security

```sql
-- Create restricted user
CREATE USER tpt_app_user WITH PASSWORD 'secure_password';
GRANT CONNECT ON DATABASE tpt_transport_prod TO tpt_app_user;
GRANT USAGE ON SCHEMA public TO tpt_app_user;
GRANT SELECT, INSERT, UPDATE, DELETE ON ALL TABLES IN SCHEMA public TO tpt_app_user;
GRANT USAGE, SELECT ON ALL SEQUENCES IN SCHEMA public TO tpt_app_user;

-- Row Level Security (RLS)
ALTER TABLE users ENABLE ROW LEVEL SECURITY;
CREATE POLICY user_own_data ON users FOR ALL USING (user_id = current_user_id());

-- Audit logging
CREATE EXTENSION pgaudit;
ALTER SYSTEM SET pgaudit.log = 'ddl,role,read,write';
```

### Monitoring Security

#### Intrusion Detection

```bash
# Install and configure OSSEC
sudo apt install ossec-hids
sudo /var/ossec/bin/ossec-control start

# Configure OSSEC
# /var/ossec/etc/ossec.conf
<ossec_config>
    <global>
        <email_notification>yes</email_notification>
        <email_to>security@tpt-transport.com</email_to>
    </global>

    <rules>
        <include>rules_config.xml</include>
        <include>pam_rules.xml</include>
        <include>sshd_rules.xml</include>
    </rules>
</ossec_config>
```

#### Log Analysis

```bash
# Install and configure Logwatch
sudo apt install logwatch
sudo cp /usr/share/logwatch/default.conf/logwatch.conf /etc/logwatch/conf/

# Configure Logwatch
# /etc/logwatch/conf/logwatch.conf
Detail = High
Service = All
Format = html
Output = mail
MailTo = security@tpt-transport.com
```

### Compliance

#### GDPR Compliance

```php
// Data anonymization
$userData = User::find($userId);
$anonymizedData = [
    'user_id' => hash('sha256', $userData->id . 'salt'),
    'location' => $this->anonymizeLocation($userData->location),
    'trip_count' => $userData->trips()->count(),
    'last_active' => $userData->last_active->format('Y-m'),
];

// Data export
public function exportUserData($userId) {
    $user = User::with(['trips', 'payments', 'groups'])->find($userId);

    return [
        'personal_data' => $user->only(['name', 'email', 'phone', 'created_at']),
        'trips' => $user->trips->map(function ($trip) {
            return $trip->only(['id', 'start_location', 'end_location', 'fare', 'created_at']);
        }),
        'payments' => $user->payments->map(function ($payment) {
            return $payment->only(['amount', 'currency', 'status', 'created_at']);
        }),
        'export_date' => now(),
    ];
}
```

#### PCI DSS Compliance

```php
// Secure payment processing
public function processPayment($paymentData) {
    // Validate payment data
    $validator = Validator::make($paymentData, [
        'card_number' => 'required|string|size:16',
        'expiry_month' => 'required|integer|between:1,12',
        'expiry_year' => 'required|integer|min:' . date('Y'),
        'cvv' => 'required|string|size:3',
        'amount' => 'required|numeric|min:0.01|max:1000',
    ]);

    if ($validator->fails()) {
        throw new ValidationException($validator);
    }

    // Tokenize card data (never store raw card numbers)
    $token = $this->paymentGateway->tokenize([
        'number' => $paymentData['card_number'],
        'exp_month' => $paymentData['expiry_month'],
        'exp_year' => $paymentData['expiry_year'],
        'cvc' => $paymentData['cvv'],
    ]);

    // Process payment with token
    return $this->paymentGateway->charge([
        'amount' => $paymentData['amount'],
        'currency' => 'usd',
        'source' => $token,
        'description' => 'TPT Transport payment',
    ]);
}
```

---

This deployment guide provides comprehensive instructions for deploying TPT Transport across different environments. For specific cloud provider configurations or additional deployment scenarios, please refer to the [Developer Guide](DEVELOPER_GUIDE.md) or contact our DevOps team.

*Last updated: January 15, 2025*
