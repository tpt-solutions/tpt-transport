<?php
namespace TPT\Api\Controllers;

use TPT\Core\Request;
use TPT\Core\Response;
use TPT\Core\Database;
use TPT\Models\User;

/**
 * User Management Controller
 * Handles user CRUD operations and management
 */
class UserController
{
    private $db;

    public function __construct($db, $auth)
    {
        $this->db = $db;
    }

    /**
     * Get all users (admin only)
     */
    public function index(Request $request)
    {
        if (!isset($request->user)) {
            return Response::unauthorized('Authentication required');
        }

        // Check if user has permission to view users
        $userModel = new User();
        if (!$userModel->hasPermission($request->user['id'], 'users.view')) {
            return Response::forbidden('Insufficient permissions');
        }

        // Check if cursor-based pagination is requested
        $cursor = $request->getQueryParam('cursor');
        $limit = (int) $request->getQueryParam('limit', 50);

        if ($cursor) {
            // Cursor-based pagination
            $users = $this->db->fetchAll(
                "SELECT id, email, first_name, last_name, phone, is_active, email_verified, phone_verified, created_at, updated_at, last_login_at FROM users WHERE created_at < ? ORDER BY created_at DESC LIMIT ?",
                [$cursor, $limit + 1] // +1 to check if there are more results
            );

            $hasNext = count($users) > $limit;
            if ($hasNext) {
                array_pop($users); // Remove the extra item
            }

            return Response::cursorPaginated($users, $cursor, $hasNext, 'Users retrieved successfully');
        } else {
            // Traditional pagination
            $page = (int) $request->getQueryParam('page', 1);
            $perPage = (int) $request->getQueryParam('per_page', 50);
            $offset = ($page - 1) * $perPage;

            // Get users with pagination
            $users = $this->db->fetchAll(
                "SELECT id, email, first_name, last_name, phone, is_active, email_verified, phone_verified, created_at, updated_at, last_login_at FROM users ORDER BY created_at DESC LIMIT ? OFFSET ?",
                [$perPage, $offset]
            );

            // Get total count
            $total = $this->db->fetchValue("SELECT COUNT(*) FROM users");

            return Response::paginated($users, $total, $page, $perPage, 'Users retrieved successfully');
        }
    }

    /**
     * Get user by ID
     */
    public function show(Request $request, $params)
    {
        if (!isset($request->user)) {
            return Response::unauthorized('Authentication required');
        }

        $userId = $params[0] ?? null;

        if (!$userId) {
            return Response::error('User ID is required', 400);
        }

        // Users can only view their own profile unless they have admin permissions
        $currentUserId = $request->user['id'];
        $userModel = new User();

        if ($userId !== $currentUserId && !$userModel->hasPermission($currentUserId, 'users.view')) {
            return Response::forbidden('Insufficient permissions');
        }

        $user = $this->db->fetchOne(
            "SELECT id, email, first_name, last_name, phone, date_of_birth, profile_image_url, is_active, email_verified, phone_verified, created_at, updated_at, last_login_at FROM users WHERE id = ?",
            [$userId]
        );

        if (!$user) {
            return Response::notFound('User not found');
        }

        // Get additional user data
        $user['groups'] = $userModel->getGroups($userId);
        $user['balance'] = $userModel->getBalance($userId);
        $user['roles'] = $userModel->getRoles($userId);
        $user['permissions'] = $userModel->getPermissions($userId);

        return Response::success(['user' => $user], 'User retrieved successfully');
    }

