<?php

use TPT\Core\Database;

/**
 * Tables behind GDPR requests and privacy settings. Columns come from the code that reads and
 * writes each table (GDPRController, PrivacyController, OnboardingController,
 * CrowdsourcedDataController, Core/Audit/ComplianceManager).
 *
 * location_privacy_settings is written from three controllers with different column sets; this
 * creates their union. Each column is nullable except the keys, so each writer works. Reconcile
 * the writers before relying on any one of them (todo.md).
 *
 * JSON written as a string is TEXT; structured JSON the code passes as arrays is JSONB.
 * Re-running is safe.
 */
class CreatePrivacyAndGdprTables
{
    private function execute($sql, $params = [])
    {
        return Database::getInstance()->execute($sql, $params);
    }

    public function up()
    {
        $this->execute("
            CREATE TABLE IF NOT EXISTS data_subject_requests (
                id UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
                user_id UUID NOT NULL REFERENCES users(id) ON DELETE CASCADE,
                request_type VARCHAR(32) NOT NULL,
                request_details TEXT,
                status VARCHAR(32) NOT NULL DEFAULT 'pending',
                ip_address VARCHAR(64),
                user_agent TEXT,
                verification_token VARCHAR(128) UNIQUE,
                verified_at TIMESTAMP WITH TIME ZONE,
                expires_at TIMESTAMP WITH TIME ZONE,
                completed_at TIMESTAMP WITH TIME ZONE,
                created_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP
            )
        ");
        $this->execute("CREATE INDEX IF NOT EXISTS idx_dsr_user_type ON data_subject_requests (user_id, request_type, status)");

        $this->execute("
            CREATE TABLE IF NOT EXISTS user_privacy_settings (
                id UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
                user_id UUID NOT NULL UNIQUE REFERENCES users(id) ON DELETE CASCADE,
                location_sharing BOOLEAN,
                anonymize_data BOOLEAN,
                transport_detection BOOLEAN,
                crowdsourced_contribution BOOLEAN,
                data_retention_days INTEGER,
                created_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP
            )
        ");

        $this->execute("
            CREATE TABLE IF NOT EXISTS location_privacy_settings (
                id UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
                user_id UUID NOT NULL UNIQUE REFERENCES users(id) ON DELETE CASCADE,
                location_sharing_enabled BOOLEAN,
                sharing_mode VARCHAR(32),
                location_accuracy VARCHAR(16),
                retention_period_days INTEGER,
                purpose_categories JSONB,
                geofencing_enabled BOOLEAN,
                geofence_zones JSONB,
                time_based_restrictions JSONB,
                consent_given_at TIMESTAMP WITH TIME ZONE,
                consent_version VARCHAR(16),
                last_updated TIMESTAMP WITH TIME ZONE,
                created_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP
            )
        ");

        $this->execute("
            CREATE TABLE IF NOT EXISTS data_processing_records (
                id UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
                user_id UUID NOT NULL REFERENCES users(id) ON DELETE CASCADE,
                processing_type VARCHAR(64) NOT NULL,
                data_categories JSONB,
                legal_basis VARCHAR(64),
                purpose TEXT,
                started_at TIMESTAMP WITH TIME ZONE,
                ended_at TIMESTAMP WITH TIME ZONE,
                created_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP
            )
        ");

        $this->execute("
            CREATE TABLE IF NOT EXISTS data_anonymization_logs (
                id UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
                user_id UUID NOT NULL REFERENCES users(id) ON DELETE CASCADE,
                data_type VARCHAR(64) NOT NULL,
                anonymization_method VARCHAR(64),
                fields_anonymized TEXT,
                retention_expires_at TIMESTAMP WITH TIME ZONE,
                legal_basis VARCHAR(64),
                performed_by UUID,
                reversible BOOLEAN NOT NULL DEFAULT false,
                created_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP
            )
        ");

        // Timestamps the reporting queries order and average by
        $this->execute("
            ALTER TABLE data_subject_requests
                ADD COLUMN IF NOT EXISTS requested_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP
        ");
        $this->execute("
            ALTER TABLE data_anonymization_logs
                ADD COLUMN IF NOT EXISTS anonymized_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP
        ");

        $this->execute("
            CREATE TABLE IF NOT EXISTS location_sharing_logs (
                id UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
                user_id UUID NOT NULL REFERENCES users(id) ON DELETE CASCADE,
                location_id UUID,
                shared_with VARCHAR(255),
                purpose VARCHAR(255),
                sharing_type VARCHAR(32),
                shared_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP,
                access_revoked BOOLEAN NOT NULL DEFAULT false,
                revoked_at TIMESTAMP WITH TIME ZONE
            )
        ");
    }

    public function down()
    {
        foreach (['location_sharing_logs', 'data_anonymization_logs', 'data_processing_records',
                  'location_privacy_settings', 'user_privacy_settings', 'data_subject_requests'] as $table) {
            $this->execute("DROP TABLE IF EXISTS {$table}");
        }
    }
}
