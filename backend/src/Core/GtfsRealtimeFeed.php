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

    /** GTFS-Realtime cause enum values (gtfs-realtime.proto, Alert.Cause). */
    public const CAUSES = [
        'UNKNOWN_CAUSE' => 1, 'OTHER_CAUSE' => 2, 'TECHNICAL_PROBLEM' => 3, 'STRIKE' => 4,
        'DEMONSTRATION' => 5, 'ACCIDENT' => 6, 'HOLIDAY' => 7, 'WEATHER' => 8, 'MAINTENANCE' => 9,
        'CONSTRUCTION' => 10, 'POLICE_ACTIVITY' => 11, 'MEDICAL_EMERGENCY' => 12,
    ];

    /** GTFS-Realtime effect enum values (gtfs-realtime.proto, Alert.Effect). */
    public const EFFECTS = [
        'NO_SERVICE' => 1, 'REDUCED_SERVICE' => 2, 'SIGNIFICANT_DELAYS' => 3, 'DETOUR' => 4,
        'ADDITIONAL_SERVICE' => 5, 'MODIFIED_SERVICE' => 6, 'OTHER_EFFECT' => 7, 'UNKNOWN_EFFECT' => 8,
        'STOP_MOVED' => 9, 'NO_EFFECT' => 10, 'ACCESSIBILITY_ISSUE' => 11,
    ];

    /**
     * Service alerts feed. Each alert names the provider as its agency and, when set, one route.
     *
     * @param string $providerCode agency id used in every informed entity
     * @param array  $alerts       rows: id, route_code (nullable), cause, effect, header_text, description_text (nullable),
     *                             url (nullable), starts_at and ends_at (POSIX seconds, ends_at nullable)
     */
    public static function serviceAlerts(string $providerCode, array $alerts, int $timestamp): string
    {
        $header = (new ProtobufWriter())
            ->string(1, '2.0')
            ->uint(2, 0)
            ->uint(3, $timestamp);
        $feed = (new ProtobufWriter())->message(1, $header->bytes());

        foreach ($alerts as $a) {
            $period = (new ProtobufWriter())->uint(1, (int) $a['starts_at']);
            if ($a['ends_at'] !== null) {
                $period->uint(2, (int) $a['ends_at']);
            }

            $alert = (new ProtobufWriter())->message(1, $period->bytes());

            // Informed entities: the agency, and the route when the alert names one
            $agency = (new ProtobufWriter())->string(1, $providerCode);
            $alert->message(5, $agency->bytes());
            if (!empty($a['route_code'])) {
                $route = (new ProtobufWriter())->string(1, $providerCode)->string(2, (string) $a['route_code']);
                $alert->message(5, $route->bytes());
            }

            $alert->uint(6, self::CAUSES[$a['cause']] ?? self::CAUSES['UNKNOWN_CAUSE'])
                ->uint(7, self::EFFECTS[$a['effect']] ?? self::EFFECTS['UNKNOWN_EFFECT']);

            if (!empty($a['url'])) {
                $alert->message(8, self::translated($a['url']));
            }
            $alert->message(10, self::translated($a['header_text']));
            if (!empty($a['description_text'])) {
                $alert->message(11, self::translated($a['description_text']));
            }

            $entity = (new ProtobufWriter())
                ->string(1, (string) $a['id'])
                ->message(5, $alert->bytes());
            $feed->message(2, $entity->bytes());
        }

        return $feed->bytes();
    }

    /** TranslatedString with one translation and no language tag (the platform does not store one). */
    private static function translated(string $text): string
    {
        $translation = (new ProtobufWriter())->string(1, $text);
        return (new ProtobufWriter())->message(1, $translation->bytes())->bytes();
    }
}
