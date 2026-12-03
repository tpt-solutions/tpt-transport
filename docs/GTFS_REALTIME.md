# GTFS-Realtime: vehicle positions

Status: **vehicle positions done.** Trip updates and service alerts are not built.

Written for: operators and app developers who want live vehicle positions in a standard format.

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
- Trip updates and alerts are not built.
- The feed carries whatever the provider last posted. The platform does not check that positions are plausible.
