<?php

use TPT\Core\Database;

/**
 * Signed QR fare tickets (QrTicket). A ticket is issued to a passenger and signed with Ed25519, so any validator
 * with the published public key can check it offline. Redemption is online and one-time: it marks the row used.
 *
 * Adds the tickets.redeem permission, granted to the admin role. Operators give their validator accounts a role
 * that carries it. Re-running is safe.
 */
class CreateQrTickets
{
    private function execute($sql, $params = [])
    {
        return Database::getInstance()->execute($sql, $params);
    }

    public function up()
    {
        $this->execute("
            CREATE TABLE IF NOT EXISTS qr_tickets (
                id UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
                user_id UUID NOT NULL REFERENCES users(id) ON DELETE CASCADE,
                product_code VARCHAR(64) NOT NULL,
                issued_at TIMESTAMP WITH TIME ZONE NOT NULL DEFAULT CURRENT_TIMESTAMP,
                valid_from TIMESTAMP WITH TIME ZONE NOT NULL,
                valid_until TIMESTAMP WITH TIME ZONE NOT NULL,
                status VARCHAR(16) NOT NULL DEFAULT 'valid' CHECK (status IN ('valid', 'redeemed', 'revoked')),
                redeemed_at TIMESTAMP WITH TIME ZONE,
                redeemed_by UUID REFERENCES users(id) ON DELETE SET NULL,
                CHECK (valid_until > valid_from)
            )
        ");
        $this->execute("CREATE INDEX IF NOT EXISTS idx_qr_tickets_user ON qr_tickets (user_id, issued_at DESC)");

        $this->execute("
            INSERT INTO permissions (name, description, resource, action)
            SELECT 'tickets.redeem', 'Redeem a signed QR fare ticket at a validator', 'tickets', 'redeem'
            WHERE NOT EXISTS (SELECT 1 FROM permissions WHERE name = 'tickets.redeem')
        ");
        $this->execute("
            INSERT INTO role_permissions (role_id, permission_id)
            SELECT r.id, p.id FROM roles r, permissions p
            WHERE r.name = 'admin' AND p.name = 'tickets.redeem'
              AND NOT EXISTS (SELECT 1 FROM role_permissions rp WHERE rp.role_id = r.id AND rp.permission_id = p.id)
        ");
    }

    public function down()
    {
        $this->execute("DELETE FROM role_permissions WHERE permission_id IN (SELECT id FROM permissions WHERE name = 'tickets.redeem')");
        $this->execute("DELETE FROM permissions WHERE name = 'tickets.redeem'");
        $this->execute("DROP TABLE IF EXISTS qr_tickets");
    }
}
