#!/bin/bash

# TPT Transport Release Management Script
# This script automates the release process for TPT Transport

set -e

# Colors for output
RED='\033[0;31m'
GREEN='\033[0;32m'
YELLOW='\033[1;33m'
BLUE='\033[0;34m'
NC='\033[0m' # No Color

# Configuration
PROJECT_NAME="tpt-transport"
GITHUB_REPO="tpt-transport/tpt-transport"
CURRENT_VERSION=$(git describe --tags --abbrev=0 2>/dev/null || echo "v0.0.0")
NEXT_VERSION=""
RELEASE_TYPE=""
CHANGELOG_FILE="CHANGELOG.md"
RELEASE_NOTES_FILE="RELEASE_NOTES.md"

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

# Function to validate version format
validate_version() {
    local version="$1"
    if [[ ! "$version" =~ ^v[0-9]+\.[0-9]+\.[0-9]+$ ]]; then
        print_error "Invalid version format. Use: v1.2.3"
        exit 1
    fi
}

# Function to determine release type
determine_release_type() {
    local current_version="$1"
    local next_version="$2"

    # Extract version numbers
    current_major=$(echo "$current_version" | sed 's/v\([0-9]*\)\.\([0-9]*\)\.\([0-9]*\)/\1/')
    current_minor=$(echo "$current_version" | sed 's/v\([0-9]*\)\.\([0-9]*\)\.\([0-9]*\)/\2/')
    current_patch=$(echo "$current_version" | sed 's/v\([0-9]*\)\.\([0-9]*\)\.\([0-9]*\)/\3/')

    next_major=$(echo "$next_version" | sed 's/v\([0-9]*\)\.\([0-9]*\)\.\([0-9]*\)/\1/')
    next_minor=$(echo "$next_version" | sed 's/v\([0-9]*\)\.\([0-9]*\)\.\([0-9]*\)/\2/')
    next_patch=$(echo "$next_version" | sed 's/v\([0-9]*\)\.\([0-9]*\)\.\([0-9]*\)/\3/')

    if [ "$next_major" -gt "$current_major" ]; then
        RELEASE_TYPE="major"
    elif [ "$next_minor" -gt "$current_minor" ]; then
        RELEASE_TYPE="minor"
    elif [ "$next_patch" -gt "$current_patch" ]; then
        RELEASE_TYPE="patch"
    else
        RELEASE_TYPE="same"
    fi
}

# Function to check prerequisites
check_prerequisites() {
    print_status "Checking prerequisites..."

    # Check if git is available
    if ! command -v git &> /dev/null; then
        print_error "Git is not installed"
        exit 1
    fi

    # Check if on main branch
    current_branch=$(git branch --show-current)
    if [ "$current_branch" != "main" ] && [ "$current_branch" != "master" ]; then
        print_warning "Not on main/master branch. Current branch: $current_branch"
        read -p "Continue anyway? (y/N): " -n 1 -r
        echo
        if [[ ! $REPLY =~ ^[Yy]$ ]]; then
            exit 1
        fi
    fi

    # Check if working directory is clean
    if [ -n "$(git status --porcelain)" ]; then
        print_error "Working directory is not clean. Please commit or stash changes."
        git status --short
        exit 1
    fi

    # Check if GitHub CLI is available
    if ! command -v gh &> /dev/null; then
        print_warning "GitHub CLI not found. Release will be created locally only."
        GITHUB_AVAILABLE=false
    else
        GITHUB_AVAILABLE=true
    fi

    print_success "Prerequisites check passed"
}

# Function to run tests
run_tests() {
    print_status "Running tests..."

    # Run PHP tests
    if [ -f "backend/vendor/bin/phpunit" ]; then
        print_status "Running PHP tests..."
        cd backend
        ./vendor/bin/phpunit --coverage-text
        cd ..
    else
        print_warning "PHPUnit not found, skipping PHP tests"
    fi

    # Run JavaScript tests
    if [ -f "frontend/passenger/package.json" ]; then
        print_status "Running JavaScript tests..."
        cd frontend/passenger
        npm test
        cd ../..
    else
        print_warning "JavaScript tests not found, skipping"
    fi

    print_success "Tests completed"
}

# Function to check license compliance
check_licenses() {
    print_status "Checking license compliance..."

    if [ -f "scripts/check-licenses.sh" ]; then
        ./scripts/check-licenses.sh
    else
        print_warning "License check script not found, skipping"
    fi

    print_success "License compliance check completed"
}

