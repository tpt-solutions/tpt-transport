#!/bin/bash

# TPT Transport Deployment Automation Script
# This script handles automated deployment to production/staging environments

set -e

# Colors for output
RED='\033[0;31m'
GREEN='\033[0;32m'
YELLOW='\033[1;33m'
BLUE='\033[0;34m'
NC='\033[0m' # No Color

# Configuration
PROJECT_NAME="tpt-transport"
DEPLOY_ENV=${DEPLOY_ENV:-"staging"}
DEPLOY_USER=${DEPLOY_USER:-"deploy"}
DEPLOY_HOST=${DEPLOY_HOST:-""}
DEPLOY_PATH=${DEPLOY_PATH:-"/var/www/$PROJECT_NAME"}
BACKUP_ON_DEPLOY=${BACKUP_ON_DEPLOY:-true}

# Local paths
PROJECT_ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
BUILD_DIR="$PROJECT_ROOT/build"
DIST_DIR="$BUILD_DIR/dist"

# Remote paths
REMOTE_BACKUP_DIR="/var/backups/$PROJECT_NAME/pre-deploy"
REMOTE_DEPLOY_DIR="$DEPLOY_PATH"
REMOTE_SHARED_DIR="$DEPLOY_PATH/shared"
REMOTE_CURRENT_DIR="$DEPLOY_PATH/current"
REMOTE_RELEASES_DIR="$DEPLOY_PATH/releases"

# Database configuration
DB_HOST=${DB_HOST:-"localhost"}
DB_PORT=${DB_PORT:-"5432"}
DB_NAME=${DB_NAME:-"tpt_transport_$DEPLOY_ENV"}
DB_USER=${DB_USER:-"tpt_user"}

# Slack webhook for notifications (optional)
SLACK_WEBHOOK=${SLACK_WEBHOOK:-""}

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

# Function to log deployment
log_deployment() {
    local level="$1"
    local message="$2"
    local timestamp=$(date '+%Y-%m-%d %H:%M:%S')
    echo "$timestamp [$level] $message" >> "$PROJECT_ROOT/deploy.log"
    echo "$timestamp [$level] $message"
}

# Function to send Slack notification
send_slack_notification() {
    local message="$1"
    local color="$2"

    if [ -n "$SLACK_WEBHOOK" ]; then
        curl -X POST -H 'Content-type: application/json' \
            --data "{\"text\":\"$message\",\"color\":\"$color\"}" \
            "$SLACK_WEBHOOK" 2>/dev/null || true
    fi
}

# Function to validate deployment prerequisites
validate_prerequisites() {
    print_status "Validating deployment prerequisites..."

    # Check if we're in the correct directory
    if [ ! -f "$PROJECT_ROOT/backend/composer.json" ]; then
        print_error "Not in project root directory"
        exit 1
    fi

    # Check if deployment host is configured
    if [ -z "$DEPLOY_HOST" ]; then
        print_error "DEPLOY_HOST is not configured"
        exit 1
    fi

    # Check SSH connection
    if ! ssh -o ConnectTimeout=10 -o StrictHostKeyChecking=no "$DEPLOY_USER@$DEPLOY_HOST" "echo 'SSH connection successful'" 2>/dev/null; then
        print_error "Cannot connect to deployment server via SSH"
        exit 1
    fi

    # Check if git is clean (unless forced)
    if [ "$FORCE_DEPLOY" != "true" ] && [ -n "$(git status --porcelain)" ]; then
        print_error "Working directory is not clean. Commit changes or use --force"
        git status --short
        exit 1
    fi

    print_success "Prerequisites validation passed"
}

