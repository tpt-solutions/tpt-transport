<?php
namespace TPT\Core;

/**
 * Response Helper Class
 * Handles API response formatting with caching support
 */
class Response
{
    /**
     * Success response
     */
    public static function success($data = null, $message = 'Success', $status = 200, $cacheOptions = null)
    {
        $response = [
            'status' => 'success',
            'message' => $message,
            'data' => $data,
            'timestamp' => date('c')
        ];

        // Add caching headers if specified
        if ($cacheOptions) {
            self::setCacheHeaders($response, $cacheOptions);
        }

        return $response;
    }

    /**
     * Error response
     */
    public static function error($message = 'An error occurred', $status = 400, $errors = null)
    {
        $response = [
            'status' => 'error',
            'message' => $message,
            'timestamp' => date('c')
        ];

        if ($errors) {
            $response['errors'] = $errors;
        }

        return $response;
    }

    /**
     * Validation error response
     */
    public static function validationError($errors)
    {
        return self::error('Validation failed', 422, $errors);
    }

    /**
     * Unauthorized response
     */
    public static function unauthorized($message = 'Unauthorized')
    {
        return self::error($message, 401);
    }

    /**
     * Forbidden response
     */
    public static function forbidden($message = 'Forbidden')
    {
        return self::error($message, 403);
    }

    /**
     * Not found response
     */
    public static function notFound($message = 'Resource not found')
    {
        return self::error($message, 404);
    }

    /**
     * Paginated response
     */
    public static function paginated($data, $total, $page, $perPage, $message = 'Success')
    {
        return [
            'status' => 'success',
            'message' => $message,
            'data' => $data,
            'pagination' => [
                'total' => $total,
                'page' => $page,
                'per_page' => $perPage,
                'total_pages' => ceil($total / $perPage),
                'has_next' => ($page * $perPage) < $total,
                'has_prev' => $page > 1
            ],
            'timestamp' => date('c')
        ];
    }

    /**
     * Created response
     */
    public static function created($data = null, $message = 'Resource created successfully')
    {
        return self::success($data, $message, 201);
    }

    /**
     * No content response
     */
    public static function noContent($message = 'No content')
    {
        return self::success(null, $message, 204);
    }
}
?>
