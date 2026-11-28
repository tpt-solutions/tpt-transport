<?php
namespace TPT\Api\Controllers;

use TPT\Core\Request;
use TPT\Core\Response;

/**
 * Liveness/readiness probe. Public (no token). Used by CI and Docker HEALTHCHECK.
 *
 * GET /api/health            -> 200 when the app boots and the database answers
 *                               503 when the database check fails
 */
class HealthController
{
    public function index(Request $request, $params = [])
    {
        $dbOk = $this->checkDatabase();

        if (!$dbOk) {
            return Response::error('Service unavailable', 503, ['database' => 'down']);
        }

        return Response::success([
            'status' => 'ok',
            'database' => 'up',
            'version' => defined('API_VERSION') ? API_VERSION : null,
        ], 'Healthy');
    }

    /**
     * Run a trivial query against the database. Any failure means "not ready".
     */
    private function checkDatabase()
    {
        try {
            $db = \TPT\Core\Database::getInstance();
            $db->fetchOne('SELECT 1 AS ok', []);
            return true;
        } catch (\Throwable $e) {
            error_log('[TPT] Health check database failure: ' . $e->getMessage());
            return false;
        }
    }
}
