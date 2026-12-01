<?php

use TPT\Core\Database;

/**
 * Login sessions read by TPT\Core\Middleware\AuthMiddleware on every authenticated
 * request, and terminated by AuthManager::logout. Columns follow those statements.
 */
class CreateUserSessionsTable
{
    private function execute($sql)
    {
        return Database::getInstance()->execute($sql);
    }

    public function up()
    {
        $this->execute("
            CREATE TABLE IF NOT EXISTS user_sessions (
                id UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
                user_id UUID NOT NULL REFERENCES users(id) ON DELETE CASCADE,
                is_active BOOLEAN NOT NULL DEFAULT true,
                device_fingerprint VARCHAR(255),
                ip_address VARCHAR(64),
                user_agent TEXT,
                last_activity TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP,
                expires_at TIMESTAMP WITH TIME ZONE,
                terminated_at TIMESTAMP WITH TIME ZONE,
                termination_reason VARCHAR(100),
                created_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP
            )
        ");
        $this->execute("CREATE INDEX IF NOT EXISTS idx_user_sessions_user_active ON user_sessions (user_id, is_active)");
    }

    public function down()
    {
        $this->execute("DROP TABLE IF EXISTS user_sessions");
    }
}
