#!/bin/bash

# TPT Transport CDN Setup Script
# This script configures CDN distribution for static assets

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
CDN_DOMAIN=${CDN_DOMAIN:-"cdn-$DOMAIN_NAME"}
AWS_REGION=${AWS_REGION:-"us-east-1"}
S3_BUCKET_NAME=${S3_BUCKET_NAME:-"$PROJECT_NAME-static-assets"}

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

print_status "Starting TPT Transport CDN setup..."

# Check if AWS CLI is installed
if ! command -v aws &> /dev/null; then
    print_status "Installing AWS CLI..."
    curl "https://awscli.amazonaws.com/awscli-exe-linux-x86_64.zip" -o "awscliv2.zip"
    unzip awscliv2.zip
    sudo ./aws/install
    rm -rf aws awscliv2.zip
    print_success "AWS CLI installed"
fi

# Configure AWS CLI (if not already configured)
if ! aws configure list &> /dev/null; then
    print_warning "AWS CLI not configured. Please run 'aws configure' with your credentials"
    print_warning "Required permissions: s3:*, cloudfront:*"
    exit 1
fi

# Create S3 bucket for static assets
print_status "Creating S3 bucket for static assets..."
if ! aws s3 ls "s3://$S3_BUCKET_NAME" 2>&1 > /dev/null; then
    aws s3 mb "s3://$S3_BUCKET_NAME" --region $AWS_REGION

    # Configure bucket for static website hosting
    aws s3 website "s3://$S3_BUCKET_NAME" \
        --index-document index.html \
        --error-document error.html

    # Set bucket policy for public read access
    aws s3api put-bucket-policy --bucket $S3_BUCKET_NAME --policy "{
        \"Version\": \"2012-10-17\",
        \"Statement\": [
            {
                \"Sid\": \"PublicReadGetObject\",
                \"Effect\": \"Allow\",
                \"Principal\": \"*\",
                \"Action\": \"s3:GetObject\",
                \"Resource\": \"arn:aws:s3:::$S3_BUCKET_NAME/*\"
            }
        ]
    }"

    print_success "S3 bucket created and configured"
else
    print_status "S3 bucket already exists"
fi

# Enable versioning on the bucket
aws s3api put-bucket-versioning \
    --bucket $S3_BUCKET_NAME \
    --versioning-configuration Status=Enabled

# Configure CORS for the bucket
aws s3api put-bucket-cors --bucket $S3_BUCKET_NAME --cors-configuration "{
    \"CORSRules\": [
        {
            \"AllowedOrigins\": [\"https://$DOMAIN_NAME\", \"https://www.$DOMAIN_NAME\"],
            \"AllowedMethods\": [\"GET\", \"HEAD\"],
            \"AllowedHeaders\": [\"*\"],
            \"MaxAgeSeconds\": 3000
        }
    ]
}"

print_success "S3 bucket CORS configured"

# Create CloudFront distribution
print_status "Creating CloudFront distribution..."

# Get the S3 bucket domain
S3_DOMAIN="$S3_BUCKET_NAME.s3-website-$AWS_REGION.amazonaws.com"

