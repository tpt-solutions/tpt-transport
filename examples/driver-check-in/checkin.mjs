// Driver check-in: sign in as a driver, register a vehicle if needed, post GPS pings,
// and read the recent history back. No dependencies: Node 18+ (global fetch).
//
//   TPT_API=http://localhost:8000/api \
//   TPT_EMAIL=driver@example.com TPT_PASSWORD='...' \
//   node checkin.mjs
//
// Optional: TPT_VEHICLE_ID to reuse an existing vehicle instead of registering one.
// Prerequisite: the driver's account must be linked to a transport provider
// (transport_providers.contact_user_id). See README.md.

const API = process.env.TPT_API ?? 'http://localhost:8000/api';
const EMAIL = requireEnv('TPT_EMAIL');
const PASSWORD = requireEnv('TPT_PASSWORD');

function requireEnv(name) {
  const value = process.env[name];
  if (!value) {
    console.error(`Missing ${name}. See README.md.`);
    process.exit(1);
  }
  return value;
}

async function call(method, path, { token, body } = {}) {
  const headers = { Accept: 'application/json' };
  if (token) headers.Authorization = `Bearer ${token}`;
  if (body !== undefined) headers['Content-Type'] = 'application/json';

  const res = await fetch(`${API}${path}`, {
    method,
    headers,
    body: body !== undefined ? JSON.stringify(body) : undefined,
  });
  const json = await res.json().catch(() => ({}));
  if (!res.ok) {
    const detail = json.message ?? res.statusText;
    throw new Error(`${method} ${path} failed with ${res.status}: ${detail}`);
  }
  return json;
}

// Responses from the API are not wrapped in a "data" key for every action: the token comes
// from login() as "token", the vehicle from registerVehicle() as "vehicle_id".
async function login() {
  const json = await call('POST', '/auth/login', { body: { email: EMAIL, password: PASSWORD } });
  return json.token;
}

async function ensureVehicle(token) {
  if (process.env.TPT_VEHICLE_ID) return process.env.TPT_VEHICLE_ID;

  const json = await call('POST', '/provider/registerVehicle', {
    token,
    body: {
      vehicle_number: `CHK-${Date.now().toString(36).toUpperCase()}`,
      license_plate: `CK${Math.floor(Math.random() * 9000) + 1000}`,
      vehicle_type: 'bus',
      capacity: 40,
    },
  });
  console.log(`Registered vehicle ${json.vehicle_id}`);
  return json.vehicle_id;
}

// A short route: each ping is a position, speed (km/h) and heading (degrees).
function samplePings() {
  const start = { lat: 40.7128, lng: -74.006 };
  return [0, 1, 2].map((i) => ({
    location: { lat: start.lat + i * 0.001, lng: start.lng + i * 0.001 },
    speed: 20 + i * 5,
    heading: 45,
    status: 'active',
  }));
}

async function main() {
  const token = await login();
  console.log('Signed in');

  const vehicleId = await ensureVehicle(token);

  for (const ping of samplePings()) {
    const json = await call('POST', '/provider/updateVehicleLocation', {
      token,
      body: { vehicle_id: vehicleId, ...ping },
    });
    console.log(`Ping stored: ${json.location_id}`);
  }

  const history = await call('GET', `/provider/getVehicleLocations/${vehicleId}`, { token });
  console.log(`History for ${vehicleId}: ${history.count} location(s)`);
  for (const row of history.locations.slice(0, 3)) {
    console.log(`  ${row.recorded_at}  speed=${row.speed}  heading=${row.heading}`);
  }
}

main().catch((err) => {
  console.error(err.message);
  process.exit(1);
});
