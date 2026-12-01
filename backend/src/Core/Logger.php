<?php
namespace TPT\Core;

/**
 * Enhanced Logger Class
 * Handles application logging with structured logging and monitoring
 */
class Logger
{
    private $logFile;
    private $logLevel;
    private $appName;
    private $environment;
    private $enableMonitoring;

    const LEVELS = [
        'DEBUG' => 0,
        'INFO' => 1,
        'WARNING' => 2,
        'ERROR' => 3,
        'CRITICAL' => 4
    ];

    public function __construct($logFile = null, $logLevel = null)
    {
        $this->logFile = $logFile ?: (defined('LOG_FILE') ? LOG_FILE : '/var/log/tpt/app.log');
        $this->logLevel = $logLevel ?: (defined('LOG_LEVEL') ? LOG_LEVEL : 'INFO');
        $this->appName = 'TPT-Transport';
        $this->environment = defined('APP_ENV') ? APP_ENV : 'development';
        $this->enableMonitoring = defined('ENABLE_LOG_MONITORING') ? ENABLE_LOG_MONITORING : true;

        // Ensure log directory exists
        $logDir = dirname($this->logFile);
        if (!is_dir($logDir)) {
            mkdir($logDir, 0755, true);
        }
    }

    /**
     * Log debug message
     */
    public function debug($message, $context = [])
    {
        $this->log('DEBUG', $message, $context);
    }

    /**
     * Log info message
     */
    public function info($message, $context = [])
    {
        $this->log('INFO', $message, $context);
    }

    /**
     * Log warning message
     */
    public function warning($message, $context = [])
    {
        $this->log('WARNING', $message, $context);
    }

    /**
     * Log error message
     */
    public function error($message, $context = [])
    {
        $this->log('ERROR', $message, $context);
        $this->notifyMonitoring('ERROR', $message, $context);
    }

    /**
     * Log critical message
     */
    public function critical($message, $context = [])
    {
        $this->log('CRITICAL', $message, $context);
        $this->notifyMonitoring('CRITICAL', $message, $context);
        $this->sendAlert('CRITICAL', $message, $context);
    }

    /**
     * Log message with level
     */
    private function log($level, $message, $context = [])
    {
        // Check if we should log this level
        if (self::LEVELS[$level] < self::LEVELS[$this->logLevel]) {
            return;
        }

        // Add structured logging context
        $structuredContext = $this->getStructuredContext($context);
        // The message argument is the entry's message. It was dropped whenever $context was an array.
        $structuredContext['message'] = is_string($message) ? $message : (string) json_encode($message);
        $structuredContext['level'] = $level;
        $structuredContext['timestamp'] = date('c');
        $structuredContext['app'] = $this->appName;
        $structuredContext['environment'] = $this->environment;

        // Format log entry as JSON for structured logging
        $logEntry = json_encode($structuredContext) . "\n";

        // Write to file
        file_put_contents($this->logFile, $logEntry, FILE_APPEND | LOCK_EX);
    }

    /**
     * Get structured context for logging
     */
    private function getStructuredContext($context = [])
    {
        $structuredContext = [
            'message' => '',
            'context' => new \stdClass(),
            'request' => new \stdClass(),
            'user' => new \stdClass(),
            'system' => new \stdClass()
        ];

        if (is_string($context)) {
            $structuredContext['message'] = $context;
        } elseif (is_array($context)) {
            if (isset($context['message'])) {
                $structuredContext['message'] = $context['message'];
                unset($context['message']);
            }
            
            if (!empty($context)) {
                $structuredContext['context'] = $context;
            }
        } else {
            $structuredContext['message'] = (string)$context;
        }

        // Add request context if available
        if (isset($_SERVER)) {
            $structuredContext['request'] = [
                'method' => $_SERVER['REQUEST_METHOD'] ?? 'CLI',
                'uri' => $_SERVER['REQUEST_URI'] ?? 'CLI',
                'ip' => $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1',
                'user_agent' => $_SERVER['HTTP_USER_AGENT'] ?? 'CLI',
                'referer' => $_SERVER['HTTP_REFERER'] ?? null
            ];
        }

        // Add system context
        $structuredContext['system'] = [
            'memory_usage' => memory_get_usage(true),
            'memory_peak' => memory_get_peak_usage(true),
            'execution_time' => defined('TPT_START_TIME') ? (microtime(true) - TPT_START_TIME) : null
        ];

        return $structuredContext;
    }

