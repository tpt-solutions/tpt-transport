<?php

use TPT\Core\Database;

/**
 * Per-token limit on activation attempts. Five wrong codes in a row lock the token for 15 minutes.
 * The per-IP api-writes limit does not stop guessing one token's code from many addresses.
 * Re-running is safe.
 */
class AddTokenActivationLockout
{
    private function execute($sql, $params = [])
    {
        return Database::getInstance()->execute($sql, $params);
    }

    public function up()
    {
        $this->execute("ALTER TABLE physical_tokens ADD COLUMN IF NOT EXISTS activation_failures INTEGER NOT NULL DEFAULT 0");
        $this->execute("ALTER TABLE physical_tokens ADD COLUMN IF NOT EXISTS activation_locked_until TIMESTAMP WITH TIME ZONE");
    }

    public function down()
    {
        $this->execute("ALTER TABLE physical_tokens DROP COLUMN IF EXISTS activation_locked_until");
        $this->execute("ALTER TABLE physical_tokens DROP COLUMN IF EXISTS activation_failures");
    }
}