# Create CloudFront distribution configuration
DISTRIBUTION_CONFIG=$(cat <<EOF
{
    "CallerReference": "$(date +%s)",
    "Comment": "TPT Transport Static Assets CDN",
    "DefaultCacheBehavior": {
        "TargetOriginId": "S3-$S3_BUCKET_NAME",
        "ViewerProtocolPolicy": "redirect-to-https",
        "TrustedSigners": {
            "Enabled": false,
            "Quantity": 0
        },
        "ForwardedValues": {
            "QueryString": false,
            "Cookies": {
                "Forward": "none"
            }
        },
        "MinTTL": 0,
        "DefaultTTL": 86400,
        "MaxTTL": 31536000
    },
    "Origins": {
        "Quantity": 1,
        "Items": [
            {
                "Id": "S3-$S3_BUCKET_NAME",
                "DomainName": "$S3_DOMAIN",
                "S3OriginConfig": {
                    "OriginAccessIdentity": ""
                }
            }
        ]
    },
    "DefaultRootObject": "index.html",
    "Enabled": true,
    "Aliases": {
        "Quantity": 1,
        "Items": ["$CDN_DOMAIN"]
    },
    "CacheBehaviors": {
        "Quantity": 2,
        "Items": [
            {
                "PathPattern": "*.js",
                "TargetOriginId": "S3-$S3_BUCKET_NAME",
                "ViewerProtocolPolicy": "redirect-to-https",
                "TrustedSigners": {
                    "Enabled": false,
                    "Quantity": 0
                },
                "ForwardedValues": {
                    "QueryString": false,
                    "Cookies": {
                        "Forward": "none"
                    }
                },
                "MinTTL": 86400,
                "DefaultTTL": 604800,
                "MaxTTL": 31536000
            },
            {
                "PathPattern": "*.css",
                "TargetOriginId": "S3-$S3_BUCKET_NAME",
                "ViewerProtocolPolicy": "redirect-to-https",
                "TrustedSigners": {
                    "Enabled": false,
                    "Quantity": 0
                },
                "ForwardedValues": {
                    "QueryString": false,
                    "Cookies": {
                        "Forward": "none"
                    }
                },
                "MinTTL": 86400,
                "DefaultTTL": 604800,
                "MaxTTL": 31536000
            }
        ]
    }
}
EOF
)

# Create the CloudFront distribution
DISTRIBUTION_OUTPUT=$(aws cloudfront create-distribution --distribution-config "$DISTRIBUTION_CONFIG")
DISTRIBUTION_ID=$(echo $DISTRIBUTION_OUTPUT | jq -r '.Distribution.Id')
DISTRIBUTION_DOMAIN=$(echo $DISTRIBUTION_OUTPUT | jq -r '.Distribution.DomainName')

print_success "CloudFront distribution created"
print_status "Distribution ID: $DISTRIBUTION_ID"
print_status "Distribution Domain: $DISTRIBUTION_DOMAIN"

# Wait for distribution to be deployed
print_status "Waiting for CloudFront distribution to be deployed..."
aws cloudfront wait distribution-deployed --id $DISTRIBUTION_ID
print_success "CloudFront distribution deployed"

# Create asset upload script
print_status "Creating asset upload script..."
cat > upload-assets.sh << 'EOF'
#!/bin/bash
# Upload Static Assets to CDN Script

set -e

# Configuration
S3_BUCKET="S3_BUCKET_NAME"
CDN_DISTRIBUTION_ID="DISTRIBUTION_ID"
PROJECT_ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"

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

# Upload passenger app assets
print_status "Uploading passenger app assets..."
aws s3 sync "$PROJECT_ROOT/frontend/passenger/" "s3://$S3_BUCKET/passenger/" \
    --exclude "*.html" \
    --exclude "*.php" \
    --exclude "*.md" \
    --exclude ".git*" \
    --exclude "node_modules/*" \
    --cache-control "max-age=31536000" \
    --delete

# Upload driver app assets
print_status "Uploading driver app assets..."
aws s3 sync "$PROJECT_ROOT/frontend/driver/" "s3://$S3_BUCKET/driver/" \
    --exclude "*.html" \
    --exclude "*.php" \
    --exclude "*.md" \
    --exclude ".git*" \
    --exclude "node_modules/*" \
    --cache-control "max-age=31536000" \
    --delete

# Upload admin panel assets
print_status "Uploading admin panel assets..."
aws s3 sync "$PROJECT_ROOT/admin/" "s3://$S3_BUCKET/admin/" \
    --exclude "*.html" \
    --exclude "*.php" \
    --exclude "*.md" \
    --exclude ".git*" \
    --exclude "node_modules/*" \
    --cache-control "max-age=31536000" \
    --delete

