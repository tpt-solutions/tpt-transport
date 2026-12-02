<?php

use TPT\Core\Database;

/**
 * Permissions the controllers check (Core\Auth::hasPermission) that no migration creates.
 * With them missing, nobody could create a group and nobody could reconcile cash payments.
 *
 * Grants (a decision, recorded in todo.md):
 * - passenger, family_admin, corporate_admin: all groups.* (family and company groups are a
 *   passenger feature; each controller action still checks membership role), payments.create
 * - admin: every permission in this migration
 *
 * Re-running is safe: permissions and grants are inserted only when missing.
 */
class SeedMissingPermissions
{
    /** [name, resource, action] */
    private const PERMISSIONS = [
        ['groups.create', 'groups', 'create'],
        ['groups.view', 'groups', 'view'],
        ['groups.update', 'groups', 'update'],
        ['groups.delete', 'groups', 'delete'],
        ['groups.invite', 'groups', 'invite'],
        ['groups.manage', 'groups', 'manage'],
        ['groups.members.manage', 'groups', 'members.manage'],
        ['groups.balance.view', 'groups', 'balance.view'],
        ['groups.balance.manage', 'groups', 'balance.manage'],
        ['groups.analytics.view', 'groups', 'analytics.view'],
        ['payments.create', 'payments', 'create'],
        ['payments.update', 'payments', 'update'],
        ['payments.delete', 'payments', 'delete'],
        ['payments.manage', 'payments', 'manage'],
        ['payments.reconcile', 'payments', 'reconcile'],
        ['admin.access', 'admin', 'access'],
        ['admin.dashboard.view', 'admin', 'dashboard.view'],
        ['admin.users.view', 'admin', 'users.view'],
        ['admin.users.update', 'admin', 'users.update'],
        ['admin.users.bulk', 'admin', 'users.bulk'],
        ['admin.trips.view', 'admin', 'trips.view'],
        ['admin.payments.view', 'admin', 'payments.view'],
        ['admin.payments.reconcile', 'admin', 'payments.reconcile'],
        ['admin.providers.view', 'admin', 'providers.view'],
        ['admin.providers.update', 'admin', 'providers.update'],
        ['admin.fares.view', 'admin', 'fares.view'],
        ['admin.config.view', 'admin', 'config.view'],
        ['admin.config.update', 'admin', 'config.update'],
        ['admin.audit.view', 'admin', 'audit.view'],
        ['admin.gdpr', 'admin', 'gdpr'],
        ['admin.privacy', 'admin', 'privacy'],
        ['admin.qr_codes', 'admin', 'qr_codes'],
        ['admin.device.view_stats', 'admin', 'device.view_stats'],
        ['admin.device.configure', 'admin', 'device.configure'],
    ];

    private const PASSENGER_GROUPS = [
        'groups.create', 'groups.view', 'groups.update', 'groups.invite', 'groups.members.manage',
        'groups.balance.view', 'groups.balance.manage', 'groups.analytics.view', 'groups.delete',
        'payments.create',
    ];

    private function execute($sql, $params = [])
    {
        return Database::getInstance()->execute($sql, $params);
    }

    public function up()
    {
        foreach (self::PERMISSIONS as [$name, $resource, $action]) {
            $this->execute("
                INSERT INTO permissions (name, description, resource, action)
                SELECT ?, ?, ?, ?
                WHERE NOT EXISTS (SELECT 1 FROM permissions WHERE name = ?)
            ", [$name, $name, $resource, $action, $name]);
        }

        // Admin: every permission this migration creates
        $this->grant('admin', array_column(self::PERMISSIONS, 0));

        // Members of groups, and users who pay
        foreach (['passenger', 'family_admin', 'corporate_admin'] as $role) {
            $this->grant($role, self::PASSENGER_GROUPS);
        }
    }

    public function down()
    {
        $names = array_column(self::PERMISSIONS, 0);
        $placeholders = implode(',', array_fill(0, count($names), '?'));
        $this->execute("
            DELETE FROM role_permissions WHERE permission_id IN (
                SELECT id FROM permissions WHERE name IN ({$placeholders})
            )
        ", $names);
        $this->execute("DELETE FROM permissions WHERE name IN ({$placeholders})", $names);
    }

    /** Grant each named permission to a role, skipping existing grants and unknown roles */
    private function grant(string $roleName, array $permissionNames): void
    {
        foreach ($permissionNames as $permission) {
            $this->execute("
                INSERT INTO role_permissions (role_id, permission_id)
                SELECT r.id, p.id
                FROM roles r, permissions p
                WHERE r.name = ? AND p.name = ?
                  AND NOT EXISTS (
                      SELECT 1 FROM role_permissions rp WHERE rp.role_id = r.id AND rp.permission_id = p.id
                  )
            ", [$roleName, $permission]);
        }
    }
}
