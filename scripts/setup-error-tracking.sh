#!/bin/bash

# TPT Transport Error Tracking and Alerting Setup Script
# This script sets up comprehensive error tracking and alerting systems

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
SLACK_WEBHOOK_URL=${SLACK_WEBHOOK_URL:-""}
EMAIL_RECIPIENTS=${EMAIL_RECIPIENTS:-"admin@$DOMAIN_NAME"}
SENTRY_DSN=${SENTRY_DSN:-""}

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

print_status "Starting TPT Transport error tracking and alerting setup..."

# Install required packages for error tracking
print_status "Installing required packages..."
sudo apt update
sudo apt install -y \
    postfix \
    mailutils \
    curl \
    jq \
    python3 \
    python3-pip \
    python3-dev \
    build-essential

print_success "Required packages installed"

# Install Sentry CLI
print_status "Installing Sentry CLI..."
curl -sL https://sentry.io/get-cli/ | bash
print_success "Sentry CLI installed"

# Create Sentry configuration
print_status "Creating Sentry configuration..."
cat > sentry.properties << 'EOF'
defaults.url=https://sentry.io/
defaults.org=tpt-transport
defaults.project=tpt-transport-backend
auth.token=YOUR_SENTRY_AUTH_TOKEN
EOF

print_success "Sentry configuration created"

# Create PHP error handler with Sentry integration
print_status "Creating PHP error handler..."
cat > backend/src/Core/ErrorHandler.php << 'EOF'
<?php

namespace TPT\Core;

use TPT\Core\Logger;
use TPT\Core\Database;

/**
 * Enhanced Error Handler with Sentry Integration
 */
class ErrorHandler
{
    private static $sentryDsn = null;
    private static $environment = 'production';
    private static $logger;
    private static $db;

    public static function init($sentryDsn = null, $environment = 'production')
    {
        self::$sentryDsn = $sentryDsn;
        self::$environment = $environment;
        self::$logger = Logger::getInstance();
        self::$db = Database::getInstance();

        // Set error reporting level
        error_reporting(E_ALL);
        ini_set('display_errors', 0);
        ini_set('display_startup_errors', 0);
        ini_set('log_errors', 1);
        ini_set('error_log', '/var/log/tpt-transport/php-errors.log');

        // Register error handlers
        set_error_handler([self::class, 'handleError']);
        set_exception_handler([self::class, 'handleException']);
        register_shutdown_function([self::class, 'handleShutdown']);
    }

    /**
     * Handle PHP errors
     */
    public static function handleError($errno, $errstr, $errfile, $errline)
    {
        $error = [
            'type' => 'error',
            'level' => self::getErrorLevel($errno),
            'message' => $errstr,
            'file' => $errfile,
            'line' => $errline,
            'timestamp' => date('c'),
            'environment' => self::$environment,
            'request_uri' => $_SERVER['REQUEST_URI'] ?? '',
            'user_agent' => $_SERVER['HTTP_USER_AGENT'] ?? '',
            'remote_ip' => $_SERVER['REMOTE_ADDR'] ?? '',
            'user_id' => $_SESSION['user_id'] ?? null,
            'trace' => debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS)
        ];

        self::logError($error);
        self::sendToSentry($error);

