<?php
namespace TPT\Api\Controllers;

use TPT\Core\Database;
use TPT\Core\Auth;
use TPT\Core\Request;
use TPT\Core\Response;
use TPT\Core\Validator;
use TPT\Core\Logger;

/**
 * Group Management Controller
 * Handles group (family/company) account creation and management
 */
class GroupController
{
    private $db;
    private $auth;
    private $validator;
    private $logger;

    public function __construct($db, $auth)
    {
        $this->db = $db;
        $this->auth = $auth;
        $this->validator = new Validator();
        $this->logger = new Logger();
    }

    /**
     * Create a new group
     */
    public function create(Request $request, $params)
    {
        if (!$this->auth->hasPermission($request->user['id'] ?? null, 'groups.create')) {
            return Response::forbidden('Insufficient permissions');
        }

        $data = $request->getBody();

        // Validate input
        $validation = $request->validate([
            'name' => 'required|string|min:2|max:100',
            'type' => 'required|in:family,company',
            'description' => 'max:500',
            'max_members' => 'integer|min:1|max:50'
        ]);

        if (!$validation) {
            return Response::validationError($request->errors());
        }

        $userId = $request->user['id'];
        $name = $data['name'];
        $type = $data['type'];
        $description = $data['description'] ?? '';
        $maxMembers = $data['max_members'] ?? 10;

        try {
            $this->db->beginTransaction();

            // Create the group
            $groupId = $this->db->insert('groups', [
                'name' => $name,
                'type' => $type,
                'owner_id' => $userId,
                'description' => $description,
                'max_members' => $maxMembers
            ]);

            // Add owner as admin member
            $this->db->insert('group_members', [
                'group_id' => $groupId,
                'user_id' => $userId,
                'role' => 'owner'
            ]);

            // Create group balance
            $this->db->insert('balances', [
                'user_id' => null,
                'group_id' => $groupId,
                'currency' => 'USD',
                'amount' => 0.00,
                'available_amount' => 0.00
            ]);

            $this->db->commit();

            $this->logger->info("Group created: {$name} by user {$userId}");

            return Response::created([
                'group' => [
                    'id' => $groupId,
                    'name' => $name,
                    'type' => $type,
                    'description' => $description,
                    'max_members' => $maxMembers,
                    'owner_id' => $userId,
                    'member_count' => 1
                ]
            ], 'Group created successfully');

        } catch (\Exception $e) {
            $this->db->rollback();
            $this->logger->error('Group creation error: ' . $e->getMessage());
            return Response::error('Failed to create group', 500);
        }
    }