    /**
     * Create new user (admin only)
     */
    public function create(Request $request)
    {
        if (!isset($request->user)) {
            return Response::unauthorized('Authentication required');
        }

        // Check if user has permission to create users
        $userModel = new User();
        if (!$userModel->hasPermission($request->user['id'], 'users.create')) {
            return Response::forbidden('Insufficient permissions');
        }

        // Validate input
        $validation = $request->validate([
            'email' => 'required|email',
            'password' => 'required|min:8',
            'first_name' => 'required|min:2|max:50',
            'last_name' => 'required|min:2|max:50',
            'phone' => 'required|min:10|max:20',
            'role' => 'in:passenger,driver,transport_operator'
        ]);

        if (!$validation) {
            return Response::validationError($request->errors());
        }

        try {
            // Create user
            $userData = [
                'email' => $request->input('email'),
                'password' => $request->input('password'),
                'first_name' => $request->input('first_name'),
                'last_name' => $request->input('last_name'),
                'phone' => $request->input('phone'),
                'date_of_birth' => $request->input('date_of_birth'),
                'profile_image_url' => $request->input('profile_image_url')
            ];

            $user = User::createUser($userData);

            // Assign role if specified
            $roleName = $request->input('role', 'passenger');
            $role = $this->db->fetchOne("SELECT id FROM roles WHERE name = ?", [$roleName]);

            if ($role) {
                $this->db->insert('user_roles', [
                    'user_id' => $user->id,
                    'role_id' => $role['id']
                ]);
            }

            return Response::created([
                'user' => $user->toArray()
            ], 'User created successfully');

        } catch (\Exception $e) {
            return Response::error('Failed to create user: ' . $e->getMessage(), 400);
        }
    }

    /**
     * Update user
     */
    public function update(Request $request, $params)
    {
        if (!isset($request->user)) {
            return Response::unauthorized('Authentication required');
        }

        $userId = $params[0] ?? null;

        if (!$userId) {
            return Response::error('User ID is required', 400);
        }

        // Users can only update their own profile unless they have admin permissions
        $currentUserId = $request->user['id'];
        $userModel = new User();

        if ($userId !== $currentUserId && !$userModel->hasPermission($currentUserId, 'users.edit')) {
            return Response::forbidden('Insufficient permissions');
        }

        // Validate input
        $validation = $request->validate([
            'first_name' => 'min:2|max:50',
            'last_name' => 'min:2|max:50',
            'phone' => 'min:10|max:20',
            'profile_image_url' => 'max:500',
            'is_active' => 'boolean'
        ]);

        if (!$validation) {
            return Response::validationError($request->errors());
        }

        // Prepare update data
        $updateData = array_filter([
            'first_name' => $request->input('first_name'),
            'last_name' => $request->input('last_name'),
            'phone' => $request->input('phone'),
            'profile_image_url' => $request->input('profile_image_url')
        ]);

        // Only admins can change active status
        if ($userModel->hasPermission($currentUserId, 'users.edit') && $request->has('is_active')) {
            $updateData['is_active'] = $request->input('is_active');
        }

        if (empty($updateData)) {
            return Response::error('No valid fields to update', 400);
        }

        $updated = $this->db->update('users', $updateData, 'id = ?', [$userId]);

        if (!$updated) {
            return Response::error('Failed to update user', 500);
        }

        // Get updated user
        $user = $this->db->fetchOne(
            "SELECT id, email, first_name, last_name, phone, date_of_birth, profile_image_url, is_active, email_verified, phone_verified, created_at, updated_at, last_login_at FROM users WHERE id = ?",
            [$userId]
        );

        return Response::success([
            'user' => $user
        ], 'User updated successfully');
    }

    /**
     * Delete user (admin only)
     */
    public function delete(Request $request, $params)
    {
        if (!isset($request->user)) {
            return Response::unauthorized('Authentication required');
        }

        $userId = $params[0] ?? null;

        if (!$userId) {
            return Response::error('User ID is required', 400);
        }

        // Check if user has permission to delete users
        $userModel = new User();
        if (!$userModel->hasPermission($request->user['id'], 'users.delete')) {
            return Response::forbidden('Insufficient permissions');
        }

        // Prevent self-deletion
        if ($userId === $request->user['id']) {
            return Response::error('Cannot delete your own account', 400);
        }

        $deleted = $this->db->delete('users', 'id = ?', [$userId]);

        if (!$deleted) {
            return Response::error('Failed to delete user', 500);
        }

        return Response::success([], 'User deleted successfully');
    }

