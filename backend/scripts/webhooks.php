<?php
/**
 * Operator webhooks (trip.completed). See backend/src/Core/WebhookDispatcher.php.
 *
 *   php backend/scripts/webhooks.php configure <provider-code> <https-url>
 *       Sets the provider's webhook URL and prints a new signing secret. The secret is shown once.
 *   php backend/scripts/webhooks.php dispatch
 *       Sends every due delivery once, then prints the counts. Run it from cron or a worker, every minute.
 *
 * Exit codes: 0 success, 1 failure, 2 usage error.
 */

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../src/autoload.php';

use TPT\Core\Database;
use TPT\Core\WebhookDispatcher;

function webhooksUsage(): void
{
    fwrite(STDERR, "Usage:\n  php backend/scripts/webhooks.php configure <provider-code> <https-url>\n  php backend/scripts/webhooks.php dispatch\n");
}

if ($argc < 2) {
    webhooksUsage();
    exit(2);
}

try {
    $db = Database::getInstance();
    switch ($argv[1]) {
        case 'configure':
            if ($argc !== 4) {
                webhooksUsage();
                exit(2);
            }
            $secret = WebhookDispatcher::configure($db, $argv[2], $argv[3]);
            fwrite(STDOUT, "Webhook configured for {$argv[2]}.\nSigning secret (shown once, store it now): {$secret}\n");
            exit(0);

        case 'dispatch':
            $counts = WebhookDispatcher::deliverDue($db);
            fwrite(STDOUT, "delivered {$counts['delivered']}, retry {$counts['retry']}, failed {$counts['failed']}\n");
            exit(0);

        default:
            webhooksUsage();
            exit(2);
    }
} catch (\Throwable $e) {
    fwrite(STDERR, 'webhooks failed: ' . $e->getMessage() . "\n");
    exit(1);
}
