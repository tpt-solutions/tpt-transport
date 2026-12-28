<?php
namespace TPT\Api;

use TPT\Core\Request;
use TPT\Core\Response;
use TPT\Core\Database;
use TPT\Core\Auth;
use TPT\Core\RBAC;

/**
 * Main Application Class
 * Handles routing and request processing
 */
class Application
{
    /**
     * Controllers that never require a token. Everything else needs a token
     * for state-changing methods (anything other than GET/HEAD/OPTIONS).
     */
    // smsinbound authenticates the provider's request by signature (see SupportInbound), not by a token
    private const PUBLIC_CONTROLLERS = ['index', 'health', 'auth', 'smsinbound'];

    // GET is public for most controllers (README), but these expose account, staff or
    // per-user data on read, so every method needs a valid token. The policy is recorded in
    // docs/DEVELOPER_GUIDE.md ("Route authorization policy"); revisit this list when it changes.
    private const PROTECTED_READ_CONTROLLERS = [
        'admin', 'supportadmin', 'rbac',   // staff
        'trip', 'payment', 'group',        // a user's own trips, balances and groups
        'onboarding',                       // a user's own onboarding status and preferences
        'gdpr', 'privacy', 'devicefingerprinting',
        'token', 'simulator',               // cards, tokens and route simulation: staff only
    ];

    // Actions on the auth controller that need the signed-in user (AuthMiddleware sets $request->user)
    // logout is public so it can clear the cookies even when the access token has expired
    private const AUTH_ACTIONS_REQUIRING_USER = ['profile', 'updateprofile', 'changepassword'];

    // GET actions on otherwise public controllers that read a provider's own data. They need a token;
    // without one the action has no user and answers "Authentication required".
    private const PROTECTED_READ_ACTIONS = [
        'provider/dashboard', 'provider/getanalytics', 'provider/getroutes', 'provider/getvehiclelocations',
        'qr/getstats',   // the signed-in user's own QR figures
        'support/getticket', 'support/getusertickets',   // the signed-in user's own tickets (ownership check needs a user)
    ];

    private $db;
    private $auth;

    public function __construct()
    {
        // Database is a singleton; its constructor is private
        $this->db = Database::getInstance();
        $this->auth = new Auth($this->db);
    }

    /**
     * Handle incoming HTTP request
     */
    public function handleRequest($method, $uri)
    {
        $request = new Request($method, $uri);

        // Parse the URI to get controller and action
        $route = $this->parseRoute($method, $uri);

        if (!$route) {
            return Response::error('Route not found', 404);
        }

        $controllerName = $route['controller'];
        $action = $route['action'];
        $params = $route['params'];
        $middleware = $route['middleware'] ?? [];

        // Rate limits run before authentication so brute-force attempts are stopped early
        $limited = $this->enforceRateLimit($request, $method, $controllerName, $action);
        if ($limited !== null) {
            return $limited;
        }

        // Apply middleware
        $response = $this->applyMiddleware($request, $middleware, function($req) use ($controllerName, $action, $params) {
            return $this->executeController($req, $controllerName, $action, $params);
        });

        return $response;
    }

    /**
     * Apply middleware stack
     */
    private function applyMiddleware($request, $middleware, $finalHandler)
    {
        // Reverse middleware for proper execution order
        $middleware = array_reverse($middleware);

        $handler = $finalHandler;

        foreach ($middleware as $middlewareName) {
            $handler = function($req) use ($middlewareName, $handler) {
                return $this->executeMiddleware($req, $middlewareName, $handler);
            };
        }

        return $handler($request);
    }

    /**
     * Execute middleware
     */
    private function executeMiddleware($request, $middlewareName, $next)
    {
        $middlewareClass = "TPT\\Core\\Middleware\\" . ucfirst($middlewareName) . "Middleware";

        if (!class_exists($middlewareClass)) {
            return Response::error("Middleware {$middlewareName} not found", 500);
        }

        $middleware = new $middlewareClass();
        return $middleware->handle($request, $next);
    }

    /**
     * Apply rate-limit policies (rate_limit_policies) to this client IP and route.
     * Returns a 429 response when the request is over a limit, otherwise null.
     * If the limiter cannot run (for example its tables are missing), the request is
     * allowed and the failure is logged: availability is preferred to a hard stop.
     */
    private function enforceRateLimit($request, $method, $controllerName, $action)
    {
        try {
            $limiter = new \TPT\Core\RateLimit();
            $ip = $request->getClientIp() ?: 'unknown';
            $verb = strtoupper($method);
            $route = $controllerName . '/' . $action;

            $blocked = $limiter->isBlocked($ip);
            if (!empty($blocked['blocked'])) {
                return Response::error('Too many requests', 429);
            }

            $decision = $limiter->checkLimit($ip, $route, $verb);
            if (empty($decision['allowed'])) {
                return Response::error('Too many requests', 429);
            }

            $limiter->recordRequest($ip, $route, $verb, $request->getHeader('User-Agent'));
        } catch (\Throwable $e) {
            error_log('[TPT] Rate limiting unavailable: ' . $e->getMessage());
        }

        return null;
    }

