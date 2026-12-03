<?php

use TPT\Core\Database;

/**
 * Admin route management (AdminController::routes): admin.routes.view and admin.routes.update, granted to the
 * admin role. Re-running is safe.
 */
class AddAdminRoutesPermissions
{
    private function execute($sql, $params = [])
    {
        return Database::getInstance()->execute($sql, $params);
    }

    public function up()
    {
        foreach ([
            ['admin.routes.view', 'View routes', 'admin', 'view'],
            ['admin.routes.update', 'Create, edit and deactivate routes', 'admin', 'update'],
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
        $this->execute("DELETE FROM role_permissions WHERE permission_id IN (SELECT id FROM permissions WHERE name IN ('admin.routes.view', 'admin.routes.update'))");
        $this->execute("DELETE FROM permissions WHERE name IN ('admin.routes.view', 'admin.routes.update')");
    }
}
