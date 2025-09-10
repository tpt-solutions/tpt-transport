#!/bin/bash

# TPT Transport Performance Monitoring Setup Script
# This script sets up comprehensive monitoring for the application

set -e

# Colors for output
RED='\033[0;31m'
GREEN='\033[0;32m'
YELLOW='\033[1;33m'
BLUE='\033[0;34m'
NC='\033[0m' # No Color

# Configuration
PROJECT_NAME="tpt-transport"
MONITORING_PATH="/opt/monitoring"
GRAFANA_PORT=${GRAFANA_PORT:-3000}
PROMETHEUS_PORT=${PROMETHEUS_PORT:-9090}
NODE_EXPORTER_PORT=${NODE_EXPORTER_PORT:-9100}
BLACKBOX_EXPORTER_PORT=${BLACKBOX_EXPORTER_PORT:-9115}
ALERTMANAGER_PORT=${ALERTMANAGER_PORT:-9093}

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

    # Install monitoring tools
    apt-get install -y curl wget gnupg2 software-properties-common

    print_success "Required packages installed"
}

# Function to create monitoring directories
create_monitoring_dirs() {
    print_status "Creating monitoring directories..."

    mkdir -p "$MONITORING_PATH"
    mkdir -p "$MONITORING_PATH/prometheus"
    mkdir -p "$MONITORING_PATH/grafana"
    mkdir -p "$MONITORING_PATH/alertmanager"
    mkdir -p "$MONITORING_PATH/node_exporter"
    mkdir -p "$MONITORING_PATH/blackbox_exporter"
    mkdir -p "$MONITORING_PATH/data/prometheus"
    mkdir -p "$MONITORING_PATH/data/grafana"
    mkdir -p "$MONITORING_PATH/logs"

    print_success "Monitoring directories created"
}

# Function to install Prometheus
install_prometheus() {
    print_status "Installing Prometheus..."

    local prometheus_version="2.45.0"
    local prometheus_url="https://github.com/prometheus/prometheus/releases/download/v${prometheus_version}/prometheus-${prometheus_version}.linux-amd64.tar.gz"

    cd "$MONITORING_PATH"

    # Download and extract Prometheus
    wget -q "$prometheus_url"
    tar -xzf "prometheus-${prometheus_version}.linux-amd64.tar.gz"
    mv "prometheus-${prometheus_version}.linux-amd64" prometheus/

    # Create Prometheus configuration
    cat > "$MONITORING_PATH/prometheus/prometheus.yml" << EOF
global:
  scrape_interval: 15s
  evaluation_interval: 15s

rule_files:
  # - "first_rules.yml"
  # - "second_rules.yml"

scrape_configs:
  - job_name: 'prometheus'
    static_configs:
      - targets: ['localhost:$PROMETHEUS_PORT']

  - job_name: 'node'
    static_configs:
      - targets: ['localhost:$NODE_EXPORTER_PORT']

  - job_name: 'tpt-transport'
    static_configs:
      - targets: ['localhost:8000']
    metrics_path: '/metrics'
    scrape_interval: 30s

  - job_name: 'nginx'
    static_configs:
      - targets: ['localhost:9113']

  - job_name: 'postgresql'
    static_configs:
      - targets: ['localhost:9187']

  - job_name: 'redis'
    static_configs:
      - targets: ['localhost:9121']

  - job_name: 'blackbox'
    metrics_path: /probe
    params:
      module: [http_2xx]
    static_configs:
      - targets:
        - https://tpt-transport.com
        - https://api.tpt-transport.com/health
    relabel_configs:
      - source_labels: [__address__]
        target_label: __param_target
      - source_labels: [__param_target]
        target_label: instance
      - target_label: __address__
        replacement: localhost:$BLACKBOX_EXPORTER_PORT
EOF

    # Create systemd service
    cat > /etc/systemd/system/prometheus.service << EOF
[Unit]
Description=Prometheus
Wants=network-online.target
After=network-online.target

[Service]
User=prometheus
Group=prometheus
Type=simple
ExecStart=$MONITORING_PATH/prometheus/prometheus \
    --config.file=$MONITORING_PATH/prometheus/prometheus.yml \
    --storage.tsdb.path=$MONITORING_PATH/data/prometheus \
    --web.console.templates=$MONITORING_PATH/prometheus/consoles \
    --web.console.libraries=$MONITORING_PATH/prometheus/console_libraries \
    --web.listen-address=0.0.0.0:$PROMETHEUS_PORT

[Install]
WantedBy=multi-user.target
EOF

    # Create prometheus user
    useradd --no-create-home --shell /bin/false prometheus
    chown -R prometheus:prometheus "$MONITORING_PATH/data/prometheus"
    chown -R prometheus:prometheus "$MONITORING_PATH/prometheus"

    print_success "Prometheus installed"
}

