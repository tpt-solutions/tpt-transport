<?php
namespace TPT\Api\Controllers;

use TPT\Core\Database;
use TPT\Core\Auth;
use TPT\Core\Request;
use TPT\Core\Response;
use TPT\Core\DriverManager;
use TPT\Core\RouteAdmin;
use TPT\Core\Validator;
use TPT\Core\Logger;

/**
 * Admin Controller
 * Handles administrative operations and dashboard data
 */
class AdminController
{
    private $db;
    private $auth;
    private $validator;
    private $logger;

    public function __construct($db, $auth)
    {
        $this->db = $db;
        $this->auth = $auth;
        $this->validator = new Validator();
        $this->logger = new Logger();
    }

    /**
     * Get admin dashboard overview
     */
    public function dashboard(Request $request, $params)
    {
        if (!$this->auth->hasPermission($request, 'admin.dashboard.view')) {
            return Response::error('Unauthorized', 403);
        }

        try {
            $stats = [
                'users' => $this->getUserStats(),
                'trips' => $this->getTripStats(),
                'revenue' => $this->getRevenueStats(),
                'providers' => $this->getProviderStats(),
                'system' => $this->getSystemStats()
            ];

            return Response::success($stats);
        } catch (\Exception $e) {
            $this->logger->error('Dashboard error: ' . $e->getMessage());
            return Response::error('Failed to load dashboard', 500);
        }
    }

    /**
     * Get user management data
     */
    /**
     * Users, under /admin/users:
     *   GET    /admin/users                      list (?search=, ?status=active|suspended, ?page=, ?limit=)
     *   GET    /admin/users/{id}                 one user with roles and USD balance (no phone number)
     *   PUT    /admin/users/{id}                 update flags (updateUser)
     *   POST   /admin/users/{id}/suspend         deactivate and end the user's refresh-token sessions; reason required
     *   POST   /admin/users/{id}/reactivate     reactivate
     */
    public function users(Request $request, $params)
    {
        $id = $params[0] ?? null;
        $action = $params[1] ?? null;
        $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

        if ($id === null) {
            return $this->listUsers($request);
        }
        if ($action === 'suspend' || $action === 'reactivate') {
            return $this->setUserActive($request, $id, $action, $method);
        }
        if ($action !== null) {
            return Response::error('Action not found', 404);
        }
        if ($method === 'PUT') {
            return $this->updateUser($request, [$id]);
        }
        return $this->userDetail($request, $id);
    }

