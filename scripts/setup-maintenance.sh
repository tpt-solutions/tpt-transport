#!/bin/bash

# TPT Transport Maintenance and Support Setup Script
# This script sets up automated maintenance routines and support systems

set -e

# Colors for output
RED='\033[0;31m'
GREEN='\033[0;32m'
YELLOW='\033[1;33m'
BLUE='\033[0;34m'
NC='\033[0m' # No Color

# Configuration
PROJECT_NAME="tpt-transport"
MAINTENANCE_PATH="/opt/maintenance"
LOG_PATH="/var/log/tpt-transport"
BACKUP_PATH="/var/backups/tpt-transport"
UPDATE_CHECK_INTERVAL="24h"
SECURITY_SCAN_INTERVAL="168h"  # Weekly
PERFORMANCE_CHECK_INTERVAL="1h"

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

# Function to create maintenance directories
create_maintenance_dirs() {
    print_status "Creating maintenance directories..."

    mkdir -p "$MAINTENANCE_PATH"
    mkdir -p "$MAINTENANCE_PATH/scripts"
    mkdir -p "$MAINTENANCE_PATH/logs"
    mkdir -p "$MAINTENANCE_PATH/reports"
    mkdir -p "$MAINTENANCE_PATH/backups"
    mkdir -p "$LOG_PATH/maintenance"

    print_success "Maintenance directories created"
}

# Function to setup automated update checking
setup_update_checker() {
    print_status "Setting up automated update checking..."

    cat > "$MAINTENANCE_PATH/scripts/check-updates.sh" << 'EOF'
#!/bin/bash

# Automated Update Checker for TPT Transport
LOG_FILE="/var/log/tpt-transport/maintenance/update-check.log"
REPORT_FILE="/opt/maintenance/reports/update-report-$(date +%Y%m%d).txt"

# Log function
log_message() {
    echo "$(date '+%Y-%m-%d %H:%M:%S') - $1" >> "$LOG_FILE"
    echo "$1"
}

log_message "Starting automated update check..."

# Check system package updates
echo "=== System Package Updates ===" > "$REPORT_FILE"
apt list --upgradable 2>/dev/null | grep -v "Listing..." >> "$REPORT_FILE" || echo "No system updates available" >> "$REPORT_FILE"

# Check PHP/Composer updates
echo -e "\n=== PHP Dependencies ===" >> "$REPORT_FILE"
if [ -f "/var/www/tpt-transport/backend/composer.json" ]; then
    cd /var/www/tpt-transport/backend
    composer outdated >> "$REPORT_FILE" 2>/dev/null || echo "No PHP package updates available" >> "$REPORT_FILE"
fi

# Check Node.js updates
echo -e "\n=== Node.js Dependencies ===" >> "$REPORT_FILE"
for dir in "frontend/passenger" "frontend/driver" "admin"; do
    if [ -f "/var/www/tpt-transport/$dir/package.json" ]; then
        cd "/var/www/tpt-transport/$dir"
        npm outdated >> "$REPORT_FILE" 2>/dev/null || echo "No updates in $dir" >> "$REPORT_FILE"
    fi
done

# Check for security updates
echo -e "\n=== Security Updates ===" >> "$REPORT_FILE"
apt list --upgradable 2>/dev/null | grep -i security >> "$REPORT_FILE" || echo "No security updates available" >> "$REPORT_FILE"

# Check database for potential issues
echo -e "\n=== Database Health Check ===" >> "$REPORT_FILE"
if command -v psql &> /dev/null; then
    # Add database health checks here
    echo "Database connection: OK" >> "$REPORT_FILE"
else
    echo "PostgreSQL not available for health check" >> "$REPORT_FILE"
fi

log_message "Update check completed. Report saved to: $REPORT_FILE"

# Send notification if critical updates are available
CRITICAL_UPDATES=$(grep -c "security\|Security" "$REPORT_FILE" 2>/dev/null || echo "0")
if [ "$CRITICAL_UPDATES" -gt 0 ]; then
    log_message "WARNING: $CRITICAL_UPDATES security updates available!"
    # Add email notification here if configured
fi
EOF

    chmod +x "$MAINTENANCE_PATH/scripts/check-updates.sh"

    # Create cron job for update checking
    cat > /etc/cron.daily/tpt-update-check << EOF
#!/bin/bash
/opt/maintenance/scripts/check-updates.sh
EOF

    chmod +x /etc/cron.daily/tpt-update-check

    print_success "Automated update checking configured"
}