        // Don't execute PHP's internal error handler
        return true;
    }

    /**
     * Handle uncaught exceptions
     */
    public static function handleException($exception)
    {
        $error = [
            'type' => 'exception',
            'level' => 'error',
            'message' => $exception->getMessage(),
            'file' => $exception->getFile(),
            'line' => $exception->getLine(),
            'timestamp' => date('c'),
            'environment' => self::$environment,
            'request_uri' => $_SERVER['REQUEST_URI'] ?? '',
            'user_agent' => $_SERVER['HTTP_USER_AGENT'] ?? '',
            'remote_ip' => $_SERVER['REMOTE_ADDR'] ?? '',
            'user_id' => $_SESSION['user_id'] ?? null,
            'trace' => $exception->getTrace(),
            'exception_class' => get_class($exception)
        ];

        self::logError($error);
        self::sendToSentry($error);

        // Send error response
        if (!headers_sent()) {
            http_response_code(500);
            header('Content-Type: application/json');
            echo json_encode([
                'error' => 'Internal Server Error',
                'message' => self::$environment === 'development' ? $exception->getMessage() : 'Something went wrong'
            ]);
        }

        exit(1);
    }

    /**
     * Handle shutdown errors
     */
    public static function handleShutdown()
    {
        $error = error_get_last();
        if ($error !== null && in_array($error['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR])) {
            $shutdownError = [
                'type' => 'shutdown_error',
                'level' => 'critical',
                'message' => $error['message'],
                'file' => $error['file'],
                'line' => $error['line'],
                'timestamp' => date('c'),
                'environment' => self::$environment,
                'request_uri' => $_SERVER['REQUEST_URI'] ?? '',
                'user_agent' => $_SERVER['HTTP_USER_AGENT'] ?? '',
                'remote_ip' => $_SERVER['REMOTE_ADDR'] ?? '',
                'user_id' => $_SESSION['user_id'] ?? null
            ];

            self::logError($shutdownError);
            self::sendToSentry($shutdownError);
        }
    }

    /**
     * Log error to database and file
     */
    private static function logError($error)
    {
        try {
            // Log to file
            self::$logger->error('Application Error', $error);

            // Log to database
            $query = "
                INSERT INTO error_logs (
                    error_type, error_level, message, file, line,
                    request_uri, user_agent, remote_ip, user_id,
                    stack_trace, environment, created_at
                ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())
            ";

            $stmt = self::$db->prepare($query);
            $stmt->execute([
                $error['type'],
                $error['level'],
                $error['message'],
                $error['file'] ?? null,
                $error['line'] ?? null,
                $error['request_uri'],
                $error['user_agent'],
                $error['remote_ip'],
                $error['user_id'],
                json_encode($error['trace'] ?? []),
                self::$environment
            ]);

        } catch (\Exception $e) {
            // Fallback to basic logging if database fails
            error_log('Error logging failed: ' . $e->getMessage());
            error_log('Original error: ' . json_encode($error));
        }
    }

    /**
     * Send error to Sentry
     */
    private static function sendToSentry($error)
    {
        if (!self::$sentryDsn) {
            return;
        }

        try {
            // Prepare Sentry payload
            $payload = [
                'event_id' => bin2hex(random_bytes(16)),
                'timestamp' => time(),
                'platform' => 'php',
                'level' => $error['level'],
                'logger' => 'tpt-transport',
                'server_name' => gethostname(),
                'environment' => self::$environment,
                'user' => [
                    'ip_address' => $error['remote_ip'],
                    'id' => $error['user_id']
                ],
                'request' => [
                    'url' => $error['request_uri'],
                    'method' => $_SERVER['REQUEST_METHOD'] ?? 'GET',
                    'headers' => [
                        'User-Agent' => $error['user_agent']
                    ]
                ],
                'exception' => [
                    'values' => [
                        [
                            'type' => $error['exception_class'] ?? 'Error',
                            'value' => $error['message'],
                            'stacktrace' => [
                                'frames' => array_map(function($frame) {
                                    return [
                                        'filename' => $frame['file'] ?? 'unknown',
                                        'lineno' => $frame['line'] ?? 0,
                                        'function' => $frame['function'] ?? 'unknown'
                                    ];
                                }, $error['trace'] ?? [])
                            ]
                        ]
                    ]
                ],
                'tags' => [
                    'error_type' => $error['type'],
                    'environment' => self::$environment
                ]
            ];

            // Send to Sentry
            $ch = curl_init();
            curl_setopt($ch, CURLOPT_URL, self::$sentryDsn);
            curl_setopt($ch, CURLOPT_POST, true);
            curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($payload));
            curl_setopt($ch, CURLOPT_HTTPHEADER, [
                'Content-Type: application/json',
                'X-Sentry-Auth: Sentry sentry_version=7, sentry_key=' . self::extractSentryKey(self::$sentryDsn)
            ]);
            curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
            curl_setopt($ch, CURLOPT_TIMEOUT, 5);

            $response = curl_exec($ch);
            curl_close($ch);

        } catch (\Exception $e) {
            // Don't let Sentry errors break the application
            error_log('Sentry error reporting failed: ' . $e->getMessage());
        }
    }

    /**
     * Extract Sentry key from DSN
     */
    private static function extractSentryKey($dsn)
    {
        if (preg_match('/https:\/\/([^:]+):[^@]+@/', $dsn, $matches)) {
            return $matches[1];
        }
        return '';
    }

    /**
     * Convert PHP error number to string level
     */
    private static function getErrorLevel($errno)
    {
        $levels = [
            E_ERROR => 'error',
            E_WARNING => 'warning',
            E_PARSE => 'error',
            E_NOTICE => 'info',
            E_CORE_ERROR => 'error',
            E_CORE_WARNING => 'warning',
            E_COMPILE_ERROR => 'error',
            E_COMPILE_WARNING => 'warning',
            E_USER_ERROR => 'error',
            E_USER_WARNING => 'warning',
            E_USER_NOTICE => 'info',
            E_STRICT => 'info',
            E_RECOVERABLE_ERROR => 'error',
            E_DEPRECATED => 'warning',
            E_USER_DEPRECATED => 'warning'
        ];

        return $levels[$errno] ?? 'unknown';
    }

    /**
     * Report custom error
     */
    public static function reportError($message, $context = [], $level = 'error')
    {
        $error = [
            'type' => 'custom_error',
            'level' => $level,
            'message' => $message,
            'file' => $context['file'] ?? __FILE__,
            'line' => $context['line'] ?? __LINE__,
            'timestamp' => date('c'),
            'environment' => self::$environment,
            'request_uri' => $_SERVER['REQUEST_URI'] ?? '',
            'user_agent' => $_SERVER['HTTP_USER_AGENT'] ?? '',
            'remote_ip' => $_SERVER['REMOTE_ADDR'] ?? '',
            'user_id' => $_SESSION['user_id'] ?? null,
            'context' => $context
        ];

        self::logError($error);
        self::sendToSentry($error);
    }
}
EOF

print_success "PHP error handler created"