    /**
     * Notify monitoring system
     */
    private function notifyMonitoring($level, $message, $context = [])
    {
        if (!$this->enableMonitoring) {
            return;
        }

        // This would integrate with monitoring systems like:
        // - ELK Stack (Elasticsearch, Logstash, Kibana)
        // - Prometheus + Grafana
        // - Datadog
        // - New Relic
        // - Sentry

        try {
            // Example integration with error tracking services
            if (defined('SENTRY_DSN') && !empty(SENTRY_DSN) && in_array($level, ['ERROR', 'CRITICAL'])) {
                // This would require the Sentry SDK
                // \Sentry\captureMessage($message, \Sentry\Severity::fromError($level), $context);
            }

            // Example integration with Prometheus metrics
            if (defined('PROMETHEUS_ENABLED') && PROMETHEUS_ENABLED) {
                // This would increment counters for different error types
                // $this->incrementPrometheusCounter('errors_total', ['level' => $level]);
            }

        } catch (\Exception $e) {
            // Don't let monitoring failures break the application
            error_log('Monitoring notification failed: ' . $e->getMessage());
        }
    }

    /**
     * Send alert for critical issues
     */
    private function sendAlert($level, $message, $context = [])
    {
        if ($level !== 'CRITICAL') {
            return;
        }

        // This would integrate with alerting systems like:
        // - Slack
        // - Email
        // - SMS
        // - PagerDuty

        try {
            $alertMessage = sprintf(
                "[%s] %s: %s\nContext: %s",
                $this->appName,
                $level,
                $message,
                json_encode($context, JSON_PRETTY_PRINT)
            );

            // Example email alert
            if (defined('ALERT_EMAIL') && !empty(ALERT_EMAIL)) {
                $subject = sprintf('[%s] Critical Error Alert', $this->appName);
                mail(ALERT_EMAIL, $subject, $alertMessage);
            }

            // Example Slack alert
            if (defined('SLACK_WEBHOOK_URL') && !empty(SLACK_WEBHOOK_URL)) {
                $this->sendSlackAlert($alertMessage);
            }

        } catch (\Exception $e) {
            // Don't let alerting failures break the application
            error_log('Alert sending failed: ' . $e->getMessage());
        }
    }

    /**
     * Send Slack alert
     */
    private function sendSlackAlert($message)
    {
        $payload = json_encode([
            'text' => $message,
            'username' => $this->appName . ' Alert Bot',
            'icon_emoji' => ':rotating_light:'
        ]);

        $context = stream_context_create([
            'http' => [
                'method' => 'POST',
                'header' => 'Content-Type: application/json',
                'content' => $payload
            ]
        ]);

        file_get_contents(defined('SLACK_WEBHOOK_URL') ? SLACK_WEBHOOK_URL : '', false, $context);
    }

    /**
     * Get recent log entries
     */
    public function getRecentLogs($lines = 100)
    {
        if (!file_exists($this->logFile)) {
            return [];
        }

        $logs = [];
        $file = new \SplFileObject($this->logFile, 'r');
        $file->seek(PHP_INT_MAX);
        $lastLine = $file->key();
        $startLine = max(0, $lastLine - $lines);

        $file->seek($startLine);
        while (!$file->eof()) {
            $line = $file->fgets();
            if (!empty($line)) {
                $logs[] = json_decode($line, true) ?: ['raw' => $line];
            }
        }

        return array_slice($logs, -$lines);
    }

    /**
     * Search logs by criteria
     */
    public function searchLogs($criteria = [], $limit = 100)
    {
        if (!file_exists($this->logFile)) {
            return [];
        }

        $results = [];
        $file = new \SplFileObject($this->logFile, 'r');

        while (!$file->eof() && count($results) < $limit) {
            $line = $file->fgets();
            if (empty($line)) {
                continue;
            }

            $logEntry = json_decode($line, true);
            if (!$logEntry) {
                continue;
            }

            $match = true;
            foreach ($criteria as $key => $value) {
                if (!isset($logEntry[$key]) || $logEntry[$key] != $value) {
                    $match = false;
                    break;
                }
            }

            if ($match) {
                $results[] = $logEntry;
            }
        }

        return $results;
    }

    /**
     * Get log statistics
     */
    public function getLogStats()
    {
        if (!file_exists($this->logFile)) {
            return [];
        }

        $stats = [
            'total_entries' => 0,
            'by_level' => [],
            'by_app' => [],
            'by_environment' => []
        ];

        $file = new \SplFileObject($this->logFile, 'r');
        while (!$file->eof()) {
            $line = $file->fgets();
            if (empty($line)) {
                continue;
            }

            $logEntry = json_decode($line, true);
            if (!$logEntry) {
                continue;
            }

            $stats['total_entries']++;
            
            $level = $logEntry['level'] ?? 'UNKNOWN';
            $stats['by_level'][$level] = ($stats['by_level'][$level] ?? 0) + 1;
            
            $app = $logEntry['app'] ?? 'UNKNOWN';
            $stats['by_app'][$app] = ($stats['by_app'][$app] ?? 0) + 1;
            
            $env = $logEntry['environment'] ?? 'UNKNOWN';
            $stats['by_environment'][$env] = ($stats['by_environment'][$env] ?? 0) + 1;
        }

        return $stats;
    }
}