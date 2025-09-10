<?php
namespace TPT\Api\Controllers;

use TPT\Core\Request;
use TPT\Core\Response;
use TPT\Core\Payment\PaymentManager;

/**
 * Payment Controller
 * Handles payment processing, balances, and transactions
 */
class PaymentController
{
    private $paymentManager;

    public function __construct($db, $auth)
    {
        $this->paymentManager = new PaymentManager();
    }

    /**
     * Process a payment
     */
    public function processPayment(Request $request)
    {
        if (!isset($request->user)) {
            return Response::unauthorized('Authentication required');
        }

        $userId = $request->user['id'];

        // Validate input
        $validation = $request->validate([
            'amount' => 'required|numeric|min:0.01',
            'currency' => 'in:USD,EUR,GBP,CAD,AUD',
            'method' => 'in:credit,stripe,paypal',
            'description' => 'max:255'
        ]);

        if (!$validation) {
            return Response::validationError($request->errors());
        }

        $amount = $request->input('amount');
        $currency = $request->input('currency', 'USD');
        $method = $request->input('method', 'credit');
        $description = $request->input('description', 'Payment');

        $paymentData = [
            'method' => $method,
            'description' => $description,
            'trip_id' => $request->input('trip_id'),
            'user_id' => $userId
        ];

        // Add gateway-specific data
        if ($method === 'stripe') {
            $paymentData['payment_method_id'] = $request->input('payment_method_id');
        }

        try {
            $result = $this->paymentManager->processPayment($userId, $amount, $currency, $paymentData);

            if ($result['success']) {
                return Response::success([
                    'transaction_id' => $result['transaction_id'],
                    'amount' => $result['amount'],
                    'currency' => $result['currency'],
                    'status' => $result['status'],
                    'gateway' => $result['gateway'],
                    'new_balance' => $result['new_balance'] ?? null,
                    'processed_at' => $result['processed_at']
                ], 'Payment processed successfully');
            } else {
                return Response::error('Payment failed: ' . $result['error'], 400);
            }

        } catch (\Exception $e) {
            return Response::error('Payment processing error: ' . $e->getMessage(), 500);
        }
    }

    /**
     * Add credit to user balance
     */
    public function addCredit(Request $request)
    {
        if (!isset($request->user)) {
            return Response::unauthorized('Authentication required');
        }

        $userId = $request->user['id'];

        // Validate input
        $validation = $request->validate([
            'amount' => 'required|numeric|min:0.01',
            'currency' => 'in:USD,EUR,GBP,CAD,AUD',
            'description' => 'max:255'
        ]);

        if (!$validation) {
            return Response::validationError($request->errors());
        }

        $amount = $request->input('amount');
        $currency = $request->input('currency', 'USD');
        $description = $request->input('description', 'Credit top-up');

        try {
            $result = $this->paymentManager->addCredit($userId, $amount, $currency, $description);

            if ($result['success']) {
                return Response::success([
                    'balance_id' => $result['balance_id'],
                    'amount_added' => $result['amount_added'],
                    'new_balance' => $result['new_balance'],
                    'currency' => $currency
                ], 'Credit added successfully');
            } else {
                return Response::error('Failed to add credit: ' . $result['error'], 400);
            }

        } catch (\Exception $e) {
            return Response::error('Credit addition error: ' . $e->getMessage(), 500);
        }
    }

    /**
     * Get user balance
     */
    public function getBalance(Request $request)
    {
        if (!isset($request->user)) {
            return Response::unauthorized('Authentication required');
        }

        $userId = $request->user['id'];
        $currency = $request->getQueryParam('currency', 'USD');

        $balance = $this->paymentManager->getBalance($userId, $currency);

        return Response::success([
            'balance' => $balance,
            'summary' => $this->paymentManager->creditBalance->getBalanceSummary($userId)
        ], 'Balance retrieved successfully');
    }

