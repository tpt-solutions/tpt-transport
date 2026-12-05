<?php

use TPT\Core\Database;

/**
 * service_alerts: operator-written notices for the GTFS-Realtime alerts feed
 * (GtfsrealtimeController::createAlert / alerts). Each alert belongs to one provider and may name one of its
 * routes. Cause and effect are stored as the GTFS enum names, so the feed can map them directly.
 * Re-running is safe.
 */
class CreateServiceAlerts
{
    private function execute($sql, $params = [])
    {
        return Database::getInstance()->execute($sql, $params);
    }

    public function up()
    {
        $this->execute("
            CREATE TABLE IF NOT EXISTS service_alerts (
                id UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
                provider_id UUID NOT NULL REFERENCES transport_providers(id) ON DELETE CASCADE,
                route_id UUID REFERENCES routes(id) ON DELETE SET NULL,
                cause VARCHAR(32) NOT NULL DEFAULT 'UNKNOWN_CAUSE',
                effect VARCHAR(32) NOT NULL DEFAULT 'UNKNOWN_EFFECT',
                header_text VARCHAR(255) NOT NULL,
                description_text TEXT,
                url TEXT,
                starts_at TIMESTAMP WITH TIME ZONE NOT NULL DEFAULT CURRENT_TIMESTAMP,
                ends_at TIMESTAMP WITH TIME ZONE,
                is_active BOOLEAN NOT NULL DEFAULT true,
                created_by UUID REFERENCES users(id) ON DELETE SET NULL,
                created_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP,
                CHECK (ends_at IS NULL OR ends_at > starts_at)
            )
        ");

        $this->execute("CREATE INDEX IF NOT EXISTS idx_service_alerts_provider ON service_alerts (provider_id, is_active)");
    }

    public function down()
    {
        $this->execute("DROP TABLE IF EXISTS service_alerts");
    }
}
