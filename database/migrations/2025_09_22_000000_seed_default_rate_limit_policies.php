<?php

use TPT\Core\Database;

/**
 * Default rate-limit policies, enforced per client IP by Api\Application::enforceRateLimit().
 * Routes use the controller/action form ("auth/login"). Re-running is safe.
 */
class SeedDefaultRateLimitPolicies
{
    private function execute($sql, $params = [])
    {
        return Database::getInstance()->execute($sql, $params);
    }

    public function up()
    {
        // Credential endpoints: brute-force and enumeration protection
        $this->execute("
            INSERT INTO rate_limit_policies
                (name, routes, methods, user_roles, requests_per_window, window_seconds, priority, is_active)
            VALUES
                ('auth-credentials', '{auth/login,auth/register,auth/requestPasswordReset,auth/resetPassword}', '{POST}', '{}', 10, 900, 100, true)
            ON CONFLICT (name) DO NOTHING
        ");

        // All state-changing requests: a generous per-IP ceiling
        $this->execute("
            INSERT INTO rate_limit_policies
                (name, routes, methods, user_roles, requests_per_window, window_seconds, priority, is_active)
            VALUES
                ('api-writes', '{*}', '{POST,PUT,PATCH,DELETE}', '{}', 300, 60, 10, true)
            ON CONFLICT (name) DO NOTHING
        ");
    }

    public function down()
    {
        $this->execute("DELETE FROM rate_limit_policies WHERE name IN ('auth-credentials', 'api-writes')");
    }
}