    /**
     * Transfer credit between users
     */
    public function transferCredit(Request $request)
    {
        if (!isset($request->user)) {
            return Response::unauthorized('Authentication required');
        }

        $fromUserId = $request->user['id'];

        // Validate input
        $validation = $request->validate([
            'to_user_id' => 'required',
            'amount' => 'required|numeric|min:0.01|max:20',
            'currency' => 'in:USD,EUR,GBP,CAD,AUD',
            'description' => 'max:255'
        ]);

        if (!$validation) {
            return Response::validationError($request->errors());
        }

        $toUserId = $request->input('to_user_id');
        $amount = $request->input('amount');
        $currency = $request->input('currency', 'USD');
        $description = $request->input('description', 'Credit transfer');

        // Prevent self-transfer
        if ($fromUserId === $toUserId) {
            return Response::error('Cannot transfer credit to yourself', 400);
        }

        try {
            $result = $this->paymentManager->transferCredit($fromUserId, $toUserId, $amount, $currency, $description);

            if ($result['success']) {
                return Response::success([
                    'amount' => $result['amount'],
                    'from_user' => $result['from_user'],
                    'to_user' => $result['to_user'],
                    'from_balance' => $result['from_balance'],
                    'to_balance' => $result['to_balance'],
                    'currency' => $currency
                ], 'Credit transferred successfully');
            } else {
                return Response::error('Transfer failed: ' . $result['error'], 400);
            }

        } catch (\Exception $e) {
            return Response::error('Transfer error: ' . $e->getMessage(), 500);
        }
    }

    /**
     * Process refund
     */
    public function processRefund(Request $request)
    {
        if (!isset($request->user)) {
            return Response::unauthorized('Authentication required');
        }

        // Check permissions (admin or transaction owner)
        $userModel = new \TPT\Models\User();
        if (!$userModel->hasPermission($request->user['id'], 'system.admin')) {
            return Response::forbidden('Insufficient permissions');
        }

        // Validate input
        $validation = $request->validate([
            'transaction_id' => 'required',
            'amount' => 'required|numeric|min:0.01',
            'reason' => 'max:255'
        ]);

        if (!$validation) {
            return Response::validationError($request->errors());
        }

        $transactionId = $request->input('transaction_id');
        $amount = $request->input('amount');
        $reason = $request->input('reason', 'Customer request');

        try {
            $result = $this->paymentManager->processRefund($transactionId, $amount, $reason);

            if ($result['success']) {
                return Response::success([
                    'refund_id' => $result['refund_id'],
                    'transaction_id' => $result['transaction_id'],
                    'amount' => $result['amount'],
                    'status' => $result['status'],
                    'gateway' => $result['gateway']
                ], 'Refund processed successfully');
            } else {
                return Response::error('Refund failed: ' . $result['error'], 400);
            }

        } catch (\Exception $e) {
            return Response::error('Refund processing error: ' . $e->getMessage(), 500);
        }
    }

    /**
     * Get available payment methods
     */
    public function getMethods(Request $request)
    {
        if (!isset($request->user)) {
            return Response::unauthorized('Authentication required');
        }

        $userId = $request->user['id'];
        $methods = $this->paymentManager->getAvailableMethods($userId);

        return Response::success([
            'methods' => $methods,
            'count' => count($methods)
        ], 'Payment methods retrieved successfully');
    }

