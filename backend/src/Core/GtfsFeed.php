<?php

namespace TPT\Core;

/**
 * GTFS static feed import and export for one city.
 *
 * Decisions (see docs/GTFS_SCHEMA.md):
 *   - Stop codes are the operator's: GTFS stop_id is stored as stops.stop_code.
 *   - Import runs from the command line (backend/scripts/gtfs.php) and is all-or-nothing.
 *   - Import replaces the whole city's schedule: its stops, service calendars, and every trip that stops
 *     at one of its stops. Routes are not deleted; routes missing from the database are created.
 *   - agency.txt agency_id is a transport_providers.code. With one agency, routes.txt may omit agency_id.
 *   - Not modelled, so the import refuses them rather than dropping them silently: parent stations
 *     (location_type other than 0, or a parent_station), and frequencies.
 *   - Export writes only stop times at this city's stops. A trip that also stops elsewhere is exported
 *     with its city stops only.
 */
class GtfsFeed
{
    private const REQUIRED = ['agency.txt', 'stops.txt', 'routes.txt', 'trips.txt', 'stop_times.txt'];

    /**
     * Read a feed directory into memory, validate it, then replace the city's schedule in one transaction.
     *
     * @return array counts of rows written
     * @throws \InvalidArgumentException when the feed is invalid (nothing is written)
     */
    public static function import(string $cityId, string $dir): array
    {
        $db = Database::getInstance();

        if (!self::isUuid($cityId) || !$db->fetchOne('SELECT id FROM cities WHERE id = ?', [$cityId])) {
            throw new \InvalidArgumentException("City not found: {$cityId}");
        }
        if (!is_dir($dir)) {
            throw new \InvalidArgumentException("Not a directory: {$dir}");
        }
        foreach (self::REQUIRED as $file) {
            if (!is_file($dir . '/' . $file)) {
                throw new \InvalidArgumentException("Missing required file: {$file}");
            }
        }
        if (!is_file($dir . '/calendar.txt') && !is_file($dir . '/calendar_dates.txt')) {
            throw new \InvalidArgumentException('Feed needs calendar.txt, calendar_dates.txt, or both');
        }

        // Files the import does not model are refused, not ignored
        if (is_file($dir . '/frequencies.txt') && self::readCsv($dir, 'frequencies.txt')) {
            throw new \InvalidArgumentException('frequencies.txt is not supported (trips are scheduled one by one)');
        }

        // 1. Parse and validate everything before touching the database
        $agencies = self::providerCodesFromAgency(self::readCsv($dir, 'agency.txt'), $db);
        $stops = self::parseStops(self::readCsv($dir, 'stops.txt'));
        $services = self::parseServices($dir);
        $routes = self::parseRoutes(self::readCsv($dir, 'routes.txt'), $agencies);
        $trips = self::parseTrips(self::readCsv($dir, 'trips.txt'), $routes, $services);
        $stopTimes = self::parseStopTimes(self::readCsv($dir, 'stop_times.txt'), $trips, $stops);

        // 2. Write, all or nothing
        $db->beginTransaction();
        try {
            $counts = self::replaceCitySchedule($db, $cityId, $stops, $services, $routes, $trips, $stopTimes);
            $db->commit();
        } catch (\Throwable $e) {
            $db->rollback();
            throw new \InvalidArgumentException('Import rolled back: ' . $e->getMessage(), 0, $e);
        }

        return $counts;
    }

