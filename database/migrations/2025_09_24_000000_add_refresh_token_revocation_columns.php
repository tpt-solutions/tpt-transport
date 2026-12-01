<?php

use TPT\Core\Database;

/**
 * JWTHandler writes last_used_at, revoked_at and revoked_reason to refresh_tokens, but
 * 2025_09_18 never created them. Every revocation UPDATE failed, so a rotated refresh token
 * stayed valid and could be replayed. Adds the columns; re-running is safe.
 */
class AddRefreshTokenRevocationColumns
{
    private function execute($sql, $params = [])
    {
        return Database::getInstance()->execute($sql, $params);
    }

    public function up()
    {
        $this->execute("
            ALTER TABLE refresh_tokens
                ADD COLUMN IF NOT EXISTS last_used_at TIMESTAMP WITH TIME ZONE,
                ADD COLUMN IF NOT EXISTS revoked_at TIMESTAMP WITH TIME ZONE,
                ADD COLUMN IF NOT EXISTS revoked_reason VARCHAR(64)
        ");
    }

    public function down()
    {
        $this->execute("
            ALTER TABLE refresh_tokens
                DROP COLUMN IF EXISTS last_used_at,
                DROP COLUMN IF EXISTS revoked_at,
                DROP COLUMN IF EXISTS revoked_reason
        ");
    }
}
