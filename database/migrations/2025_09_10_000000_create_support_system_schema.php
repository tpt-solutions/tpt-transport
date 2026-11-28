<?php

/**
 * Migration: Create Support System Schema
 * Creates all necessary tables for the customer support ticketing system
 */

class CreateSupportSystemSchema
{
    private $pdo;

    public function __construct($pdo = null)
    {
        // The migrator constructs migrations without arguments
        $this->pdo = $pdo ?? \TPT\Core\Database::getInstance()->getPdo();
    }

    public function up()
    {
        $this->createSupportCategoriesTable();
        $this->createSupportTicketsTable();
        $this->createSupportTicketMessagesTable();
        $this->createSupportTicketAttachmentsTable();
        $this->createSupportTicketTagsTable();
        $this->createSupportTicketTagRelationsTable();
        $this->createSupportAgentsTable();
        $this->createSupportAgentSkillsTable();
        $this->createSupportTicketAssignmentsTable();
        $this->createSupportTicketEscalationsTable();
        $this->createSupportSlaPoliciesTable();
        $this->createSupportTicketSlaTrackingTable();
        $this->createSupportKnowledgeBaseTable();
        $this->createSupportCannedResponsesTable();
        $this->createSupportTicketFeedbackTable();
        $this->createSupportAnalyticsTable();
        $this->createSupportAgentSchedulesTable();
        $this->createSupportTeamConfigurationsTable();

        $this->createIndexes();
        $this->insertDefaultData();
    }

    private function createSupportCategoriesTable()
    {
        $sql = "
            CREATE TABLE IF NOT EXISTS support_categories (
                id UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
                name VARCHAR(100) UNIQUE NOT NULL,
                description TEXT,
                parent_id UUID REFERENCES support_categories(id) ON DELETE CASCADE,
                display_order INTEGER DEFAULT 0,
                is_active BOOLEAN DEFAULT true,
                icon VARCHAR(50),
                color VARCHAR(7),
                auto_assignment_enabled BOOLEAN DEFAULT true,
                default_priority VARCHAR(20) DEFAULT 'medium' CHECK (default_priority IN ('low', 'medium', 'high', 'urgent')),
                sla_hours INTEGER DEFAULT 24,
                created_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP
            );
        ";
        $this->pdo->exec($sql);
    }

    private function createSupportTicketsTable()
    {
        $sql = "
            CREATE TABLE IF NOT EXISTS support_tickets (
                id UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
                ticket_number VARCHAR(20) UNIQUE NOT NULL,
                user_id UUID NOT NULL REFERENCES users(id) ON DELETE CASCADE,
                category_id UUID REFERENCES support_categories(id) ON DELETE SET NULL,
                subject VARCHAR(255) NOT NULL,
                description TEXT NOT NULL,
                status VARCHAR(30) DEFAULT 'open' CHECK (status IN ('open', 'in_progress', 'waiting_for_user', 'waiting_for_admin', 'resolved', 'closed', 'escalated')),
                priority VARCHAR(20) DEFAULT 'medium' CHECK (priority IN ('low', 'medium', 'high', 'urgent')),
                assigned_agent_id UUID REFERENCES users(id) ON DELETE SET NULL,
                created_by UUID NOT NULL REFERENCES users(id),
                resolved_at TIMESTAMP WITH TIME ZONE,
                closed_at TIMESTAMP WITH TIME ZONE,
                last_activity_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP,
                due_date TIMESTAMP WITH TIME ZONE,
                source VARCHAR(50) DEFAULT 'web' CHECK (source IN ('web', 'mobile', 'email', 'chat', 'api')),
                device_info JSONB,
                user_location JSONB,
                metadata JSONB,
                is_archived BOOLEAN DEFAULT false,
                created_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP
            );
        ";
        $this->pdo->exec($sql);
    }