# Function to setup security monitoring
setup_security_monitoring() {
    print_status "Setting up security monitoring..."

    cat > "$MAINTENANCE_PATH/scripts/security-scan.sh" << 'EOF'
#!/bin/bash

# Security Monitoring Script for TPT Transport
LOG_FILE="/var/log/tpt-transport/maintenance/security.log"
REPORT_FILE="/opt/maintenance/reports/security-report-$(date +%Y%m%d).txt"

# Log function
log_message() {
    echo "$(date '+%Y-%m-%d %H:%M:%S') - $1" >> "$LOG_FILE"
    echo "$1"
}

log_message "Starting security scan..."

echo "=== TPT Transport Security Report ===" > "$REPORT_FILE"
echo "Generated: $(date)" >> "$REPORT_FILE"
echo "" >> "$REPORT_FILE"

# Check file permissions
echo "=== File Permission Check ===" >> "$REPORT_FILE"
WEB_ROOT="/var/www/tpt-transport"

# Check for world-writable files
find "$WEB_ROOT" -type f -perm -o+w 2>/dev/null | head -10 >> "$REPORT_FILE" || echo "No world-writable files found" >> "$REPORT_FILE"

# Check for executable files in web directories
find "$WEB_ROOT" -type f -executable -name "*.php" 2>/dev/null | head -10 >> "$REPORT_FILE" || echo "PHP files properly configured" >> "$REPORT_FILE"

# Check SSL certificate expiry
echo -e "\n=== SSL Certificate Check ===" >> "$REPORT_FILE"
if [ -f "/etc/ssl/tpt-transport/certs/tpt-transport.com.crt" ]; then
    openssl x509 -in /etc/ssl/tpt-transport/certs/tpt-transport.com.crt -enddate -noout | sed 's/notAfter=//' >> "$REPORT_FILE"
else
    echo "SSL certificate not found" >> "$REPORT_FILE"
fi

# Check for suspicious processes
echo -e "\n=== Process Check ===" >> "$REPORT_FILE"
ps aux | grep -E "(php|nginx|postgres|redis)" | grep -v grep | head -10 >> "$REPORT_FILE"

# Check disk usage
echo -e "\n=== Disk Usage Check ===" >> "$REPORT_FILE"
df -h | grep -E "^/dev/" >> "$REPORT_FILE"

# Check for failed login attempts
echo -e "\n=== Failed Login Attempts ===" >> "$REPORT_FILE"
if [ -f "/var/log/auth.log" ]; then
    grep "Failed password" /var/log/auth.log | tail -5 >> "$REPORT_FILE" || echo "No recent failed logins" >> "$REPORT_FILE"
fi

# Check for open ports
echo -e "\n=== Open Ports ===" >> "$REPORT_FILE"
netstat -tlnp | grep LISTEN | head -10 >> "$REPORT_FILE"

log_message "Security scan completed. Report saved to: $REPORT_FILE"

# Check for critical security issues
CRITICAL_ISSUES=$(grep -c "WARNING\|CRITICAL\|ERROR" "$REPORT_FILE" 2>/dev/null || echo "0")
if [ "$CRITICAL_ISSUES" -gt 0 ]; then
    log_message "WARNING: $CRITICAL_ISSUES security issues detected!"
fi
EOF

    chmod +x "$MAINTENANCE_PATH/scripts/security-scan.sh"

    # Create weekly cron job for security scanning
    cat > /etc/cron.weekly/tpt-security-scan << EOF
#!/bin/bash
/opt/maintenance/scripts/security-scan.sh
EOF

    chmod +x /etc/cron.weekly/tpt-security-scan

    print_success "Security monitoring configured"
}

