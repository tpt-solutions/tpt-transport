<?php

use TPT\Core\Database;

/**
 * Outbound webhooks to operators (WebhookDispatcher).
 *   - transport_providers.webhook_secret_encrypted: the HMAC signing secret, encrypted at rest.
 *   - webhook_deliveries: one row per (provider, event, event id). The unique key makes enqueueing idempotent.
 * Re-running is safe.
 */
class CreateWebhookDeliveries
{
    private function execute($sql, $params = [])
    {
        return Database::getInstance()->execute($sql, $params);
    }

    public function up()
    {
        $this->execute("ALTER TABLE transport_providers ADD COLUMN IF NOT EXISTS webhook_secret_encrypted TEXT");

        $this->execute("
            CREATE TABLE IF NOT EXISTS webhook_deliveries (
                id UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
                provider_id UUID NOT NULL REFERENCES transport_providers(id) ON DELETE CASCADE,
                event_type VARCHAR(64) NOT NULL,
                event_id VARCHAR(128) NOT NULL,
                payload TEXT NOT NULL,
                status VARCHAR(16) NOT NULL DEFAULT 'pending' CHECK (status IN ('pending', 'delivered', 'failed')),
                attempts INTEGER NOT NULL DEFAULT 0,
                next_attempt_at TIMESTAMP WITH TIME ZONE NOT NULL DEFAULT CURRENT_TIMESTAMP,
                last_response_code INTEGER,
                last_error VARCHAR(255),
                created_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP,
                delivered_at TIMESTAMP WITH TIME ZONE,
                UNIQUE (provider_id, event_type, event_id)
            )
        ");
        $this->execute("CREATE INDEX IF NOT EXISTS idx_webhook_deliveries_due ON webhook_deliveries (status, next_attempt_at)");
    }

    public function down()
    {
        $this->execute("DROP TABLE IF EXISTS webhook_deliveries");
        $this->execute("ALTER TABLE transport_providers DROP COLUMN IF EXISTS webhook_secret_encrypted");
    }
}
