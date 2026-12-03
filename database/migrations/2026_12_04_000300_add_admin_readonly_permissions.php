<?php

use TPT\Core\Database;

/**
 * Read permissions for the admin roles, groups and backup screens (AdminController). Granted to the admin role.
 * Changing roles, groups and backups is not available, so there are no write permissions here. Re-running is safe.
 */
class AddAdminReadonlyPermissions
{
    private function execute($sql, $params = [])
    {
        return Database::getInstance()->execute($sql, $params);
    }

    public function up()
    {
        foreach ([
            ['admin.roles.view', 'View roles and their permissions'],
            ['admin.groups.view', 'View groups and their members'],
            ['admin.backup.view', 'View backup status'],
        ] as [$name, $description]) {
            $this->execute("
                INSERT INTO permissions (name, description, resource, action)
                SELECT ?, ?, 'admin', 'view'
                WHERE NOT EXISTS (SELECT 1 FROM permissions WHERE name = ?)
            ", [$name, $description, $name]);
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
        $this->execute("DELETE FROM role_permissions WHERE permission_id IN (SELECT id FROM permissions WHERE name IN ('admin.roles.view', 'admin.groups.view', 'admin.backup.view'))");
        $this->execute("DELETE FROM permissions WHERE name IN ('admin.roles.view', 'admin.groups.view', 'admin.backup.view')");
    }
}
