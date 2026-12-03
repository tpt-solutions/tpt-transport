<?php

namespace TPT\Core;

/**
 * Observed speed for a journey, from crowdsourced trajectories (crowdsourced_trajectories).
 *
 * A trajectory counts for a journey when it starts and ends within RADIUS_METRES of the journey's two points,
 * has the same transport mode, and was submitted in the last WINDOW_DAYS. Each one gives a speed
 * (distance / duration).
 *
 * Agreement rule (follow the recommended default): keep the samples whose speed is within AGREE_FRACTION of the
 * median speed. The journey's speed is the median of those, and it is only reported when the kept samples come
 * from at least MIN_USERS different devices. One person's repeated trips never verify a timing on their own.
 *
 * This is observed history, not live traffic: callers must not label it as live.
 */
class CrowdsourcedEta
{
    public const RADIUS_METRES = 500;
    public const WINDOW_DAYS = 14;
    public const AGREE_FRACTION = 0.20;
    public const MIN_USERS = 2;
    public const MODES = ['walking', 'bicycle', 'motorcycle', 'car', 'bus', 'train', 'ferry'];

    /**
     * @return array{speed_kmh: float, users: int, samples: int}|null null when the rule is not met
     */
    public static function observedSpeed(Database $db, float $originLat, float $originLng, float $destLat, float $destLng, string $mode): ?array
    {
        if (!in_array($mode, self::MODES, true)) {
            return null;
        }

        $rows = $db->fetchAll(
            "SELECT user_id, distance_km, duration_seconds
             FROM crowdsourced_trajectories
             WHERE transport_mode = ?
               AND submitted_at >= NOW() - INTERVAL '" . self::WINDOW_DAYS . " days'
               AND distance_km > 0 AND duration_seconds > 0
               AND ST_DWithin(ST_StartPoint(trajectory)::geography,
                              ST_SetSRID(ST_MakePoint(?, ?), 4326)::geography, ?)
               AND ST_DWithin(ST_EndPoint(trajectory)::geography,
                              ST_SetSRID(ST_MakePoint(?, ?), 4326)::geography, ?)",
            [$mode, $originLng, $originLat, self::RADIUS_METRES, $destLng, $destLat, self::RADIUS_METRES]
        );

        $samples = [];
        foreach ($rows as $row) {
            $samples[] = [
                'user' => $row['user_id'],
                'speed' => ((float) $row['distance_km']) / ((float) $row['duration_seconds'] / 3600),
            ];
        }
        if (count($samples) < self::MIN_USERS) {
            return null;
        }

        $median = self::median(array_column($samples, 'speed'));
        $kept = array_filter($samples, fn ($s) => abs($s['speed'] - $median) <= self::AGREE_FRACTION * $median);
        $users = array_unique(array_column($kept, 'user'));
        if (count($users) < self::MIN_USERS) {
            return null;
        }

        return [
            'speed_kmh' => round(self::median(array_column($kept, 'speed')), 2),
            'users' => count($users),
            'samples' => count($kept),
        ];
    }

    private static function median(array $values): float
    {
        sort($values);
        $n = count($values);
        $mid = intdiv($n, 2);
        return $n % 2 ? $values[$mid] : ($values[$mid - 1] + $values[$mid]) / 2;
    }
}
