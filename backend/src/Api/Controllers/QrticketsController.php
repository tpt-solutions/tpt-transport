<?php

namespace TPT\Api\Controllers;

use TPT\Core\Request;
use TPT\Core\Response;
use TPT\Core\Database;
use TPT\Core\QrTicket;
use TPT\Core\RBAC;

/**
 * Signed QR fare tickets (see TPT\Core\QrTicket).
 *
 *   POST /api/qrtickets/issue          signed-in passenger: buy a ticket, get its token
 *   GET  /api/qrtickets/publicKey      public: the key validators use to check tokens offline
 *   POST /api/qrtickets/redeem         tickets.redeem permission: use a ticket, once
 */
class QrticketsController
{
    private $db;
    private $auth;

    public function __construct($db, $auth)
    {
        $this->db = $db;
        $this->auth = $auth;
    }

    public function issue(Request $request)
    {
        if (!isset($request->user)) {
            return Response::unauthorized('Authentication required');
        }
        $validation = $request->validate(['product' => 'required|in:' . implode(',', array_keys(QrTicket::PRODUCTS))]);
        if (!$validation) {
            return Response::validationError($request->errors());
        }

        try {
            $ticket = QrTicket::issue(Database::getInstance(), $request->user['id'], $request->input('product'));
            return Response::success($ticket, 'Ticket issued');
        } catch (\RuntimeException $e) {
            error_log('[TPT] Ticket issue failed: ' . $e->getMessage());
            return Response::error('Tickets are not available right now', 503);
        }
    }

    public function publicKey(Request $request)
    {
        $key = QrTicket::publicKey();
        if ($key === null) {
            return Response::error('Tickets are not available right now', 503);
        }
        return Response::success(['public_key' => $key, 'algorithm' => 'Ed25519', 'token_prefix' => 'TPT1.']);
    }

    public function redeem(Request $request)
    {
        if (!isset($request->user)) {
            return Response::unauthorized('Authentication required');
        }
        $redeemerId = $request->user['id'];
        if (!(new RBAC($this->db))->hasPermission($redeemerId, 'tickets.redeem')) {
            return Response::forbidden('Insufficient permissions');
        }
        $validation = $request->validate(['token' => 'required|string|max:2000']);
        if (!$validation) {
            return Response::validationError($request->errors());
        }

        try {
            $outcome = QrTicket::redeem(Database::getInstance(), $request->input('token'), $redeemerId);
        } catch (\RuntimeException $e) {
            error_log('[TPT] Ticket redeem failed: ' . $e->getMessage());
            return Response::error('Tickets are not available right now', 503);
        }

        if ($outcome['result'] !== 'redeemed') {
            return Response::error('Ticket not accepted: ' . $outcome['result'], 409);
        }
        return Response::success($outcome, 'Ticket redeemed');
    }
}