    /**
     * Write the city's schedule as a GTFS feed into $dir (created if missing). Existing files are overwritten.
     *
     * @return array counts of rows written per file
     */
    public static function export(string $cityId, string $dir): array
    {
        $db = Database::getInstance();

        $city = self::isUuid($cityId)
            ? $db->fetchOne('SELECT id, timezone FROM cities WHERE id = ?', [$cityId])
            : null;
        if (!$city) {
            throw new \InvalidArgumentException("City not found: {$cityId}");
        }
        if (!is_dir($dir) && !mkdir($dir, 0775, true)) {
            throw new \InvalidArgumentException("Cannot create directory: {$dir}");
        }

        $stops = $db->fetchAll(
            "SELECT stop_code, stop_name, stop_description, wheelchair_boarding,
                    ST_Y(location) AS lat, ST_X(location) AS lon
             FROM stops WHERE city_id = ? ORDER BY stop_code",
            [$cityId]
        );

        $services = $db->fetchAll(
            "SELECT id, service_code, monday, tuesday, wednesday, thursday, friday, saturday, sunday,
                    start_date, end_date
             FROM service_calendars WHERE city_id = ? ORDER BY service_code",
            [$cityId]
        );

        $serviceDates = $db->fetchAll(
            "SELECT sc.service_code, scd.service_date, scd.exception_type
             FROM service_calendar_dates scd
             JOIN service_calendars sc ON sc.id = scd.service_id
             WHERE sc.city_id = ? ORDER BY sc.service_code, scd.service_date",
            [$cityId]
        );

        $trips = $db->fetchAll(
            "SELECT DISTINCT st_trip.id, st_trip.trip_code, st_trip.headsign, st_trip.direction_id,
                    st_trip.block_code, st_trip.wheelchair_accessible,
                    r.route_code, r.provider_id, sc.service_code
             FROM scheduled_trips st_trip
             JOIN routes r ON r.id = st_trip.route_id
             JOIN service_calendars sc ON sc.id = st_trip.service_id
             JOIN stop_times st ON st.scheduled_trip_id = st_trip.id
             JOIN stops s ON s.id = st.stop_id
             WHERE s.city_id = ?
             ORDER BY st_trip.trip_code",
            [$cityId]
        );

        $stopTimes = $db->fetchAll(
            "SELECT st.scheduled_trip_id, s.stop_code, st.stop_sequence,
                    to_char(st.arrival_time, 'HH24:MI:SS') AS arrival,
                    to_char(st.departure_time, 'HH24:MI:SS') AS departure,
                    st.pickup_type, st.drop_off_type
             FROM stop_times st
             JOIN stops s ON s.id = st.stop_id
             WHERE s.city_id = ?
             ORDER BY st.scheduled_trip_id, st.stop_sequence",
            [$cityId]
        );

        $providerIds = array_values(array_unique(array_column($trips, 'provider_id')));
        $routes = $db->fetchAll(
            "SELECT DISTINCT r.id, r.provider_id, r.route_code, r.name, r.route_type, r.route_color
             FROM routes r JOIN scheduled_trips st ON st.route_id = r.id
             JOIN stop_times stt ON stt.scheduled_trip_id = st.id
             JOIN stops s ON s.id = stt.stop_id
             WHERE s.city_id = ? ORDER BY r.route_code",
            [$cityId]
        );
        $providers = $providerIds
            ? $db->fetchAll(
                'SELECT id, code, name, website, contact_phone FROM transport_providers WHERE id IN (' .
                implode(',', array_fill(0, count($providerIds), '?')) . ') ORDER BY code',
                $providerIds
            )
            : [];
        $providerCodes = [];
        foreach ($providers as $p) {
            $providerCodes[$p['id']] = $p['code'];
        }

        $tripIdByUuid = [];
        foreach ($trips as $t) {
            $tripIdByUuid[$t['id']] = $t['trip_code'];
        }
        $stopTimesByTrip = [];
        foreach ($stopTimes as $row) {
            $stopTimesByTrip[$row['scheduled_trip_id']][] = $row;
        }

        $counts = [];

        $counts['agency.txt'] = self::writeCsv($dir, 'agency.txt',
            ['agency_id', 'agency_name', 'agency_url', 'agency_timezone', 'agency_phone'],
            array_map(fn ($p) => [
                $p['code'], $p['name'], $p['website'] ?? '', $city['timezone'], $p['contact_phone'] ?? '',
            ], $providers)
        );

        $counts['stops.txt'] = self::writeCsv($dir, 'stops.txt',
            ['stop_id', 'stop_name', 'stop_desc', 'stop_lat', 'stop_lon', 'location_type', 'parent_station', 'wheelchair_boarding'],
            array_map(fn ($s) => [
                $s['stop_code'], $s['stop_name'], $s['stop_description'] ?? '', $s['lat'], $s['lon'],
                0, '', (int) $s['wheelchair_boarding'],
            ], $stops)
        );

        $counts['routes.txt'] = self::writeCsv($dir, 'routes.txt',
            ['route_id', 'agency_id', 'route_short_name', 'route_long_name', 'route_type', 'route_color'],
            array_map(fn ($r) => [
                $r['route_code'], $providerCodes[$r['provider_id']] ?? '', $r['route_code'], $r['name'],
                (int) $r['route_type'], $r['route_color'] ?? '',
            ], $routes)
        );

        // Services with no weekday go in calendar_dates.txt only (the import makes those from their dates)
        $weeklyServices = array_filter($services, fn ($c) => (bool) array_filter([
            $c['monday'], $c['tuesday'], $c['wednesday'], $c['thursday'], $c['friday'], $c['saturday'], $c['sunday'],
        ]));

        $counts['calendar.txt'] = self::writeCsv($dir, 'calendar.txt',
            ['service_id', 'monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday', 'sunday', 'start_date', 'end_date'],
            array_map(fn ($c) => [
                $c['service_code'], (int) $c['monday'], (int) $c['tuesday'], (int) $c['wednesday'], (int) $c['thursday'],
                (int) $c['friday'], (int) $c['saturday'], (int) $c['sunday'],
                str_replace('-', '', $c['start_date']), str_replace('-', '', $c['end_date']),
            ], $weeklyServices)
        );

        $counts['calendar_dates.txt'] = self::writeCsv($dir, 'calendar_dates.txt',
            ['service_id', 'date', 'exception_type'],
            array_map(fn ($d) => [$d['service_code'], str_replace('-', '', $d['service_date']), (int) $d['exception_type']], $serviceDates)
        );

        $counts['trips.txt'] = self::writeCsv($dir, 'trips.txt',
            ['route_id', 'service_id', 'trip_id', 'trip_headsign', 'direction_id', 'block_id', 'wheelchair_accessible'],
            array_map(fn ($t) => [
                $t['route_code'], $t['service_code'], $t['trip_code'], $t['headsign'] ?? '',
                $t['direction_id'] ?? '', $t['block_code'] ?? '', (int) $t['wheelchair_accessible'],
            ], $trips)
        );

        $stopTimeRows = [];
        foreach ($stopTimesByTrip as $tripUuid => $rows) {
            foreach ($rows as $row) {
                $stopTimeRows[] = [
                    $tripIdByUuid[$tripUuid], $row['arrival'] ?? '', $row['departure'] ?? '', $row['stop_code'],
                    (int) $row['stop_sequence'], (int) $row['pickup_type'], (int) $row['drop_off_type'],
                ];
            }
        }
        // Stable order for readable diffs: by trip, then by stop sequence
        usort($stopTimeRows, fn ($a, $b) => [$a[0], $a[4]] <=> [$b[0], $b[4]]);
        $counts['stop_times.txt'] = self::writeCsv($dir, 'stop_times.txt',
            ['trip_id', 'arrival_time', 'departure_time', 'stop_id', 'stop_sequence', 'pickup_type', 'drop_off_type'],
            $stopTimeRows
        );

        return $counts;
    }