# Create JavaScript error tracking
print_status "Creating JavaScript error tracking..."
cat > frontend/passenger/js/error-tracking.js << 'EOF'
/**
 * Frontend Error Tracking for TPT Transport
 */

class ErrorTracker {
    constructor(options = {}) {
        this.sentryDsn = options.sentryDsn || null;
        this.environment = options.environment || 'production';
        this.userId = options.userId || null;
        this.init();
    }

    init() {
        // Global error handler
        window.addEventListener('error', (event) => {
            this.trackError({
                message: event.message,
                filename: event.filename,
                lineno: event.lineno,
                colno: event.colno,
                error: event.error,
                type: 'javascript_error'
            });
        });

        // Promise rejection handler
        window.addEventListener('unhandledrejection', (event) => {
            this.trackError({
                message: event.reason?.message || 'Unhandled Promise Rejection',
                stack: event.reason?.stack,
                type: 'promise_rejection'
            });
        });

        // Vue.js error handler (if using Vue)
        if (window.Vue) {
            window.Vue.config.errorHandler = (error, instance, info) => {
                this.trackError({
                    message: error.message,
                    stack: error.stack,
                    component: instance?.$?.type?.name,
                    info: info,
                    type: 'vue_error'
                });
            };
        }

        // Track page performance
        this.trackPerformance();

        // Track user interactions
        this.trackUserInteractions();
    }

    trackError(error) {
        const errorData = {
            ...error,
            timestamp: new Date().toISOString(),
            userAgent: navigator.userAgent,
            url: window.location.href,
            userId: this.userId,
            environment: this.environment,
            viewport: {
                width: window.innerWidth,
                height: window.innerHeight
            },
            connection: navigator.connection || navigator.mozConnection || navigator.webkitConnection
        };

        // Send to backend
        this.sendToBackend(errorData);

        // Send to Sentry if configured
        if (this.sentryDsn) {
            this.sendToSentry(errorData);
        }

        // Log to console in development
        if (this.environment === 'development') {
            console.error('Error tracked:', errorData);
        }
    }

    sendToBackend(errorData) {
        fetch('/api/errors', {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
            },
            body: JSON.stringify(errorData)
        }).catch(err => {
            console.warn('Failed to send error to backend:', err);
        });
    }

    sendToSentry(errorData) {
        if (!this.sentryDsn) return;

        // Simplified Sentry payload
        const payload = {
            event_id: this.generateId(),
            timestamp: Date.now() / 1000,
            platform: 'javascript',
            level: 'error',
            logger: 'tpt-transport-frontend',
            environment: this.environment,
            user: {
                id: this.userId
            },
            request: {
                url: window.location.href,
                headers: {
                    'User-Agent': navigator.userAgent
                }
            },
            exception: {
                values: [{
                    type: errorData.type,
                    value: errorData.message,
                    stacktrace: {
                        frames: this.parseStackTrace(errorData.stack)
                    }
                }]
            },
            tags: {
                error_type: errorData.type,
                environment: this.environment
            }
        };

        fetch(this.sentryDsn, {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json'
            },
            body: JSON.stringify(payload)
        }).catch(err => {
            console.warn('Failed to send error to Sentry:', err);
        });
    }

    trackPerformance() {
        // Track page load performance
        window.addEventListener('load', () => {
            setTimeout(() => {
                const perfData = performance.getEntriesByType('navigation')[0];
                if (perfData) {
                    this.trackError({
                        type: 'performance',
                        message: 'Page load performance',
                        loadTime: perfData.loadEventEnd - perfData.fetchStart,
                        domContentLoaded: perfData.domContentLoadedEventEnd - perfData.fetchStart,
                        firstPaint: performance.getEntriesByName('first-paint')[0]?.startTime,
                        firstContentfulPaint: performance.getEntriesByName('first-contentful-paint')[0]?.startTime
                    });
                }
            }, 0);
        });

        // Track long tasks
        if ('PerformanceObserver' in window) {
            const observer = new PerformanceObserver((list) => {
                for (const entry of list.getEntries()) {
                    if (entry.duration > 50) { // Long task > 50ms
                        this.trackError({
                            type: 'performance',
                            message: 'Long task detected',
                            duration: entry.duration,
                            startTime: entry.startTime
                        });
                    }
                }
            });
            observer.observe({ entryTypes: ['longtask'] });
        }
    }

    trackUserInteractions() {
        // Track unhandled user interactions that might cause errors
        let lastClickTime = 0;
        document.addEventListener('click', (event) => {
            const now = Date.now();
            if (now - lastClickTime < 100) { // Rapid clicking
                this.trackError({
                    type: 'user_interaction',
                    message: 'Rapid clicking detected',
                    target: event.target.tagName,
                    timeDiff: now - lastClickTime
                });
            }
            lastClickTime = now;
        });

        // Track form submissions
        document.addEventListener('submit', (event) => {
            const form = event.target;
            const inputs = Array.from(form.querySelectorAll('input, select, textarea'));

            // Check for empty required fields
            const emptyRequired = inputs.filter(input =>
                input.hasAttribute('required') && !input.value.trim()
            );

            if (emptyRequired.length > 0) {
                this.trackError({
                    type: 'form_validation',
                    message: 'Form submitted with empty required fields',
                    formId: form.id || form.name,
                    emptyFields: emptyRequired.map(input => input.name || input.id)
                });
            }
        });
    }

    parseStackTrace(stack) {
        if (!stack) return [];

        return stack.split('\n').slice(1).map(line => {
            const match = line.match(/at (.+) \((.+):(\d+):(\d+)\)/) ||
                         line.match(/at (.+):(\d+):(\d+)/);

            if (match) {
                return {
                    function: match[1],
                    filename: match[2],
                    lineno: parseInt(match[3]),
                    colno: parseInt(match[4] || 0)
                };
            }

            return {
                function: line.trim(),
                filename: 'unknown',
                lineno: 0,
                colno: 0
            };
        });
    }

    generateId() {
        return 'xxxxxxxx-xxxx-4xxx-yxxx-xxxxxxxxxxxx'.replace(/[xy]/g, function(c) {
            const r = Math.random() * 16 | 0;
            const v = c === 'x' ? r : (r & 0x3 | 0x8);
            return v.toString(16);
        });
    }

    // Public method to manually track errors
    captureException(error, context = {}) {
        this.trackError({
            message: error.message,
            stack: error.stack,
            type: 'manual_exception',
            ...context
        });
    }

    // Public method to track custom messages
    captureMessage(message, level = 'info', context = {}) {
        this.trackError({
            message: message,
            type: 'custom_message',
            level: level,
            ...context
        });
    }
}