# Function to install Grafana
install_grafana() {
    print_status "Installing Grafana..."

    # Add Grafana repository
    wget -q -O - https://packages.grafana.com/gpg.key | apt-key add -
    echo "deb https://packages.grafana.com/oss/deb stable main" | tee /etc/apt/sources.list.d/grafana.list

    apt-get update
    apt-get install -y grafana

    # Configure Grafana
    cat > /etc/grafana/grafana.ini << EOF
[server]
http_port = $GRAFANA_PORT

[security]
admin_user = admin
admin_password = changeme123

[database]
type = sqlite3
path = $MONITORING_PATH/data/grafana/grafana.db

[paths]
data = $MONITORING_PATH/data/grafana
logs = $MONITORING_PATH/logs
EOF

    # Create data directory
    mkdir -p "$MONITORING_PATH/data/grafana"
    chown -R grafana:grafana "$MONITORING_PATH/data/grafana"

    print_success "Grafana installed"
}

# Function to install Node Exporter
install_node_exporter() {
    print_status "Installing Node Exporter..."

    local node_exporter_version="1.6.1"
    local node_exporter_url="https://github.com/prometheus/node_exporter/releases/download/v${node_exporter_version}/node_exporter-${node_exporter_version}.linux-amd64.tar.gz"

    cd "$MONITORING_PATH"

    # Download and extract Node Exporter
    wget -q "$node_exporter_url"
    tar -xzf "node_exporter-${node_exporter_version}.linux-amd64.tar.gz"
    mv "node_exporter-${node_exporter_version}.linux-amd64" node_exporter/

    # Create systemd service
    cat > /etc/systemd/system/node_exporter.service << EOF
[Unit]
Description=Node Exporter
Wants=network-online.target
After=network-online.target

[Service]
User=node_exporter
Group=node_exporter
Type=simple
ExecStart=$MONITORING_PATH/node_exporter/node_exporter \
    --web.listen-address=0.0.0.0:$NODE_EXPORTER_PORT

[Install]
WantedBy=multi-user.target
EOF

    # Create node_exporter user
    useradd --no-create-home --shell /bin/false node_exporter
    chown -R node_exporter:node_exporter "$MONITORING_PATH/node_exporter"

    print_success "Node Exporter installed"
}

# Function to install Blackbox Exporter
install_blackbox_exporter() {
    print_status "Installing Blackbox Exporter..."

    local blackbox_version="0.24.0"
    local blackbox_url="https://github.com/prometheus/blackbox_exporter/releases/download/v${blackbox_version}/blackbox_exporter-${blackbox_version}.linux-amd64.tar.gz"

    cd "$MONITORING_PATH"

    # Download and extract Blackbox Exporter
    wget -q "$blackbox_url"
    tar -xzf "blackbox_exporter-${blackbox_version}.linux-amd64.tar.gz"
    mv "blackbox_exporter-${blackbox_version}.linux-amd64" blackbox_exporter/

    # Create configuration
    cat > "$MONITORING_PATH/blackbox_exporter/blackbox.yml" << EOF
modules:
  http_2xx:
    prober: http
    timeout: 5s
    http:
      valid_http_versions: ["HTTP/1.1", "HTTP/2"]
      valid_status_codes: []  # Defaults to 2xx
      method: GET
      headers:
        User-Agent: "Blackbox Exporter/1.0"
  http_post_2xx:
    prober: http
    timeout: 5s
    http:
      method: POST
      headers:
        Content-Type: application/json
      body: '{}'
  tcp_connect:
    prober: tcp
    timeout: 5s
  icmp:
    prober: icmp
    timeout: 5s
    icmp:
      preferred_ip_protocol: ip4
EOF

    # Create systemd service
    cat > /etc/systemd/system/blackbox_exporter.service << EOF
[Unit]
Description=Blackbox Exporter
Wants=network-online.target
After=network-online.target

[Service]
User=blackbox_exporter
Group=blackbox_exporter
Type=simple
ExecStart=$MONITORING_PATH/blackbox_exporter/blackbox_exporter \
    --config.file=$MONITORING_PATH/blackbox_exporter/blackbox.yml \
    --web.listen-address=0.0.0.0:$BLACKBOX_EXPORTER_PORT

[Install]
WantedBy=multi-user.target
EOF

    # Create blackbox_exporter user
    useradd --no-create-home --shell /bin/false blackbox_exporter
    chown -R blackbox_exporter:blackbox_exporter "$MONITORING_PATH/blackbox_exporter"

    print_success "Blackbox Exporter installed"
}

