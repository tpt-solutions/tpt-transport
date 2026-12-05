<?php
namespace TPT\Api\Controllers;

use TPT\Core\Request;
use TPT\Core\Response;
use TPT\Core\Database;
use TPT\Core\SecureQRCode;

/**
 * QR Code Controller
 * Handles QR code generation, validation, and processing
 */
class QRController
{
    private $db;
    private $qrCode;

    public function __construct($db, $auth)
    {
        $this->db = $db;
        $this->qrCode = new SecureQRCode($this->db);
    }

    /**
     * Generate QR code for trip check-in/check-out
     */
    public function generateTripQR(Request $request)
    {
        if (!isset($request->user)) {
            return Response::unauthorized('Authentication required');
        }

        $userId = $request->user['id'];

        // Validate input
        $validation = $request->validate([
            'trip_id' => 'required|numeric',
            'action' => 'required|in:checkin,checkout'
        ]);

        if (!$validation) {
            return Response::validationError($request->errors());
        }

        $tripId = $request->input('trip_id');
        $action = $request->input('action');
        $expiryMinutes = (int) $request->input('expiry_minutes', 15);

        // Verify trip ownership
        $trip = $this->db->fetchOne("
            SELECT id, user_id, status FROM trips
            WHERE id = ? AND user_id = ?
        ", [$tripId, $userId]);

        if (!$trip) {
            return Response::notFound('Trip not found or access denied');
        }

        // Validate action based on trip status
        if ($action === 'checkin' && $trip['status'] !== 'pending') {
            return Response::error('Trip is not in pending status for check-in', 400);
        }

        if ($action === 'checkout' && $trip['status'] !== 'active') {
            return Response::error('Trip is not active for check-out', 400);
        }

        try {
            $qrData = $this->qrCode->generateTripQR($tripId, $userId, $action, ['expiry_minutes' => $expiryMinutes]);

            return Response::success([
                'qr_code' => $qrData['qr_data'],
                'token' => $qrData['token'],
                'expires_at' => $qrData['expires_at'],
                'trip_id' => $tripId,
                'action' => $action
            ], 'QR code generated successfully');

        } catch (\Exception $e) {
            return Response::error('Failed to generate QR code: ' . $e->getMessage(), 500);
        }
    }

    /**
     * Generate QR code for payment
     */
    public function generatePaymentQR(Request $request)
    {
        if (!isset($request->user)) {
            return Response::unauthorized('Authentication required');
        }

        $userId = $request->user['id'];

        // Validate input
        $validation = $request->validate([
            'amount' => 'required|numeric|min:0.01|max:20',
            'description' => 'max:255'
        ]);

        if (!$validation) {
            return Response::validationError($request->errors());
        }

        $amount = (float) $request->input('amount');
        $description = $request->input('description', 'Payment');
        $expiryMinutes = (int) $request->input('expiry_minutes', 10);

        // Check user's balance for sufficient funds
        $balance = $this->db->fetchValue("
            SELECT available_amount FROM balances
            WHERE user_id = ? AND currency = 'USD'
        ", [$userId]);

        if (!$balance || $balance < $amount) {
            return Response::error('Insufficient balance', 400);
        }

        try {
            $qrData = $this->qrCode->generatePaymentQR($amount, $userId, $description, ['expiry_minutes' => $expiryMinutes]);

            return Response::success([
                'qr_code' => $qrData['qr_data'],
                'token' => $qrData['token'],
                'expires_at' => $qrData['expires_at'],
                'amount' => $amount,
                'description' => $description
            ], 'Payment QR code generated successfully');

        } catch (\Exception $e) {
            return Response::error('Failed to generate payment QR code: ' . $e->getMessage(), 500);
        }
    }

    /**
     * Validate and process QR code
     */
    public function processQR(Request $request)
    {
        // Validate input
        $validation = $request->validate([
            'token' => 'required'
        ]);

        if (!$validation) {
            return Response::validationError($request->errors());
        }

        $token = $request->input('token');
        $currentUserId = $request->user['id'] ?? null;

        try {
            // Read the type first. allow_replay keeps this check from consuming the code: validateQRCode marks
            // a code used, and processTripQR / processPaymentQR validate (and consume) it again.
            $validation = $this->qrCode->validateQRCode($token, ['allow_replay' => true]);

            if (!$validation['valid']) {
                return Response::error($validation['error'], 400);
            }

            $data = $validation['data'];

            // Process based on QR code type
            if ($data['type'] === 'trip_qr') {
                $result = $this->qrCode->processTripQR($token, $currentUserId);
            } elseif ($data['type'] === 'payment_qr') {
                $paymentMethod = $request->input('payment_method', 'wallet');
                $result = $this->qrCode->processPaymentQR($token, $paymentMethod);
            } else {
                return Response::error('Unknown QR code type', 400);
            }

            if (!$result['valid']) {
                return Response::error($result['error'], 400);
            }

            return Response::success($result, 'QR code processed successfully');

        } catch (\Exception $e) {
            return Response::error('Failed to process QR code: ' . $e->getMessage(), 500);
        }
    }

    /**
     * Get QR code statistics
     */
    public function getStats(Request $request)
    {
        if (!isset($request->user)) {
            return Response::unauthorized('Authentication required');
        }

        $userId = $request->user['id'];

        // Check if user has permission to view stats
        $userModel = new \TPT\Models\User();
        if (!$userModel->hasPermission($userId, 'analytics.view')) {
            return Response::forbidden('Insufficient permissions');
        }

        $dateFrom = $request->getQueryParam('from');
        $dateTo = $request->getQueryParam('to');

        try {
            $stats = $this->qrCode->getQRCodeStats($userId, $dateFrom, $dateTo);

            return Response::success([
                'stats' => $stats
            ], 'QR code statistics retrieved successfully');

        } catch (\Exception $e) {
            return Response::error('Failed to get QR code statistics: ' . $e->getMessage(), 500);
        }
    }

    /**
     * Clean up expired QR codes (admin only)
     */
    public function cleanup(Request $request)
    {
        if (!isset($request->user)) {
            return Response::unauthorized('Authentication required');
        }

        $userId = $request->user['id'];

        // Check if user has admin permissions
        $userModel = new \TPT\Models\User();
        if (!$userModel->hasPermission($userId, 'admin.qr_codes')) {
            return Response::forbidden('Insufficient permissions');
        }

        try {
            $this->qrCode->cleanupExpiredQRCodes();

            return Response::success([], 'Expired QR codes cleaned up successfully');

        } catch (\Exception $e) {
            return Response::error('Failed to cleanup QR codes: ' . $e->getMessage(), 500);
        }
    }
}
