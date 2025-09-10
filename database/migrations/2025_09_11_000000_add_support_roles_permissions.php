<?php

/**
 * Migration: Add Support Roles and Permissions to RBAC System
 * Creates support-specific roles and permissions for the customer support system
 */

class AddSupportRolesPermissions
{
    private $pdo;

    public function __construct($pdo)
    {
        $this->pdo = $pdo;
    }

    public function up()
    {
        $this->createSupportPermissions();
        $this->createSupportRoles();
        $this->assignPermissionsToRoles();
        $this->createSupportRoleAssignments();
    }

    private function createSupportPermissions()
    {
        $permissions = [
            // User Support Permissions
            [
                'name' => 'support.ticket.create',
                'description' => 'Create support tickets',
                'resource_type' => 'support_ticket',
                'action' => 'create'
            ],
            [
                'name' => 'support.ticket.view_own',
                'description' => 'View own support tickets',
                'resource_type' => 'support_ticket',
                'action' => 'read'
            ],
            [
                'name' => 'support.ticket.update_own',
                'description' => 'Update own support tickets',
                'resource_type' => 'support_ticket',
                'action' => 'update'
            ],
            [
                'name' => 'support.ticket.message.add',
                'description' => 'Add messages to own tickets',
                'resource_type' => 'support_ticket_message',
                'action' => 'create'
            ],
            [
                'name' => 'support.feedback.submit',
                'description' => 'Submit feedback for resolved tickets',
                'resource_type' => 'support_feedback',
                'action' => 'create'
            ],
            [
                'name' => 'support.knowledge_base.view',
                'description' => 'View knowledge base articles',
                'resource_type' => 'support_knowledge_base',
                'action' => 'read'
            ],

            // Support Agent Permissions
            [
                'name' => 'support.ticket.view_all',
                'description' => 'View all support tickets',
                'resource_type' => 'support_ticket',
                'action' => 'read'
            ],
            [
                'name' => 'support.ticket.assign',
                'description' => 'Assign tickets to agents',
                'resource_type' => 'support_ticket',
                'action' => 'assign'
            ],
            [
                'name' => 'support.ticket.update_assigned',
                'description' => 'Update assigned tickets',
                'resource_type' => 'support_ticket',
                'action' => 'update'
            ],
            [
                'name' => 'support.ticket.close',
                'description' => 'Close support tickets',
                'resource_type' => 'support_ticket',
                'action' => 'close'
            ],
            [
                'name' => 'support.ticket.escalate',
                'description' => 'Escalate support tickets',
                'resource_type' => 'support_ticket',
                'action' => 'escalate'
            ],
            [
                'name' => 'support.message.add_internal',
                'description' => 'Add internal messages to tickets',
                'resource_type' => 'support_ticket_message',
                'action' => 'create_internal'
            ],
            [
                'name' => 'support.agent.view_performance',
                'description' => 'View agent performance metrics',
                'resource_type' => 'support_agent',
                'action' => 'read_performance'
            ],
            [
                'name' => 'support.agent.manage_schedule',
                'description' => 'Manage agent schedules',
                'resource_type' => 'support_agent',
                'action' => 'manage_schedule'
            ],

            // Support Supervisor Permissions
            [
                'name' => 'support.supervisor.view_team',
                'description' => 'View team performance and tickets',
                'resource_type' => 'support_team',
                'action' => 'read'
            ],
            [
                'name' => 'support.supervisor.manage_agents',
                'description' => 'Manage support agents',
                'resource_type' => 'support_agent',
                'action' => 'manage'
            ],
            [
                'name' => 'support.supervisor.override_assignment',
                'description' => 'Override ticket assignments',
                'resource_type' => 'support_ticket',
                'action' => 'override_assign'
            ],
            [
                'name' => 'support.supervisor.view_analytics',
                'description' => 'View support analytics and reports',
                'resource_type' => 'support_analytics',
                'action' => 'read'
            ],
            [
                'name' => 'support.supervisor.manage_sla',
                'description' => 'Manage SLA policies',
                'resource_type' => 'support_sla',
                'action' => 'manage'
            ],

            // Support Admin Permissions
            [
                'name' => 'support.admin.manage_categories',
                'description' => 'Manage support categories',
                'resource_type' => 'support_category',
                'action' => 'manage'
            ],
            [
                'name' => 'support.admin.manage_tags',
                'description' => 'Manage support ticket tags',
                'resource_type' => 'support_tag',
                'action' => 'manage'
            ],
            [
                'name' => 'support.admin.manage_knowledge_base',
                'description' => 'Manage knowledge base articles',
                'resource_type' => 'support_knowledge_base',
                'action' => 'manage'
            ],
            [
                'name' => 'support.admin.manage_canned_responses',
                'description' => 'Manage canned responses',
                'resource_type' => 'support_canned_response',
                'action' => 'manage'
            ],
            [
                'name' => 'support.admin.bulk_operations',
                'description' => 'Perform bulk operations on tickets',
                'resource_type' => 'support_ticket',
                'action' => 'bulk'
            ],
            [
                'name' => 'support.admin.export_data',
                'description' => 'Export support data and reports',
                'resource_type' => 'support_data',
                'action' => 'export'
            ],
            [
                'name' => 'support.admin.system_configuration',
                'description' => 'Configure support system settings',
                'resource_type' => 'support_system',
                'action' => 'configure'
            ],

            // Support Quality Assurance Permissions
            [
                'name' => 'support.qa.review_tickets',
                'description' => 'Review and audit ticket resolutions',
                'resource_type' => 'support_ticket',
                'action' => 'review'
            ],
            [
                'name' => 'support.qa.view_all_messages',
                'description' => 'View all ticket messages including internal',
                'resource_type' => 'support_ticket_message',
                'action' => 'read_all'
            ],
            [
                'name' => 'support.qa.manage_feedback',
                'description' => 'Manage and analyze customer feedback',
                'resource_type' => 'support_feedback',
                'action' => 'manage'
            ],
            [
                'name' => 'support.qa.quality_reports',
                'description' => 'Generate quality assurance reports',
                'resource_type' => 'support_quality',
                'action' => 'report'
            ]
        ];

        $stmt = $this->pdo->prepare("
            INSERT INTO permissions (name, description, resource_type, action, created_at, updated_at)
            VALUES (?, ?, ?, ?, NOW(), NOW())
            ON CONFLICT (name) DO NOTHING
        ");

        foreach ($permissions as $permission) {
            $stmt->execute([
                $permission['name'],
                $permission['description'],
                $permission['resource_type'],
                $permission['action']
            ]);
        }
    }

    private function createSupportRoles()
    {
        $roles = [
            [
                'name' => 'support_user',
                'description' => 'Basic user with support ticket access',
                'is_system_role' => true,
                'hierarchy_level' => 1
            ],
            [
                'name' => 'support_agent',
                'description' => 'Support agent who can handle tickets',
                'is_system_role' => true,
                'hierarchy_level' => 10
            ],
            [
                'name' => 'support_supervisor',
                'description' => 'Support supervisor with team management capabilities',
                'is_system_role' => true,
                'hierarchy_level' => 20
            ],
            [
                'name' => 'support_admin',
                'description' => 'Support administrator with full system access',
                'is_system_role' => true,
                'hierarchy_level' => 30
            ],
            [
                'name' => 'support_qa',
                'description' => 'Quality assurance specialist for support tickets',
                'is_system_role' => true,
                'hierarchy_level' => 15
            ],
            [
                'name' => 'support_agent_senior',
                'description' => 'Senior support agent with additional permissions',
                'is_system_role' => true,
                'hierarchy_level' => 12
            ],
            [
                'name' => 'support_agent_specialist',
                'description' => 'Specialized support agent for specific categories',
                'is_system_role' => true,
                'hierarchy_level' => 11
            ]
        ];

        $stmt = $this->pdo->prepare("
            INSERT INTO roles (name, description, is_system_role, hierarchy_level, created_at, updated_at)
            VALUES (?, ?, ?, ?, NOW(), NOW())
            ON CONFLICT (name) DO NOTHING
        ");

        foreach ($roles as $role) {
            $stmt->execute([
                $role['name'],
                $role['description'],
                $role['is_system_role'],
                $role['hierarchy_level']
            ]);
        }
    }

    private function assignPermissionsToRoles()
    {
        $rolePermissions = [
            // Support User - Basic permissions
            'support_user' => [
                'support.ticket.create',
                'support.ticket.view_own',
                'support.ticket.update_own',
                'support.ticket.message.add',
                'support.feedback.submit',
                'support.knowledge_base.view'
            ],

            // Support Agent - Core agent permissions
            'support_agent' => [
                'support.ticket.view_all',
                'support.ticket.assign',
                'support.ticket.update_assigned',
                'support.ticket.close',
                'support.ticket.escalate',
                'support.message.add_internal',
                'support.agent.view_performance',
                'support.agent.manage_schedule',
                // Inherits all user permissions
                'support.ticket.create',
                'support.ticket.view_own',
                'support.ticket.update_own',
                'support.ticket.message.add',
                'support.feedback.submit',
                'support.knowledge_base.view'
            ],

            // Senior Support Agent - Enhanced permissions
            'support_agent_senior' => [
                'support.ticket.view_all',
                'support.ticket.assign',
                'support.ticket.update_assigned',
                'support.ticket.close',
                'support.ticket.escalate',
                'support.message.add_internal',
                'support.agent.view_performance',
                'support.agent.manage_schedule',
                'support.supervisor.view_team', // Can view team performance
                // Inherits all user permissions
                'support.ticket.create',
                'support.ticket.view_own',
                'support.ticket.update_own',
                'support.ticket.message.add',
                'support.feedback.submit',
                'support.knowledge_base.view'
            ],

            // Support Agent Specialist - Category-specific permissions
            'support_agent_specialist' => [
                'support.ticket.view_all',
                'support.ticket.assign',
                'support.ticket.update_assigned',
                'support.ticket.close',
                'support.ticket.escalate',
                'support.message.add_internal',
                'support.agent.view_performance',
                'support.agent.manage_schedule',
                // Inherits all user permissions
                'support.ticket.create',
                'support.ticket.view_own',
                'support.ticket.update_own',
                'support.ticket.message.add',
                'support.feedback.submit',
                'support.knowledge_base.view'
            ],

            // Support Supervisor - Team management
            'support_supervisor' => [
                'support.supervisor.view_team',
                'support.supervisor.manage_agents',
                'support.supervisor.override_assignment',
                'support.supervisor.view_analytics',
                'support.supervisor.manage_sla',
                'support.ticket.view_all',
                'support.ticket.assign',
                'support.ticket.update_assigned',
                'support.ticket.close',
                'support.ticket.escalate',
                'support.message.add_internal',
                'support.agent.view_performance',
                'support.agent.manage_schedule',
                // Inherits all user permissions
                'support.ticket.create',
                'support.ticket.view_own',
                'support.ticket.update_own',
                'support.ticket.message.add',
                'support.feedback.submit',
                'support.knowledge_base.view'
            ],

            // Support Admin - Full system access
            'support_admin' => [
                'support.admin.manage_categories',
                'support.admin.manage_tags',
                'support.admin.manage_knowledge_base',
                'support.admin.manage_canned_responses',
                'support.admin.bulk_operations',
                'support.admin.export_data',
                'support.admin.system_configuration',
                'support.supervisor.view_team',
                'support.supervisor.manage_agents',
                'support.supervisor.override_assignment',
                'support.supervisor.view_analytics',
                'support.supervisor.manage_sla',
                'support.ticket.view_all',
                'support.ticket.assign',
                'support.ticket.update_assigned',
                'support.ticket.close',
                'support.ticket.escalate',
                'support.message.add_internal',
                'support.agent.view_performance',
                'support.agent.manage_schedule',
                // Inherits all user permissions
                'support.ticket.create',
                'support.ticket.view_own',
                'support.ticket.update_own',
                'support.ticket.message.add',
                'support.feedback.submit',
                'support.knowledge_base.view'
            ],

            // Support QA - Quality assurance
            'support_qa' => [
                'support.qa.review_tickets',
                'support.qa.view_all_messages',
                'support.qa.manage_feedback',
                'support.qa.quality_reports',
                'support.ticket.view_all',
                'support.supervisor.view_analytics',
                // Inherits all user permissions
                'support.ticket.create',
                'support.ticket.view_own',
                'support.ticket.update_own',
                'support.ticket.message.add',
                'support.feedback.submit',
                'support.knowledge_base.view'
            ]
        ];

        // Insert role-permission relationships
        $stmt = $this->pdo->prepare("
            INSERT INTO role_permissions (role_id, permission_id, created_at)
            SELECT r.id, p.id, NOW()
            FROM roles r, permissions p
            WHERE r.name = ? AND p.name = ?
            ON CONFLICT (role_id, permission_id) DO NOTHING
        ");

        foreach ($rolePermissions as $roleName => $permissions) {
            foreach ($permissions as $permissionName) {
                $stmt->execute([$roleName, $permissionName]);
            }
        }
    }

    private function createSupportRoleAssignments()
    {
        // Create default support agent role assignments for existing support agents
        $stmt = $this->pdo->prepare("
            INSERT INTO user_roles (user_id, role_id, assigned_by, created_at)
            SELECT DISTINCT
                sa.user_id,
                r.id,
                (SELECT id FROM users WHERE email = 'admin@tpt.com' LIMIT 1),
                NOW()
            FROM support_agents sa
            CROSS JOIN roles r
            WHERE r.name = 'support_agent'
            ON CONFLICT (user_id, role_id) DO NOTHING
        ");

        $stmt->execute();

        // Create default support user role for all regular users
        $stmt = $this->pdo->prepare("
            INSERT INTO user_roles (user_id, role_id, assigned_by, created_at)
            SELECT DISTINCT
                u.id,
                r.id,
                (SELECT id FROM users WHERE email = 'admin@tpt.com' LIMIT 1),
                NOW()
            FROM users u
            CROSS JOIN roles r
            WHERE r.name = 'support_user'
            AND u.id NOT IN (
                SELECT user_id FROM support_agents
            )
            ON CONFLICT (user_id, role_id) DO NOTHING
        ");

        $stmt->execute();
    }

    public function down()
    {
        // Remove support-related role assignments
        $this->pdo->exec("
            DELETE FROM user_roles
            WHERE role_id IN (
                SELECT id FROM roles WHERE name LIKE 'support_%'
            )
        ");

        // Remove support-related role permissions
        $this->pdo->exec("
            DELETE FROM role_permissions
            WHERE permission_id IN (
                SELECT id FROM permissions WHERE name LIKE 'support.%'
            )
        ");

        // Remove support permissions
        $this->pdo->exec("
            DELETE FROM permissions WHERE name LIKE 'support.%'
        ");

        // Remove support roles
        $this->pdo->exec("
            DELETE FROM roles WHERE name LIKE 'support_%'
        ");
    }
}
