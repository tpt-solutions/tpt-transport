<?php

namespace TPT\Core;

/**
 * Route management for administrators.
 *
 * Decisions (follow the recommended defaults):
 *   - A route is identified by its provider and route code. Two providers may use the same code.
 *   - Routes are never deleted from here: trips and fares refer to them. Removing a route means deactivating it.
 *   - Only the fields listed in EDITABLE can be changed. Route geometry is not edited here.
 */
class RouteAdmin
{
    public static function list(Database $db, int $page, int $limit): array
    {
        $page = max(1, $page);
        $limit = min(100, max(1, $limit));
        $total = (int) $db->fetchOne('SELECT COUNT(*) AS c FROM routes')['c'];
        $rows = $db->fetchAll(
            self::SELECT . ' ORDER BY p.code, r.route_code LIMIT ? OFFSET ?',
            [$limit, ($page - 1) * $limit]
        );
        return [
            'routes' => array_map([self::class, 'shape'], $rows),
            'pagination' => [
                'page' => $page,
                'limit' => $limit,
                'total' => $total,
                'total_pages' => max(1, (int) ceil($total / $limit)),
            ],
        ];
    }

    public static function detail(Database $db, string $id): ?array
    {
        $row = $db->fetchOne(self::SELECT . ' WHERE r.id = ?', [$id]);
        return $row ? self::shape($row) : null;
    }

    /**
     * @throws \InvalidArgumentException for bad input or an unknown provider
     * @throws \DomainException when the provider already has this route code
     */
    public static function create(Database $db, array $data): array
    {
        $providerCode = self::text($data, 'provider_code', 50, true);
        $routeCode = self::text($data, 'route_code', 50, true);
        $provider = $db->fetchOne('SELECT id FROM transport_providers WHERE code = ?', [$providerCode]);
        if (!$provider) {
            throw new \InvalidArgumentException("No transport provider with code '{$providerCode}'");
        }
        if ($db->fetchOne('SELECT id FROM routes WHERE provider_id = ? AND route_code = ?', [$provider['id'], $routeCode])) {
            throw new \DomainException("Provider {$providerCode} already has a route {$routeCode}");
        }

        $fields = self::validated($data, true);
        $row = $db->fetchOne(
            'INSERT INTO routes (provider_id, route_code, name, description, start_location, end_location,
                                 distance_km, route_type, route_color, is_active)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?) RETURNING id',
            [
                $provider['id'], $routeCode, $fields['name'], $fields['description'] ?? null,
                $fields['start_location'], $fields['end_location'], $fields['distance_km'] ?? null,
                $fields['route_type'] ?? 3, $fields['route_color'] ?? null, $fields['is_active'] ?? true,
            ]
        );
        return self::detail($db, $row['id']);
    }

    /** @throws \InvalidArgumentException for bad input or no changes */
    public static function update(Database $db, string $id, array $data): ?array
    {
        if (!$db->fetchOne('SELECT id FROM routes WHERE id = ?', [$id])) {
            return null;
        }
        $fields = self::validated($data, false);
        if ($fields === []) {
            throw new \InvalidArgumentException('Nothing to change');
        }
        $fields['updated_at'] = date('c');
        $db->update('routes', $fields, 'id = ?', [$id]);
        return self::detail($db, $id);
    }

    private static function validated(array $data, bool $creating): array
    {
        $out = [];
        if ($creating || array_key_exists('name', $data)) {
            $out['name'] = self::text($data, 'name', 255, $creating);
        }
        if ($creating || array_key_exists('start_location', $data)) {
            $out['start_location'] = self::text($data, 'start_location', 255, $creating);
        }
        if ($creating || array_key_exists('end_location', $data)) {
            $out['end_location'] = self::text($data, 'end_location', 255, $creating);
        }
        if (array_key_exists('description', $data)) {
            $out['description'] = $data['description'] === null ? null : self::text($data, 'description', 2000, false);
        }
        if ($creating && isset($data['distance_km'])) {
            if (!is_numeric($data['distance_km']) || $data['distance_km'] < 0 || $data['distance_km'] > 10000) {
                throw new \InvalidArgumentException('distance_km must be between 0 and 10000');
            }
            $out['distance_km'] = (float) $data['distance_km'];
        }
        if (array_key_exists('route_type', $data)) {
            if (!is_numeric($data['route_type']) || (int) $data['route_type'] < 0 || (int) $data['route_type'] > 7) {
                throw new \InvalidArgumentException('route_type must be 0 to 7');
            }
            $out['route_type'] = (int) $data['route_type'];
        }
        if (array_key_exists('route_color', $data)) {
            $color = $data['route_color'] === null || $data['route_color'] === '' ? null : strtoupper((string) $data['route_color']);
            if ($color !== null && !preg_match('/^[0-9A-F]{6}$/', $color)) {
                throw new \InvalidArgumentException('route_color must be six hex digits');
            }
            $out['route_color'] = $color;
        }
        if (array_key_exists('is_active', $data)) {
            if (!is_bool($data['is_active'])) {
                throw new \InvalidArgumentException('is_active must be true or false');
            }
            $out['is_active'] = $data['is_active'];
        }
        return $out;
    }

    private static function text(array $data, string $key, int $max, bool $required): string
    {
        $value = trim((string) ($data[$key] ?? ''));
        if ($value === '') {
            if ($required) {
                throw new \InvalidArgumentException("{$key} is required");
            }
            return '';
        }
        if (mb_strlen($value) > $max) {
            throw new \InvalidArgumentException("{$key} must be at most {$max} characters");
        }
        return $value;
    }

    private const SELECT = "
        SELECT r.id, r.route_code, r.name, r.description, r.start_location, r.end_location, r.distance_km,
               r.estimated_duration_minutes, r.route_type, r.route_color, r.is_active,
               p.code AS provider_code, p.name AS provider_name
        FROM routes r JOIN transport_providers p ON p.id = r.provider_id
    ";

    private static function shape(array $row): array
    {
        return [
            'id' => $row['id'],
            'route_code' => $row['route_code'],
            'name' => $row['name'],
            'description' => $row['description'],
            'start_location' => $row['start_location'],
            'end_location' => $row['end_location'],
            'distance_km' => $row['distance_km'] === null ? null : (float) $row['distance_km'],
            'estimated_duration_minutes' => $row['estimated_duration_minutes'] === null ? null : (int) $row['estimated_duration_minutes'],
            'route_type' => (int) $row['route_type'],
            'route_color' => $row['route_color'],
            'is_active' => (bool) $row['is_active'],
            'provider' => ['code' => $row['provider_code'], 'name' => $row['provider_name']],
        ];
    }
}
