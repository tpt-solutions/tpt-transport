#!/bin/bash

# TPT Transport Backup and Disaster Recovery Script
# This script handles automated backups and disaster recovery

set -e

# Colors for output
RED='\033[0;31m'
GREEN='\033[0;32m'
YELLOW='\033[1;33m'
BLUE='\033[0;34m'
NC='\033[0m' # No Color

# Configuration
PROJECT_NAME="tpt-transport"
BACKUP_ROOT="/var/backups/$PROJECT_NAME"
LOG_FILE="/var/log/tpt-transport/backup.log"
RETENTION_DAYS=30
MAX_BACKUPS=10

# Database configuration
DB_HOST=${DB_HOST:-"localhost"}
DB_PORT=${DB_PORT:-"5432"}
DB_NAME=${DB_NAME:-"tpt_transport_prod"}
DB_USER=${DB_USER:-"tpt_user"}

# AWS S3 configuration (optional)
S3_BUCKET=${S3_BUCKET:-""}
AWS_REGION=${AWS_REGION:-"us-east-1"}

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

# Function to log messages
log_message() {
    local level="$1"
    local message="$2"
    local timestamp=$(date '+%Y-%m-%d %H:%M:%S')
    echo "$timestamp [$level] $message" >> "$LOG_FILE"
    echo "$timestamp [$level] $message"
}

# Function to create backup directory structure
create_backup_dirs() {
    print_status "Creating backup directory structure..."

    mkdir -p "$BACKUP_ROOT/daily"
    mkdir -p "$BACKUP_ROOT/weekly"
    mkdir -p "$BACKUP_ROOT/monthly"
    mkdir -p "$BACKUP_ROOT/logs"

    # Set proper permissions
    chown -R root:root "$BACKUP_ROOT"
    chmod -R 700 "$BACKUP_ROOT"

    print_success "Backup directories created"
}

# Function to backup PostgreSQL database
backup_database() {
    print_status "Backing up PostgreSQL database..."

    local timestamp=$(date +%Y%m%d_%H%M%S)
    local backup_file="$BACKUP_ROOT/daily/database_$timestamp.sql.gz"

    log_message "INFO" "Starting database backup: $backup_file"

    # Create database dump with compression
    if PGPASSWORD="$DB_PASSWORD" pg_dump \
        -h "$DB_HOST" \
        -p "$DB_PORT" \
        -U "$DB_USER" \
        -d "$DB_NAME" \
        --no-password \
        --format=custom \
        --compress=9 \
        --verbose \
        --file="$backup_file.tmp" 2>> "$LOG_FILE"; then

        # Move temporary file to final location
        mv "$backup_file.tmp" "$backup_file"

        # Get backup size
        local size=$(du -h "$backup_file" | cut -f1)
        log_message "INFO" "Database backup completed: $backup_file ($size)"

        print_success "Database backup completed: $size"

        # Upload to S3 if configured
        if [ -n "$S3_BUCKET" ]; then
            upload_to_s3 "$backup_file" "database/"
        fi

        echo "$backup_file"

    else
        log_message "ERROR" "Database backup failed"
        print_error "Database backup failed"
        return 1
    fi
}

# Function to backup application files
backup_files() {
    print_status "Backing up application files..."

    local timestamp=$(date +%Y%m%d_%H%M%S)
    local backup_file="$BACKUP_ROOT/daily/files_$timestamp.tar.gz"

    log_message "INFO" "Starting file backup: $backup_file"

    # Create file backup, excluding unnecessary directories
    if tar -czf "$backup_file" \
        --exclude='*.log' \
        --exclude='*.tmp' \
        --exclude='.git' \
        --exclude='node_modules' \
        --exclude='.DS_Store' \
        --exclude='*.swp' \
        --exclude='*.swo' \
        --exclude='vendor' \
        --exclude='storage/logs/*' \
        --exclude='storage/cache/*' \
        /var/www/$PROJECT_NAME 2>> "$LOG_FILE"; then

        # Get backup size
        local size=$(du -h "$backup_file" | cut -f1)
        log_message "INFO" "File backup completed: $backup_file ($size)"

        print_success "File backup completed: $size"

        # Upload to S3 if configured
        if [ -n "$S3_BUCKET" ]; then
            upload_to_s3 "$backup_file" "files/"
        fi

        echo "$backup_file"

    else
        log_message "ERROR" "File backup failed"
        print_error "File backup failed"
        return 1
    fi
}

