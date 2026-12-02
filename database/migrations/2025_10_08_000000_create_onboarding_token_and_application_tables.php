<?php

use TPT\Core\Database;

/**
 * Onboarding progress and preferences (OnboardingController), physical tokens (TokenController)
 * and transport provider applications (ProviderController::apply). Columns follow the
 * controllers' insert and update payloads. JSON the code encodes as a string is TEXT.
 * Re-running is safe.
 */
class CreateOnboardingTokenAndApplicationTables
{
    private function execute($sql, $params = [])
    {
        return Database::getInstance()->execute($sql, $params);
    }

    public function up()
    {
        $this->execute("
            CREATE TABLE IF NOT EXISTS user_onboarding (
                id UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
                user_id UUID NOT NULL UNIQUE REFERENCES users(id) ON DELETE CASCADE,
                current_step VARCHAR(64),
                completed_steps TEXT,
                next_steps TEXT,
                is_completed BOOLEAN NOT NULL DEFAULT false,
                skipped BOOLEAN NOT NULL DEFAULT false,
                started_at TIMESTAMP WITH TIME ZONE,
                completed_at TIMESTAMP WITH TIME ZONE,
                last_updated TIMESTAMP WITH TIME ZONE,
                created_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP
            )
        ");

        $this->execute("
            CREATE TABLE IF NOT EXISTS user_preferences (
                id UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
                user_id UUID NOT NULL UNIQUE REFERENCES users(id) ON DELETE CASCADE,
                theme VARCHAR(16),
                language VARCHAR(8),
                currency VARCHAR(3),
                notifications TEXT,
                privacy TEXT,
                accessibility TEXT,
                created_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP
            )
        ");

        $this->execute("
            CREATE TABLE IF NOT EXISTS physical_tokens (
                id UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
                token_type VARCHAR(32) NOT NULL,
                user_id UUID REFERENCES users(id) ON DELETE SET NULL,
                group_id UUID,
                token_uid VARCHAR(128) NOT NULL UNIQUE,
                token_format VARCHAR(32),
                status VARCHAR(16) NOT NULL DEFAULT 'inactive',
                initial_balance NUMERIC(12,2) NOT NULL DEFAULT 0,
                current_balance NUMERIC(12,2) NOT NULL DEFAULT 0,
                currency VARCHAR(3),
                valid_from DATE,
                valid_until DATE,
                max_daily_limit NUMERIC(12,2),
                max_transaction_limit NUMERIC(12,2),
                daily_usage NUMERIC(12,2) NOT NULL DEFAULT 0,
                allowed_transport_types TEXT,
                metadata TEXT,
                activated_at TIMESTAMP WITH TIME ZONE,
                activated_by_ip VARCHAR(64),
                device_fingerprint VARCHAR(255),
                created_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP
            )
        ");

        $this->execute("
            CREATE TABLE IF NOT EXISTS provider_applications (
                id UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
                company_name VARCHAR(255) NOT NULL,
                contact_name VARCHAR(255),
                contact_email VARCHAR(255) NOT NULL,
                contact_phone VARCHAR(32),
                business_type VARCHAR(64),
                service_area TEXT,
                fleet_size INTEGER,
                website VARCHAR(500),
                description TEXT,
                status VARCHAR(32) NOT NULL DEFAULT 'pending',
                applied_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP,
                reviewed_at TIMESTAMP WITH TIME ZONE,
                reviewed_by UUID REFERENCES users(id) ON DELETE SET NULL,
                created_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP
            )
        ");
    }

    public function down()
    {
        foreach (['provider_applications', 'physical_tokens', 'user_preferences', 'user_onboarding'] as $table) {
            $this->execute("DROP TABLE IF EXISTS {$table}");
        }
    }
}
