<?php
namespace TPT\Core\Middleware;

use TPT\Core\Request;
use TPT\Core\Response;
use TPT\Core\Database;
use TPT\Core\RBAC;
use TPT\Core\Audit\AuditLogger;

/**
 * Advanced Permission Middleware
 * Comprehensive RBAC permission validation with attribute-based access control
 */
class PermissionMiddleware
{
    private $db;
    private $rbac;
    private $auditLogger;
    private $cache = [];
    private $config;

    public function __construct()
    {
        $this->db = Database::getInstance();
        $this->rbac = new RBAC($this->db);
        $this->auditLogger = new AuditLogger();

        $this->config = [
            'cache_enabled' => true,
            'cache_ttl' => 300, // 5 minutes
            'audit_denials' => true,
            'strict_mode' => false, // Deny access if any check fails
            'enable_abac' => true, // Attribute-based access control
            'resource_ownership_check' => true,
            'group_permissions_enabled' => true,
            'hierarchical_permissions' => true
        ];
    }

    /**
     * Handle permission validation middleware
     */
    public function handle(Request $request, callable $next, $permission = null, $resourceId = null)
    {
        $user = $request->user ?? null;

        if (!$user) {
            return Response::unauthorized('Authentication required');
        }

        // If no permission required, allow access
        if (!$permission) {
            return $next($request);
        }

        // Parse permission if it's a complex permission string
        $parsedPermission = $this->parsePermissionString($permission);

        // Check permission with context
        $context = $this->buildPermissionContext($request, $user, $resourceId);
        $accessResult = $this->checkPermission($user['id'], $parsedPermission, $context);

        if (!$accessResult['granted']) {
            // Log permission denial
            if ($this->config['audit_denials']) {
                $this->auditLogger->log('permission_denied', 'security', [
                    'user_id' => $user['id'],
                    'resource_type' => $parsedPermission['resource'],
                    'resource_id' => $resourceId,
                    'action' => $parsedPermission['action'],
                    'reason' => $accessResult['reason'],
                    'context' => $context,
                    'ip_address' => $request->getClientIp(),
                    'user_agent' => $request->getHeader('User-Agent')
                ]);
            }

            return Response::forbidden($accessResult['message'] ?? 'Insufficient permissions');
        }

        // Add permission context to request for downstream use
        $request->permission_context = [
            'permission' => $parsedPermission,
            'granted' => true,
            'context' => $context,
            'resource_id' => $resourceId
        ];

        return $next($request);
    }

    /**
     * Check permission with advanced logic
     */
    private function checkPermission($userId, $permission, $context)
    {
        // Check cache first
        $cacheKey = $this->getCacheKey($userId, $permission, $context);
        if ($this->config['cache_enabled'] && isset($this->cache[$cacheKey])) {
            return $this->cache[$cacheKey];
        }

        $result = [
            'granted' => false,
            'reason' => 'permission_denied',
            'message' => 'Access denied'
        ];

        try {
            // 1. Check direct permission
            if ($this->rbac->hasPermission($userId, $permission['full'])) {
                $result['granted'] = true;
                $result['reason'] = 'direct_permission';
            }

            // 2. Check wildcard permissions (e.g., users.* for users.view)
            if (!$result['granted'] && $this->checkWildcardPermission($userId, $permission)) {
                $result['granted'] = true;
                $result['reason'] = 'wildcard_permission';
            }

            // 3. Check hierarchical permissions
            if (!$result['granted'] && $this->config['hierarchical_permissions']) {
                if ($this->checkHierarchicalPermission($userId, $permission)) {
                    $result['granted'] = true;
                    $result['reason'] = 'hierarchical_permission';
                }
            }

            // 4. Check resource ownership
            if (!$result['granted'] && $this->config['resource_ownership_check']) {
                if ($this->checkResourceOwnership($userId, $permission, $context)) {
                    $result['granted'] = true;
                    $result['reason'] = 'resource_ownership';
                }
            }

            // 5. Check group-based permissions
            if (!$result['granted'] && $this->config['group_permissions_enabled']) {
                if ($this->checkGroupPermission($userId, $permission, $context)) {
                    $result['granted'] = true;
                    $result['reason'] = 'group_permission';
                }
            }

            // 6. Check attribute-based access control
            if (!$result['granted'] && $this->config['enable_abac']) {
                if ($this->checkAttributeBasedAccess($userId, $permission, $context)) {
                    $result['granted'] = true;
                    $result['reason'] = 'attribute_based_access';
                }
            }

            // 7. Check role-based access for specific resources
            if (!$result['granted']) {
                if ($this->checkRoleBasedResourceAccess($userId, $permission, $context)) {
                    $result['granted'] = true;
                    $result['reason'] = 'role_based_resource_access';
                }
            }

        } catch (\Exception $e) {
            $result['granted'] = false;
            $result['reason'] = 'permission_check_error';
            $result['message'] = 'Permission validation error';

            $this->auditLogger->log('permission_check_error', 'system', [
                'user_id' => $userId,
                'permission' => $permission,
                'error' => $e->getMessage(),
                'context' => $context
            ]);
        }

        // Cache the result
        if ($this->config['cache_enabled']) {
            $this->cache[$cacheKey] = $result;
        }

        return $result;
    }