# Function to install Alertmanager
install_alertmanager() {
    print_status "Installing Alertmanager..."

    local alertmanager_version="0.25.0"
    local alertmanager_url="https://github.com/prometheus/alertmanager/releases/download/v${alertmanager_version}/alertmanager-${alertmanager_version}.linux-amd64.tar.gz"

    cd "$MONITORING_PATH"

    # Download and extract Alertmanager
    wget -q "$alertmanager_url"
    tar -xzf "alertmanager-${alertmanager_version}.linux-amd64.tar.gz"
    mv "alertmanager-${alertmanager_version}.linux-amd64" alertmanager/

    # Create configuration
    cat > "$MONITORING_PATH/alertmanager/alertmanager.yml" << EOF
global:
  smtp_smarthost: 'localhost:587'
  smtp_from: 'alerts@tpt-transport.com'
  smtp_auth_username: ''
  smtp_auth_password: ''

route:
  group_by: ['alertname']
  group_wait: 10s
  group_interval: 10s
  repeat_interval: 1h
  receiver: 'email'
  routes:
  - match:
      severity: critical
    receiver: 'email'

receivers:
- name: 'email'
  email_configs:
  - to: 'admin@tpt-transport.com'
    send_resolved: true

inhibit_rules:
  - source_match:
      severity: 'critical'
    target_match:
      severity: 'warning'
    equal: ['alertname', 'dev', 'instance']
EOF

    # Create systemd service
    cat > /etc/systemd/system/alertmanager.service << EOF
[Unit]
Description=Alertmanager
Wants=network-online.target
After=network-online.target

[Service]
User=alertmanager
Group=alertmanager
Type=simple
ExecStart=$MONITORING_PATH/alertmanager/alertmanager \
    --config.file=$MONITORING_PATH/alertmanager/alertmanager.yml \
    --storage.path=$MONITORING_PATH/data/alertmanager \
    --web.listen-address=0.0.0.0:$ALERTMANAGER_PORT

[Install]
WantedBy=multi-user.target
EOF

    # Create alertmanager user
    useradd --no-create-home --shell /bin/false alertmanager
    mkdir -p "$MONITORING_PATH/data/alertmanager"
    chown -R alertmanager:alertmanager "$MONITORING_PATH/alertmanager"
    chown -R alertmanager:alertmanager "$MONITORING_PATH/data/alertmanager"

    print_success "Alertmanager installed"
}