// Initialize error tracking
if (typeof window !== 'undefined') {
    window.ErrorTracker = ErrorTracker;
}
EOF

print_success "JavaScript error tracking created"

# Create alerting system
print_status "Creating alerting system..."
cat > alert-system.sh << 'EOF'
#!/bin/bash
# TPT Transport Alerting System

set -e

# Configuration
LOG_FILE="/var/log/tpt-transport/alerts.log"
SLACK_WEBHOOK_URL="YOUR_SLACK_WEBHOOK_URL"
EMAIL_RECIPIENTS="admin@transport.yourdomain.com"
SMTP_SERVER="localhost"
SMTP_PORT="25"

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

TIMESTAMP=$(date '+%Y-%m-%d %H:%M:%S')

# Function to send Slack alert
send_slack_alert() {
    local message="$1"
    local color="$2"
    local title="$3"

    if [ -n "$SLACK_WEBHOOK_URL" ]; then
        curl -X POST -H 'Content-type: application/json' \
             --data "{
               \"attachments\": [
                 {
                   \"color\": \"$color\",
                   \"title\": \"$title\",
                   \"text\": \"$message\",
                   \"footer\": \"TPT Transport Alert System\",
                   \"ts\": $(date +%s)
                 }
               ]
             }" \
             "$SLACK_WEBHOOK_URL" 2>/dev/null || true
    fi
}

# Function to send email alert
send_email_alert() {
    local subject="$1"
    local message="$2"

    if command -v mail &> /dev/null; then
        echo "$message" | mail -s "$subject" "$EMAIL_RECIPIENTS" 2>/dev/null || true
    fi
}

# Function to log alert
log_alert() {
    local level="$1"
    local message="$2"
    echo "$TIMESTAMP [$level] $message" >> "$LOG_FILE"
}

# Check system resources
check_system_resources() {
    print_status "Checking system resources..."

    # CPU usage
    CPU_USAGE=$(top -bn1 | grep "Cpu(s)" | sed "s/.*, *\([0-9.]*\)%* id.*/\1/" | awk '{print 100 - $1}')
    if (( $(echo "$CPU_USAGE > 90" | bc -l) )); then
        local message="CRITICAL: CPU usage is ${CPU_USAGE}%"
        log_alert "CRITICAL" "$message"
        send_slack_alert "$message" "danger" "High CPU Usage"
        send_email_alert "TPT Transport - CRITICAL: High CPU Usage" "$message"
    elif (( $(echo "$CPU_USAGE > 80" | bc -l) )); then
        local message="WARNING: CPU usage is ${CPU_USAGE}%"
        log_alert "WARNING" "$message"
        send_slack_alert "$message" "warning" "High CPU Usage"
    fi

    # Memory usage
    MEM_USAGE=$(free | grep Mem | awk '{printf "%.2f", $3/$2 * 100.0}')
    if (( $(echo "$MEM_USAGE > 90" | bc -l) )); then
        local message="CRITICAL: Memory usage is ${MEM_USAGE}%"
        log_alert "CRITICAL" "$message"
        send_slack_alert "$message" "danger" "High Memory Usage"
        send_email_alert "TPT Transport - CRITICAL: High Memory Usage" "$message"
    elif (( $(echo "$MEM_USAGE > 80" | bc -l) )); then
        local message="WARNING: Memory usage is ${MEM_USAGE}%"
        log_alert "WARNING" "$message"
        send_slack_alert "$message" "warning" "High Memory Usage"
    fi

    # Disk usage
    DISK_USAGE=$(df / | tail -1 | awk '{print $5}' | sed 's/%//')
    if [ "$DISK_USAGE" -gt 90 ]; then
        local message="CRITICAL: Disk usage is ${DISK_USAGE}%"
        log_alert "CRITICAL" "$message"
        send_slack_alert "$message" "danger" "High Disk Usage"
        send_email_alert "TPT Transport - CRITICAL: High Disk Usage" "$message"
    elif [ "$DISK_USAGE" -gt 80 ]; then
        local message="WARNING: Disk usage is ${DISK_USAGE}%"
        log_alert "WARNING" "$message"
        send_slack_alert "$message" "warning" "High Disk Usage"
    fi
}

