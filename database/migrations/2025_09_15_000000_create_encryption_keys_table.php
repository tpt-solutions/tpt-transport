<?php

use TPT\Core\Database;

/**
 * Encryption key storage used by TPT\Core\Encryption (key versions, encrypted at rest).
 */
class CreateEncryptionKeysTable
{
    private function execute($sql)
    {
        return Database::getInstance()->execute($sql);
    }

    public function up()
    {
        $this->execute("
            CREATE TABLE IF NOT EXISTS encryption_keys (
                id UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
                version INTEGER UNIQUE NOT NULL,
                key_data TEXT NOT NULL,
                is_active BOOLEAN DEFAULT true,
                created_by VARCHAR(100) DEFAULT 'system',
                created_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP
            )
        ");

        $this->execute("
            CREATE INDEX IF NOT EXISTS idx_encryption_keys_active_version
            ON encryption_keys (is_active, version DESC)
        ");
    }

    public function down()
    {
        $this->execute("DROP TABLE IF EXISTS encryption_keys");
    }
}
