<?php
/**
 * Grants the groups.* and payments.create permissions to passenger-type roles.
 *
 * 2025_10_03_000000_seed_missing_permissions makes these grants, but on a fresh database it runs
 * before database/seed.php creates the roles. Its grants then matched no rows, and passengers got
 * 403 on every group route. This migration applies the same grants to databases that already ran
 * that migration. Re-running is safe: grants are inserted only when missing.
 */

require_once __DIR__ . '/2025_10_03_000000_seed_missing_permissions.php';

class GrantGroupPermissionsToRoles
{
    public function __construct()
    {
    }

    public function up()
    {
        (new SeedMissingPermissions())->up();
    }

    public function down()
    {
        // Grants are left in place: removing them would revoke group access from existing users.
    }
}
