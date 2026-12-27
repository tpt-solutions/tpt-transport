<?php

namespace Tests\Integration;

use PHPUnit\Framework\Attributes\CoversNothing;

use PHPUnit\Framework\TestCase;

/**
 * Smoke test every public controller action over HTTP with a valid token.
 *
 * The failure it guards against: an action that calls a missing method, column or table
 * answers 500. That was the most common bug found in this codebase. The test fails on any
 * 500 that is not in tests/Integration/route-smoke-allowlist.json. Each allowlist entry needs
 * a reason, so the list shrinks as the bugs are fixed. A new 500 fails CI.
 *
 * Methods that change money or data, or that send mail, are not called (see SKIP_WORDS).
 */
#[CoversNothing]
class RouteSmokeTest extends TestCase
{
    /** Method names containing these are not called: they move money, delete data or send mail */
    private const SKIP_WORDS = [
        'delete', 'destroy', 'refund', 'transfer', 'process', 'reconcile', 'backup', 'restore',
        'webhook', 'anonymize', 'suspend', 'reactivate', 'approve', 'reject', 'deactivate', 'purge',
        'sync', 'bulk', 'register', 'password', 'reset', 'send', 'notify', 'export', 'generate',
        'import', 'logout', 'verify', 'gift', 'redeem', 'submit', 'apply', 'escalat', 'auto',
    ];

    /** A UUID that does not exist: routes should answer 404/400 for it, never 500 */
    private const MISSING_ID = '00000000-0000-0000-0000-000000000000';

    public function testNoUnexpectedServerErrors(): void
    {
        $helper = new TestHelper();
        $user = $helper->createTestUser();
        $token = $user['token'];

        $allowlist = $this->loadAllowlist();
        $controllers = $this->controllerClasses();
        $this->assertNotEmpty($controllers, 'No controllers found');

        $checked = 0;
        $unexpected = [];
        $seenAllowlisted = [];

        foreach ($controllers as $controller => $class) {
            foreach ($this->actions($class) as $action) {
                if ($this->skip($action)) {
                    continue;
                }

                $path = '/' . $controller . '/' . $action . $this->placeholders($class, $action);
                // GET is the safe default: a smoke test should not write. POST only for actions
                // that are named as creating things, with an empty body, to hit their validation.
                $method = $this->looksLikeCreate($action) ? 'POST' : 'GET';
                $response = $helper->makeRequest($method, $path, [], $token);
                $checked++;

                $key = "{$controller}/{$action}";
                if (($response['status'] ?? 0) !== 500) {
                    continue;
                }
                if (in_array($key, $allowlist, true)) {
                    $seenAllowlisted[] = $key;
                    continue;
                }
                $unexpected[] = "{$method} {$path}";
            }
        }

        // Write what was checked, so the run is auditable
        $report = sys_get_temp_dir() . '/route-smoke-report.txt';
        @file_put_contents($report, implode("\n", [
            "checked: {$checked}",
            'allowlisted 500s seen: ' . count(array_unique($seenAllowlisted)),
            'unexpected 500s: ' . count($unexpected),
            '',
            ...$unexpected,
        ]));

        $this->assertSame([], $unexpected, 'New 500 responses (add a fix, or an allowlist entry with a reason): ' . implode(', ', array_slice($unexpected, 0, 20)));
        $this->assertGreaterThan(50, $checked, 'Too few routes were exercised');
    }

    /** @return array<string,string> controller name (route segment) => fully qualified class */
    private function controllerClasses(): array
    {
        $dir = dirname(__DIR__, 2) . '/backend/src/Api/Controllers';
        $out = [];
        foreach (glob($dir . '/*Controller.php') ?: [] as $file) {
            $short = basename($file, '.php');
            $class = 'TPT\\Api\\Controllers\\' . $short;
            if (!class_exists($class)) {
                continue;
            }
            $segment = strtolower(substr($short, 0, -strlen('Controller')));
            $out[$segment] = $class;
        }
        ksort($out);
        return $out;
    }

    /** Public actions declared by the controller itself */
    private function actions(string $class): array
    {
        $ref = new \ReflectionClass($class);
        $names = [];
        foreach ($ref->getMethods(\ReflectionMethod::IS_PUBLIC) as $m) {
            if ($m->getDeclaringClass()->getName() !== $class) {
                continue;
            }
            $name = $m->getName();
            if ($name === '__construct' || str_starts_with($name, '_')) {
                continue;
            }
            $names[] = $name;
        }
        sort($names);
        return $names;
    }

    private function skip(string $action): bool
    {
        $lower = strtolower($action);
        foreach (self::SKIP_WORDS as $word) {
            if (str_contains($lower, $word)) {
                return true;
            }
        }
        return false;
    }

    private function looksLikeCreate(string $action): bool
    {
        return (bool) preg_match('/^(create|add|store|update|set|save)/i', $action);
    }

    /** One missing-id segment per parameter after the Request, so /city/show/{id} is reachable */
    private function placeholders(string $class, string $action): string
    {
        $m = (new \ReflectionClass($class))->getMethod($action);
        $extra = max(0, $m->getNumberOfParameters() - 1);
        if ($extra === 0) {
            return '';
        }
        $first = $m->getParameters()[1] ?? null;
        if ($first && $first->getName() === 'params') {
            return '/' . self::MISSING_ID;
        }
        return str_repeat('/' . self::MISSING_ID, $extra);
    }

    /** @return string[] controller/action keys that are known to answer 500 */
    private function loadAllowlist(): array
    {
        $file = __DIR__ . '/route-smoke-allowlist.json';
        if (!is_file($file)) {
            return [];
        }
        $data = json_decode((string) file_get_contents($file), true);
        $this->assertIsArray($data, 'route-smoke-allowlist.json is not valid JSON');
        $keys = [];
        foreach ($data as $entry) {
            $this->assertNotEmpty($entry['reason'] ?? '', "Allowlist entry {$entry['route']} needs a reason");
            $keys[] = $entry['route'];
        }
        return $keys;
    }
}
