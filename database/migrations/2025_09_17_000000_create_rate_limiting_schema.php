<?php

use TPT\Core\Database;

/**
 * Tables used by TPT\Core\RateLimit and the rate-limit middleware:
 * per-window request counters, configurable policies, IP blocks and the
 * security event log. Columns follow the queries in RateLimit.php.
 */
class CreateRateLimitingSchema
{
    private function execute($sql)
    {
        return Database::getInstance()->execute($sql);
    }

    public function up()
    {
        $this->execute("
            CREATE TABLE IF NOT EXISTS rate_limit_policies (
                id UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
                name VARCHAR(100) NOT NULL UNIQUE,
                routes TEXT[] NOT NULL DEFAULT '{}',
                methods TEXT[] NOT NULL DEFAULT '{}',
                user_roles TEXT[] NOT NULL DEFAULT '{}',
                requests_per_window INTEGER NOT NULL,
                window_seconds INTEGER NOT NULL DEFAULT 60,
                priority INTEGER NOT NULL DEFAULT 0,
                is_active BOOLEAN NOT NULL DEFAULT true,
                created_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP
            )
        ");

        $this->execute("
            CREATE TABLE IF NOT EXISTS rate_limits (
                id UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
                identifier VARCHAR(255) NOT NULL,
                identifier_type VARCHAR(20),
                route VARCHAR(255) NOT NULL,
                method VARCHAR(10) NOT NULL,
                window_start TIMESTAMP WITH TIME ZONE NOT NULL,
                window_end TIMESTAMP WITH TIME ZONE NOT NULL,
                request_count INTEGER NOT NULL DEFAULT 0,
                limit_exceeded BOOLEAN NOT NULL DEFAULT false,
                blocked_until TIMESTAMP WITH TIME ZONE,
                last_request_at TIMESTAMP WITH TIME ZONE,
                user_agent TEXT,
                created_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP,
                CONSTRAINT rate_limits_window_key UNIQUE (identifier, route, method, window_start)
            )
        ");

        $this->execute("
            CREATE INDEX IF NOT EXISTS idx_rate_limits_blocked
            ON rate_limits (identifier, blocked_until)
        ");

        $this->execute("
            CREATE TABLE IF NOT EXISTS ip_blocks (
                id UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
                ip_address INET,
                ip_range CIDR,
                block_type VARCHAR(20) NOT NULL DEFAULT 'automatic',
                reason TEXT,
                severity VARCHAR(20) NOT NULL DEFAULT 'medium',
                blocked_by UUID,
                hit_count INTEGER NOT NULL DEFAULT 0,
                last_hit_at TIMESTAMP WITH TIME ZONE,
                expires_at TIMESTAMP WITH TIME ZONE,
                created_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP,
                CONSTRAINT ip_blocks_target CHECK (ip_address IS NOT NULL OR ip_range IS NOT NULL)
            )
        ");

        $this->execute("
            CREATE INDEX IF NOT EXISTS idx_ip_blocks_address
            ON ip_blocks (ip_address)
        ");

        $this->execute("
            CREATE TABLE IF NOT EXISTS security_events (
                id UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
                event_type VARCHAR(100) NOT NULL,
                source_ip VARCHAR(64),
                user_id UUID,
                route VARCHAR(255),
                method VARCHAR(10),
                details JSONB,
                created_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP
            )
        ");

        $this->execute("
            CREATE INDEX IF NOT EXISTS idx_security_events_type_created
            ON security_events (event_type, created_at)
        ");
    }

    public function down()
    {
        $this->execute("DROP TABLE IF EXISTS security_events");
        $this->execute("DROP TABLE IF EXISTS ip_blocks");
        $this->execute("DROP TABLE IF EXISTS rate_limits");
        $this->execute("DROP TABLE IF EXISTS rate_limit_policies");
    }
}