    private function listUsers(Request $request)
    {
        if (!$this->auth->hasPermission($request, 'admin.users.view')) {
            return Response::error('Unauthorized', 403);
        }

        $page = (int) ($request->getQuery('page') ?? 1);
        $limit = (int) ($request->getQuery('limit') ?? 50);
        $search = $request->getQuery('search');
        $status = $request->getQuery('status');

        try {
            $offset = ($page - 1) * $limit;

            $whereClause = '';
            $params = [];

            if ($search) {
                $whereClause .= ' AND (email ILIKE ? OR first_name ILIKE ? OR last_name ILIKE ?)';
                $params[] = "%{$search}%";
                $params[] = "%{$search}%";
                $params[] = "%{$search}%";
            }

            if ($status) {
                $whereClause .= ' AND is_active = ?';
                $params[] = $status === 'active';
            }

            // No phone number: it is stored encrypted and is not needed to list accounts
            $users = $this->db->fetchAll("
                SELECT u.id, u.email, u.first_name, u.last_name, u.is_active,
                       u.email_verified, u.phone_verified, u.created_at, u.last_login_at AS last_login,
                       (SELECT r.name FROM user_roles ur JOIN roles r ON r.id = ur.role_id
                         WHERE ur.user_id = u.id ORDER BY r.hierarchy_level DESC NULLS LAST LIMIT 1) AS role,
                       (SELECT COALESCE(SUM(b.amount), 0) FROM balances b
                         WHERE b.user_id = u.id AND b.currency = 'USD') AS balance
                FROM users u
                WHERE 1=1 {$whereClause}
                ORDER BY u.created_at DESC
                LIMIT ? OFFSET ?
            ", array_merge($params, [$limit, $offset]));
            foreach ($users as &$user) {
                $user['status'] = $user['is_active'] ? 'active' : 'suspended';
                $user['role'] = $user['role'] ?? 'passenger';
                $user['balance'] = (float) $user['balance'];
            }
            unset($user);

            $total = $this->db->fetchOne("
                SELECT COUNT(*) as count FROM users WHERE 1=1 {$whereClause}
            ", $params)['count'];

            return Response::success([
                'users' => $users,
                'pagination' => [
                    'page' => $page,
                    'limit' => $limit,
                    'total' => $total,
                    'total_pages' => max(1, (int) ceil($total / $limit))
                ]
            ]);
        } catch (\Exception $e) {
            $this->logger->error('Users list error: ' . $e->getMessage());
            return Response::error('Failed to load users', 500);
        }
    }

    private function userDetail(Request $request, $userId)
    {
        if (!$this->auth->hasPermission($request, 'admin.users.view')) {
            return Response::error('Unauthorized', 403);
        }
        $user = $this->db->fetchOne(
            "SELECT id, email, first_name, last_name, is_active, email_verified, phone_verified,
                    created_at, last_login_at AS last_login
             FROM users WHERE id = ?",
            [$userId]
        );
        if (!$user) {
            return Response::error('User not found', 404);
        }
        $user['roles'] = array_column($this->db->fetchAll(
            'SELECT r.name FROM user_roles ur JOIN roles r ON r.id = ur.role_id WHERE ur.user_id = ? ORDER BY r.name',
            [$userId]
        ), 'name');
        $user['status'] = $user['is_active'] ? 'active' : 'suspended';
        $balance = $this->db->fetchOne("SELECT COALESCE(SUM(amount), 0) AS b FROM balances WHERE user_id = ? AND currency = 'USD'", [$userId]);
        $user['balance'] = (float) $balance['b'];
        return Response::success($user);
    }

    private function setUserActive(Request $request, $userId, $action, $method)
    {
        if (!$this->auth->hasPermission($request, 'admin.users.update')) {
            return Response::error('Unauthorized', 403);
        }
        if ($method !== 'POST') {
            return Response::error('Method not allowed', 405);
        }
        if ($userId === $request->user['id']) {
            return Response::error('You cannot suspend or reactivate your own account', 409);
        }

        $suspend = $action === 'suspend';
        $reason = trim((string) $request->input('reason', ''));
        if ($suspend && $reason === '') {
            return Response::error('A reason is required', 422);
        }

        try {
            $this->db->beginTransaction();
            $updated = $this->db->fetchOne(
                'UPDATE users SET is_active = ? WHERE id = ? RETURNING id',
                [!$suspend, $userId]
            );
            if (!$updated) {
                $this->db->rollback();
                return Response::error('User not found', 404);
            }
            if ($suspend) {
                // Access tokens are short-lived JWTs; ending the refresh sessions stops renewal
                $this->db->execute(
                    "UPDATE refresh_tokens SET is_valid = false, revoked_at = CURRENT_TIMESTAMP,
                            revoked_reason = ? WHERE user_id = ? AND is_valid = true",
                    ['account suspended: ' . substr($reason, 0, 200), $userId]
                );
            }
            $this->db->commit();
            $this->logger->info("User {$userId} " . ($suspend ? 'suspended' : 'reactivated') . " by " . $request->user['id']);
            return Response::success(['id' => $userId, 'status' => $suspend ? 'suspended' : 'active'],
                $suspend ? 'User suspended' : 'User reactivated');
        } catch (\Exception $e) {
            $this->db->rollback();
            $this->logger->error('User status error: ' . $e->getMessage());
            return Response::error('Failed to update user', 500);
        }
    }

    /**
     * Update user status
     */
    public function updateUser(Request $request, $params)
    {
        if (!$this->auth->hasPermission($request, 'admin.users.update')) {
            return Response::error('Unauthorized', 403);
        }

        $userId = $params[0] ?? null;
        if (!$userId) {
            return Response::error('User ID required', 400);
        }

        $data = $request->getBody();
        $allowedFields = ['is_active', 'email_verified', 'phone_verified'];

        try {
            $updateData = [];
            foreach ($allowedFields as $field) {
                if (isset($data[$field])) {
                    $updateData[$field] = $data[$field];
                }
            }

            if (empty($updateData)) {
                return Response::error('No valid fields to update', 400);
            }

            $result = $this->db->update('users', $updateData, 'id = ?', [$userId]);

            if ($result) {
                $this->logger->info("User {$userId} updated by admin");
                return Response::success(['message' => 'User updated successfully']);
            } else {
                return Response::error('User not found', 404);
            }
        } catch (\Exception $e) {
            $this->logger->error('User update error: ' . $e->getMessage());
            return Response::error('Failed to update user', 500);
        }
    }

    /**
     * Routes, under /admin/routes (admin.routes.view to read, admin.routes.update to change):
     *   GET    /admin/routes          one page
     *   GET    /admin/routes/{id}     one route
     *   POST   /admin/routes          create (provider_code, route_code, name, start_location, end_location, ...)
     *   PUT    /admin/routes/{id}     edit the listed fields
     *   DELETE /admin/routes/{id}     deactivate (routes are not deleted: trips and fares refer to them)
     * Rules are in TPT\Core\RouteAdmin.
     */
    public function routes(Request $request, $params)
    {
        $routeId = $params[0] ?? null;
        $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
        $write = $method !== 'GET';
        $permission = $write ? 'admin.routes.update' : 'admin.routes.view';
        if (!$this->auth->hasPermission($request, $permission)) {
            return Response::error('Unauthorized', 403);
        }

        try {
            if ($routeId === null) {
                if ($method === 'POST') {
                    $route = RouteAdmin::create($this->db, (array) $request->getBody());
                    return Response::success($route, 'Route created', 201);
                }
                if ($method !== 'GET') {
                    return Response::error('Method not allowed', 405);
                }
                $page = (int) ($request->getQuery('page') ?? 1);
                $limit = (int) ($request->getQuery('limit') ?? 50);
                return Response::success(RouteAdmin::list($this->db, $page, $limit));
            }

            if (($params[1] ?? null) !== null) {
                return Response::error('Action not found', 404);
            }
            if ($method === 'GET') {
                $route = RouteAdmin::detail($this->db, $routeId);
                return $route ? Response::success($route) : Response::error('Route not found', 404);
            }
            if ($method === 'PUT') {
                $route = RouteAdmin::update($this->db, $routeId, (array) $request->getBody());
                return $route ? Response::success($route, 'Route updated') : Response::error('Route not found', 404);
            }
            if ($method === 'DELETE') {
                $route = RouteAdmin::update($this->db, $routeId, ['is_active' => false]);
                return $route ? Response::success($route, 'Route deactivated') : Response::error('Route not found', 404);
            }
            return Response::error('Method not allowed', 405);

        } catch (\DomainException $e) {
            return Response::error($e->getMessage(), 409);
        } catch (\InvalidArgumentException $e) {
            return Response::error($e->getMessage(), 422);
        } catch (\Exception $e) {
            $this->logger->error('Route admin error: ' . $e->getMessage());
            return Response::error('Failed to update route', 500);
        }
    }

    /**
     * Trips, under /admin/trips (permission admin.trips.view):
     *   GET /admin/trips       one page, with stats for the period
     *                          (?status=, ?start_date=, ?end_date=, ?provider_id=, ?page=, ?limit=)
     *   GET /admin/trips/{id}  one trip
     * Only the passenger's name and email are returned. Locations are not.
     */
    public function trips(Request $request, $params)
    {
        if (!$this->auth->hasPermission($request, 'admin.trips.view')) {
            return Response::error('Unauthorized', 403);
        }

        $tripId = $params[0] ?? null;
        if ($tripId !== null) {
            if (($params[1] ?? null) !== null) {
                return Response::error('Action not found', 404);
            }
            $row = $this->db->fetchOne(self::TRIP_SELECT . ' WHERE t.id = ?', [$tripId]);
            return $row ? Response::success($this->shapeTrip($row)) : Response::error('Trip not found', 404);
        }

        try {
            $startDate = $request->getQuery('start_date') ?? date('Y-m-d', strtotime('-30 days'));
            $endDate = $request->getQuery('end_date') ?? date('Y-m-d');
            if (!self::isIsoDate((string) $startDate) || !self::isIsoDate((string) $endDate)) {
                return Response::error('Dates must be YYYY-MM-DD', 422);
            }
            $page = max(1, (int) ($request->getQuery('page') ?? 1));
            $limit = min(100, max(1, (int) ($request->getQuery('limit') ?? 50)));

            $where = ['t.start_time::date BETWEEN ? AND ?'];
            $bind = [$startDate, $endDate];
            $status = $request->getQuery('status');
            if (in_array($status, ['active', 'completed', 'cancelled', 'suspended'], true)) {
                $where[] = 't.status = ?';
                $bind[] = $status;
            }
            $providerId = $request->getQuery('provider_id');
            if ($providerId !== null) {
                if (!preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', (string) $providerId)) {
                    return Response::error('provider_id must be a UUID', 422);
                }
                $where[] = 'r.provider_id = ?';
                $bind[] = $providerId;
            }
            $clause = 'WHERE ' . implode(' AND ', $where);

            $total = (int) $this->db->fetchOne(
                "SELECT COUNT(*) AS c FROM trips t LEFT JOIN routes r ON r.id = t.route_id {$clause}",
                $bind
            )['c'];
            $rows = $this->db->fetchAll(
                self::TRIP_SELECT . " {$clause} ORDER BY t.start_time DESC LIMIT ? OFFSET ?",
                array_merge($bind, [$limit, ($page - 1) * $limit])
            );

            $stats = $this->db->fetchOne(
                "SELECT COUNT(*) AS total_trips, COALESCE(SUM(t.distance_km), 0) AS total_distance,
                        COALESCE(SUM(t.fare_amount), 0) AS total_revenue, COALESCE(AVG(t.fare_amount), 0) AS avg_fare,
                        COUNT(DISTINCT t.user_id) AS unique_users
                 FROM trips t LEFT JOIN routes r ON r.id = t.route_id {$clause}",
                $bind
            );

            return Response::success([
                'trips' => array_map(fn ($row) => $this->shapeTrip($row), $rows),
                'stats' => $stats,
                'period' => ['start' => $startDate, 'end' => $endDate],
                'pagination' => [
                    'page' => $page,
                    'limit' => $limit,
                    'total' => $total,
                    'total_pages' => max(1, (int) ceil($total / $limit)),
                ],
            ]);
        } catch (\Exception $e) {
            $this->logger->error('Trips list error: ' . $e->getMessage());
            return Response::error('Failed to load trip data', 500);
        }
    }

    private const TRIP_SELECT = "
        SELECT t.id, t.status, t.start_time, t.end_time, t.distance_km, t.fare_amount,
               t.checkin_method, t.checkout_method, t.created_at,
               u.first_name AS user_first_name, u.last_name AS user_last_name, u.email AS user_email,
               r.name AS route_name, r.route_code, p.name AS provider_name, p.code AS provider_code
        FROM trips t
        LEFT JOIN users u ON u.id = t.user_id
        LEFT JOIN routes r ON r.id = t.route_id
        LEFT JOIN transport_providers p ON p.id = r.provider_id
    ";

    private static function isIsoDate(string $value): bool
    {
        if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $value, $m)) {
            return false;
        }
        return checkdate((int) $m[2], (int) $m[3], (int) $m[1]);
    }

