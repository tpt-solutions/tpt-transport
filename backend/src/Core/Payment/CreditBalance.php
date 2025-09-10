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
            $balance = $this->getBalance($userId, $currency);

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

            $balance = $this->getBalance($userId, $currency);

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
            $senderBalance = $this->getBalance($fromUserId, $currency);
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
            $balance = $this->getBalance($userId, $currency);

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
            $balance = $this->getBalance($userId, $currency);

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
}
?>
