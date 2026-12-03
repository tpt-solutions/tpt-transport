<?php
/**
 * Import or export one city's schedule as a GTFS static feed.
 *
 *   php backend/scripts/gtfs.php export <city-uuid> <directory>
 *   php backend/scripts/gtfs.php import <city-uuid> <directory>
 *
 * Import replaces the city's whole schedule and is all-or-nothing (see backend/src/Core/GtfsFeed.php).
 * Exit codes: 0 success, 1 the feed or database refused the work, 2 usage error.
 */

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../src/autoload.php';

use TPT\Core\GtfsFeed;

function gtfsUsage(): void
{
    fwrite(STDERR, "Usage:\n  php backend/scripts/gtfs.php export <city-uuid> <directory>\n  php backend/scripts/gtfs.php import <city-uuid> <directory>\n");
}

if ($argc !== 4 || !in_array($argv[1], ['export', 'import'], true)) {
    gtfsUsage();
    exit(2);
}

[, $command, $cityId, $dir] = $argv;

try {
    $counts = $command === 'export'
        ? GtfsFeed::export($cityId, $dir)
        : GtfsFeed::import($cityId, $dir);
} catch (\Throwable $e) {
    fwrite(STDERR, $command . ' failed: ' . $e->getMessage() . "\n");
    exit(1);
}

foreach ($counts as $name => $count) {
    fwrite(STDOUT, str_pad($name, 24) . $count . "\n");
}
fwrite(STDOUT, ucfirst($command) . " complete.\n");
exit(0);