    private function shapeTrip(array $row): array
    {
        return [
            'id' => $row['id'],
            'status' => $row['status'],
            'start_time' => $row['start_time'],
            'end_time' => $row['end_time'],
            'distance_km' => $row['distance_km'] === null ? null : (float) $row['distance_km'],
            'fare_amount' => $row['fare_amount'] === null ? null : (float) $row['fare_amount'],
            'checkin_method' => $row['checkin_method'],
            'checkout_method' => $row['checkout_method'],
            'user' => ['first_name' => $row['user_first_name'], 'last_name' => $row['user_last_name'], 'email' => $row['user_email']],
            'route' => ['name' => $row['route_name'], 'code' => $row['route_code']],
            'driver' => ['name' => $row['provider_name'], 'code' => $row['provider_code']],
        ];
    }

    /**
     * Transport providers, under /admin/providers (admin.providers.view):
     *   GET /admin/providers       list with route and completed-trip counts
     *   GET /admin/providers/{id}  one provider
     * Secrets are never returned: the API key hash and the webhook signing secret stay in the database.
     */
    public function providers(Request $request, $params)
    {
        if (!$this->auth->hasPermission($request, 'admin.providers.view')) {
            return Response::error('Unauthorized', 403);
        }

        $providerId = $params[0] ?? null;
        if ($providerId !== null && ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'PUT') {
            return $this->updateProvider($request, [$providerId]);
        }
        $select = "
            SELECT p.id, p.code, p.name, p.type, p.website, p.contact_email, p.contact_phone,
                   p.is_active, p.webhook_url, (p.webhook_secret_encrypted IS NOT NULL) AS webhook_configured,
                   p.created_at,
                   (SELECT COUNT(*) FROM routes r WHERE r.provider_id = p.id) AS routes_count,
                   (SELECT COUNT(*) FROM trips t JOIN routes r ON r.id = t.route_id
                     WHERE r.provider_id = p.id AND t.status = 'completed') AS trips_count
            FROM transport_providers p
        ";

        try {
            if ($providerId !== null) {
                if (($params[1] ?? null) !== null) {
                    return Response::error('Action not found', 404);
                }
                $provider = $this->db->fetchOne($select . ' WHERE p.id = ?', [$providerId]);
                return $provider ? Response::success($provider) : Response::error('Provider not found', 404);
            }

            $providers = $this->db->fetchAll($select . ' ORDER BY p.created_at DESC LIMIT 200');
            return Response::success(['providers' => $providers]);
        } catch (\Exception $e) {
            $this->logger->error('Providers list error: ' . $e->getMessage());
            return Response::error('Failed to load providers', 500);
        }
    }