# Check service health
check_service_health() {
    print_status "Checking service health..."

    # Nginx
    if ! systemctl is-active --quiet nginx; then
        local message="CRITICAL: Nginx service is down"
        log_alert "CRITICAL" "$message"
        send_slack_alert "$message" "danger" "Service Down"
        send_email_alert "TPT Transport - CRITICAL: Nginx Down" "$message"
    fi

    # PHP-FPM
    if ! systemctl is-active --quiet php8.3-fpm; then
        local message="CRITICAL: PHP-FPM service is down"
        log_alert "CRITICAL" "$message"
        send_slack_alert "$message" "danger" "Service Down"
        send_email_alert "TPT Transport - CRITICAL: PHP-FPM Down" "$message"
    fi

    # PostgreSQL
    if ! systemctl is-active --quiet postgresql; then
        local message="CRITICAL: PostgreSQL service is down"
        log_alert "CRITICAL" "$message"
        send_slack_alert "$message" "danger" "Service Down"
        send_email_alert "TPT Transport - CRITICAL: PostgreSQL Down" "$message"
    fi

    # Redis
    if ! systemctl is-active --quiet redis-server; then
        local message="CRITICAL: Redis service is down"
        log_alert "CRITICAL" "$message"
        send_slack_alert "$message" "danger" "Service Down"
        send_email_alert "TPT Transport - CRITICAL: Redis Down" "$message"
    fi

    # Elasticsearch
    if ! systemctl is-active --quiet elasticsearch; then
        local message="WARNING: Elasticsearch service is down"
        log_alert "WARNING" "$message"
        send_slack_alert "$message" "warning" "Service Down"
    fi
}

