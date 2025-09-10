#!/bin/bash

# TPT Transport ELK Stack Setup Script
# This script sets up Elasticsearch, Logstash, and Kibana for monitoring and logging

set -e

# Colors for output
RED='\033[0;31m'
GREEN='\033[0;32m'
YELLOW='\033[1;33m'
BLUE='\033[0;34m'
NC='\033[0m' # No Color

# Configuration variables
PROJECT_NAME="tpt-transport"
ELK_VERSION="8.11.0"
ES_HEAP_SIZE="2g"
LS_HEAP_SIZE="1g"
DOMAIN_NAME=${DOMAIN_NAME:-"transport.yourdomain.com"}
KIBANA_USERNAME=${KIBANA_USERNAME:-"kibana_admin"}
ELASTIC_PASSWORD=${ELASTIC_PASSWORD:-"changeme123!"}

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

print_status "Starting TPT Transport ELK Stack setup..."

# Install Java (required for Elasticsearch)
print_status "Installing Java..."
sudo apt update
sudo apt install -y openjdk-11-jdk
print_success "Java installed"

# Install Elasticsearch
print_status "Installing Elasticsearch..."
wget -qO - https://artifacts.elastic.co/GPG-KEY-elasticsearch | sudo apt-key add -
echo "deb https://artifacts.elastic.co/packages/8.x/apt stable main" | sudo tee /etc/apt/sources.list.d/elastic-8.x.list
sudo apt update
sudo apt install -y elasticsearch=$ELK_VERSION

# Configure Elasticsearch
print_status "Configuring Elasticsearch..."
sudo tee /etc/elasticsearch/elasticsearch.yml > /dev/null <<EOF
# Elasticsearch Configuration
path.data: /var/lib/elasticsearch
path.logs: /var/log/elasticsearch
network.host: 127.0.0.1
http.port: 9200
discovery.type: single-node
xpack.security.enabled: true
xpack.security.http.ssl.enabled: false
xpack.security.transport.ssl.enabled: false
xpack.monitoring.collection.enabled: true
EOF

# Set JVM options
sudo tee /etc/elasticsearch/jvm.options.d/heap.options > /dev/null <<EOF
-Xms$ES_HEAP_SIZE
-Xmx$ES_HEAP_SIZE
EOF

# Start Elasticsearch
sudo systemctl daemon-reload
sudo systemctl enable elasticsearch
sudo systemctl start elasticsearch

# Wait for Elasticsearch to start
print_status "Waiting for Elasticsearch to start..."
sleep 30

# Set Elasticsearch password
print_status "Setting Elasticsearch password..."
curl -X POST "localhost:9200/_security/user/elastic/_password" \
     -H "Content-Type: application/json" \
     -d "{\"password\":\"$ELASTIC_PASSWORD\"}" \
     -u "elastic:elastic" 2>/dev/null || true

print_success "Elasticsearch configured"

# Install Kibana
print_status "Installing Kibana..."
sudo apt install -y kibana=$ELK_VERSION

# Configure Kibana
print_status "Configuring Kibana..."
sudo tee /etc/kibana/kibana.yml > /dev/null <<EOF
# Kibana Configuration
server.port: 5601
server.host: "127.0.0.1"
server.name: "TPT Transport Kibana"
elasticsearch.hosts: ["http://localhost:9200"]
elasticsearch.username: "kibana_system"
elasticsearch.password: "$ELASTIC_PASSWORD"
kibana.index: ".kibana"
xpack.monitoring.ui.container.elasticsearch.enabled: true
xpack.security.enabled: true
EOF

# Set up Kibana user
curl -X POST "localhost:9200/_security/user/$KIBANA_USERNAME" \
     -H "Content-Type: application/json" \
     -d "{
       \"password\": \"$ELASTIC_PASSWORD\",
       \"roles\": [\"kibana_admin\", \"monitoring_user\"],
       \"full_name\": \"Kibana Administrator\"
     }" \
     -u "elastic:$ELASTIC_PASSWORD" 2>/dev/null || true

# Start Kibana
sudo systemctl enable kibana
sudo systemctl start kibana

