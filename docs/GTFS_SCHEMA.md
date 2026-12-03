# GTFS schedule tables and import/export

Status: **implemented.** Tables: `2026_12_03_000100_create_gtfs_schedule_tables`. Routes columns: `2026_12_03_000200_add_gtfs_route_columns`.
Code: `backend/src/Core/GtfsFeed.php`, CLI `backend/scripts/gtfs.php`, test `tests/Integration/GtfsFeedTest.php` (fixture `tests/fixtures/gtfs/sample`).
The questions below were answered with the recommended defaults; the answers are in "Decisions taken".

Written for: the maintainers deciding how the platform models schedules before the GTFS feature is built.

## What GTFS static needs, and where it goes

| GTFS file | Table | Notes |
|---|---|---|
| `stops.txt` | `stops` | `stop_code` is the GTFS `stop_id`. `location` is PostGIS point (4326), as in `regions` and `geofences` |
| `calendar.txt` | `service_calendars` | Weekday flags plus a date range. `service_code` is the GTFS `service_id` |
| `calendar_dates.txt` | `service_calendar_dates` | `exception_type` 1 = added, 2 = removed |
| `trips.txt` | `scheduled_trips` | Named apart from `trips`, which holds passenger trips. `route_id` points at `routes.id`; the GTFS route id is `routes.route_code` |
| `stop_times.txt` | `stop_times` | Times are `INTERVAL`, so 24:30:00 is valid |
| `routes.txt` | `routes` (existing) | Already present. Needs `route_type` and `route_color` for export |
| `agency.txt` | `transport_providers` (existing) | Already present. Needs the agency timezone |

Not in this draft: `shapes.txt`, `frequencies.txt`, `transfers.txt`, `fare_*`. Each is a separate decision.

## Decisions in the draft

1. **Times as INTERVAL.** GTFS allows times past 24:00 for trips that run overnight. A `TIME` column cannot store them.
2. **Stop and service codes are unique per city, not globally.** Two cities can both have a stop `001`.
3. **Deleting a route or a city deletes its schedule.** Deleting a stop that a schedule uses is refused (`ON DELETE RESTRICT`). The same applies to a service calendar.
4. **Each stop has one location.** GTFS allows a stop to be a station with child platforms (`location_type`, `parent_station`). The draft leaves that out.
5. **`wheelchair_boarding` and `wheelchair_accessible`** use GTFS values 0, 1, 2.

## Checks run

Applied twice (the second run is a no-op). A sample schedule was written through the real tables and read back with the times
and coordinates a `stop_times.txt` export would use. Four bad inputs were refused: a duplicate stop sequence, an exception type
outside 1-2, an end date before the start date, and a duplicate stop code in one city. The sample rows were removed.

## Decisions taken

1. **Stop ids.** The operator assigns them. GTFS `stop_id` is stored as `stops.stop_code`, so a feed keeps its ids on export.
2. **Who runs it.** An operator runs a command: `php backend/scripts/gtfs.php import|export <city-uuid> <dir>`. There is no dashboard upload yet.
3. **Partial feeds.** An import is all-or-nothing. The feed is read and validated in full before any write, and the writes run in one transaction.
4. **Routes.** `routes` gained `route_type` (default 3, bus) and `route_color`. An import reuses the provider's route with the same code and updates its type and colour. It creates routes that are missing. It does not change a route's name or start and end.
5. **Versioning.** An import replaces the whole city's schedule: its stops, service calendars, and every trip that stops at one of its stops. Routes are kept. There are no dated versions.

## Import rules

- `agency.txt` `agency_id` must be a `transport_providers.code`. `routes.txt` may omit `agency_id` only when the feed has one agency.
- Refused, with the file and line: duplicate ids, unknown references (`stop_id`, `route_id`, `service_id`, `trip_id`), bad dates, times that are not `HH:MM:SS`, bad enum values, and stations (`location_type` other than 0, or `parent_station`). Stations are refused rather than dropped, so nothing is lost silently.
- `calendar.txt` or `calendar_dates.txt` (or both) is required. A service that appears only in `calendar_dates.txt` is stored with no weekdays and spans its dates.

## Export rules

- Stops, service calendars and trips of the city. Only stop times at the city's stops are written. A trip that also stops in another city is exported with its city stops only.
- Services with no weekday are written to `calendar_dates.txt` only. Importing the export gives the same schedule.

## Round trip

`GtfsFeedTest` imports the fixture, exports it, and compares every file row by row. It then imports the export and checks nothing is doubled. A bad feed is refused and leaves the city's stops unchanged.

## Known limits

- Stations and `frequencies.txt` are not supported. Files with them are refused.
- Import writes row by row and holds the feed in memory. Very large feeds will be slow and need a bulk-load path.
- A service used by a trip outside the city cannot be replaced by an import of this city. The import then fails and rolls back, with the foreign-key error in the message.
- No `shapes.txt`. `routes.route_geometry` is not written from the feed.
