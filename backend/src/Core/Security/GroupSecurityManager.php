<?php
namespace TPT\Core\Security;

use TPT\Core\Database;
use TPT\Core\Audit\AuditLogger;
use TPT\Core\RBAC;
use TPT\Core\Auth\AuthManager;

/**
 * Group Membership Security Manager
 * Comprehensive security controls for group membership operations
 */
class GroupSecurityManager
{
    private $db;
    private $auditLogger;
    private $rbac;
    private $authManager;
    private $config;

    public function __construct()
    {
        $this->db = Database::getInstance();
        $this->auditLogger = new AuditLogger();
        $this->rbac = new RBAC($this->db);
        $this->authManager = new AuthManager();

        $this->config = [
            'max_members_per_group' => 50,
            'max_groups_per_user' => 10,
            'invitation_expiry_hours' => 168, // 7 days
            'max_pending_invitations' => 20,
            'require_email_verification' => true,
            'enable_fraud_detection' => true,
            'audit_all_operations' => true,
            'strict_ownership_validation' => true,
            'member_removal_grace_period' => 24, // hours
            'group_deletion_grace_period' => 168, // 7 days
            'balance_transfer_requirements' => [
                'min_balance_for_transfer' => 0.00,
                'max_transfer_amount' => 1000.00,
                'require_2fa_for_large_transfers' => true,
                'large_transfer_threshold' => 100.00
            ]
        ];
    }

    /**
     * Validate group creation request
     */
    public function validateGroupCreation($userId, $groupData)
    {
        $validation = [
            'valid' => true,
            'errors' => [],
            'warnings' => []
        ];

        // Check user permissions
        if (!$this->rbac->hasPermission($userId, 'groups.create')) {
            $validation['valid'] = false;
            $validation['errors'][] = 'Insufficient permissions to create groups';
        }

        // Check account status
        $user = $this->db->fetchOne("SELECT is_active, email_verified FROM users WHERE id = ?", [$userId]);
        if (!$user || !$user['is_active']) {
            $validation['valid'] = false;
            $validation['errors'][] = 'Account is not active';
        }

        if ($this->config['require_email_verification'] && !$user['email_verified']) {
            $validation['valid'] = false;
            $validation['errors'][] = 'Email verification required';
        }

        // Check group limits
        $userGroupCount = $this->db->fetchValue(
            "SELECT COUNT(*) FROM groups WHERE owner_id = ? AND is_active = true",
            [$userId]
        );

        if ($userGroupCount >= $this->config['max_groups_per_user']) {
            $validation['valid'] = false;
            $validation['errors'][] = 'Maximum groups per user exceeded';
        }

        // Validate group data
        if (empty($groupData['name']) || strlen($groupData['name']) < 3) {
            $validation['valid'] = false;
            $validation['errors'][] = 'Group name must be at least 3 characters';
        }

        if (strlen($groupData['name']) > 100) {
            $validation['valid'] = false;
            $validation['errors'][] = 'Group name cannot exceed 100 characters';
        }

        // Check for duplicate group names (case-insensitive)
        $existingGroup = $this->db->fetchOne(
            "SELECT id FROM groups WHERE LOWER(name) = LOWER(?) AND owner_id = ?",
            [$groupData['name'], $userId]
        );

        if ($existingGroup) {
            $validation['valid'] = false;
            $validation['errors'][] = 'Group name already exists';
        }

        // Validate group type
        if (!in_array($groupData['type'], ['family', 'company'])) {
            $validation['valid'] = false;
            $validation['errors'][] = 'Invalid group type';
        }

        // Fraud detection
        if ($this->config['enable_fraud_detection']) {
            $fraudCheck = $this->detectGroupCreationFraud($userId, $groupData);
            if (!$fraudCheck['passed']) {
                $validation['valid'] = false;
                $validation['errors'][] = $fraudCheck['reason'];
            }
        }

        return $validation;
    }

