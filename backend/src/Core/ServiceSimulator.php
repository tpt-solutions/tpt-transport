<?php

namespace TPT\Core;

/**
 * Headway and capacity simulator for operators. Pure arithmetic: no fares, no road network.
 *
 * Assumptions (stated so an operator can challenge them):
 *   - Vehicles run at a fixed headway, so vehicles per hour = 60 / headway_minutes.
 *   - Passengers arrive at random, so the average wait is half the headway.
 *   - Each vehicle carries at most its capacity. Demand above that is unmet, not queued to the next hour.
 *   - Demand is given per hour (24 values), so peaks can be modelled.
 *
 * Fares, road congestion and dwell times are not modelled. The ETA, not this tool, covers travel time.
 */
class ServiceSimulator
{
    public const MAX_HEADWAY = 120;
    public const MAX_CAPACITY = 300;

    /**
     * @param float $headwayMinutes minutes between vehicles (1 to 120)
     * @param int   $capacity       passengers per vehicle (1 to 300)
     * @param array $demand         passengers wanting to travel in each hour: 24 non-negative numbers
     * @return array{vehicles_per_hour: float, average_wait_minutes: float, hours: array, totals: array}
     * @throws \InvalidArgumentException for values outside the model's range
     */
    public static function run(float $headwayMinutes, int $capacity, array $demand): array
    {
        if ($headwayMinutes < 1 || $headwayMinutes > self::MAX_HEADWAY) {
            throw new \InvalidArgumentException('headway_minutes must be between 1 and ' . self::MAX_HEADWAY);
        }
        if ($capacity < 1 || $capacity > self::MAX_CAPACITY) {
            throw new \InvalidArgumentException('capacity must be between 1 and ' . self::MAX_CAPACITY);
        }
        if (count($demand) !== 24) {
            throw new \InvalidArgumentException('demand must have 24 hourly values');
        }
        foreach ($demand as $hour => $value) {
            if (!is_numeric($value) || $value < 0) {
                throw new \InvalidArgumentException("demand for hour {$hour} must be zero or more");
            }
        }

        $vehiclesPerHour = 60 / $headwayMinutes;
        $seatsPerHour = $vehiclesPerHour * $capacity;
        $hours = [];
        $totals = ['demand' => 0.0, 'served' => 0.0, 'unmet' => 0.0];

        foreach (array_values($demand) as $hour => $wanted) {
            $wanted = (float) $wanted;
            $served = min($wanted, $seatsPerHour);
            $unmet = $wanted - $served;
            $hours[] = [
                'hour' => $hour,
                'demand' => round($wanted, 1),
                'served' => round($served, 1),
                'unmet' => round($unmet, 1),
                'load_factor' => $seatsPerHour > 0 ? round($wanted / $seatsPerHour, 3) : 0.0,
            ];
            $totals['demand'] += $wanted;
            $totals['served'] += $served;
            $totals['unmet'] += $unmet;
        }

        return [
            'vehicles_per_hour' => round($vehiclesPerHour, 2),
            'seats_per_hour' => round($seatsPerHour, 1),
            'average_wait_minutes' => round($headwayMinutes / 2, 1),
            'hours' => $hours,
            'totals' => array_map(fn ($v) => round($v, 1), $totals),
        ];
    }
}