    /**
     * Check wildcard permissions
     */
    private function checkWildcardPermission($userId, $permission)
    {
        $wildcardPermission = $permission['resource'] . '.*';
        return $this->rbac->hasPermission($userId, $wildcardPermission);
    }

    /**
     * Check hierarchical permissions
     */
    private function checkHierarchicalPermission($userId, $permission)
    {
        // Define permission hierarchy
        $hierarchy = [
            'view' => ['view'],
            'create' => ['view', 'create'],
            'update' => ['view', 'create', 'update'],
            'delete' => ['view', 'create', 'update', 'delete'],
            'manage' => ['view', 'create', 'update', 'delete', 'manage']
        ];

        if (!isset($hierarchy[$permission['action']])) {
            return false;
        }

        // Check if user has any higher-level permission
        foreach ($hierarchy[$permission['action']] as $action) {
            $higherPermission = $permission['resource'] . '.' . $action;
            if ($this->rbac->hasPermission($userId, $higherPermission)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Check resource ownership
     */
    private function checkResourceOwnership($userId, $permission, $context)
    {
        if (!isset($context['resource_id']) || !isset($context['resource_type'])) {
            return false;
        }

        $resourceType = $context['resource_type'];
        $resourceId = $context['resource_id'];

        // Define ownership checks for different resource types
        $ownershipChecks = [
            'user' => "SELECT id FROM users WHERE id = ? AND id = ?",
            'trip' => "SELECT id FROM trips WHERE id = ? AND user_id = ?",
            'group' => "SELECT id FROM groups WHERE id = ? AND owner_id = ?",
            'payment' => "SELECT id FROM transactions WHERE id = ? AND user_id = ?",
            'support_ticket' => "SELECT id FROM support_tickets WHERE id = ? AND user_id = ?"
        ];

        if (!isset($ownershipChecks[$resourceType])) {
            return false;
        }

        $result = $this->db->fetchOne($ownershipChecks[$resourceType], [$resourceId, $userId]);
        // fetch() returns false when no row matches: that is not ownership
        return $result !== false && $result !== null;
    }

    /**
     * Check group-based permissions
     */
    private function checkGroupPermission($userId, $permission, $context)
    {
        if (!isset($context['resource_type']) || $context['resource_type'] !== 'group') {
            return false;
        }

        // Check if user is a member of the group with appropriate role
        $groupMember = $this->db->fetchOne("
            SELECT gm.role FROM group_members gm
            WHERE gm.group_id = ? AND gm.user_id = ? AND gm.is_active = true
        ", [$context['resource_id'], $userId]);

        if (!$groupMember) {
            return false;
        }

        // Define group role permissions
        $groupPermissions = [
            'owner' => ['view', 'create', 'update', 'delete', 'manage', 'invite', 'members.manage', 'balance.view', 'balance.manage', 'analytics.view'],
            'admin' => ['view', 'update', 'invite', 'members.manage', 'balance.view', 'analytics.view'],
            'member' => ['view', 'balance.view']
        ];

        $rolePermissions = $groupPermissions[$groupMember['role']] ?? [];
        return in_array($permission['action'], $rolePermissions);
    }

    /**
     * Check attribute-based access control
     */
    private function checkAttributeBasedAccess($userId, $permission, $context)
    {
        // Implement ABAC rules based on user attributes and resource attributes
        $userAttributes = $this->getUserAttributes($userId);
        $resourceAttributes = $this->getResourceAttributes($context);

        // Example ABAC rules
        $rules = [
            // Users can only view their own profile
            [
                'permission' => 'users.view',
                'condition' => $context['resource_id'] == $userId
            ],
            // Drivers can only update trips assigned to them
            [
                'permission' => 'trips.update',
                'condition' => $this->isTripAssignedToDriver($context['resource_id'], $userId)
            ],
            // Support agents can only view tickets assigned to them or unassigned
            [
                'permission' => 'support.tickets.view',
                'condition' => $this->canSupportAgentViewTicket($context['resource_id'], $userId)
            ]
        ];

        foreach ($rules as $rule) {
            if ($rule['permission'] === $permission['full'] && $rule['condition']) {
                return true;
            }
        }

        return false;
    }

    /**
     * Check role-based resource access
     */
    private function checkRoleBasedResourceAccess($userId, $permission, $context)
    {
        $userRoles = $this->rbac->getUserRoles($userId);

        // Define role-specific resource access rules
        $roleRules = [
            'driver' => [
                'trips' => ['view', 'create', 'update'],
                'users' => ['view'] // Can view passenger info for trips
            ],
            'support_agent' => [
                'users' => ['view'],
                'trips' => ['view'],
                'support_tickets' => ['view', 'create', 'update', 'assign', 'close']
            ],
            'manager' => [
                'users' => ['view', 'update'],
                'trips' => ['view', 'update'],
                'groups' => ['view', 'create', 'update', 'invite', 'members.manage']
            ]
        ];

        foreach ($userRoles as $role) {
            if (isset($roleRules[$role['name']][$permission['resource']])) {
                $allowedActions = $roleRules[$role['name']][$permission['resource']];
                if (in_array($permission['action'], $allowedActions)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Parse permission string
     */
    private function parsePermissionString($permission)
    {
        if (strpos($permission, '.') === false) {
            return [
                'full' => $permission,
                'resource' => $permission,
                'action' => 'access'
            ];
        }

        $parts = explode('.', $permission);
        $action = array_pop($parts);
        $resource = implode('.', $parts);

        return [
            'full' => $permission,
            'resource' => $resource,
            'action' => $action
        ];
    }

    /**
     * Build permission context
     */
    private function buildPermissionContext(Request $request, $user, $resourceId = null)
    {
        $context = [
            'user_id' => $user['id'],
            'user_roles' => array_column($this->rbac->getUserRoles($user['id']), 'name'),
            'method' => $request->getMethod(),
            'path' => $request->getPath(),
            'ip_address' => $request->getClientIp(),
            'user_agent' => $request->getHeader('User-Agent'),
            'timestamp' => time()
        ];

        // Extract resource type and ID from path if not provided
        if (!$resourceId) {
            $pathParts = explode('/', trim($request->getPath(), '/'));
            if (count($pathParts) >= 3 && is_numeric($pathParts[2])) {
                $context['resource_type'] = $pathParts[1];
                $context['resource_id'] = $pathParts[2];
            }
        } else {
            $context['resource_id'] = $resourceId;
            // Try to infer resource type from path
            $pathParts = explode('/', trim($request->getPath(), '/'));
            if (count($pathParts) >= 2) {
                $context['resource_type'] = $pathParts[1];
            }
        }

        return $context;
    }

    /**
     * Get cache key for permission check
     */
    private function getCacheKey($userId, $permission, $context)
    {
        $key = $userId . ':' . $permission['full'];
        if (isset($context['resource_id'])) {
            $key .= ':' . $context['resource_id'];
        }
        return $key;
    }

    /**
     * Get user attributes for ABAC
     */
    private function getUserAttributes($userId)
    {
        return $this->db->fetchOne("
            SELECT
                id, email, first_name, last_name, is_active, email_verified,
                created_at, last_login_at
            FROM users WHERE id = ?
        ", [$userId]);
    }

    /**
     * Get resource attributes for ABAC
     */
    private function getResourceAttributes($context)
    {
        if (!isset($context['resource_type']) || !isset($context['resource_id'])) {
            return [];
        }

        $resourceType = $context['resource_type'];
        $resourceId = $context['resource_id'];

        $attributeQueries = [
            'user' => "SELECT id, is_active, created_at FROM users WHERE id = ?",
            'trip' => "SELECT id, user_id, status, created_at FROM trips WHERE id = ?",
            'group' => "SELECT id, owner_id, is_active, created_at FROM groups WHERE id = ?",
            'support_ticket' => "SELECT id, user_id, assigned_to, status, created_at FROM support_tickets WHERE id = ?"
        ];

        if (isset($attributeQueries[$resourceType])) {
            return $this->db->fetchOne($attributeQueries[$resourceType], [$resourceId]);
        }

        return [];
    }

    /**
     * Check if trip is assigned to driver
     */
    private function isTripAssignedToDriver($tripId, $driverId)
    {
        // This would need to be implemented based on your trip assignment logic
        // For now, return false
        return false;
    }

    /**
     * Check if support agent can view ticket
     */
    private function canSupportAgentViewTicket($ticketId, $agentId)
    {
        $ticket = $this->db->fetchOne("
            SELECT assigned_to, user_id FROM support_tickets WHERE id = ?
        ", [$ticketId]);

        if (!$ticket) {
            return false;
        }

        // Agent can view if assigned to them or if unassigned and they have support role
        return $ticket['assigned_to'] == $agentId ||
               ($ticket['assigned_to'] === null && $this->rbac->hasRole($agentId, 'support_agent'));
    }

    /**
     * Handle multiple permissions (OR condition)
     */
    public function handleAny(Request $request, callable $next, ...$permissions)
    {
        $user = $request->user ?? null;

        if (!$user) {
            return Response::unauthorized('Authentication required');
        }

        $context = $this->buildPermissionContext($request, $user);
        $hasPermission = false;
        $deniedPermissions = [];

        foreach ($permissions as $permission) {
            $parsedPermission = $this->parsePermissionString($permission);
            $result = $this->checkPermission($user['id'], $parsedPermission, $context);

            if ($result['granted']) {
                $hasPermission = true;
                break;
            } else {
                $deniedPermissions[] = $permission;
            }
        }

        if (!$hasPermission) {
            if ($this->config['audit_denials']) {
                $this->auditLogger->log('permission_denied_any', 'security', [
                    'user_id' => $user['id'],
                    'requested_permissions' => $permissions,
                    'denied_permissions' => $deniedPermissions,
                    'context' => $context
                ]);
            }

            return Response::forbidden('Insufficient permissions - requires any of: ' . implode(', ', $permissions));
        }

        return $next($request);
    }

    /**
     * Handle all permissions (AND condition)
     */
    public function handleAll(Request $request, callable $next, ...$permissions)
    {
        $user = $request->user ?? null;

        if (!$user) {
            return Response::unauthorized('Authentication required');
        }

        $context = $this->buildPermissionContext($request, $user);
        $deniedPermissions = [];

        foreach ($permissions as $permission) {
            $parsedPermission = $this->parsePermissionString($permission);
            $result = $this->checkPermission($user['id'], $parsedPermission, $context);

            if (!$result['granted']) {
                $deniedPermissions[] = $permission;

                if ($this->config['strict_mode']) {
                    break; // Fail fast in strict mode
                }
            }
        }

        if (!empty($deniedPermissions)) {
            if ($this->config['audit_denials']) {
                $this->auditLogger->log('permission_denied_all', 'security', [
                    'user_id' => $user['id'],
                    'requested_permissions' => $permissions,
                    'denied_permissions' => $deniedPermissions,
                    'context' => $context
                ]);
            }

            return Response::forbidden('Insufficient permissions - missing: ' . implode(', ', $deniedPermissions));
        }

        return $next($request);
    }

    /**
     * Handle role-based access
     */
    public function handleRole(Request $request, callable $next, $role = null)
    {
        $user = $request->user ?? null;

        if (!$user) {
            return Response::unauthorized('Authentication required');
        }

        if (!$role) {
            return $next($request);
        }

        if (!$this->rbac->hasRole($user['id'], $role)) {
            if ($this->config['audit_denials']) {
                $this->auditLogger->log('role_denied', 'security', [
                    'user_id' => $user['id'],
                    'required_role' => $role,
                    'user_roles' => array_column($this->rbac->getUserRoles($user['id']), 'name'),
                    'ip_address' => $request->getClientIp()
                ]);
            }

            return Response::forbidden('Insufficient role permissions');
        }

        return $next($request);
    }

    /**
     * Handle ownership-based access
     */
    public function handleOwnership(Request $request, callable $next, $resourceType)
    {
        $user = $request->user ?? null;

        if (!$user) {
            return Response::unauthorized('Authentication required');
        }

        // Extract resource ID from URL
        $pathParts = explode('/', trim($request->getPath(), '/'));
        $resourceId = end($pathParts);

        if (!is_numeric($resourceId)) {
            return Response::badRequest('Invalid resource ID');
        }

        $context = [
            'resource_type' => $resourceType,
            'resource_id' => $resourceId
        ];

        if (!$this->checkResourceOwnership($user['id'], ['resource' => $resourceType], $context)) {
            if ($this->config['audit_denials']) {
                $this->auditLogger->log('ownership_denied', 'security', [
                    'user_id' => $user['id'],
                    'resource_type' => $resourceType,
                    'resource_id' => $resourceId,
                    'ip_address' => $request->getClientIp()
                ]);
            }

            return Response::forbidden('Access denied - not resource owner');
        }

        return $next($request);
    }

    /**
     * Clear permission cache
     */
    public function clearCache($userId = null)
    {
        if ($userId) {
            // Clear cache for specific user
            $this->cache = array_filter($this->cache, function($key) use ($userId) {
                return !str_starts_with($key, $userId . ':');
            }, ARRAY_FILTER_USE_KEY);
        } else {
            // Clear all cache
            $this->cache = [];
        }
    }

    /**
     * Configure middleware settings
     */
    public function configure($settings)
    {
        $this->config = array_merge($this->config, $settings);
    }

    /**
     * Get middleware configuration
     */
    public function getConfiguration()
    {
        return $this->config;
    }

    /**
     * Get user effective permissions
     */
    public function getUserEffectivePermissions($userId, $context = [])
    {
        $permissions = $this->rbac->getUserPermissions($userId);
        $effectivePermissions = [];

        foreach ($permissions as $permission) {
            $effectivePermissions[] = $permission['name'];
        }

        // Add computed permissions based on context
        if (!empty($context['resource_type']) && !empty($context['resource_id'])) {
            if ($this->checkResourceOwnership($userId, ['resource' => $context['resource_type']], $context)) {
                $effectivePermissions[] = 'resource_owner';
            }
        }

        return array_unique($effectivePermissions);
    }
}
?>