    // ---- parsing -----------------------------------------------------------------

    /** agency.txt -> map of agency_id => provider uuid. Every agency must be a known provider code. */
    private static function providerCodesFromAgency(array $rows, Database $db): array
    {
        if (!$rows) {
            throw new \InvalidArgumentException('agency.txt has no rows');
        }
        $map = [];
        foreach ($rows as $i => $row) {
            // agency_id is required here: it is the provider code. Only routes.txt may omit it (single agency)
            $code = self::required($row, 'agency_id', 'agency.txt line ' . ($i + 2));
            $provider = $db->fetchOne('SELECT id FROM transport_providers WHERE code = ?', [$code]);
            if (!$provider) {
                throw new \InvalidArgumentException("agency.txt line " . ($i + 2) . ": no transport provider with code '{$code}'");
            }
            $map[$code] = $provider['id'];
        }
        return $map;
    }

    /** @return array stop_id => ['name','desc','lat','lon','wheelchair'] */
    private static function parseStops(array $rows): array
    {
        $stops = [];
        foreach ($rows as $i => $row) {
            $where = 'stops.txt line ' . ($i + 2);
            $id = self::required($row, 'stop_id', $where);
            if (isset($stops[$id])) {
                throw new \InvalidArgumentException("{$where}: duplicate stop_id '{$id}'");
            }
            $lat = self::number($row['stop_lat'] ?? '', -90, 90, "{$where} stop_lat");
            $lon = self::number($row['stop_lon'] ?? '', -180, 180, "{$where} stop_lon");
            if (($row['location_type'] ?? '') !== '' && $row['location_type'] !== '0') {
                throw new \InvalidArgumentException("{$where}: location_type {$row['location_type']} is not supported (stations are not modelled)");
            }
            if (($row['parent_station'] ?? '') !== '') {
                throw new \InvalidArgumentException("{$where}: parent_station is not supported (stations are not modelled)");
            }
            $wheelchair = (int) (($row['wheelchair_boarding'] ?? '') === '' ? 0 : $row['wheelchair_boarding']);
            if ($wheelchair < 0 || $wheelchair > 2) {
                throw new \InvalidArgumentException("{$where}: wheelchair_boarding must be 0, 1 or 2");
            }
            $stops[$id] = [
                'name' => self::required($row, 'stop_name', $where),
                'desc' => $row['stop_desc'] ?? null,
                'lat' => $lat,
                'lon' => $lon,
                'wheelchair' => $wheelchair,
            ];
        }
        if (!$stops) {
            throw new \InvalidArgumentException('stops.txt has no rows');
        }
        return $stops;
    }