# Set cache control for different file types
print_status "Setting cache control for different file types..."

# JavaScript files - long cache
aws s3 cp "s3://$S3_BUCKET/" "s3://$S3_BUCKET/" \
    --recursive \
    --exclude "*" \
    --include "*.js" \
    --metadata-directive REPLACE \
    --cache-control "max-age=31536000, public" \
    --content-encoding "gzip"

# CSS files - long cache
aws s3 cp "s3://$S3_BUCKET/" "s3://$S3_BUCKET/" \
    --recursive \
    --exclude "*" \
    --include "*.css" \
    --metadata-directive REPLACE \
    --cache-control "max-age=31536000, public" \
    --content-encoding "gzip"

# Images - long cache
aws s3 cp "s3://$S3_BUCKET/" "s3://$S3_BUCKET/" \
    --recursive \
    --exclude "*" \
    --include "*.png" \
    --include "*.jpg" \
    --include "*.jpeg" \
    --include "*.gif" \
    --include "*.svg" \
    --include "*.ico" \
    --include "*.webp" \
    --metadata-directive REPLACE \
    --cache-control "max-age=31536000, public"

# Fonts - very long cache
aws s3 cp "s3://$S3_BUCKET/" "s3://$S3_BUCKET/" \
    --recursive \
    --exclude "*" \
    --include "*.woff" \
    --include "*.woff2" \
    --include "*.ttf" \
    --include "*.eot" \
    --metadata-directive REPLACE \
    --cache-control "max-age=31536000, public"

# HTML files - short cache
aws s3 cp "s3://$S3_BUCKET/" "s3://$S3_BUCKET/" \
    --recursive \
    --exclude "*" \
    --include "*.html" \
    --metadata-directive REPLACE \
    --cache-control "max-age=300, public" \
    --content-encoding "gzip"

# Invalidate CloudFront cache
print_status "Invalidating CloudFront cache..."
aws cloudfront create-invalidation \
    --distribution-id $CDN_DISTRIBUTION_ID \
    --paths "/*"

print_success "Asset upload completed!"
print_status "CDN URL: https://$CDN_DOMAIN"
EOF

# Replace placeholders in upload script
sed -i "s/S3_BUCKET_NAME/$S3_BUCKET_NAME/g" upload-assets.sh
sed -i "s/DISTRIBUTION_ID/$DISTRIBUTION_ID/g" upload-assets.sh

chmod +x upload-assets.sh
print_success "Asset upload script created"

# Create asset optimization script
print_status "Creating asset optimization script..."
cat > optimize-assets.sh << 'EOF'
#!/bin/bash
# Optimize Static Assets for CDN Script

set -e

PROJECT_ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"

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

# Check if required tools are installed
command -v jpegoptim >/dev/null 2>&1 || { echo "jpegoptim not found. Install with: sudo apt install jpegoptim"; exit 1; }
command -v optipng >/dev/null 2>&1 || { echo "optipng not found. Install with: sudo apt install optipng"; exit 1; }
command -v uglifyjs >/dev/null 2>&1 || { echo "uglifyjs not found. Install with: sudo npm install -g uglify-js"; exit 1; }
command -v cleancss >/dev/null 2>&1 || { echo "cleancss not found. Install with: sudo npm install -g clean-css-cli"; exit 1; }

print_status "Optimizing images..."

# Optimize JPEG images
find "$PROJECT_ROOT/frontend" "$PROJECT_ROOT/admin" -type f -name "*.jpg" -o -name "*.jpeg" | while read -r file; do
    print_status "Optimizing $file"
    jpegoptim --strip-all --all-progressive "$file"
done

# Optimize PNG images
find "$PROJECT_ROOT/frontend" "$PROJECT_ROOT/admin" -type f -name "*.png" | while read -r file; do
    print_status "Optimizing $file"
    optipng -o7 "$file"
done

print_status "Optimizing JavaScript files..."