# Function to update version numbers
update_versions() {
    local new_version="$1"

    print_status "Updating version numbers to $new_version..."

    # Update version in package.json files
    find . -name "package.json" -not -path "./node_modules/*" | while read -r file; do
        if command -v jq &> /dev/null; then
            jq --arg version "${new_version#v}" '.version = $version' "$file" > "${file}.tmp" && mv "${file}.tmp" "$file"
            print_status "Updated $file"
        else
            print_warning "jq not found, skipping version update in $file"
        fi
    done

    # Update version in composer.json
    if [ -f "backend/composer.json" ] && command -v jq &> /dev/null; then
        jq --arg version "${new_version#v}" '.version = $version' backend/composer.json > backend/composer.json.tmp && mv backend/composer.json.tmp backend/composer.json
        print_status "Updated backend/composer.json"
    fi

    # Update version in main application files
    if [ -f "backend/src/Core/App.php" ]; then
        sed -i "s/const VERSION = '[^']*'/const VERSION = '${new_version#v}'/" backend/src/Core/App.php
        print_status "Updated backend/src/Core/App.php"
    fi

    print_success "Version numbers updated"
}

# Function to generate changelog
generate_changelog() {
    local new_version="$1"

    print_status "Generating changelog..."

    if [ ! -f "$CHANGELOG_FILE" ]; then
        echo "# Changelog" > "$CHANGELOG_FILE"
        echo "" >> "$CHANGELOG_FILE"
    fi

    # Get commit messages since last tag
    commits=$(git log --oneline --pretty=format:"%s" "${CURRENT_VERSION}..HEAD" 2>/dev/null || git log --oneline --pretty=format:"%s" -10)

    # Create changelog entry
    {
        echo "## [$new_version] - $(date +%Y-%m-%d)"
        echo ""
        echo "### Added"
        echo "- New features and additions"
        echo ""
        echo "### Changed"
        echo "- Updates and modifications"
        echo ""
        echo "### Fixed"
        echo "- Bug fixes and patches"
        echo ""
        echo "### Security"
        echo "- Security improvements"
        echo ""
        echo "### Commits"
        echo "$commits" | sed 's/^/- /'
        echo ""
        echo "---"
        echo ""
    } > changelog_entry.tmp

    # Prepend to existing changelog
    cat changelog_entry.tmp "$CHANGELOG_FILE" > "${CHANGELOG_FILE}.tmp" && mv "${CHANGELOG_FILE}.tmp" "$CHANGELOG_FILE"
    rm changelog_entry.tmp

    print_success "Changelog generated"
}

# Function to create release notes
generate_release_notes() {
    local new_version="$1"

    print_status "Generating release notes..."

    cat > "$RELEASE_NOTES_FILE" << EOF
# TPT Transport $new_version Release Notes

## Overview
Brief description of this release and its main highlights.

## What's New
- Feature 1 description
- Feature 2 description
- Feature 3 description

## Improvements
- Performance improvements
- User experience enhancements
- Code quality improvements

## Bug Fixes
- Bug fix 1 description
- Bug fix 2 description
- Bug fix 3 description

## Security Updates
- Security improvement 1
- Security improvement 2

## Breaking Changes
- List any breaking changes that require user action

## Migration Guide
Instructions for upgrading from the previous version.

## Known Issues
- Known issue 1
- Known issue 2

## Support
For support and questions:
- Documentation: https://docs.tpt-transport.com
- Issues: https://github.com/$GITHUB_REPO/issues
- Discussions: https://github.com/$GITHUB_REPO/discussions

## Contributors
Thanks to all contributors who helped with this release!

---
*Released on $(date +%Y-%m-%d)*
EOF

    print_success "Release notes template created"
}

# Function to create git tag
create_git_tag() {
    local new_version="$1"

    print_status "Creating git tag..."

    # Create annotated tag
    git tag -a "$new_version" -m "Release $new_version

$(cat $RELEASE_NOTES_FILE | head -20)"

    print_success "Git tag created: $new_version"
}

# Function to create GitHub release
create_github_release() {
    local new_version="$1"

    if [ "$GITHUB_AVAILABLE" = false ]; then
        print_warning "GitHub CLI not available, skipping GitHub release creation"
        return
    fi

    print_status "Creating GitHub release..."

    # Push tag to GitHub
    git push origin "$new_version"

    # Create GitHub release
    gh release create "$new_version" \
        --title "TPT Transport $new_version" \
        --notes-file "$RELEASE_NOTES_FILE" \
        --latest

    print_success "GitHub release created"
}

