<?php

use TPT\Core\Database;

/**
 * Tables that live controller paths write to or read from, but no migration created:
 *   - token_activation_codes  (TokenController: activate a physical token)
 *   - data_export_logs        (GDPRController: export, then download by token)
 *   - location_retention_policies (PrivacyController: retention policy list and save)
 *   - provider_trip_data      (ProviderIntegrationController: trip-completed events, provider stats)
 *
 * Columns follow the controllers' insert and select payloads. JSON the code encodes as a string is TEXT.
 * Re-running is safe.
 */
class CreateLiveFlowTables
{
    private function execute($sql, $params = [])
    {
        return Database::getInstance()->execute($sql, $params);
    }

    public function up()
    {
        $this->execute("
            CREATE TABLE IF NOT EXISTS token_activation_codes (
                id UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
                token_id UUID NOT NULL REFERENCES physical_tokens(id) ON DELETE CASCADE,
                activation_code VARCHAR(32) NOT NULL,
                expires_at TIMESTAMP WITH TIME ZONE NOT NULL,
                used BOOLEAN NOT NULL DEFAULT false,
                used_at TIMESTAMP WITH TIME ZONE,
                created_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP,
                UNIQUE (token_id, activation_code)
            )
        ");

        $this->execute("
            CREATE TABLE IF NOT EXISTS data_export_logs (
                id UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
                user_id UUID REFERENCES users(id) ON DELETE CASCADE,
                export_format VARCHAR(16) NOT NULL,
                data_categories TEXT,
                file_path TEXT NOT NULL,
                file_size_bytes BIGINT,
                checksum VARCHAR(128),
                download_token VARCHAR(128) NOT NULL UNIQUE,
                expires_at TIMESTAMP WITH TIME ZONE NOT NULL,
                downloaded_at TIMESTAMP WITH TIME ZONE,
                download_ip VARCHAR(64),
                created_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP
            )
        ");

        $this->execute("
            CREATE TABLE IF NOT EXISTS location_retention_policies (
                id UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
                policy_name VARCHAR(100) NOT NULL,
                description TEXT,
                data_category VARCHAR(64) NOT NULL,
                retention_period_days INTEGER NOT NULL CHECK (retention_period_days >= 1),
                anonymization_required BOOLEAN NOT NULL DEFAULT false,
                anonymization_method VARCHAR(64),
                legal_basis VARCHAR(100),
                applicable_regions TEXT,
                is_active BOOLEAN NOT NULL DEFAULT true,
                created_by UUID REFERENCES users(id) ON DELETE SET NULL,
                created_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP WITH TIME ZONE
            )
        ");

        $this->execute("
            CREATE TABLE IF NOT EXISTS provider_trip_data (
                id UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
                provider_id UUID NOT NULL REFERENCES transport_providers(id) ON DELETE CASCADE,
                provider_trip_id VARCHAR(255) NOT NULL,
                passenger_count INTEGER,
                fare_amount NUMERIC(12, 2),
                distance NUMERIC(12, 3),
                start_time TIMESTAMP WITH TIME ZONE,
                end_time TIMESTAMP WITH TIME ZONE,
                route_id VARCHAR(64),
                raw_data TEXT,
                processed_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP,
                UNIQUE (provider_id, provider_trip_id)
            )
        ");
    }

    public function down()
    {
        foreach (['provider_trip_data', 'location_retention_policies', 'data_export_logs', 'token_activation_codes'] as $table) {
            $this->execute("DROP TABLE IF EXISTS {$table}");
        }
    }
}