# Function to backup Redis data
backup_redis() {
    print_status "Backing up Redis data..."

    local timestamp=$(date +%Y%m%d_%H%M%S)
    local backup_file="$BACKUP_ROOT/daily/redis_$timestamp.rdb"

    log_message "INFO" "Starting Redis backup: $backup_file"

    # Copy Redis dump file
    if cp /var/lib/redis/dump.rdb "$backup_file" 2>> "$LOG_FILE"; then
        # Get backup size
        local size=$(du -h "$backup_file" | cut -f1)
        log_message "INFO" "Redis backup completed: $backup_file ($size)"

        print_success "Redis backup completed: $size"

        # Upload to S3 if configured
        if [ -n "$S3_BUCKET" ]; then
            upload_to_s3 "$backup_file" "redis/"
        fi

        echo "$backup_file"

    else
        log_message "WARNING" "Redis backup failed or no dump file available"
        print_warning "Redis backup failed or no dump file available"
        return 1
    fi
}

# Function to backup configuration files
backup_configs() {
    print_status "Backing up configuration files..."

    local timestamp=$(date +%Y%m%d_%H%M%S)
    local backup_file="$BACKUP_ROOT/daily/configs_$timestamp.tar.gz"

    log_message "INFO" "Starting config backup: $backup_file"

    # Create temporary directory for configs
    local temp_dir=$(mktemp -d)
    mkdir -p "$temp_dir/configs"

    # Copy important configuration files
    cp -r /etc/nginx/sites-available/$PROJECT_NAME "$temp_dir/configs/" 2>/dev/null || true
    cp -r /etc/php/8.3/fpm/pool.d/www.conf "$temp_dir/configs/" 2>/dev/null || true
    cp -r /etc/postgresql/13/main/postgresql.conf "$temp_dir/configs/" 2>/dev/null || true
    cp -r /etc/redis/redis.conf "$temp_dir/configs/" 2>/dev/null || true
    cp -r /var/www/$PROJECT_NAME/backend/config/*.php "$temp_dir/configs/" 2>/dev/null || true

    # Create archive
    if tar -czf "$backup_file" -C "$temp_dir" configs 2>> "$LOG_FILE"; then
        # Clean up temp directory
        rm -rf "$temp_dir"

        # Get backup size
        local size=$(du -h "$backup_file" | cut -f1)
        log_message "INFO" "Config backup completed: $backup_file ($size)"

        print_success "Config backup completed: $size"

        # Upload to S3 if configured
        if [ -n "$S3_BUCKET" ]; then
            upload_to_s3 "$backup_file" "configs/"
        fi

        echo "$backup_file"

    else
        rm -rf "$temp_dir"
        log_message "ERROR" "Config backup failed"
        print_error "Config backup failed"
        return 1
    fi
}

# Function to upload to S3
upload_to_s3() {
    local file_path="$1"
    local s3_prefix="$2"

    if [ -n "$S3_BUCKET" ] && command -v aws &> /dev/null; then
        print_status "Uploading $file_path to S3..."

        if aws s3 cp "$file_path" "s3://$S3_BUCKET/$s3_prefix" --region "$AWS_REGION" 2>> "$LOG_FILE"; then
            log_message "INFO" "S3 upload successful: $file_path -> s3://$S3_BUCKET/$s3_prefix"
            print_success "Uploaded to S3: $s3_prefix$(basename "$file_path")"
        else
            log_message "WARNING" "S3 upload failed: $file_path"
            print_warning "S3 upload failed"
        fi
    fi
}

# Function to clean up old backups
cleanup_old_backups() {
    print_status "Cleaning up old backups..."

    local cleaned_count=0

    # Clean up daily backups older than retention period
    find "$BACKUP_ROOT/daily" -name "*.gz" -o -name "*.rdb" -o -name "*.sql" | \
    while read -r file; do
        if [ $(stat -c%s "$file") -gt 0 ] && [ $(find "$file" -mtime +$RETENTION_DAYS | wc -l) -gt 0 ]; then
            log_message "INFO" "Removing old backup: $file"
            rm -f "$file"
            ((cleaned_count++))
        fi
    done

    # Keep only the most recent MAX_BACKUPS in each category
    for backup_type in daily weekly monthly; do
        local count=$(find "$BACKUP_ROOT/$backup_type" -maxdepth 1 -type f | wc -l)
        if [ "$count" -gt "$MAX_BACKUPS" ]; then
            find "$BACKUP_ROOT/$backup_type" -maxdepth 1 -type f -printf '%T@ %p\n' | \
            sort -n | head -n -$MAX_BACKUPS | cut -d' ' -f2- | \
            xargs -r rm -f
            ((cleaned_count += MAX_BACKUPS - count + $(find "$BACKUP_ROOT/$backup_type" -maxdepth 1 -type f | wc -l)))
        fi
    done

    if [ "$cleaned_count" -gt 0 ]; then
        log_message "INFO" "Cleaned up $cleaned_count old backup files"
        print_success "Cleaned up $cleaned_count old backup files"
    else
        print_status "No old backups to clean up"
    fi
}

# Function to verify backup integrity
verify_backup() {
    local backup_file="$1"
    local backup_type="$2"

    print_status "Verifying backup integrity: $(basename "$backup_file")"

    case "$backup_type" in
        "database")
            # For PostgreSQL custom format, we can check if it's a valid archive
            if pg_restore --list "$backup_file" &>/dev/null; then
                log_message "INFO" "Database backup integrity verified: $backup_file"
                print_success "Database backup integrity verified"
                return 0
            else
                log_message "ERROR" "Database backup integrity check failed: $backup_file"
                print_error "Database backup integrity check failed"
                return 1
            fi
            ;;
        "files")
            # For tar.gz files, check if we can list contents
            if tar -tzf "$backup_file" &>/dev/null; then
                log_message "INFO" "File backup integrity verified: $backup_file"
                print_success "File backup integrity verified"
                return 0
            else
                log_message "ERROR" "File backup integrity check failed: $backup_file"
                print_error "File backup integrity check failed"
                return 1
            fi
            ;;
        *)
            log_message "INFO" "Backup integrity check skipped for type: $backup_type"
            print_status "Backup integrity check skipped"
            return 0
            ;;
    esac
}

# Function to create backup manifest
create_manifest() {
    local manifest_file="$BACKUP_ROOT/daily/manifest_$(date +%Y%m%d_%H%M%S).txt"

    print_status "Creating backup manifest..."

    {
        echo "TPT Transport Backup Manifest"
        echo "Generated: $(date)"
        echo "Server: $(hostname)"
        echo ""
        echo "Database Backups:"
        find "$BACKUP_ROOT/daily" -name "database_*.sql.gz" -exec ls -lh {} \; 2>/dev/null || echo "None found"
        echo ""
        echo "File Backups:"
        find "$BACKUP_ROOT/daily" -name "files_*.tar.gz" -exec ls -lh {} \; 2>/dev/null || echo "None found"
        echo ""
        echo "Redis Backups:"
        find "$BACKUP_ROOT/daily" -name "redis_*.rdb" -exec ls -lh {} \; 2>/dev/null || echo "None found"
        echo ""
        echo "Config Backups:"
        find "$BACKUP_ROOT/daily" -name "configs_*.tar.gz" -exec ls -lh {} \; 2>/dev/null || echo "None found"
        echo ""
        echo "Disk Usage:"
        df -h "$BACKUP_ROOT" | tail -1
    } > "$manifest_file"

    log_message "INFO" "Backup manifest created: $manifest_file"
    print_success "Backup manifest created"
}

# Function to perform disaster recovery test
test_recovery() {
    print_status "Performing disaster recovery test..."

    # This is a simplified test - in production, you'd want more comprehensive testing
    local test_db="tpt_recovery_test_$(date +%s)"

    # Test database recovery
    if [ -n "$(find "$BACKUP_ROOT/daily" -name "database_*.sql.gz" | head -1)" ]; then
        local latest_backup=$(find "$BACKUP_ROOT/daily" -name "database_*.sql.gz" | head -1)

        log_message "INFO" "Testing database recovery with: $latest_backup"

        # Create test database
        sudo -u postgres createdb "$test_db" 2>/dev/null || true

        # Attempt restore (this would be more complex in production)
        if PGPASSWORD="$DB_PASSWORD" pg_restore \
            -h "$DB_HOST" \
            -p "$DB_PORT" \
            -U "$DB_USER" \
            -d "$test_db" \
            --no-password \
            "$latest_backup" 2>> "$LOG_FILE"; then

            log_message "INFO" "Database recovery test successful"
            print_success "Database recovery test successful"

            # Clean up test database
            sudo -u postgres dropdb "$test_db" 2>/dev/null || true

        else
            log_message "ERROR" "Database recovery test failed"
            print_error "Database recovery test failed"
        fi
    else
        log_message "WARNING" "No database backups found for recovery test"
        print_warning "No database backups found for recovery test"
    fi
}

# Function to send backup report
send_report() {
    print_status "Sending backup report..."

    local report_file="$BACKUP_ROOT/logs/report_$(date +%Y%m%d).txt"

    # Generate report
    {
        echo "TPT Transport Backup Report - $(date)"
        echo "====================================="
        echo ""
        echo "Backup Status: $([ $? -eq 0 ] && echo "SUCCESS" || echo "FAILED")"
        echo ""
        echo "Recent Backups:"
        find "$BACKUP_ROOT/daily" -type f -printf '%T@ %p\n' | sort -n | tail -10 | while read -r mtime file; do
            printf "  %s: %s\n" "$(date -d "@$mtime" '+%Y-%m-%d %H:%M')" "$(basename "$file")"
        done
        echo ""
        echo "Storage Usage:"
        du -sh "$BACKUP_ROOT"/*
        echo ""
        echo "System Health:"
        echo "  Load Average: $(uptime | awk -F'load average:' '{ print $2 }')"
        echo "  Disk Usage: $(df / | tail -1 | awk '{print $5}')"
        echo "  Memory Usage: $(free | grep Mem | awk '{printf "%.1f%%", $3/$2 * 100.0}')"
    } > "$report_file"

    # Send email if configured
    if command -v mail &> /dev/null && [ -n "$EMAIL_RECIPIENTS" ]; then
        mail -s "TPT Transport Backup Report - $(date +%Y-%m-%d)" "$EMAIL_RECIPIENTS" < "$report_file"
        log_message "INFO" "Backup report sent via email"
    fi

    log_message "INFO" "Backup report generated: $report_file"
    print_success "Backup report generated"
}

# Main backup function
perform_backup() {
    print_status "Starting TPT Transport backup process..."

    local start_time=$(date +%s)
    local backup_files=()

    # Create backup directories
    create_backup_dirs

    # Perform backups
    local db_backup=$(backup_database)
    [ -n "$db_backup" ] && backup_files+=("$db_backup")

    local file_backup=$(backup_files)
    [ -n "$file_backup" ] && backup_files+=("$file_backup")

    local redis_backup=$(backup_redis)
    [ -n "$redis_backup" ] && backup_files+=("$redis_backup")

    local config_backup=$(backup_configs)
    [ -n "$config_backup" ] && backup_files+=("$config_backup")

    # Verify backups
    for backup_file in "${backup_files[@]}"; do
        if [[ "$backup_file" == *"database"* ]]; then
            verify_backup "$backup_file" "database"
        elif [[ "$backup_file" == *"files"* ]]; then
            verify_backup "$backup_file" "files"
        fi
    done

    # Create manifest
    create_manifest

    # Clean up old backups
    cleanup_old_backups

    # Calculate duration
    local end_time=$(date +%s)
    local duration=$((end_time - start_time))

    log_message "INFO" "Backup process completed in ${duration}s"
    print_success "Backup process completed in ${duration}s"

    # Send report
    send_report
}

# Recovery function
perform_recovery() {
    local backup_type="$1"
    local backup_file="$2"
    local target_location="$3"

    print_status "Starting TPT Transport recovery process..."

    case "$backup_type" in
        "database")
            print_status "Recovering database from: $backup_file"

            if [ -z "$target_location" ]; then
                target_location="$DB_NAME"
            fi

            # Create target database if it doesn't exist
            sudo -u postgres createdb "$target_location" 2>/dev/null || true

            # Restore database
            if PGPASSWORD="$DB_PASSWORD" pg_restore \
                -h "$DB_HOST" \
                -p "$DB_PORT" \
                -U "$DB_USER" \
                -d "$target_location" \
                --no-password \
                --clean \
                --if-exists \
                "$backup_file"; then

                log_message "INFO" "Database recovery successful: $backup_file -> $target_location"
                print_success "Database recovery successful"

            else
                log_message "ERROR" "Database recovery failed"
                print_error "Database recovery failed"
                return 1
            fi
            ;;

        "files")
            print_status "Recovering files from: $backup_file"

            if [ -z "$target_location" ]; then
                target_location="/var/www/$PROJECT_NAME"
            fi

            # Create target directory
            mkdir -p "$target_location"

            # Extract files
            if tar -xzf "$backup_file" -C "$target_location" --strip-components=1; then
                log_message "INFO" "File recovery successful: $backup_file -> $target_location"
                print_success "File recovery successful"

            else
                log_message "ERROR" "File recovery failed"
                print_error "File recovery failed"
                return 1
            fi
            ;;

        *)
            print_error "Unknown recovery type: $backup_type"
            echo "Supported types: database, files"
            return 1
            ;;
    esac
}

# Function to list available backups
list_backups() {
    print_status "Available backups:"

    echo "Database backups:"
    find "$BACKUP_ROOT" -name "database_*.sql.gz" -exec ls -lh {} \; 2>/dev/null | head -10

    echo ""
    echo "File backups:"
    find "$BACKUP_ROOT" -name "files_*.tar.gz" -exec ls -lh {} \; 2>/dev/null | head -10

    echo ""
    echo "Redis backups:"
    find "$BACKUP_ROOT" -name "redis_*.rdb" -exec ls -lh {} \; 2>/dev/null | head -10

    echo ""
    echo "Configuration backups:"
    find "$BACKUP_ROOT" -name "configs_*.tar.gz" -exec ls -lh {} \; 2>/dev/null | head -10
}

# Function to show usage
show_usage() {
    cat << EOF
TPT Transport Backup and Recovery Script

Usage: $0 [COMMAND] [OPTIONS]

Commands:
    backup              Perform full backup
    recovery TYPE FILE  Recover from backup
    list                List available backups
    test                Test disaster recovery
    cleanup             Clean up old backups only

Recovery Types:
    database            PostgreSQL database recovery
    files               Application files recovery

Options:
    --target LOCATION   Target location for recovery
    --help, -h          Show this help message

Examples:
    $0 backup
    $0 recovery database /path/to/backup.sql.gz
    $0 recovery files /path/to/backup.tar.gz --target /var/www/new-location
    $0 list
    $0 test

Configuration:
    Set the following environment variables or modify the script:
    - DB_HOST: Database host (default: localhost)
    - DB_PORT: Database port (default: 5432)
    - DB_NAME: Database name (default: tpt_transport_prod)
    - DB_USER: Database user (default: tpt_user)
    - DB_PASSWORD: Database password (required)
    - S3_BUCKET: S3 bucket for offsite backups (optional)
    - EMAIL_RECIPIENTS: Email for notifications (optional)
EOF
}

# Main script logic
main() {
    # Parse command line arguments
    case "${1:-backup}" in
        "backup")
            perform_backup
            ;;
        "recovery")
            if [ $# -lt 3 ]; then
                print_error "Recovery requires type and file arguments"
                echo "Usage: $0 recovery <type> <file> [--target location]"
                exit 1
            fi

            local recovery_type="$2"
            local backup_file="$3"
            local target_location=""

            shift 3
            while [[ $# -gt 0 ]]; do
                case $1 in
                    --target)
                        target_location="$2"
                        shift 2
                        ;;
                    *)
                        print_error "Unknown option: $1"
                        exit 1
                        ;;
                esac
            done

            perform_recovery "$recovery_type" "$backup_file" "$target_location"
            ;;
        "list")
            list_backups
            ;;
        "test")
            test_recovery
            ;;
        "cleanup")
            cleanup_old_backups
            ;;
        --help|-h)
            show_usage
            exit 0
            ;;
        *)
            print_error "Unknown command: $1"
            show_usage
            exit 1
            ;;
    esac
}

# Run main function
main "$@"
