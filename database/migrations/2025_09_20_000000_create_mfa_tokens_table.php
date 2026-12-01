<?php

use TPT\Core\Database;

/**
 * Per-user MFA methods (TPT\Core\Auth\MFAManager). One row per user and method.
 * Secrets and codes are stored encrypted or hashed by MFAManager itself.
 */
class CreateMfaTokensTable
{
    private function execute($sql)
    {
        return Database::getInstance()->execute($sql);
    }

    public function up()
    {
        $this->execute("
            CREATE TABLE IF NOT EXISTS mfa_tokens (
                id UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
                user_id UUID NOT NULL REFERENCES users(id) ON DELETE CASCADE,
                mfa_type VARCHAR(20) NOT NULL,
                is_active BOOLEAN NOT NULL DEFAULT false,
                verified BOOLEAN NOT NULL DEFAULT false,
                secret_key TEXT,
                qr_code_url TEXT,
                phone_number TEXT,
                email_address TEXT,
                verification_code TEXT,
                device_token TEXT,
                backup_codes TEXT,
                last_used_at TIMESTAMP WITH TIME ZONE,
                created_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP,
                CONSTRAINT mfa_tokens_user_type_key UNIQUE (user_id, mfa_type)
            )
        ");
    }

    public function down()
    {
        $this->execute("DROP TABLE IF EXISTS mfa_tokens");
    }
}
