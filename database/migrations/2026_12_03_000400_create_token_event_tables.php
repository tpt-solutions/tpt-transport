<?php

use TPT\Core\Database;

/**
 * Tables that TokenController writes on live paths but no migration created:
 *   - token_events           every activation (a successful activation fails with 501 without it)
 *   - token_security_events  unknown NFC tags, and lost or stolen reports
 *   - token_incidents        lost or stolen reports (reportLostStolen)
 *
 * Not created here, because only operator tools use them: token_batches and token_print_jobs
 * (bulkCreateTokens, generatePrintedQR). They stay 501 until those tools are built.
 *
 * Columns follow the controller's insert payloads. JSON the code encodes as a string is TEXT.
 * Re-running is safe.
 */
class CreateTokenEventTables
{
    private function execute($sql, $params = [])
    {
        return Database::getInstance()->execute($sql, $params);
    }

    public function up()
    {
        $this->execute("
            CREATE TABLE IF NOT EXISTS token_events (
                id UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
                token_id UUID REFERENCES physical_tokens(id) ON DELETE CASCADE,
                event_type VARCHAR(64) NOT NULL,
                details TEXT,
                ip_address VARCHAR(64),
                user_agent TEXT,
                created_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP
            )
        ");
        $this->execute("CREATE INDEX IF NOT EXISTS idx_token_events_token ON token_events (token_id, created_at)");

        $this->execute("
            CREATE TABLE IF NOT EXISTS token_security_events (
                id UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
                event_type VARCHAR(64) NOT NULL,
                details TEXT,
                ip_address VARCHAR(64),
                user_agent TEXT,
                severity VARCHAR(16) NOT NULL DEFAULT 'medium',
                detected_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP
            )
        ");

        $this->execute("
            CREATE TABLE IF NOT EXISTS token_incidents (
                id UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
                token_id UUID NOT NULL REFERENCES physical_tokens(id) ON DELETE CASCADE,
                incident_type VARCHAR(16) NOT NULL CHECK (incident_type IN ('lost', 'stolen')),
                description TEXT NOT NULL,
                last_seen_location TEXT,
                contact_phone VARCHAR(32),
                police_report_number VARCHAR(64),
                reported_by UUID REFERENCES users(id) ON DELETE SET NULL,
                reported_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP,
                status VARCHAR(32) NOT NULL DEFAULT 'investigating',
                resolved_at TIMESTAMP WITH TIME ZONE,
                created_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP
            )
        ");
    }

    public function down()
    {
        foreach (['token_incidents', 'token_security_events', 'token_events'] as $table) {
            $this->execute("DROP TABLE IF EXISTS {$table}");
        }
    }
}
