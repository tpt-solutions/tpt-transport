<?php

// Converts a PHP_CodeSniffer checkstyle XML report into GitHub Actions
// workflow annotations (::error / ::warning), with repo-relative paths.
//
// Usage: php .github/scripts/phpcs-annotations.php <checkstyle-report.xml>

declare(strict_types=1);

if ($argc < 2) {
    fwrite(STDERR, "Usage: php phpcs-annotations.php <checkstyle-report.xml>\n");
    exit(2);
}

$reportPath = $argv[1];

if (!is_file($reportPath)) {
    // phpcs did not write a report; say so rather than pass silently.
    echo "::warning::PHPCS report not found at {$reportPath}; no annotations emitted\n";
    exit(0);
}

$xml = simplexml_load_file($reportPath);
if ($xml === false) {
    echo "::error::Could not parse PHPCS report at {$reportPath}\n";
    exit(2);
}

$root = str_replace('\\', '/', getcwd()) . '/';

// Escaping required by the GitHub workflow command spec.
function escapeData(string $s): string
{
    return str_replace(['%', "\r", "\n"], ['%25', '%0D', '%0A'], $s);
}

function escapeProp(string $s): string
{
    return str_replace([':', ',', '%', "\r", "\n"], ['%3A', '%2C', '%25', '%0D', '%0A'], $s);
}

$errors = 0;
$warnings = 0;

foreach ($xml->file as $file) {
    $path = str_replace('\\', '/', (string) $file['name']);
    if (str_starts_with($path, $root)) {
        $path = substr($path, strlen($root));
    }

    foreach ($file->error as $violation) {
        $isError = (string) $violation['severity'] === 'error';
        $severity = $isError ? 'error' : 'warning';
        $isError ? $errors++ : $warnings++;

        printf(
            "::%s file=%s,line=%d,col=%d,title=%s::%s\n",
            $severity,
            escapeProp($path),
            (int) $violation['line'],
            (int) $violation['column'],
            escapeProp((string) $violation['source']),
            escapeData((string) $violation['message'])
        );
    }
}

echo "PHPCS: {$errors} error(s), {$warnings} warning(s)\n";