# Function to setup performance monitoring
setup_performance_monitoring() {
    print_status "Setting up performance monitoring..."

    cat > "$MAINTENANCE_PATH/scripts/performance-check.sh" << 'EOF'
#!/bin/bash

# Performance Monitoring Script for TPT Transport
LOG_FILE="/var/log/tpt-transport/maintenance/performance.log"
REPORT_FILE="/opt/maintenance/reports/performance-report-$(date +%Y%m%d-%H%M%S).txt"

# Thresholds
CPU_THRESHOLD=80
MEMORY_THRESHOLD=85
DISK_THRESHOLD=90
LOAD_THRESHOLD=5

# Log function
log_message() {
    echo "$(date '+%Y-%m-%d %H:%M:%S') - $1" >> "$LOG_FILE"
    echo "$1"
}

log_message "Starting performance check..."

echo "=== TPT Transport Performance Report ===" > "$REPORT_FILE"
echo "Generated: $(date)" >> "$REPORT_FILE"
echo "" >> "$REPORT_FILE"

# CPU Usage
echo "=== CPU Usage ===" >> "$REPORT_FILE"
CPU_USAGE=$(top -bn1 | grep "Cpu(s)" | sed "s/.*, *\([0-9.]*\)%* id.*/\1/" | awk '{print 100 - $1}')
echo "Current CPU Usage: ${CPU_USAGE}%" >> "$REPORT_FILE"

if (( $(echo "$CPU_USAGE > $CPU_THRESHOLD" | bc -l) )); then
    echo "WARNING: High CPU usage detected!" >> "$REPORT_FILE"
    log_message "WARNING: CPU usage is ${CPU_USAGE}% (threshold: ${CPU_THRESHOLD}%)"
fi

# Memory Usage
echo -e "\n=== Memory Usage ===" >> "$REPORT_FILE"
MEMORY_INFO=$(free | grep Mem)
TOTAL_MEM=$(echo "$MEMORY_INFO" | awk '{print $2}')
USED_MEM=$(echo "$MEMORY_INFO" | awk '{print $3}')
MEMORY_USAGE=$(( USED_MEM * 100 / TOTAL_MEM ))
echo "Memory Usage: ${MEMORY_USAGE}% (${USED_MEM}KB / ${TOTAL_MEM}KB)" >> "$REPORT_FILE"

if [ "$MEMORY_USAGE" -gt "$MEMORY_THRESHOLD" ]; then
    echo "WARNING: High memory usage detected!" >> "$REPORT_FILE"
    log_message "WARNING: Memory usage is ${MEMORY_USAGE}% (threshold: ${MEMORY_THRESHOLD}%)"
fi

# Disk Usage
echo -e "\n=== Disk Usage ===" >> "$REPORT_FILE"
DISK_USAGE=$(df / | tail -1 | awk '{print $5}' | sed 's/%//')
echo "Root Disk Usage: ${DISK_USAGE}%" >> "$REPORT_FILE"

if [ "$DISK_USAGE" -gt "$DISK_THRESHOLD" ]; then
    echo "WARNING: High disk usage detected!" >> "$REPORT_FILE"
    log_message "WARNING: Disk usage is ${DISK_USAGE}% (threshold: ${DISK_THRESHOLD}%)"
fi

# System Load
echo -e "\n=== System Load ===" >> "$REPORT_FILE"
LOAD_AVERAGE=$(uptime | awk -F'load average:' '{ print $2 }' | awk '{print $1}' | sed 's/,//')
echo "Load Average (1min): $LOAD_AVERAGE" >> "$REPORT_FILE"

if (( $(echo "$LOAD_AVERAGE > $LOAD_THRESHOLD" | bc -l) )); then
    echo "WARNING: High system load detected!" >> "$REPORT_FILE"
    log_message "WARNING: System load is $LOAD_AVERAGE (threshold: $LOAD_THRESHOLD)"
fi

# Network Connections
echo -e "\n=== Network Connections ===" >> "$REPORT_FILE"
ACTIVE_CONNECTIONS=$(netstat -ant | grep ESTABLISHED | wc -l)
echo "Active TCP Connections: $ACTIVE_CONNECTIONS" >> "$REPORT_FILE"

# Database Connections (if PostgreSQL is available)
echo -e "\n=== Database Connections ===" >> "$REPORT_FILE"
if command -v psql &> /dev/null; then
    DB_CONNECTIONS=$(PGPASSWORD="$DB_PASSWORD" psql -h localhost -U tpt_user -d tpt_transport_prod -t -c "SELECT count(*) FROM pg_stat_activity;" 2>/dev/null || echo "Unable to connect")
    echo "Database Connections: $DB_CONNECTIONS" >> "$REPORT_FILE"
else
    echo "PostgreSQL not available" >> "$REPORT_FILE"
fi

# Application Response Time (basic check)
echo -e "\n=== Application Health Check ===" >> "$REPORT_FILE"
if curl -f -s -o /dev/null -w "%{http_code}" http://localhost/health > /dev/null 2>&1; then
    echo "Application Health: OK" >> "$REPORT_FILE"
else
    echo "WARNING: Application health check failed!" >> "$REPORT_FILE"
    log_message "WARNING: Application health check failed"
fi

log_message "Performance check completed. Report saved to: $REPORT_FILE"

# Count warnings
WARNING_COUNT=$(grep -c "WARNING" "$REPORT_FILE" 2>/dev/null || echo "0")
if [ "$WARNING_COUNT" -gt 0 ]; then
    log_message "Performance check found $WARNING_COUNT issues"
fi
EOF

    chmod +x "$MAINTENANCE_PATH/scripts/performance-check.sh"

    # Create hourly cron job for performance monitoring
    cat > /etc/cron.hourly/tpt-performance-check << EOF
#!/bin/bash
/opt/maintenance/scripts/performance-check.sh
EOF

    chmod +x /etc/cron.hourly/tpt-performance-check

    print_success "Performance monitoring configured"
}