print_success "Kibana configured"

# Install Logstash
print_status "Installing Logstash..."
sudo apt install -y logstash=$ELK_VERSION

# Create Logstash configuration for TPT Transport
print_status "Configuring Logstash..."

# Create Logstash pipeline for application logs
sudo tee /etc/logstash/conf.d/tpt-transport.conf > /dev/null <<EOF
# TPT Transport Logstash Pipeline
input {
  file {
    path => "/var/log/tpt-transport/*.log"
    start_position => "beginning"
    sincedb_path => "/var/lib/logstash/sincedb"
    type => "tpt_app"
  }

  file {
    path => "/var/log/nginx/access.log"
    start_position => "beginning"
    sincedb_path => "/var/lib/logstash/nginx_sincedb"
    type => "nginx_access"
  }

  file {
    path => "/var/log/nginx/error.log"
    start_position => "beginning"
    sincedb_path => "/var/lib/logstash/nginx_error_sincedb"
    type => "nginx_error"
  }

  file {
    path => "/var/log/php/error.log"
    start_position => "beginning"
    sincedb_path => "/var/lib/logstash/php_sincedb"
    type => "php_error"
  }

  beats {
    port => 5044
    type => "beats"
  }
}

filter {
  if [type] == "tpt_app" {
    grok {
      match => { "message" => "%{TIMESTAMP_ISO8601:timestamp} - %{WORD:level} - %{DATA:class}: %{GREEDYDATA:message}" }
      overwrite => ["message"]
    }

    date {
      match => ["timestamp", "ISO8601"]
      target => "@timestamp"
    }

    mutate {
      remove_field => ["timestamp"]
    }
  }

  if [type] == "nginx_access" {
    grok {
      match => { "message" => "%{IPORHOST:clientip} - %{DATA:user} \[%{HTTPDATE:timestamp}\] \"%{WORD:method} %{DATA:request} HTTP/%{NUMBER:httpversion}\" %{NUMBER:response} %{NUMBER:bytes} \"%{DATA:referrer}\" \"%{DATA:agent}\" \"%{DATA:x_forwarded_for}\"" }
      overwrite => ["message"]
    }

    date {
      match => ["timestamp", "dd/MMM/YYYY:H:m:s Z"]
      target => "@timestamp"
    }

    geoip {
      source => "clientip"
      target => "geoip"
    }

    useragent {
      source => "agent"
      target => "useragent"
    }

    mutate {
      convert => { "response" => "integer" }
      convert => { "bytes" => "integer" }
    }
  }

  if [type] == "nginx_error" {
    grok {
      match => { "message" => "%{DATA:timestamp} \[%{DATA:severity}\] %{NUMBER:pid}#%{NUMBER:tid}: \*%{NUMBER:connection} %{GREEDYDATA:message}" }
      overwrite => ["message"]
    }
  }

  if [type] == "php_error" {
    grok {
      match => { "message" => "\[%{DATA:timestamp}\] %{DATA:severity}: %{GREEDYDATA:message}" }
      overwrite => ["message"]
    }
  }

  mutate {
    add_field => {
      "service" => "tpt-transport"
      "environment" => "production"
    }
  }
}

output {
  if [type] == "tpt_app" {
    elasticsearch {
      hosts => ["localhost:9200"]
      index => "tpt-app-%{+YYYY.MM.dd}"
      user => "elastic"
      password => "$ELASTIC_PASSWORD"
    }
  }

  if [type] == "nginx_access" {
    elasticsearch {
      hosts => ["localhost:9200"]
      index => "tpt-nginx-access-%{+YYYY.MM.dd}"
      user => "elastic"
      password => "$ELASTIC_PASSWORD"
    }
  }

  if [type] == "nginx_error" or [type] == "php_error" {
    elasticsearch {
      hosts => ["localhost:9200"]
      index => "tpt-errors-%{+YYYY.MM.dd}"
      user => "elastic"
      password => "$ELASTIC_PASSWORD"
    }
  }

  if [type] == "beats" {
    elasticsearch {
      hosts => ["localhost:9200"]
      index => "tpt-beats-%{+YYYY.MM.dd}"
      user => "elastic"
      password => "$ELASTIC_PASSWORD"
    }
  }
}
EOF

