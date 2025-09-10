<?php
namespace TPT\Api\Controllers;

use TPT\Core\Database;
use TPT\Core\Auth;
use TPT\Core\Request;
use TPT\Core\Response;
use TPT\Core\Validator;
use TPT\Core\Logger;
use TPT\Core\RBAC;

/**
 * RBAC Controller
 * Manages roles, permissions, and user access control
 */
class RBACController
{
    private $db;
    private $auth;
    private $rbac;
    private $validator;
    private $logger;

    public function __construct($db, $auth)
    {
        $this->db = $db;
        $this->auth = $auth;
        $this->rbac = new RBAC($db);
        $this->validator = new Validator();
        $this->logger = new Logger();
    }

    /**
     * Initialize system roles and permissions
     */
    public function initialize(Request $request, $params)
    {
        if (!$this->auth->hasPermission($request->user['id'] ?? null, 'system.admin')) {
            return Response::forbidden('Insufficient permissions');
        }

        try {
            $this->rbac->initializeSystemRoles();
            return Response::success(['message' => 'System roles and permissions initialized successfully']);
        } catch (\Exception $e) {
            $this->logger->error('RBAC initialization error: ' . $e->getMessage());
            return Response::error('Failed to initialize RBAC system', 500);
        }
    }

    /**
     * Get all roles
     */
    public function getRoles(Request $request, $params)
    {
        if (!$this->auth->hasPermission($request->user['id'] ?? null, 'system.admin')) {
            return Response::forbidden('Insufficient permissions');
        }

        $includeSystem = $request->getQueryParam('include_system', 'true') === 'true';

        try {
            $roles = $this->rbac->getAllRoles($includeSystem);
            return Response::success(['roles' => $roles]);
        } catch (\Exception $e) {
            $this->logger->error('Get roles error: ' . $e->getMessage());
            return Response::error('Failed to retrieve roles', 500);
        }
    }

    /**
     * Get all permissions
     */
    public function getPermissions(Request $request, $params)
    {
        if (!$this->auth->hasPermission($request->user['id'] ?? null, 'system.admin')) {
            return Response::forbidden('Insufficient permissions');
        }

        try {
            $permissions = $this->rbac->getAllPermissions();
            return Response::success(['permissions' => $permissions]);
        } catch (\Exception $e) {
            $this->logger->error('Get permissions error: ' . $e->getMessage());
            return Response::error('Failed to retrieve permissions', 500);
        }
    }

    /**
     * Create custom role
     */
    public function createRole(Request $request, $params)
    {
        if (!$this->auth->hasPermission($request->user['id'] ?? null, 'system.admin')) {
            return Response::forbidden('Insufficient permissions');
        }

        $data = $request->getBody();

        // Validate input
        $validation = $request->validate([
            'name' => 'required|string|min:2|max:50|regex:/^[a-z_]+$/',
            'description' => 'required|string|max:255',
            'permission_ids' => 'array'
        ]);

        if (!$validation) {
            return Response::validationError($request->errors());
        }

        $name = $data['name'];
        $description = $data['description'];
        $permissionIds = $data['permission_ids'] ?? [];

        try {
            $roleId = $this->rbac->createCustomRole($name, $description, $permissionIds);

            if ($roleId) {
                $this->logger->info("Created custom role: {$name} by user {$request->user['id']}");
                return Response::success([
                    'role_id' => $roleId,
                    'message' => 'Role created successfully'
                ], 'Role created successfully', 201);
            } else {
                return Response::error('Failed to create role', 500);
            }
        } catch (\Exception $e) {
            $this->logger->error('Create role error: ' . $e->getMessage());
            return Response::error('Failed to create role', 500);
        }
    }

    /**
     * Update role permissions
     */
    public function updateRolePermissions(Request $request, $params)
    {
        if (!$this->auth->hasPermission($request->user['id'] ?? null, 'system.admin')) {
            return Response::forbidden('Insufficient permissions');
        }

        $roleId = $params[0] ?? null;
        if (!$roleId) {
            return Response::error('Role ID required', 400);
        }

        $data = $request->getBody();

        // Validate input
        $validation = $request->validate([
            'permission_ids' => 'required|array'
        ]);

        if (!$validation) {
            return Response::validationError($request->errors());
        }

        $permissionIds = $data['permission_ids'];

        try {
            $result = $this->rbac->updateRolePermissions($roleId, $permissionIds);

            if ($result) {
                $this->logger->info("Updated permissions for role {$roleId} by user {$request->user['id']}");
                return Response::success(['message' => 'Role permissions updated successfully']);
            } else {
                return Response::error('Failed to update role permissions', 500);
            }
        } catch (\Exception $e) {
            $this->logger->error('Update role permissions error: ' . $e->getMessage());
            return Response::error('Failed to update role permissions', 500);
        }
    }

