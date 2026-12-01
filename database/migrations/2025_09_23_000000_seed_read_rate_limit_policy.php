<?php

use TPT\Core\Database;

/**
 * Per-IP ceiling for GET requests ("api-reads"), so read endpoints are not unlimited.
 * 600 per minute is a generous API ceiling: it leaves room for normal passenger apps and
 * for the test suites, which share one client IP. Re-running is safe.
 */
class SeedReadRateLimitPolicy
{
    private function execute($sql, $params = [])
    {
        return Database::getInstance()->execute($sql, $params);
    }

    public function up()
    {
        $this->execute("
            INSERT INTO rate_limit_policies
                (name, routes, methods, user_roles, requests_per_window, window_seconds, priority, is_active)
            VALUES
                ('api-reads', '{*}', '{GET}', '{}', 600, 60, 5, true)
            ON CONFLICT (name) DO NOTHING
        ");
    }

    public function down()
    {
        $this->execute("DELETE FROM rate_limit_policies WHERE name = 'api-reads'");
    }
}
