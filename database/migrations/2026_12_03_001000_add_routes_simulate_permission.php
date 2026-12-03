<?php

use TPT\Core\Database;

/**
 * routes.simulate: run the operator scenario simulator (SimulatorController). Granted to the admin and
 * transport_operator roles. Re-running is safe.
 */
class AddRoutesSimulatePermission
{
    private function execute($sql, $params = [])
    {
        return Database::getInstance()->execute($sql, $params);
    }

    public function up()
    {
        $this->execute("
            INSERT INTO permissions (name, description, resource, action)
            SELECT 'routes.simulate', 'Run the headway and capacity scenario simulator', 'routes', 'simulate'
            WHERE NOT EXISTS (SELECT 1 FROM permissions WHERE name = 'routes.simulate')
        ");
        $this->execute("
            INSERT INTO role_permissions (role_id, permission_id)
            SELECT r.id, p.id FROM roles r, permissions p
            WHERE r.name IN ('admin', 'transport_operator') AND p.name = 'routes.simulate'
              AND NOT EXISTS (SELECT 1 FROM role_permissions rp WHERE rp.role_id = r.id AND rp.permission_id = p.id)
        ");
    }

    public function down()
    {
        $this->execute("DELETE FROM role_permissions WHERE permission_id IN (SELECT id FROM permissions WHERE name = 'routes.simulate')");
        $this->execute("DELETE FROM permissions WHERE name = 'routes.simulate'");
    }
}