    /**
     * Delete custom role
     */
    public function deleteRole(Request $request, $params)
    {
        if (!$this->auth->hasPermission($request->user['id'] ?? null, 'system.admin')) {
            return Response::forbidden('Insufficient permissions');
        }

        $roleId = $params[0] ?? null;
        if (!$roleId) {
            return Response::error('Role ID required', 400);
        }

        try {
            $result = $this->rbac->deleteCustomRole($roleId);

            if ($result) {
                $this->logger->info("Deleted role {$roleId} by user {$request->user['id']}");
                return Response::success(['message' => 'Role deleted successfully']);
            } else {
                return Response::error('Failed to delete role', 500);
            }
        } catch (\Exception $e) {
            $this->logger->error('Delete role error: ' . $e->getMessage());
            return Response::error($e->getMessage(), 400);
        }
    }

    /**
     * Get role details with permissions
     */
    public function getRole(Request $request, $params)
    {
        if (!$this->auth->hasPermission($request->user['id'] ?? null, 'system.admin')) {
            return Response::forbidden('Insufficient permissions');
        }

        $roleId = $params[0] ?? null;
        if (!$roleId) {
            return Response::error('Role ID required', 400);
        }

        try {
            $role = $this->db->fetchOne("SELECT * FROM roles WHERE id = ?", [$roleId]);
            if (!$role) {
                return Response::error('Role not found', 404);
            }

            $permissions = $this->rbac->getRolePermissions($roleId);

            return Response::success([
                'role' => $role,
                'permissions' => $permissions
            ]);
        } catch (\Exception $e) {
            $this->logger->error('Get role error: ' . $e->getMessage());
            return Response::error('Failed to retrieve role', 500);
        }
    }

    /**
     * Assign role to user
     */
    public function assignRoleToUser(Request $request, $params)
    {
        if (!$this->auth->hasPermission($request->user['id'] ?? null, 'users.manage')) {
            return Response::forbidden('Insufficient permissions');
        }

        $data = $request->getBody();

        // Validate input
        $validation = $request->validate([
            'user_id' => 'required',
            'role_id' => 'required'
        ]);

        if (!$validation) {
            return Response::validationError($request->errors());
        }

        $userId = $data['user_id'];
        $roleId = $data['role_id'];
        $assignedBy = $request->user['id'];

        try {
            $result = $this->rbac->assignRoleToUser($userId, $roleId, $assignedBy);

            if ($result) {
                $this->logger->info("Assigned role {$roleId} to user {$userId} by user {$assignedBy}");
                return Response::success(['message' => 'Role assigned successfully']);
            } else {
                return Response::error('Failed to assign role', 500);
            }
        } catch (\Exception $e) {
            $this->logger->error('Assign role error: ' . $e->getMessage());
            return Response::error('Failed to assign role', 500);
        }
    }

    /**
     * Remove role from user
     */
    public function removeRoleFromUser(Request $request, $params)
    {
        if (!$this->auth->hasPermission($request->user['id'] ?? null, 'users.manage')) {
            return Response::forbidden('Insufficient permissions');
        }

        $data = $request->getBody();

        // Validate input
        $validation = $request->validate([
            'user_id' => 'required',
            'role_id' => 'required'
        ]);

        if (!$validation) {
            return Response::validationError($request->errors());
        }

        $userId = $data['user_id'];
        $roleId = $data['role_id'];

        try {
            $result = $this->rbac->removeRoleFromUser($userId, $roleId);

            if ($result) {
                $this->logger->info("Removed role {$roleId} from user {$userId} by user {$request->user['id']}");
                return Response::success(['message' => 'Role removed successfully']);
            } else {
                return Response::error('Failed to remove role', 500);
            }
        } catch (\Exception $e) {
            $this->logger->error('Remove role error: ' . $e->getMessage());
            return Response::error('Failed to remove role', 500);
        }
    }