    /**
     * Create group with security validation
     */
    public function createGroup($userId, $groupData)
    {
        $validation = $this->validateGroupCreation($userId, $groupData);

        if (!$validation['valid']) {
            $this->auditLogger->log('group_creation_failed', 'security', [
                'user_id' => $userId,
                'group_data' => $groupData,
                'validation_errors' => $validation['errors'],
                'reason' => 'validation_failed'
            ]);

            return [
                'success' => false,
                'errors' => $validation['errors']
            ];
        }

        try {
            $this->db->beginTransaction();

            // Create the group
            $groupId = $this->db->insert('groups', [
                'name' => trim($groupData['name']),
                'type' => $groupData['type'],
                'owner_id' => $userId,
                'description' => $groupData['description'] ?? null,
                'max_members' => min($groupData['max_members'] ?? $this->config['max_members_per_group'], $this->config['max_members_per_group']),
                'is_active' => true,
                'created_at' => date('c'),
                'updated_at' => date('c')
            ]);

            // Add owner as first member
            $this->db->insert('group_members', [
                'group_id' => $groupId,
                'user_id' => $userId,
                'role' => 'owner',
                'joined_at' => date('c'),
                'invited_by' => $userId,
                'is_active' => true
            ]);

            // Create initial group balance
            $this->db->insert('balances', [
                'user_id' => null,
                'group_id' => $groupId,
                'currency' => 'USD',
                'amount' => 0.00,
                'available_amount' => 0.00,
                'created_at' => date('c'),
                'updated_at' => date('c')
            ]);

            $this->db->commit();

            // Audit the successful creation
            $this->auditLogger->log('group_created', 'user_action', [
                'user_id' => $userId,
                'group_id' => $groupId,
                'group_name' => $groupData['name'],
                'group_type' => $groupData['type'],
                'action' => 'create'
            ]);

            return [
                'success' => true,
                'group_id' => $groupId,
                'warnings' => $validation['warnings']
            ];

        } catch (\Exception $e) {
            $this->db->rollback();

            $this->auditLogger->log('group_creation_error', 'system', [
                'user_id' => $userId,
                'group_data' => $groupData,
                'error' => $e->getMessage(),
                'reason' => 'database_error'
            ]);

            return [
                'success' => false,
                'errors' => ['Failed to create group: ' . $e->getMessage()]
            ];
        }
    }

    /**
     * Validate group invitation request
     */
    public function validateGroupInvitation($userId, $groupId, $inviteeEmail, $role = 'member')
    {
        $validation = [
            'valid' => true,
            'errors' => [],
            'warnings' => []
        ];

        // Check if user can invite to this group
        if (!$this->canUserInviteToGroup($userId, $groupId)) {
            $validation['valid'] = false;
            $validation['errors'][] = 'Insufficient permissions to invite members';
        }

        // Validate invitee email
        if (!filter_var($inviteeEmail, FILTER_VALIDATE_EMAIL)) {
            $validation['valid'] = false;
            $validation['errors'][] = 'Invalid email address';
        }

        // Check if user is already a member
        $existingMember = $this->db->fetchOne(
            "SELECT id FROM group_members WHERE group_id = ? AND user_id = (SELECT id FROM users WHERE email = ?) AND is_active = true",
            [$groupId, $inviteeEmail]
        );

        if ($existingMember) {
            $validation['valid'] = false;
            $validation['errors'][] = 'User is already a member of this group';
        }

        // Check for pending invitation
        $pendingInvitation = $this->db->fetchOne(
            "SELECT id FROM group_invitations WHERE group_id = ? AND invitee_email = ? AND status = 'pending' AND expires_at > NOW()",
            [$groupId, $inviteeEmail]
        );

        if ($pendingInvitation) {
            $validation['valid'] = false;
            $validation['errors'][] = 'Pending invitation already exists for this email';
        }

        // Check group member limits
        $memberCount = $this->db->fetchValue(
            "SELECT COUNT(*) FROM group_members WHERE group_id = ? AND is_active = true",
            [$groupId]
        );

        $group = $this->db->fetchOne("SELECT max_members FROM groups WHERE id = ?", [$groupId]);
        if ($memberCount >= $group['max_members']) {
            $validation['valid'] = false;
            $validation['errors'][] = 'Group has reached maximum member limit';
        }

        // Check pending invitation limits
        $pendingCount = $this->db->fetchValue(
            "SELECT COUNT(*) FROM group_invitations WHERE group_id = ? AND status = 'pending'",
            [$groupId]
        );

        if ($pendingCount >= $this->config['max_pending_invitations']) {
            $validation['valid'] = false;
            $validation['errors'][] = 'Too many pending invitations';
        }

        // Validate role
        if (!in_array($role, ['member', 'admin'])) {
            $validation['valid'] = false;
            $validation['errors'][] = 'Invalid role specified';
        }

        // Check if inviter has permission to assign this role
        if ($role === 'admin' && !$this->canUserAssignRole($userId, $groupId, $role)) {
            $validation['valid'] = false;
            $validation['errors'][] = 'Cannot assign admin role';
        }

        return $validation;
    }