    private function createSupportTicketMessagesTable()
    {
        $sql = "
            CREATE TABLE IF NOT EXISTS support_ticket_messages (
                id UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
                ticket_id UUID NOT NULL REFERENCES support_tickets(id) ON DELETE CASCADE,
                user_id UUID REFERENCES users(id) ON DELETE CASCADE,
                message TEXT NOT NULL,
                message_type VARCHAR(20) DEFAULT 'text' CHECK (message_type IN ('text', 'system', 'internal_note', 'email')),
                is_internal BOOLEAN DEFAULT false,
                is_read BOOLEAN DEFAULT false,
                read_at TIMESTAMP WITH TIME ZONE,
                attachments JSONB DEFAULT '[]',
                metadata JSONB,
                created_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP
            );
        ";
        $this->pdo->exec($sql);
    }

    private function createSupportTicketAttachmentsTable()
    {
        $sql = "
            CREATE TABLE IF NOT EXISTS support_ticket_attachments (
                id UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
                ticket_id UUID NOT NULL REFERENCES support_tickets(id) ON DELETE CASCADE,
                message_id UUID REFERENCES support_ticket_messages(id) ON DELETE CASCADE,
                filename VARCHAR(255) NOT NULL,
                original_filename VARCHAR(255) NOT NULL,
                file_path VARCHAR(500) NOT NULL,
                file_size INTEGER NOT NULL,
                mime_type VARCHAR(100) NOT NULL,
                uploaded_by UUID NOT NULL REFERENCES users(id),
                is_deleted BOOLEAN DEFAULT false,
                created_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP
            );
        ";
        $this->pdo->exec($sql);
    }

    private function createSupportTicketTagsTable()
    {
        $sql = "
            CREATE TABLE IF NOT EXISTS support_ticket_tags (
                id UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
                name VARCHAR(50) UNIQUE NOT NULL,
                color VARCHAR(7) DEFAULT '#007bff',
                description TEXT,
                is_system_tag BOOLEAN DEFAULT false,
                created_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP
            );
        ";
        $this->pdo->exec($sql);
    }

    private function createSupportTicketTagRelationsTable()
    {
        $sql = "
            CREATE TABLE IF NOT EXISTS support_ticket_tag_relations (
                id UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
                ticket_id UUID NOT NULL REFERENCES support_tickets(id) ON DELETE CASCADE,
                tag_id UUID NOT NULL REFERENCES support_ticket_tags(id) ON DELETE CASCADE,
                added_by UUID NOT NULL REFERENCES users(id),
                created_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP,
                UNIQUE(ticket_id, tag_id)
            );
        ";
        $this->pdo->exec($sql);
    }

    private function createSupportAgentsTable()
    {
        $sql = "
            CREATE TABLE IF NOT EXISTS support_agents (
                id UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
                user_id UUID NOT NULL REFERENCES users(id) ON DELETE CASCADE,
                is_active BOOLEAN DEFAULT true,
                max_concurrent_tickets INTEGER DEFAULT 10,
                current_ticket_count INTEGER DEFAULT 0,
                total_tickets_handled INTEGER DEFAULT 0,
                average_response_time INTEGER DEFAULT 0, -- in minutes
                average_resolution_time INTEGER DEFAULT 0, -- in minutes
                satisfaction_rating DECIMAL(3,2) DEFAULT 0.00,
                skills JSONB DEFAULT '[]',
                working_hours JSONB DEFAULT '{\"monday\": {\"start\": \"09:00\", \"end\": \"17:00\"}, \"tuesday\": {\"start\": \"09:00\", \"end\": \"17:00\"}, \"wednesday\": {\"start\": \"09:00\", \"end\": \"17:00\"}, \"thursday\": {\"start\": \"09:00\", \"end\": \"17:00\"}, \"friday\": {\"start\": \"09:00\", \"end\": \"17:00\"}}',
                timezone VARCHAR(50) DEFAULT 'UTC',
                languages TEXT[] DEFAULT ARRAY['en'],
                signature TEXT,
                auto_assignment_enabled BOOLEAN DEFAULT true,
                created_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP
            );
        ";
        $this->pdo->exec($sql);
    }

