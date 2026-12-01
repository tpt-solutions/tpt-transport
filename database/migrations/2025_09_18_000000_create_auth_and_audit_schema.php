<?php

use TPT\Core\Database;

/**
 * Tables written by the auth flows (AuthManager, JWTHandler, AuthController),
 * consent recording (GDPRController) and the audit logger (AuditLogger).
 * Columns are taken from the INSERT/UPDATE/SELECT statements in those classes.
 *
 * Not created here: password_resets (AuthController writes it, but the reset flow
 * reads password_reset_tokens; see todo.md) and mfa_tokens (MFAManager inserts a
 * dynamic column set that needs its own review).
 */
class CreateAuthAndAuditSchema
{
    private function execute($sql)
    {
        return Database::getInstance()->execute($sql);
    }

    public function up()
    {
        $this->execute("
            CREATE TABLE IF NOT EXISTS audit_logs (
                id UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
                event_type VARCHAR(100) NOT NULL,
                event_category VARCHAR(50),
                severity VARCHAR(20),
                user_id UUID,
                session_id VARCHAR(255),
                ip_address VARCHAR(64),
                user_agent TEXT,
                location_data JSONB,
                device_fingerprint VARCHAR(255),
                resource_type VARCHAR(100),
                resource_id VARCHAR(255),
                action VARCHAR(100),
                old_values JSONB,
                new_values JSONB,
                metadata JSONB,
                api_endpoint VARCHAR(255),
                http_method VARCHAR(10),
                response_status INTEGER,
                processing_time_ms NUMERIC(12, 3),
                error_message TEXT,
                compliance_flags JSONB,
                retention_period_days INTEGER,
                is_compliance_event BOOLEAN NOT NULL DEFAULT false,
                requires_review BOOLEAN NOT NULL DEFAULT false,
                reviewed_by UUID,
                review_notes TEXT,
                created_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP,
                expires_at TIMESTAMP WITH TIME ZONE
            )
        ");
        $this->execute("CREATE INDEX IF NOT EXISTS idx_audit_logs_user_created ON audit_logs (user_id, created_at)");
        $this->execute("CREATE INDEX IF NOT EXISTS idx_audit_logs_type_created ON audit_logs (event_type, created_at)");

        $this->execute("
            CREATE TABLE IF NOT EXISTS refresh_tokens (
                id UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
                user_id UUID NOT NULL REFERENCES users(id) ON DELETE CASCADE,
                token_hash VARCHAR(128) NOT NULL UNIQUE,
                device_fingerprint VARCHAR(255),
                ip_address VARCHAR(64),
                user_agent TEXT,
                is_valid BOOLEAN NOT NULL DEFAULT true,
                expires_at TIMESTAMP WITH TIME ZONE NOT NULL,
                created_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP
            )
        ");
        $this->execute("CREATE INDEX IF NOT EXISTS idx_refresh_tokens_user ON refresh_tokens (user_id)");

        $this->execute("
            CREATE TABLE IF NOT EXISTS password_reset_tokens (
                id UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
                user_id UUID NOT NULL REFERENCES users(id) ON DELETE CASCADE,
                token_hash VARCHAR(128) NOT NULL UNIQUE,
                expires_at TIMESTAMP WITH TIME ZONE NOT NULL,
                used BOOLEAN NOT NULL DEFAULT false,
                used_at TIMESTAMP WITH TIME ZONE,
                created_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP
            )
        ");

        $this->execute("
            CREATE TABLE IF NOT EXISTS email_verification_tokens (
                id UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
                user_id UUID NOT NULL REFERENCES users(id) ON DELETE CASCADE,
                token_hash VARCHAR(128) NOT NULL UNIQUE,
                email_address VARCHAR(255) NOT NULL,
                expires_at TIMESTAMP WITH TIME ZONE NOT NULL,
                verified BOOLEAN NOT NULL DEFAULT false,
                verified_at TIMESTAMP WITH TIME ZONE,
                created_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP
            )
        ");

        $this->execute("
            CREATE TABLE IF NOT EXISTS login_attempts (
                id UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
                identifier VARCHAR(255) NOT NULL,
                user_id UUID REFERENCES users(id) ON DELETE SET NULL,
                ip_address VARCHAR(64),
                user_agent TEXT,
                success BOOLEAN NOT NULL DEFAULT false,
                failure_reason VARCHAR(100),
                device_fingerprint VARCHAR(255),
                attempted_at TIMESTAMP WITH TIME ZONE NOT NULL DEFAULT CURRENT_TIMESTAMP
            )
        ");
        $this->execute("CREATE INDEX IF NOT EXISTS idx_login_attempts_identifier ON login_attempts (identifier, attempted_at)");

        $this->execute("
            CREATE TABLE IF NOT EXISTS account_lockouts (
                id UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
                user_id UUID REFERENCES users(id) ON DELETE CASCADE,
                identifier VARCHAR(255),
                lockout_reason VARCHAR(100) NOT NULL,
                failed_attempts INTEGER NOT NULL DEFAULT 0,
                lockout_duration_minutes INTEGER NOT NULL DEFAULT 0,
                locked_until TIMESTAMP WITH TIME ZONE NOT NULL,
                created_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP
            )
        ");
        $this->execute("CREATE INDEX IF NOT EXISTS idx_account_lockouts_identifier ON account_lockouts (identifier, created_at)");

        $this->execute("
            CREATE TABLE IF NOT EXISTS user_consents (
                id UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
                user_id UUID NOT NULL REFERENCES users(id) ON DELETE CASCADE,
                consent_type VARCHAR(100) NOT NULL,
                consented BOOLEAN NOT NULL,
                consent_version VARCHAR(50),
                consented_at TIMESTAMP WITH TIME ZONE,
                consent_text TEXT,
                ip_address VARCHAR(64),
                user_agent TEXT,
                created_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP,
                CONSTRAINT user_consents_user_type_key UNIQUE (user_id, consent_type)
            )
        ");
    }

    public function down()
    {
        $this->execute("DROP TABLE IF EXISTS user_consents");
        $this->execute("DROP TABLE IF EXISTS account_lockouts");
        $this->execute("DROP TABLE IF EXISTS login_attempts");
        $this->execute("DROP TABLE IF EXISTS email_verification_tokens");
        $this->execute("DROP TABLE IF EXISTS password_reset_tokens");
        $this->execute("DROP TABLE IF EXISTS refresh_tokens");
        $this->execute("DROP TABLE IF EXISTS audit_logs");
    }
}
