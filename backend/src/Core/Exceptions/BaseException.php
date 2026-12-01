<?php
namespace TPT\Core\Exceptions;

use Exception;

/**
 * Base Exception Class
 *
 * Provides common functionality for all application exceptions including
 * error codes, context data, and logging capabilities.
 *
 * @package TPT\Core\Exceptions
 */
abstract class BaseException extends Exception
{
    /** @var string Error code for categorization */
    protected $errorCode;

    /** @var array Additional context data */
    protected $context = [];

    /** @var bool Whether to log this exception */
    protected $shouldLog = true;

    /** @var string Log level */
    protected $logLevel = 'error';

    /**
     * Constructor
     *
     * @param string $message Error message
     * @param array $context Additional context data
     * @param int $code HTTP status code
     * @param \Throwable|null $previous Previous exception
     */
    public function __construct(
        string $message,
        array $context = [],
        int $code = 0,
        ?\Throwable $previous = null
    ) {
        $this->context = $context;
        $this->errorCode = $this->getDefaultErrorCode();

        parent::__construct($message, $code, $previous);
    }

    /**
     * Get the error code
     *
     * @return string
     */
    public function getErrorCode(): string
    {
        return $this->errorCode;
    }

    /**
     * Get context data
     *
     * @return array
     */
    public function getContext(): array
    {
        return $this->context;
    }

    /**
     * Add context data
     *
     * @param string $key Context key
     * @param mixed $value Context value
     * @return self
     */
    public function addContext(string $key, $value): self
    {
        $this->context[$key] = $value;
        return $this;
    }

    /**
     * Check if exception should be logged
     *
     * @return bool
     */
    public function shouldLog(): bool
    {
        return $this->shouldLog;
    }

    /**
     * Get log level
     *
     * @return string
     */
    public function getLogLevel(): string
    {
        return $this->logLevel;
    }

    /**
     * Get default error code for this exception type
     *
     * @return string
     */
    abstract protected function getDefaultErrorCode(): string;

    /**
     * Convert to array for API responses
     *
     * @return array
     */
    public function toArray(): array
    {
        return [
            'error' => [
                'code' => $this->errorCode,
                'message' => $this->message,
                'type' => static::class,
                'context' => $this->shouldIncludeContextInResponse() ? $this->context : []
            ]
        ];
    }

    /**
     * Whether to include context in API responses
     *
     * @return bool
     */
    protected function shouldIncludeContextInResponse(): bool
    {
        // Only include context in development/debug mode
        return defined('APP_ENV') && APP_ENV === 'development';
    }

    /**
     * Get HTTP status code for this exception
     *
     * @return int
     */
    public function getHttpStatusCode(): int
    {
        return 500; // Default to internal server error
    }
}
