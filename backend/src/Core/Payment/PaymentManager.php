<?php
namespace TPT\Core\Payment;

use TPT\Core\Encryption;

/**
 * Payment Manager
 * Orchestrates payment processing across multiple gateways
 */
class PaymentManager
{
    private $gateways = [];
    // Public because PaymentController reads the credit ledger and its db handle directly
    // (about 20 queries). Prefer moving those queries into CreditBalance.
    public $creditBalance;
    private $logger;
    private $db;
    private $encryption;

    public function __construct()
    {
        $this->creditBalance = new CreditBalance();
        $this->logger = new \TPT\Core\Logger();
        $this->db = \TPT\Core\Database::getInstance();
        $this->encryption = new Encryption();

        $this->initializeGateways();
    }

    /**
     * Initialize available payment gateways
     */
    private function initializeGateways()
    {
        // Stripe Gateway
        if (defined('STRIPE_SECRET_KEY') && !empty(STRIPE_SECRET_KEY)) {
            try {
                $this->gateways['stripe'] = new StripeGateway([
                    'secret_key' => STRIPE_SECRET_KEY,
                    'webhook_secret' => defined('STRIPE_WEBHOOK_SECRET') ? STRIPE_WEBHOOK_SECRET : null
                ]);
            } catch (\Exception $e) {
                $this->logger->warning('Failed to initialize Stripe gateway', [
                    'error' => $e->getMessage()
                ]);
            }
        }

        // PayPal Gateway
        if (defined('PAYPAL_CLIENT_ID') && !empty(PAYPAL_CLIENT_ID)) {
            try {
                $this->gateways['paypal'] = new PayPalGateway([
                    'client_id' => PAYPAL_CLIENT_ID,
                    'client_secret' => PAYPAL_CLIENT_SECRET,
                    'webhook_id' => defined('PAYPAL_WEBHOOK_ID') ? PAYPAL_WEBHOOK_ID : null
                ]);
            } catch (\Exception $e) {
                $this->logger->warning('Failed to initialize PayPal gateway', [
                    'error' => $e->getMessage()
                ]);
            }
        }

        // Credit Balance (always available)
        $this->gateways['credit'] = $this->creditBalance;
    }

    /**
     * Process payment with automatic fallback
     */
    public function processPayment($userId, $amount, $currency = 'USD', $paymentData = [])
    {
        $method = $paymentData['method'] ?? 'credit';

        // Try primary method first
        $result = $this->processWithGateway($method, $amount, $currency, $paymentData);

        if ($result['success']) {
            // If using external gateway, add credit to user balance
            if ($method !== 'credit') {
                $this->creditBalance->addCredit(
                    $userId,
                    $amount,
                    $currency,
                    "Payment via {$method}",
                    $result['transaction_id']
                );
            }

            // Record the transaction
            $this->recordPaymentTransaction($userId, $result, $paymentData);

            return $result;
        }

        // If primary method fails and it's not credit, try credit as fallback
        if ($method !== 'credit' && $this->creditBalance->hasSufficientBalance($userId, $amount, $currency)) {
            $this->logger->info('Primary payment method failed, falling back to credit balance', [
                'user_id' => $userId,
                'primary_method' => $method,
                'amount' => $amount
            ]);

            return $this->processWithGateway('credit', $amount, $currency, [
                'user_id' => $userId,
                'description' => 'Payment fallback from ' . $method
            ]);
        }

        return $result;
    }

    /**
     * Process payment with specific gateway
     */
    public function processWithGateway($gatewayName, $amount, $currency, $paymentData)
    {
        if (!isset($this->gateways[$gatewayName])) {
            return [
                'success' => false,
                'error' => "Payment gateway '{$gatewayName}' not available"
            ];
        }

        $gateway = $this->gateways[$gatewayName];

        if (!$gateway->isAvailable()) {
            return [
                'success' => false,
                'error' => "Payment gateway '{$gatewayName}' is not configured"
            ];
        }

        try {
            if ($gatewayName === 'credit') {
                // Special handling for credit balance
                $userId = $paymentData['user_id'] ?? null;
                if (!$userId) {
                    return [
                        'success' => false,
                        'error' => 'User ID required for credit payment'
                    ];
                }

                $result = $this->creditBalance->deductCredit(
                    $userId,
                    $amount,
                    $currency,
                    $paymentData['description'] ?? 'Payment',
                    $paymentData['trip_id'] ?? null
                );

                if ($result['success']) {
                    return [
                        'success' => true,
                        'transaction_id' => 'credit_' . uniqid(),
                        'status' => 'completed',
                        'amount' => $amount,
                        'currency' => $currency,
                        'gateway' => 'credit',
                        'new_balance' => $result['new_balance'],
                        'processed_at' => date('c')
                    ];
                } else {
                    return [
                        'success' => false,
                        'error' => $result['error']
                    ];
                }
            } else {
                // External gateway
                return $gateway->processPayment($amount, $currency, $paymentData);
            }

        } catch (\Exception $e) {
            $this->logger->error('Payment processing failed', [
                'gateway' => $gatewayName,
                'amount' => $amount,
                'error' => $e->getMessage()
            ]);

            return [
                'success' => false,
                'error' => 'Payment processing failed: ' . $e->getMessage()
            ];
        }
    }

