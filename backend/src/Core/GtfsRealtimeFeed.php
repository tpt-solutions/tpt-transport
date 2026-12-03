<?php

namespace TPT\Core;

/**
 * GTFS-Realtime VehiclePositions feed, encoded as a protobuf FeedMessage (gtfs-realtime.proto, version 2.0).
 *
 * Field numbers follow the official proto. Units: speed in m/s (the platform stores km/h), bearing in degrees,
 * timestamps in POSIX seconds. Only the latest position per vehicle is included, and only if it is recent.
 *
 * Decisions:
 *   - trip.route_id is the GTFS route id (routes.route_code). A vehicle whose route is unknown has no trip.
 *   - The licence plate is not published. The vehicle number is the label.
 */
class GtfsRealtimeFeed
{
    public const CONTENT_TYPE = 'application/x-protobuf';
    public const MAX_AGE_SECONDS = 900; // 15 minutes

    /**
     * @param array $vehicles rows from vehicle positions: id, vehicle_number, route_code, latitude, longitude,
     *                        speed_kmh, heading, recorded_at (POSIX seconds)
     */
    public static function vehiclePositions(array $vehicles, int $timestamp): string
    {
        $header = (new ProtobufWriter())
            ->string(1, '2.0')          // gtfs_realtime_version
            ->uint(2, 0)                // incrementality: FULL_DATASET
            ->uint(3, $timestamp);      // timestamp
        $feed = (new ProtobufWriter())->message(1, $header->bytes());

        foreach ($vehicles as $v) {
            $position = (new ProtobufWriter())
                ->float(1, (float) $v['latitude'])
                ->float(2, (float) $v['longitude']);
            if ($v['heading'] !== null) {
                $position->float(3, (float) $v['heading']);
            }
            if ($v['speed_kmh'] !== null) {
                $position->float(5, (float) $v['speed_kmh'] / 3.6);
            }

            $vehicle = (new ProtobufWriter())->string(1, (string) $v['id'])->string(2, (string) $v['vehicle_number']);

            $vp = new ProtobufWriter();
            if (!empty($v['route_code'])) {
                $trip = (new ProtobufWriter())->string(5, (string) $v['route_code']);
                $vp->message(1, $trip->bytes());
            }
            $vp->message(2, $position->bytes())
                ->uint(5, (int) $v['recorded_at'])
                ->message(8, $vehicle->bytes());

            $entity = (new ProtobufWriter())
                ->string(1, (string) $v['id'])
                ->message(4, $vp->bytes());
            $feed->message(2, $entity->bytes());
        }

        return $feed->bytes();
    }
}