    private function createSupportAgentSkillsTable()
    {
        $sql = "
            CREATE TABLE IF NOT EXISTS support_agent_skills (
                id UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
                agent_id UUID NOT NULL REFERENCES support_agents(id) ON DELETE CASCADE,
                skill_name VARCHAR(100) NOT NULL,
                proficiency_level INTEGER DEFAULT 1 CHECK (proficiency_level BETWEEN 1 AND 5),
                is_certified BOOLEAN DEFAULT false,
                created_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP,
                UNIQUE(agent_id, skill_name)
            );
        ";
        $this->pdo->exec($sql);
    }

    private function createSupportTicketAssignmentsTable()
    {
        $sql = "
            CREATE TABLE IF NOT EXISTS support_ticket_assignments (
                id UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
                ticket_id UUID NOT NULL REFERENCES support_tickets(id) ON DELETE CASCADE,
                agent_id UUID NOT NULL REFERENCES support_agents(id) ON DELETE CASCADE,
                assigned_by UUID NOT NULL REFERENCES users(id),
                assigned_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP,
                unassigned_at TIMESTAMP WITH TIME ZONE,
                unassigned_by UUID REFERENCES users(id),
                assignment_reason TEXT,
                notes TEXT,
                created_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP
            );
        ";
        $this->pdo->exec($sql);
    }

    private function createSupportTicketEscalationsTable()
    {
        $sql = "
            CREATE TABLE IF NOT EXISTS support_ticket_escalations (
                id UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
                ticket_id UUID NOT NULL REFERENCES support_tickets(id) ON DELETE CASCADE,
                escalated_by UUID NOT NULL REFERENCES users(id),
                previous_agent_id UUID REFERENCES support_agents(id),
                escalated_to_agent_id UUID REFERENCES support_agents(id),
                escalation_reason TEXT NOT NULL,
                escalation_level VARCHAR(20) DEFAULT 'level_1' CHECK (escalation_level IN ('level_1', 'level_2', 'level_3', 'management')),
                priority_before VARCHAR(20),
                priority_after VARCHAR(20),
                escalated_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP,
                resolved_at TIMESTAMP WITH TIME ZONE,
                created_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP
            );
        ";
        $this->pdo->exec($sql);
    }

    private function createSupportSlaPoliciesTable()
    {
        $sql = "
            CREATE TABLE IF NOT EXISTS support_sla_policies (
                id UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
                name VARCHAR(100) NOT NULL,
                description TEXT,
                category_id UUID REFERENCES support_categories(id) ON DELETE CASCADE,
                priority VARCHAR(20) NOT NULL CHECK (priority IN ('low', 'medium', 'high', 'urgent')),
                response_time_hours INTEGER NOT NULL,
                resolution_time_hours INTEGER NOT NULL,
                business_hours_only BOOLEAN DEFAULT true,
                is_active BOOLEAN DEFAULT true,
                created_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP
            );
        ";
        $this->pdo->exec($sql);
    }

    private function createSupportTicketSlaTrackingTable()
    {
        $sql = "
            CREATE TABLE IF NOT EXISTS support_ticket_sla_tracking (
                id UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
                ticket_id UUID NOT NULL REFERENCES support_tickets(id) ON DELETE CASCADE,
                sla_policy_id UUID REFERENCES support_sla_policies(id),
                first_response_deadline TIMESTAMP WITH TIME ZONE,
                resolution_deadline TIMESTAMP WITH TIME ZONE,
                first_response_at TIMESTAMP WITH TIME ZONE,
                is_response_sla_breached BOOLEAN DEFAULT false,
                is_resolution_sla_breached BOOLEAN DEFAULT false,
                response_sla_breached_at TIMESTAMP WITH TIME ZONE,
                resolution_sla_breached_at TIMESTAMP WITH TIME ZONE,
                created_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP
            );
        ";
        $this->pdo->exec($sql);
    }

    private function createSupportKnowledgeBaseTable()
    {
        $sql = "
            CREATE TABLE IF NOT EXISTS support_knowledge_base (
                id UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
                title VARCHAR(255) NOT NULL,
                content TEXT NOT NULL,
                category_id UUID REFERENCES support_categories(id) ON DELETE SET NULL,
                tags TEXT[] DEFAULT ARRAY[]::TEXT[],
                is_published BOOLEAN DEFAULT true,
                view_count INTEGER DEFAULT 0,
                helpful_count INTEGER DEFAULT 0,
                not_helpful_count INTEGER DEFAULT 0,
                created_by UUID NOT NULL REFERENCES users(id),
                last_updated_by UUID REFERENCES users(id),
                created_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP
            );
        ";
        $this->pdo->exec($sql);
    }