    /**
     * Update provider status
     */
    public function updateProvider(Request $request, $params)
    {
        if (!$this->auth->hasPermission($request, 'admin.providers.update')) {
            return Response::error('Unauthorized', 403);
        }

        $providerId = $params[0] ?? null;
        if (!$providerId) {
            return Response::error('Provider ID required', 400);
        }

        $data = $request->getBody();

        try {
            $updateData = [];
            $allowedFields = ['is_active', 'api_key_hash'];

            foreach ($allowedFields as $field) {
                if (isset($data[$field])) {
                    $updateData[$field] = $field === 'api_key_hash' ? password_hash($data[$field], PASSWORD_DEFAULT) : $data[$field];
                }
            }

            if (empty($updateData)) {
                return Response::error('No valid fields to update', 400);
            }

            $result = $this->db->update('transport_providers', $updateData, 'id = ?', [$providerId]);

            if ($result) {
                $this->logger->info("Provider {$providerId} updated by admin");
                return Response::success(['message' => 'Provider updated successfully']);
            } else {
                return Response::error('Provider not found', 404);
            }
        } catch (\Exception $e) {
            $this->logger->error('Provider update error: ' . $e->getMessage());
            return Response::error('Failed to update provider', 500);
        }
    }

    /**
     * Get fare schemes management
     */
    /**
     * Fare schemes, under /admin/fare-schemes:
     *   GET /admin/fare-schemes              list (admin.fares.view)
     *   GET /admin/fare-schemes/{id}         one scheme with its rules (admin.fares.view)
     *   PUT /admin/fare-schemes/{id}         activate or deactivate: {"is_active": true|false} (admin.fares.update)
     * Creating and editing schemes and their rules is not available here yet.
     */
    public function fareSchemes(Request $request, $params)
    {
        $schemeId = $params[0] ?? null;
        $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

        if ($schemeId !== null && ($params[1] ?? null) !== null) {
            return Response::error('Action not found', 404);
        }
        if ($method === 'PUT' && $schemeId !== null) {
            if (!$this->auth->hasPermission($request, 'admin.fares.update')) {
                return Response::error('Unauthorized', 403);
            }
            if (!is_bool($request->input('is_active'))) {
                return Response::error('is_active must be true or false', 422);
            }
            $updated = $this->db->fetchOne('UPDATE fare_schemes SET is_active = ?, updated_at = CURRENT_TIMESTAMP WHERE id = ? RETURNING id', [$request->input('is_active'), $schemeId]);
            return $updated ? Response::success($this->shapeScheme($this->schemeRow($schemeId)), 'Fare scheme updated') : Response::error('Fare scheme not found', 404);
        }
        if ($method !== 'GET') {
            return Response::error('Method not allowed', 405);
        }
        if (!$this->auth->hasPermission($request, 'admin.fares.view')) {
            return Response::error('Unauthorized', 403);
        }

        try {
            if ($schemeId !== null) {
                $row = $this->schemeRow($schemeId);
                if (!$row) {
                    return Response::error('Fare scheme not found', 404);
                }
                $scheme = $this->shapeScheme($row);
                $scheme['rules'] = $this->db->fetchAll(
                    'SELECT id, route_id, user_category, base_fare, per_km_rate, minimum_fare, maximum_fare,
                            discount_percentage, is_active, created_at
                     FROM fare_rules WHERE scheme_id = ? ORDER BY created_at',
                    [$schemeId]
                );
                return Response::success($scheme);
            }

            $rows = $this->db->fetchAll(
                "SELECT fs.id, fs.name, fs.description, fs.is_global, fs.is_active, fs.valid_from, fs.valid_until,
                        fs.created_at, p.name AS provider_name, p.code AS provider_code,
                        (SELECT COUNT(*) FROM fare_rules fr WHERE fr.scheme_id = fs.id) AS rules_count
                 FROM fare_schemes fs
                 LEFT JOIN transport_providers p ON p.id = fs.provider_id
                 ORDER BY fs.created_at DESC
                 LIMIT 200"
            );
            return Response::success(['schemes' => array_map(fn ($r) => $this->shapeScheme($r), $rows)]);
        } catch (\Exception $e) {
            $this->logger->error('Fare schemes error: ' . $e->getMessage());
            return Response::error('Failed to load fare schemes', 500);
        }
    }