# Function to prepare build artifacts
prepare_build() {
    print_status "Preparing build artifacts..."

    # Clean build directory
    rm -rf "$BUILD_DIR"
    mkdir -p "$DIST_DIR"

    # Copy source files
    cp -r "$PROJECT_ROOT" "$DIST_DIR/"

    # Remove unnecessary files
    cd "$DIST_DIR"
    rm -rf .git
    rm -rf node_modules
    rm -rf vendor
    rm -rf tests
    rm -rf *.log
    rm -rf .env*
    rm -rf .DS_Store
    rm -rf *.tmp
    rm -rf storage/logs/*
    rm -rf storage/cache/*

    # Install production dependencies
    if [ -f "backend/composer.json" ]; then
        cd backend
        composer install --no-dev --optimize-autoloader --no-scripts
        cd ..
    fi

    # Build frontend assets
    if [ -f "frontend/passenger/package.json" ]; then
        cd frontend/passenger
        npm ci --only=production
        npm run build
        cd ../..
    fi

    if [ -f "frontend/driver/package.json" ]; then
        cd frontend/driver
        npm ci --only=production
        npm run build
        cd ../..
    fi

    if [ -f "admin/package.json" ]; then
        cd admin
        npm ci --only=production
        npm run build
        cd ..
    fi

    # Create deployment package
    local timestamp=$(date +%Y%m%d_%H%M%S)
    local package_name="${PROJECT_NAME}_${timestamp}.tar.gz"

    cd "$PROJECT_ROOT"
    tar -czf "$BUILD_DIR/$package_name" -C "$DIST_DIR" .

    print_success "Build artifacts prepared: $package_name"
    echo "$BUILD_DIR/$package_name"
}

# Function to create pre-deployment backup
create_pre_deploy_backup() {
    print_status "Creating pre-deployment backup..."

    ssh "$DEPLOY_USER@$DEPLOY_HOST" bash << EOF
        set -e

        # Create backup directory
        mkdir -p "$REMOTE_BACKUP_DIR"

        # Backup current deployment
        if [ -d "$REMOTE_CURRENT_DIR" ]; then
            timestamp=\$(date +%Y%m%d_%H%M%S)
            backup_file="$REMOTE_BACKUP_DIR/pre_deploy_\${timestamp}.tar.gz"

            cd "$REMOTE_DEPLOY_DIR"
            tar -czf "\$backup_file" current/

            echo "Pre-deployment backup created: \$backup_file"
        else
            echo "No existing deployment found, skipping backup"
        fi

        # Backup database
        if command -v pg_dump &> /dev/null; then
            timestamp=\$(date +%Y%m%d_%H%M%S)
            db_backup="$REMOTE_BACKUP_DIR/database_pre_deploy_\${timestamp}.sql.gz"

            PGPASSWORD="$DB_PASSWORD" pg_dump \
                -h "$DB_HOST" \
                -p "$DB_PORT" \
                -U "$DB_USER" \
                -d "$DB_NAME" \
                --no-password \
                --format=custom \
                --compress=9 \
                --file="\$db_backup.tmp"

            mv "\$db_backup.tmp" "\$db_backup"
            echo "Database backup created: \$db_backup"
        fi
EOF

    print_success "Pre-deployment backup completed"
}

# Function to upload build artifacts
upload_artifacts() {
    local package_file="$1"

    print_status "Uploading build artifacts to server..."

    # Create remote directories
    ssh "$DEPLOY_USER@$DEPLOY_HOST" "mkdir -p $REMOTE_RELEASES_DIR"

    # Upload package
    scp "$package_file" "$DEPLOY_USER@$DEPLOY_HOST:$REMOTE_RELEASES_DIR/"

    local package_name=$(basename "$package_file")
    local remote_package="$REMOTE_RELEASES_DIR/$package_name"

    print_success "Build artifacts uploaded: $remote_package"
    echo "$remote_package"
}

# Function to extract and prepare release
prepare_release() {
    local remote_package="$1"

    print_status "Preparing release on server..."

    ssh "$DEPLOY_USER@$DEPLOY_HOST" bash << EOF
        set -e

        cd "$REMOTE_DEPLOY_DIR"

        # Extract package
        mkdir -p releases
        timestamp=\$(date +%Y%m%d_%H%M%S)
        release_dir="releases/\$timestamp"

        mkdir -p "\$release_dir"
        tar -xzf "$remote_package" -C "\$release_dir"

        # Set proper permissions
        chown -R www-data:www-data "\$release_dir"
        find "\$release_dir" -type f -exec chmod 644 {} \;
        find "\$release_dir" -type d -exec chmod 755 {} \;

        # Make scripts executable
        find "\$release_dir" -name "*.sh" -exec chmod +x {} \;
        find "\$release_dir/backend" -name "*.php" -exec chmod 644 {} \;

        echo "\$release_dir"
EOF
}

# Function to run database migrations
run_migrations() {
    local release_dir="$1"

    print_status "Running database migrations..."

    ssh "$DEPLOY_USER@$DEPLOY_HOST" bash << EOF
        set -e

        cd "$release_dir"

        # Run migrations if they exist
        if [ -f "backend/scripts/migrate.php" ]; then
            php backend/scripts/migrate.php
            echo "Database migrations completed"
        elif [ -f "database/migrations" ]; then
            # Alternative migration method
            echo "Running alternative migration process..."
            # Add your migration logic here
        else
            echo "No migrations found"
        fi
EOF

    print_success "Database migrations completed"
}

# Function to update symlinks
update_symlinks() {
    local release_dir="$1"

    print_status "Updating symlinks..."

    ssh "$DEPLOY_USER@$DEPLOY_HOST" bash << EOF
        set -e

        cd "$REMOTE_DEPLOY_DIR"

        # Create shared directories if they don't exist
        mkdir -p shared/storage
        mkdir -p shared/logs
        mkdir -p shared/cache
        mkdir -p shared/sessions

        # Link shared resources
        if [ -d "$release_dir/backend/storage" ]; then
            rm -rf "$release_dir/backend/storage"
            ln -sfn "../../../shared/storage" "$release_dir/backend/storage"
        fi

        if [ -d "$release_dir/backend/logs" ]; then
            rm -rf "$release_dir/backend/logs"
            ln -sfn "../../../shared/logs" "$release_dir/backend/logs"
        fi

        # Update current symlink
        ln -sfn "$release_dir" current

        echo "Symlinks updated successfully"
EOF

    print_success "Symlinks updated"
}

# Function to run post-deployment tasks
run_post_deploy_tasks() {
    local release_dir="$1"

    print_status "Running post-deployment tasks..."

    ssh "$DEPLOY_USER@$DEPLOY_HOST" bash << EOF
        set -e

        cd "$release_dir"

        # Clear caches
        if [ -f "backend/scripts/clear-cache.php" ]; then
            php backend/scripts/clear-cache.php
        fi

        # Warm up caches (optional)
        if [ -f "backend/scripts/warm-cache.php" ]; then
            php backend/scripts/warm-cache.php
        fi

        # Update file permissions
        chown -R www-data:www-data "$REMOTE_SHARED_DIR"
        chmod -R 775 "$REMOTE_SHARED_DIR"

        # Restart services if needed
        if command -v systemctl &> /dev/null; then
            # Restart PHP-FPM
            sudo systemctl reload php8.3-fpm 2>/dev/null || true

            # Restart web server
            sudo systemctl reload nginx 2>/dev/null || true
        fi

        echo "Post-deployment tasks completed"
EOF

    print_success "Post-deployment tasks completed"
}

# Function to run health checks
run_health_checks() {
    print_status "Running health checks..."

    # Wait for services to be ready
    sleep 10

    # Check if application is responding
    local health_check_url="http://$DEPLOY_HOST/health"
    local max_attempts=10
    local attempt=1

    while [ $attempt -le $max_attempts ]; do
        if curl -f -s "$health_check_url" > /dev/null 2>&1; then
            print_success "Health check passed"
            return 0
        fi

        print_status "Health check attempt $attempt failed, retrying..."
        sleep 5
        ((attempt++))
    done

    print_error "Health check failed after $max_attempts attempts"
    return 1
}

# Function to cleanup old releases
cleanup_old_releases() {
    print_status "Cleaning up old releases..."

    ssh "$DEPLOY_USER@$DEPLOY_HOST" bash << EOF
        set -e

        cd "$REMOTE_DEPLOY_DIR/releases"

        # Keep only the last 5 releases
        ls -t | tail -n +6 | xargs -r rm -rf

        echo "Old releases cleaned up"
EOF

    print_success "Old releases cleaned up"
}

# Function to rollback deployment
rollback_deployment() {
    print_status "Rolling back deployment..."

    ssh "$DEPLOY_USER@$DEPLOY_HOST" bash << EOF
        set -e

        cd "$REMOTE_DEPLOY_DIR"

        # Find the previous release
        previous_release=\$(ls -t releases/ | sed -n '2p')

        if [ -n "\$previous_release" ]; then
            # Update current symlink to previous release
            ln -sfn "releases/\$previous_release" current

            echo "Rolled back to release: \$previous_release"

            # Restart services
            if command -v systemctl &> /dev/null; then
                sudo systemctl reload php8.3-fpm 2>/dev/null || true
                sudo systemctl reload nginx 2>/dev/null || true
            fi
        else
            echo "No previous release found for rollback"
            exit 1
        fi
EOF

    print_success "Deployment rolled back"
}

# Function to show deployment summary
show_deployment_summary() {
    local start_time="$1"
    local end_time=$(date +%s)
    local duration=$((end_time - start_time))

    echo ""
    echo "========================================"
    echo "🚀 TPT Transport Deployment Summary"
    echo "========================================"
    echo "Environment: $DEPLOY_ENV"
    echo "Server: $DEPLOY_HOST"
    echo "Duration: ${duration}s"
    echo "Deployed by: $(whoami)"
    echo "Timestamp: $(date)"
    echo ""

    if [ "$DEPLOYMENT_SUCCESS" = true ]; then
        echo "✅ Deployment Status: SUCCESS"
        send_slack_notification "✅ TPT Transport deployed successfully to $DEPLOY_ENV in ${duration}s" "good"
    else
        echo "❌ Deployment Status: FAILED"
        send_slack_notification "❌ TPT Transport deployment to $DEPLOY_ENV failed after ${duration}s" "danger"
    fi

    echo ""
    echo "Next steps:"
    echo "1. Monitor application logs"
    echo "2. Run smoke tests"
    echo "3. Notify stakeholders"
    echo ""
}

# Main deployment function
perform_deployment() {
    local start_time=$(date +%s)
    DEPLOYMENT_SUCCESS=false

    log_deployment "INFO" "Starting deployment to $DEPLOY_ENV environment"
    send_slack_notification "🚀 Starting TPT Transport deployment to $DEPLOY_ENV" "warning"

    # Validate prerequisites
    validate_prerequisites

    # Prepare build artifacts
    local package_file=$(prepare_build)

    # Create pre-deployment backup
    if [ "$BACKUP_ON_DEPLOY" = true ]; then
        create_pre_deploy_backup
    fi

    # Upload artifacts
    local remote_package=$(upload_artifacts "$package_file")

    # Prepare release
    local release_dir=$(prepare_release "$remote_package")

    # Run database migrations
    run_migrations "$release_dir"

    # Update symlinks
    update_symlinks "$release_dir"

    # Run post-deployment tasks
    run_post_deploy_tasks "$release_dir"

    # Run health checks
    if run_health_checks; then
        DEPLOYMENT_SUCCESS=true
        log_deployment "INFO" "Deployment completed successfully"
    else
        print_error "Health checks failed"
        log_deployment "ERROR" "Deployment failed - health checks failed"

        # Attempt rollback
        print_warning "Attempting rollback..."
        rollback_deployment

        exit 1
    fi

    # Cleanup old releases
    cleanup_old_releases

    # Show summary
    show_deployment_summary "$start_time"
}

# Function to show usage
show_usage() {
    cat << EOF
TPT Transport Deployment Script

Usage: $0 [OPTIONS]

Options:
    --env ENV          Deployment environment (staging|production) [default: staging]
    --host HOST        Deployment server hostname/IP
    --user USER        SSH user for deployment [default: deploy]
    --path PATH        Deployment path on server [default: /var/www/tpt-transport]
    --force            Force deployment even with uncommitted changes
    --no-backup        Skip pre-deployment backup
    --rollback         Rollback to previous release
    --help, -h         Show this help message

Environment Variables:
    DEPLOY_ENV         Deployment environment
    DEPLOY_HOST        Deployment server
    DEPLOY_USER        SSH user
    DEPLOY_PATH        Deployment path
    DB_PASSWORD        Database password
    SLACK_WEBHOOK      Slack webhook for notifications

Examples:
    $0 --env production --host prod-server.example.com
    $0 --rollback
    $0 --force --no-backup

Deployment Process:
    1. Validate prerequisites
    2. Prepare build artifacts
    3. Create pre-deployment backup
    4. Upload artifacts to server
    5. Extract and prepare release
    6. Run database migrations
    7. Update symlinks
    8. Run post-deployment tasks
    9. Health checks
    10. Cleanup old releases
EOF
}

# Main script logic
main() {
    # Parse command line arguments
    while [[ $# -gt 0 ]]; do
        case $1 in
            --env)
                DEPLOY_ENV="$2"
                shift 2
                ;;
            --host)
                DEPLOY_HOST="$2"
                shift 2
                ;;
            --user)
                DEPLOY_USER="$2"
                shift 2
                ;;
            --path)
                DEPLOY_PATH="$2"
                shift 2
                ;;
            --force)
                FORCE_DEPLOY=true
                shift
                ;;
            --no-backup)
                BACKUP_ON_DEPLOY=false
                shift
                ;;
            --rollback)
                ROLLBACK_MODE=true
                shift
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

    # Handle rollback mode
    if [ "$ROLLBACK_MODE" = true ]; then
        rollback_deployment
        exit $?
    fi

    # Validate required parameters
    if [ -z "$DEPLOY_HOST" ]; then
        print_error "Deployment host is required. Use --host or set DEPLOY_HOST"
        exit 1
    fi

    # Perform deployment
    perform_deployment
}

# Run main function
main "$@"
