# GTFS-Realtime: vehicle positions

Status: **vehicle positions and service alerts done.** Trip updates are not built (see Limits).

Written for: operators and app developers who want live vehicle positions and service notices in a standard format.

## Endpoint

```
GET /api/gtfsrealtime/vehiclePositions/{providerCode}
```

Returns a protobuf `FeedMessage` (GTFS-Realtime 2.0), `Content-Type: application/x-protobuf`. Public, like the other
GET routes. An unknown provider code returns a JSON 404.

## What is in the feed

- One entity per active vehicle of the provider that has a position recorded in the last 15 minutes. Only the latest
  position per vehicle is used.
- `position`: latitude and longitude from the stored location, `bearing` from the heading (degrees), and `speed` in m/s.
  The platform stores km/h, so it is divided by 3.6. Missing speed or heading is omitted, not sent as zero.
- `trip.route_id`: the GTFS route id (`routes.route_code`) of the vehicle's route. A vehicle with no known route has no trip.
- `vehicle.id` is the vehicle's UUID. `vehicle.label` is its vehicle number.
- `timestamp` on each vehicle is when the position was recorded. The header timestamp is when the feed was built.

Not published: the licence plate, the driver, and positions older than 15 minutes.

## Service alerts

```
GET  /api/gtfsrealtime/alerts/{providerCode}           public, protobuf FeedMessage
POST /api/gtfsrealtime/createAlert                     token required
POST /api/gtfsrealtime/deactivateAlert/{alertId}       token required
```

`createAlert` body: `provider_code` and `header_text` (required); `route_code`, `description_text`, `url`, `cause`,
`effect`, `starts_at`, `ends_at` (optional). `cause` and `effect` take the GTFS enum names, for example
`CONSTRUCTION` and `DETOUR`; an unknown or missing value becomes `UNKNOWN_CAUSE` / `UNKNOWN_EFFECT`. `ends_at` must be
after `starts_at`, and `url` must be http or https. Invalid input returns 422, an unknown route code 422.

Who may publish: the provider's contact user (`transport_providers.contact_user_id`), or anyone with
`admin.routes.update`. Anyone else gets 403.

The feed lists active alerts that have not ended. Each alert has its active period, an informed entity for the
agency (the provider code), a second informed entity for the route when one is named, cause, effect, and the
text fields. Text carries no language tag, because the platform does not store one. Alerts are stored in
`service_alerts` (migration `2026_12_04_000600`).

Checked over HTTP: non-owner 403, no token 401, contact user 201, the four 422 cases, the feed as
`application/x-protobuf` with the expected fields (decoded by hand against the proto field numbers), and the
alert leaving the feed once deactivated. The `gtfs-realtime-bindings` package was not installed for this check.

## Verify a feed

The bytes decode with the official bindings (`pip install gtfs-realtime-bindings`):

```python
from google.transit import gtfs_realtime_pb2 as gtfs_rt

feed = gtfs_rt.FeedMessage()
# save the response first: curl -o vp.pb http://localhost:8000/api/gtfsrealtime/vehiclePositions/CBN
feed.ParseFromString(open("vp.pb", "rb").read())
for e in feed.entity:
    v = e.vehicle
    print(v.vehicle.label, v.position.latitude, v.position.longitude, v.trip.route_id)
```

The check used while building it: one vehicle with a position two minutes old, 36 km/h, heading 270.5. The
decoded feed had speed 10.0 m/s, bearing 270.5, the route id, and the label. A stale position and a vehicle with
no route were handled as described above.

## Limits

- Every request queries the database. There is no caching or pagination, so a provider with many vehicles should be
  fronted by a cache before it is opened to many consumers.
- Trip updates are not built. They need delay data (actual against scheduled times), and the platform does not produce
  that yet. Vehicle positions alone do not give a delay without a schedule match, and inventing one would publish
  numbers nobody measured.
- The feed carries whatever the provider last posted. The platform does not check that positions are plausible.