    /**
     * Get user statistics
     */
    public function stats(Request $request)
    {
        if (!isset($request->user)) {
            return Response::unauthorized('Authentication required');
        }

        // Check if user has permission to view stats
        $userModel = new User();
        if (!$userModel->hasPermission($request->user['id'], 'analytics.view')) {
            return Response::forbidden('Insufficient permissions');
        }

        // Generate cache key based on user permissions and current date
        $cacheKey = 'user_stats_' . date('Y-m-d');
        $ttl = 300; // Cache for 5 minutes

        // Try to get cached response
        $cachedResponse = Response::cached($cacheKey, null, $ttl);
        if ($cachedResponse !== null) {
            return $cachedResponse;
        }

        $stats = [
            'total_users' => $this->db->fetchValue("SELECT COUNT(*) FROM users"),
            'active_users' => $this->db->fetchValue("SELECT COUNT(*) FROM users WHERE is_active = true"),
            'verified_users' => $this->db->fetchValue("SELECT COUNT(*) FROM users WHERE email_verified = true"),
            'new_users_today' => $this->db->fetchValue("SELECT COUNT(*) FROM users WHERE DATE(created_at) = CURRENT_DATE"),
            'new_users_week' => $this->db->fetchValue("SELECT COUNT(*) FROM users WHERE created_at >= CURRENT_DATE - INTERVAL '7 days'"),
            'users_by_role' => $this->db->fetchAll("
                SELECT r.name as role, COUNT(ur.user_id) as count
                FROM roles r
                LEFT JOIN user_roles ur ON r.id = ur.role_id
                GROUP BY r.id, r.name
                ORDER BY r.name
            ")
        ];

        // Cache and return response
        return Response::cached($cacheKey, ['stats' => $stats], $ttl, 'User statistics retrieved successfully');
    }

    /**
     * Bulk operations on users
     */
    public function bulk(Request $request)
    {
        if (!isset($request->user)) {
            return Response::unauthorized('Authentication required');
        }

        // Check if user has permission to manage users
        $userModel = new User();
        if (!$userModel->hasPermission($request->user['id'], 'users.edit')) {
            return Response::forbidden('Insufficient permissions');
        }

        // Validate input
        $validation = $request->validate([
            'operation' => 'required|in:activate,deactivate,delete',
            'user_ids' => 'required'
        ]);

        if (!$validation) {
            return Response::validationError($request->errors());
        }

        $operation = $request->input('operation');
        $userIds = $request->input('user_ids');

        if (!is_array($userIds)) {
            return Response::error('user_ids must be an array', 400);
        }

        // Prevent operations on own account
        $currentUserId = $request->user['id'];
        $userIds = array_filter($userIds, function($id) use ($currentUserId) {
            return $id !== $currentUserId;
        });

        if (empty($userIds)) {
            return Response::error('No valid user IDs provided', 400);
        }

        $placeholders = str_repeat('?,', count($userIds) - 1) . '?';
        $affected = 0;

        switch ($operation) {
            case 'activate':
                $affected = $this->db->update('users', ['is_active' => true], "id IN ({$placeholders})", $userIds);
                break;
            case 'deactivate':
                $affected = $this->db->update('users', ['is_active' => false], "id IN ({$placeholders})", $userIds);
                break;
            case 'delete':
                $affected = $this->db->delete('users', "id IN ({$placeholders})", $userIds);
                break;
        }

        return Response::success([
            'affected' => $affected,
            'operation' => $operation
        ], "Bulk {$operation} completed successfully");
    }

    /**
     * Search users
     */
    public function search(Request $request)
    {
        if (!isset($request->user)) {
            return Response::unauthorized('Authentication required');
        }

        // Check if user has permission to view users
        $userModel = new User();
        if (!$userModel->hasPermission($request->user['id'], 'users.view')) {
            return Response::forbidden('Insufficient permissions');
        }

        $query = $request->getQueryParam('q', '');
        $limit = (int) $request->getQueryParam('limit', 20);

        if (empty($query)) {
            return Response::error('Search query is required', 400);
        }

        $users = $this->db->fetchAll("
            SELECT id, email, first_name, last_name, phone, is_active, created_at
            FROM users
            WHERE email ILIKE ? OR first_name ILIKE ? OR last_name ILIKE ?
            ORDER BY created_at DESC
            LIMIT ?
        ", ["%{$query}%", "%{$query}%", "%{$query}%", $limit]);

        return Response::success([
            'users' => $users,
            'query' => $query,
            'count' => count($users)
        ], 'Search completed successfully');
    }
}
?>
