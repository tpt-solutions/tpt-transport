<?php

namespace TPT\Api\Controllers;

use TPT\Core\Request;
use TPT\Core\Response;
use TPT\Core\RBAC;
use TPT\Core\ServiceSimulator;

/**
 * Operator scenario simulator (ServiceSimulator). Needs the routes.simulate permission.
 *
 *   POST /api/simulator/run   {headway_minutes, capacity, demand: [24 hourly values]}
 */
class SimulatorController
{
    private $db;
    private $auth;

    public function __construct($db, $auth)
    {
        $this->db = $db;
        $this->auth = $auth;
    }

    public function run(Request $request)
    {
        if (!isset($request->user)) {
            return Response::unauthorized('Authentication required');
        }
        if (!(new RBAC($this->db))->hasPermission($request->user['id'], 'routes.simulate')) {
            return Response::forbidden('Insufficient permissions');
        }
        $validation = $request->validate([
            'headway_minutes' => 'required|numeric',
            'capacity' => 'required|integer',
            'demand' => 'required',
        ]);
        if (!$validation) {
            return Response::validationError($request->errors());
        }

        try {
            $result = ServiceSimulator::run(
                (float) $request->input('headway_minutes'),
                (int) $request->input('capacity'),
                (array) $request->input('demand')
            );
            return Response::success($result, 'Scenario simulated');
        } catch (\InvalidArgumentException $e) {
            return Response::error($e->getMessage(), 422);
        }
    }
}
