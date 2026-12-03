<?php

use TPT\Core\Database;

/**
 * admin.fares.update: activate or deactivate a fare scheme (AdminController::fareSchemes). Granted to admin.
 * Re-running is safe.
 */
class AddAdminFaresUpdatePermission
{
    private function execute($sql, $params = [])
    {
        return Database::getInstance()->execute($sql, $params);
    }

    public function up()
    {
        $this->execute("
            INSERT INTO permissions (name, description, resource, action)
            SELECT 'admin.fares.update', 'Activate or deactivate fare schemes', 'admin', 'update'
            WHERE NOT EXISTS (SELECT 1 FROM permissions WHERE name = 'admin.fares.update')
        ");
        $this->execute("
            INSERT INTO role_permissions (role_id, permission_id)
            SELECT r.id, p.id FROM roles r, permissions p
            WHERE r.name = 'admin' AND p.name = 'admin.fares.update'
              AND NOT EXISTS (SELECT 1 FROM role_permissions rp WHERE rp.role_id = r.id AND rp.permission_id = p.id)
        ");
    }

    public function down()
    {
        $this->execute("DELETE FROM role_permissions WHERE permission_id IN (SELECT id FROM permissions WHERE name = 'admin.fares.update')");
        $this->execute("DELETE FROM permissions WHERE name = 'admin.fares.update'");
    }
}
