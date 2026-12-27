<?php
namespace TPT\Core;

/**
 * Role-Based Access Control (RBAC) System
 * Manages roles, permissions, and user access control
 */
class RBAC
{
    private $db;
    private $logger;

    // System roles
    const ROLE_SUPER_ADMIN = 'super_admin';
    const ROLE_ADMIN = 'admin';
    const ROLE_MANAGER = 'manager';
    const ROLE_SUPPORT_AGENT = 'support_agent';
    const ROLE_DRIVER = 'driver';
    const ROLE_USER = 'user';
    const ROLE_GUEST = 'guest';

    // Permission categories
    const PERM_USERS = 'users';
    const PERM_TRIPS = 'trips';
    const PERM_PAYMENTS = 'payments';
    const PERM_PROVIDERS = 'providers';
    const PERM_SYSTEM = 'system';
    const PERM_REPORTS = 'reports';

    // Permission actions
    const ACTION_VIEW = 'view';
    const ACTION_CREATE = 'create';
    const ACTION_UPDATE = 'update';
    const ACTION_DELETE = 'delete';
    const ACTION_MANAGE = 'manage';

    public function __construct($db)
    {
        $this->db = $db;
        $this->logger = new Logger();
    }

    /**
     * Initialize default roles and permissions
     */
    public function initializeSystemRoles()
    {
        $this->logger->info('Initializing system roles and permissions...');

        try {
            $this->db->beginTransaction();

            // Create default roles
            $roles = [
                [self::ROLE_SUPER_ADMIN, 'Super Administrator', true],
                [self::ROLE_ADMIN, 'Administrator', true],
                [self::ROLE_MANAGER, 'Manager', true],
                [self::ROLE_SUPPORT_AGENT, 'Support Agent', true],
                [self::ROLE_DRIVER, 'Driver', true],
                [self::ROLE_USER, 'User', true],
                [self::ROLE_GUEST, 'Guest', true]
            ];

            foreach ($roles as $role) {
                $this->createRole($role[0], $role[1], $role[2]);
            }

            // Create permissions
            $permissions = $this->getDefaultPermissions();
            foreach ($permissions as $permission) {
                $this->createPermission(
                    $permission['name'],
                    $permission['description'],
                    $permission['resource'],
                    $permission['action']
                );
            }

            // Assign permissions to roles
            $this->assignDefaultPermissions();

            $this->db->commit();
            $this->logger->info('System roles and permissions initialized successfully');

        } catch (\Exception $e) {
            $this->db->rollback();
            $this->logger->error('Failed to initialize system roles: ' . $e->getMessage());
            throw $e;
        }
    }

    /**
     * Create a new role
     */
    public function createRole($name, $description, $isSystemRole = false)
    {
        $existing = $this->db->fetchOne("SELECT id FROM roles WHERE name = ?", [$name]);
        if ($existing) {
            return $existing['id'];
        }

        return $this->db->insert('roles', [
            'name' => $name,
            'description' => $description,
            'is_system_role' => $isSystemRole
        ]);
    }

    /**
     * Create a new permission
     */
    public function createPermission($name, $description, $resource, $action)
    {
        $existing = $this->db->fetchOne("SELECT id FROM permissions WHERE name = ?", [$name]);
        if ($existing) {
            return $existing['id'];
        }

        return $this->db->insert('permissions', [
            'name' => $name,
            'description' => $description,
            'resource' => $resource,
            'action' => $action
        ]);
    }

    /**
     * Assign permission to role
     */
    public function assignPermissionToRole($roleId, $permissionId)
    {
        $existing = $this->db->fetchOne(
            "SELECT id FROM role_permissions WHERE role_id = ? AND permission_id = ?",
            [$roleId, $permissionId]
        );

        if ($existing) {
            return $existing['id'];
        }

        return $this->db->insert('role_permissions', [
            'role_id' => $roleId,
            'permission_id' => $permissionId
        ]);
    }