    /**
     * Send group invitation with security validation
     */
    public function sendGroupInvitation($userId, $groupId, $inviteeEmail, $role = 'member', $message = '')
    {
        $validation = $this->validateGroupInvitation($userId, $groupId, $inviteeEmail, $role);

        if (!$validation['valid']) {
            $this->auditLogger->log('group_invitation_failed', 'security', [
                'user_id' => $userId,
                'group_id' => $groupId,
                'invitee_email' => $inviteeEmail,
                'role' => $role,
                'validation_errors' => $validation['errors'],
                'reason' => 'validation_failed'
            ]);

            return [
                'success' => false,
                'errors' => $validation['errors']
            ];
        }

        try {
            $this->db->beginTransaction();

            // Generate secure invitation token
            $invitationToken = bin2hex(random_bytes(32));
            $expiresAt = date('c', strtotime("+{$this->config['invitation_expiry_hours']} hours"));

            // Create invitation record
            $invitationId = $this->db->insert('group_invitations', [
                'group_id' => $groupId,
                'invitee_email' => $inviteeEmail,
                'invited_by' => $userId,
                'role' => $role,
                'invitation_token' => $invitationToken,
                'message' => $message,
                'status' => 'pending',
                'expires_at' => $expiresAt,
                'created_at' => date('c')
            ]);

            $this->db->commit();

            // Email failure must not undo a committed invitation; it is logged and the token is still returned
            $this->sendInvitationEmail($inviteeEmail, $invitationToken, $groupId);

            // Audit the invitation
            $this->auditLogger->log('group_invitation_sent', 'user_action', [
                'user_id' => $userId,
                'group_id' => $groupId,
                'invitee_email' => $inviteeEmail,
                'role' => $role,
                'invitation_id' => $invitationId,
                'expires_at' => $expiresAt,
                'action' => 'invite'
            ]);

            return [
                'success' => true,
                'invitation_id' => $invitationId,
                'token' => $invitationToken,
                'expires_at' => $expiresAt,
                'warnings' => $validation['warnings']
            ];

        } catch (\Exception $e) {
            $this->db->rollback();

            $this->auditLogger->log('group_invitation_error', 'system', [
                'user_id' => $userId,
                'group_id' => $groupId,
                'invitee_email' => $inviteeEmail,
                'error' => $e->getMessage(),
                'reason' => 'database_error'
            ]);

            return [
                'success' => false,
                'errors' => ['Failed to send invitation: ' . $e->getMessage()]
            ];
        }
    }

