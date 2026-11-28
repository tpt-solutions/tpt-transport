<?php
/**
 * Check a starter city template file.
 *
 * Usage: php backend/scripts/validate-city.php path/to/city.json
 * Exit code 0 when valid, 1 when invalid, 2 on usage or file errors.
 */

require_once __DIR__ . '/../vendor/autoload.php';

if ($argc !== 2) {
    fwrite(STDERR, "Usage: php backend/scripts/validate-city.php <city.json>\n");
    exit(2);
}

$json = @file_get_contents($argv[1]);
if ($json === false) {
    fwrite(STDERR, "Cannot read {$argv[1]}\n");
    exit(2);
}

$template = json_decode($json, true);
if (!is_array($template)) {
    fwrite(STDERR, 'Not a JSON object: ' . json_last_error_msg() . "\n");
    exit(2);
}

$errors = (new TPT\Core\CityTemplateValidator())->validate($template);
if ($errors) {
    foreach ($errors as $field => $messages) {
        foreach ($messages as $message) {
            echo "{$field}: {$message}\n";
        }
    }
    exit(1);
}

echo "Template is valid.\n";
exit(0);
