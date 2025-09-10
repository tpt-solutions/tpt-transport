#!/bin/bash

# TPT Transport License Compliance Check Script
# This script checks for license compliance in dependencies

set -e

# Colors for output
RED='\033[0;31m'
GREEN='\033[0;32m'
YELLOW='\033[1;33m'
BLUE='\033[0;34m'
NC='\033[0m' # No Color

# Configuration
PROJECT_ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
REPORT_FILE="$PROJECT_ROOT/license-report-$(date +%Y%m%d).txt"
ALLOWED_LICENSES=("MIT" "BSD-2-Clause" "BSD-3-Clause" "ISC" "Apache-2.0" "LGPL-2.1" "LGPL-3.0")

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

# Function to check if license is allowed
is_license_allowed() {
    local license="$1"
    for allowed in "${ALLOWED_LICENSES[@]}"; do
        if [[ "$license" == *"$allowed"* ]]; then
            return 0
        fi
    done
    return 1
}

# Function to check PHP dependencies
check_php_dependencies() {
    print_status "Checking PHP dependencies..."

    if [ ! -f "$PROJECT_ROOT/backend/composer.json" ]; then
        print_warning "composer.json not found, skipping PHP dependency check"
        return
    fi

    if ! command -v composer &> /dev/null; then
        print_warning "Composer not found, skipping PHP dependency check"
        return
    fi

    cd "$PROJECT_ROOT/backend"

    # Install dependencies if vendor directory doesn't exist
    if [ ! -d "vendor" ]; then
        print_status "Installing PHP dependencies..."
        composer install --no-dev --no-scripts
    fi

    # Check licenses using composer-license-checker if available
    if command -v composer-license-checker &> /dev/null; then
        print_status "Running composer-license-checker..."
        composer-license-checker check --no-dev
    else
        print_warning "composer-license-checker not found, performing basic license check"

        # Basic license check using composer show
        composer show --no-dev --format=json | jq -r '.installed[] | "\(.name)@\(.version): \(.license[]? // "unknown")"' | while read -r dep; do
            package=$(echo "$dep" | cut -d: -f1)
            license=$(echo "$dep" | cut -d: -f2 | xargs)

            if ! is_license_allowed "$license"; then
                print_warning "Potentially incompatible license: $package - $license"
                echo "WARNING: $package - $license" >> "$REPORT_FILE"
            else
                echo "OK: $package - $license" >> "$REPORT_FILE"
            fi
        done
    fi
}

# Function to check JavaScript dependencies
check_js_dependencies() {
    print_status "Checking JavaScript dependencies..."

    local dirs=("frontend/passenger" "frontend/driver" "admin")

    for dir in "${dirs[@]}"; do
        if [ ! -d "$PROJECT_ROOT/$dir" ]; then
            continue
        fi

        print_status "Checking $dir dependencies..."

        cd "$PROJECT_ROOT/$dir"

        if [ ! -f "package.json" ]; then
            print_warning "package.json not found in $dir, skipping"
            continue
        fi

        # Install dependencies if node_modules doesn't exist
        if [ ! -d "node_modules" ]; then
            print_status "Installing dependencies in $dir..."
            npm ci --only=production
        fi

        # Check licenses using license-checker if available
        if command -v license-checker &> /dev/null; then
            print_status "Running license-checker for $dir..."
            license-checker --production --csv | while read -r line; do
                package=$(echo "$line" | cut -d, -f1)
                license=$(echo "$line" | cut -d, -f3)

                if ! is_license_allowed "$license"; then
                    print_warning "Potentially incompatible license in $dir: $package - $license"
                    echo "WARNING: $dir/$package - $license" >> "$REPORT_FILE"
                else
                    echo "OK: $dir/$package - $license" >> "$REPORT_FILE"
                fi
            done
        else
            print_warning "license-checker not found, performing basic license check for $dir"

            # Basic license check using npm ls
            npm ls --production --json | jq -r 'paths as $p | select(getpath($p) | type == "object" and has("version")) | "\($p | join("/")): \(getpath($p).license // "unknown")"' 2>/dev/null | while read -r dep; do
                package=$(echo "$dep" | cut -d: -f1)
                license=$(echo "$dep" | cut -d: -f2 | xargs)

                if ! is_license_allowed "$license"; then
                    print_warning "Potentially incompatible license in $dir: $package - $license"
                    echo "WARNING: $dir/$package - $license" >> "$REPORT_FILE"
                else
                    echo "OK: $dir/$package - $license" >> "$REPORT_FILE"
                fi
            done
        fi
    done
}