    private function createSupportCannedResponsesTable()
    {
        $sql = "
            CREATE TABLE IF NOT EXISTS support_canned_responses (
                id UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
                title VARCHAR(255) NOT NULL,
                content TEXT NOT NULL,
                category_id UUID REFERENCES support_categories(id) ON DELETE SET NULL,
                tags TEXT[] DEFAULT ARRAY[]::TEXT[],
                shortcut VARCHAR(50) UNIQUE,
                is_active BOOLEAN DEFAULT true,
                usage_count INTEGER DEFAULT 0,
                created_by UUID NOT NULL REFERENCES users(id),
                created_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP
            );
        ";
        $this->pdo->exec($sql);
    }

    private function createSupportTicketFeedbackTable()
    {
        $sql = "
            CREATE TABLE IF NOT EXISTS support_ticket_feedback (
                id UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
                ticket_id UUID NOT NULL REFERENCES support_tickets(id) ON DELETE CASCADE,
                user_id UUID NOT NULL REFERENCES users(id),
                rating INTEGER NOT NULL CHECK (rating BETWEEN 1 AND 5),
                feedback TEXT,
                would_recommend BOOLEAN,
                resolution_satisfaction VARCHAR(20) CHECK (resolution_satisfaction IN ('very_satisfied', 'satisfied', 'neutral', 'dissatisfied', 'very_dissatisfied')),
                response_time_satisfaction VARCHAR(20) CHECK (response_time_satisfaction IN ('very_satisfied', 'satisfied', 'neutral', 'dissatisfied', 'very_dissatisfied')),
                additional_comments TEXT,
                created_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP
            );
        ";
        $this->pdo->exec($sql);
    }

    private function createSupportAnalyticsTable()
    {
        $sql = "
            CREATE TABLE IF NOT EXISTS support_analytics (
                id UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
                date DATE NOT NULL,
                metric_type VARCHAR(50) NOT NULL,
                metric_value INTEGER NOT NULL,
                category_id UUID REFERENCES support_categories(id),
                agent_id UUID REFERENCES support_agents(id),
                metadata JSONB,
                created_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP,
                UNIQUE(date, metric_type, category_id, agent_id)
            );
        ";
        $this->pdo->exec($sql);
    }

    private function createSupportAgentSchedulesTable()
    {
        $sql = "
            CREATE TABLE IF NOT EXISTS support_agent_schedules (
                id UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
                agent_id UUID NOT NULL REFERENCES support_agents(id) ON DELETE CASCADE,
                day_of_week INTEGER NOT NULL CHECK (day_of_week BETWEEN 0 AND 6), -- 0 = Sunday, 6 = Saturday
                start_time TIME NOT NULL,
                end_time TIME NOT NULL,
                is_available BOOLEAN DEFAULT true,
                timezone VARCHAR(50) DEFAULT 'UTC',
                created_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP,
                UNIQUE(agent_id, day_of_week)
            );
        ";
        $this->pdo->exec($sql);
    }

    private function createSupportTeamConfigurationsTable()
    {
        $sql = "
            CREATE TABLE IF NOT EXISTS support_team_configurations (
                id UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
                team_name VARCHAR(100) NOT NULL,
                description TEXT,
                leader_id UUID REFERENCES users(id),
                member_ids UUID[] DEFAULT ARRAY[]::UUID[],
                auto_assignment_rules JSONB DEFAULT '{}',
                working_hours JSONB DEFAULT '{}',
                notification_settings JSONB DEFAULT '{}',
                is_active BOOLEAN DEFAULT true,
                created_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP
            );
        ";
        $this->pdo->exec($sql);
    }