    /**
     * Accept group invitation with security validation
     */
    public function acceptGroupInvitation($userId, $invitationToken)
    {
        // Find the invitation
        $invitation = $this->db->fetchOne(
            "SELECT * FROM group_invitations WHERE invitation_token = ? AND status = 'pending' AND expires_at > NOW()",
            [$invitationToken]
        );

        if (!$invitation) {
            $this->auditLogger->log('group_invitation_accept_failed', 'security', [
                'user_id' => $userId,
                'invitation_token' => $invitationToken,
                'reason' => 'invalid_token'
            ]);

            return [
                'success' => false,
                'errors' => ['Invalid or expired invitation']
            ];
        }

        // Verify the invitation is for the current user
        $user = $this->db->fetchOne("SELECT email FROM users WHERE id = ?", [$userId]);
        if (strtolower($user['email']) !== strtolower($invitation['invitee_email'])) {
            $this->auditLogger->log('group_invitation_accept_failed', 'security', [
                'user_id' => $userId,
                'invitation_token' => $invitationToken,
                'expected_email' => $invitation['invitee_email'],
                'actual_email' => $user['email'],
                'reason' => 'email_mismatch'
            ]);

            return [
                'success' => false,
                'errors' => ['Invitation is not for this email address']
            ];
        }

        // Check if user is already a member
        $existingMember = $this->db->fetchOne(
            "SELECT id FROM group_members WHERE group_id = ? AND user_id = ?",
            [$invitation['group_id'], $userId]
        );

        if ($existingMember) {
            return [
                'success' => false,
                'errors' => ['Already a member of this group']
            ];
        }

        try {
            $this->db->beginTransaction();

            // Add user to group
            $this->db->insert('group_members', [
                'group_id' => $invitation['group_id'],
                'user_id' => $userId,
                'role' => $invitation['role'],
                'joined_at' => date('c'),
                'invited_by' => $invitation['invited_by'],
                'is_active' => true
            ]);

            // Update invitation status
            $this->db->update('group_invitations', [
                'status' => 'accepted',
                'accepted_at' => date('c'),
                'updated_at' => date('c')
            ], ['id' => $invitation['id']]);

            $this->db->commit();

            // Audit the acceptance
            $this->auditLogger->log('group_invitation_accepted', 'user_action', [
                'user_id' => $userId,
                'group_id' => $invitation['group_id'],
                'invitation_id' => $invitation['id'],
                'role' => $invitation['role'],
                'action' => 'accept_invitation'
            ]);

            return [
                'success' => true,
                'group_id' => $invitation['group_id'],
                'role' => $invitation['role']
            ];

        } catch (\Exception $e) {
            $this->db->rollback();

            $this->auditLogger->log('group_invitation_accept_error', 'system', [
                'user_id' => $userId,
                'invitation_token' => $invitationToken,
                'error' => $e->getMessage(),
                'reason' => 'database_error'
            ]);

            return [
                'success' => false,
                'errors' => ['Failed to accept invitation: ' . $e->getMessage()]
            ];
        }
    }

    /**
     * Remove member from group with security validation
     */
    public function removeGroupMember($userId, $groupId, $memberId, $reason = '')
    {
        // Check permissions
        if (!$this->canUserRemoveMember($userId, $groupId, $memberId)) {
            $this->auditLogger->log('group_member_removal_failed', 'security', [
                'user_id' => $userId,
                'group_id' => $groupId,
                'member_id' => $memberId,
                'reason' => 'insufficient_permissions'
            ]);

            return [
                'success' => false,
                'errors' => ['Insufficient permissions to remove member']
            ];
        }

        // Cannot remove yourself if you're the owner
        if ($memberId === $userId) {
            $memberRole = $this->db->fetchOne(
                "SELECT role FROM group_members WHERE group_id = ? AND user_id = ?",
                [$groupId, $memberId]
            );

            if ($memberRole['role'] === 'owner') {
                return [
                    'success' => false,
                    'errors' => ['Cannot remove yourself as group owner']
                ];
            }
        }

        try {
            $this->db->beginTransaction();

            // Mark member as inactive (soft delete)
            $this->db->update('group_members', [
                'is_active' => false,
                'removed_at' => date('c'),
                'removed_by' => $userId,
                'removal_reason' => $reason
            ], [
                'group_id' => $groupId,
                'user_id' => $memberId
            ]);

            // Handle balance redistribution if needed
            $this->handleMemberRemovalBalance($groupId, $memberId);

            $this->db->commit();

            // Audit the removal
            $this->auditLogger->log('group_member_removed', 'user_action', [
                'user_id' => $userId,
                'group_id' => $groupId,
                'member_id' => $memberId,
                'reason' => $reason,
                'action' => 'remove_member'
            ]);

            return ['success' => true];

        } catch (\Exception $e) {
            $this->db->rollback();

            $this->auditLogger->log('group_member_removal_error', 'system', [
                'user_id' => $userId,
                'group_id' => $groupId,
                'member_id' => $memberId,
                'error' => $e->getMessage(),
                'reason' => 'database_error'
            ]);

            return [
                'success' => false,
                'errors' => ['Failed to remove member: ' . $e->getMessage()]
            ];
        }
    }

