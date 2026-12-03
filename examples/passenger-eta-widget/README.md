# Passenger ETA widget

Asks the platform for a route between two points and prints the ETA, labelled as an estimate.

Written for: developers building a passenger-facing page or app that shows a trip time.

## What it calls

```
GET /api/traffic/getRoutes/{cityId}?origin_lat=&origin_lng=&destination_lat=&destination_lng=
```

No token is needed (GET routes are public). The response is a JSON array of routes. Each route has
`distance_km`, `estimated_duration_minutes`, `traffic_aware` and `is_estimate`.

## What the number means

When at least two devices have travelled this journey recently and agree on the speed (see `backend/src/Core/CrowdsourcedEta.php`), the response has `source: "crowdsourced_observed"`, and the ETA uses the observed speed. Otherwise it is the distance-based estimate below. The script prints which one it is.

Pass `transport_mode` (`bus` by default) to choose which trips count.

The distance-based estimate:

The platform does not have live traffic data yet. The figure is a great-circle distance times a road
factor of 1.3, at an assumed 30 km/h. The response says so (`traffic_aware: false`,
`is_estimate: true`), and this script prints that label next to the ETA. Show the same label in any
widget built on it. Do not present the figure as a live traffic ETA.

## Prerequisites

1. The stack is running (`make up`, then `make seed`). See [QUICKSTART](../../docs/QUICKSTART.md).
2. A city id. List the cities with `GET /api/city/index` and copy an `id`.

## Run

```bash
TPT_API=http://localhost:8000/api \
TPT_CITY_ID=bc5f1510-edcf-4ccc-9fca-7bf2fc89e5f5 \
TPT_ORIGIN_LAT=-17.8 TPT_ORIGIN_LNG=31.05 \
TPT_DEST_LAT=-17.83 TPT_DEST_LNG=31.1 \
node eta.mjs
```

Node 18 or later, no dependencies. Expected output:

```
Distance: 8.13 km
ETA: about 16 min (estimate, no live traffic data)
Assumptions: road factor 1.3, average speed 30 km/h
```

Coordinates outside -90..90 (latitude) or -180..180 (longitude) get a 422 from the API, and the script
exits with the API's message.

## Known gap

`getRoutes` does not check that `cityId` exists. An unknown id gets a normal route back. Check the
city against `GET /api/city/index` before showing the widget.
