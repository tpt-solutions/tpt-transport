<?php

namespace Tests\Security;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use TPT\Api\Application;
use TPT\Core\Response;

// Application needs the app config constants (DB_*, JWT_*) and the non-PSR core loader.
require_once __DIR__ . '/../../backend/config/config.php';
require_once __DIR__ . '/../../backend/src/autoload.php';

/**
 * Every state-changing route must reject requests without a token.
 * Requires the test database (CI provides one per job; see .github/workflows/ci.yml).
 */
#[CoversClass(Application::class)]
class ProtectedRoutesTest extends TestCase
{
    /**
     * @return array{0: int, 1: array} HTTP status and the response body
     */
    private function dispatch(string $method, string $uri): array
    {
        $_SERVER['REQUEST_METHOD'] = $method;
        $_SERVER['REQUEST_URI'] = $uri;
        unset($_SERVER['HTTP_AUTHORIZATION']);

        $app = new Application();
        $body = $app->handleRequest($method, $uri);

        return [Response::getHttpStatus(), is_array($body) ? $body : []];
    }

    #[DataProvider('protectedWriteRoutes')]
    public function testWriteRouteRejectsMissingToken(string $method, string $uri): void
    {
        [$status] = $this->dispatch($method, $uri);

        $this->assertSame(401, $status, "$method $uri must return 401 without a token");
    }

    public static function protectedWriteRoutes(): array
    {
        return [
            'city destroy'              => ['DELETE', '/city/destroy/1'],
            'traffic updateDataSource'  => ['PUT', '/traffic/updateDataSource/1'],
            'traffic bulk update'       => ['POST', '/traffic/bulkUpdateTrafficData/1'],
            'provider registerProvider' => ['POST', '/ProviderIntegration/registerProvider'],
            'geographic createRegion'   => ['POST', '/Geographic/createRegion'],
        ];
    }

    public function testPublicHealthRouteDoesNotRequireToken(): void
    {
        [$status, $body] = $this->dispatch('GET', '/health');

        $this->assertNotSame(401, $status);
        $this->assertNotSame('Authentication token required', $body['message'] ?? null);
    }

    public function testLoginRouteIsNotBehindTheTokenCheck(): void
    {
        // Bad or empty credentials may legitimately return 401/422; they must not be the token-gate error.
        [, $body] = $this->dispatch('POST', '/auth/login');

        $this->assertNotSame('Authentication token required', $body['message'] ?? null);
    }
}
