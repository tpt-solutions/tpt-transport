<?php
namespace TPT\Core;

/**
 * Logger Class
 * Handles application logging
 */
class Logger
{
    private $logFile;
    private $logLevel;

    const LEVELS = [
        'DEBUG' => 0,
        'INFO' => 1,
        'WARNING' => 2,
        'ERROR' => 3,
        'CRITICAL' => 4
    ];

    public function __construct($logFile = null, $logLevel = null)
    {
        $this->logFile = $logFile ?: LOG_FILE;
        $this->logLevel = $logLevel ?: LOG_LEVEL;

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
    }

    /**
     * Log critical message
     */
    public function critical($message, $context = [])
    {
        $this->log('CRITICAL', $message, $context);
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

        $timestamp = date('Y-m-d H:i:s');
        $contextStr = empty($context) ? '' : ' ' . json_encode($context);
        $logEntry = sprintf("[%s] %s: %s%s\n", $timestamp, $level, $message, $contextStr);

        // Write to file
        file_put_contents($this->logFile, $logEntry, FILE_APPEND | LOCK_EX);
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
        $handle = fopen($this->logFile, 'r');

        if ($handle) {
            $lineCount = 0;
            $fileSize = filesize($this->logFile);
            $pos = $fileSize - 1;

            // Read from end of file
            while ($pos > 0 && $lineCount < $lines) {
                fseek($handle, $pos);
                $char = fgetc($handle);

                if ($char === "\n") {
                    $lineCount++;
                }

                $pos--;
            }

            // Read the last $lines lines
            while (!feof($handle) && count($logs) < $lines) {
                $line = fgets($handle);
                if (trim($line)) {
                    $logs[] = trim($line);
                }
            }

            fclose($handle);
        }

        return array_reverse($logs);
    }

    /**
     * Clear log file
     */
    public function clearLogs()
    {
        if (file_exists($this->logFile)) {
            file_put_contents($this->logFile, '');
        }
    }

    /**
     * Log API request
     */
    public function logRequest($method, $uri, $userId = null, $ip = null)
    {
        $context = [
            'method' => $method,
            'uri' => $uri,
            'user_id' => $userId,
            'ip' => $ip ?: $_SERVER['REMOTE_ADDR'] ?? 'unknown'
        ];

        $this->info('API Request', $context);
    }

    /**
     * Log API response
     */
    public function logResponse($status, $responseTime = null)
    {
        $context = [
            'status' => $status,
            'response_time' => $responseTime
        ];

        $this->info('API Response', $context);
    }

    /**
     * Log authentication event
     */
    public function logAuth($event, $userId = null, $ip = null)
    {
        $context = [
            'event' => $event,
            'user_id' => $userId,
            'ip' => $ip ?: $_SERVER['REMOTE_ADDR'] ?? 'unknown'
        ];

        $this->info('Authentication', $context);
    }

    /**
     * Log database query (for debugging)
     */
    public function logQuery($query, $params = [], $executionTime = null)
    {
        if (APP_ENV === 'development') {
            $context = [
                'query' => $query,
                'params' => $params,
                'execution_time' => $executionTime
            ];

            $this->debug('Database Query', $context);
        }
    }

    /**
     * Log error with stack trace
     */
    public function logException(\Exception $e)
    {
        $context = [
            'message' => $e->getMessage(),
            'file' => $e->getFile(),
            'line' => $e->getLine(),
            'trace' => $e->getTraceAsString()
        ];

        $this->error('Exception', $context);
    }
}
?>