    /**
     * Assign role to user
     */
    public function assignRoleToUser($userId, $roleId, $assignedBy = null)
    {
        $existing = $this->db->fetchOne(
            "SELECT id FROM user_roles WHERE user_id = ? AND role_id = ?",
            [$userId, $roleId]
        );

        if ($existing) {
            return $existing['id'];
        }

        return $this->db->insert('user_roles', [
            'user_id' => $userId,
            'role_id' => $roleId,
            'assigned_by' => $assignedBy
        ]);
    }

    /**
     * Remove role from user
     */
    public function removeRoleFromUser($userId, $roleId)
    {
        return $this->db->execute(
            "DELETE FROM user_roles WHERE user_id = ? AND role_id = ?",
            [$userId, $roleId]
        );
    }

    /**
     * Check if user has permission. This is the single implementation: Auth,
     * AuthMiddleware and User delegate here. Callers pass the user id.
     */
    public function hasPermission($userId, $permission)
    {
        if ($userId === null || $userId === '') {
            return false; // unauthenticated: deny
        }

        // Check if user is super admin (has all permissions)
        if ($this->hasRole($userId, self::ROLE_SUPER_ADMIN)) {
            return true;
        }

        $result = $this->db->fetchOne("
            SELECT COUNT(*) as count FROM user_roles ur
            JOIN role_permissions rp ON ur.role_id = rp.role_id
            JOIN permissions p ON rp.permission_id = p.id
            WHERE ur.user_id = ? AND p.name = ?
        ", [$userId, $permission]);

        return $result['count'] > 0;
    }

    /**
     * Check if user has role
     */
    public function hasRole($userId, $roleName)
    {
        $result = $this->db->fetchOne("
            SELECT COUNT(*) as count FROM user_roles ur
            JOIN roles r ON ur.role_id = r.id
            WHERE ur.user_id = ? AND r.name = ?
        ", [$userId, $roleName]);

        return $result['count'] > 0;
    }

    /**
     * Get user roles
     */
    public function getUserRoles($userId)
    {
        return $this->db->fetchAll("
            SELECT r.id, r.name, r.description FROM user_roles ur
            JOIN roles r ON ur.role_id = r.id
            WHERE ur.user_id = ?
            ORDER BY r.name
        ", [$userId]);
    }

    /**
     * Get user permissions
     */
    public function getUserPermissions($userId)
    {
        return $this->db->fetchAll("
            SELECT DISTINCT p.name, p.description, p.resource, p.action
            FROM user_roles ur
            JOIN role_permissions rp ON ur.role_id = rp.role_id
            JOIN permissions p ON rp.permission_id = p.id
            WHERE ur.user_id = ?
            ORDER BY p.resource, p.action
        ", [$userId]);
    }

    /**
     * Get all roles
     */
    public function getAllRoles($includeSystemRoles = true)
    {
        $where = $includeSystemRoles ? '' : 'WHERE is_system_role = false';
        return $this->db->fetchAll("
            SELECT * FROM roles {$where}
            ORDER BY name
        ");
    }

    /**
     * Get all permissions
     */
    public function getAllPermissions()
    {
        return $this->db->fetchAll("
            SELECT * FROM permissions
            ORDER BY resource, action
        ");
    }

    /**
     * Get role permissions
     */
    public function getRolePermissions($roleId)
    {
        return $this->db->fetchAll("
            SELECT p.* FROM role_permissions rp
            JOIN permissions p ON rp.permission_id = p.id
            WHERE rp.role_id = ?
            ORDER BY p.resource, p.action
        ", [$roleId]);
    }

    /**
     * Update role permissions
     */
    public function updateRolePermissions($roleId, $permissionIds)
    {
        try {
            $this->db->beginTransaction();

            // Remove existing permissions
            $this->db->execute("DELETE FROM role_permissions WHERE role_id = ?", [$roleId]);

            // Add new permissions
            foreach ($permissionIds as $permissionId) {
                $this->assignPermissionToRole($roleId, $permissionId);
            }

            $this->db->commit();
            $this->logger->info("Updated permissions for role {$roleId}");

            return true;
        } catch (\Exception $e) {
            $this->db->rollback();
            $this->logger->error('Failed to update role permissions: ' . $e->getMessage());
            return false;
        }
    }

    /**
     * Create custom role
     */
    public function createCustomRole($name, $description, $permissionIds = [])
    {
        try {
            $this->db->beginTransaction();

            $roleId = $this->createRole($name, $description, false);

            if (!empty($permissionIds)) {
                foreach ($permissionIds as $permissionId) {
                    $this->assignPermissionToRole($roleId, $permissionId);
                }
            }

            $this->db->commit();
            $this->logger->info("Created custom role: {$name}");

            return $roleId;
        } catch (\Exception $e) {
            $this->db->rollback();
            $this->logger->error('Failed to create custom role: ' . $e->getMessage());
            return false;
        }
    }

    /**
     * Delete custom role
     */
    public function deleteCustomRole($roleId)
    {
        // Check if it's a system role
        $role = $this->db->fetchOne("SELECT is_system_role FROM roles WHERE id = ?", [$roleId]);
        if (!$role || $role['is_system_role']) {
            throw new \Exception('Cannot delete system role');
        }

        try {
            $this->db->beginTransaction();

            // Remove all user assignments
            $this->db->execute("DELETE FROM user_roles WHERE role_id = ?", [$roleId]);

            // Remove all permission assignments
            $this->db->execute("DELETE FROM role_permissions WHERE role_id = ?", [$roleId]);

            // Delete the role
            $this->db->execute("DELETE FROM roles WHERE id = ?", [$roleId]);

            $this->db->commit();
            $this->logger->info("Deleted custom role {$roleId}");

            return true;
        } catch (\Exception $e) {
            $this->db->rollback();
            $this->logger->error('Failed to delete custom role: ' . $e->getMessage());
            return false;
        }
    }

    /**
     * Get users by role
     */
    public function getUsersByRole($roleName, $page = 1, $limit = 50)
    {
        $offset = ($page - 1) * $limit;

        $users = $this->db->fetchAll("
            SELECT u.id, u.email, u.first_name, u.last_name, u.is_active,
                   ur.assigned_at, ur.assigned_by
            FROM users u
            JOIN user_roles ur ON u.id = ur.user_id
            JOIN roles r ON ur.role_id = r.id
            WHERE r.name = ?
            ORDER BY u.created_at DESC
            LIMIT ? OFFSET ?
        ", [$roleName, $limit, $offset]);

        $total = $this->db->fetchValue("
            SELECT COUNT(*) FROM users u
            JOIN user_roles ur ON u.id = ur.user_id
            JOIN roles r ON ur.role_id = r.id
            WHERE r.name = ?
        ", [$roleName]);

        return [
            'users' => $users,
            'total' => $total,
            'page' => $page,
            'limit' => $limit,
            'pages' => ceil($total / $limit)
        ];
    }

    /**
     * Bulk assign role to users
     */
    public function bulkAssignRole($userIds, $roleId, $assignedBy = null)
    {
        try {
            $this->db->beginTransaction();

            $assigned = 0;
            foreach ($userIds as $userId) {
                // Skip if user already has this role
                $existing = $this->db->fetchOne(
                    "SELECT id FROM user_roles WHERE user_id = ? AND role_id = ?",
                    [$userId, $roleId]
                );

                if (!$existing) {
                    $this->db->insert('user_roles', [
                        'user_id' => $userId,
                        'role_id' => $roleId,
                        'assigned_by' => $assignedBy
                    ]);
                    $assigned++;
                }
            }

            $this->db->commit();
            $this->logger->info("Bulk assigned role {$roleId} to {$assigned} users");

            return $assigned;
        } catch (\Exception $e) {
            $this->db->rollback();
            $this->logger->error('Failed to bulk assign role: ' . $e->getMessage());
            return false;
        }
    }

    /**
     * Get default permissions
     */
    private function getDefaultPermissions()
    {
        return [
            // User permissions
            ['name' => 'users.view', 'description' => 'View users', 'resource' => self::PERM_USERS, 'action' => self::ACTION_VIEW],
            ['name' => 'users.create', 'description' => 'Create users', 'resource' => self::PERM_USERS, 'action' => self::ACTION_CREATE],
            ['name' => 'users.update', 'description' => 'Update users', 'resource' => self::PERM_USERS, 'action' => self::ACTION_UPDATE],
            ['name' => 'users.delete', 'description' => 'Delete users', 'resource' => self::PERM_USERS, 'action' => self::ACTION_DELETE],
            ['name' => 'users.manage', 'description' => 'Manage users', 'resource' => self::PERM_USERS, 'action' => self::ACTION_MANAGE],

            // Trip permissions
            ['name' => 'trips.view', 'description' => 'View trips', 'resource' => self::PERM_TRIPS, 'action' => self::ACTION_VIEW],
            ['name' => 'trips.create', 'description' => 'Create trips', 'resource' => self::PERM_TRIPS, 'action' => self::ACTION_CREATE],
            ['name' => 'trips.update', 'description' => 'Update trips', 'resource' => self::PERM_TRIPS, 'action' => self::ACTION_UPDATE],
            ['name' => 'trips.delete', 'description' => 'Delete trips', 'resource' => self::PERM_TRIPS, 'action' => self::ACTION_DELETE],
            ['name' => 'trips.manage', 'description' => 'Manage trips', 'resource' => self::PERM_TRIPS, 'action' => self::ACTION_MANAGE],

            // Payment permissions
            ['name' => 'payments.view', 'description' => 'View payments', 'resource' => self::PERM_PAYMENTS, 'action' => self::ACTION_VIEW],
            ['name' => 'payments.create', 'description' => 'Create payments', 'resource' => self::PERM_PAYMENTS, 'action' => self::ACTION_CREATE],
            ['name' => 'payments.update', 'description' => 'Update payments', 'resource' => self::PERM_PAYMENTS, 'action' => self::ACTION_UPDATE],
            ['name' => 'payments.delete', 'description' => 'Delete payments', 'resource' => self::PERM_PAYMENTS, 'action' => self::ACTION_DELETE],
            ['name' => 'payments.manage', 'description' => 'Manage payments', 'resource' => self::PERM_PAYMENTS, 'action' => self::ACTION_MANAGE],
            ['name' => 'payments.reconcile', 'description' => 'Reconcile payments', 'resource' => self::PERM_PAYMENTS, 'action' => 'reconcile'],

            // Provider permissions
            ['name' => 'providers.view', 'description' => 'View providers', 'resource' => self::PERM_PROVIDERS, 'action' => self::ACTION_VIEW],
            ['name' => 'providers.create', 'description' => 'Create providers', 'resource' => self::PERM_PROVIDERS, 'action' => self::ACTION_CREATE],
            ['name' => 'providers.update', 'description' => 'Update providers', 'resource' => self::PERM_PROVIDERS, 'action' => self::ACTION_UPDATE],
            ['name' => 'providers.delete', 'description' => 'Delete providers', 'resource' => self::PERM_PROVIDERS, 'action' => self::ACTION_DELETE],
            ['name' => 'providers.manage', 'description' => 'Manage providers', 'resource' => self::PERM_PROVIDERS, 'action' => self::ACTION_MANAGE],

            // System permissions
            ['name' => 'system.view', 'description' => 'View system', 'resource' => self::PERM_SYSTEM, 'action' => self::ACTION_VIEW],
            ['name' => 'system.config', 'description' => 'System configuration', 'resource' => self::PERM_SYSTEM, 'action' => 'config'],
            ['name' => 'system.admin', 'description' => 'System administration', 'resource' => self::PERM_SYSTEM, 'action' => 'admin'],

            // Report permissions
            ['name' => 'reports.view', 'description' => 'View reports', 'resource' => self::PERM_REPORTS, 'action' => self::ACTION_VIEW],
            ['name' => 'reports.create', 'description' => 'Create reports', 'resource' => self::PERM_REPORTS, 'action' => self::ACTION_CREATE],
            ['name' => 'reports.manage', 'description' => 'Manage reports', 'resource' => self::PERM_REPORTS, 'action' => self::ACTION_MANAGE],

            // Group permissions
            ['name' => 'groups.view', 'description' => 'View groups', 'resource' => 'groups', 'action' => 'view'],
            ['name' => 'groups.create', 'description' => 'Create groups', 'resource' => 'groups', 'action' => 'create'],
            ['name' => 'groups.update', 'description' => 'Update groups', 'resource' => 'groups', 'action' => 'update'],
            ['name' => 'groups.delete', 'description' => 'Delete groups', 'resource' => 'groups', 'action' => 'delete'],
            ['name' => 'groups.manage', 'description' => 'Manage groups', 'resource' => 'groups', 'action' => 'manage'],
            ['name' => 'groups.invite', 'description' => 'Invite members to groups', 'resource' => 'groups', 'action' => 'invite'],
            ['name' => 'groups.members.manage', 'description' => 'Manage group members', 'resource' => 'groups', 'action' => 'members.manage'],
            ['name' => 'groups.balance.view', 'description' => 'View group balance', 'resource' => 'groups', 'action' => 'balance.view'],
            ['name' => 'groups.balance.manage', 'description' => 'Manage group balance', 'resource' => 'groups', 'action' => 'balance.manage'],
            ['name' => 'groups.analytics.view', 'description' => 'View group analytics', 'resource' => 'groups', 'action' => 'analytics.view'],

            // Admin dashboard permissions
            ['name' => 'admin.dashboard.view', 'description' => 'View admin dashboard', 'resource' => 'admin', 'action' => 'dashboard.view'],
            ['name' => 'admin.audit.view', 'description' => 'View audit logs', 'resource' => 'admin', 'action' => 'audit.view'],
            ['name' => 'admin.users.bulk', 'description' => 'Bulk user operations', 'resource' => 'admin', 'action' => 'users.bulk'],
            ['name' => 'admin.fares.view', 'description' => 'View fare schemes', 'resource' => 'admin', 'action' => 'fares.view'],
            ['name' => 'admin.config.view', 'description' => 'View system config', 'resource' => 'admin', 'action' => 'config.view'],
            ['name' => 'admin.config.update', 'description' => 'Update system config', 'resource' => 'admin', 'action' => 'config.update'],

            // Support permissions
            ['name' => 'support.tickets.view', 'description' => 'View support tickets', 'resource' => 'support', 'action' => 'tickets.view'],
            ['name' => 'support.tickets.create', 'description' => 'Create support tickets', 'resource' => 'support', 'action' => 'tickets.create'],
            ['name' => 'support.tickets.update', 'description' => 'Update support tickets', 'resource' => 'support', 'action' => 'tickets.update'],
            ['name' => 'support.tickets.assign', 'description' => 'Assign support tickets', 'resource' => 'support', 'action' => 'tickets.assign'],
            ['name' => 'support.tickets.close', 'description' => 'Close support tickets', 'resource' => 'support', 'action' => 'tickets.close'],
            ['name' => 'support.tickets.manage', 'description' => 'Manage support tickets', 'resource' => 'support', 'action' => 'tickets.manage'],
            ['name' => 'support.categories.view', 'description' => 'View support categories', 'resource' => 'support', 'action' => 'categories.view'],
            ['name' => 'support.categories.manage', 'description' => 'Manage support categories', 'resource' => 'support', 'action' => 'categories.manage'],
            ['name' => 'support.analytics.view', 'description' => 'View support analytics', 'resource' => 'support', 'action' => 'analytics.view'],
            ['name' => 'support.kb.view', 'description' => 'View knowledge base', 'resource' => 'support', 'action' => 'kb.view'],
            ['name' => 'support.kb.manage', 'description' => 'Manage knowledge base', 'resource' => 'support', 'action' => 'kb.manage'],
            ['name' => 'support.templates.view', 'description' => 'View support templates', 'resource' => 'support', 'action' => 'templates.view'],
            ['name' => 'support.templates.manage', 'description' => 'Manage support templates', 'resource' => 'support', 'action' => 'templates.manage'],
            ['name' => 'support.agents.view', 'description' => 'View support agents', 'resource' => 'support', 'action' => 'agents.view'],
            ['name' => 'support.agents.manage', 'description' => 'Manage support agents', 'resource' => 'support', 'action' => 'agents.manage'],
            ['name' => 'support.settings.view', 'description' => 'View support settings', 'resource' => 'support', 'action' => 'settings.view'],
            ['name' => 'support.settings.manage', 'description' => 'Manage support settings', 'resource' => 'support', 'action' => 'settings.manage'],
        ];
    }

    /**
     * Assign default permissions to roles
     */
    private function assignDefaultPermissions()
    {
        $rolePermissions = [
            self::ROLE_SUPER_ADMIN => [
                'users.*', 'trips.*', 'payments.*', 'providers.*', 'system.*', 'reports.*', 'groups.*', 'admin.*'
            ],
            self::ROLE_ADMIN => [
                'users.view', 'users.create', 'users.update', 'users.manage',
                'trips.view', 'trips.update', 'trips.manage',
                'payments.view', 'payments.update', 'payments.manage', 'payments.reconcile',
                'providers.view', 'providers.update', 'providers.manage',
                'reports.view', 'reports.create', 'reports.manage',
                'groups.view', 'groups.create', 'groups.update', 'groups.manage', 'groups.invite',
                'groups.members.manage', 'groups.balance.view', 'groups.balance.manage', 'groups.analytics.view',
                'admin.dashboard.view', 'admin.audit.view', 'admin.users.bulk',
                'admin.fares.view', 'admin.config.view', 'admin.config.update'
            ],
            self::ROLE_MANAGER => [
                'users.view', 'users.update',
                'trips.view', 'trips.update',
                'payments.view', 'payments.reconcile',
                'providers.view',
                'reports.view',
                'groups.view', 'groups.create', 'groups.invite', 'groups.members.manage',
                'groups.balance.view', 'groups.analytics.view'
            ],
            self::ROLE_DRIVER => [
                'trips.view', 'trips.create', 'trips.update'
            ],
            self::ROLE_SUPPORT_AGENT => [
                'users.view',
                'trips.view',
                'payments.view',
                'support.tickets.view', 'support.tickets.update', 'support.tickets.assign', 'support.tickets.close',
                'support.categories.view', 'support.analytics.view', 'support.kb.view', 'support.templates.view',
                'support.agents.view', 'support.settings.view'
            ],
            self::ROLE_USER => [
                'users.view', 'users.update',
                'trips.view', 'trips.create', 'trips.update',
                'payments.view', 'payments.create', 'payments.update',
                'groups.view', 'groups.create', 'groups.invite', 'groups.balance.view',
                'support.tickets.create' // Users can create their own tickets
            ]
        ];

        foreach ($rolePermissions as $roleName => $permissions) {
            $role = $this->db->fetchOne("SELECT id FROM roles WHERE name = ?", [$roleName]);
            if (!$role) continue;

            foreach ($permissions as $permission) {
                if (str_ends_with($permission, '.*')) {
                    // Assign all permissions for this resource
                    $resource = str_replace('.*', '', $permission);
                    $perms = $this->db->fetchAll(
                        "SELECT id FROM permissions WHERE resource = ?",
                        [$resource]
                    );
                } else {
                    $perms = $this->db->fetchAll(
                        "SELECT id FROM permissions WHERE name = ?",
                        [$permission]
                    );
                }

                foreach ($perms as $perm) {
                    $this->assignPermissionToRole($role['id'], $perm['id']);
                }
            }
        }
    }
}
?>
