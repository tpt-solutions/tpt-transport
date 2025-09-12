<?php
namespace TPT\Core\Exceptions;

/**
 * Database Exception
 *
 * Thrown when database operations fail, including connection issues,
 * query errors, and constraint violations.
 *
 * @package TPT\Core\Exceptions
 */
class DatabaseException extends BaseException
{
    /**
     * Get default error code
     *
     * @return string
     */
    protected function getDefaultErrorCode(): string
    {
        return 'DATABASE_ERROR';
    }

    /**
     * Get HTTP status code
     *
     * @return int
     */
    public function getHttpStatusCode(): int
    {
        return 500; // Internal Server Error
    }
}
