// Passenger ETA widget: asks the platform for a route between two points and prints the ETA.
// Node 18+, no dependencies. See README.md for setup.

const API = (process.env.TPT_API || 'http://localhost:8000/api').replace(/\/$/, '');
const CITY_ID = process.env.TPT_CITY_ID;
const [originLat, originLng, destLat, destLng] = [
  process.env.TPT_ORIGIN_LAT, process.env.TPT_ORIGIN_LNG,
  process.env.TPT_DEST_LAT, process.env.TPT_DEST_LNG,
];

function fail(message) {
  console.error(`Error: ${message}`);
  process.exit(1);
}

if (!CITY_ID) fail('set TPT_CITY_ID (the id from GET /api/city/index)');
if ([originLat, originLng, destLat, destLng].some((v) => v === undefined || v === '')) {
  fail('set TPT_ORIGIN_LAT, TPT_ORIGIN_LNG, TPT_DEST_LAT and TPT_DEST_LNG');
}

const query = new URLSearchParams({
  origin_lat: originLat,
  origin_lng: originLng,
  destination_lat: destLat,
  destination_lng: destLng,
});

const url = `${API}/traffic/getRoutes/${encodeURIComponent(CITY_ID)}?${query}`;
const res = await fetch(url, { headers: { Accept: 'application/json' } });
const body = await res.json().catch(() => null);

// On success the API returns the route list itself (a bare JSON array). Errors are objects.
if (!res.ok || !body || (!Array.isArray(body) && body.success === false)) {
  const message = body?.error || body?.message || `HTTP ${res.status}`;
  fail(`route request failed: ${message}`);
}

const routes = Array.isArray(body) ? body : [];
if (routes.length === 0) fail('the platform returned no route for these points');

const route = routes[0];
const minutes = Math.round(route.estimated_duration_minutes);

// The platform's figure is a distance-based estimate, not live traffic. Say so in the output
// so a passenger-facing widget can label it the same way.
let label = 'estimate, no live traffic data';
if (route.source === 'crowdsourced_observed') {
  // Observed history from several devices agreeing. Not live traffic.
  label = `observed from ${route.observed.users} devices (${route.observed.transport_mode}), not live traffic`;
}

console.log(`Distance: ${route.distance_km} km`);
console.log(`ETA: about ${minutes} min (${label})`);
console.log(`Assumptions: road factor ${route.assumptions.road_distance_factor}, ` +
  `average speed ${route.assumptions.average_speed_kmh} km/h`);