    private function createIndexes()
    {
        $indexes = [
            "CREATE INDEX IF NOT EXISTS idx_support_tickets_user_id ON support_tickets(user_id)",
            "CREATE INDEX IF NOT EXISTS idx_support_tickets_status ON support_tickets(status)",
            "CREATE INDEX IF NOT EXISTS idx_support_tickets_priority ON support_tickets(priority)",
            "CREATE INDEX IF NOT EXISTS idx_support_tickets_assigned_agent ON support_tickets(assigned_agent_id)",
            "CREATE INDEX IF NOT EXISTS idx_support_tickets_created_at ON support_tickets(created_at)",
            "CREATE INDEX IF NOT EXISTS idx_support_tickets_last_activity ON support_tickets(last_activity_at)",
            "CREATE INDEX IF NOT EXISTS idx_support_tickets_category ON support_tickets(category_id)",
            "CREATE INDEX IF NOT EXISTS idx_support_ticket_messages_ticket_id ON support_ticket_messages(ticket_id)",
            "CREATE INDEX IF NOT EXISTS idx_support_ticket_messages_created_at ON support_ticket_messages(created_at)",
            "CREATE INDEX IF NOT EXISTS idx_support_ticket_attachments_ticket_id ON support_ticket_attachments(ticket_id)",
            "CREATE INDEX IF NOT EXISTS idx_support_ticket_tag_relations_ticket_id ON support_ticket_tag_relations(ticket_id)",
            "CREATE INDEX IF NOT EXISTS idx_support_ticket_tag_relations_tag_id ON support_ticket_tag_relations(tag_id)",
            "CREATE INDEX IF NOT EXISTS idx_support_agents_user_id ON support_agents(user_id)",
            "CREATE INDEX IF NOT EXISTS idx_support_agents_active ON support_agents(is_active)",
            "CREATE INDEX IF NOT EXISTS idx_support_ticket_assignments_ticket_id ON support_ticket_assignments(ticket_id)",
            "CREATE INDEX IF NOT EXISTS idx_support_ticket_assignments_agent_id ON support_ticket_assignments(agent_id)",
            "CREATE INDEX IF NOT EXISTS idx_support_ticket_escalations_ticket_id ON support_ticket_escalations(ticket_id)",
            "CREATE INDEX IF NOT EXISTS idx_support_sla_policies_category_priority ON support_sla_policies(category_id, priority)",
            "CREATE INDEX IF NOT EXISTS idx_support_ticket_sla_tracking_ticket_id ON support_ticket_sla_tracking(ticket_id)",
            "CREATE INDEX IF NOT EXISTS idx_support_knowledge_base_category ON support_knowledge_base(category_id)",
            "CREATE INDEX IF NOT EXISTS idx_support_knowledge_base_published ON support_knowledge_base(is_published)",
            "CREATE INDEX IF NOT EXISTS idx_support_canned_responses_category ON support_canned_responses(category_id)",
            "CREATE INDEX IF NOT EXISTS idx_support_canned_responses_active ON support_canned_responses(is_active)",
            "CREATE INDEX IF NOT EXISTS idx_support_ticket_feedback_ticket_id ON support_ticket_feedback(ticket_id)",
            "CREATE INDEX IF NOT EXISTS idx_support_analytics_date_type ON support_analytics(date, metric_type)",
            "CREATE INDEX IF NOT EXISTS idx_support_agent_schedules_agent_day ON support_agent_schedules(agent_id, day_of_week)",
            "CREATE INDEX IF NOT EXISTS idx_support_categories_parent ON support_categories(parent_id)",
            "CREATE INDEX IF NOT EXISTS idx_support_categories_active ON support_categories(is_active)"
        ];

        foreach ($indexes as $index) {
            $this->pdo->exec($index);
        }
    }