# Function to install additional exporters
install_additional_exporters() {
    print_status "Installing additional exporters..."

    # Nginx exporter
    if ! command -v nginx-prometheus-exporter &> /dev/null; then
        wget -q https://github.com/nginxinc/nginx-prometheus-exporter/releases/download/v0.11.0/nginx-prometheus-exporter_0.11.0_linux_amd64.tar.gz
        tar -xzf nginx-prometheus-exporter_0.11.0_linux_amd64.tar.gz
        mv nginx-prometheus-exporter /usr/local/bin/
        chmod +x /usr/local/bin/nginx-prometheus-exporter

        # Create systemd service for nginx exporter
        cat > /etc/systemd/system/nginx_exporter.service << EOF
[Unit]
Description=Nginx Exporter
After=network.target

[Service]
Type=simple
ExecStart=/usr/local/bin/nginx-prometheus-exporter -nginx.scrape-uri=http://localhost/nginx_status
Restart=always

[Install]
WantedBy=multi-user.target
EOF
    fi

    # PostgreSQL exporter
    if ! command -v postgres_exporter &> /dev/null; then
        wget -q https://github.com/prometheus-community/postgres_exporter/releases/download/v0.12.1/postgres_exporter-0.12.1.linux-amd64.tar.gz
        tar -xzf postgres_exporter-0.12.1.linux-amd64.tar.gz
        mv postgres_exporter /usr/local/bin/
        chmod +x /usr/local/bin/postgres_exporter

        # Create systemd service for postgres exporter
        cat > /etc/systemd/system/postgres_exporter.service << EOF
[Unit]
Description=PostgreSQL Exporter
After=network.target postgresql.service

[Service]
Type=simple
User=postgres
ExecStart=/usr/local/bin/postgres_exporter --extend.query-path=/etc/postgres_exporter/queries.yaml
Restart=always

[Install]
WantedBy=multi-user.target
EOF

        # Create queries configuration
        mkdir -p /etc/postgres_exporter
        cat > /etc/postgres_exporter/queries.yaml << EOF
pg_stat_database:
  query: "SELECT datname, numbackends, xact_commit, xact_rollback, blks_read, blks_hit, tup_returned, tup_fetched, tup_inserted, tup_updated, tup_deleted FROM pg_stat_database WHERE datname = 'tpt_transport_prod'"
  metrics:
  - datname:
      usage: "LABEL"
      description: "Name of the database"
  - numbackends:
      usage: "GAUGE"
      description: "Number of backends currently connected to this database"
  - xact_commit:
      usage: "COUNTER"
      description: "Number of transactions in this database that have been committed"
  - xact_rollback:
      usage: "COUNTER"
      description: "Number of transactions in this database that have been rolled back"
  - blks_read:
      usage: "COUNTER"
      description: "Number of disk blocks read in this database"
  - blks_hit:
      usage: "COUNTER"
      description: "Number of times disk blocks were found already in the buffer cache"
  - tup_returned:
      usage: "COUNTER"
      description: "Number of rows returned by queries in this database"
  - tup_fetched:
      usage: "COUNTER"
      description: "Number of rows fetched by queries in this database"
  - tup_inserted:
      usage: "COUNTER"
      description: "Number of rows inserted by queries in this database"
  - tup_updated:
      usage: "COUNTER"
      description: "Number of rows updated by queries in this database"
  - tup_deleted:
      usage: "COUNTER"
      description: "Number of rows deleted by queries in this database"
EOF
    fi

    # Redis exporter
    if ! command -v redis_exporter &> /dev/null; then
        wget -q https://github.com/oliver006/redis_exporter/releases/download/v1.54.0/redis_exporter-v1.54.0.linux-amd64.tar.gz
        tar -xzf redis_exporter-v1.54.0.linux-amd64.tar.gz
        mv redis_exporter-v1.54.0.linux-amd64/redis_exporter /usr/local/bin/
        chmod +x /usr/local/bin/redis_exporter

        # Create systemd service for redis exporter
        cat > /etc/systemd/system/redis_exporter.service << EOF
[Unit]
Description=Redis Exporter
After=network.target redis-server.service

[Service]
Type=simple
ExecStart=/usr/local/bin/redis_exporter -redis.addr localhost:6379
Restart=always

[Install]
WantedBy=multi-user.target
EOF
    fi

    print_success "Additional exporters installed"
}

# Function to create Grafana dashboards
create_grafana_dashboards() {
    print_status "Creating Grafana dashboards..."

    # Create dashboard directory
    mkdir -p "$MONITORING_PATH/grafana/dashboards"

    # System overview dashboard
    cat > "$MONITORING_PATH/grafana/dashboards/system-overview.json" << 'EOF'
{
  "dashboard": {
    "title": "TPT Transport - System Overview",
    "tags": ["tpt-transport", "system"],
    "timezone": "browser",
    "panels": [
      {
        "title": "CPU Usage",
        "type": "graph",
        "targets": [
          {
            "expr": "100 - (avg by(instance) (irate(node_cpu_seconds_total{mode=\"idle\"}[5m])) * 100)",
            "legendFormat": "CPU Usage %"
          }
        ]
      },
      {
        "title": "Memory Usage",
        "type": "graph",
        "targets": [
          {
            "expr": "(1 - node_memory_MemAvailable_bytes / node_memory_MemTotal_bytes) * 100",
            "legendFormat": "Memory Usage %"
          }
        ]
      },
      {
        "title": "Disk Usage",
        "type": "graph",
        "targets": [
          {
            "expr": "(node_filesystem_size_bytes - node_filesystem_free_bytes) / node_filesystem_size_bytes * 100",
            "legendFormat": "Disk Usage %"
          }
        ]
      },
      {
        "title": "Network Traffic",
        "type": "graph",
        "targets": [
          {
            "expr": "rate(node_network_receive_bytes_total[5m])",
            "legendFormat": "Network In"
          },
          {
            "expr": "rate(node_network_transmit_bytes_total[5m])",
            "legendFormat": "Network Out"
          }
        ]
      }
    ]
  }
}
EOF

    # Application performance dashboard
    cat > "$MONITORING_PATH/grafana/dashboards/app-performance.json" << 'EOF'
{
  "dashboard": {
    "title": "TPT Transport - Application Performance",
    "tags": ["tpt-transport", "application"],
    "timezone": "browser",
    "panels": [
      {
        "title": "HTTP Request Rate",
        "type": "graph",
        "targets": [
          {
            "expr": "rate(http_requests_total[5m])",
            "legendFormat": "Requests/sec"
          }
        ]
      },
      {
        "title": "HTTP Response Time",
        "type": "graph",
        "targets": [
          {
            "expr": "histogram_quantile(0.95, rate(http_request_duration_seconds_bucket[5m]))",
            "legendFormat": "95th percentile"
          },
          {
            "expr": "histogram_quantile(0.50, rate(http_request_duration_seconds_bucket[5m]))",
            "legendFormat": "50th percentile"
          }
        ]
      },
      {
        "title": "Database Connections",
        "type": "graph",
        "targets": [
          {
            "expr": "pg_stat_database_numbackends{datname=\"tpt_transport_prod\"}",
            "legendFormat": "Active connections"
          }
        ]
      },
      {
        "title": "Redis Memory Usage",
        "type": "graph",
        "targets": [
          {
            "expr": "redis_memory_used_bytes / redis_memory_max_bytes * 100",
            "legendFormat": "Redis Memory %"
          }
        ]
      }
    ]
  }
}
EOF

    print_success "Grafana dashboards created"
}