# Function to build assets
build_assets() {
    print_status "Building production assets..."

    # Build frontend assets
    if [ -f "frontend/passenger/package.json" ]; then
        cd frontend/passenger
        npm run build
        cd ../..
    fi

    if [ -f "frontend/driver/package.json" ]; then
        cd frontend/driver
        npm run build
        cd ../..
    fi

    if [ -f "admin/package.json" ]; then
        cd admin
        npm run build
        cd ..
    fi

    print_success "Assets built"
}

# Function to run security checks
run_security_checks() {
    print_status "Running security checks..."

    # Run security scans if tools are available
    if command -v npm &> /dev/null && [ -f "frontend/passenger/package.json" ]; then
        cd frontend/passenger
        npm audit --audit-level=moderate || print_warning "Security vulnerabilities found in frontend dependencies"
        cd ../..
    fi

    if command -v composer &> /dev/null && [ -f "backend/composer.json" ]; then
        cd backend
        composer audit || print_warning "Security vulnerabilities found in PHP dependencies"
        cd ..
    fi

    print_success "Security checks completed"
}

# Function to create deployment package
create_deployment_package() {
    local new_version="$1"

    print_status "Creating deployment package..."

    package_name="${PROJECT_NAME}-${new_version#v}.tar.gz"
    exclude_patterns=(
        --exclude='.git'
        --exclude='.github'
        --exclude='node_modules'
        --exclude='.DS_Store'
        --exclude='*.log'
        --exclude='tests'
        --exclude='.env*'
        --exclude='*.tmp'
    )

    tar "${exclude_patterns[@]}" -czf "$package_name" .

    print_success "Deployment package created: $package_name"
}

# Main function
main() {
    print_status "Starting TPT Transport release process..."
    print_status "Current version: $CURRENT_VERSION"

    # Parse command line arguments
    while [[ $# -gt 0 ]]; do
        case $1 in
            --version=*)
                NEXT_VERSION="${1#*=}"
                shift
                ;;
            --dry-run)
                DRY_RUN=true
                shift
                ;;
            --help|-h)
                echo "TPT Transport Release Script"
                echo ""
                echo "Usage: $0 --version=v1.2.3 [options]"
                echo ""
                echo "Options:"
                echo "  --version=VERSION    Release version (required)"
                echo "  --dry-run           Run in dry-run mode (no changes made)"
                echo "  --help, -h          Show this help message"
                echo ""
                echo "Examples:"
                echo "  $0 --version=v1.2.3"
                echo "  $0 --version=v2.0.0 --dry-run"
                exit 0
                ;;
            *)
                print_error "Unknown option: $1"
                exit 1
                ;;
        esac
    done

    # Validate version
    if [ -z "$NEXT_VERSION" ]; then
        print_error "Version is required. Use --version=v1.2.3"
        exit 1
    fi

    validate_version "$NEXT_VERSION"
    determine_release_type "$CURRENT_VERSION" "$NEXT_VERSION"

    print_status "Release type: $RELEASE_TYPE"
    print_status "Next version: $NEXT_VERSION"

    if [ "$DRY_RUN" = true ]; then
        print_warning "DRY RUN MODE - No changes will be made"
    fi

    # Run checks
    check_prerequisites

    if [ "$DRY_RUN" != true ]; then
        # Run pre-release checks
        run_tests
        check_licenses
        run_security_checks

        # Update version and create release artifacts
        update_versions "$NEXT_VERSION"
        generate_changelog "$NEXT_VERSION"
        generate_release_notes "$NEXT_VERSION"
        build_assets

        # Commit changes
        print_status "Committing release changes..."
        git add .
        git commit -m "chore: prepare release $NEXT_VERSION

- Update version numbers
- Update changelog
- Build production assets"

        # Create deployment package
        create_deployment_package "$NEXT_VERSION"

        # Create git tag
        create_git_tag "$NEXT_VERSION"

        # Create GitHub release
        create_github_release "$NEXT_VERSION"

        print_success "Release $NEXT_VERSION completed successfully!"
        print_status "Next steps:"
        echo "1. Monitor the release for any issues"
        echo "2. Update deployment pipelines if needed"
        echo "3. Announce the release to users"
        echo "4. Start working on the next version"
    else
        print_success "Dry run completed successfully!"
        print_status "The following actions would be performed:"
        echo "- Run tests and security checks"
        echo "- Update version numbers to $NEXT_VERSION"
        echo "- Generate changelog and release notes"
        echo "- Build production assets"
        echo "- Create git tag $NEXT_VERSION"
        echo "- Create GitHub release"
        echo "- Create deployment package"
    fi
}

# Run main function
main "$@"
