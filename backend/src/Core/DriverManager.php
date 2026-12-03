<?php

namespace TPT\Core;

/**
 * Driver applications and status changes.
 *
 * Transitions (follow the recommended defaults):
 *   pending  --approve-->  approved     grants the driver role
 *   pending  --reject-->   rejected     (no role)
 *   approved --suspend-->  suspended    removes the driver role
 *   suspended --approve--> approved     reinstates (grants the role again)
 *   rejected  --------->   nothing: a rejected applicant applies again only by deleting the profile (admin task)
 *
 * Each change is one conditional UPDATE, so two admins acting at once cannot both succeed.
 */
class DriverManager
{
    public const STATUSES = ['pending', 'approved', 'rejected', 'suspended'];
    private const ROLE = 'driver';

    /** Apply to become a driver. One profile per user. */
    public static function apply(Database $db, string $userId, ?string $vehicleMake, ?string $vehicleModel): array
    {
        $existing = $db->fetchOne('SELECT status FROM driver_profiles WHERE user_id = ?', [$userId]);
        if ($existing) {
            throw new \DomainException('You already have a driver application (status: ' . $existing['status'] . ')');
        }
        $db->insert('driver_profiles', [
            'user_id' => $userId,
            'status' => 'pending',
            'vehicle_make' => $vehicleMake,
            'vehicle_model' => $vehicleModel,
        ]);
        return self::detail($db, $userId);
    }

    /** One page of drivers, optionally filtered by status. */
    public static function list(Database $db, ?string $status, int $page, int $limit): array
    {
        if ($status !== null && !in_array($status, self::STATUSES, true)) {
            throw new \InvalidArgumentException('status must be one of: ' . implode(', ', self::STATUSES));
        }
        $page = max(1, $page);
        $limit = min(100, max(1, $limit));

        $where = $status === null ? '' : 'WHERE dp.status = ?';
        $params = $status === null ? [] : [$status];

        $total = (int) $db->fetchOne("SELECT COUNT(*) AS c FROM driver_profiles dp {$where}", $params)['c'];
        $rows = $db->fetchAll(
            "SELECT dp.user_id AS id, u.first_name, u.last_name, u.email, dp.status,
                    dp.vehicle_make, dp.vehicle_model, dp.created_at,
                    (SELECT COUNT(*) FROM trips t WHERE t.user_id = dp.user_id) AS total_trips
             FROM driver_profiles dp
             JOIN users u ON u.id = dp.user_id
             {$where}
             ORDER BY dp.created_at DESC
             LIMIT ? OFFSET ?",
            array_merge($params, [$limit, ($page - 1) * $limit])
        );

        return [
            'drivers' => $rows,
            'pagination' => [
                'page' => $page,
                'limit' => $limit,
                'total' => $total,
                'total_pages' => max(1, (int) ceil($total / $limit)),
            ],
        ];
    }

    public static function detail(Database $db, string $userId): ?array
    {
        return $db->fetchOne(
            "SELECT dp.user_id AS id, u.first_name, u.last_name, u.email, dp.status, dp.status_reason,
                    dp.vehicle_make, dp.vehicle_model, dp.provider_id, dp.reviewed_at, dp.created_at,
                    (SELECT COUNT(*) FROM trips t WHERE t.user_id = dp.user_id) AS total_trips
             FROM driver_profiles dp JOIN users u ON u.id = dp.user_id
             WHERE dp.user_id = ?",
            [$userId]
        ) ?: null;
    }

    /**
     * @return array the driver after the change
     * @throws \DomainException when the driver is not in a state the change allows
     */
    public static function approve(Database $db, string $userId, string $reviewerId): array
    {
        return self::transition($db, $userId, $reviewerId, ['pending', 'suspended'], 'approved', null, true);
    }

    public static function reject(Database $db, string $userId, string $reviewerId, string $reason): array
    {
        return self::transition($db, $userId, $reviewerId, ['pending'], 'rejected', $reason, false);
    }

    public static function suspend(Database $db, string $userId, string $reviewerId, string $reason): array
    {
        return self::transition($db, $userId, $reviewerId, ['approved'], 'suspended', $reason, false);
    }

    private static function transition(Database $db, string $userId, string $reviewerId, array $from, string $to, ?string $reason, bool $grant): array
    {
        $placeholders = implode(',', array_fill(0, count($from), '?'));
        $changed = $db->fetchOne(
            "UPDATE driver_profiles
             SET status = ?, status_reason = ?, reviewed_by = ?, reviewed_at = CURRENT_TIMESTAMP,
                 updated_at = CURRENT_TIMESTAMP
             WHERE user_id = ? AND status IN ({$placeholders})
             RETURNING user_id",
            array_merge([$to, $reason, $reviewerId, $userId], $from)
        );
        if (!$changed) {
            $current = $db->fetchOne('SELECT status FROM driver_profiles WHERE user_id = ?', [$userId]);
            if (!$current) {
                throw new \DomainException('No driver application for this user');
            }
            throw new \DomainException("Cannot move a driver from {$current['status']} to {$to}");
        }

        $role = $db->fetchOne('SELECT id FROM roles WHERE name = ?', [self::ROLE]);
        if ($role) {
            if ($grant) {
                $db->execute(
                    'INSERT INTO user_roles (user_id, role_id, assigned_by) VALUES (?, ?, ?)
                     ON CONFLICT (user_id, role_id) DO NOTHING',
                    [$userId, $role['id'], $reviewerId]
                );
            } else {
                $db->execute('DELETE FROM user_roles WHERE user_id = ? AND role_id = ?', [$userId, $role['id']]);
            }
        }

        return self::detail($db, $userId);
    }
}