# Set Logstash heap size
sudo tee /etc/logstash/jvm.options > /dev/null <<EOF
-Xms$LS_HEAP_SIZE
-Xmx$LS_HEAP_SIZE
EOF

# Start Logstash
sudo systemctl enable logstash
sudo systemctl start logstash

print_success "Logstash configured"

# Install Filebeat for log shipping
print_status "Installing Filebeat..."
sudo apt install -y filebeat=$ELK_VERSION

# Configure Filebeat
print_status "Configuring Filebeat..."
sudo tee /etc/filebeat/filebeat.yml > /dev/null <<EOF
# Filebeat Configuration
filebeat.inputs:
- type: log
  enabled: true
  paths:
    - /var/log/tpt-transport/*.log
  fields:
    service: tpt-transport
    type: app

- type: log
  enabled: true
  paths:
    - /var/log/nginx/access.log
  fields:
    service: nginx
    type: access

- type: log
  enabled: true
  paths:
    - /var/log/nginx/error.log
  fields:
    service: nginx
    type: error

- type: log
  enabled: true
  paths:
    - /var/log/php/error.log
  fields:
    service: php
    type: error

filebeat.config.modules:
  path: \${path.config}/modules.d/*.yml
  reload.enabled: false

setup.template.settings:
  index.number_of_shards: 1

setup.kibana:
  host: "localhost:5601"
  username: "$KIBANA_USERNAME"
  password: "$ELASTIC_PASSWORD"

output.elasticsearch:
  hosts: ["localhost:9200"]
  username: "elastic"
  password: "$ELASTIC_PASSWORD"

processors:
  - add_host_metadata:
      when.not.contains.tags: forwarded
  - add_cloud_metadata: ~
  - add_docker_metadata: ~
  - add_kubernetes_metadata: ~
EOF

# Enable Filebeat system module
sudo filebeat modules enable system nginx

# Start Filebeat
sudo systemctl enable filebeat
sudo systemctl start filebeat

print_success "Filebeat configured"

# Install Metricbeat for system monitoring
print_status "Installing Metricbeat..."
sudo apt install -y metricbeat=$ELK_VERSION

# Configure Metricbeat
print_status "Configuring Metricbeat..."
sudo tee /etc/metricbeat/metricbeat.yml > /dev/null <<EOF
# Metricbeat Configuration
metricbeat.config.modules:
  path: \${path.config}/modules.d/*.yml
  reload.enabled: false

metricbeat.modules:
- module: system
  metricsets:
    - cpu
    - load
    - memory
    - network
    - process
    - process_summary
    - socket_summary
    - entropy
    - core
    - diskio
    - socket
    - service
  enabled: true
  period: 10s
  processes: ['.*']
  cpu.metrics: [percentages, normalized_percentages]

- module: nginx
  metricsets: ["stubstatus"]
  enabled: true
  period: 10s
  hosts: ["http://127.0.0.1:80/server-status"]
  server_status_path: "/server-status"

setup.template.settings:
  index.number_of_shards: 1

setup.kibana:
  host: "localhost:5601"
  username: "$KIBANA_USERNAME"
  password: "$ELASTIC_PASSWORD"

output.elasticsearch:
  hosts: ["localhost:9200"]
  username: "elastic"
  password: "$ELASTIC_PASSWORD"
EOF

# Enable Metricbeat modules
sudo metricbeat modules enable system nginx

# Configure Nginx status page for monitoring
sudo tee /etc/nginx/sites-available/status > /dev/null <<EOF
server {
    listen 127.0.0.1:80;
    server_name localhost;

    location /server-status {
        stub_status on;
        access_log off;
        allow 127.0.0.1;
        deny all;
    }
}
EOF

sudo ln -sf /etc/nginx/sites-available/status /etc/nginx/sites-enabled/
sudo systemctl reload nginx

# Start Metricbeat
sudo systemctl enable metricbeat
sudo systemctl start metricbeat

print_success "Metricbeat configured"

# Create log directories and set permissions
print_status "Setting up log directories..."
sudo mkdir -p /var/log/tpt-transport
sudo chown -R www-data:www-data /var/log/tpt-transport
sudo chmod -R 755 /var/log/tpt-transport

# Create logrotate configuration for TPT Transport logs
print_status "Configuring log rotation..."
sudo tee /etc/logrotate.d/tpt-transport > /dev/null <<EOF
/var/log/tpt-transport/*.log {
    daily
    missingok
    rotate 30
    compress
    delaycompress
    notifempty
    create 644 www-data www-data
    postrotate
        systemctl reload logstash
    endscript
}
EOF

print_success "Log rotation configured"

# Create monitoring dashboard setup script
print_status "Creating Kibana dashboard setup script..."
cat > setup-kibana-dashboards.sh << 'EOF'
#!/bin/bash
# Kibana Dashboard Setup Script

set -e

KIBANA_URL="http://localhost:5601"
ELASTIC_USER="elastic"
ELASTIC_PASS="$ELASTIC_PASSWORD"

# Colors
RED='\033[0;31m'
GREEN='\033[0;32m'
YELLOW='\033[1;33m'
BLUE='\033[0;34m'
NC='\033[0m'

print_status() {
    echo -e "${BLUE}[INFO]${NC} $1"
}

print_success() {
    echo -e "${GREEN}[SUCCESS]${NC} $1"
}

# Wait for Kibana to be ready
print_status "Waiting for Kibana to be ready..."
until curl -s "$KIBANA_URL/api/status" > /dev/null; do
    sleep 5
done

print_success "Kibana is ready"

# Create index patterns
print_status "Creating index patterns..."

# TPT Application logs
curl -X POST "$KIBANA_URL/api/saved_objects/index-pattern/tpt-app-logs" \
     -H "Content-Type: application/json" \
     -H "kbn-xsrf: true" \
     -u "$ELASTIC_USER:$ELASTIC_PASS" \
     -d '{
       "attributes": {
         "title": "tpt-app-*",
         "timeFieldName": "@timestamp"
       }
     }'

# Nginx access logs
curl -X POST "$KIBANA_URL/api/saved_objects/index-pattern/nginx-access-logs" \
     -H "Content-Type: application/json" \
     -H "kbn-xsrf: true" \
     -u "$ELASTIC_USER:$ELASTIC_PASS" \
     -d '{
       "attributes": {
         "title": "tpt-nginx-access-*",
         "timeFieldName": "@timestamp"
       }
     }'

# Error logs
curl -X POST "$KIBANA_URL/api/saved_objects/index-pattern/error-logs" \
     -H "Content-Type: application/json" \
     -H "kbn-xsrf: true" \
     -u "$ELASTIC_USER:$ELASTIC_PASS" \
     -d '{
       "attributes": {
         "title": "tpt-errors-*",
         "timeFieldName": "@timestamp"
       }
     }'

# System metrics
curl -X POST "$KIBANA_URL/api/saved_objects/index-pattern/system-metrics" \
     -H "Content-Type: application/json" \
     -H "kbn-xsrf: true" \
     -u "$ELASTIC_USER:$ELASTIC_PASS" \
     -d '{
       "attributes": {
         "title": "metricbeat-*",
         "timeFieldName": "@timestamp"
       }
     }'

print_success "Index patterns created"

# Create sample dashboard
print_status "Creating sample dashboard..."

DASHBOARD_CONFIG='{
  "attributes": {
    "title": "TPT Transport Overview",
    "description": "Overview dashboard for TPT Transport application",
    "panelsJSON": "[{\"version\":\"8.11.0\",\"type\":\"visualization\",\"id\":\"tpt-requests-over-time\",\"embeddableConfig\":{},\"panelIndex\":\"1\",\"gridData\":{\"x\":0,\"y\":0,\"w\":24,\"h\":8,\"i\":\"1\"}},{\"version\":\"8.11.0\",\"type\":\"visualization\",\"id\":\"tpt-errors-by-type\",\"embeddableConfig\":{},\"panelIndex\":\"2\",\"gridData\":{\"x\":0,\"y\":8,\"w\":12,\"h\":8,\"i\":\"2\"}},{\"version\":\"8.11.0\",\"type\":\"visualization\",\"id\":\"tpt-system-cpu\",\"embeddableConfig\":{},\"panelIndex\":\"3\",\"gridData\":{\"x\":12,\"y\":8,\"w\":12,\"h\":8,\"i\":\"3\"}}]",
    "optionsJSON": "{\"useMargins\":true}",
    "version":1,
    "kibanaSavedObjectMeta": {
      "searchSourceJSON": "{\"query\":{\"query\":\"\",\"language\":\"kuery\"},\"filter\":[]}"
    }
  }
}'

curl -X POST "$KIBANA_URL/api/saved_objects/dashboard/tpt-overview" \
     -H "Content-Type: application/json" \
     -H "kbn-xsrf: true" \
     -u "$ELASTIC_USER:$ELASTIC_PASS" \
     -d "$DASHBOARD_CONFIG"

print_success "Sample dashboard created"

print_success "Kibana dashboard setup completed!"
EOF

chmod +x setup-kibana-dashboards.sh
print_success "Kibana dashboard setup script created"

# Create ELK monitoring script
print_status "Creating ELK monitoring script..."
cat > monitor-elk.sh << 'EOF'
#!/bin/bash
# ELK Stack Monitoring Script

LOG_FILE="/var/log/tpt-transport/elk-monitor.log"
TIMESTAMP=$(date '+%Y-%m-%d %H:%M:%S')

# Colors
RED='\033[0;31m'
GREEN='\033[0;32m'
YELLOW='\033[1;33m'
BLUE='\033[0;34m'
NC='\033[0m'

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

echo "$TIMESTAMP - Starting ELK monitoring" >> $LOG_FILE

# Check Elasticsearch health
print_status "Checking Elasticsearch health..."
ES_HEALTH=$(curl -s -u elastic:$ELASTIC_PASSWORD http://localhost:9200/_cluster/health | jq -r '.status')
if [ "$ES_HEALTH" = "green" ] || [ "$ES_HEALTH" = "yellow" ]; then
    echo "Elasticsearch Status: $ES_HEALTH" >> $LOG_FILE
else
    echo "Elasticsearch Status: $ES_HEALTH (WARNING)" >> $LOG_FILE
    print_warning "Elasticsearch health: $ES_HEALTH"
fi

# Check Kibana status
print_status "Checking Kibana status..."
KIBANA_STATUS=$(curl -s http://localhost:5601/api/status | jq -r '.status.overall.state')
if [ "$KIBANA_STATUS" = "green" ]; then
    echo "Kibana Status: $KIBANA_STATUS" >> $LOG_FILE
else
    echo "Kibana Status: $KIBANA_STATUS (WARNING)" >> $LOG_FILE
    print_warning "Kibana status: $KIBANA_STATUS"
fi

# Check Logstash status
print_status "Checking Logstash status..."
if systemctl is-active --quiet logstash; then
    echo "Logstash Status: running" >> $LOG_FILE
else
    echo "Logstash Status: stopped (WARNING)" >> $LOG_FILE
    print_warning "Logstash is not running"
fi

# Check disk usage for Elasticsearch
print_status "Checking Elasticsearch disk usage..."
ES_DISK=$(curl -s -u elastic:$ELASTIC_PASSWORD http://localhost:9200/_cluster/stats | jq -r '.nodes.fs.total_in_bytes')
ES_DISK_FREE=$(curl -s -u elastic:$ELASTIC_PASSWORD http://localhost:9200/_cluster/stats | jq -r '.nodes.fs.free_in_bytes')
ES_DISK_USAGE=$(( (ES_DISK - ES_DISK_FREE) * 100 / ES_DISK ))

if [ $ES_DISK_USAGE -gt 85 ]; then
    echo "Elasticsearch Disk Usage: ${ES_DISK_USAGE}% (CRITICAL)" >> $LOG_FILE
    print_error "Elasticsearch disk usage is ${ES_DISK_USAGE}%"
elif [ $ES_DISK_USAGE -gt 70 ]; then
    echo "Elasticsearch Disk Usage: ${ES_DISK_USAGE}% (WARNING)" >> $LOG_FILE
    print_warning "Elasticsearch disk usage is ${ES_DISK_USAGE}%"
else
    echo "Elasticsearch Disk Usage: ${ES_DISK_USAGE}%" >> $LOG_FILE
fi

# Check index count
print_status "Checking index count..."
INDEX_COUNT=$(curl -s -u elastic:$ELASTIC_PASSWORD http://localhost:9200/_cat/indices | wc -l)
echo "Total Indices: $INDEX_COUNT" >> $LOG_FILE

# Check recent log ingestion
print_status "Checking recent log ingestion..."
RECENT_LOGS=$(curl -s -u elastic:$ELASTIC_PASSWORD "http://localhost:9200/_cat/count/tpt-*" | awk '{sum += $3} END {print sum}')
echo "Recent Logs Ingested: $RECENT_LOGS" >> $LOG_FILE

echo "$TIMESTAMP - ELK monitoring completed" >> $LOG_FILE
echo "" >> $LOG_FILE

print_success "ELK monitoring completed"
EOF

chmod +x monitor-elk.sh
print_success "ELK monitoring script created"

# Create alert configuration
print_status "Creating alert configuration..."
cat > elk-alerts.yml << 'EOF'
# ELK Stack Alert Configuration

alerts:
  - name: "High CPU Usage"
    condition: "system.cpu.total.pct > 0.8"
    severity: "warning"
    message: "CPU usage is above 80%"
    actions:
      - type: "email"
        to: "admin@transport.yourdomain.com"

  - name: "High Memory Usage"
    condition: "system.memory.actual.used.pct > 0.9"
    severity: "critical"
    message: "Memory usage is above 90%"
    actions:
      - type: "email"
        to: "admin@transport.yourdomain.com"

  - name: "Elasticsearch Disk Usage"
    condition: "elasticsearch.fs.total.free_in_bytes / elasticsearch.fs.total.total_in_bytes < 0.15"
    severity: "critical"
    message: "Elasticsearch disk usage is above 85%"
    actions:
      - type: "email"
        to: "admin@transport.yourdomain.com"

  - name: "Application Errors"
    condition: "count() > 10"
    timeframe: "5m"
    severity: "warning"
    message: "High number of application errors detected"
    actions:
      - type: "webhook"
        url: "https://hooks.slack.com/services/YOUR/SLACK/WEBHOOK"

  - name: "Nginx 5xx Errors"
    condition: "nginx.access.response >= 500"
    severity: "critical"
    message: "Nginx is returning 5xx errors"
    actions:
      - type: "email"
        to: "admin@transport.yourdomain.com"
EOF

print_success "Alert configuration created"

# Create cleanup script for old indices
print_status "Creating index cleanup script..."
cat > cleanup-elk-indices.sh << 'EOF'
#!/bin/bash
# ELK Index Cleanup Script

set -e

# Configuration
RETENTION_DAYS=30
ELASTIC_USER="elastic"
ELASTIC_PASS="$ELASTIC_PASSWORD"

# Colors
RED='\033[0;31m'
GREEN='\033[0;32m'
YELLOW='\033[1;33m'
BLUE='\033[0;34m'
NC='\033[0m'

print_status() {
    echo -e "${BLUE}[INFO]${NC} $1"
}

print_success() {
    echo -e "${GREEN}[SUCCESS]${NC} $1"
}

print_warning() {
    echo -e "${YELLOW}[WARNING]${NC} $1"
}

# Calculate cutoff date
CUTOFF_DATE=$(date -d "$RETENTION_DAYS days ago" +%Y.%m.%d)

print_status "Cleaning up indices older than $CUTOFF_DATE..."

# Get list of indices to delete
INDICES_TO_DELETE=$(curl -s -u $ELASTIC_USER:$ELASTIC_PASS "http://localhost:9200/_cat/indices" | \
    grep -E "(tpt-|metricbeat-|filebeat-)" | \
    awk '{print $3}' | \
    while read index; do
        # Extract date from index name
        if [[ $index =~ ([0-9]{4}\.[0-9]{2}\.[0-9]{2})$ ]]; then
            index_date="${BASH_REMATCH[1]}"
            if [[ "$index_date" < "$CUTOFF_DATE" ]]; then
                echo "$index"
            fi
        fi
    done)

if [ -z "$INDICES_TO_DELETE" ]; then
    print_success "No old indices to delete"
    exit 0
fi

print_warning "Indices to delete:"
echo "$INDICES_TO_DELETE"

# Delete old indices
for index in $INDICES_TO_DELETE; do
    print_status "Deleting index: $index"
    curl -X DELETE -u $ELASTIC_USER:$ELASTIC_PASS "http://localhost:9200/$index"
done

print_success "Index cleanup completed"

# Optimize remaining indices
print_status "Optimizing remaining indices..."
curl -X POST -u $ELASTIC_USER:$ELASTIC_PASS "http://localhost:9200/_forcemerge?max_num_segments=1"

print_success "Index optimization completed"
EOF

chmod +x cleanup-elk-indices.sh
print_success "Index cleanup script created"

# Set up automated tasks
print_status "Setting up automated tasks..."
sudo tee /etc/cron.d/elk-maintenance > /dev/null <<EOF
# ELK Stack Maintenance Tasks

# ELK monitoring every 5 minutes
*/5 * * * * root /var/www/$PROJECT_NAME/monitor-elk.sh

