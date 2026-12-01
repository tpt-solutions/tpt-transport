<?php
/**
 * Generate an OpenAPI 3.0 document from the controllers.
 *
 * Routes are /api/{controller}/{action}/{params...} (see Api\Application::parseRoute),
 * so each public action on each controller becomes one path. Controllers are
 * read by reflection only; none is instantiated, so no database is needed.
 *
 * Usage:  php backend/scripts/generate-openapi.php [output-file]
 * Default output: backend/api-docs/openapi.json (served by Swagger UI at /api-docs/)
 */

$backend = dirname(__DIR__);
require_once $backend . '/src/autoload.php';

$output = $argv[1] ?? $backend . '/api-docs/openapi.json';

// Mirror Application::PUBLIC_CONTROLLERS and the GET-is-public rule in resolveMiddleware()
$publicControllers = ['index', 'health', 'auth'];
// Actions with these name prefixes are read-only and documented as GET
$readPrefixes = ['index', 'show', 'get', 'list', 'search', 'check', 'statistics', 'by', 'find', 'validate', 'export', 'health', 'status'];

$paths = [];
$skipped = [];

$files = glob($backend . '/src/Api/Controllers/*Controller.php') ?: [];
sort($files);

foreach ($files as $file) {
    $short = basename($file, '.php');
    $fqcn = 'TPT\\Api\\Controllers\\' . $short;
    if (!class_exists($fqcn)) {
        $skipped[] = $fqcn . ' (class not loadable)';
        continue;
    }

    // Route key: the name before "Controller", lower-cased (CityController -> city)
    $key = strtolower(substr($short, 0, -strlen('Controller')));
    $class = new ReflectionClass($fqcn);

    foreach ($class->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
        $name = $method->getName();

        // Only actions declared on this controller, not constructors, magic methods or inherited helpers
        if ($method->getDeclaringClass()->getName() !== $fqcn || str_starts_with($name, '__')) {
            continue;
        }

        // First parameter is the Request
        $rest = array_slice($method->getParameters(), 1);

        $pathParams = [];
        $arrayStyle = false;
        foreach ($rest as $param) {
            $type = $param->getType();
            $isArray = $param->getName() === 'params'
                || ($type instanceof ReflectionNamedType && $type->getName() === 'array');
            if ($isArray) {
                $arrayStyle = true;
                break;
            }
            if ($param->isOptional()) {
                break;
            }
            $pathParams[] = $param->getName();
        }

        $segments = ['/api', $key, $name];
        foreach ($pathParams as $p) {
            $segments[] = '{' . $p . '}';
        }
        $path = implode('/', $segments);

        $httpMethod = 'post';
        foreach ($readPrefixes as $prefix) {
            if (str_starts_with($name, $prefix)) {
                $httpMethod = 'get';
                break;
            }
        }

        $public = in_array($key, $publicControllers, true) || $httpMethod === 'get';

        $parametersSpec = [];
        foreach ($pathParams as $p) {
            $parametersSpec[] = [
                'name' => $p,
                'in' => 'path',
                'required' => true,
                'schema' => ['type' => 'string'],
            ];
        }

        $description = 'Dispatch selects the action by path only; any HTTP method reaches it. '
            . 'The method shown is the one the action is meant for.';
        if ($arrayStyle) {
            $description .= ' Extra path segments after the route are accepted and passed to the action as an array.';
        }

        $operation = [
            'operationId' => $key . '_' . $name,
            'tags' => [ucfirst($key)],
            'summary' => ucfirst($key) . '::' . $name,
            'description' => $description,
            'parameters' => $parametersSpec,
            'responses' => [
                '200' => ['description' => 'Success'],
                '400' => ['description' => 'Missing or invalid route parameter'],
                '401' => ['description' => 'Missing or invalid bearer token'],
                '404' => ['description' => 'Controller or action not found'],
                '422' => ['description' => 'Validation failed'],
                '500' => ['description' => 'Internal server error'],
            ],
        ];
        if (!$public) {
            $operation['security'] = [['bearerAuth' => []]];
        }

        $paths[$path][$httpMethod] = $operation;
    }
}

ksort($paths);

$spec = [
    'openapi' => '3.0.3',
    'info' => [
        'title' => 'TPT Transport API',
        'version' => '0.1.0',
        'description' => 'Generated from the controllers by backend/scripts/generate-openapi.php. '
            . 'Request and response bodies are not described yet; see docs/API_DOCUMENTATION.md. '
            . 'Public controllers: ' . implode(', ', $publicControllers) . '. GET is public for every controller.',
    ],
    'servers' => [['url' => '/']],
    'paths' => $paths,
    'components' => [
        'securitySchemes' => [
            'bearerAuth' => ['type' => 'http', 'scheme' => 'bearer', 'bearerFormat' => 'JWT'],
        ],
    ],
];

$json = json_encode($spec, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
if ($json === false) {
    fwrite(STDERR, 'Failed to encode spec: ' . json_last_error_msg() . PHP_EOL);
    exit(1);
}

if (!is_dir(dirname($output))) {
    mkdir(dirname($output), 0775, true);
}
file_put_contents($output, $json . PHP_EOL);

$operations = 0;
foreach ($paths as $ops) {
    $operations += count($ops);
}
echo "Wrote {$output}: " . count($paths) . " paths, {$operations} operations" . PHP_EOL;
foreach ($skipped as $s) {
    fwrite(STDERR, "Skipped {$s}" . PHP_EOL);
}