    /** @return array service_id => ['flags' => [...], 'start' => 'Y-m-d', 'end' => 'Y-m-d', 'dates' => [date => type]] */
    private static function parseServices(string $dir): array
    {
        $services = [];
        if (is_file($dir . '/calendar.txt')) {
            foreach (self::readCsv($dir, 'calendar.txt') as $i => $row) {
                $where = 'calendar.txt line ' . ($i + 2);
                $id = self::required($row, 'service_id', $where);
                if (isset($services[$id])) {
                    throw new \InvalidArgumentException("{$where}: duplicate service_id '{$id}'");
                }
                $flags = [];
                foreach (['monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday', 'sunday'] as $day) {
                    $value = $row[$day] ?? '';
                    if ($value !== '0' && $value !== '1') {
                        throw new \InvalidArgumentException("{$where}: {$day} must be 0 or 1");
                    }
                    $flags[$day] = $value === '1';
                }
                $services[$id] = [
                    'flags' => $flags,
                    'start' => self::gtfsDate(self::required($row, 'start_date', $where), $where),
                    'end' => self::gtfsDate(self::required($row, 'end_date', $where), $where),
                    'dates' => [],
                ];
            }
        }
        if (is_file($dir . '/calendar_dates.txt')) {
            foreach (self::readCsv($dir, 'calendar_dates.txt') as $i => $row) {
                $where = 'calendar_dates.txt line ' . ($i + 2);
                $id = self::required($row, 'service_id', $where);
                $date = self::gtfsDate(self::required($row, 'date', $where), $where);
                $type = $row['exception_type'] ?? '';
                if ($type !== '1' && $type !== '2') {
                    throw new \InvalidArgumentException("{$where}: exception_type must be 1 or 2");
                }
                // A service that appears only here gets a calendar row with no weekdays, spanning its dates
                if (!isset($services[$id])) {
                    $services[$id] = [
                        'flags' => array_fill_keys(['monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday', 'sunday'], false),
                        'start' => $date, 'end' => $date, 'dates' => [],
                    ];
                }
                $services[$id]['dates'][$date] = (int) $type;
                $services[$id]['start'] = min($services[$id]['start'], $date);
                $services[$id]['end'] = max($services[$id]['end'], $date);
            }
        }
        return $services;
    }

    /** @return array route_id => ['provider' => uuid, 'name', 'type', 'color'] */
    private static function parseRoutes(array $rows, array $agencies): array
    {
        if (!$rows) {
            throw new \InvalidArgumentException('routes.txt has no rows');
        }
        $routes = [];
        foreach ($rows as $i => $row) {
            $where = 'routes.txt line ' . ($i + 2);
            $id = self::required($row, 'route_id', $where);
            if (isset($routes[$id])) {
                throw new \InvalidArgumentException("{$where}: duplicate route_id '{$id}'");
            }
            $agencyId = $row['agency_id'] ?? '';
            if ($agencyId === '' && count($agencies) === 1) {
                $agencyId = array_key_first($agencies);
            }
            if (!isset($agencies[$agencyId])) {
                throw new \InvalidArgumentException("{$where}: agency_id '{$agencyId}' is not in agency.txt");
            }
            $type = $row['route_type'] ?? '3';
            if (!ctype_digit($type) || (int) $type > 7) {
                throw new \InvalidArgumentException("{$where}: route_type must be 0-7 (basic GTFS types)");
            }
            $color = strtoupper($row['route_color'] ?? '');
            if ($color !== '' && !preg_match('/^[0-9A-F]{6}$/', $color)) {
                throw new \InvalidArgumentException("{$where}: route_color must be six hex digits");
            }
            $name = ($row['route_long_name'] ?? '') !== '' ? $row['route_long_name'] : ($row['route_short_name'] ?? $id);
            $routes[$id] = [
                'provider' => $agencies[$agencyId],
                'name' => $name,
                'type' => (int) $type,
                'color' => $color === '' ? null : $color,
            ];
        }
        return $routes;
    }

