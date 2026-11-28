<?php

use TPT\Core\Database;

class CreateCityConfigurationSchema
{
    private function execute($sql)
    {
        return Database::getInstance()->execute($sql);
    }

    public function up()
    {
        // Cities table - main city information
        $this->execute("
            CREATE TABLE cities (
                id UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
                name VARCHAR(255) NOT NULL,
                code VARCHAR(10) NOT NULL UNIQUE,
                country VARCHAR(100) NOT NULL,
                state_province VARCHAR(100),
                timezone VARCHAR(50) NOT NULL,
                currency VARCHAR(3) NOT NULL DEFAULT 'USD',
                population INTEGER,
                area_sq_km DECIMAL(10,2),
                is_active BOOLEAN DEFAULT true,
                boundary GEOMETRY(POLYGON, 4326),
                center_point GEOMETRY(POINT, 4326),
                metadata JSONB DEFAULT '{}',
                created_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP
            )
        ");

        // City configurations - customizable settings per city
        $this->execute("
            CREATE TABLE city_configurations (
                id UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
                city_id UUID NOT NULL REFERENCES cities(id) ON DELETE CASCADE,
                config_key VARCHAR(100) NOT NULL,
                config_value JSONB,
                config_type VARCHAR(20) DEFAULT 'setting' CHECK (config_type IN ('setting', 'feature_flag', 'limit', 'pricing')),
                is_active BOOLEAN DEFAULT true,
                description TEXT,
                created_by UUID REFERENCES users(id),
                created_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP,
                UNIQUE(city_id, config_key)
            )
        ");

        // City fare schemes - city-specific fare configurations
        $this->execute("
            CREATE TABLE city_fare_schemes (
                id UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
                city_id UUID NOT NULL REFERENCES cities(id) ON DELETE CASCADE,
                name VARCHAR(255) NOT NULL,
                description TEXT,
                base_fare DECIMAL(8,2) NOT NULL DEFAULT 2.50,
                per_km_rate DECIMAL(6,2) NOT NULL DEFAULT 1.50,
                per_minute_rate DECIMAL(6,2) DEFAULT 0.25,
                minimum_fare DECIMAL(6,2) DEFAULT 2.00,
                maximum_fare DECIMAL(8,2),
                night_surcharge_percentage DECIMAL(5,2) DEFAULT 20.00,
                peak_surcharge_percentage DECIMAL(5,2) DEFAULT 15.00,
                weekend_surcharge_percentage DECIMAL(5,2) DEFAULT 10.00,
                currency VARCHAR(3) NOT NULL DEFAULT 'USD',
                is_active BOOLEAN DEFAULT true,
                valid_from TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP,
                valid_until TIMESTAMP WITH TIME ZONE,
                created_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP
            )
        ");

        // City service areas - define operational areas within cities
        $this->execute("
            CREATE TABLE city_service_areas (
                id UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
                city_id UUID NOT NULL REFERENCES cities(id) ON DELETE CASCADE,
                name VARCHAR(255) NOT NULL,
                area_type VARCHAR(20) DEFAULT 'service' CHECK (area_type IN ('service', 'restricted', 'peak', 'discount')),
                boundary GEOMETRY(POLYGON, 4326) NOT NULL,
                properties JSONB DEFAULT '{}',
                is_active BOOLEAN DEFAULT true,
                priority INTEGER DEFAULT 1,
                created_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP
            )
        ");

        // City transport providers - which providers operate in each city
        $this->execute("
            CREATE TABLE city_transport_providers (
                id UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
                city_id UUID NOT NULL REFERENCES cities(id) ON DELETE CASCADE,
                provider_id UUID NOT NULL REFERENCES transport_providers(id) ON DELETE CASCADE,
                is_active BOOLEAN DEFAULT true,
                service_start_date DATE,
                service_end_date DATE,
                operating_hours JSONB DEFAULT '{}',
                coverage_percentage DECIMAL(5,2) DEFAULT 100.00,
                priority INTEGER DEFAULT 1,
                custom_config JSONB DEFAULT '{}',
                created_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP,
                UNIQUE(city_id, provider_id)
            )
        ");

        // City routes - city-specific route configurations
        $this->execute("
            CREATE TABLE city_routes (
                id UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
                city_id UUID NOT NULL REFERENCES cities(id) ON DELETE CASCADE,
                route_id UUID NOT NULL REFERENCES routes(id) ON DELETE CASCADE,
                city_route_code VARCHAR(50),
                is_active_in_city BOOLEAN DEFAULT true,
                custom_fare_scheme_id UUID REFERENCES city_fare_schemes(id),
                operating_hours JSONB DEFAULT '{}',
                frequency_minutes INTEGER,
                estimated_passengers INTEGER,
                popularity_score DECIMAL(3,2) DEFAULT 0.00,
                created_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP,
                UNIQUE(city_id, route_id)
            )
        ");

        // City user groups - city-specific user groups
        $this->execute("
            CREATE TABLE city_user_groups (
                id UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
                city_id UUID NOT NULL REFERENCES cities(id) ON DELETE CASCADE,
                name VARCHAR(255) NOT NULL,
                description TEXT,
                group_type VARCHAR(20) DEFAULT 'general' CHECK (group_type IN ('general', 'student', 'senior', 'disabled', 'low_income')),
                discount_percentage DECIMAL(5,2) DEFAULT 0.00,
                requirements JSONB DEFAULT '{}',
                is_active BOOLEAN DEFAULT true,
                max_members INTEGER,
                current_members INTEGER DEFAULT 0,
                created_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP
            )
        ");

        // City onboarding templates - guided setup templates
        $this->execute("
            CREATE TABLE city_onboarding_templates (
                id UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
                city_id UUID NOT NULL REFERENCES cities(id) ON DELETE CASCADE,
                template_name VARCHAR(255) NOT NULL,
                template_type VARCHAR(20) DEFAULT 'basic' CHECK (template_type IN ('basic', 'advanced', 'custom')),
                steps JSONB NOT NULL,
                is_default BOOLEAN DEFAULT false,
                is_active BOOLEAN DEFAULT true,
                estimated_completion_time INTEGER, -- minutes
                created_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP
            )
        ");

        // City deployment status - track deployment progress
        $this->execute("
            CREATE TABLE city_deployment_status (
                id UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
                city_id UUID NOT NULL REFERENCES cities(id) ON DELETE CASCADE,
                deployment_stage VARCHAR(50) NOT NULL,
                status VARCHAR(20) DEFAULT 'pending' CHECK (status IN ('pending', 'in_progress', 'completed', 'failed', 'rollback')),
                progress_percentage DECIMAL(5,2) DEFAULT 0.00,
                started_at TIMESTAMP WITH TIME ZONE,
                completed_at TIMESTAMP WITH TIME ZONE,
                failed_at TIMESTAMP WITH TIME ZONE,
                error_message TEXT,
                rollback_at TIMESTAMP WITH TIME ZONE,
                deployed_by UUID REFERENCES users(id),
                notes TEXT,
                created_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP
            )
        ");

        // Indexes
        $this->execute("CREATE INDEX idx_cities_code ON cities(code)");
        $this->execute("CREATE INDEX idx_cities_active ON cities(is_active)");
        $this->execute("CREATE INDEX idx_cities_boundary ON cities USING GIST (boundary)");
        $this->execute("CREATE INDEX idx_cities_center ON cities USING GIST (center_point)");

        $this->execute("CREATE INDEX idx_city_configurations_city ON city_configurations(city_id)");
        $this->execute("CREATE INDEX idx_city_configurations_key ON city_configurations(config_key)");
        $this->execute("CREATE INDEX idx_city_configurations_active ON city_configurations(is_active)");

        $this->execute("CREATE INDEX idx_city_fare_schemes_city ON city_fare_schemes(city_id)");
        $this->execute("CREATE INDEX idx_city_fare_schemes_active ON city_fare_schemes(is_active)");

        $this->execute("CREATE INDEX idx_city_service_areas_city ON city_service_areas(city_id)");
        $this->execute("CREATE INDEX idx_city_service_areas_type ON city_service_areas(area_type)");
        $this->execute("CREATE INDEX idx_city_service_areas_boundary ON city_service_areas USING GIST (boundary)");

        $this->execute("CREATE INDEX idx_city_transport_providers_city ON city_transport_providers(city_id)");
        $this->execute("CREATE INDEX idx_city_transport_providers_provider ON city_transport_providers(provider_id)");
        $this->execute("CREATE INDEX idx_city_transport_providers_active ON city_transport_providers(is_active)");

        $this->execute("CREATE INDEX idx_city_routes_city ON city_routes(city_id)");
        $this->execute("CREATE INDEX idx_city_routes_route ON city_routes(route_id)");
        $this->execute("CREATE INDEX idx_city_routes_active ON city_routes(is_active_in_city)");

        $this->execute("CREATE INDEX idx_city_user_groups_city ON city_user_groups(city_id)");
        $this->execute("CREATE INDEX idx_city_user_groups_type ON city_user_groups(group_type)");
        $this->execute("CREATE INDEX idx_city_user_groups_active ON city_user_groups(is_active)");

        $this->execute("CREATE INDEX idx_city_onboarding_templates_city ON city_onboarding_templates(city_id)");
        $this->execute("CREATE INDEX idx_city_onboarding_templates_default ON city_onboarding_templates(is_default)");

        $this->execute("CREATE INDEX idx_city_deployment_status_city ON city_deployment_status(city_id)");
        $this->execute("CREATE INDEX idx_city_deployment_status_stage ON city_deployment_status(deployment_stage)");
        $this->execute("CREATE INDEX idx_city_deployment_status_status ON city_deployment_status(status)");

        // Triggers for updated_at
        $this->execute("
            CREATE TRIGGER update_cities_updated_at
            BEFORE UPDATE ON cities
            FOR EACH ROW EXECUTE FUNCTION update_updated_at_column()
        ");

        $this->execute("
            CREATE TRIGGER update_city_configurations_updated_at
            BEFORE UPDATE ON city_configurations
            FOR EACH ROW EXECUTE FUNCTION update_updated_at_column()
        ");

        $this->execute("
            CREATE TRIGGER update_city_fare_schemes_updated_at
            BEFORE UPDATE ON city_fare_schemes
            FOR EACH ROW EXECUTE FUNCTION update_updated_at_column()
        ");

        $this->execute("
            CREATE TRIGGER update_city_service_areas_updated_at
            BEFORE UPDATE ON city_service_areas
            FOR EACH ROW EXECUTE FUNCTION update_updated_at_column()
        ");

        $this->execute("
            CREATE TRIGGER update_city_transport_providers_updated_at
            BEFORE UPDATE ON city_transport_providers
            FOR EACH ROW EXECUTE FUNCTION update_updated_at_column()
        ");

        $this->execute("
            CREATE TRIGGER update_city_routes_updated_at
            BEFORE UPDATE ON city_routes
            FOR EACH ROW EXECUTE FUNCTION update_updated_at_column()
        ");

        $this->execute("
            CREATE TRIGGER update_city_user_groups_updated_at
            BEFORE UPDATE ON city_user_groups
            FOR EACH ROW EXECUTE FUNCTION update_updated_at_column()
        ");

        $this->execute("
            CREATE TRIGGER update_city_onboarding_templates_updated_at
            BEFORE UPDATE ON city_onboarding_templates
            FOR EACH ROW EXECUTE FUNCTION update_updated_at_column()
        ");

        $this->execute("
            CREATE TRIGGER update_city_deployment_status_updated_at
            BEFORE UPDATE ON city_deployment_status
            FOR EACH ROW EXECUTE FUNCTION update_updated_at_column()
        ");
    }

    public function down()
    {
        // Drop triggers
        $this->execute("DROP TRIGGER IF EXISTS update_cities_updated_at ON cities");
        $this->execute("DROP TRIGGER IF EXISTS update_city_configurations_updated_at ON city_configurations");
        $this->execute("DROP TRIGGER IF EXISTS update_city_fare_schemes_updated_at ON city_fare_schemes");
        $this->execute("DROP TRIGGER IF EXISTS update_city_service_areas_updated_at ON city_service_areas");
        $this->execute("DROP TRIGGER IF EXISTS update_city_transport_providers_updated_at ON city_transport_providers");
        $this->execute("DROP TRIGGER IF EXISTS update_city_routes_updated_at ON city_routes");
        $this->execute("DROP TRIGGER IF EXISTS update_city_user_groups_updated_at ON city_user_groups");
        $this->execute("DROP TRIGGER IF EXISTS update_city_onboarding_templates_updated_at ON city_onboarding_templates");
        $this->execute("DROP TRIGGER IF EXISTS update_city_deployment_status_updated_at ON city_deployment_status");

        // Drop tables
        $this->execute("DROP TABLE IF EXISTS city_deployment_status");
        $this->execute("DROP TABLE IF EXISTS city_onboarding_templates");
        $this->execute("DROP TABLE IF EXISTS city_user_groups");
        $this->execute("DROP TABLE IF EXISTS city_routes");
        $this->execute("DROP TABLE IF EXISTS city_transport_providers");
        $this->execute("DROP TABLE IF EXISTS city_service_areas");
        $this->execute("DROP TABLE IF EXISTS city_fare_schemes");
        $this->execute("DROP TABLE IF EXISTS city_configurations");
        $this->execute("DROP TABLE IF EXISTS cities");
    }
}