    /**
     * Get user's groups
     */
    public function myGroups(Request $request, $params)
    {
        if (!$this->auth->hasPermission($request->user['id'] ?? null, 'groups.view')) {
            return Response::forbidden('Insufficient permissions');
        }

        $userId = $request->user['id'];

        try {
            $groups = $this->db->fetchAll("
                SELECT
                    g.*,
                    gm.role as member_role,
                    gm.spending_limit,
                    COUNT(gm2.user_id) as member_count,
                    b.amount as balance,
                    b.available_amount
                FROM groups g
                JOIN group_members gm ON g.id = gm.group_id
                LEFT JOIN group_members gm2 ON g.id = gm2.group_id
                LEFT JOIN balances b ON g.id = b.group_id
                WHERE gm.user_id = ?
                GROUP BY g.id, gm.role, gm.spending_limit, b.amount, b.available_amount
                ORDER BY g.created_at DESC
            ", [$userId]);

            return Response::success(['groups' => $groups]);
        } catch (\Exception $e) {
            $this->logger->error('Get user groups error: ' . $e->getMessage());
            return Response::error('Failed to retrieve groups', 500);
        }
    }

    /**
     * Get group details
     */
    public function show(Request $request, $params)
    {
        $groupId = $params[0] ?? null;
        if (!$groupId) {
            return Response::error('Group ID required', 400);
        }

        $userId = $request->user['id'] ?? null;

        try {
            // Check if user is member of the group
            $membership = $this->db->fetchOne(
                "SELECT role FROM group_members WHERE group_id = ? AND user_id = ?",
                [$groupId, $userId]
            );

            if (!$membership && !$this->auth->hasPermission($userId, 'groups.view')) {
                return Response::forbidden('Access denied');
            }

            $group = $this->db->fetchOne("
                SELECT
                    g.*,
                    COUNT(gm.user_id) as member_count,
                    b.amount as balance,
                    b.available_amount,
                    b.currency
                FROM groups g
                LEFT JOIN group_members gm ON g.id = gm.group_id
                LEFT JOIN balances b ON g.id = b.group_id
                WHERE g.id = ?
                GROUP BY g.id, b.amount, b.available_amount, b.currency
            ", [$groupId]);

            if (!$group) {
                return Response::notFound('Group not found');
            }

            // Get group members
            $members = $this->db->fetchAll("
                SELECT
                    u.id, u.email, u.first_name, u.last_name,
                    gm.role, gm.spending_limit, gm.joined_at
                FROM group_members gm
                JOIN users u ON gm.user_id = u.id
                WHERE gm.group_id = ?
                ORDER BY gm.joined_at
            ", [$groupId]);

            $group['members'] = $members;
            $group['is_owner'] = $group['owner_id'] === $userId;
            $group['user_role'] = $membership['role'] ?? null;

            return Response::success(['group' => $group]);
        } catch (\Exception $e) {
            $this->logger->error('Get group error: ' . $e->getMessage());
            return Response::error('Failed to retrieve group', 500);
        }
    }

    /**
     * Update group
     */
    public function update(Request $request, $params)
    {
        $groupId = $params[0] ?? null;
        if (!$groupId) {
            return Response::error('Group ID required', 400);
        }

        $userId = $request->user['id'] ?? null;

        // Check if user is owner or admin
        $membership = $this->db->fetchOne(
            "SELECT role FROM group_members WHERE group_id = ? AND user_id = ?",
            [$groupId, $userId]
        );

        if (!$membership || !in_array($membership['role'], ['owner', 'admin'])) {
            return Response::forbidden('Only group owner or admin can update group');
        }

        $data = $request->getBody();

        // Validate input
        $validation = $request->validate([
            'name' => 'string|min:2|max:100',
            'description' => 'max:500',
            'max_members' => 'integer|min:1|max:50'
        ]);

        if (!$validation) {
            return Response::validationError($request->errors());
        }

        $updateData = array_filter([
            'name' => $data['name'] ?? null,
            'description' => $data['description'] ?? null,
            'max_members' => $data['max_members'] ?? null
        ]);

        if (empty($updateData)) {
            return Response::error('No valid fields to update', 400);
        }

        try {
            $result = $this->db->update('groups', $updateData, 'id = ?', [$groupId]);

            if ($result) {
                $this->logger->info("Group {$groupId} updated by user {$userId}");
                return Response::success(['message' => 'Group updated successfully']);
            } else {
                return Response::error('Group not found', 404);
            }
        } catch (\Exception $e) {
            $this->logger->error('Group update error: ' . $e->getMessage());
            return Response::error('Failed to update group', 500);
        }
    }

    /**
     * Invite user to group
     */
    public function invite(Request $request, $params)
    {
        $groupId = $params[0] ?? null;
        if (!$groupId) {
            return Response::error('Group ID required', 400);
        }

        $userId = $request->user['id'] ?? null;

        // Check if user can invite members
        $membership = $this->db->fetchOne(
            "SELECT role FROM group_members WHERE group_id = ? AND user_id = ?",
            [$groupId, $userId]
        );

        if (!$membership || !in_array($membership['role'], ['owner', 'admin'])) {
            return Response::forbidden('Only group owner or admin can invite members');
        }

        $data = $request->getBody();

        // Validate input
        $validation = $request->validate([
            'email' => 'required|email',
            'role' => 'in:member,admin',
            'spending_limit' => 'numeric|min:0'
        ]);

        if (!$validation) {
            return Response::validationError($request->errors());
        }

        $email = $data['email'];
        $role = $data['role'] ?? 'member';
        $spendingLimit = $data['spending_limit'] ?? null;

        try {
            // Check if user exists
            $invitedUser = $this->db->fetchOne("SELECT id FROM users WHERE email = ?", [$email]);
            if (!$invitedUser) {
                return Response::error('User not found', 404);
            }

            $invitedUserId = $invitedUser['id'];

            // Check if user is already a member
            $existingMember = $this->db->fetchOne(
                "SELECT id FROM group_members WHERE group_id = ? AND user_id = ?",
                [$groupId, $invitedUserId]
            );

            if ($existingMember) {
                return Response::error('User is already a member of this group', 400);
            }

            // Check group member limit
            $memberCount = $this->db->fetchValue(
                "SELECT COUNT(*) FROM group_members WHERE group_id = ?",
                [$groupId]
            );

            $group = $this->db->fetchOne("SELECT max_members FROM groups WHERE id = ?", [$groupId]);
            if ($memberCount >= $group['max_members']) {
                return Response::error('Group has reached maximum member limit', 400);
            }

            // Add user to group
            $this->db->insert('group_members', [
                'group_id' => $groupId,
                'user_id' => $invitedUserId,
                'role' => $role,
                'spending_limit' => $spendingLimit,
                'invited_by' => $userId
            ]);

            $this->logger->info("User {$invitedUserId} invited to group {$groupId} by user {$userId}");

            return Response::success([
                'message' => 'User invited successfully',
                'user_id' => $invitedUserId,
                'role' => $role
            ]);

        } catch (\Exception $e) {
            $this->logger->error('Group invite error: ' . $e->getMessage());
            return Response::error('Failed to invite user', 500);
        }
    }

    /**
     * Remove member from group
     */
    public function removeMember(Request $request, $params)
    {
        $groupId = $params[0] ?? null;
        $memberId = $params[1] ?? null;

        if (!$groupId || !$memberId) {
            return Response::error('Group ID and Member ID required', 400);
        }

        $userId = $request->user['id'] ?? null;

        // Check permissions
        $userMembership = $this->db->fetchOne(
            "SELECT role FROM group_members WHERE group_id = ? AND user_id = ?",
            [$groupId, $userId]
        );

        $memberMembership = $this->db->fetchOne(
            "SELECT role FROM group_members WHERE group_id = ? AND user_id = ?",
            [$groupId, $memberId]
        );

        if (!$userMembership || !in_array($userMembership['role'], ['owner', 'admin'])) {
            return Response::forbidden('Insufficient permissions');
        }

        // Owner cannot be removed
        if ($memberMembership['role'] === 'owner') {
            return Response::error('Group owner cannot be removed', 400);
        }

        // Cannot remove yourself if you're the only admin/owner
        if ($memberId === $userId) {
            $adminCount = $this->db->fetchValue("
                SELECT COUNT(*) FROM group_members
                WHERE group_id = ? AND role IN ('owner', 'admin')
            ", [$groupId]);

            if ($adminCount <= 1) {
                return Response::error('Cannot remove yourself as the only administrator', 400);
            }
        }

        try {
            $result = $this->db->delete('group_members',
                'group_id = ? AND user_id = ?',
                [$groupId, $memberId]
            );

            if ($result) {
                $this->logger->info("User {$memberId} removed from group {$groupId} by user {$userId}");
                return Response::success(['message' => 'Member removed successfully']);
            } else {
                return Response::error('Member not found', 404);
            }
        } catch (\Exception $e) {
            $this->logger->error('Remove member error: ' . $e->getMessage());
            return Response::error('Failed to remove member', 500);
        }
    }

    /**
     * Update member role and spending limit
     */
    public function updateMember(Request $request, $params)
    {
        $groupId = $params[0] ?? null;
        $memberId = $params[1] ?? null;

        if (!$groupId || !$memberId) {
            return Response::error('Group ID and Member ID required', 400);
        }

        $userId = $request->user['id'] ?? null;

        // Check permissions
        $userMembership = $this->db->fetchOne(
            "SELECT role FROM group_members WHERE group_id = ? AND user_id = ?",
            [$groupId, $userId]
        );

        if (!$userMembership || !in_array($userMembership['role'], ['owner', 'admin'])) {
            return Response::forbidden('Insufficient permissions');
        }

        $data = $request->getBody();

        // Validate input
        $validation = $request->validate([
            'role' => 'in:member,admin',
            'spending_limit' => 'numeric|min:0'
        ]);

        if (!$validation) {
            return Response::validationError($request->errors());
        }

        $updateData = array_filter([
            'role' => $data['role'] ?? null,
            'spending_limit' => $data['spending_limit'] ?? null
        ]);

        if (empty($updateData)) {
            return Response::error('No valid fields to update', 400);
        }

        // Cannot change owner role
        $memberMembership = $this->db->fetchOne(
            "SELECT role FROM group_members WHERE group_id = ? AND user_id = ?",
            [$groupId, $memberId]
        );

        if ($memberMembership['role'] === 'owner' && isset($updateData['role'])) {
            return Response::error('Cannot change owner role', 400);
        }

        try {
            $result = $this->db->update('group_members', $updateData,
                'group_id = ? AND user_id = ?',
                [$groupId, $memberId]
            );

            if ($result) {
                $this->logger->info("Member {$memberId} updated in group {$groupId} by user {$userId}");
                return Response::success(['message' => 'Member updated successfully']);
            } else {
                return Response::error('Member not found', 404);
            }
        } catch (\Exception $e) {
            $this->logger->error('Update member error: ' . $e->getMessage());
            return Response::error('Failed to update member', 500);
        }
    }

    /**
     * Get group balance and transactions
     */
    public function balance(Request $request, $params)
    {
        $groupId = $params[0] ?? null;
        if (!$groupId) {
            return Response::error('Group ID required', 400);
        }

        $userId = $request->user['id'] ?? null;

        // Check if user is member of the group
        $membership = $this->db->fetchOne(
            "SELECT role FROM group_members WHERE group_id = ? AND user_id = ?",
            [$groupId, $userId]
        );

        if (!$membership) {
            return Response::forbidden('Access denied');
        }

        try {
            $balance = $this->db->fetchOne("
                SELECT * FROM balances WHERE group_id = ? AND user_id IS NULL
            ", [$groupId]);

            // Get recent transactions
            $transactions = $this->db->fetchAll("
                SELECT
                    t.*,
                    u.first_name, u.last_name,
                    tr.start_time, tr.end_time
                FROM transactions t
                LEFT JOIN users u ON t.user_id = u.id
                LEFT JOIN trips tr ON t.trip_id = tr.id
                WHERE t.group_id = ?
                ORDER BY t.created_at DESC
                LIMIT 50
            ", [$groupId]);

            return Response::success([
                'balance' => $balance,
                'transactions' => $transactions
            ]);
        } catch (\Exception $e) {
            $this->logger->error('Get group balance error: ' . $e->getMessage());
            return Response::error('Failed to retrieve balance', 500);
        }
    }

    /**
     * Add funds to group balance
     */
    public function addFunds(Request $request, $params)
    {
        $groupId = $params[0] ?? null;
        if (!$groupId) {
            return Response::error('Group ID required', 400);
        }

        $userId = $request->user['id'] ?? null;

        // Check if user is member of the group
        $membership = $this->db->fetchOne(
            "SELECT role FROM group_members WHERE group_id = ? AND user_id = ?",
            [$groupId, $userId]
        );

        if (!$membership) {
            return Response::forbidden('Access denied');
        }

        $data = $request->getBody();

        // Validate input
        $validation = $request->validate([
            'amount' => 'required|numeric|min:0.01',
            'currency' => 'in:USD,EUR,GBP,CAD,AUD'
        ]);

        if (!$validation) {
            return Response::validationError($request->errors());
        }

        $amount = $data['amount'];
        $currency = $data['currency'] ?? 'USD';

        try {
            $this->db->beginTransaction();

            // Update group balance
            $this->db->execute("
                UPDATE balances
                SET amount = amount + ?, available_amount = available_amount + ?
                WHERE group_id = ? AND user_id IS NULL
            ", [$amount, $amount, $groupId]);

            // Record transaction
            $this->db->insert('transactions', [
                'user_id' => $userId,
                'group_id' => $groupId,
                'type' => 'topup',
                'amount' => $amount,
                'currency' => $currency,
                'description' => 'Group balance top-up'
            ]);

            $this->db->commit();

            $this->logger->info("User {$userId} added {$amount} {$currency} to group {$groupId}");

            return Response::success([
                'message' => 'Funds added successfully',
                'amount' => $amount,
                'currency' => $currency
            ]);

        } catch (\Exception $e) {
            $this->db->rollback();
            $this->logger->error('Add funds error: ' . $e->getMessage());
            return Response::error('Failed to add funds', 500);
        }
    }

    /**
     * Delete group (owner only)
     */
    public function delete(Request $request, $params)
    {
        $groupId = $params[0] ?? null;
        if (!$groupId) {
            return Response::error('Group ID required', 400);
        }

        $userId = $request->user['id'] ?? null;

        // Check if user is owner
        $group = $this->db->fetchOne(
            "SELECT owner_id FROM groups WHERE id = ?",
            [$groupId]
        );

        if (!$group || $group['owner_id'] !== $userId) {
            return Response::forbidden('Only group owner can delete group');
        }

        try {
            $this->db->beginTransaction();

            // Remove all members
            $this->db->delete('group_members', 'group_id = ?', [$groupId]);

            // Remove balance
            $this->db->delete('balances', 'group_id = ? AND user_id IS NULL', [$groupId]);

            // Delete group
            $this->db->delete('groups', 'id = ?', [$groupId]);

            $this->db->commit();

            $this->logger->info("Group {$groupId} deleted by owner {$userId}");

            return Response::success(['message' => 'Group deleted successfully']);

        } catch (\Exception $e) {
            $this->db->rollback();
            $this->logger->error('Delete group error: ' . $e->getMessage());
            return Response::error('Failed to delete group', 500);
        }
    }

    /**
     * Get group analytics
     */
    public function analytics(Request $request, $params)
    {
        $groupId = $params[0] ?? null;
        if (!$groupId) {
            return Response::error('Group ID required', 400);
        }

        $userId = $request->user['id'] ?? null;

        // Check if user is member of the group
        $membership = $this->db->fetchOne(
            "SELECT role FROM group_members WHERE group_id = ? AND user_id = ?",
            [$groupId, $userId]
        );

        if (!$membership) {
            return Response::forbidden('Access denied');
        }

        try {
            $analytics = [
                'member_count' => $this->db->fetchValue(
                    "SELECT COUNT(*) FROM group_members WHERE group_id = ?",
                    [$groupId]
                ),
                'total_trips' => $this->db->fetchValue(
                    "SELECT COUNT(*) FROM trips WHERE group_id = ?",
                    [$groupId]
                ),
                'total_spent' => $this->db->fetchValue(
                    "SELECT COALESCE(SUM(amount), 0) FROM transactions WHERE group_id = ? AND type = 'payment'",
                    [$groupId]
                ),
                'top_spenders' => $this->db->fetchAll("
                    SELECT
                        u.first_name, u.last_name,
                        COUNT(t.id) as trip_count,
                        COALESCE(SUM(tr.amount), 0) as total_spent
                    FROM group_members gm
                    JOIN users u ON gm.user_id = u.id
                    LEFT JOIN trips t ON t.user_id = u.id AND t.group_id = gm.group_id
                    LEFT JOIN transactions tr ON tr.user_id = u.id AND tr.group_id = gm.group_id AND tr.type = 'payment'
                    WHERE gm.group_id = ?
                    GROUP BY u.id, u.first_name, u.last_name
                    ORDER BY total_spent DESC
                    LIMIT 10
                ", [$groupId]),
                'monthly_spending' => $this->db->fetchAll("
                    SELECT
                        DATE_TRUNC('month', created_at) as month,
                        COUNT(*) as transaction_count,
                        COALESCE(SUM(amount), 0) as total_amount
                    FROM transactions
                    WHERE group_id = ? AND type = 'payment'
                    AND created_at >= DATE_TRUNC('month', CURRENT_DATE - INTERVAL '12 months')
                    GROUP BY DATE_TRUNC('month', created_at)
                    ORDER BY month DESC
                ", [$groupId])
            ];

            return Response::success(['analytics' => $analytics]);
        } catch (\Exception $e) {
            $this->logger->error('Group analytics error: ' . $e->getMessage());
            return Response::error('Failed to retrieve analytics', 500);
        }
    }
}
?>