    /** @return array trip_id => ['route' => route_id, 'service' => service_id, 'row' => [...]] */
    private static function parseTrips(array $rows, array $routes, array $services): array
    {
        if (!$rows) {
            throw new \InvalidArgumentException('trips.txt has no rows');
        }
        $trips = [];
        foreach ($rows as $i => $row) {
            $where = 'trips.txt line ' . ($i + 2);
            $tripId = self::required($row, 'trip_id', $where);
            if (isset($trips[$tripId])) {
                throw new \InvalidArgumentException("{$where}: duplicate trip_id '{$tripId}'");
            }
            $routeId = self::required($row, 'route_id', $where);
            if (!isset($routes[$routeId])) {
                throw new \InvalidArgumentException("{$where}: route_id '{$routeId}' is not in routes.txt");
            }
            $serviceId = self::required($row, 'service_id', $where);
            if (!isset($services[$serviceId])) {
                throw new \InvalidArgumentException("{$where}: service_id '{$serviceId}' is not in calendar.txt or calendar_dates.txt");
            }
            $direction = $row['direction_id'] ?? '';
            if ($direction !== '' && $direction !== '0' && $direction !== '1') {
                throw new \InvalidArgumentException("{$where}: direction_id must be 0 or 1");
            }
            $wheelchair = (int) (($row['wheelchair_accessible'] ?? '') === '' ? 0 : $row['wheelchair_accessible']);
            $trips[$tripId] = [
                'route' => $routeId,
                'service' => $serviceId,
                'headsign' => ($row['trip_headsign'] ?? '') === '' ? null : $row['trip_headsign'],
                'direction' => $direction === '' ? null : (int) $direction,
                'block' => ($row['block_id'] ?? '') === '' ? null : $row['block_id'],
                'wheelchair' => $wheelchair,
            ];
        }
        return $trips;
    }

    /** @return array trip_id => [ ['stop' => stop_id, 'sequence' => int, 'arrival' => ?, 'departure' => ?, 'pickup' => int, 'drop_off' => int], ... ] */
    private static function parseStopTimes(array $rows, array $trips, array $stops): array
    {
        if (!$rows) {
            throw new \InvalidArgumentException('stop_times.txt has no rows');
        }
        $byTrip = [];
        $seen = [];
        foreach ($rows as $i => $row) {
            $where = 'stop_times.txt line ' . ($i + 2);
            $tripId = self::required($row, 'trip_id', $where);
            if (!isset($trips[$tripId])) {
                throw new \InvalidArgumentException("{$where}: trip_id '{$tripId}' is not in trips.txt");
            }
            $stopId = self::required($row, 'stop_id', $where);
            if (!isset($stops[$stopId])) {
                throw new \InvalidArgumentException("{$where}: stop_id '{$stopId}' is not in stops.txt");
            }
            $sequence = $row['stop_sequence'] ?? '';
            if (!ctype_digit($sequence)) {
                throw new \InvalidArgumentException("{$where}: stop_sequence must be a whole number");
            }
            if (isset($seen[$tripId][$sequence])) {
                throw new \InvalidArgumentException("{$where}: stop_sequence {$sequence} repeats within trip '{$tripId}'");
            }
            $seen[$tripId][$sequence] = true;

            $arrival = self::timeOrNull($row['arrival_time'] ?? '', $where, 'arrival_time');
            $departure = self::timeOrNull($row['departure_time'] ?? '', $where, 'departure_time');
            $pickup = (int) (($row['pickup_type'] ?? '') === '' ? 0 : $row['pickup_type']);
            $dropOff = (int) (($row['drop_off_type'] ?? '') === '' ? 0 : $row['drop_off_type']);
            if ($pickup < 0 || $pickup > 3 || $dropOff < 0 || $dropOff > 3) {
                throw new \InvalidArgumentException("{$where}: pickup_type and drop_off_type must be 0-3");
            }
            $byTrip[$tripId][] = [
                'stop' => $stopId, 'sequence' => (int) $sequence,
                'arrival' => $arrival, 'departure' => $departure,
                'pickup' => $pickup, 'drop_off' => $dropOff,
            ];
        }
        foreach ($byTrip as $tripId => $_) {
            usort($byTrip[$tripId], fn ($a, $b) => $a['sequence'] <=> $b['sequence']);
        }
        return $byTrip;
    }