    // Permission floor for sensitive routes, checked here before the controller runs. Keys are
    // "controller/action" (lower case) or "controller/*" for every action. A controller that
    // forgets its own check still cannot be reached without this permission.
    private const ROUTE_PERMISSIONS = [
        'token/*' => 'system.admin',
        'rbac/*' => 'system.admin',
        'simulator/*' => 'routes.simulate',
    ];

    // Token actions where the controller also allows the token's owner (see TokenController)
    private const ROUTE_OWNER_OR_CONTROLLER_CHECK = ['token/deactivatetoken', 'token/reportloststolen'];

    /**
     * Returns a 401/403 response when the signed-in user lacks the route's permission, otherwise null.
     */
    private function enforceRoutePermission($request, $controllerName, $action)
    {
        $controller = strtolower($controllerName);
        $key = $controller . '/' . strtolower($action);

        if (in_array($key, self::ROUTE_OWNER_OR_CONTROLLER_CHECK, true)) {
            return null;
        }
        $permission = self::ROUTE_PERMISSIONS[$key] ?? self::ROUTE_PERMISSIONS[$controller . '/*'] ?? null;
        if ($permission === null) {
            return null;
        }

        $uid = is_array($request->user) ? ($request->user['id'] ?? null) : null;
        if ($uid === null) {
            return Response::unauthorized('Authentication required');
        }
        if (!(new RBAC($this->db))->hasPermission($uid, $permission)) {
            return Response::forbidden('Insufficient permissions');
        }
        return null;
    }

    /**
     * Execute controller action
     */
    private function executeController($request, $controllerName, $action, $params)
    {
        // Check if controller exists
        $controllerClass = "TPT\\Api\\Controllers\\" . ucfirst($controllerName) . "Controller";

        if (!class_exists($controllerClass)) {
            return Response::error('Controller not found', 404);
        }

        if ($denied = $this->enforceRoutePermission($request, $controllerName, $action)) {
            return $denied;
        }

        // Instantiate controller
        $controller = new $controllerClass($this->db, $this->auth);

        // Check if action exists
        if (!method_exists($controller, $action)) {
            return Response::error('Action not found', 404);
        }

        // Two signature styles exist: action($request, $params) receives the whole array,
        // while action($request, $id, ...) takes each URL segment as its own argument.
        $reflection = new \ReflectionMethod($controller, $action);
        $second = $reflection->getParameters()[1] ?? null;
        $takesArray = $second === null
            || $second->getName() === 'params'
            || ($second->getType() instanceof \ReflectionNamedType && $second->getType()->getName() === 'array');

        if (!$takesArray && count($params) < $reflection->getNumberOfRequiredParameters() - 1) {
            return Response::error('Missing route parameter', 400);
        }

        // Call the action
        try {
            return $takesArray
                ? $controller->$action($request, $params)
                : $controller->$action($request, ...array_values($params));
        } catch (\Exception $e) {
            // Log the detail server-side; never send exception messages to clients
            error_log('[TPT] Unhandled exception in ' . $controllerClass . '::' . $action . ': ' . $e->getMessage());

            // Undefined table (SQLSTATE 42P01): the feature's schema has not been migrated yet.
            // That is a known gap, not a bug in the request, so say so with 501 rather than 500.
            if (str_contains($e->getMessage(), 'SQLSTATE[42P01]')) {
                return Response::error('This feature is not available yet: its database tables have not been created', 501);
            }

            return Response::error('Internal server error', 500);
        }
    }

    /**
     * Parse URI to extract controller, action, and parameters
     */
    private function parseRoute($method, $uri)
    {
        // Remove leading/trailing slashes
        $uri = trim($uri, '/');

        if (empty($uri)) {
            return [
                'controller' => 'index',
                'action' => 'index',
                'params' => [],
                'middleware' => []
            ];
        }

        // Split URI into segments
        $segments = explode('/', $uri);

        $controller = $segments[0] ?? 'index';
        // Kebab-case URLs (/admin/fare-schemes) name camelCase actions (fareSchemes). Dashes never matched a method before.
        $action = lcfirst(str_replace(' ', '', ucwords(str_replace('-', ' ', $segments[1] ?? 'index'))));
        $params = array_slice($segments, 2);

        return [
            'controller' => $controller,
            'action' => $action,
            'params' => $params,
            'middleware' => $this->resolveMiddleware($method, $controller, $action)
        ];
    }

    /**
     * Decide which middleware a route needs.
     * Write methods on non-public controllers require a valid token ('auth').
     */
    private function resolveMiddleware($method, $controller, $action = 'index')
    {
        // Public controllers are open, except actions that act on the signed-in user
        if (in_array(strtolower($controller), self::PUBLIC_CONTROLLERS, true)) {
            if (strtolower($controller) === 'auth'
                && in_array(strtolower($action), self::AUTH_ACTIONS_REQUIRING_USER, true)) {
                return ['auth'];
            }
            return [];
        }

        $safeMethods = ['GET', 'HEAD', 'OPTIONS'];
        $routeKey = strtolower($controller) . '/' . strtolower($action);
        if (in_array(strtoupper($method), $safeMethods, true)
            && !in_array(strtolower($controller), self::PROTECTED_READ_CONTROLLERS, true)
            && !in_array($routeKey, self::PROTECTED_READ_ACTIONS, true)) {
            return [];
        }

        return ['auth'];
    }
}
?>