    /**
     * Transfer group ownership with security validation
     */
    public function transferGroupOwnership($currentOwnerId, $groupId, $newOwnerId)
    {
        // Verify current user is owner
        $ownership = $this->db->fetchOne(
            "SELECT role FROM group_members WHERE group_id = ? AND user_id = ? AND is_active = true",
            [$groupId, $currentOwnerId]
        );

        if (!$ownership || $ownership['role'] !== 'owner') {
            $this->auditLogger->log('group_ownership_transfer_failed', 'security', [
                'user_id' => $currentOwnerId,
                'group_id' => $groupId,
                'new_owner_id' => $newOwnerId,
                'reason' => 'not_owner'
            ]);

            return [
                'success' => false,
                'errors' => ['You are not the owner of this group']
            ];
        }

        // Verify new owner is an active member
        $newOwnerMembership = $this->db->fetchOne(
            "SELECT role FROM group_members WHERE group_id = ? AND user_id = ? AND is_active = true",
            [$groupId, $newOwnerId]
        );

        if (!$newOwnerMembership) {
            return [
                'success' => false,
                'errors' => ['New owner must be an active member of the group']
            ];
        }

        try {
            $this->db->beginTransaction();

            // Transfer ownership in group table
            $this->db->update('groups', [
                'owner_id' => $newOwnerId,
                'updated_at' => date('c')
            ], ['id' => $groupId]);

            // Update member roles
            $this->db->update('group_members', [
                'role' => 'admin'
            ], [
                'group_id' => $groupId,
                'user_id' => $currentOwnerId
            ]);

            $this->db->update('group_members', [
                'role' => 'owner'
            ], [
                'group_id' => $groupId,
                'user_id' => $newOwnerId
            ]);

            $this->db->commit();

            // Audit the transfer
            $this->auditLogger->log('group_ownership_transferred', 'user_action', [
                'user_id' => $currentOwnerId,
                'group_id' => $groupId,
                'new_owner_id' => $newOwnerId,
                'action' => 'transfer_ownership'
            ]);

            return ['success' => true];

        } catch (\Exception $e) {
            $this->db->rollback();

            $this->auditLogger->log('group_ownership_transfer_error', 'system', [
                'user_id' => $currentOwnerId,
                'group_id' => $groupId,
                'new_owner_id' => $newOwnerId,
                'error' => $e->getMessage(),
                'reason' => 'database_error'
            ]);

            return [
                'success' => false,
                'errors' => ['Failed to transfer ownership: ' . $e->getMessage()]
            ];
        }
    }

