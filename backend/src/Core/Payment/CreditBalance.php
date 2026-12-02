<?php
namespace TPT\Core\Payment;

use TPT\Core\Database;
use TPT\Core\Encryption;

/**
 * Credit Balance Payment System
 * Handles user credit balances and transactions
 */
class CreditBalance
{
    private $db;
    private $logger;
    private $encryption;

    public function __construct()
    {
        $this->db = Database::getInstance();
        $this->logger = new \TPT\Core\Logger();
        $this->encryption = new Encryption();
    }

    /**
     * Get user balance
     */
    public function getBalance($userId, $currency = 'USD')
    {
        $balance = $this->db->fetchOne("
            SELECT * FROM balances
            WHERE user_id = ? AND currency = ?
        ", [$userId, $currency]);

        return $balance ?: [
            'user_id' => $userId,
            'currency' => $currency,
            'amount' => 0.00,
            'available_amount' => 0.00,
            'held_amount' => 0.00
        ];
    }

    /**
     * Balance row locked until the surrounding transaction ends (SELECT ... FOR UPDATE).
     * Every read-check-write on a balance must use this inside beginTransaction(); a plain
     * read lets two parallel deductions both pass the balance check (double spend).
     */
    private function getBalanceForUpdate($userId, $currency = 'USD')
    {
        $balance = $this->db->fetchOne("
            SELECT * FROM balances
            WHERE user_id = ? AND currency = ?
            FOR UPDATE
        ", [$userId, $currency]);

        return $balance ?: [
            'user_id' => $userId,
            'currency' => $currency,
            'amount' => 0.00,
            'available_amount' => 0.00,
            'held_amount' => 0.00
        ];
    }

    /**
     * Get group balance
     */
    public function getGroupBalance($groupId, $currency = 'USD')
    {
        $balance = $this->db->fetchOne("
            SELECT * FROM balances
            WHERE group_id = ? AND currency = ?
        ", [$groupId, $currency]);

        return $balance ?: [
            'group_id' => $groupId,
            'currency' => $currency,
            'amount' => 0.00,
            'available_amount' => 0.00,
            'held_amount' => 0.00
        ];
    }

    /**
     * Add credit to user balance
     */
    public function addCredit($userId, $amount, $currency = 'USD', $description = '', $reference = null)
    {
        try {
            $this->db->beginTransaction();

            // Get or create balance record
            $balance = $this->getBalanceForUpdate($userId, $currency);

            if (!isset($balance['id'])) {
                // Create new balance record
                $balanceId = $this->db->insert('balances', [
                    'user_id' => $userId,
                    'currency' => $currency,
                    'amount' => $amount,
                    'available_amount' => $amount,
                    'held_amount' => 0.00
                ]);
            } else {
                // Update existing balance
                $newAmount = $balance['amount'] + $amount;
                $newAvailable = $balance['available_amount'] + $amount;

                $this->db->update('balances',
                    [
                        'amount' => $newAmount,
                        'available_amount' => $newAvailable,
                        'updated_at' => date('c')
                    ],
                    'id = ?',
                    [$balance['id']]
                );
                $balanceId = $balance['id'];
            }

            // Record transaction
            $this->recordTransaction([
                'user_id' => $userId,
                'type' => 'topup',
                'amount' => $amount,
                'currency' => $currency,
                'description' => $description,
                'external_transaction_id' => $reference,
                'status' => 'completed'
            ]);

            $this->db->commit();

            $this->logger->info('Credit added to user balance', [
                'user_id' => $userId,
                'amount' => $amount,
                'currency' => $currency,
                'new_balance' => $this->getBalance($userId, $currency)['amount']
            ]);

            return [
                'success' => true,
                'balance_id' => $balanceId,
                'new_balance' => $this->getBalance($userId, $currency)['amount'],
                'amount_added' => $amount
            ];

        } catch (\Exception $e) {
            $this->db->rollback();

            $this->logger->error('Failed to add credit', [
                'user_id' => $userId,
                'amount' => $amount,
                'error' => $e->getMessage()
            ]);

            return [
                'success' => false,
                'error' => $e->getMessage()
            ];
        }
    }

    /**
     * Deduct from user balance
     */
    public function deductCredit($userId, $amount, $currency = 'USD', $description = '', $tripId = null)
    {
        try {
            $this->db->beginTransaction();

            $balance = $this->getBalanceForUpdate($userId, $currency);

            if ($balance['available_amount'] < $amount) {
                $this->db->rollback();
                return [
                    'success' => false,
                    'error' => 'Insufficient balance',
                    'available' => $balance['available_amount'],
                    'required' => $amount
                ];
            }

            // Update balance
            $newAmount = $balance['amount'] - $amount;
            $newAvailable = $balance['available_amount'] - $amount;

            $this->db->update('balances',
                [
                    'amount' => $newAmount,
                    'available_amount' => $newAvailable,
                    'updated_at' => date('c')
                ],
                'id = ?',
                [$balance['id']]
            );

            // Record transaction
            $this->recordTransaction([
                'user_id' => $userId,
                'trip_id' => $tripId,
                'type' => 'payment',
                'amount' => $amount,
                'currency' => $currency,
                'description' => $description,
                'status' => 'completed'
            ]);

            $this->db->commit();

            $this->logger->info('Credit deducted from user balance', [
                'user_id' => $userId,
                'amount' => $amount,
                'currency' => $currency,
                'new_balance' => $newAmount
            ]);

            return [
                'success' => true,
                'new_balance' => $newAmount,
                'amount_deducted' => $amount
            ];

        } catch (\Exception $e) {
            $this->db->rollback();

            $this->logger->error('Failed to deduct credit', [
                'user_id' => $userId,
                'amount' => $amount,
                'error' => $e->getMessage()
            ]);

            return [
                'success' => false,
                'error' => $e->getMessage()
            ];
        }
    }

    /**
     * Transfer credit between users
     */
    public function transferCredit($fromUserId, $toUserId, $amount, $currency = 'USD', $description = '')
    {
        try {
            $this->db->beginTransaction();

            // Check sender balance
            $senderBalance = $this->getBalanceForUpdate($fromUserId, $currency);
            if ($senderBalance['available_amount'] < $amount) {
                $this->db->rollback();
                return [
                    'success' => false,
                    'error' => 'Insufficient balance for transfer',
                    'available' => $senderBalance['available_amount'],
                    'required' => $amount
                ];
            }

            // Deduct from sender
            $senderResult = $this->deductCredit($fromUserId, $amount, $currency,
                "Transfer to user {$toUserId}: {$description}", null);

            if (!$senderResult['success']) {
                $this->db->rollback();
                return $senderResult;
            }

            // Add to recipient
            $recipientResult = $this->addCredit($toUserId, $amount, $currency,
                "Transfer from user {$fromUserId}: {$description}", null);

            if (!$recipientResult['success']) {
                $this->db->rollback();
                return $recipientResult;
            }

            $this->db->commit();

            $this->logger->info('Credit transferred between users', [
                'from_user' => $fromUserId,
                'to_user' => $toUserId,
                'amount' => $amount,
                'currency' => $currency
            ]);

            return [
                'success' => true,
                'amount' => $amount,
                'from_user' => $fromUserId,
                'to_user' => $toUserId,
                'from_balance' => $senderResult['new_balance'],
                'to_balance' => $recipientResult['new_balance']
            ];

        } catch (\Exception $e) {
            $this->db->rollback();

            $this->logger->error('Failed to transfer credit', [
                'from_user' => $fromUserId,
                'to_user' => $toUserId,
                'amount' => $amount,
                'error' => $e->getMessage()
            ]);

            return [
                'success' => false,
                'error' => $e->getMessage()
            ];
        }
    }

    /**
     * Hold credit for pending transaction
     */
    public function holdCredit($userId, $amount, $currency = 'USD', $description = '')
    {
        try {
            $balance = $this->getBalanceForUpdate($userId, $currency);

            if ($balance['available_amount'] < $amount) {
                return [
                    'success' => false,
                    'error' => 'Insufficient balance',
                    'available' => $balance['available_amount'],
                    'required' => $amount
                ];
            }

            // Update held amount
            $newHeld = $balance['held_amount'] + $amount;
            $newAvailable = $balance['available_amount'] - $amount;

            $this->db->update('balances',
                [
                    'held_amount' => $newHeld,
                    'available_amount' => $newAvailable,
                    'updated_at' => date('c')
                ],
                'id = ?',
                [$balance['id']]
            );

            return [
                'success' => true,
                'held_amount' => $newHeld,
                'available_amount' => $newAvailable
            ];

        } catch (\Exception $e) {
            $this->logger->error('Failed to hold credit', [
                'user_id' => $userId,
                'amount' => $amount,
                'error' => $e->getMessage()
            ]);

            return [
                'success' => false,
                'error' => $e->getMessage()
            ];
        }
    }

    /**
     * Release held credit
     */
    public function releaseCredit($userId, $amount, $currency = 'USD')
    {
        try {
            $balance = $this->getBalanceForUpdate($userId, $currency);

            if ($balance['held_amount'] < $amount) {
                return [
                    'success' => false,
                    'error' => 'Insufficient held amount',
                    'held' => $balance['held_amount'],
                    'requested' => $amount
                ];
            }

            // Release held amount
            $newHeld = $balance['held_amount'] - $amount;
            $newAvailable = $balance['available_amount'] + $amount;

            $this->db->update('balances',
                [
                    'held_amount' => $newHeld,
                    'available_amount' => $newAvailable,
                    'updated_at' => date('c')
                ],
                'id = ?',
                [$balance['id']]
            );

            return [
                'success' => true,
                'held_amount' => $newHeld,
                'available_amount' => $newAvailable
            ];

        } catch (\Exception $e) {
            $this->logger->error('Failed to release credit', [
                'user_id' => $userId,
                'amount' => $amount,
                'error' => $e->getMessage()
            ]);

            return [
                'success' => false,
                'error' => $e->getMessage()
            ];
        }
    }

    /**
     * Record transaction
     */
    private function recordTransaction($transactionData)
    {
        // Encrypt sensitive transaction data
        $sensitiveFields = ['card_number', 'card_cvv', 'bank_account', 'routing_number', 'account_number'];
        $transactionData = $this->encryption->encryptFields($transactionData, $sensitiveFields);

        $transactionData['processed_at'] = date('c');
        return $this->db->insert('transactions', $transactionData);
    }

    /**
     * Get transaction history
     */
    public function getTransactionHistory($userId, $limit = 50, $offset = 0)
    {
        return $this->db->fetchAll("
            SELECT * FROM transactions
            WHERE user_id = ?
            ORDER BY created_at DESC
            LIMIT ? OFFSET ?
        ", [$userId, $limit, $offset]);
    }

    /**
     * Check if user has sufficient balance
     */
    public function hasSufficientBalance($userId, $amount, $currency = 'USD')
    {
        $balance = $this->getBalance($userId, $currency);
        return $balance['available_amount'] >= $amount;
    }

    /**
     * Get balance summary
     */
    public function getBalanceSummary($userId)
    {
        $balances = $this->db->fetchAll("
            SELECT currency, amount, available_amount, held_amount
            FROM balances
            WHERE user_id = ?
        ", [$userId]);

        $summary = [
            'total_balance' => 0,
            'available_balance' => 0,
            'held_balance' => 0,
            'currencies' => []
        ];

        foreach ($balances as $balance) {
            $summary['total_balance'] += $balance['amount'];
            $summary['available_balance'] += $balance['available_amount'];
            $summary['held_balance'] += $balance['held_amount'];
            $summary['currencies'][] = $balance;
        }

        return $summary;
    }

    // ---- Transaction, gift and cash-payment records ------------------------------------
    // These queries used to run from PaymentController through creditBalance->db. The SQL is
    // unchanged; it lives here so the controller goes through this class only.

    /** Count of ledger transactions for a user */
    public function countTransactionsForUser($userId)
    {
        return $this->db->fetchValue("
            SELECT COUNT(*) FROM transactions WHERE user_id = ?
        ", [$userId]);
    }

    /** Completed gifts a user sent on a given date (YYYY-MM-DD): ['count' => int, 'total_amount' => float] */
    public function getGiftDailyTotals($userId, $date)
    {
        $result = $this->db->fetchOne("
            SELECT
                COUNT(*) as count,
                COALESCE(SUM(amount), 0) as total_amount
            FROM gift_transactions
            WHERE from_user_id = ?
            AND DATE(created_at) = ?
            AND status = 'completed'
        ", [$userId, $date]);

        return [
            'count' => (int) $result['count'],
            'total_amount' => (float) $result['total_amount']
        ];
    }

    public function createGift($data)
    {
        return $this->db->insert('gift_transactions', $data);
    }

    public function updateGift($giftId, $data)
    {
        return $this->db->update('gift_transactions', $data, 'id = ?', [$giftId]);
    }

    /** Gifts the user sent or received, with sender and recipient names */
    public function getGiftHistory($userId, $limit, $offset)
    {
        return $this->db->fetchAll("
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
    }

    public function countGiftsForUser($userId)
    {
        return $this->db->fetchValue("
            SELECT COUNT(*) FROM gift_transactions
            WHERE from_user_id = ? OR to_user_id = ?
        ", [$userId, $userId]);
    }

    public function createCashPayment($data)
    {
        return $this->db->insert('cash_payments', $data);
    }

    /** Insert a row in the transactions ledger (not the balance, use the credit methods for that) */
    public function insertTransactionRecord($data)
    {
        return $this->db->insert('transactions', $data);
    }

    public function findCashPayment($cashPaymentId)
    {
        return $this->db->fetchOne("SELECT * FROM cash_payments WHERE id = ?", [$cashPaymentId]);
    }

    public function updateCashPayment($cashPaymentId, $data)
    {
        return $this->db->update('cash_payments', $data, 'id = ?', [$cashPaymentId]);
    }

    /** Update the ledger rows that were created for a cash payment */
    public function updateTransactionsForCashPayment($cashPaymentId, $data)
    {
        return $this->db->update('transactions', $data, 'metadata->>\'cash_payment_id\' = ?', [$cashPaymentId]);
    }

    /** Cash payments with the given status, joined to driver, passenger and trip */
    public function getCashPaymentQueue($status, $limit, $offset)
    {
        return $this->db->fetchAll("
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
    }

    public function countCashPayments($status)
    {
        return $this->db->fetchValue("SELECT COUNT(*) FROM cash_payments WHERE status = ?", [$status]);
    }
}
?>