# Function to configure nginx for monitoring
configure_nginx_monitoring() {
    print_status "Configuring nginx monitoring..."

    # Add nginx status endpoint
    cat > /etc/nginx/sites-available/nginx_status << EOF
server {
    listen 127.0.0.1:9113;
    location /nginx_status {
        stub_status on;
        access_log off;
        allow 127.0.0.1;
        deny all;
    }
}
EOF

    # Enable the site
    ln -sf /etc/nginx/sites-available/nginx_status /etc/nginx/sites-enabled/

    print_success "Nginx monitoring configured"
}

# Function to start all services
start_services() {
    print_status "Starting monitoring services..."

    # Reload systemd
    systemctl daemon-reload

    # Start services
    systemctl enable prometheus
    systemctl start prometheus

    systemctl enable grafana-server
    systemctl start grafana-server

    systemctl enable node_exporter
    systemctl start node_exporter

    systemctl enable blackbox_exporter
    systemctl start blackbox_exporter

    systemctl enable alertmanager
    systemctl start alertmanager

    # Start additional exporters
    systemctl enable nginx_exporter
    systemctl start nginx_exporter

    systemctl enable postgres_exporter
    systemctl start postgres_exporter

    systemctl enable redis_exporter
    systemctl start redis_exporter

    # Reload nginx
    systemctl reload nginx

    print_success "Monitoring services started"
}

# Function to create monitoring summary
create_monitoring_summary() {
    print_status "Creating monitoring setup summary..."

    cat > "$MONITORING_PATH/monitoring-setup-summary.txt" << EOF
TPT Transport Monitoring Setup Summary
=====================================

Setup Date: $(date)
Monitoring Path: $MONITORING_PATH

Services Installed:
- Prometheus: http://localhost:$PROMETHEUS_PORT
- Grafana: http://localhost:$GRAFANA_PORT (admin/changeme123)
- Node Exporter: http://localhost:$NODE_EXPORTER_PORT
- Blackbox Exporter: http://localhost:$BLACKBOX_EXPORTER_PORT
- Alertmanager: http://localhost:$ALERTMANAGER_PORT

Additional Exporters:
- Nginx Exporter: http://localhost:9113
- PostgreSQL Exporter: http://localhost:9187
- Redis Exporter: http://localhost:9121

Dashboards:
- System Overview: Available in Grafana
- Application Performance: Available in Grafana

Configuration Files:
- Prometheus: $MONITORING_PATH/prometheus/prometheus.yml
- Grafana: /etc/grafana/grafana.ini
- Alertmanager: $MONITORING_PATH/alertmanager/alertmanager.yml

Data Directories:
- Prometheus: $MONITORING_PATH/data/prometheus
- Grafana: $MONITORING_PATH/data/grafana

Log Files:
- Monitoring logs: $MONITORING_PATH/logs/

Service Management:
sudo systemctl status prometheus
sudo systemctl status grafana-server
sudo systemctl status node_exporter
sudo systemctl restart prometheus

Next Steps:
1. Access Grafana: http://localhost:$GRAFANA_PORT
2. Login with admin/changeme123
3. Add Prometheus as data source: http://localhost:$PROMETHEUS_PORT
4. Import dashboards from $MONITORING_PATH/grafana/dashboards/
5. Configure alert rules in Prometheus
6. Set up email notifications in Alertmanager

Security Notes:
- Change default Grafana password
- Configure firewall rules for monitoring ports
- Set up SSL for Grafana if exposed externally
- Configure authentication for exporters

Troubleshooting:
- Check service status: sudo systemctl status <service>
- View logs: sudo journalctl -u <service>
- Test endpoints: curl http://localhost:<port>/metrics

=====================================
EOF

    print_success "Monitoring setup summary created: $MONITORING_PATH/monitoring-setup-summary.txt"
}