    /**
     * Validate group balance transfer
     */
    public function validateBalanceTransfer($userId, $groupId, $amount, $recipientId)
    {
        $validation = [
            'valid' => true,
            'errors' => [],
            'warnings' => []
        ];

        // Check if user can transfer from this group
        if (!$this->canUserTransferBalance($userId, $groupId)) {
            $validation['valid'] = false;
            $validation['errors'][] = 'Insufficient permissions to transfer balance';
        }

        // Check if recipient is a member of the group
        $recipientMembership = $this->db->fetchOne(
            "SELECT id FROM group_members WHERE group_id = ? AND user_id = ? AND is_active = true",
            [$groupId, $recipientId]
        );

        if (!$recipientMembership) {
            $validation['valid'] = false;
            $validation['errors'][] = 'Recipient is not an active member of this group';
        }

        // Check balance availability
        $groupBalance = $this->db->fetchOne(
            "SELECT available_amount FROM balances WHERE group_id = ?",
            [$groupId]
        );

        if (!$groupBalance || $groupBalance['available_amount'] < $amount) {
            $validation['valid'] = false;
            $validation['errors'][] = 'Insufficient group balance';
        }

        // Check transfer limits
        if ($amount > $this->config['balance_transfer_requirements']['max_transfer_amount']) {
            $validation['valid'] = false;
            $validation['errors'][] = 'Transfer amount exceeds maximum limit';
        }

        if ($amount < $this->config['balance_transfer_requirements']['min_balance_for_transfer']) {
            $validation['valid'] = false;
            $validation['errors'][] = 'Transfer amount below minimum';
        }

        // Check for large transfer requirements
        if ($amount >= $this->config['balance_transfer_requirements']['large_transfer_threshold']) {
            if ($this->config['balance_transfer_requirements']['require_2fa_for_large_transfers']
                && !$this->hasRecentTwoFactor($userId)) {
                $validation['valid'] = false;
                $validation['errors'][] = 'Large transfers require two-factor verification within the last 15 minutes';
            }
        }

        return $validation;
    }

    /**
     * Email the invitee a link containing the invitation token.
     */
    private function sendInvitationEmail($email, $token, $groupId)
    {
        $link = rtrim(APP_URL, '/') . '/groups/invitations/accept?token=' . urlencode($token);
        $body = "You have been invited to join a group on TPT Transport.

"
              . "Accept the invitation: $link

"
              . "If you were not expecting this invitation you can ignore this email.";

        $sent = (new \TPT\Core\Mailer())->send($email, 'You are invited to a TPT Transport group', $body);
        if (!$sent) {
            error_log("[TPT] Group invitation email not delivered (group_id=$groupId)");
        }
        return $sent;
    }