    private function insertDefaultData()
    {
        // Insert default support categories
        // Parents are referenced by name: ids are UUIDs, so they are not known in advance.
        $categories = [
            ['General Inquiry', 'General questions and information requests', null, 1, '#007bff'],
            ['Technical Support', 'Technical issues and bugs', null, 2, '#28a745'],
            ['Billing & Payments', 'Payment and billing related issues', null, 3, '#ffc107'],
            ['Account Issues', 'Login, password, and account management', null, 4, '#dc3545'],
            ['Feature Requests', 'Suggestions for new features', null, 5, '#6f42c1'],
            ['Mobile App', 'Mobile application specific issues', 'Technical Support', 6, '#17a2b8'],
            ['Web Platform', 'Web platform specific issues', 'Technical Support', 7, '#fd7e14'],
            ['API Integration', 'API and integration related issues', 'Technical Support', 8, '#e83e8c']
        ];

        $findCategory = $this->pdo->prepare("SELECT id FROM support_categories WHERE name = ?");
        $insertCategory = $this->pdo->prepare("
            INSERT INTO support_categories (name, description, parent_id, display_order, color)
            VALUES (?, ?, ?, ?, ?)
            ON CONFLICT (name) DO NOTHING
        ");

        foreach ($categories as [$name, $description, $parentName, $order, $color]) {
            $parentId = null;
            if ($parentName !== null) {
                $findCategory->execute([$parentName]);
                $parentId = $findCategory->fetchColumn() ?: null;
            }
            $insertCategory->execute([$name, $description, $parentId, $order, $color]);
        }

        $categoryIds = [];
        foreach ($categories as [$name]) {
            $findCategory->execute([$name]);
            $categoryIds[$name] = $findCategory->fetchColumn();
        }

        // Insert default SLA policies: [category name, priority, response hours, resolution hours]
        $slaPolicies = [
            ['General Inquiry', 'low', 48, 168],
            ['General Inquiry', 'medium', 24, 72],
            ['General Inquiry', 'high', 12, 48],
            ['General Inquiry', 'urgent', 2, 8],
            ['Technical Support', 'low', 24, 120],
            ['Technical Support', 'medium', 12, 72],
            ['Technical Support', 'high', 4, 24],
            ['Technical Support', 'urgent', 1, 4],
            ['Billing & Payments', 'low', 24, 72],
            ['Billing & Payments', 'medium', 12, 48],
            ['Billing & Payments', 'high', 6, 24],
            ['Billing & Payments', 'urgent', 2, 8]
        ];

        $stmt = $this->pdo->prepare("
            INSERT INTO support_sla_policies (name, category_id, priority, response_time_hours, resolution_time_hours)
            VALUES (?, ?, ?, ?, ?)
            ON CONFLICT DO NOTHING
        ");

        foreach ($slaPolicies as [$categoryName, $priority, $responseHours, $resolutionHours]) {
            $stmt->execute([
                "$categoryName - $priority",
                $categoryIds[$categoryName],
                $priority,
                $responseHours,
                $resolutionHours,
            ]);
        }

        // Insert default system tags
        $tags = [
            ['urgent', '#dc3545', 'Requires immediate attention'],
            ['bug', '#28a745', 'Software bug or error'],
            ['feature', '#6f42c1', 'Feature request or enhancement'],
            ['refund', '#ffc107', 'Refund related issue'],
            ['account', '#007bff', 'Account management issue'],
            ['payment', '#fd7e14', 'Payment processing issue'],
            ['mobile', '#17a2b8', 'Mobile app specific'],
            ['web', '#e83e8c', 'Web platform specific']
        ];

        $stmt = $this->pdo->prepare("
            INSERT INTO support_ticket_tags (name, color, description, is_system_tag)
            VALUES (?, ?, ?, true)
            ON CONFLICT (name) DO NOTHING
        ");

        foreach ($tags as $tag) {
            $stmt->execute($tag);
        }
    }

    public function down()
    {
        $tables = [
            'support_team_configurations',
            'support_agent_schedules',
            'support_analytics',
            'support_ticket_feedback',
            'support_canned_responses',
            'support_knowledge_base',
            'support_ticket_sla_tracking',
            'support_sla_policies',
            'support_ticket_escalations',
            'support_ticket_assignments',
            'support_agent_skills',
            'support_agents',
            'support_ticket_tag_relations',
            'support_ticket_tags',
            'support_ticket_attachments',
            'support_ticket_messages',
            'support_tickets',
            'support_categories'
        ];

        foreach ($tables as $table) {
            $this->pdo->exec("DROP TABLE IF EXISTS {$table} CASCADE");
        }
    }
}
