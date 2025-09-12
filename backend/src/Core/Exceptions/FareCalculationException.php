<?php
namespace TPT\Core\Exceptions;

/**
 * Fare Calculation Exception
 *
 * Thrown when fare calculation fails due to invalid data,
 * missing rules, or calculation errors.
 *
 * @package TPT\Core\Exceptions
 */
class FareCalculationException extends BaseException
{
    /**
     * Get default error code
     *
     * @return string
     */
    protected function getDefaultErrorCode(): string
    {
        return 'FARE_CALCULATION_ERROR';
    }

    /**
     * Get HTTP status code
     *
     * @return int
     */
    public function getHttpStatusCode(): int
    {
        return 400; // Bad Request
    }
}
