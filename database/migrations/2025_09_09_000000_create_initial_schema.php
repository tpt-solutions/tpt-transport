<?php

use TPT\Core\Database;

/**
 * Initial schema migration
 * Creates all base tables for TPT Transport
 */
class CreateInitialSchema
{
    private $db;

    public function __construct()
    {
        $this->db = Database::getInstance();
    }

    public function up()
    {
        // Enable necessary extensions
        $this->db->execute("CREATE EXTENSION IF NOT EXISTS \"uuid-ossp\"");
        $this->db->execute("CREATE EXTENSION IF NOT EXISTS \"postgis\"");

        // Users table
        $this->db->execute("
            CREATE TABLE users (
                id UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
                email VARCHAR(255) UNIQUE NOT NULL,
                password_hash VARCHAR(255) NOT NULL,
                first_name VARCHAR(100),
                last_name VARCHAR(100),
                phone VARCHAR(20),
                date_of_birth DATE,
                profile_image_url VARCHAR(500),
                is_active BOOLEAN DEFAULT true,
                email_verified BOOLEAN DEFAULT false,
                phone_verified BOOLEAN DEFAULT false,
                created_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP,
                last_login_at TIMESTAMP WITH TIME ZONE
            )
        ");

        // User roles for RBAC
        $this->db->execute("
            CREATE TABLE roles (
                id UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
                name VARCHAR(50) UNIQUE NOT NULL,
                description TEXT,
                is_system_role BOOLEAN DEFAULT false,
                hierarchy_level INTEGER DEFAULT 0,
                created_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP
            )
        ");

        // User role assignments
        $this->db->execute("
            CREATE TABLE user_roles (
                id UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
                user_id UUID NOT NULL REFERENCES users(id) ON DELETE CASCADE,
                role_id UUID NOT NULL REFERENCES roles(id) ON DELETE CASCADE,
                assigned_by UUID REFERENCES users(id),
                assigned_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP,
                UNIQUE(user_id, role_id)
            )
        ");

        // Permissions
        $this->db->execute("
            CREATE TABLE permissions (
                id UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
                name VARCHAR(100) UNIQUE NOT NULL,
                description TEXT,
                resource VARCHAR(100) NOT NULL,
                action VARCHAR(50) NOT NULL,
                created_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP
            )
        ");

        // Role permissions
        $this->db->execute("
            CREATE TABLE role_permissions (
                id UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
                role_id UUID NOT NULL REFERENCES roles(id) ON DELETE CASCADE,
                permission_id UUID NOT NULL REFERENCES permissions(id) ON DELETE CASCADE,
                created_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP,
                UNIQUE(role_id, permission_id)
            )
        ");

        // Groups (Family/Company accounts)
        $this->db->execute("
            CREATE TABLE groups (
                id UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
                name VARCHAR(255) NOT NULL,
                type VARCHAR(20) NOT NULL CHECK (type IN ('family', 'company')),
                owner_id UUID NOT NULL REFERENCES users(id) ON DELETE CASCADE,
                description TEXT,
                max_members INTEGER DEFAULT 10,
                is_active BOOLEAN DEFAULT true,
                created_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP
            )
        ");

        // Group members
        $this->db->execute("
            CREATE TABLE group_members (
                id UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
                group_id UUID NOT NULL REFERENCES groups(id) ON DELETE CASCADE,
                user_id UUID NOT NULL REFERENCES users(id) ON DELETE CASCADE,
                role VARCHAR(20) DEFAULT 'member' CHECK (role IN ('owner', 'admin', 'member')),
                joined_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP,
                invited_by UUID REFERENCES users(id),
                spending_limit DECIMAL(10,2),
                is_active BOOLEAN DEFAULT true,
                UNIQUE(group_id, user_id)
            )
        ");

        // Balances
        $this->db->execute("
            CREATE TABLE balances (
                id UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
                user_id UUID REFERENCES users(id) ON DELETE CASCADE,
                group_id UUID REFERENCES groups(id) ON DELETE CASCADE,
                currency VARCHAR(3) DEFAULT 'USD',
                amount DECIMAL(15,2) DEFAULT 0.00,
                available_amount DECIMAL(15,2) DEFAULT 0.00,
                held_amount DECIMAL(15,2) DEFAULT 0.00,
                auto_topup_enabled BOOLEAN DEFAULT false,
                auto_topup_amount DECIMAL(10,2),
                low_balance_threshold DECIMAL(10,2) DEFAULT 5.00,
                created_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP,
                CHECK ((user_id IS NOT NULL AND group_id IS NULL) OR (user_id IS NULL AND group_id IS NOT NULL))
            )
        ");

        // Transport providers
        $this->db->execute("
            CREATE TABLE transport_providers (
                id UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
                name VARCHAR(255) NOT NULL,
                code VARCHAR(50) UNIQUE NOT NULL,
                type VARCHAR(20) NOT NULL CHECK (type IN ('bus', 'train', 'ferry', 'tram', 'metro')),
                website VARCHAR(500),
                contact_email VARCHAR(255),
                contact_phone VARCHAR(20),
                api_endpoint VARCHAR(500),
                api_key_hash VARCHAR(255),
                is_active BOOLEAN DEFAULT true,
                created_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP
            )
        ");

        // Routes
        $this->db->execute("
            CREATE TABLE routes (
                id UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
                provider_id UUID NOT NULL REFERENCES transport_providers(id) ON DELETE CASCADE,
                route_code VARCHAR(50) NOT NULL,
                name VARCHAR(255) NOT NULL,
                description TEXT,
                start_location VARCHAR(255) NOT NULL,
                end_location VARCHAR(255) NOT NULL,
                distance_km DECIMAL(8,2),
                estimated_duration_minutes INTEGER,
                is_active BOOLEAN DEFAULT true,
                route_geometry GEOMETRY(LINESTRING, 4326),
                created_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP,
                UNIQUE(provider_id, route_code)
            )
        ");

        // Fare schemes
        $this->db->execute("
            CREATE TABLE fare_schemes (
                id UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
                name VARCHAR(255) NOT NULL,
                description TEXT,
                provider_id UUID REFERENCES transport_providers(id) ON DELETE CASCADE,
                is_global BOOLEAN DEFAULT false,
                valid_from TIMESTAMP WITH TIME ZONE,
                valid_until TIMESTAMP WITH TIME ZONE,
                is_active BOOLEAN DEFAULT true,
                created_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP
            )
        ");

        // Fare rules
        $this->db->execute("
            CREATE TABLE fare_rules (
                id UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
                scheme_id UUID NOT NULL REFERENCES fare_schemes(id) ON DELETE CASCADE,
                route_id UUID REFERENCES routes(id) ON DELETE CASCADE,
                user_category VARCHAR(50),
                base_fare DECIMAL(8,2) NOT NULL,
                per_km_rate DECIMAL(6,2),
                minimum_fare DECIMAL(6,2),
                maximum_fare DECIMAL(8,2),
                discount_percentage DECIMAL(5,2) DEFAULT 0.00,
                conditions JSONB,
                is_active BOOLEAN DEFAULT true,
                created_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP
            )
        ");

        // Discounts
        $this->db->execute("
            CREATE TABLE discounts (
                id UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
                user_id UUID NOT NULL REFERENCES users(id) ON DELETE CASCADE,
                name VARCHAR(255) NOT NULL,
                discount_type VARCHAR(20) NOT NULL CHECK (discount_type IN ('percentage', 'fixed')),
                discount_percentage DECIMAL(5,2),
                discount_amount DECIMAL(8,2),
                valid_from TIMESTAMP WITH TIME ZONE,
                valid_until TIMESTAMP WITH TIME ZONE,
                is_active BOOLEAN DEFAULT true,
                created_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP,
                CHECK (
                    (discount_type = 'percentage' AND discount_percentage IS NOT NULL) OR
                    (discount_type = 'fixed' AND discount_amount IS NOT NULL)
                )
            )
        ");

        // Trips
        $this->db->execute("
            CREATE TABLE trips (
                id UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
                user_id UUID NOT NULL REFERENCES users(id) ON DELETE CASCADE,
                group_id UUID REFERENCES groups(id) ON DELETE SET NULL,
                route_id UUID REFERENCES routes(id),
                start_location GEOMETRY(POINT, 4326),
                end_location GEOMETRY(POINT, 4326),
                start_time TIMESTAMP WITH TIME ZONE,
                end_time TIMESTAMP WITH TIME ZONE,
                distance_km DECIMAL(8,2),
                fare_amount DECIMAL(8,2),
                fare_scheme_id UUID REFERENCES fare_schemes(id),
                status VARCHAR(20) DEFAULT 'active' CHECK (status IN ('active', 'completed', 'cancelled', 'suspended')),
                checkin_method VARCHAR(20) DEFAULT 'manual' CHECK (checkin_method IN ('manual', 'qr', 'auto')),
                checkout_method VARCHAR(20) DEFAULT 'manual' CHECK (checkout_method IN ('manual', 'qr', 'auto')),
                device_info JSONB,
                created_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP
            )
        ");

        // Trip locations (for tracking)
        $this->db->execute("
            CREATE TABLE trip_locations (
                id UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
                trip_id UUID NOT NULL REFERENCES trips(id) ON DELETE CASCADE,
                location GEOMETRY(POINT, 4326) NOT NULL,
                accuracy DECIMAL(6,2),
                speed DECIMAL(6,2),
                heading DECIMAL(6,2),
                recorded_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP,
                is_crowdsourced BOOLEAN DEFAULT false
            )
        ");

        // Transactions
        $this->db->execute("
            CREATE TABLE transactions (
                id UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
                user_id UUID NOT NULL REFERENCES users(id) ON DELETE CASCADE,
                group_id UUID REFERENCES groups(id) ON DELETE SET NULL,
                trip_id UUID REFERENCES trips(id) ON DELETE SET NULL,
                type VARCHAR(20) NOT NULL CHECK (type IN ('topup', 'payment', 'refund', 'transfer', 'fee')),
                amount DECIMAL(10,2) NOT NULL,
                currency VARCHAR(3) DEFAULT 'USD',
                payment_method VARCHAR(50),
                external_transaction_id VARCHAR(255),
                status VARCHAR(20) DEFAULT 'pending' CHECK (status IN ('pending', 'completed', 'failed', 'cancelled')),
                description TEXT,
                metadata JSONB,
                processed_at TIMESTAMP WITH TIME ZONE,
                created_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP
            )
        ");

        // Crowdsourced locations
        $this->db->execute("
            CREATE TABLE crowdsourced_locations (
                id UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
                user_id UUID REFERENCES users(id) ON DELETE SET NULL,
                route_id UUID REFERENCES routes(id),
                location GEOMETRY(POINT, 4326) NOT NULL,
                accuracy DECIMAL(6,2),
                speed DECIMAL(6,2),
                transport_type VARCHAR(20),
                recorded_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP,
                expires_at TIMESTAMP WITH TIME ZONE DEFAULT (CURRENT_TIMESTAMP + INTERVAL '24 hours')
            )
        ");

        // Gift transactions
        $this->db->execute("
            CREATE TABLE gift_transactions (
                id UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
                from_user_id UUID NOT NULL REFERENCES users(id) ON DELETE CASCADE,
                to_user_id UUID REFERENCES users(id) ON DELETE CASCADE,
                amount DECIMAL(8,2) NOT NULL,
                currency VARCHAR(3) DEFAULT 'USD',
                gift_type VARCHAR(20) DEFAULT 'qr' CHECK (gift_type IN ('qr', 'direct', 'cash')),
                qr_code_data TEXT,
                status VARCHAR(20) DEFAULT 'pending' CHECK (status IN ('pending', 'completed', 'expired', 'cancelled')),
                expires_at TIMESTAMP WITH TIME ZONE,
                completed_at TIMESTAMP WITH TIME ZONE,
                redeemed_by UUID REFERENCES users(id),
                redeemed_at TIMESTAMP WITH TIME ZONE,
                metadata JSONB,
                created_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP
            )
        ");

        // Cash payment reconciliation
        $this->db->execute("
            CREATE TABLE cash_payments (
                id UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
                driver_id UUID NOT NULL REFERENCES users(id) ON DELETE CASCADE,
                passenger_id UUID NOT NULL REFERENCES users(id) ON DELETE CASCADE,
                trip_id UUID REFERENCES trips(id) ON DELETE SET NULL,
                amount DECIMAL(8,2) NOT NULL,
                currency VARCHAR(3) DEFAULT 'USD',
                id_photo_path VARCHAR(500),
                status VARCHAR(20) DEFAULT 'pending' CHECK (status IN ('pending', 'verified', 'rejected', 'reconciled')),
                verified_by UUID REFERENCES users(id),
                verified_at TIMESTAMP WITH TIME ZONE,
                reconciled_at TIMESTAMP WITH TIME ZONE,
                notes TEXT,
                metadata JSONB,
                created_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP
            )
        ");

        // Audit log
        $this->db->execute("
            CREATE TABLE audit_log (
                id UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
                user_id UUID REFERENCES users(id) ON DELETE SET NULL,
                action VARCHAR(100) NOT NULL,
                resource_type VARCHAR(50) NOT NULL,
                resource_id UUID,
                old_values JSONB,
                new_values JSONB,
                ip_address INET,
                user_agent TEXT,
                created_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP
            )
        ");

        // Indexes
        $this->createIndexes();

        // Triggers
        $this->createTriggers();
    }

    public function down()
    {
        // Drop tables in reverse order
        $tables = [
            'audit_log',
            'cash_payments',
            'gift_transactions',
            'crowdsourced_locations',
            'transactions',
            'trip_locations',
            'trips',
            'discounts',
            'fare_rules',
            'fare_schemes',
            'routes',
            'transport_providers',
            'balances',
            'group_members',
            'groups',
            'role_permissions',
            'permissions',
            'user_roles',
            'roles',
            'users',
            'migrations'
        ];

        foreach ($tables as $table) {
            $this->db->execute("DROP TABLE IF EXISTS {$table} CASCADE");
        }

        // Drop extensions
        $this->db->execute("DROP EXTENSION IF EXISTS \"postgis\"");
        $this->db->execute("DROP EXTENSION IF EXISTS \"uuid-ossp\"");
    }

    private function createIndexes()
    {
        $indexes = [
            "CREATE INDEX idx_users_email ON users(email)",
            "CREATE INDEX idx_users_active ON users(is_active)",
            "CREATE INDEX idx_groups_owner ON groups(owner_id)",
            "CREATE INDEX idx_group_members_group_user ON group_members(group_id, user_id)",
            "CREATE INDEX idx_balances_user ON balances(user_id)",
            "CREATE INDEX idx_balances_group ON balances(group_id)",
            "CREATE INDEX idx_routes_provider ON routes(provider_id)",
            "CREATE INDEX idx_trips_user ON trips(user_id)",
            "CREATE INDEX idx_trips_status ON trips(status)",
            "CREATE INDEX idx_trips_start_time ON trips(start_time)",
            "CREATE INDEX idx_trip_locations_trip ON trip_locations(trip_id)",
            "CREATE INDEX idx_trip_locations_recorded_at ON trip_locations(recorded_at)",
            "CREATE INDEX idx_transactions_user ON transactions(user_id)",
            "CREATE INDEX idx_transactions_status ON transactions(status)",
            "CREATE INDEX idx_crowdsourced_locations_route ON crowdsourced_locations(route_id)",
            "CREATE INDEX idx_crowdsourced_locations_expires ON crowdsourced_locations(expires_at)",
            "CREATE INDEX idx_audit_log_user ON audit_log(user_id)",
            "CREATE INDEX idx_audit_log_created_at ON audit_log(created_at)",
            "CREATE INDEX idx_discounts_user ON discounts(user_id)",
            "CREATE INDEX idx_discounts_active ON discounts(is_active)",
            "CREATE INDEX idx_gift_transactions_from_user ON gift_transactions(from_user_id)",
            "CREATE INDEX idx_gift_transactions_to_user ON gift_transactions(to_user_id)",
            "CREATE INDEX idx_gift_transactions_status ON gift_transactions(status)",
            "CREATE INDEX idx_gift_transactions_expires ON gift_transactions(expires_at)",
            "CREATE INDEX idx_cash_payments_driver ON cash_payments(driver_id)",
            "CREATE INDEX idx_cash_payments_passenger ON cash_payments(passenger_id)",
            "CREATE INDEX idx_cash_payments_status ON cash_payments(status)",
            "CREATE INDEX idx_cash_payments_trip ON cash_payments(trip_id)",
            // Spatial indexes
            "CREATE INDEX idx_routes_geometry ON routes USING GIST (route_geometry)",
            "CREATE INDEX idx_trips_start_location ON trips USING GIST (start_location)",
            "CREATE INDEX idx_trips_end_location ON trips USING GIST (end_location)",
            "CREATE INDEX idx_trip_locations_location ON trip_locations USING GIST (location)",
            "CREATE INDEX idx_crowdsourced_locations_location ON crowdsourced_locations USING GIST (location)"
        ];

        foreach ($indexes as $index) {
            $this->db->execute($index);
        }
    }

    private function createTriggers()
    {
        $triggerFunction = "
            CREATE OR REPLACE FUNCTION update_updated_at_column()
            RETURNS TRIGGER AS $$
            BEGIN
                NEW.updated_at = CURRENT_TIMESTAMP;
                RETURN NEW;
            END;
            $$ language 'plpgsql';
        ";

        $this->db->execute($triggerFunction);

        $tables = ['users', 'groups', 'balances', 'transport_providers', 'routes', 'fare_schemes', 'trips', 'discounts', 'gift_transactions', 'cash_payments'];

        foreach ($tables as $table) {
            $this->db->execute("
                CREATE TRIGGER update_{$table}_updated_at
                BEFORE UPDATE ON {$table}
                FOR EACH ROW EXECUTE FUNCTION update_updated_at_column()
            ");
        }
    }
}
?>
