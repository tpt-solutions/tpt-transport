<?php

use TPT\Core\Database;

/**
 * admin.cities.view: list cities in the admin screens (AdminController::cities). Granted to admin.
 * Creating cities from the admin screens is not available. Re-running is safe.
 */
class AddAdminCitiesViewPermission
{
    private function execute($sql, $params = [])
    {
        return Database::getInstance()->execute($sql, $params);
    }

    public function up()
    {
        $this->execute("
            INSERT INTO permissions (name, description, resource, action)
            SELECT 'admin.cities.view', 'View cities', 'admin', 'view'
            WHERE NOT EXISTS (SELECT 1 FROM permissions WHERE name = 'admin.cities.view')
        ");
        $this->execute("
            INSERT INTO role_permissions (role_id, permission_id)
            SELECT r.id, p.id FROM roles r, permissions p
            WHERE r.name = 'admin' AND p.name = 'admin.cities.view'
              AND NOT EXISTS (SELECT 1 FROM role_permissions rp WHERE rp.role_id = r.id AND rp.permission_id = p.id)
        ");
    }

    public function down()
    {
        $this->execute("DELETE FROM role_permissions WHERE permission_id IN (SELECT id FROM permissions WHERE name = 'admin.cities.view')");
        $this->execute("DELETE FROM permissions WHERE name = 'admin.cities.view'");
    }
}