    private function schemeRow($schemeId)
    {
        return $this->db->fetchOne(
            "SELECT fs.id, fs.name, fs.description, fs.is_global, fs.is_active, fs.valid_from, fs.valid_until,
                    fs.created_at, p.name AS provider_name, p.code AS provider_code,
                    (SELECT COUNT(*) FROM fare_rules fr WHERE fr.scheme_id = fs.id) AS rules_count
             FROM fare_schemes fs
             LEFT JOIN transport_providers p ON p.id = fs.provider_id
             WHERE fs.id = ?",
            [$schemeId]
        );
    }

    private function shapeScheme(array $row): array
    {
        $row['is_global'] = (bool) $row['is_global'];
        $row['is_active'] = (bool) $row['is_active'];
        $row['rules_count'] = (int) $row['rules_count'];
        $row['scope'] = $row['is_global'] ? 'global' : ($row['provider_name'] ?? 'provider');
        return $row;
    }

    /**
     * Get system configuration
     */
    /**
     * Configuration status (admin.config.view), read from the server environment. Shows whether each part is
     * configured, never the values, and never a secret. Settings are changed in the environment and the app
     * restarted: nothing here is stored or enforced in the database.
     */
    public function config(Request $request, $params)
    {
        if (!$this->auth->hasPermission($request, 'admin.config.view')) {
            return Response::error('Unauthorized', 403);
        }

        $set = fn (string $name) => (string) getenv($name) !== '';
        try {
            $webhookProviders = (int) $this->db->fetchOne(
                'SELECT COUNT(*) AS c FROM transport_providers WHERE webhook_secret_encrypted IS NOT NULL'
            )['c'];

            return Response::success([
                'app' => [
                    'environment' => getenv('APP_ENV') ?: 'development',
                    'session_driver' => getenv('SESSION_DRIVER') ?: 'redis',
                    'log_level' => getenv('LOG_LEVEL') ?: 'default',
                ],
                'email' => [
                    'driver' => getenv('MAIL_DRIVER') ?: 'log',
                    'smtp_host_set' => $set('SMTP_HOST'),
                    'verification_required' => strtolower((string) getenv('EMAIL_VERIFICATION_REQUIRED')) === 'true',
                ],
                'payments' => [
                    'stripe_configured' => $set('STRIPE_SECRET_KEY'),
                    'paypal_configured' => $set('PAYPAL_CLIENT_ID') && $set('PAYPAL_CLIENT_SECRET'),
                ],
                'channels' => [
                    'sms_inbound_configured' => $set('SMS_WEBHOOK_URL') && $set('SMS_WEBHOOK_AUTH_TOKEN'),
                    'qr_tickets_configured' => $set('QR_TICKET_SIGNING_KEY'),
                    'providers_with_webhook' => $webhookProviders,
                ],
            ]);
        } catch (\Exception $e) {
            $this->logger->error('Config error: ' . $e->getMessage());
            return Response::error('Failed to load configuration', 500);
        }
    }