# Index cleanup daily at 2 AM
0 2 * * * root /var/www/$PROJECT_NAME/cleanup-elk-indices.sh

# Logstash pipeline reload daily at 3 AM
0 3 * * * root systemctl reload logstash
EOF

sudo chmod 644 /etc/cron.d/elk-maintenance
print_success "Automated tasks configured"

# Create documentation
print_status "Creating ELK documentation..."
cat > ELK-README.md << 'EOF'
# TPT Transport ELK Stack Setup

This directory contains the ELK (Elasticsearch, Logstash, Kibana) stack configuration for monitoring and logging.

## Components

### Elasticsearch
- **Port**: 9200
- **Purpose**: Search and analytics engine
- **Data**: Application logs, metrics, and analytics data

### Logstash
- **Port**: 9600 (API), 5044 (Beats)
- **Purpose**: Log processing and ingestion
- **Pipelines**: TPT application logs, Nginx logs, PHP logs

### Kibana
- **Port**: 5601
- **Purpose**: Visualization and dashboard interface
- **URL**: http://localhost:5601

### Filebeat
- **Purpose**: Log shipping from servers to Logstash
- **Monitors**: Application logs, Nginx logs, system logs

### Metricbeat
- **Purpose**: System and service metrics collection
- **Monitors**: CPU, memory, disk, network, processes

