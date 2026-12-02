<?php

use TPT\Core\Database;

/**
 * ProviderIntegrationController::registerProvider writes webhook_url, supported_formats,
 * rate_limits and metadata to transport_providers, which 2025_09_09 did not create.
 * Registration failed on every call. Re-running is safe.
 */
class AddProviderIntegrationColumns
{
    private function execute($sql, $params = [])
    {
        return Database::getInstance()->execute($sql, $params);
    }

    public function up()
    {
        $this->execute("
            ALTER TABLE transport_providers
                ADD COLUMN IF NOT EXISTS webhook_url TEXT,
                ADD COLUMN IF NOT EXISTS supported_formats JSONB,
                ADD COLUMN IF NOT EXISTS rate_limits JSONB,
                ADD COLUMN IF NOT EXISTS metadata JSONB
        ");
    }

    public function down()
    {
        $this->execute("
            ALTER TABLE transport_providers
                DROP COLUMN IF EXISTS webhook_url,
                DROP COLUMN IF EXISTS supported_formats,
                DROP COLUMN IF EXISTS rate_limits,
                DROP COLUMN IF EXISTS metadata
        ");
    }
}
