<?php

use TPT\Core\Database;

/**
 * One balance row per user and currency. CreditBalance::addCredit creates the row when it is
 * missing; without a unique index two parallel first credits could each insert one, and the
 * user would then have two balances. With the index the second insert fails and that call
 * returns an error, so the caller can retry. Fails loudly if duplicate rows already exist.
 * Re-running is safe.
 */
class AddUniqueUserBalanceIndex
{
    private function execute($sql, $params = [])
    {
        return Database::getInstance()->execute($sql, $params);
    }

    public function up()
    {
        $this->execute("
            CREATE UNIQUE INDEX IF NOT EXISTS uq_balances_user_currency
            ON balances (user_id, currency)
            WHERE user_id IS NOT NULL
        ");
    }

    public function down()
    {
        $this->execute("DROP INDEX IF EXISTS uq_balances_user_currency");
    }
}
