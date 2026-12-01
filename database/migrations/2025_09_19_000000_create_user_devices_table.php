<?php

use TPT\Core\Database;

/**
 * Devices seen for a user (TPT\Core\DeviceFingerprinting, used on login).
 * Columns are the union of what TPT\Core\DeviceFingerprinting and
 * TPT\Core\Security\DeviceFingerprinting read and write.
 */
class CreateUserDevicesTable
{
    private function execute($sql)
    {
        return Database::getInstance()->execute($sql);
    }

    public function up()
    {
        $this->execute("
            CREATE TABLE IF NOT EXISTS user_devices (
                id UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
                user_id UUID NOT NULL REFERENCES users(id) ON DELETE CASCADE,
                fingerprint VARCHAR(255) NOT NULL,
                device_info JSONB,
                ip_address VARCHAR(64),
                first_seen TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP,
                last_seen TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP,
                is_blocked BOOLEAN NOT NULL DEFAULT false,
                blocked_reason TEXT,
                blocked_by UUID,
                blocked_at TIMESTAMP WITH TIME ZONE,
                is_trusted BOOLEAN NOT NULL DEFAULT false,
                trust_expires_at TIMESTAMP WITH TIME ZONE,
                created_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP,
                CONSTRAINT user_devices_user_fingerprint_key UNIQUE (user_id, fingerprint)
            )
        ");
        $this->execute("CREATE INDEX IF NOT EXISTS idx_user_devices_last_seen ON user_devices (user_id, last_seen)");
    }

    public function down()
    {
        $this->execute("DROP TABLE IF EXISTS user_devices");
    }
}