## Access Information

- **Kibana URL**: http://localhost:5601
- **Username**: kibana_admin
- **Password**: (set during installation)
- **Elasticsearch**: http://localhost:9200
- **Username**: elastic
- **Password**: (set during installation)

## Index Patterns

- `tpt-app-*`: Application logs
- `tpt-nginx-access-*`: Nginx access logs
- `tpt-errors-*`: Error logs (Nginx, PHP)
- `metricbeat-*`: System metrics
- `filebeat-*`: Filebeat logs

## Monitoring Scripts

### `monitor-elk.sh`
- Monitors ELK stack health
- Checks disk usage and performance
- Logs status to `/var/log/tpt-transport/elk-monitor.log`

### `cleanup-elk-indices.sh`
- Removes indices older than 30 days
- Optimizes remaining indices
- Runs daily at 2 AM

### `setup-kibana-dashboards.sh`
- Creates index patterns
- Sets up sample dashboards
- Run after ELK setup

## Log Files

- **Application**: `/var/log/tpt-transport/*.log`
- **Nginx**: `/var/log/nginx/`
- **PHP**: `/var/log/php/error.log`
- **Elasticsearch**: `/var/log/elasticsearch/`
- **Logstash**: `/var/log/logstash/`
- **Kibana**: `/var/log/kibana/`