# Function to check for license files
check_license_files() {
    print_status "Checking for license files..."

    find "$PROJECT_ROOT" -name "LICENSE*" -o -name "COPYING*" -o -name "license*" | while read -r file; do
        echo "Found license file: $file" >> "$REPORT_FILE"
        print_status "Found license file: $file"
    done
}

# Function to generate summary
generate_summary() {
    print_status "Generating license compliance summary..."

    echo "=== TPT Transport License Compliance Report ===" >> "$REPORT_FILE"
    echo "Generated: $(date)" >> "$REPORT_FILE"
    echo "Project: $PROJECT_ROOT" >> "$REPORT_FILE"
    echo "" >> "$REPORT_FILE"

    # Count warnings and OK licenses
    warning_count=$(grep -c "WARNING:" "$REPORT_FILE" 2>/dev/null || echo "0")
    ok_count=$(grep -c "OK:" "$REPORT_FILE" 2>/dev/null || echo "0")

    echo "Summary:" >> "$REPORT_FILE"
    echo "- Compatible licenses: $ok_count" >> "$REPORT_FILE"
    echo "- Potentially incompatible licenses: $warning_count" >> "$REPORT_FILE"
    echo "" >> "$REPORT_FILE"

    if [ "$warning_count" -gt 0 ]; then
        echo "⚠️  WARNING: Found $warning_count potentially incompatible licenses!" >> "$REPORT_FILE"
        echo "Please review the warnings above and ensure compliance." >> "$REPORT_FILE"
        print_warning "Found $warning_count potentially incompatible licenses"
        print_warning "Please review $REPORT_FILE for details"
    else
        echo "✅ All checked licenses appear to be compatible." >> "$REPORT_FILE"
        print_success "All checked licenses appear to be compatible"
    fi

    echo "" >> "$REPORT_FILE"
    echo "Allowed license types: ${ALLOWED_LICENSES[*]}" >> "$REPORT_FILE"
    echo "" >> "$REPORT_FILE"
    echo "Report generated by: $0" >> "$REPORT_FILE"
}

# Function to install license checking tools
install_tools() {
    print_status "Installing license checking tools..."

    # Install PHP license checker
    if ! command -v composer-license-checker &> /dev/null; then
        print_status "Installing composer-license-checker..."
        composer global require maglnet/composer-license-checker
    fi

    # Install JavaScript license checker
    if ! command -v license-checker &> /dev/null; then
        print_status "Installing license-checker..."
        npm install -g license-checker
    fi

    print_success "License checking tools installed"
}

# Main function
main() {
    print_status "Starting TPT Transport license compliance check..."

    # Create report file
    echo "TPT Transport License Compliance Check" > "$REPORT_FILE"
    echo "=====================================" >> "$REPORT_FILE"
    echo "" >> "$REPORT_FILE"

    # Install tools if requested
    if [ "$1" = "--install-tools" ]; then
        install_tools
    fi

    # Run checks
    check_php_dependencies
    check_js_dependencies
    check_license_files
    generate_summary

    print_success "License compliance check completed"
    print_status "Report saved to: $REPORT_FILE"

    # Exit with error code if warnings found
    warning_count=$(grep -c "WARNING:" "$REPORT_FILE" 2>/dev/null || echo "0")
    if [ "$warning_count" -gt 0 ]; then
        print_warning "License compliance issues found. Please review the report."
        exit 1
    else
        print_success "License compliance check passed!"
        exit 0
    fi
}

# Show usage if requested
if [ "$1" = "--help" ] || [ "$1" = "-h" ]; then
    echo "TPT Transport License Compliance Check Script"
    echo ""
    echo "Usage: $0 [options]"
    echo ""
    echo "Options:"
    echo "  --install-tools    Install license checking tools"
    echo "  --help, -h         Show this help message"
    echo ""
    echo "This script checks license compatibility for:"
    echo "- PHP dependencies (Composer)"
    echo "- JavaScript dependencies (npm)"
    echo "- Project license files"
    echo ""
    echo "Allowed license types: ${ALLOWED_LICENSES[*]}"
    exit 0
fi

# Run main function
main "$@"