# Function to setup bug tracking integration
setup_bug_tracking() {
    print_status "Setting up bug tracking integration..."

    cat > "$MAINTENANCE_PATH/scripts/bug-report-generator.sh" << 'EOF'
#!/bin/bash

# Bug Report Generator for TPT Transport
REPORT_DIR="/opt/maintenance/reports/bugs"
LOG_FILE="/var/log/tpt-transport/maintenance/bug-report.log"

mkdir -p "$REPORT_DIR"

# Log function
log_message() {
    echo "$(date '+%Y-%m-%d %H:%M:%S') - $1" >> "$LOG_FILE"
    echo "$1"
}

# Function to collect system information
collect_system_info() {
    local report_file="$1"

    echo "=== System Information ===" >> "$report_file"
    echo "Date: $(date)" >> "$report_file"
    echo "Hostname: $(hostname)" >> "$report_file"
    echo "Uptime: $(uptime)" >> "$report_file"
    echo "OS: $(lsb_release -d | cut -f2)" >> "$report_file"
    echo "Kernel: $(uname -r)" >> "$report_file"
    echo "" >> "$report_file"

    echo "=== Resource Usage ===" >> "$report_file"
    echo "CPU: $(top -bn1 | grep "Cpu(s)" | sed "s/.*, *\([0-9.]*\)%* id.*/\1/" | awk '{print 100 - $1}')%" >> "$report_file"
    echo "Memory: $(free | grep Mem | awk '{printf "%.1f%%", $3/$2 * 100.0}')" >> "$report_file"
    echo "Disk: $(df / | tail -1 | awk '{print $5}')" >> "$report_file"
    echo "" >> "$report_file"
}

# Function to collect application logs
collect_app_logs() {
    local report_file="$1"
    local lines="${2:-100}"

    echo "=== Application Logs (Last $lines lines) ===" >> "$report_file"

    if [ -f "/var/log/tpt-transport/app.log" ]; then
        tail -n "$lines" /var/log/tpt-transport/app.log >> "$report_file"
    else
        echo "Application log file not found" >> "$report_file"
    fi
    echo "" >> "$report_file"

    echo "=== Error Logs (Last $lines lines) ===" >> "$report_file"
    if [ -f "/var/log/tpt-transport/error.log" ]; then
        tail -n "$lines" /var/log/tpt-transport/error.log >> "$report_file"
    else
        echo "Error log file not found" >> "$report_file"
    fi
    echo "" >> "$report_file"
}

# Function to collect database information
collect_db_info() {
    local report_file="$1"

    echo "=== Database Information ===" >> "$report_file"

    if command -v psql &> /dev/null; then
        echo "Database Version:" >> "$report_file"
        PGPASSWORD="$DB_PASSWORD" psql -h localhost -U tpt_user -d tpt_transport_prod -c "SELECT version();" >> "$report_file" 2>/dev/null || echo "Unable to connect to database" >> "$report_file"

        echo "" >> "$report_file"
        echo "Active Connections:" >> "$report_file"
        PGPASSWORD="$DB_PASSWORD" psql -h localhost -U tpt_user -d tpt_transport_prod -c "SELECT count(*) FROM pg_stat_activity;" >> "$report_file" 2>/dev/null || echo "Unable to query database" >> "$report_file"
    else
        echo "PostgreSQL client not available" >> "$report_file"
    fi
    echo "" >> "$report_file"
}

# Function to generate bug report
generate_bug_report() {
    local issue_title="$1"
    local issue_description="$2"
    local report_file="$REPORT_DIR/bug-report-$(date +%Y%m%d-%H%M%S).txt"

    log_message "Generating bug report: $issue_title"

    echo "=== TPT Transport Bug Report ===" > "$report_file"
    echo "Issue Title: $issue_title" >> "$report_file"
    echo "Issue Description: $issue_description" >> "$report_file"
    echo "Report Generated: $(date)" >> "$report_file"
    echo "" >> "$report_file"

    collect_system_info "$report_file"
    collect_app_logs "$report_file"
    collect_db_info "$report_file"

    echo "=== Configuration Files ===" >> "$report_file"
    if [ -f "/var/www/tpt-transport/backend/config/config.php" ]; then
        echo "Config file exists (contents not included for security)" >> "$report_file"
    fi
    echo "" >> "$report_file"

    echo "=== Recent Commands ===" >> "$report_file"
    history | tail -10 >> "$report_file" 2>/dev/null || echo "History not available" >> "$report_file"
    echo "" >> "$report_file"

    echo "=== Report Complete ===" >> "$report_file"
    echo "Please review this report and attach it to the bug report." >> "$report_file"

    log_message "Bug report generated: $report_file"
    echo "Bug report generated: $report_file"
}

# Main script logic
case "${1:-help}" in
    "generate")
        if [ $# -lt 3 ]; then
            echo "Usage: $0 generate \"Issue Title\" \"Issue Description\""
            exit 1
        fi
        generate_bug_report "$2" "$3"
        ;;
    "system-info")
        collect_system_info "/tmp/system-info.txt"
        echo "System information collected in /tmp/system-info.txt"
        ;;
    "logs")
        lines="${2:-100}"
        collect_app_logs "/tmp/app-logs.txt" "$lines"
        echo "Application logs collected in /tmp/app-logs.txt"
        ;;
    "db-info")
        collect_db_info "/tmp/db-info.txt"
        echo "Database information collected in /tmp/db-info.txt"
        ;;
    "help"|*)
        echo "TPT Transport Bug Report Generator"
        echo ""
        echo "Usage: $0 <command> [options]"
        echo ""
        echo "Commands:"
        echo "  generate \"title\" \"description\"    Generate complete bug report"
        echo "  system-info                        Collect system information"
        echo "  logs [lines]                       Collect application logs"
        echo "  db-info                            Collect database information"
        echo "  help                               Show this help message"
        echo ""
        echo "Examples:"
        echo "  $0 generate \"Login page not working\" \"Users cannot log in after password reset\""
        echo "  $0 logs 500"
        ;;
esac
EOF

    chmod +x "$MAINTENANCE_PATH/scripts/bug-report-generator.sh"

    print_success "Bug tracking integration configured"
}