    /**
     * Update system configuration
     */
    /**
     * Settings cannot be changed from the admin screens: they live in the server environment. Refused with 501,
     * so nothing claims to have been saved.
     */
    public function updateConfig(Request $request, $params)
    {
        if (!$this->auth->hasPermission($request, 'admin.config.update')) {
            return Response::error('Unauthorized', 403);
        }
        return Response::error('Settings are read-only here: change the server environment and restart the app', 501);
    }

    /**
     * /admin/settings: the settings screen. Read with GET (config), refused with PUT (updateConfig).
     */
    public function settings(Request $request, $params)
    {
        $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
        if ($method === 'GET') {
            return $this->config($request, $params);
        }
        return $this->updateConfig($request, $params);
    }

    /**
     * Get audit logs
     */
    public function auditLogs(Request $request, $params)
    {
        if (!$this->auth->hasPermission($request, 'admin.audit.view')) {
            return Response::error('Unauthorized', 403);
        }

        $page = (int) ($request->getQuery('page') ?? 1);
        $limit = (int) ($request->getQuery('limit') ?? 100);
        $userId = $request->getQuery('user_id');
        $action = $request->getQuery('action');

        try {
            $offset = ($page - 1) * $limit;

            $whereClause = '';
            $params = [];

            if ($userId) {
                $whereClause .= ' AND user_id = ?';
                $params[] = $userId;
            }

            if ($action) {
                $whereClause .= ' AND action = ?';
                $params[] = $action;
            }

            $logs = $this->db->fetchAll("
                SELECT
                    a.*,
                    u.email as user_email,
                    u.first_name,
                    u.last_name
                FROM audit_log a
                LEFT JOIN users u ON a.user_id = u.id
                WHERE 1=1 {$whereClause}
                ORDER BY a.created_at DESC
                LIMIT ? OFFSET ?
            ", array_merge($params, [$limit, $offset]));

            $total = $this->db->fetchOne("
                SELECT COUNT(*) as count FROM audit_log a WHERE 1=1 {$whereClause}
            ", $params)['count'];

            return Response::success([
                'logs' => $logs,
                'pagination' => [
                    'page' => $page,
                    'limit' => $limit,
                    'total' => $total,
                    'pages' => ceil($total / $limit)
                ]
            ]);
        } catch (\Exception $e) {
            $this->logger->error('Audit logs error: ' . $e->getMessage());
            return Response::error('Failed to load audit logs', 500);
        }
    }

    /**
     * Bulk operations on users
     */
    public function bulkUsers(Request $request, $params)
    {
        if (!$this->auth->hasPermission($request, 'admin.users.bulk')) {
            return Response::error('Unauthorized', 403);
        }

        $data = $request->getBody();
        $operation = $data['operation'] ?? '';
        $userIds = $data['user_ids'] ?? [];

        if (empty($userIds) || !is_array($userIds)) {
            return Response::error('User IDs array required', 400);
        }

        try {
            $placeholders = str_repeat('?,', count($userIds) - 1) . '?';
            $affected = 0;

            switch ($operation) {
                case 'activate':
                    $affected = $this->db->execute(
                        "UPDATE users SET is_active = true WHERE id IN ({$placeholders})",
                        $userIds
                    );
                    break;

                case 'deactivate':
                    $affected = $this->db->execute(
                        "UPDATE users SET is_active = false WHERE id IN ({$placeholders})",
                        $userIds
                    );
                    break;

                case 'delete':
                    // Soft delete by deactivating
                    $affected = $this->db->execute(
                        "UPDATE users SET is_active = false WHERE id IN ({$placeholders})",
                        $userIds
                    );
                    break;

                default:
                    return Response::error('Invalid operation', 400);
            }

            $this->logger->info("Bulk operation '{$operation}' performed on {$affected} users by admin");
            return Response::success([
                'message' => "Operation completed successfully",
                'affected_count' => $affected
            ]);
        } catch (\Exception $e) {
            $this->logger->error('Bulk operation error: ' . $e->getMessage());
            return Response::error('Bulk operation failed', 500);
        }
    }

    // Private helper methods

    private function getUserStats()
    {
        return $this->db->fetchOne("
            SELECT
                COUNT(*) as total,
                COUNT(CASE WHEN is_active = true THEN 1 END) as active,
                COUNT(CASE WHEN DATE(created_at) = CURRENT_DATE THEN 1 END) as today,
                COUNT(CASE WHEN DATE(created_at) >= DATE_TRUNC('month', CURRENT_DATE) THEN 1 END) as this_month
            FROM users
        ");
    }

    private function getTripStats()
    {
        return $this->db->fetchOne("
            SELECT
                COUNT(*) as total,
                COUNT(CASE WHEN status = 'active' THEN 1 END) as active,
                COUNT(CASE WHEN status = 'completed' THEN 1 END) as completed,
                COUNT(CASE WHEN DATE(start_time) = CURRENT_DATE THEN 1 END) as today,
                AVG(distance_km) as avg_distance,
                SUM(distance_km) as total_distance
            FROM trips
            WHERE DATE(start_time) >= DATE_TRUNC('month', CURRENT_DATE - INTERVAL '1 month')
        ");
    }

    private function getRevenueStats()
    {
        return $this->db->fetchOne("
            SELECT
                SUM(amount) as total,
                SUM(CASE WHEN DATE(created_at) = CURRENT_DATE THEN amount END) as today,
                SUM(CASE WHEN DATE(created_at) >= DATE_TRUNC('month', CURRENT_DATE) THEN amount END) as this_month,
                COUNT(CASE WHEN type = 'topup' THEN 1 END) as topups,
                COUNT(CASE WHEN type = 'payment' THEN 1 END) as payments
            FROM transactions
            WHERE status = 'completed'
        ");
    }

    private function getProviderStats()
    {
        return $this->db->fetchOne("
            SELECT
                COUNT(*) as total,
                COUNT(CASE WHEN is_active = true THEN 1 END) as active,
                COUNT(CASE WHEN DATE(created_at) >= DATE_TRUNC('month', CURRENT_DATE) THEN 1 END) as this_month
            FROM transport_providers
        ");
    }

    private function getSystemStats()
    {
        return [
            'uptime' => '99.9%', // Would be calculated from system metrics
            'memory_usage' => '45%', // Would be calculated from system metrics
            'cpu_usage' => '23%', // Would be calculated from system metrics
            'active_connections' => 1250, // Would be tracked in real-time
            'last_backup' => date('Y-m-d H:i:s', strtotime('-2 hours')) // Would be tracked
        ];
    }

    /**
     * Driver applications, under /admin/drivers:
     *   GET  /admin/drivers                 list (optional ?status=, ?page=, ?limit=)
     *   GET  /admin/drivers/{id}            one driver
     *   POST /admin/drivers/{id}/approve    approve (or reinstate a suspended driver)
     *   POST /admin/drivers/{id}/reject     reject a pending application; reason required
     *   POST /admin/drivers/{id}/suspend    suspend an approved driver; reason required
     * Rules are in TPT\Core\DriverManager.
     */
    public function drivers(Request $request, $params)
    {
        $driverId = $params[0] ?? null;
        $action = $params[1] ?? null;
        $write = in_array($action, ['approve', 'reject', 'suspend'], true);

        if (!$this->auth->hasPermission($request, $write ? 'admin.drivers.update' : 'admin.drivers.view')) {
            return Response::error('Unauthorized', 403);
        }

        try {
            if ($driverId === null) {
                $result = DriverManager::list(
                    $this->db,
                    $request->getQuery('status'),
                    (int) ($request->getQuery('page') ?? 1),
                    (int) ($request->getQuery('limit') ?? 50)
                );
                return Response::success($result);
            }

            if (!$write) {
                if ($action !== null) {
                    return Response::error('Action not found', 404);
                }
                $driver = DriverManager::detail($this->db, $driverId);
                return $driver ? Response::success($driver) : Response::error('Driver not found', 404);
            }

            if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
                return Response::error('Method not allowed', 405);
            }
            $reviewerId = $request->user['id'];
            $reason = trim((string) $request->input('reason', ''));

            $driver = match ($action) {
                'approve' => DriverManager::approve($this->db, $driverId, $reviewerId),
                'reject' => $reason === '' ? null : DriverManager::reject($this->db, $driverId, $reviewerId, $reason),
                'suspend' => $reason === '' ? null : DriverManager::suspend($this->db, $driverId, $reviewerId, $reason),
            };
            if ($driver === null) {
                return Response::error('A reason is required', 422);
            }
            $this->logger->info("Driver {$action}: {$driverId} by {$reviewerId}");
            return Response::success($driver, 'Driver ' . $action . 'd');

        } catch (\DomainException $e) {
            return Response::error($e->getMessage(), 409);
        } catch (\InvalidArgumentException $e) {
            return Response::error($e->getMessage(), 422);
        } catch (\Exception $e) {
            $this->logger->error('Driver management error: ' . $e->getMessage());
            return Response::error('Failed to update driver', 500);
        }
    }

    /**
     * The ledger (transactions table), under /admin/transactions and /admin/payments (permission admin.payments.view):
     *   GET  /admin/transactions              list (?type=, ?status=, ?page=, ?limit=)
     *   GET  /admin/transactions/{id}         one transaction, with the account holder's email
     *   GET  /admin/payments                  the same list, for the payments screen
     *   POST /admin/payments/{id}/refund      not available: refunds go through a payment gateway, which
     *                                         needs credentials that are not configured here (501)
     * Gateway metadata is not returned: it can hold card and account references.
     */
    public function transactions(Request $request, $params)
    {
        if (!$this->auth->hasPermission($request, 'admin.payments.view')) {
            return Response::error('Unauthorized', 403);
        }

        $id = $params[0] ?? null;
        if ($id !== null) {
            $row = $this->db->fetchOne(
                "SELECT t.id, t.user_id, t.group_id, t.trip_id, t.type, t.amount, t.currency, t.payment_method,
                        t.external_transaction_id, t.status, t.description, t.processed_at, t.created_at,
                        u.email AS user_email
                 FROM transactions t LEFT JOIN users u ON u.id = t.user_id
                 WHERE t.id = ?",
                [$id]
            );
            return $row ? Response::success($row) : Response::error('Transaction not found', 404);
        }

        return Response::success($this->transactionPage($request));
    }

    public function payments(Request $request, $params)
    {
        $id = $params[0] ?? null;
        $action = $params[1] ?? null;
        if ($action === 'refund') {
            if (!$this->auth->hasPermission($request, 'admin.payments.reconcile')) {
                return Response::error('Unauthorized', 403);
            }
            return Response::error('Refunds are not available yet: they need a configured payment gateway', 501);
        }
        if ($id !== null) {
            return Response::error('Action not found', 404);
        }
        return $this->transactions($request, []);
    }

    private function transactionPage(Request $request): array
    {
        $page = max(1, (int) ($request->getQuery('page') ?? 1));
        $limit = min(100, max(1, (int) ($request->getQuery('limit') ?? 50)));
        $where = [];
        $params = [];
        $types = ['topup', 'payment', 'gift', 'transfer', 'refund'];
        $statuses = ['pending', 'completed', 'failed', 'refunded', 'cancelled'];
        if (in_array($request->getQuery('type'), $types, true)) {
            $where[] = 't.type = ?';
            $params[] = $request->getQuery('type');
        }
        if (in_array($request->getQuery('status'), $statuses, true)) {
            $where[] = 't.status = ?';
            $params[] = $request->getQuery('status');
        }
        $clause = $where ? 'WHERE ' . implode(' AND ', $where) : '';

        $total = (int) $this->db->fetchOne("SELECT COUNT(*) AS c FROM transactions t {$clause}", $params)['c'];
        $rows = $this->db->fetchAll(
            "SELECT t.id, t.user_id, t.type, t.amount, t.currency, t.payment_method, t.status,
                    t.description, t.created_at, u.email AS user_email
             FROM transactions t LEFT JOIN users u ON u.id = t.user_id
             {$clause}
             ORDER BY t.created_at DESC
             LIMIT ? OFFSET ?",
            array_merge($params, [$limit, ($page - 1) * $limit])
        );

        return [
            'transactions' => $rows,
            'pagination' => [
                'page' => $page,
                'limit' => $limit,
                'total' => $total,
                'total_pages' => max(1, (int) ceil($total / $limit)),
            ],
        ];
    }
}
?>
