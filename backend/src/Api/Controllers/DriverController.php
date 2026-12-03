<?php

namespace TPT\Api\Controllers;

use TPT\Core\Request;
use TPT\Core\Response;
use TPT\Core\Database;
use TPT\Core\DriverManager;

/**
 * Driver applications from passengers. Admins decide them under /admin/drivers.
 *
 *   POST /api/driver/apply   signed-in user: apply to drive (one application per user)
 */
class DriverController
{
    private $db;
    private $auth;

    public function __construct($db, $auth)
    {
        $this->db = $db;
        $this->auth = $auth;
    }

    public function apply(Request $request)
    {
        if (!isset($request->user)) {
            return Response::unauthorized('Authentication required');
        }
        $validation = $request->validate([
            'vehicle_make' => 'max:64',
            'vehicle_model' => 'max:64',
        ]);
        if (!$validation) {
            return Response::validationError($request->errors());
        }

        try {
            $driver = DriverManager::apply(
                Database::getInstance(),
                $request->user['id'],
                $request->input('vehicle_make'),
                $request->input('vehicle_model')
            );
            return Response::success($driver, 'Application received', 201);
        } catch (\DomainException $e) {
            return Response::error($e->getMessage(), 409);
        }
    }
}