    /**
     * True when the user passed a 2FA check within the window.
     * mfa_tokens.last_used_at is stamped on each successful MFA verification.
     */
    private function hasRecentTwoFactor($userId, $windowSeconds = 900)
    {
        $row = $this->db->fetchOne("
            SELECT EXTRACT(EPOCH FROM (NOW() - MAX(last_used_at))) AS age_seconds
            FROM mfa_tokens
            WHERE user_id = ? AND is_active = true
        ", [$userId]);

        return $row !== null && $row['age_seconds'] !== null && (float) $row['age_seconds'] <= $windowSeconds;
    }

    /**
     * Transfer balance within group
     */
    public function transferGroupBalance($userId, $groupId, $amount, $recipientId, $description = '')
    {
        $validation = $this->validateBalanceTransfer($userId, $groupId, $amount, $recipientId);

        if (!$validation['valid']) {
            $this->auditLogger->log('group_balance_transfer_failed', 'security', [
                'user_id' => $userId,
                'group_id' => $groupId,
                'amount' => $amount,
                'recipient_id' => $recipientId,
                'validation_errors' => $validation['errors'],
                'reason' => 'validation_failed'
            ]);

            return [
                'success' => false,
                'errors' => $validation['errors']
            ];
        }

        try {
            $this->db->beginTransaction();

            // Deduct from group balance
            $this->db->execute(
                "UPDATE balances SET available_amount = available_amount - ?, updated_at = ? WHERE group_id = ?",
                [$amount, date('c'), $groupId]
            );

            // Add to recipient's personal balance
            $recipientBalance = $this->db->fetchOne(
                "SELECT id FROM balances WHERE user_id = ? AND group_id IS NULL",
                [$recipientId]
            );

            if ($recipientBalance) {
                $this->db->execute(
                    "UPDATE balances SET amount = amount + ?, available_amount = available_amount + ?, updated_at = ? WHERE id = ?",
                    [$amount, $amount, date('c'), $recipientBalance['id']]
                );
            } else {
                // Create balance record for recipient
                $this->db->insert('balances', [
                    'user_id' => $recipientId,
                    'group_id' => null,
                    'currency' => 'USD',
                    'amount' => $amount,
                    'available_amount' => $amount,
                    'created_at' => date('c'),
                    'updated_at' => date('c')
                ]);
            }

            // Log the transaction
            $this->db->insert('transactions', [
                'user_id' => $recipientId,
                'group_id' => $groupId,
                'type' => 'transfer',
                'amount' => $amount,
                'currency' => 'USD',
                'description' => $description ?: 'Group balance transfer',
                'metadata' => json_encode([
                    'transfer_from_group' => $groupId,
                    'transferred_by' => $userId
                ]),
                'processed_at' => date('c'),
                'created_at' => date('c')
            ]);

            $this->db->commit();

            // Audit the transfer
            $this->auditLogger->log('group_balance_transferred', 'user_action', [
                'user_id' => $userId,
                'group_id' => $groupId,
                'recipient_id' => $recipientId,
                'amount' => $amount,
                'description' => $description,
                'action' => 'balance_transfer'
            ]);

            return [
                'success' => true,
                'warnings' => $validation['warnings']
            ];

        } catch (\Exception $e) {
            $this->db->rollback();

            $this->auditLogger->log('group_balance_transfer_error', 'system', [
                'user_id' => $userId,
                'group_id' => $groupId,
                'amount' => $amount,
                'recipient_id' => $recipientId,
                'error' => $e->getMessage(),
                'reason' => 'database_error'
            ]);

            return [
                'success' => false,
                'errors' => ['Failed to transfer balance: ' . $e->getMessage()]
            ];
        }
    }

    /**
     * Delete group with security validation
     */
    public function deleteGroup($userId, $groupId, $reason = '')
    {
        // Verify ownership
        $group = $this->db->fetchOne(
            "SELECT owner_id, name FROM groups WHERE id = ? AND is_active = true",
            [$groupId]
        );

        if (!$group || $group['owner_id'] !== $userId) {
            $this->auditLogger->log('group_deletion_failed', 'security', [
                'user_id' => $userId,
                'group_id' => $groupId,
                'reason' => 'not_owner'
            ]);

            return [
                'success' => false,
                'errors' => ['Only group owner can delete the group']
            ];
        }

        // Check for active balance
        $balance = $this->db->fetchOne(
            "SELECT available_amount FROM balances WHERE group_id = ?",
            [$groupId]
        );

        if ($balance && $balance['available_amount'] > 0) {
            return [
                'success' => false,
                'errors' => ['Cannot delete group with remaining balance. Transfer or spend balance first.']
            ];
        }

        try {
            $this->db->beginTransaction();

            // Mark group as deleted (soft delete)
            $this->db->update('groups', [
                'is_active' => false,
                'deleted_at' => date('c'),
                'deleted_by' => $userId,
                'deletion_reason' => $reason,
                'updated_at' => date('c')
            ], ['id' => $groupId]);

            // Mark all members as inactive
            $this->db->execute(
                "UPDATE group_members SET is_active = false, removed_at = ?, removed_by = ?, removal_reason = ? WHERE group_id = ?",
                [date('c'), $userId, 'Group deleted', $groupId]
            );

            // Cancel all pending invitations
            $this->db->execute(
                "UPDATE group_invitations SET status = 'cancelled', updated_at = ? WHERE group_id = ? AND status = 'pending'",
                [date('c'), $groupId]
            );

            $this->db->commit();

            // Audit the deletion
            $this->auditLogger->log('group_deleted', 'user_action', [
                'user_id' => $userId,
                'group_id' => $groupId,
                'group_name' => $group['name'],
                'reason' => $reason,
                'action' => 'delete_group'
            ]);

            return ['success' => true];

        } catch (\Exception $e) {
            $this->db->rollback();

            $this->auditLogger->log('group_deletion_error', 'system', [
                'user_id' => $userId,
                'group_id' => $groupId,
                'error' => $e->getMessage(),
                'reason' => 'database_error'
            ]);

            return [
                'success' => false,
                'errors' => ['Failed to delete group: ' . $e->getMessage()]
            ];
        }
    }

    /**
     * Helper methods for permission checks
     */
    private function canUserInviteToGroup($userId, $groupId)
    {
        $membership = $this->db->fetchOne(
            "SELECT role FROM group_members WHERE group_id = ? AND user_id = ? AND is_active = true",
            [$groupId, $userId]
        );

        if (!$membership) {
            return false;
        }

        // Owners and admins can invite
        return in_array($membership['role'], ['owner', 'admin']);
    }

    private function canUserAssignRole($userId, $groupId, $role)
    {
        if ($role === 'admin') {
            // Only owners can assign admin role
            $membership = $this->db->fetchOne(
                "SELECT role FROM group_members WHERE group_id = ? AND user_id = ? AND is_active = true",
                [$groupId, $userId]
            );

            return $membership && $membership['role'] === 'owner';
        }

        return true; // Anyone can assign member role
    }

    private function canUserRemoveMember($userId, $groupId, $memberId)
    {
        $userMembership = $this->db->fetchOne(
            "SELECT role FROM group_members WHERE group_id = ? AND user_id = ? AND is_active = true",
            [$groupId, $userId]
        );

        if (!$userMembership) {
            return false;
        }

        $targetMembership = $this->db->fetchOne(
            "SELECT role FROM group_members WHERE group_id = ? AND user_id = ? AND is_active = true",
            [$groupId, $memberId]
        );

        if (!$targetMembership) {
            return false;
        }

        // Owners can remove anyone except themselves
        if ($userMembership['role'] === 'owner' && $memberId !== $userId) {
            return true;
        }

        // Admins can remove members but not other admins or owners
        if ($userMembership['role'] === 'admin' && $targetMembership['role'] === 'member') {
            return true;
        }

        return false;
    }

    private function canUserTransferBalance($userId, $groupId)
    {
        $membership = $this->db->fetchOne(
            "SELECT role FROM group_members WHERE group_id = ? AND user_id = ? AND is_active = true",
            [$groupId, $userId]
        );

        if (!$membership) {
            return false;
        }

        // Owners and admins can transfer balance
        return in_array($membership['role'], ['owner', 'admin']);
    }

    private function detectGroupCreationFraud($userId, $groupData)
    {
        // Check for rapid group creation
        $recentGroups = $this->db->fetchValue(
            "SELECT COUNT(*) FROM groups WHERE owner_id = ? AND created_at > ?",
            [$userId, date('c', strtotime('-1 hour'))]
        );

        if ($recentGroups > 5) {
            return [
                'passed' => false,
                'reason' => 'Too many groups created recently'
            ];
        }

        // Check for suspicious group names
        $suspiciousPatterns = ['/test/i', '/fake/i', '/spam/i'];
        foreach ($suspiciousPatterns as $pattern) {
            if (preg_match($pattern, $groupData['name'])) {
                return [
                    'passed' => false,
                    'reason' => 'Suspicious group name detected'
                ];
            }
        }

        return ['passed' => true];
    }

    private function handleMemberRemovalBalance($groupId, $memberId)
    {
        // Check if member has any pending balance transfers
        // For now, this is a placeholder for balance handling logic
        // In a real implementation, you might redistribute remaining balance
        // or handle it according to business rules
    }

    /**
     * Configure security settings
     */
    public function configure($settings)
    {
        $this->config = array_merge($this->config, $settings);
    }

    /**
     * Get security statistics
     */
    public function getSecurityStatistics()
    {
        $stats = [];

        // Group creation statistics
        $stats['groups_created_today'] = $this->db->fetchValue(
            "SELECT COUNT(*) FROM groups WHERE created_at >= CURRENT_DATE"
        );

        // Failed operations
        $stats['failed_invitations_today'] = $this->db->fetchValue(
            "SELECT COUNT(*) FROM audit_logs WHERE event_type = 'group_invitation_failed' AND created_at >= CURRENT_DATE"
        );

        // Security incidents
        $stats['security_incidents_today'] = $this->db->fetchValue(
            "SELECT COUNT(*) FROM audit_logs WHERE event_category = 'security' AND created_at >= CURRENT_DATE"
        );

        return $stats;
    }
}