## Configuration Files

- **Elasticsearch**: `/etc/elasticsearch/elasticsearch.yml`
- **Kibana**: `/etc/kibana/kibana.yml`
- **Logstash**: `/etc/logstash/conf.d/tpt-transport.conf`
- **Filebeat**: `/etc/filebeat/filebeat.yml`
- **Metricbeat**: `/etc/metricbeat/metricbeat.yml`

## Security

- Elasticsearch security enabled
- Authentication required for all access
- SSL/TLS disabled for local access (enable in production)
- Firewall rules restrict access to localhost

## Maintenance

### Daily Tasks (Automated)
- Index cleanup (2 AM)
- Logstash pipeline reload (3 AM)
- System monitoring (every 5 minutes)

### Manual Tasks
- Monitor disk usage
- Review error logs
- Update dashboards as needed
- Backup configurations

## Troubleshooting

### Common Issues

1. **Elasticsearch won't start**
   - Check Java installation: `java -version`
   - Check heap size settings
   - Review logs: `journalctl -u elasticsearch`

2. **Kibana can't connect to Elasticsearch**
   - Verify Elasticsearch is running
   - Check credentials in kibana.yml
   - Review Kibana logs

3. **Logstash pipeline errors**
   - Check pipeline configuration syntax
   - Verify file permissions
   - Review Logstash logs