# Check application health
check_application_health() {
    print_status "Checking application health..."

    # HTTP health check
    HTTP_STATUS=$(curl -s -o /dev/null -w "%{http_code}" http://localhost/health 2>/dev/null || echo "000")
    if [ "$HTTP_STATUS" != "200" ]; then
        local message="CRITICAL: Application health check failed (HTTP $HTTP_STATUS)"
        log_alert "CRITICAL" "$message"
        send_slack_alert "$message" "danger" "Application Health"
        send_email_alert "TPT Transport - CRITICAL: Application Health Check Failed" "$message"
    fi

    # Database connection check
    if command -v psql &> /dev/null; then
        DB_CONNECTIONS=$(psql -h localhost -U tpt_user -d tpt_transport_prod -t -c "SELECT count(*) FROM pg_stat_activity WHERE state = 'active';" 2>/dev/null || echo "error")
        if [ "$DB_CONNECTIONS" = "error" ]; then
            local message="WARNING: Database connection check failed"
            log_alert "WARNING" "$message"
            send_slack_alert "$message" "warning" "Database Issue"
        elif [ "$DB_CONNECTIONS" -gt 100 ]; then
            local message="WARNING: High database connections ($DB_CONNECTIONS active)"
            log_alert "WARNING" "$message"
            send_slack_alert "$message" "warning" "Database Load"
        fi
    fi
}

# Check error rates
check_error_rates() {
    print_status "Checking error rates..."

    # Check recent PHP errors
    if [ -f "/var/log/php/error.log" ]; then
        ERROR_COUNT=$(tail -n 1000 /var/log/php/error.log | grep -c "$(date '+%Y-%m-%d')" 2>/dev/null || echo "0")
        if [ "$ERROR_COUNT" -gt 50 ]; then
            local message="WARNING: High PHP error rate ($ERROR_COUNT errors in last 1000 lines)"
            log_alert "WARNING" "$message"
            send_slack_alert "$message" "warning" "High Error Rate"
        fi
    fi

    # Check recent application errors
    if [ -f "/var/log/tpt-transport/app.log" ]; then
        APP_ERROR_COUNT=$(tail -n 1000 /var/log/tpt-transport/app.log | grep -c "ERROR" 2>/dev/null || echo "0")
        if [ "$APP_ERROR_COUNT" -gt 20 ]; then
            local message="WARNING: High application error rate ($APP_ERROR_COUNT errors in last 1000 lines)"
            log_alert "WARNING" "$message"
            send_slack_alert "$message" "warning" "High Error Rate"
        fi
    fi
}

# Check SSL certificate expiry
check_ssl_certificate() {
    print_status "Checking SSL certificate expiry..."

    if [ -f "/etc/letsencrypt/live/$DOMAIN_NAME/cert.pem" ]; then
        EXPIRY_DATE=$(openssl x509 -in /etc/letsencrypt/live/$DOMAIN_NAME/cert.pem -noout -enddate 2>/dev/null | cut -d= -f2)
        if [ -n "$EXPIRY_DATE" ]; then
            EXPIRY_SECONDS=$(date -d "$EXPIRY_DATE" +%s)
            CURRENT_SECONDS=$(date +%s)
            DAYS_LEFT=$(( ($EXPIRY_SECONDS - $CURRENT_SECONDS) / 86400 ))

            if [ "$DAYS_LEFT" -lt 7 ]; then
                local message="CRITICAL: SSL certificate expires in $DAYS_LEFT days"
                log_alert "CRITICAL" "$message"
                send_slack_alert "$message" "danger" "SSL Certificate"
                send_email_alert "TPT Transport - CRITICAL: SSL Certificate Expiring" "$message"
            elif [ "$DAYS_LEFT" -lt 30 ]; then
                local message="WARNING: SSL certificate expires in $DAYS_LEFT days"
                log_alert "WARNING" "$message"
                send_slack_alert "$message" "warning" "SSL Certificate"
            fi
        fi
    fi
}

# Main monitoring function
main() {
    print_status "Starting TPT Transport monitoring..."

    check_system_resources
    check_service_health
    check_application_health
    check_error_rates
    check_ssl_certificate

    print_success "Monitoring completed"
}

# Run main function
main "$@"
EOF

chmod +x alert-system.sh
print_success "Alerting system created"

# Create error log analysis script
print_status "Creating error log analysis script..."
cat > analyze-errors.sh << 'EOF'
#!/bin/bash
# Error Log Analysis Script

set -e

# Configuration
LOG_DIR="/var/log/tpt-transport"
REPORT_FILE="/var/log/tpt-transport/error-analysis-$(date +%Y%m%d).txt"
ANALYSIS_PERIOD="24 hours ago"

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

print_error() {
    echo -e "${RED}[ERROR]${NC} $1"
}

# Function to analyze PHP errors
analyze_php_errors() {
    echo "=== PHP Error Analysis ===" >> "$REPORT_FILE"
    echo "Analysis Period: $ANALYSIS_PERIOD to $(date)" >> "$REPORT_FILE"
    echo "" >> "$REPORT_FILE"

    if [ -f "/var/log/php/error.log" ]; then
        # Count errors by type
        echo "Errors by Type:" >> "$REPORT_FILE"
        tail -n 10000 /var/log/php/error.log | grep "$(date -d "$ANALYSIS_PERIOD" '+%Y-%m-%d')" | \
            sed -n 's/.*\[\([^]]*\)\] \([^:]*\):.*/\2/p' | sort | uniq -c | sort -nr >> "$REPORT_FILE"

        echo "" >> "$REPORT_FILE"

        # Most common error messages
        echo "Most Common Error Messages:" >> "$REPORT_FILE"
        tail -n 10000 /var/log/php/error.log | grep "$(date -d "$ANALYSIS_PERIOD" '+%Y-%m-%d')" | \
            sed -n 's/.*: \(.*\) in .*/\1/p' | sort | uniq -c | sort -nr | head -10 >> "$REPORT_FILE"

        echo "" >> "$REPORT_FILE"

        # Errors by file
        echo "Errors by File:" >> "$REPORT_FILE"
        tail -n 10000 /var/log/php/error.log | grep "$(date -d "$ANALYSIS_PERIOD" '+%Y-%m-%d')" | \
            sed -n 's/.* in \(.*\) on line .*/\1/p' | sort | uniq -c | sort -nr | head -10 >> "$REPORT_FILE"

        echo "" >> "$REPORT_FILE"
    else
        echo "PHP error log not found" >> "$REPORT_FILE"
    fi
}

# Function to analyze application errors
analyze_app_errors() {
    echo "=== Application Error Analysis ===" >> "$REPORT_FILE"

    if [ -f "$LOG_DIR/app.log" ]; then
        # Count errors by level
        echo "Errors by Level:" >> "$REPORT_FILE"
        tail -n 10000 "$LOG_DIR/app.log" | grep "$(date -d "$ANALYSIS_PERIOD" '+%Y-%m-%d')" | \
            grep "ERROR\|CRITICAL\|WARNING" | \
            sed -n 's/.* - \([A-Z]*\) - .*/\1/p' | sort | uniq -c | sort -nr >> "$REPORT_FILE"

        echo "" >> "$REPORT_FILE"

        # Most common error messages
        echo "Most Common Application Errors:" >> "$REPORT_FILE"
        tail -n 10000 "$LOG_DIR/app.log" | grep "$(date -d "$ANALYSIS_PERIOD" '+%Y-%m-%d')" | \
            grep "ERROR\|CRITICAL" | \
            sed -n 's/.* - ERROR - [^:]*: \(.*\)/\1/p' | sort | uniq -c | sort -nr | head -10 >> "$REPORT_FILE"

        echo "" >> "$REPORT_FILE"
    else
        echo "Application log not found" >> "$REPORT_FILE"
    fi
}

# Function to analyze Nginx errors
analyze_nginx_errors() {
    echo "=== Nginx Error Analysis ===" >> "$REPORT_FILE"

    if [ -f "/var/log/nginx/error.log" ]; then
        # Count errors by type
        echo "Nginx Errors by Type:" >> "$REPORT_FILE"
        tail -n 10000 /var/log/nginx/error.log | grep "$(date -d "$ANALYSIS_PERIOD" '+%Y-%m-%d')" | \
            sed -n 's/.*\[\([^]]*\)\] \([0-9]*\)#.*/\1/p' | sort | uniq -c | sort -nr >> "$REPORT_FILE"

        echo "" >> "$REPORT_FILE"

        # Most common error messages
        echo "Most Common Nginx Errors:" >> "$REPORT_FILE"
        tail -n 10000 /var/log/nginx/error.log | grep "$(date -d "$ANALYSIS_PERIOD" '+%Y-%m-%d')" | \
            sed -n 's/.*, \(.*\), .*/\1/p' | sort | uniq -c | sort -nr | head -10 >> "$REPORT_FILE"

        echo "" >> "$REPORT_FILE"
    else
        echo "Nginx error log not found" >> "$REPORT_FILE"
    fi
}

# Function to analyze access patterns
analyze_access_patterns() {
    echo "=== Access Pattern Analysis ===" >> "$REPORT_FILE"

    if [ -f "/var/log/nginx/access.log" ]; then
        # HTTP status codes
        echo "HTTP Status Codes:" >> "$REPORT_FILE"
        tail -n 10000 /var/log/nginx/access.log | grep "$(date -d "$ANALYSIS_PERIOD" '+%Y-%m-%d')" | \
            awk '{print $9}' | sort | uniq -c | sort -nr >> "$REPORT_FILE"

        echo "" >> "$REPORT_FILE"

        # Top requesting IPs
        echo "Top Requesting IPs:" >> "$REPORT_FILE"
        tail -n 10000 /var/log/nginx/access.log | grep "$(date -d "$ANALYSIS_PERIOD" '+%Y-%m-%d')" | \
            awk '{print $1}' | sort | uniq -c | sort -nr | head -10 >> "$REPORT_FILE"

        echo "" >> "$REPORT_FILE"

        # Most requested URLs
        echo "Most Requested URLs:" >> "$REPORT_FILE"
        tail -n 10000 /var/log/nginx/access.log | grep "$(date -d "$ANALYSIS_PERIOD" '+%Y-%m-%d')" | \
            awk '{print $7}' | sort | uniq -c | sort -nr | head -10 >> "$REPORT_FILE"

        echo "" >> "$REPORT_FILE"
    else
        echo "Nginx access log not found" >> "$REPORT_FILE"
    fi
}

# Function to generate summary
generate_summary() {
    echo "=== Error Analysis Summary ===" >> "$REPORT_FILE"
    echo "Generated: $(date)" >> "$REPORT_FILE"
    echo "Period: $ANALYSIS_PERIOD to $(date)" >> "$REPORT_FILE"
    echo "" >> "$REPORT_FILE"

    # Count total errors
    TOTAL_PHP_ERRORS=$(tail -n 10000 /var/log/php/error.log 2>/dev/null | grep "$(date -d "$ANALYSIS_PERIOD" '+%Y-%m-%d')" | wc -l)
    TOTAL_APP_ERRORS=$(tail -n 10000 "$LOG_DIR/app.log" 2>/dev/null | grep "$(date -d "$ANALYSIS_PERIOD" '+%Y-%m-%d')" | grep -c "ERROR\|CRITICAL")
    TOTAL_NGINX_ERRORS=$(tail -n 10000 /var/log/nginx/error.log 2>/dev/null | grep "$(date -d "$ANALYSIS_PERIOD" '+%Y-%m-%d')" | wc -l)

    echo "Total PHP Errors: $TOTAL_PHP_ERRORS" >> "$REPORT_FILE"
    echo "Total Application Errors: $TOTAL_APP_ERRORS" >> "$REPORT_FILE"
    echo "Total Nginx Errors: $TOTAL_NGINX_ERRORS" >> "$REPORT_FILE"
    echo "Total Errors: $((TOTAL_PHP_ERRORS + TOTAL_APP_ERRORS + TOTAL_NGINX_ERRORS))" >> "$REPORT_FILE"
    echo "" >> "$REPORT_FILE"

    # Recommendations
    echo "Recommendations:" >> "$REPORT_FILE"
    if [ "$TOTAL_PHP_ERRORS" -gt 100 ]; then
        echo "- High PHP error rate detected. Review PHP error logs for patterns." >> "$REPORT_FILE"
    fi
    if [ "$TOTAL_APP_ERRORS" -gt 50 ]; then
        echo "- High application error rate detected. Check application logs for issues." >> "$REPORT_FILE"
    fi
    if [ "$TOTAL_NGINX_ERRORS" -gt 200 ]; then
        echo "- High Nginx error rate detected. Review web server configuration." >> "$REPORT_FILE"
    fi
    echo "" >> "$REPORT_FILE"
}

# Main function
main() {
    print_status "Starting error log analysis..."

    # Create report file
    echo "TPT Transport Error Analysis Report" > "$REPORT_FILE"
    echo "===================================" >> "$REPORT_FILE"
    echo "" >> "$REPORT_FILE"

    analyze_php_errors
    analyze_app_errors
    analyze_nginx_errors
    analyze_access_patterns
    generate_summary

    print_success "Error analysis completed: $REPORT_FILE"

    # Display summary
    echo ""
    echo "=== Quick Summary ==="
    tail -n 10 "$REPORT_FILE"
}

# Run main function
main "$@"
EOF

chmod +x analyze-errors.sh
print_success "Error log analysis script created"

# Set up automated error monitoring
print_status "Setting up automated error monitoring..."
sudo tee /etc/cron.d/tpt-error-monitoring > /dev/null <<EOF
# TPT Transport Error Monitoring

# Run error analysis daily at 6 AM
0 6 * * * root /var/www/$PROJECT_NAME/analyze-errors.sh

# Run alerting system every 10 minutes
*/10 * * * * root /var/www/$PROJECT_NAME/alert-system.sh

# Clean up old error analysis reports (keep last 30 days)
0 7 * * * root find /var/log/tpt-transport -name "error-analysis-*.txt" -mtime +30 -delete
EOF

sudo chmod 644 /etc/cron.d/tpt-error-monitoring
print_success "Automated error monitoring configured"

# Create error tracking API endpoint
print_status "Creating error tracking API endpoint..."
cat > backend/src/Api/Controllers/ErrorController.php << 'EOF'
<?php

namespace TPT\Api\Controllers;

use TPT\Core\Database;
use TPT\Core\Response;
use TPT\Core\Request;
use TPT\Core\Validator;

/**
 * Error Tracking API Controller
 */
class ErrorController
{
    private $db;
    private $response;

    public function __construct()
    {
        $this->db = Database::getInstance();
        $this->response = new Response();
    }

    /**
     * Track frontend errors
     */
    public function trackError(Request $request)
    {
        try {
            $data = $request->getJsonData();

            // Validate required fields
            $validator = new Validator($data, [
                'message' => 'required|string',
                'type' => 'required|string',
                'timestamp' => 'required|string'
            ]);

            if (!$validator->validate()) {
                return $this->response->error('Invalid error data', 400, $validator->getErrors());
            }

            // Insert error into database
            $query = "
                INSERT INTO frontend_errors (
                    error_type, message, file, line, column_number,
                    stack_trace, user_agent, url, user_id,
                    viewport_width, viewport_height, connection_type,
                    environment, created_at
                ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())
            ";

            $stmt = $this->db->prepare($query);
            $stmt->execute([
                $data['type'] ?? 'unknown',
                $data['message'] ?? '',
                $data['filename'] ?? null,
                $data['lineno'] ?? null,
                $data['colno'] ?? null,
                json_encode($data['stack'] ?? []),
                $data['userAgent'] ?? '',
                $data['url'] ?? '',
                $data['userId'] ?? null,
                $data['viewport']['width'] ?? null,
                $data['viewport']['height'] ?? null,
                json_encode($data['connection'] ?? []),
                $data['environment'] ?? 'production'
            ]);

            return $this->response->success(['message' => 'Error tracked successfully']);

        } catch (\Exception $e) {
            return $this->response->error('Failed to track error', 500);
        }
    }

    /**
     * Get error statistics
     */
    public function getErrorStats(Request $request)
    {
        try {
            $startDate = $request->getQuery('start_date', date('Y-m-d', strtotime('-30 days')));
            $endDate = $request->getQuery('end_date', date('Y-m-d'));

            // Get error counts by type
            $query = "
                SELECT
                    error_type,
                    COUNT(*) as count,
                    DATE(created_at) as date
                FROM frontend_errors
                WHERE DATE(created_at) BETWEEN ? AND ?
                GROUP BY error_type, DATE(created_at)
                ORDER BY date DESC, count DESC
            ";

            $stmt = $this->db->prepare($query);
            $stmt->execute([$startDate, $endDate]);
            $errors = $stmt->fetchAll(\PDO::FETCH_ASSOC);

            // Get top error messages
            $topErrorsQuery = "
                SELECT
                    message,
                    COUNT(*) as count,
                    error_type
                FROM frontend_errors
                WHERE DATE(created_at) BETWEEN ? AND ?
                GROUP BY message, error_type
                ORDER BY count DESC
                LIMIT 10
            ";

            $stmt = $this->db->prepare($topErrorsQuery);
            $stmt->execute([$startDate, $endDate]);
            $topErrors = $stmt->fetchAll(\PDO::FETCH_ASSOC);

            return $this->response->success([
                'error_counts' => $errors,
                'top_errors' => $topErrors,
                'period' => [
                    'start_date' => $startDate,
                    'end_date' => $endDate
                ]
            ]);

        } catch (\Exception $e) {
            return $this->response->error('Failed to get error statistics', 500);
        }
    }

    /**
     * Get error details
     */
    public function getErrorDetails(Request $request, $errorId)
    {
        try {
            $query = "
                SELECT * FROM frontend_errors
                WHERE id = ?
            ";

            $stmt = $this->db->prepare($query);
            $stmt->execute([$errorId]);
            $error = $stmt->fetch(\PDO::FETCH_ASSOC);

            if (!$error) {
                return $this->response->error('Error not found', 404);
            }

            // Decode JSON fields
            $error['stack_trace'] = json_decode($error['stack_trace'], true);
            $error['connection'] = json_decode($error['connection'], true);

            return $this->response->success($error);

        } catch (\Exception