    // ---- writing -----------------------------------------------------------------

    private static function replaceCitySchedule(Database $db, string $cityId, array $stops, array $services, array $routes, array $trips, array $stopTimes): array
    {
        // Everything at this city's stops goes: trips that stop here (their stop times cascade),
        // then the stops, then the city's service calendars.
        $db->execute(
            'DELETE FROM scheduled_trips WHERE id IN (
                SELECT st.scheduled_trip_id FROM stop_times st JOIN stops s ON s.id = st.stop_id WHERE s.city_id = ?
             )',
            [$cityId]
        );
        $db->execute('DELETE FROM stops WHERE city_id = ?', [$cityId]);
        $db->execute('DELETE FROM service_calendars WHERE city_id = ?', [$cityId]);

        $counts = ['stops' => 0, 'service_calendars' => 0, 'service_calendar_dates' => 0, 'routes_created' => 0, 'scheduled_trips' => 0, 'stop_times' => 0];

        $stopIds = [];
        foreach ($stops as $code => $s) {
            $stopIds[$code] = $db->fetchOne(
                'INSERT INTO stops (city_id, stop_code, stop_name, stop_description, location, wheelchair_boarding)
                 VALUES (?, ?, ?, ?, ST_SetSRID(ST_MakePoint(?, ?), 4326), ?) RETURNING id',
                [$cityId, $code, $s['name'], $s['desc'], $s['lon'], $s['lat'], $s['wheelchair']]
            )['id'];
            $counts['stops']++;
        }

        $serviceIds = [];
        foreach ($services as $code => $svc) {
            $f = $svc['flags'];
            $serviceIds[$code] = $db->fetchOne(
                'INSERT INTO service_calendars (city_id, service_code, monday, tuesday, wednesday, thursday, friday, saturday, sunday, start_date, end_date)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?) RETURNING id',
                [$cityId, $code, $f['monday'], $f['tuesday'], $f['wednesday'], $f['thursday'], $f['friday'], $f['saturday'], $f['sunday'], $svc['start'], $svc['end']]
            )['id'];
            $counts['service_calendars']++;
            foreach ($svc['dates'] as $date => $type) {
                $db->insert('service_calendar_dates', [
                    'service_id' => $serviceIds[$code], 'service_date' => $date, 'exception_type' => $type,
                ]);
                $counts['service_calendar_dates']++;
            }
        }

        // Routes: reuse the provider's route with this code, otherwise create it
        $routeIds = [];
        $firstLast = self::firstLastStops($trips, $stopTimes, $stops);
        foreach ($routes as $code => $r) {
            $existing = $db->fetchOne(
                'SELECT id FROM routes WHERE provider_id = ? AND route_code = ?',
                [$r['provider'], $code]
            );
            $names = $firstLast[$code] ?? ['start' => '', 'end' => ''];
            if ($existing) {
                $db->execute(
                    'UPDATE routes SET route_type = ?, route_color = ? WHERE id = ?',
                    [$r['type'], $r['color'], $existing['id']]
                );
                $routeIds[$code] = $existing['id'];
            } else {
                $routeIds[$code] = $db->fetchOne(
                    'INSERT INTO routes (provider_id, route_code, name, start_location, end_location, route_type, route_color)
                     VALUES (?, ?, ?, ?, ?, ?, ?) RETURNING id',
                    [$r['provider'], $code, $r['name'], $names['start'], $names['end'], $r['type'], $r['color']]
                )['id'];
                $counts['routes_created']++;
            }
        }