    /**
     * Get user roles and permissions
     */
    public function getUserAccess(Request $request, $params)
    {
        $userId = $params[0] ?? null;
        if (!$userId) {
            return Response::error('User ID required', 400);
        }

        // Check if requesting user can view this user's access
        $requestingUserId = $request->user['id'] ?? null;
        if ($requestingUserId !== $userId &&
            !$this->auth->hasPermission($requestingUserId, 'users.view')) {
            return Response::forbidden('Insufficient permissions');
        }

        try {
            $roles = $this->rbac->getUserRoles($userId);
            $permissions = $this->rbac->getUserPermissions($userId);

            return Response::success([
                'user_id' => $userId,
                'roles' => $roles,
                'permissions' => $permissions
            ]);
        } catch (\Exception $e) {
            $this->logger->error('Get user access error: ' . $e->getMessage());
            return Response::error('Failed to retrieve user access', 500);
        }
    }

    /**
     * Get users by role
     */
    public function getUsersByRole(Request $request, $params)
    {
        if (!$this->auth->hasPermission($request->user['id'] ?? null, 'users.view')) {
            return Response::forbidden('Insufficient permissions');
        }

        $roleName = $params[0] ?? null;
        if (!$roleName) {
            return Response::error('Role name required', 400);
        }

        $page = (int) ($request->getQueryParam('page') ?? 1);
        $limit = (int) ($request->getQueryParam('limit') ?? 50);

        try {
            $result = $this->rbac->getUsersByRole($roleName, $page, $limit);
            return Response::success($result);
        } catch (\Exception $e) {
            $this->logger->error('Get users by role error: ' . $e->getMessage());
            return Response::error('Failed to retrieve users', 500);
        }
    }

    /**
     * Bulk assign role to users
     */
    public function bulkAssignRole(Request $request, $params)
    {
        if (!$this->auth->hasPermission($request->user['id'] ?? null, 'users.manage')) {
            return Response::forbidden('Insufficient permissions');
        }

        $data = $request->getBody();

        // Validate input
        $validation = $request->validate([
            'user_ids' => 'required|array',
            'role_id' => 'required'
        ]);

        if (!$validation) {
            return Response::validationError($request->errors());
        }

        $userIds = $data['user_ids'];
        $roleId = $data['role_id'];
        $assignedBy = $request->user['id'];

        try {
            $assigned = $this->rbac->bulkAssignRole($userIds, $roleId, $assignedBy);

            if ($assigned !== false) {
                $this->logger->info("Bulk assigned role {$roleId} to {$assigned} users by user {$assignedBy}");
                return Response::success([
                    'assigned_count' => $assigned,
                    'message' => "Successfully assigned role to {$assigned} users"
                ]);
            } else {
                return Response::error('Failed to bulk assign role', 500);
            }
        } catch (\Exception $e) {
            $this->logger->error('Bulk assign role error: ' . $e->getMessage());
            return Response::error('Failed to bulk assign role', 500);
        }
    }

    /**
     * Check user permission
     */
    public function checkPermission(Request $request, $params)
    {
        $userId = $request->user['id'] ?? null;
        $permission = $request->getQueryParam('permission');

        if (!$permission) {
            return Response::error('Permission parameter required', 400);
        }

        try {
            $hasPermission = $this->rbac->hasPermission($userId, $permission);
            return Response::success([
                'user_id' => $userId,
                'permission' => $permission,
                'has_permission' => $hasPermission
            ]);
        } catch (\Exception $e) {
            $this->logger->error('Check permission error: ' . $e->getMessage());
            return Response::error('Failed to check permission', 500);
        }
    }

    /**
     * Check user role
     */
    public function checkRole(Request $request, $params)
    {
        $userId = $request->user['id'] ?? null;
        $role = $request->getQueryParam('role');

        if (!$role) {
            return Response::error('Role parameter required', 400);
        }

        try {
            $hasRole = $this->rbac->hasRole($userId, $role);
            return Response::success([
                'user_id' => $userId,
                'role' => $role,
                'has_role' => $hasRole
            ]);
        } catch (\Exception $e) {
            $this->logger->error('Check role error: ' . $e->getMessage());
            return Response::error('Failed to check role', 500);
        }
    }
}
?>