# Minify JavaScript files
find "$PROJECT_ROOT/frontend" "$PROJECT_ROOT/admin" -type f -name "*.js" | while read -r file; do
    if [[ "$file" != *".min.js" ]]; then
        minified="${file%.js}.min.js"
        print_status "Minifying $file -> $minified"
        uglifyjs "$file" -o "$minified" --compress --mangle
    fi
done

print_status "Optimizing CSS files..."

# Minify CSS files
find "$PROJECT_ROOT/frontend" "$PROJECT_ROOT/admin" -type f -name "*.css" | while read -r file; do
    if [[ "$file" != *".min.css" ]]; then
        minified="${file%.css}.min.css"
        print_status "Minifying $file -> $minified"
        cleancss -o "$minified" "$file"
    fi
done

print_success "Asset optimization completed!"
EOF

chmod +x optimize-assets.sh
print_success "Asset optimization script created"

# Create CDN configuration for the application
print_status "Creating CDN configuration..."
cat > cdn-config.php << 'EOF'
<?php
// CDN Configuration for TPT Transport

return [
    'enabled' => env('CDN_ENABLED', true),
    'domain' => env('CDN_DOMAIN', 'CDN_DOMAIN'),
    'regions' => [
        'us-east-1' => 'https://cdn-us-east-1.transport.yourdomain.com',
        'eu-west-1' => 'https://cdn-eu-west-1.transport.yourdomain.com',
        'ap-southeast-1' => 'https://cdn-ap-southeast-1.transport.yourdomain.com',
    ],
    'cache' => [
        'static_assets' => 31536000, // 1 year
        'images' => 31536000,        // 1 year
        'css' => 604800,             // 1 week
        'js' => 604800,              // 1 week
        'html' => 300,               // 5 minutes
        'api' => 60,                 // 1 minute
    ],
    'compression' => [
        'gzip' => true,
        'brotli' => true,
    ],
    'security' => [
        'cors_origins' => ['https://DOMAIN_NAME', 'https://www.DOMAIN_NAME'],
        'referrer_policy' => 'strict-origin-when-cross-origin',
        'csp' => "default-src 'self'; script-src 'self' 'unsafe-inline' https://cdn.DOMAIN_NAME; style-src 'self' 'unsafe-inline' https://cdn.DOMAIN_NAME; img-src 'self' data: https: https://cdn.DOMAIN_NAME;",
    ],
];
EOF

# Replace placeholders
sed -i "s/CDN_DOMAIN/$CDN_DOMAIN/g" cdn-config.php
sed -i "s/DOMAIN_NAME/$DOMAIN_NAME/g" cdn-config.php

print_success "CDN configuration created"

# Create asset manifest generator
print_status "Creating asset manifest generator..."
cat > generate-manifest.php << 'EOF'
<?php
// Asset Manifest Generator for CDN

class AssetManifest {
    private $baseUrl;
    private $manifest = [];

    public function __construct($baseUrl = '') {
        $this->baseUrl = rtrim($baseUrl, '/');
    }

    public function scanDirectory($directory, $prefix = '') {
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($directory, RecursiveDirectoryIterator::SKIP_DOTS)
        );

        foreach ($iterator as $file) {
            if ($file->isFile()) {
                $relativePath = str_replace($directory, '', $file->getPathname());
                $relativePath = ltrim($relativePath, '/');

                // Skip certain file types
                if (preg_match('/\.(php|md|git|DS_Store)$/i', $relativePath)) {
                    continue;
                }

                $assetKey = $prefix . '/' . $relativePath;
                $this->manifest[$assetKey] = [
                    'url' => $this->baseUrl . '/' . $relativePath,
                    'path' => $file->getPathname(),
                    'size' => $file->getSize(),
                    'modified' => $file->getMTime(),
                    'hash' => hash_file('sha256', $file->getPathname())
                ];
            }
        }
    }

    public function getManifest() {
        return $this->manifest;
    }

    public function saveManifest($filename) {
        $data = [
            'generated_at' => date('c'),
            'base_url' => $this->baseUrl,
            'assets' => $this->manifest
        ];

        file_put_contents($filename, json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
    }

    public function getAssetUrl($asset) {
        return $this->manifest[$asset]['url'] ?? null;
    }
}

