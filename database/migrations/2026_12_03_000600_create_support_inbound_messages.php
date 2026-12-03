<?php

use TPT\Core\Database;

/**
 * Inbound SMS and WhatsApp support (SupportInbound). Every received message is stored once, keyed by the
 * provider's message id, so a redelivered webhook does not create a second ticket or message.
 * Adds 'sms' and 'whatsapp' to the ticket sources. Re-running is safe.
 */
class CreateSupportInboundMessages
{
    private function execute($sql, $params = [])
    {
        return Database::getInstance()->execute($sql, $params);
    }

    public function up()
    {
        $this->execute("
            CREATE TABLE IF NOT EXISTS support_inbound_messages (
                id UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
                message_sid VARCHAR(64) NOT NULL UNIQUE,
                channel VARCHAR(16) NOT NULL CHECK (channel IN ('sms', 'whatsapp')),
                from_address VARCHAR(64) NOT NULL,
                to_address VARCHAR(64),
                body TEXT NOT NULL,
                matched_user_id UUID REFERENCES users(id) ON DELETE SET NULL,
                ticket_id UUID REFERENCES support_tickets(id) ON DELETE SET NULL,
                status VARCHAR(16) NOT NULL CHECK (status IN ('ticketed', 'appended', 'unmatched')),
                received_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP
            )
        ");

        $this->execute("ALTER TABLE support_tickets DROP CONSTRAINT IF EXISTS support_tickets_source_check");
        $this->execute("
            ALTER TABLE support_tickets ADD CONSTRAINT support_tickets_source_check CHECK (source IN
                ('web', 'mobile', 'email', 'chat', 'api', 'sms', 'whatsapp'))
        ");
    }

    public function down()
    {
        $this->execute("DROP TABLE IF EXISTS support_inbound_messages");
        $this->execute("ALTER TABLE support_tickets DROP CONSTRAINT IF EXISTS support_tickets_source_check");
        $this->execute("
            ALTER TABLE support_tickets ADD CONSTRAINT support_tickets_source_check CHECK (source IN
                ('web', 'mobile', 'email', 'chat', 'api'))
        ");
    }
}