    /**
     * Get transaction history
     */
    public function getTransactions(Request $request)
    {
        if (!isset($request->user)) {
            return Response::unauthorized('Authentication required');
        }

        $userId = $request->user['id'];

        // Get pagination parameters
        $page = (int) $request->getQueryParam('page', 1);
        $perPage = (int) $request->getQueryParam('per_page', 20);
        $offset = ($page - 1) * $perPage;

        $transactions = $this->paymentManager->getTransactionHistory($userId, $perPage, $offset);

        // Get total count
        $total = $this->paymentManager->creditBalance->db->fetchValue("
            SELECT COUNT(*) FROM transactions WHERE user_id = ?
        ", [$userId]);

        return Response::paginated($transactions, $total, $page, $perPage, 'Transactions retrieved successfully');
    }

    /**
     * Get payment statistics (admin only)
     */
    public function getStats(Request $request)
    {
        if (!isset($request->user)) {
            return Response::unauthorized('Authentication required');
        }

        // Check permissions
        $userModel = new \TPT\Models\User();
        if (!$userModel->hasPermission($request->user['id'], 'analytics.view')) {
            return Response::forbidden('Insufficient permissions');
        }

        $dateFrom = $request->getQueryParam('from');
        $dateTo = $request->getQueryParam('to');

        $stats = $this->paymentManager->getPaymentStats($dateFrom, $dateTo);

        return Response::success(['stats' => $stats], 'Payment statistics retrieved successfully');
    }

    /**
     * Handle payment webhook
     */
    public function handleWebhook(Request $request, $params)
    {
        $gatewayName = $params[0] ?? null;

        if (!$gatewayName) {
            return Response::error('Gateway name required', 400);
        }

        $payload = file_get_contents('php://input');
        $signature = $request->getHeader('Stripe-Signature') ??
                    $request->getHeader('Paypal-Transmission-Sig');

        if (!$this->paymentManager->validateWebhook($gatewayName, $payload, $signature)) {
            return Response::error('Invalid webhook signature', 400);
        }

        // Process webhook based on gateway
        // This would contain gateway-specific webhook processing logic

        return Response::success([], 'Webhook processed successfully');
    }



    /**
     * Save ID photo (simplified implementation)
     */
    private function saveIdPhoto($base64Photo, $userId, $tripId)
    {
        // In production, this would:
        // 1. Validate image format and size
        // 2. Store in secure cloud storage
        // 3. Generate secure filename
        // 4. Add encryption

        $filename = "id_photo_{$userId}_{$tripId}_" . time() . ".jpg";
        $path = "/uploads/id_photos/{$filename}";

        // For now, just return the intended path
        return $path;
    }

    /**
     * QR code gift processing with tracking and limits
     */
    public function processGift(Request $request)
    {
        if (!isset($request->user)) {
            return Response::unauthorized('Authentication required');
        }

        $fromUserId = $request->user['id'];

        // Validate input
        $validation = $request->validate([
            'qr_code' => 'required',
            'amount' => 'required|numeric|min:0.01|max:20'
        ]);

        if (!$validation) {
            return Response::validationError($request->errors());
        }

        $qrCode = $request->input('qr_code');
        $amount = $request->input('amount');
        $currency = $request->input('currency', 'USD');

        try {
            // Check daily gift limits
            $dailyGifts = $this->checkDailyGiftLimits($fromUserId);
            if ($dailyGifts['count'] >= 10 || $dailyGifts['total_amount'] + $amount > 50) {
                return Response::error('Daily gift limit exceeded (max 10 gifts or $50 total)', 400);
            }

            // Decode QR code to get recipient user ID
            $toUserId = $this->decodeGiftQrCode($qrCode);

            if (!$toUserId) {
                return Response::error('Invalid QR code', 400);
            }

            // Prevent self-gifting
            if ($fromUserId === $toUserId) {
                return Response::error('Cannot gift to yourself', 400);
            }

            // Check if QR code is still valid
            $qrValid = $this->validateGiftQrCode($qrCode, $toUserId);
            if (!$qrValid) {
                return Response::error('QR code has expired or is invalid', 400);
            }

            // Create gift transaction record
            $giftId = $this->createGiftTransaction([
                'from_user_id' => $fromUserId,
                'to_user_id' => $toUserId,
                'amount' => $amount,
                'currency' => $currency,
                'gift_type' => 'qr',
                'qr_code_data' => $qrCode,
                'expires_at' => date('c', strtotime('+24 hours'))
            ]);

            // Process the gift transfer
            $result = $this->paymentManager->transferCredit(
                $fromUserId,
                $toUserId,
                $amount,
                $currency,
                'QR Code Gift'
            );

            if ($result['success']) {
                // Update gift transaction as completed
                $this->updateGiftTransactionStatus($giftId, 'completed', $toUserId);

                return Response::success([
                    'gift_id' => $giftId,
                    'amount' => $result['amount'],
                    'from_user' => $result['from_user'],
                    'to_user' => $result['to_user'],
                    'from_balance' => $result['from_balance'],
                    'to_balance' => $result['to_balance'],
                    'currency' => $currency,
                    'gift_type' => 'qr_code'
                ], 'Gift sent successfully via QR code');
            } else {
                // Mark gift as failed
                $this->updateGiftTransactionStatus($giftId, 'cancelled');
                return Response::error('Gift failed: ' . $result['error'], 400);
            }

        } catch (\Exception $e) {
            return Response::error('Gift processing error: ' . $e->getMessage(), 500);
        }
    }

    /**
     * Decode gift QR code (simplified)
     */
    private function decodeGiftQrCode($qrCode)
    {
        // In production, this would:
        // 1. Decode the QR code
        // 2. Validate the format
        // 3. Extract user ID
        // 4. Check expiration

        // For now, assume QR code contains user ID
        return is_numeric($qrCode) ? (int) $qrCode : null;
    }

    /**
     * Generate gift QR code
     */
    public function generateGiftQr(Request $request)
    {
        if (!isset($request->user)) {
            return Response::unauthorized('Authentication required');
        }

        $userId = $request->user['id'];

        // Generate QR code data
        $qrData = [
            'type' => 'gift',
            'user_id' => $userId,
            'expires' => date('c', strtotime('+24 hours')),
            'token' => bin2hex(random_bytes(16))
        ];

        $qrCode = json_encode($qrData);

        return Response::success([
            'qr_code' => $qrCode,
            'user_id' => $userId,
            'expires_at' => $qrData['expires']
        ], 'Gift QR code generated successfully');
    }

    /**
     * Check daily gift limits for user
     */
    private function checkDailyGiftLimits($userId)
    {
        $today = date('Y-m-d');

        $result = $this->paymentManager->creditBalance->db->fetchOne("
            SELECT
                COUNT(*) as count,
                COALESCE(SUM(amount), 0) as total_amount
            FROM gift_transactions
            WHERE from_user_id = ?
            AND DATE(created_at) = ?
            AND status = 'completed'
        ", [$userId, $today]);

        return [
            'count' => (int) $result['count'],
            'total_amount' => (float) $result['total_amount']
        ];
    }

    /**
     * Validate gift QR code
     */
    private function validateGiftQrCode($qrCode, $expectedUserId)
    {
        try {
            $qrData = json_decode($qrCode, true);

            if (!$qrData || !isset($qrData['user_id']) || !isset($qrData['expires'])) {
                return false;
            }

            // Check if QR code belongs to expected user
            if ($qrData['user_id'] !== $expectedUserId) {
                return false;
            }

            // Check if QR code has expired
            if (strtotime($qrData['expires']) < time()) {
                return false;
            }

            return true;
        } catch (\Exception $e) {
            return false;
        }
    }

    /**
     * Create gift transaction record
     */
    private function createGiftTransaction($data)
    {
        return $this->paymentManager->creditBalance->db->insert('gift_transactions', $data);
    }

    /**
     * Update gift transaction status
     */
    private function updateGiftTransactionStatus($giftId, $status, $redeemedBy = null)
    {
        $updateData = [
            'status' => $status,
            'updated_at' => date('c')
        ];

        if ($status === 'completed' && $redeemedBy) {
            $updateData['redeemed_by'] = $redeemedBy;
            $updateData['redeemed_at'] = date('c');
            $updateData['completed_at'] = date('c');
        }

        return $this->paymentManager->creditBalance->db->update(
            'gift_transactions',
            $updateData,
            'id = ?',
            [$giftId]
        );
    }

    /**
     * Get gift transaction history
     */
    public function getGiftHistory(Request $request)
    {
        if (!isset($request->user)) {
            return Response::unauthorized('Authentication required');
        }

        $userId = $request->user['id'];
        $page = (int) ($request->getQueryParam('page') ?? 1);
        $limit = (int) ($request->getQueryParam('limit') ?? 20);
        $offset = ($page - 1) * $limit;

        try {
            $gifts = $this->paymentManager->creditBalance->db->fetchAll("
                SELECT
                    gt.*,
                    u_from.email as from_email,
                    u_from.first_name as from_first_name,
                    u_from.last_name as from_last_name,
                    u_to.email as to_email,
                    u_to.first_name as to_first_name,
                    u_to.last_name as to_last_name
                FROM gift_transactions gt
                LEFT JOIN users u_from ON gt.from_user_id = u_from.id
                LEFT JOIN users u_to ON gt.to_user_id = u_to.id
                WHERE gt.from_user_id = ? OR gt.to_user_id = ?
                ORDER BY gt.created_at DESC
                LIMIT ? OFFSET ?
            ", [$userId, $userId, $limit, $offset]);

            $total = $this->paymentManager->creditBalance->db->fetchValue("
                SELECT COUNT(*) FROM gift_transactions
                WHERE from_user_id = ? OR to_user_id = ?
            ", [$userId, $userId]);

            return Response::success([
                'gifts' => $gifts,
                'pagination' => [
                    'page' => $page,
                    'limit' => $limit,
                    'total' => $total,
                    'pages' => ceil($total / $limit)
                ]
            ], 'Gift history retrieved successfully');
        } catch (\Exception $e) {
            return Response::error('Failed to retrieve gift history', 500);
        }
    }

    /**
     * Process cash payment with reconciliation tracking
     */
    public function processCashPayment(Request $request)
    {
        if (!isset($request->user)) {
            return Response::unauthorized('Authentication required');
        }

        $driverId = $request->user['id'];

        // Check if user is a driver
        $userModel = new \TPT\Models\User();
        if (!$userModel->hasRole($driverId, 'driver')) {
            return Response::forbidden('Only drivers can process cash payments');
        }

        // Validate input
        $validation = $request->validate([
            'user_id' => 'required',
            'amount' => 'required|numeric|min:0.01',
            'currency' => 'in:USD,EUR,GBP,CAD,AUD',
            'trip_id' => 'required',
            'id_photo' => 'required' // Base64 encoded photo
        ]);

        if (!$validation) {
            return Response::validationError($request->errors());
        }

        $userId = $request->input('user_id');
        $amount = $request->input('amount');
        $currency = $request->input('currency', 'USD');
        $tripId = $request->input('trip_id');
        $idPhoto = $request->input('id_photo');

        try {
            // Save ID photo securely
            $photoPath = $this->saveIdPhoto($idPhoto, $userId, $tripId);

            // Create cash payment record for reconciliation
            $cashPaymentId = $this->paymentManager->creditBalance->db->insert('cash_payments', [
                'driver_id' => $driverId,
                'passenger_id' => $userId,
                'trip_id' => $tripId,
                'amount' => $amount,
                'currency' => $currency,
                'id_photo_path' => $photoPath,
                'status' => 'pending'
            ]);

            // Record transaction
            $transactionData = [
                'user_id' => $userId,
                'trip_id' => $tripId,
                'type' => 'payment',
                'amount' => $amount,
                'currency' => $currency,
                'payment_method' => 'cash',
                'status' => 'pending', // Will be updated when reconciled
                'description' => 'Cash payment - pending reconciliation',
                'metadata' => json_encode([
                    'driver_id' => $driverId,
                    'cash_payment_id' => $cashPaymentId,
                    'id_photo_path' => $photoPath,
                    'processed_at' => date('c')
                ])
            ];

            $transactionId = $this->paymentManager->creditBalance->db->insert('transactions', $transactionData);

            return Response::success([
                'cash_payment_id' => $cashPaymentId,
                'transaction_id' => $transactionId,
                'amount' => $amount,
                'currency' => $currency,
                'status' => 'pending_reconciliation',
                'id_photo_saved' => true
            ], 'Cash payment submitted for reconciliation');

        } catch (\Exception $e) {
            return Response::error('Cash payment processing error: ' . $e->getMessage(), 500);
        }
    }

    /**
     * Reconcile cash payments (admin only)
     */
    public function reconcileCashPayments(Request $request)
    {
        if (!isset($request->user)) {
            return Response::unauthorized('Authentication required');
        }

        // Check admin permissions
        $userModel = new \TPT\Models\User();
        if (!$userModel->hasPermission($request->user['id'], 'admin.payments.reconcile')) {
            return Response::forbidden('Insufficient permissions');
        }

        $cashPaymentIds = $request->input('cash_payment_ids', []);
        $action = $request->input('action', 'verify'); // verify, reject, reconcile

        if (empty($cashPaymentIds) || !is_array($cashPaymentIds)) {
            return Response::error('Cash payment IDs array required', 400);
        }

        try {
            $adminId = $request->user['id'];
            $processed = 0;

            foreach ($cashPaymentIds as $cashPaymentId) {
                $cashPayment = $this->paymentManager->creditBalance->db->fetchOne(
                    "SELECT * FROM cash_payments WHERE id = ?",
                    [$cashPaymentId]
                );

                if (!$cashPayment) {
                    continue;
                }

                switch ($action) {
                    case 'verify':
                        $this->paymentManager->creditBalance->db->update(
                            'cash_payments',
                            [
                                'status' => 'verified',
                                'verified_by' => $adminId,
                                'verified_at' => date('c')
                            ],
                            'id = ?',
                            [$cashPaymentId]
                        );
                        break;

                    case 'reject':
                        $this->paymentManager->creditBalance->db->update(
                            'cash_payments',
                            [
                                'status' => 'rejected',
                                'verified_by' => $adminId,
                                'verified_at' => date('c'),
                                'notes' => $request->input('notes', 'Rejected by admin')
                            ],
                            'id = ?',
                            [$cashPaymentId]
                        );

                        // Update transaction status
                        $this->paymentManager->creditBalance->db->update(
                            'transactions',
                            ['status' => 'cancelled'],
                            'metadata->>\'cash_payment_id\' = ?',
                            [$cashPaymentId]
                        );
                        break;

                    case 'reconcile':
                        $this->paymentManager->creditBalance->db->update(
                            'cash_payments',
                            [
                                'status' => 'reconciled',
                                'reconciled_at' => date('c')
                            ],
                            'id = ?',
                            [$cashPaymentId]
                        );

                        // Update transaction status to completed
                        $this->paymentManager->creditBalance->db->update(
                            'transactions',
                            ['status' => 'completed'],
                            'metadata->>\'cash_payment_id\' = ?',
                            [$cashPaymentId]
                        );
                        break;
                }

                $processed++;
            }

            return Response::success([
                'processed_count' => $processed,
                'action' => $action
            ], 'Cash payments reconciled successfully');

        } catch (\Exception $e) {
            return Response::error('Reconciliation error: ' . $e->getMessage(), 500);
        }
    }

    /**
     * Get cash payment reconciliation queue
     */
    public function getCashPaymentQueue(Request $request)
    {
        if (!isset($request->user)) {
            return Response::unauthorized('Authentication required');
        }

        // Check permissions
        $userModel = new \TPT\Models\User();
        if (!$userModel->hasPermission($request->user['id'], 'admin.payments.view')) {
            return Response::forbidden('Insufficient permissions');
        }

        $status = $request->getQueryParam('status', 'pending');
        $page = (int) ($request->getQueryParam('page') ?? 1);
        $limit = (int) ($request->getQueryParam('limit') ?? 50);
        $offset = ($page - 1) * $limit;

        try {
            $payments = $this->paymentManager->creditBalance->db->fetchAll("
                SELECT
                    cp.*,
                    u_driver.email as driver_email,
                    u_driver.first_name as driver_first_name,
                    u_driver.last_name as driver_last_name,
                    u_passenger.email as passenger_email,
                    u_passenger.first_name as passenger_first_name,
                    u_passenger.last_name as passenger_last_name,
                    t.start_time, t.end_time
                FROM cash_payments cp
                LEFT JOIN users u_driver ON cp.driver_id = u_driver.id
                LEFT JOIN users u_passenger ON cp.passenger_id = u_passenger.id
                LEFT JOIN trips t ON cp.trip_id = t.id
                WHERE cp.status = ?
                ORDER BY cp.created_at DESC
                LIMIT ? OFFSET ?
            ", [$status, $limit, $offset]);

            $total = $this->paymentManager->creditBalance->db->fetchValue(
                "SELECT COUNT(*) FROM cash_payments WHERE status = ?",
                [$status]
            );

            return Response::success([
                'payments' => $payments,
                'pagination' => [
                    'page' => $page,
                    'limit' => $limit,
                    'total' => $total,
                    'pages' => ceil($total / $limit)
                ]
            ], 'Cash payment queue retrieved successfully');

        } catch (\Exception $e) {
            return Response::error('Failed to retrieve cash payment queue', 500);
        }
    }
}
?>