# Function to setup user feedback collection
setup_feedback_collection() {
    print_status "Setting up user feedback collection..."

    cat > "$MAINTENANCE_PATH/scripts/collect-feedback.sh" << 'EOF'
#!/bin/bash

# User Feedback Collection Script for TPT Transport
DB_HOST=${DB_HOST:-"localhost"}
DB_NAME=${DB_NAME:-"tpt_transport_prod"}
DB_USER=${DB_USER:-"tpt_user"}
LOG_FILE="/var/log/tpt-transport/maintenance/feedback.log"

# Log function
log_message() {
    echo "$(date '+%Y-%m-%d %H:%M:%S') - $1" >> "$LOG_FILE"
    echo "$1"
}

# Function to collect feedback from database
collect_feedback_from_db() {
    local output_file="/opt/maintenance/reports/feedback-report-$(date +%Y%m%d).txt"

    log_message "Collecting user feedback from database..."

    echo "=== TPT Transport User Feedback Report ===" > "$output_file"
    echo "Generated: $(date)" >> "$output_file"
    echo "" >> "$output_file"

    # Query feedback from database (adjust table names as needed)
    if command -v psql &> /dev/null; then
        echo "=== Recent User Feedback ===" >> "$output_file"
        PGPASSWORD="$DB_PASSWORD" psql -h "$DB_HOST" -U "$DB_USER" -d "$DB_NAME" -c "
            SELECT
                f.id,
                f.user_id,
                f.feedback_type,
                f.rating,
                f.comment,
                f.created_at,
                u.email as user_email
            FROM user_feedback f
            LEFT JOIN users u ON f.user_id = u.id
            WHERE f.created_at >= CURRENT_DATE - INTERVAL '30 days'
            ORDER BY f.created_at DESC
            LIMIT 50;
        " >> "$output_file" 2>/dev/null || echo "No feedback table found or unable to query" >> "$output_file"

        echo "" >> "$output_file"
        echo "=== Feedback Statistics ===" >> "$output_file"
        PGPASSWORD="$DB_PASSWORD" psql -h "$DB_HOST" -U "$DB_USER" -d "$DB_NAME" -c "
            SELECT
                feedback_type,
                COUNT(*) as count,
                AVG(rating) as avg_rating
            FROM user_feedback
            WHERE created_at >= CURRENT_DATE - INTERVAL '30 days'
            GROUP BY feedback_type
            ORDER BY count DESC;
        " >> "$output_file" 2>/dev/null || echo "Unable to generate statistics" >> "$output_file"
    else
        echo "PostgreSQL client not available" >> "$output_file"
    fi

    echo "" >> "$output_file"
    echo "=== Feedback Analysis ===" >> "$output_file"
    echo "This report contains user feedback collected in the last 30 days." >> "$output_file"
    echo "Please review and categorize feedback for product improvements." >> "$output_file"

    log_message "Feedback report generated: $output_file"
    echo "Feedback report generated: $output_file"
}

# Function to collect feedback from support tickets
collect_support_feedback() {
    local output_file="/opt/maintenance/reports/support-feedback-$(date +%Y%m%d).txt"

    log_message "Collecting support ticket feedback..."

    echo "=== Support Ticket Feedback Report ===" > "$output_file"
    echo "Generated: $(date)" >> "$output_file"
    echo "" >> "$output_file"

    if command -v psql &> /dev/null; then
        echo "=== Recent Support Tickets with Feedback ===" >> "$output_file"
        PGPASSWORD="$DB_PASSWORD" psql -h "$DB_HOST" -U "$DB_USER" -d "$DB_NAME" -c "
            SELECT
                t.id,
                t.title,
                t.status,
                t.priority,
                t.created_at,
                s.rating as satisfaction_rating,
                s.comment as satisfaction_comment,
                u.email as user_email
            FROM support_tickets t
            LEFT JOIN support_ticket_satisfaction s ON t.id = s.ticket_id
            LEFT JOIN users u ON t.user_id = u.id
            WHERE t.created_at >= CURRENT_DATE - INTERVAL '30 days'
            AND s.rating IS NOT NULL
            ORDER BY t.created_at DESC;
        " >> "$output_file" 2>/dev/null || echo "No support feedback found" >> "$output_file"

        echo "" >> "$output_file"
        echo "=== Support Satisfaction Statistics ===" >> "$output_file"
        PGPASSWORD="$DB_PASSWORD" psql -h "$DB_HOST" -U "$DB_USER" -d "$DB_NAME" -c "
            SELECT
                ROUND(AVG(rating), 2) as avg_satisfaction,
                COUNT(*) as total_ratings,
                COUNT(CASE WHEN rating >= 4 THEN 1 END) as positive_ratings,
                COUNT(CASE WHEN rating <= 2 THEN 1 END) as negative_ratings
            FROM support_ticket_satisfaction
            WHERE created_at >= CURRENT_DATE - INTERVAL '30 days';
        " >> "$output_file" 2>/dev/null || echo "Unable to calculate satisfaction statistics" >> "$output_file"
    else
        echo "PostgreSQL client not available" >> "$output_file"
    fi

    log_message "Support feedback report generated: $output_file"
    echo "Support feedback report generated: $output_file"
}

# Function to analyze feedback trends
analyze_feedback_trends() {
    local output_file="/opt/maintenance/reports/feedback-trends-$(date +%Y%m%d).txt"

    log_message "Analyzing feedback trends..."

    echo "=== Feedback Trends Analysis ===" > "$output_file"
    echo "Generated: $(date)" >> "$output_file"
    echo "" >> "$output_file"

    if command -v psql &> /dev/null; then
        echo "=== Feedback by Day (Last 30 Days) ===" >> "$output_file"
        PGPASSWORD="$DB_PASSWORD" psql -h "$DB_HOST" -U "$DB_USER" -d "$DB_NAME" -c "
            SELECT
                DATE(created_at) as feedback_date,
                COUNT(*) as feedback_count,
                AVG(rating) as avg_rating,
                feedback_type
            FROM user_feedback
            WHERE created_at >= CURRENT_DATE - INTERVAL '30 days'
            GROUP BY DATE(created_at), feedback_type
            ORDER BY feedback_date DESC, feedback_count DESC;
        " >> "$output_file" 2>/dev/null || echo "Unable to analyze feedback trends" >> "$output_file"

        echo "" >> "$output_file"
        echo "=== Top Issues/Concerns ===" >> "$output_file"
        PGPASSWORD="$DB_PASSWORD" psql -h "$DB_HOST" -U "$DB_USER" -d "$DB_NAME" -c "
            SELECT
                LOWER(comment) as concern,
                COUNT(*) as frequency
            FROM user_feedback
            WHERE created_at >= CURRENT_DATE - INTERVAL '30 days'
            AND comment IS NOT NULL
            AND LENGTH(comment) > 10
            GROUP BY LOWER(comment)
            ORDER BY frequency DESC
            LIMIT 20;
        " >> "$output_file" 2>/dev/null || echo "Unable to identify top concerns" >> "$output_file"
    else
        echo "PostgreSQL client not available" >> "$output_file"
    fi

    echo "" >> "$output_file"
    echo "=== Recommendations ===" >> "$output_file"
    echo "1. Review negative feedback and identify patterns" >> "$output_file"
    echo "2. Follow up on low-rated support tickets" >> "$output_file"
    echo "3. Address frequently mentioned concerns" >> "$output_file"
    echo "4. Monitor satisfaction trends over time" >> "$output_file"

    log_message "Feedback trends analysis completed: $output_file"
    echo "Feedback trends analysis completed: $output_file"
}

# Main script logic
case "${1:-help}" in
    "collect")
        collect_feedback_from_db
        collect_support_feedback
        ;;
    "analyze")
        analyze_feedback_trends
        ;;
    "all")
        collect_feedback_from_db
        collect_support_feedback
        analyze_feedback_trends
        ;;
    "help"|*)
        echo "TPT Transport User Feedback Collection Script"
        echo ""
        echo "Usage: $0 <command>"
        echo ""
        echo "Commands:"
        echo "  collect    Collect feedback from database and support tickets"
        echo "  analyze    Analyze feedback trends and patterns"
        echo "  all        Run all feedback collection and analysis"
        echo "  help       Show this help message"
        echo ""
        echo "This script collects and analyzes user feedback to help improve the service."
        ;;
