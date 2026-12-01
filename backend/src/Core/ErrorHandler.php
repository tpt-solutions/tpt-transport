<?php
namespace TPT\Core;

use TPT\Core\Exceptions\BaseException;
use TPT\Core\Logger;

/**
 * Global Error Handler
 *
 * Provides comprehensive error handling, logging, and graceful error recovery
 * throughout the application.
 *
 * @package TPT\Core
 */
class ErrorHandler
{
    /** @var Logger */
    private $logger;

    /** @var bool Whether to display errors in development */
    private $displayErrors;

    /**
     * Constructor
     *
     * @param Logger|null $logger Logger instance
     * @param bool $displayErrors Whether to display errors (development mode)
     */
    public function __construct(?Logger $logger = null, bool $displayErrors = false)
    {
        $this->logger = $logger ?? new Logger();
        $this->displayErrors = $displayErrors;
    }

    /**
     * Register error handlers
     */
    public function register(): void
    {
        // Set error reporting level
        error_reporting(E_ALL);

        // Register handlers
        set_error_handler([$this, 'handleError']);
        set_exception_handler([$this, 'handleException']);
        register_shutdown_function([$this, 'handleShutdown']);
    }

    /**
     * Handle PHP errors
     *
     * @param int $errno Error number
     * @param string $errstr Error message
     * @param string $errfile File where error occurred
     * @param int $errline Line where error occurred
     * @return bool
     */
    public function handleError(int $errno, string $errstr, string $errfile, int $errline): bool
    {
        // Convert error to exception
        $exception = new \ErrorException($errstr, 0, $errno, $errfile, $errline);
        $this->handleException($exception);

        // Don't execute PHP's internal error handler
        return true;
    }

    /**
     * Handle exceptions
     *
     * @param \Throwable $exception The exception to handle
     */
    public function handleException(\Throwable $exception): void
    {
        // Log the exception
        $this->logException($exception);

        // Handle based on exception type
        if ($exception instanceof BaseException) {
            $this->handleApplicationException($exception);
        } else {
            $this->handleSystemException($exception);
        }
    }

