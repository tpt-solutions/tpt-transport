<?php

use TPT\Core\Database;

class CreateTrafficIntegrationSchema
{
    private function execute($sql)
    {
        return Database::getInstance()->execute($sql);
    }

    public function up()
    {
        // Traffic data sources
        $this->execute("
            CREATE TABLE traffic_data_sources (
                id UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
                name VARCHAR(255) NOT NULL,
                provider VARCHAR(100) NOT NULL,
                api_endpoint VARCHAR(500),
                api_key_hash VARCHAR(128),
                data_format VARCHAR(50) DEFAULT 'json',
                update_frequency_minutes INTEGER DEFAULT 5,
                coverage_area GEOMETRY(POLYGON, 4326),
                is_active BOOLEAN DEFAULT true,
                last_successful_update TIMESTAMP WITH TIME ZONE,
                last_error_message TEXT,
                created_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP
            )
        ");

        // Real-time traffic incidents
        $this->execute("
            CREATE TABLE traffic_incidents (
                id UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
                external_id VARCHAR(255),
                data_source_id UUID REFERENCES traffic_data_sources(id) ON DELETE CASCADE,
                incident_type VARCHAR(50) NOT NULL,
                severity VARCHAR(20) DEFAULT 'minor' CHECK (severity IN ('minor', 'moderate', 'major', 'critical')),
                description TEXT,
                location GEOMETRY(POINT, 4326) NOT NULL,
                start_time TIMESTAMP WITH TIME ZONE,
                end_time TIMESTAMP WITH TIME ZONE,
                estimated_end_time TIMESTAMP WITH TIME ZONE,
                affected_roads TEXT[],
                delay_minutes INTEGER,
                is_active BOOLEAN DEFAULT true,
                metadata JSONB DEFAULT '{}',
                created_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP
            )
        ");

        // Traffic flow data
        $this->execute("
            CREATE TABLE traffic_flow_data (
                id UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
                data_source_id UUID REFERENCES traffic_data_sources(id) ON DELETE CASCADE,
                road_segment_id VARCHAR(255),
                location_from GEOMETRY(POINT, 4326),
                location_to GEOMETRY(POINT, 4326),
                road_name VARCHAR(255),
                speed_kmh DECIMAL(6,2),
                free_flow_speed_kmh DECIMAL(6,2),
                congestion_level DECIMAL(3,2) CHECK (congestion_level >= 0.0 AND congestion_level <= 1.0),
                travel_time_minutes DECIMAL(6,2),
                free_flow_travel_time_minutes DECIMAL(6,2),
                confidence DECIMAL(3,2) CHECK (confidence >= 0.0 AND confidence <= 1.0),
                recorded_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP,
                expires_at TIMESTAMP WITH TIME ZONE DEFAULT (CURRENT_TIMESTAMP + INTERVAL '10 minutes'),
                metadata JSONB DEFAULT '{}'
            )
        ");

        // Traffic-aware routes
        $this->execute("
            CREATE TABLE traffic_aware_routes (
                id UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
                original_route_id UUID REFERENCES routes(id) ON DELETE CASCADE,
                alternative_path GEOMETRY(LINESTRING, 4326),
                traffic_delay_minutes INTEGER DEFAULT 0,
                distance_km DECIMAL(8,2),
                estimated_duration_minutes INTEGER,
                congestion_factor DECIMAL(3,2) DEFAULT 1.0,
                is_recommended BOOLEAN DEFAULT false,
                valid_from TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP,
                valid_until TIMESTAMP WITH TIME ZONE,
                created_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP
            )
        ");

        // City traffic configurations
        $this->execute("
            CREATE TABLE city_traffic_configs (
                id UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
                city_id UUID NOT NULL REFERENCES cities(id) ON DELETE CASCADE,
                enable_traffic_integration BOOLEAN DEFAULT true,
                traffic_provider_priority TEXT[] DEFAULT '{}',
                congestion_threshold DECIMAL(3,2) DEFAULT 0.7,
                detour_max_distance_km DECIMAL(6,2) DEFAULT 5.0,
                real_time_updates_enabled BOOLEAN DEFAULT true,
                historical_data_retention_days INTEGER DEFAULT 30,
                traffic_prediction_enabled BOOLEAN DEFAULT false,
                prediction_horizon_hours INTEGER DEFAULT 2,
                created_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP,
                UNIQUE(city_id)
            )
        ");

        // Traffic prediction data
        $this->execute("
            CREATE TABLE traffic_predictions (
                id UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
                city_id UUID NOT NULL REFERENCES cities(id) ON DELETE CASCADE,
                road_segment_id VARCHAR(255),
                prediction_time TIMESTAMP WITH TIME ZONE NOT NULL,
                predicted_speed_kmh DECIMAL(6,2),
                predicted_congestion DECIMAL(3,2),
                confidence_score DECIMAL(3,2),
                factors JSONB DEFAULT '{}',
                created_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP
            )
        ");

        // Traffic analytics
        $this->execute("
            CREATE TABLE traffic_analytics (
                id UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
                city_id UUID REFERENCES cities(id) ON DELETE SET NULL,
                date DATE NOT NULL,
                avg_congestion_level DECIMAL(3,2),
                peak_congestion_time TIME,
                total_incidents INTEGER DEFAULT 0,
                avg_speed_kmh DECIMAL(6,2),
                congestion_hotspots JSONB DEFAULT '[]',
                traffic_trends JSONB DEFAULT '{}',
                created_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP,
                UNIQUE(city_id, date)
            )
        ");

        // Indexes
        $this->execute("CREATE INDEX idx_traffic_data_sources_active ON traffic_data_sources(is_active)");
        $this->execute("CREATE INDEX idx_traffic_data_sources_coverage ON traffic_data_sources USING GIST (coverage_area)");

        $this->execute("CREATE INDEX idx_traffic_incidents_location ON traffic_incidents USING GIST (location)");
        $this->execute("CREATE INDEX idx_traffic_incidents_active ON traffic_incidents(is_active)");
        $this->execute("CREATE INDEX idx_traffic_incidents_type ON traffic_incidents(incident_type)");
        $this->execute("CREATE INDEX idx_traffic_incidents_time ON traffic_incidents(start_time, end_time)");

        $this->execute("CREATE INDEX idx_traffic_flow_location_from ON traffic_flow_data USING GIST (location_from)");
        $this->execute("CREATE INDEX idx_traffic_flow_location_to ON traffic_flow_data USING GIST (location_to)");
        $this->execute("CREATE INDEX idx_traffic_flow_recorded ON traffic_flow_data(recorded_at)");
        $this->execute("CREATE INDEX idx_traffic_flow_expires ON traffic_flow_data(expires_at)");

        $this->execute("CREATE INDEX idx_traffic_aware_routes_original ON traffic_aware_routes(original_route_id)");
        $this->execute("CREATE INDEX idx_traffic_aware_routes_valid ON traffic_aware_routes(valid_from, valid_until)");

        $this->execute("CREATE INDEX idx_city_traffic_configs_city ON city_traffic_configs(city_id)");

        $this->execute("CREATE INDEX idx_traffic_predictions_city ON traffic_predictions(city_id)");
        $this->execute("CREATE INDEX idx_traffic_predictions_time ON traffic_predictions(prediction_time)");

        $this->execute("CREATE INDEX idx_traffic_analytics_city ON traffic_analytics(city_id)");
        $this->execute("CREATE INDEX idx_traffic_analytics_date ON traffic_analytics(date)");

        // Triggers for updated_at
        $this->execute("
            CREATE TRIGGER update_traffic_data_sources_updated_at
            BEFORE UPDATE ON traffic_data_sources
            FOR EACH ROW EXECUTE FUNCTION update_updated_at_column()
        ");

        $this->execute("
            CREATE TRIGGER update_traffic_incidents_updated_at
            BEFORE UPDATE ON traffic_incidents
            FOR EACH ROW EXECUTE FUNCTION update_updated_at_column()
        ");

        $this->execute("
            CREATE TRIGGER update_traffic_aware_routes_updated_at
            BEFORE UPDATE ON traffic_aware_routes
            FOR EACH ROW EXECUTE FUNCTION update_updated_at_column()
        ");

        $this->execute("
            CREATE TRIGGER update_city_traffic_configs_updated_at
            BEFORE UPDATE ON city_traffic_configs
            FOR EACH ROW EXECUTE FUNCTION update_updated_at_column()
        ");

        $this->execute("
            CREATE TRIGGER update_traffic_analytics_updated_at
            BEFORE UPDATE ON traffic_analytics
            FOR EACH ROW EXECUTE FUNCTION update_updated_at_column()
        ");
    }

    public function down()
    {
        // Drop triggers
        $this->execute("DROP TRIGGER IF EXISTS update_traffic_data_sources_updated_at ON traffic_data_sources");
        $this->execute("DROP TRIGGER IF EXISTS update_traffic_incidents_updated_at ON traffic_incidents");
        $this->execute("DROP TRIGGER IF EXISTS update_traffic_aware_routes_updated_at ON traffic_aware_routes");
        $this->execute("DROP TRIGGER IF EXISTS update_city_traffic_configs_updated_at ON city_traffic_configs");
        $this->execute("DROP TRIGGER IF EXISTS update_traffic_analytics_updated_at ON traffic_analytics");

        // Drop tables
        $this->execute("DROP TABLE IF EXISTS traffic_analytics");
        $this->execute("DROP TABLE IF EXISTS traffic_predictions");
        $this->execute("DROP TABLE IF EXISTS city_traffic_configs");
        $this->execute("DROP TABLE IF EXISTS traffic_aware_routes");
        $this->execute("DROP TABLE IF EXISTS traffic_flow_data");
        $this->execute("DROP TABLE IF EXISTS traffic_incidents");
        $this->execute("DROP TABLE IF EXISTS traffic_data_sources");
    }
}