# Function to show monitoring URLs
show_monitoring_urls() {
    print_status "Monitoring URLs:"

    echo "🌐 Prometheus:     http://localhost:$PROMETHEUS_PORT"
    echo "📊 Grafana:        http://localhost:$GRAFANA_PORT"
    echo "📈 Node Exporter:  http://localhost:$NODE_EXPORTER_PORT"
    echo "🔍 Blackbox:       http://localhost:$BLACKBOX_EXPORTER_PORT"
    echo "🚨 Alertmanager:   http://localhost:$ALERTMANAGER_PORT"
    echo ""
    echo "Grafana Credentials:"
    echo "Username: admin"
    echo "Password: changeme123"
    echo ""
    print_warning "⚠️  Remember to change the default Grafana password!"
}

# Main monitoring setup function
setup_monitoring() {
    print_status "Starting TPT Transport monitoring setup..."

    # Check if running as root
    check_root

    # Install required packages
    install_packages

    # Create monitoring directories
    create_monitoring_dirs

    # Install monitoring components
    install_prometheus
    install_grafana
    install_node_exporter
    install_blackbox_exporter
    install_alertmanager
    install_additional_exporters

    # Configure nginx monitoring
    configure_nginx_monitoring

    # Create Grafana dashboards
    create_grafana_dashboards

    # Start all services
    start_services

    # Create summary
    create_monitoring_summary

    # Show monitoring URLs
    show_monitoring_urls

    print_success "Monitoring setup completed successfully!"
    print_status "Check the summary file: $MONITORING_PATH/monitoring-setup-summary.txt"
}

# Function to show usage
show_usage() {
    cat << EOF
TPT Transport Monitoring Setup Script

Usage: $0 [OPTIONS]

Options:
    --grafana-port PORT     Grafana port [default: 3000]
    --prometheus-port PORT  Prometheus port [default: 9090]
    --node-exporter-port PORT Node Exporter port [default: 9100]
    --blackbox-port PORT    Blackbox Exporter port [default: 9115]
    --alertmanager-port PORT Alertmanager port [default: 9093]
    --help, -h             Show this help message

Environment Variables:
    GRAFANA_PORT           Grafana port
    PROMETHEUS_PORT        Prometheus port
    NODE_EXPORTER_PORT     Node Exporter port
    BLACKBOX_EXPORTER_PORT Blackbox Exporter port
    ALERTMANAGER_PORT      Alertmanager port

Examples:
    $0
    $0 --grafana-port 3001 --prometheus-port 9091

This script installs and configures:
- Prometheus for metrics collection
- Grafana for visualization
- Node Exporter for system metrics
- Blackbox Exporter for external monitoring
- Alertmanager for alerting
- Additional exporters for nginx, PostgreSQL, and Redis

Requirements:
    - Root or sudo access
    - Ubuntu/Debian system
    - Internet connection for downloads

Post-Setup:
    1. Access Grafana and change default password
    2. Add Prometheus as data source
    3. Import provided dashboards
    4. Configure alert rules
    5. Set up notifications
EOF
}

# Main script logic
main() {
    # Parse command line arguments
    while [[ $# -gt 0 ]]; do
        case $1 in
            --grafana-port)
                GRAFANA_PORT="$2"
                shift 2
                ;;
            --prometheus-port)
                PROMETHEUS_PORT="$2"
                shift 2
                ;;
            --node-exporter-port)
                NODE_EXPORTER_PORT="$2"
                shift 2
                ;;
            --blackbox-port)
                BLACKBOX_EXPORTER_PORT="$2"
                shift 2
                ;;
            --alertmanager-port)
                ALERTMANAGER_PORT="$2"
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

    # Run monitoring setup
    setup_monitoring
}

# Run main function
main "$@"