// Usage example
if ($argc > 1) {
    $baseUrl = $argv[1];
    $manifest = new AssetManifest($baseUrl);

    // Scan frontend assets
    $manifest->scanDirectory(__DIR__ . '/../frontend/passenger', 'passenger');
    $manifest->scanDirectory(__DIR__ . '/../frontend/driver', 'driver');
    $manifest->scanDirectory(__DIR__ . '/../admin', 'admin');

    // Save manifest
    $manifest->saveManifest(__DIR__ . '/asset-manifest.json');

    echo "Asset manifest generated successfully!\n";
} else {
    echo "Usage: php generate-manifest.php <cdn-base-url>\n";
}
EOF

print_success "Asset manifest generator created"

# Update Nginx configuration to use CDN
print_status "Updating Nginx configuration for CDN..."
NGINX_CONFIG="/etc/nginx/sites-available/$PROJECT_NAME"

if [ -f "$NGINX_CONFIG" ]; then
    # Add CDN headers to static files
    sudo sed -i '/location ~\* \.(js|css|png|jpg|jpeg|gif|ico|svg|woff|woff2|ttf|eot)\$/a \
        add_header X-CDN-Cache "HIT" always;\
        add_header Cache-Control "public, max-age=31536000" always;\
        expires 1y;' "$NGINX_CONFIG"

    # Add CDN redirect for static assets (optional)
    sudo sed -i '/# Static files/a \
    # CDN redirect for static assets (uncomment to use)\
    # location ~* ^/(passenger|driver|admin)/(.*\.(js|css|png|jpg|jpeg|gif|ico|svg|woff|woff2|ttf|eot))\$ {\
    #     return 301 https://CDN_DOMAIN/$1/$2;\
    # }' "$NGINX_CONFIG"

    sudo sed -i "s/CDN_DOMAIN/$CDN_DOMAIN/g" "$NGINX_CONFIG"
    sudo systemctl reload nginx
    print_success "Nginx configuration updated"
fi

# Create CDN monitoring script
print_status "Creating CDN monitoring script..."
cat > monitor-cdn.sh << 'EOF'
#!/bin/bash
# CDN Monitoring Script

S3_BUCKET="S3_BUCKET_NAME"
CDN_DISTRIBUTION_ID="DISTRIBUTION_ID"
CDN_DOMAIN="CDN_DOMAIN"
LOG_FILE="/var/log/tpt-transport/cdn-monitor.log"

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

TIMESTAMP=$(date '+%Y-%m-%d %H:%M:%S')

echo "$TIMESTAMP - Starting CDN monitoring" >> $LOG_FILE

