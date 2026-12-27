<?php

namespace Tests\Performance;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;

/**
 * HTTP latency checks against a running server. CI starts the server and seeds
 * the database before this suite runs (see the performance-tests job).
 *
 * Set PERF_BASE_URL to target another server; defaults to http://localhost:8000.
 * Budgets are loose on purpose: they catch regressions, not normal variance.
 */
#[CoversNothing]
#[CoversNothing]
class ApiLatencyTest extends TestCase
{
    private const SAMPLES = 30;
    private const HEALTH_P95_BUDGET_MS = 1000.0;
    private const CITY_LIST_P95_BUDGET_MS = 1500.0;

    private function baseUrl(): string
    {
        return rtrim(getenv('PERF_BASE_URL') ?: 'http://localhost:8000', '/');
    }

    /**
     * @return array{0: int, 1: float, 2: string|false} status, elapsed ms, body
     */
    private function timedGet(string $path): array
    {
        $context = stream_context_create([
            'http' => ['method' => 'GET', 'timeout' => 10, 'ignore_errors' => true],
        ]);

        $start = hrtime(true);
        $body = @file_get_contents($this->baseUrl() . $path, false, $context);
        $elapsedMs = (hrtime(true) - $start) / 1e6;

        $status = 0;
        if (isset($http_response_header[0]) && preg_match('#HTTP/\S+ (\d{3})#', $http_response_header[0], $m)) {
            $status = (int) $m[1];
        }

        return [$status, $elapsedMs, $body];
    }

    private function percentile(array $values, float $p): float
    {
        sort($values);
        $index = (int) ceil($p * count($values)) - 1;
        return $values[max(0, $index)];
    }

    /**
     * Runs $samples requests to $path and asserts each returns $expectedStatus
     * and the p95 latency is within $budgetMs.
     */
    private function assertLatency(string $path, int $expectedStatus, float $budgetMs): void
    {
        // Warm-up request so first-hit costs (autoload, connection setup) are not measured.
        [$warmStatus] = $this->timedGet($path);
        $this->assertSame(
            $expectedStatus,
            $warmStatus,
            "GET $path did not return $expectedStatus; is the server running at {$this->baseUrl()}?"
        );

        $times = [];
        for ($i = 0; $i < self::SAMPLES; $i++) {
            [$status, $ms] = $this->timedGet($path);
            $this->assertSame($expectedStatus, $status, "GET $path returned $status on sample $i");
            $times[] = $ms;
        }

        $p95 = $this->percentile($times, 0.95);
        $this->assertLessThan(
            $budgetMs,
            $p95,
            sprintf('GET %s p95 was %.1f ms (budget %.0f ms)', $path, $p95, $budgetMs)
        );
    }

    public function testHealthEndpointLatency(): void
    {
        $this->assertLatency('/api/health', 200, self::HEALTH_P95_BUDGET_MS);
    }

    public function testHealthBodyReportsOkAndDatabaseUp(): void
    {
        [$status, , $body] = $this->timedGet('/api/health');

        $this->assertSame(200, $status);
        $decoded = json_decode((string) $body, true);
        $this->assertIsArray($decoded);
        $this->assertSame('ok', $decoded['status'] ?? null);
        $this->assertSame('up', $decoded['database'] ?? null);
    }

    public function testCityListLatency(): void
    {
        $this->assertLatency('/api/city/index', 200, self::CITY_LIST_P95_BUDGET_MS);
    }
}
