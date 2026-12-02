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
            $data = $request->getBody() ?? []; // parsed JSON body (Request::getJsonData never existed)

            // Validate required fields
            $validator = new Validator();
            $valid = $validator->validate($data, [
                'message' => 'required|string',
                'type' => 'required|string',
                'timestamp' => 'required|string'
            ]);

            if (!$valid) {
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

        } catch (\Exception $e) {
            return $this->response->error('Failed to get error details', 500);
        }
    }

    /**
     * Get error trends
     */
    public function getErrorTrends(Request $request)
    {
        try {
            $days = $request->getQuery('days', 30);

            $query = "
                SELECT
                    DATE(created_at) as date,
                    error_type,
                    COUNT(*) as count
                FROM frontend_errors
                WHERE created_at >= (NOW() - (? * INTERVAL '1 day'))
                GROUP BY DATE(created_at), error_type
                ORDER BY date DESC
            ";

            $stmt = $this->db->prepare($query);
            $stmt->execute([$days]);
            $trends = $stmt->fetchAll(\PDO::FETCH_ASSOC);

            return $this->response->success([
                'trends' => $trends,
                'period_days' => $days
            ]);

        } catch (\Exception $e) {
            return $this->response->error('Failed to get error trends', 500);
        }
    }
}