    /**
     * Add credit to user balance
     */
    public function addCredit($userId, $amount, $currency = 'USD', $description = '', $reference = null)
    {
        return $this->creditBalance->addCredit($userId, $amount, $currency, $description, $reference);
    }

    /**
     * Get user balance
     */
    public function getBalance($userId, $currency = 'USD')
    {
        return $this->creditBalance->getBalance($userId, $currency);
    }

    /**
     * Transfer credit between users
     */
    public function transferCredit($fromUserId, $toUserId, $amount, $currency = 'USD', $description = '')
    {
        return $this->creditBalance->transferCredit($fromUserId, $toUserId, $amount, $currency, $description);
    }

    /**
     * Process refund
     */
    public function processRefund($transactionId, $amount, $reason = '')
    {
        // Find the original transaction
        $transaction = $this->db->fetchOne("
            SELECT * FROM transactions
            WHERE external_transaction_id = ?
        ", [$transactionId]);

        if (!$transaction) {
            return [
                'success' => false,
                'error' => 'Transaction not found'
            ];
        }

        // For credit payments, add back to balance
        if ($transaction['payment_method'] === 'credit') {
            return $this->creditBalance->addCredit(
                $transaction['user_id'],
                $amount,
                $transaction['currency'],
                "Refund: {$reason}",
                "refund_{$transactionId}"
            );
        }

        // For external gateways, process refund through gateway
        $gatewayName = $transaction['payment_method'];
        if (isset($this->gateways[$gatewayName])) {
            $gateway = $this->gateways[$gatewayName];
            $result = $gateway->refundPayment($transactionId, $amount, $reason);

            if ($result['success']) {
                // Add credit back to user balance
                $this->creditBalance->addCredit(
                    $transaction['user_id'],
                    $amount,
                    $transaction['currency'],
                    "Refund via {$gatewayName}: {$reason}",
                    $result['refund_id']
                );
            }

            return $result;
        }

        return [
            'success' => false,
            'error' => 'Refund method not supported'
        ];
    }

    /**
     * Get available payment methods for user
     */
    public function getAvailableMethods($userId)
    {
        $methods = [];

        // Credit balance (always available if user has balance)
        $balance = $this->getBalance($userId);
        if ($balance['available_amount'] > 0) {
            $methods[] = [
                'method' => 'credit',
                'name' => 'Credit Balance',
                'available_balance' => $balance['available_amount'],
                'currency' => $balance['currency']
            ];
        }

        // External gateways
        foreach ($this->gateways as $name => $gateway) {
            if ($name !== 'credit' && $gateway->isAvailable()) {
                $methods[] = [
                    'method' => $name,
                    'name' => $gateway->getName(),
                    'supported_currencies' => $gateway->getSupportedCurrencies()
                ];
            }
        }

        return $methods;
    }

    /**
     * Record payment transaction
     */
    private function recordPaymentTransaction($userId, $paymentResult, $paymentData)
    {
        // Encrypt sensitive payment data
        $sensitiveFields = ['card_number', 'card_cvv', 'bank_account', 'routing_number'];
        $encryptedPaymentData = $this->encryption->encryptFields($paymentData, $sensitiveFields);

        $transactionData = [
            'user_id' => $userId,
            'type' => 'payment',
            'amount' => $paymentResult['amount'],
            'currency' => $paymentResult['currency'],
            'payment_method' => $paymentResult['gateway'],
            'external_transaction_id' => $paymentResult['transaction_id'],
            'status' => $paymentResult['status'],
            'description' => $paymentData['description'] ?? 'Payment',
            'metadata' => json_encode($encryptedPaymentData)
        ];

        return $this->db->insert('transactions', $transactionData);
    }

    /**
     * Get transaction history
     */
    public function getTransactionHistory($userId, $limit = 50, $offset = 0)
    {
        return $this->creditBalance->getTransactionHistory($userId, $limit, $offset);
    }

    /**
     * Validate webhook
     */
    public function validateWebhook($gatewayName, $payload, $signature)
    {
        if (!isset($this->gateways[$gatewayName])) {
            return false;
        }

        $gateway = $this->gateways[$gatewayName];
        return $gateway->validateWebhook($payload, $signature);
    }

    /**
     * Get payment statistics
     */
    public function getPaymentStats($dateFrom = null, $dateTo = null)
    {
        $params = [];
        $whereClause = "1=1";

        if ($dateFrom) {
            $whereClause .= " AND created_at >= ?";
            $params[] = $dateFrom;
        }

        if ($dateTo) {
            $whereClause .= " AND created_at <= ?";
            $params[] = $dateTo;
        }

        $stats = $this->db->fetchOne("
            SELECT
                COUNT(*) as total_transactions,
                SUM(CASE WHEN status = 'completed' THEN amount ELSE 0 END) as total_amount,
                COUNT(DISTINCT user_id) as unique_users,
                AVG(amount) as avg_transaction_amount
            FROM transactions
            WHERE {$whereClause}
        ", $params);

        $stats['transactions_by_method'] = $this->db->fetchAll("
            SELECT payment_method, COUNT(*) as count, SUM(amount) as total
            FROM transactions
            WHERE {$whereClause}
            GROUP BY payment_method
            ORDER BY total DESC
        ", $params);

        return $stats ?: [
            'total_transactions' => 0,
            'total_amount' => 0,
            'unique_users' => 0,
            'avg_transaction_amount' => 0,
            'transactions_by_method' => []
        ];
    }
}
?>