4. **High disk usage**
   - Run cleanup script manually
   - Increase retention period if needed
   - Add more storage space

### Useful Commands

```bash
# Check service status
sudo systemctl status elasticsearch
sudo systemctl status kibana
sudo systemctl status logstash

# View logs
sudo journalctl -u elasticsearch -f
sudo journalctl -u kibana -f
sudo journalctl -u logstash -f

# Elasticsearch cluster health
curl -u elastic:$PASSWORD http://localhost:9200/_cluster/health?pretty

# List indices
curl -u elastic:$PASSWORD http://localhost:9200/_cat/indices

# Restart services
sudo systemctl restart elasticsearch
sudo systemctl restart kibana
sudo systemctl restart logstash
```

## Integration with Application

Update your PHP application to send logs to the ELK stack:

```php
use Monolog\Handler\ElasticsearchHandler;
use Monolog\Processor\MemoryUsageProcessor;

// Configure Elasticsearch handler
$esHandler = new ElasticsearchHandler($elasticsearchClient, [
    'index' => 'tpt-app-' . date('Y.m.d'),
    'type' => 'app_log'
]);

$logger = new Logger('tpt-transport');
$logger->pushHandler($esHandler);
$logger->pushProcessor(new MemoryUsageProcessor());
```

## Performance Tuning

### Elasticsearch
- Set appropriate heap size (50% of available RAM)
- Configure thread pools
- Optimize index settings
- Use SSD storage

### Logstash
- Adjust pipeline batch size
- Configure worker threads
- Use persistent queues for reliability
- Monitor pipeline performance

### Kibana
- Configure appropriate timeouts
- Optimize dashboard queries
- Use index patterns effectively
- Monitor browser performance
EOF

print_success "ELK documentation created"

print_success "🎉 ELK Stack setup completed!"
print_warning "Next steps:"
echo "1. Access Kibana at: http://localhost:5601"
echo "2. Username: $KIBANA_USERNAME"
echo "3. Run: ./setup-kibana-dashboards.sh"
echo "4. Update your application logging configuration"
echo "5. Set up SSL certificates for production"
echo "6. Configure external monitoring alerts"

print_status "ELK Stack URLs:"
echo "  - Kibana: http://localhost:5601"
echo "  - Elasticsearch: http://localhost:9200"
echo "  - Logstash: localhost:9600"

print_status "Default credentials:"
echo "  - Elastic: elastic / $ELASTIC_PASSWORD"
echo "  - Kibana: $KIBANA_USERNAME / $ELASTIC_PASSWORD"
