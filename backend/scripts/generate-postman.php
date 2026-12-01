<?php
/**
 * Build a Postman v2.1 collection from backend/api-docs/openapi.json, so the
 * collection cannot drift from the routes. Run generate-openapi.php first.
 *
 * Usage:  php backend/scripts/generate-postman.php [spec-file] [output-file]
 * Default output: docs/POSTMAN_COLLECTION.json
 */

$root = dirname(__DIR__, 2);
$specFile = $argv[1] ?? $root . '/backend/api-docs/openapi.json';
$output = $argv[2] ?? $root . '/docs/POSTMAN_COLLECTION.json';

$spec = json_decode((string) file_get_contents($specFile), true);
if (!is_array($spec) || !isset($spec['paths'])) {
    fwrite(STDERR, "Cannot read OpenAPI spec at {$specFile}" . PHP_EOL);
    exit(1);
}

// One folder per controller tag, in alphabetical order
$folders = [];
foreach ($spec['paths'] as $path => $operations) {
    foreach ($operations as $method => $op) {
        $tag = $op['tags'][0] ?? 'Other';
        $folders[$tag][] = buildRequest($method, $path, $op);
    }
}
ksort($folders);

$items = [];
foreach ($folders as $tag => $requests) {
    $items[] = ['name' => $tag, 'item' => $requests];
}

$collection = [
    'info' => [
        'name' => 'TPT Transport API',
        'description' => 'Generated from backend/api-docs/openapi.json by backend/scripts/generate-postman.php. Do not edit by hand.',
        'schema' => 'https://schema.getpostman.com/json/collection/v2.1.0/collection.json',
    ],
    'variable' => [
        ['key' => 'base_url', 'value' => 'http://localhost:8000', 'type' => 'string'],
        ['key' => 'token', 'value' => '', 'type' => 'string'],
    ],
    'auth' => [
        'type' => 'bearer',
        'bearer' => [['key' => 'token', 'value' => '{{token}}', 'type' => 'string']],
    ],
    'item' => $items,
];

$json = json_encode($collection, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
if ($json === false) {
    fwrite(STDERR, 'Failed to encode collection: ' . json_last_error_msg() . PHP_EOL);
    exit(1);
}
file_put_contents($output, $json . PHP_EOL);

$count = 0;
foreach ($folders as $requests) {
    $count += count($requests);
}
echo "Wrote {$output}: " . count($folders) . " folders, {$count} requests" . PHP_EOL;

/**
 * @return array<string, mixed>
 */
function buildRequest(string $method, string $path, array $op): array
{
    $variables = [];
    foreach ($op['parameters'] ?? [] as $param) {
        if (($param['in'] ?? '') === 'path') {
            $variables[] = ['key' => $param['name'], 'value' => '', 'description' => 'Path parameter'];
        }
    }

    $request = [
        'method' => strtoupper($method),
        'header' => [['key' => 'Accept', 'value' => 'application/json']],
        'url' => [
            'raw' => '{{base_url}}' . $path,
            'host' => ['{{base_url}}'],
            'path' => array_merge(['api'], array_map(
                fn($segment) => preg_replace('/^\{(.+)\}$/', '{{$1}}', $segment),
                array_slice(explode('/', trim($path, '/')), 1)
            )),
            'variable' => $variables,
        ],
        'description' => $op['description'] ?? '',
    ];

    if (strtoupper($method) !== 'GET') {
        $request['header'][] = ['key' => 'Content-Type', 'value' => 'application/json'];
        $request['body'] = ['mode' => 'raw', 'raw' => '{}'];
    }

    // Requests with bearerAuth in the spec inherit the collection's bearer token; others opt out
    if (!isset($op['security'])) {
        $request['auth'] = ['type' => 'noauth'];
    }

    return ['name' => $op['summary'] ?? ($method . ' ' . $path), 'request' => $request];
}