        foreach ($trips as $tripCode => $t) {
            $tripUuid = $db->fetchOne(
                'INSERT INTO scheduled_trips (route_id, service_id, trip_code, headsign, direction_id, block_code, wheelchair_accessible)
                 VALUES (?, ?, ?, ?, ?, ?, ?) RETURNING id',
                [$routeIds[$t['route']], $serviceIds[$t['service']], $tripCode, $t['headsign'], $t['direction'], $t['block'], $t['wheelchair']]
            )['id'];
            $counts['scheduled_trips']++;

            foreach ($stopTimes[$tripCode] ?? [] as $st) {
                $db->insert('stop_times', [
                    'scheduled_trip_id' => $tripUuid,
                    'stop_id' => $stopIds[$st['stop']],
                    'stop_sequence' => $st['sequence'],
                    'arrival_time' => $st['arrival'],
                    'departure_time' => $st['departure'],
                    'pickup_type' => $st['pickup'],
                    'drop_off_type' => $st['drop_off'],
                ]);
                $counts['stop_times']++;
            }
        }

        return $counts;
    }

    /** For each route, the first and last stop names of its first trip (by trip id). */
    private static function firstLastStops(array $trips, array $stopTimes, array $stops): array
    {
        $out = [];
        foreach ($trips as $tripCode => $t) {
            $rows = $stopTimes[$tripCode] ?? [];
            if (!$rows || isset($out[$t['route']])) {
                continue;
            }
            $out[$t['route']] = [
                'start' => $stops[$rows[0]['stop']]['name'],
                'end' => $stops[$rows[count($rows) - 1]['stop']]['name'],
            ];
        }
        return $out;
    }

    // ---- helpers -----------------------------------------------------------------

    /** Read a CSV file as associative rows. Handles a UTF-8 BOM and skips blank lines. */
    private static function readCsv(string $dir, string $file): array
    {
        $path = $dir . '/' . $file;
        $handle = fopen($path, 'rb');
        if ($handle === false) {
            throw new \InvalidArgumentException("Cannot read {$file}");
        }
        $header = fgetcsv($handle, 0, ",", "\"", "");
        if ($header === false || $header === [null]) {
            fclose($handle);
            return [];
        }
        $header[0] = preg_replace('/^\xEF\xBB\xBF/', '', $header[0]);
        $header = array_map('trim', $header);

        $rows = [];
        $line = 1;
        while (($cells = fgetcsv($handle, 0, ",", "\"", "")) !== false) {
            $line++;
            if ($cells === [null]) {
                continue; // blank line
            }
            if (count($cells) !== count($header)) {
                fclose($handle);
                throw new \InvalidArgumentException("{$file} line {$line}: expected " . count($header) . ' columns, found ' . count($cells));
            }
            $rows[] = array_combine($header, array_map('trim', $cells));
        }
        fclose($handle);
        return $rows;
    }

    /** @return int rows written */
    private static function writeCsv(string $dir, string $file, array $header, array $rows): int
    {
        $handle = fopen($dir . '/' . $file, 'wb');
        if ($handle === false) {
            throw new \InvalidArgumentException("Cannot write {$file}");
        }
        fputcsv($handle, $header, ",", "\"", "");
        foreach ($rows as $row) {
            fputcsv($handle, $row, ",", "\"", "");
        }
        fclose($handle);
        return count($rows);
    }

    private static function required(array $row, string $column, string $where): string
    {
        $value = $row[$column] ?? '';
        if ($value === '') {
            throw new \InvalidArgumentException("{$where}: {$column} is required");
        }
        return $value;
    }

    private static function number(string $value, float $min, float $max, string $label): float
    {
        if (!is_numeric($value) || (float) $value < $min || (float) $value > $max) {
            throw new \InvalidArgumentException("{$label} must be a number between {$min} and {$max}");
        }
        return (float) $value;
    }

    /** YYYYMMDD -> YYYY-MM-DD */
    private static function gtfsDate(string $value, string $where): string
    {
        if (!preg_match('/^(\d{4})(\d{2})(\d{2})$/', $value, $m) || !checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            throw new \InvalidArgumentException("{$where}: date '{$value}' must be YYYYMMDD");
        }
        return "{$m[1]}-{$m[2]}-{$m[3]}";
    }

    /** HH:MM:SS, hours may run past 23 (GTFS). Empty means no time. */
    private static function timeOrNull(string $value, string $where, string $column): ?string
    {
        if ($value === '') {
            return null;
        }
        if (!preg_match('/^\d{1,3}:[0-5]\d:[0-5]\d$/', $value)) {
            throw new \InvalidArgumentException("{$where}: {$column} '{$value}' must be HH:MM:SS");
        }
        return $value;
    }

    private static function isUuid(string $value): bool
    {
        return (bool) preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $value);
    }
}