# Check S3 bucket size
print_status "Checking S3 bucket size..."
BUCKET_SIZE=$(aws s3 ls s3://$S3_BUCKET --recursive --summarize | grep "Total Size:" | awk '{print $3}')
echo "S3 Bucket Size: $BUCKET_SIZE bytes" >> $LOG_FILE

# Check CloudFront metrics (requires CloudWatch permissions)
print_status "Checking CloudFront metrics..."
REQUESTS=$(aws cloudwatch get-metric-statistics \
    --namespace AWS/CloudFront \
    --metric-name Requests \
    --dimensions Name=DistributionId,Value=$CDN_DISTRIBUTION_ID \
    --start-time $(date -u -d '1 hour ago' +%Y-%m-%dT%H:%M:%S) \
    --end-time $(date -u +%Y-%m-%dT%H:%M:%S) \
    --period 3600 \
    --statistics Sum | jq -r '.Datapoints[0].Sum')

echo "CloudFront Requests (last hour): $REQUESTS" >> $LOG_FILE

# Check CDN response times
print_status "Checking CDN response times..."
RESPONSE_TIME=$(curl -s -w "%{time_total}" -o /dev/null https://$CDN_DOMAIN/passenger/manifest.json)
echo "CDN Response Time: ${RESPONSE_TIME}s" >> $LOG_FILE

# Check cache hit ratio (if available)
print_status "Checking cache status..."
CACHE_STATUS=$(curl -s -I https://$CDN_DOMAIN/passenger/manifest.json | grep -i "x-cache" | head -1)
echo "Cache Status: $CACHE_STATUS" >> $LOG_FILE

echo "$TIMESTAMP - CDN monitoring completed" >> $LOG_FILE
echo "" >> $LOG_FILE

print_success "CDN monitoring completed"
EOF

# Replace placeholders
sed -i "s/S3_BUCKET_NAME/$S3_BUCKET_NAME/g" monitor-cdn.sh
sed -i "s/CDN_DISTRIBUTION_ID/$DISTRIBUTION_ID/g" monitor-cdn.sh
sed -i "s/CDN_DOMAIN/$CDN_DOMAIN/g" monitor-cdn.sh

chmod +x monitor-cdn.sh
print_success "CDN monitoring script created"

# Create README for CDN setup
print_status "Creating CDN setup documentation..."
cat > CDN-README.md << 'EOF'
# TPT Transport CDN Setup

This directory contains scripts and configuration for setting up a CDN for static assets.

## Files Overview

- `setup-cdn.sh` - Main CDN setup script
- `upload-assets.sh` - Upload static assets to CDN
- `optimize-assets.sh` - Optimize assets before upload
- `cdn-config.php` - PHP configuration for CDN integration
- `generate-manifest.php` - Generate asset manifest for cache busting
- `monitor-cdn.sh` - Monitor CDN performance and usage

## Setup Steps

1. **Configure AWS Credentials**
   ```bash
   aws configure
   ```

2. **Run CDN Setup**
   ```bash
   ./setup-cdn.sh
   ```

3. **Optimize Assets**
   ```bash
   ./optimize-assets.sh
   ```

4. **Upload Assets**
   ```bash
   ./upload-assets.sh
   ```

5. **Generate Asset Manifest**
   ```bash
   php generate-manifest.php https://CDN_DOMAIN
   ```

## CDN Configuration

The CDN is configured with:
- **CloudFront Distribution** for global content delivery
- **S3 Bucket** for asset storage
- **Optimized Caching** rules for different file types
- **HTTPS Enforcement** for security
- **CORS Support** for cross-origin requests

## Cache Strategy

- **JavaScript/CSS**: 1 week cache, 1 year max
- **Images**: 1 year cache
- **HTML**: 5 minutes cache
- **API**: 1 minute cache

## Monitoring

Run the monitoring script to check:
- S3 bucket usage
- CloudFront request metrics
- Response times
- Cache hit ratios

```bash
./monitor-cdn.sh
```

## Integration

Update your application configuration to use CDN URLs:

```php
$config = require 'cdn-config.php';
$assetUrl = $config['domain'] . '/passenger/js/app.js';
```

## Security

- HTTPS-only access
- CORS restrictions
- Origin access control
- Regular security updates
EOF

# Replace placeholder
sed -i "s/CDN_DOMAIN/$CDN_DOMAIN/g" CDN-README.md

print_success "CDN setup documentation created"

print_success "🎉 CDN setup completed!"
print_warning "Next steps:"
echo "1. Run: ./optimize-assets.sh"
echo "2. Run: ./upload-assets.sh"
echo "3. Update your application to use CDN URLs"
echo "4. Set up monitoring: ./monitor-cdn.sh"
echo "5. Configure DNS for $CDN_DOMAIN"

print_status "CDN is ready for use!"
print_status "CDN Domain: https://$CDN_DOMAIN"
print_status "S3 Bucket: $S3_BUCKET_NAME"
print_status "CloudFront Distribution: $DISTRIBUTION_ID"
