<?php
/**
 * PHPUnit bootstrap: Composer autoload, app configuration, and the core loader.
 * Does not connect to a database. Tests that need one connect themselves
 * (CI provides the database; see .github/workflows/ci.yml).
 */

require_once __DIR__ . '/../backend/vendor/autoload.php';
require_once __DIR__ . '/../backend/config/config.php';
require_once __DIR__ . '/../backend/src/autoload.php';
