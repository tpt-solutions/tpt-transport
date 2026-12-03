<?php

use TPT\Core\Database;

/**
 * Driver applications and status (DriverManager, used by AdminController::drivers and DriverController::apply).
 * A driver is a user with a profile here. Approval grants the driver role; rejection and suspension remove it.
 *
 * Adds admin.drivers.view and admin.drivers.update, granted to the admin role. Re-running is safe.
 */
class CreateDriverProfiles
{
    private function execute($sql, $params = [])
    {
        return Database::getInstance()->execute($sql, $params);
    }

    public function up()
    {
        $this->execute("
            CREATE TABLE IF NOT EXISTS driver_profiles (
                id UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
                user_id UUID NOT NULL UNIQUE REFERENCES users(id) ON DELETE CASCADE,
                provider_id UUID REFERENCES transport_providers(id) ON DELETE SET NULL,
                status VARCHAR(16) NOT NULL DEFAULT 'pending'
                    CHECK (status IN ('pending', 'approved', 'rejected', 'suspended')),
                vehicle_make VARCHAR(64),
                vehicle_model VARCHAR(64),
                status_reason TEXT,
                reviewed_by UUID REFERENCES users(id) ON DELETE SET NULL,
                reviewed_at TIMESTAMP WITH TIME ZONE,
                created_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP
            )
        ");
        $this->execute("CREATE INDEX IF NOT EXISTS idx_driver_profiles_status ON driver_profiles (status, created_at)");

        foreach ([
            ['admin.drivers.view', 'View driver applications and status', 'admin', 'view'],
            ['admin.drivers.update', 'Approve, reject or suspend drivers', 'admin', 'update'],
        ] as [$name, $description, $resource, $action]) {
            $this->execute("
                INSERT INTO permissions (name, description, resource, action)
                SELECT ?, ?, ?, ?
                WHERE NOT EXISTS (SELECT 1 FROM permissions WHERE name = ?)
            ", [$name, $description, $resource, $action, $name]);
            $this->execute("
                INSERT INTO role_permissions (role_id, permission_id)
                SELECT r.id, p.id FROM roles r, permissions p
                WHERE r.name = 'admin' AND p.name = ?
                  AND NOT EXISTS (SELECT 1 FROM role_permissions rp WHERE rp.role_id = r.id AND rp.permission_id = p.id)
            ", [$name]);
        }
    }

    public function down()
    {
        $this->execute("DROP TABLE IF EXISTS driver_profiles");
        $this->execute("DELETE FROM role_permissions WHERE permission_id IN (SELECT id FROM permissions WHERE name IN ('admin.drivers.view', 'admin.drivers.update'))");
        $this->execute("DELETE FROM permissions WHERE name IN ('admin.drivers.view', 'admin.drivers.update')");
    }
}