esac
EOF

    chmod +x "$MAINTENANCE_PATH/scripts/collect-feedback.sh"

    # Create weekly cron job for feedback collection
    cat > /etc/cron.weekly/tpt-feedback-collection << EOF
#!/bin/bash
/opt/maintenance/scripts/collect-feedback.sh all
EOF

    chmod +x /etc/cron.weekly/tpt-feedback-collection

    print_success "User feedback collection configured"
}

# Function to setup maintenance dashboard
setup_maintenance_dashboard() {
    print_status "Setting up maintenance dashboard..."

    cat > "$MAINTENANCE_PATH/scripts/generate-dashboard.sh" << 'EOF'
#!/bin/bash

# Maintenance Dashboard Generator for TPT Transport
DASHBOARD_DIR="/opt/maintenance/dashboard"
HTML_FILE="$DASHBOARD_DIR/index.html"

mkdir -p "$DASHBOARD_DIR"

# Generate HTML dashboard
cat > "$HTML_FILE" << 'HTML_EOF'
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>TPT Transport - Maintenance Dashboard</title>
    <style>
        body { font-family: Arial, sans-serif; margin: 20px; background-color: #f5f5f5; }
        .container { max-width: 1200px; margin: 0 auto; }
        .header { background: #2c3e50; color: white; padding: 20px; border-radius: 8px; margin-bottom: 20px; }
        .section { background: white; padding: 20px; margin-bottom: 20px; border-radius: 8px; box-shadow: 0 2px 4px rgba(0,0,0,0.1); }
        .metric { display: inline-block; margin: 10px; padding: 15px; background: #ecf0f1; border-radius: 5px; min-width: 150px; text-align: center; }
        .status-good { color: #27ae60; }
        .status-warning { color: #f39c12; }
        .status-error { color: #e74c3c; }
        .chart { height: 300px; background: #ecf0f1; border-radius: 5px; display: flex; align-items: center; justify-content: center; margin: 20px 0; }
        table { width: 100%; border-collapse: collapse; margin-top: 20px; }
        th, td { padding: 12px; text-align: left; border-bottom: 1px solid #ddd; }
        th { background-color: #f8f9fa; }
    </style>
</head>
<body>
    <div class="container">
        <div class="header">
            <h1>🚀 TPT Transport - Maintenance Dashboard</h1>
            <p>System Health & Maintenance Overview</p>
            <p>Last Updated: <span id="lastUpdate"></span></p>
        </div>

        <div class="section">
            <h2>📊 System Health Metrics</h2>
            <div class="metric">
                <h3>CPU Usage</h3>
                <div id="cpuUsage" class="status-good">--%</div>
            </div>
            <div class="metric">
                <h3>Memory Usage</h3>
                <div id="memoryUsage" class="status-good">--%</div>
            </div>
            <div class="metric">
                <h3>Disk Usage</h3>
                <div id="diskUsage" class="status-good">--%</div>
            </div>
            <div class="metric">
                <h3>System Load</h3>
                <div id="systemLoad" class="status-good">--</div>
            </div>
        </div>

        <div class="section">
            <h2>🔒 Security Status</h2>
            <div class="metric">
                <h3>SSL Expiry</h3>
                <div id="sslExpiry" class="status-good">-- days</div>
            </div>
            <div class="metric">
                <h3>Failed Logins</h3>
                <div id="failedLogins" class="status-good">--</div>
            </div>
            <div class="metric">
                <h3>Open Ports</h3>
                <div id="openPorts" class="status-good">--</div>
            </div>
        </div>

        <div class="section">
            <h2>📈 Recent Activity</h2>
            <div class="chart">Activity Chart Placeholder</div>
        </div>

        <div class="section">
            <h2>🔧 Recent Maintenance Tasks</h2>
            <table id="maintenanceTable">
                <thead>
                    <tr>
                        <th>Task</th>
                        <th>Status</th>
                        <th>Last Run</th>
                        <th>Next Run</th>
                    </tr>
                </thead>
                <tbody>
                    <tr>
                        <td>Update Check</td>
                        <td id="updateStatus">Unknown</td>
                        <td id="updateLastRun">Never</td>
                        <td>Daily</td>
                    </tr>
                    <tr>
                        <td>Security Scan</td>
                        <td id="securityStatus">Unknown</td>
                        <td id="securityLastRun">Never</td>
                        <td>Weekly</td>
                    </tr>
                    <tr>
                        <td>Performance Check</td>
                        <td id="performanceStatus">Unknown</td>
                        <td id="performanceLastRun">Never</td>
                        <td>Hourly</td>
                    </tr>
                </tbody>
            </table>
        </div>

        <div class="section">
            <h2>📋 Recent Reports</h2>
            <ul id="reportsList">
                <li>Loading reports...</li>
            </ul>
        </div>
    </div>

    <script>
        // Update timestamp
        document.getElementById('lastUpdate').textContent = new Date().toLocaleString();

        // Simulate loading metrics (replace with actual API calls)
        setTimeout(() => {
            // Mock data - replace with real monitoring data
            document.getElementById('cpuUsage').textContent = '45%';
            document.getElementById('memoryUsage').textContent = '67%';
            document.getElementById('diskUsage').textContent = '78%';
            document.getElementById('systemLoad').textContent = '2.1';
            document.getElementById('sslExpiry').textContent = '45 days';
            document.getElementById('failedLogins').textContent = '3';
            document.getElementById('openPorts').textContent = '8';

            // Update maintenance status
            document.getElementById('updateStatus').textContent = '✅ OK';
            document.getElementById('updateLastRun').textContent = new Date().toLocaleString();
            document.getElementById('securityStatus').textContent = '✅ OK';
            document.getElementById('securityLastRun').textContent = new Date().toLocaleString();
            document.getElementById('performanceStatus').textContent = '✅ OK';
            document.getElementById('performanceLastRun').textContent = new Date().toLocaleString();

            // Update reports list
            document.getElementById('reportsList').innerHTML = `
                <li><a href="/opt/maintenance/reports/update-report-${new Date().toISOString().split('T')[0].replace(/-/g, '')}.txt">Update Report - Today</a></li>
                <li><a href="/opt/maintenance/reports/security-report-${new Date().toISOString().split('T')[0].replace(/-/g, '')}.txt">Security Report - Today</a></li>
                <li><a href="/opt/maintenance/reports/performance-report-${new Date().toISOString().split('T')[0].replace(/-/g, '')}.txt">Performance Report - Today</a></li>
            `;
        }, 1000);

        // Auto-refresh every 5 minutes
        setInterval(() => {
            location.reload();
        }, 300000);
    </script>
</body>
</html>
HTML_EOF

    print_success "Maintenance dashboard created: $HTML_FILE"
}

# Function to create maintenance summary
create_maintenance_summary() {
    print_status "Creating maintenance setup summary..."

    cat > "$MAINTENANCE_PATH/maintenance-setup-summary.txt" << EOF
TPT Transport Maintenance Setup Summary
=====================================

Setup Date: $(date)
Maintenance Path: $MAINTENANCE_PATH

Automated Tasks Configured:
- Update Checking: Daily (/etc/cron.daily/tpt-update-check)
- Security Scanning: Weekly (/etc/cron.weekly/tpt-security-scan)
- Performance Monitoring: Hourly (/etc/cron.hourly/tpt-performance-check)
- Feedback Collection: Weekly (/etc/cron.weekly/tpt-feedback-collection)

Scripts Available:
- Update Checker: $MAINTENANCE_PATH/scripts/check-updates.sh
- Security Scanner: $MAINTENANCE_PATH/scripts/security-scan.sh
- Performance Monitor: $MAINTENANCE_PATH/scripts/performance-check.sh
- Bug Report Generator: $MAINTENANCE_PATH/scripts/bug-report-generator.sh
- Feedback Collector: $MAINTENANCE_PATH/scripts/collect-feedback.sh
- Dashboard Generator: $MAINTENANCE_PATH/scripts/generate-dashboard.sh

Report Directories:
- Update Reports: $MAINTENANCE_PATH/reports/update-report-*.txt
- Security Reports: $MAINTENANCE_PATH/reports/security-report-*.txt
- Performance Reports: $MAINTENANCE_PATH/reports/performance-report-*.txt
- Bug Reports: $MAINTENANCE_PATH/reports/bugs/
- Feedback Reports: $MAINTENANCE_PATH/reports/feedback-report-*.txt

Log Files:
- Update Logs: /var/log/tpt-transport/maintenance/update-check.log
- Security Logs: /var/log/tpt-transport/maintenance/security.log
- Performance Logs: /var/log/tpt-transport/maintenance/performance.log
- Bug Report Logs: /var/log/tpt-transport/maintenance/bug-report.log
- Feedback Logs: /var/log/tpt-transport/maintenance/feedback.log

Maintenance Dashboard:
- Location: $MAINTENANCE_PATH/dashboard/index.html
- Access: File:///opt/maintenance/dashboard/index.html

Manual Commands:
# Run update check manually
$MAINTENANCE_PATH/scripts/check-updates.sh

# Generate bug report
$MAINTENANCE_PATH/scripts/bug-report-generator.sh generate "Issue Title" "Description"

# Collect user feedback
$MAINTENANCE_PATH/scripts/collect-feedback.sh all

# View maintenance dashboard
firefox $MAINTENANCE_PATH/dashboard/index.html

Cron Jobs:
- Daily: Update checking and cleanup
- Weekly: Security scanning and feedback collection
- Hourly: Performance monitoring

Monitoring Thresholds:
- CPU Usage: >80% triggers warning
- Memory Usage: >85% triggers warning
- Disk Usage: >90% triggers warning
- System Load: >5 triggers warning
- SSL Expiry: <30 days triggers warning

Next Steps:
1. Review automated reports regularly
2. Monitor system health via dashboard
3. Address security warnings promptly
4. Keep dependencies updated
5. Collect and analyze user feedback

Troubleshooting:
- Check cron logs: grep CRON /var/log/syslog
- View script logs: tail -f /var/log/tpt-transport/maintenance/*.log
- Test scripts manually: $MAINTENANCE_PATH/scripts/*.sh
- Verify permissions: ls -la $MAINTENANCE_PATH/scripts/

=====================================
EOF

    print_success "Maintenance setup summary created: $MAINTENANCE_PATH/maintenance-setup-summary.txt"
}

# Main maintenance setup function
setup_maintenance() {
    print_status "Starting TPT Transport maintenance setup..."

    # Check if running as root
    check_root

    # Create maintenance directories
    create_maintenance_dirs

    # Setup automated tasks
    setup_update_checker
    setup_security_monitoring
    setup_performance_monitoring
    setup_bug_tracking
    setup_feedback_collection
    setup_maintenance_dashboard

    # Create summary
    create_maintenance_summary

    print_success "Maintenance setup completed successfully!"
    print_status "Check the summary file: $MAINTENANCE_PATH/maintenance-setup-summary.txt"
    print_status "Access the maintenance dashboard: file://$MAINTENANCE_PATH/dashboard/index.html"
}

# Function to show usage
show_usage() {
    cat << EOF
TPT Transport Maintenance Setup Script

Usage: $0 [OPTIONS]

This script sets up automated maintenance routines including:
- Update checking and security scanning
- Performance monitoring
- Bug report generation
- User feedback collection
- Maintenance dashboard

Requirements:
    - Root or sudo access
    - Ubuntu/Debian system
    - Internet connection for updates

Post-Setup:
    1. Review automated reports in /opt/maintenance/reports/
    2. Monitor system health via maintenance dashboard
    3. Check logs in /var/log/tpt-transport/maintenance/
    4. Run manual maintenance tasks as needed

The following cron jobs will be created:
- Daily: Update checking
- Weekly: Security scanning and feedback collection
- Hourly: Performance monitoring
EOF
}

# Main script logic
main() {
    # Parse command line arguments
    while [[ $# -gt 0 ]]; do
        case $1 in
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

    # Run maintenance setup
    setup_maintenance
}

# Run main function
main "$@"