    /**
     * Handle shutdown errors
     */
    public function handleShutdown(): void
    {
        $error = error_get_last();

        if ($error && in_array($error['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR])) {
            $exception = new \ErrorException(
                $error['message'],
                0,
                $error['type'],
                $error['file'],
                $error['line']
            );

            $this->handleException($exception);
        }
    }

    /**
     * Handle application-specific exceptions
     *
     * @param BaseException $exception The application exception
     */
    private function handleApplicationException(BaseException $exception): void
    {
        $httpStatusCode = $exception->getHttpStatusCode();
        $response = $exception->toArray();

        $this->sendJsonResponse($httpStatusCode, $response);
    }

    /**
     * Handle system exceptions
     *
     * @param \Throwable $exception The system exception
     */
    private function handleSystemException(\Throwable $exception): void
    {
        $httpStatusCode = 500;
        $response = [
            'error' => [
                'code' => 'INTERNAL_SERVER_ERROR',
                'message' => $this->displayErrors ?
                    $exception->getMessage() :
                    'An internal server error occurred'
            ]
        ];

        // Include stack trace in development
        if ($this->displayErrors) {
            $response['error']['trace'] = $exception->getTraceAsString();
            $response['error']['file'] = $exception->getFile();
            $response['error']['line'] = $exception->getLine();
        }

        $this->sendJsonResponse($httpStatusCode, $response);
    }

    /**
     * Send JSON response
     *
     * @param int $statusCode HTTP status code
     * @param array $data Response data
     */
    private function sendJsonResponse(int $statusCode, array $data): void
    {
        // Clear any output buffers
        while (ob_get_level()) {
            ob_end_clean();
        }

        // Set headers
        http_response_code($statusCode);
        header('Content-Type: application/json');
        header('X-Content-Type-Options: nosniff');

        // Send response
        echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        // Exit to prevent further execution
        exit;
    }

    /**
     * Log exception
     *
     * @param \Throwable $exception The exception to log
     */
    private function logException(\Throwable $exception): void
    {
        if (!$this->logger) {
            return;
        }

        $logData = [
            'message' => $exception->getMessage(),
            'file' => $exception->getFile(),
            'line' => $exception->getLine(),
            'trace' => $exception->getTraceAsString(),
            'type' => get_class($exception)
        ];

        // Add context for application exceptions
        if ($exception instanceof BaseException) {
            $logData['error_code'] = $exception->getErrorCode();
            $logData['context'] = $exception->getContext();
        }

        // Determine log level
        $logLevel = 'error';
        if ($exception instanceof BaseException) {
            $logLevel = $exception->getLogLevel();
        }

        // Log based on level
        switch ($logLevel) {
            case 'emergency':
                $this->logger->emergency('Exception occurred', $logData);
                break;
            case 'alert':
                $this->logger->alert('Exception occurred', $logData);
                break;
            case 'critical':
                $this->logger->critical('Exception occurred', $logData);
                break;
            case 'warning':
                $this->logger->warning('Exception occurred', $logData);
                break;
            case 'info':
                $this->logger->info('Exception occurred', $logData);
                break;
            case 'debug':
                $this->logger->debug('Exception occurred', $logData);
                break;
            default:
                $this->logger->error('Exception occurred', $logData);
        }
    }

    /**
     * Create graceful error recovery
     *
     * @param callable $operation The operation to execute
     * @param mixed $fallbackValue Fallback value to return on error
     * @return mixed Result of operation or fallback value
     */
    public function withGracefulFallback(callable $operation, $fallbackValue = null)
    {
        try {
            return $operation();
        } catch (\Throwable $e) {
            $this->logException($e);
            return $fallbackValue;
        }
    }

    /**
     * Execute operation with retry logic
     *
     * @param callable $operation The operation to execute
     * @param int $maxRetries Maximum number of retries
     * @param int $delayMs Delay between retries in milliseconds
     * @return mixed Result of operation
     * @throws \Throwable Last exception if all retries fail
     */
    public function withRetry(callable $operation, int $maxRetries = 3, int $delayMs = 100)
    {
        $lastException = null;

        for ($attempt = 1; $attempt <= $maxRetries; $attempt++) {
            try {
                return $operation();
            } catch (\Throwable $e) {
                $lastException = $e;

                if ($attempt < $maxRetries) {
                    usleep($delayMs * 1000); // Convert to microseconds
                }
            }
        }

        throw $lastException;
    }

    /**
     * Execute operation with circuit breaker pattern
     *
     * @param string $operationKey Unique key for the operation
     * @param callable $operation The operation to execute
     * @param mixed $fallbackValue Fallback value when circuit is open
     * @return mixed Result of operation or fallback value
     */
    public function withCircuitBreaker(string $operationKey, callable $operation, $fallbackValue = null)
    {
        static $circuitStates = [];
        static $failureCounts = [];
        static $lastFailureTimes = [];

        $maxFailures = 5;
        $timeoutSeconds = 60;

        // Check circuit state
        if (isset($circuitStates[$operationKey]) && $circuitStates[$operationKey] === 'open') {
            // Check if timeout has passed
            if (isset($lastFailureTimes[$operationKey]) &&
                (time() - $lastFailureTimes[$operationKey]) > $timeoutSeconds) {
                // Half-open: allow one request through
                $circuitStates[$operationKey] = 'half-open';
            } else {
                return $fallbackValue;
            }
        }

        try {
            $result = $operation();

            // Success: reset failure count and close circuit
            $failureCounts[$operationKey] = 0;
            $circuitStates[$operationKey] = 'closed';

            return $result;

        } catch (\Throwable $e) {
            // Failure: increment failure count
            $failureCounts[$operationKey] = ($failureCounts[$operationKey] ?? 0) + 1;
            $lastFailureTimes[$operationKey] = time();

            // Open circuit if too many failures
            if (($failureCounts[$operationKey] ?? 0) >= $maxFailures) {
                $circuitStates[$operationKey] = 'open';
            }

            throw $e;
        }
    }

    /**
     * Get error statistics
     *
     * @return array Error statistics
     */
    public function getErrorStats(): array
    {
        // This would track error statistics over time
        // For now, return placeholder
        return [
            'total_errors_today' => 0,
            'errors_by_type' => [],
            'errors_by_hour' => [],
            'most_common_errors' => []
        ];
    }
}
