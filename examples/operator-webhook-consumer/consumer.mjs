// Operator webhook consumer: receives trip.completed events from TPT and checks their signatures.
// Node 18+, no dependencies. See README.md.

import http from 'node:http';
import crypto from 'node:crypto';

const SECRET = process.env.TPT_WEBHOOK_SECRET;
const PORT = Number(process.env.PORT || 4000);
const PATH = process.env.TPT_WEBHOOK_PATH || '/hooks/tpt';
const TOLERANCE_SECONDS = 300;

if (!SECRET) {
  console.error('Set TPT_WEBHOOK_SECRET to the secret printed by webhooks.php configure');
  process.exit(2);
}

// Delivery ids already processed. TPT retries a failed delivery with the same id, so a repeat is acknowledged and ignored.
const seen = new Set();

// Returns true when the header is "t=<unix seconds>,v1=<hex>" and the HMAC over "<t>.<body>" matches.
export function verify(secret, body, header, now = Math.floor(Date.now() / 1000)) {
  const m = /^t=(\d+),v1=([0-9a-f]{64})$/.exec(header || '');
  if (!m) return false;
  const t = Number(m[1]);
  if (Math.abs(now - t) > TOLERANCE_SECONDS) return false;
  const expected = crypto.createHmac('sha256', secret).update(`${t}.${body}`).digest('hex');
  return crypto.timingSafeEqual(Buffer.from(expected, 'hex'), Buffer.from(m[2], 'hex'));
}

const server = http.createServer((req, res) => {
  if (req.method !== 'POST' || req.url !== PATH) {
    res.writeHead(404).end();
    return;
  }
  const chunks = [];
  req.on('data', (c) => chunks.push(c));
  req.on('end', () => {
    const body = Buffer.concat(chunks).toString('utf8');
    if (!verify(SECRET, body, req.headers['x-tpt-signature'])) {
      console.warn(`rejected: bad or stale signature (delivery ${req.headers['x-tpt-delivery']})`);
      res.writeHead(401).end();
      return;
    }

    const delivery = req.headers['x-tpt-delivery'];
    if (seen.has(delivery)) {
      res.writeHead(200).end('duplicate');
      return;
    }

    const event = JSON.parse(body);
    if (event.type === 'trip.completed') {
      const d = event.data;
      console.log(`trip ${d.trip_id} on route ${d.route_code}: ${d.distance_km ?? '?'} km, fare ${d.fare_amount ?? '?'}`);
    } else {
      console.log(`ignored event type ${event.type}`);
    }
    seen.add(delivery);
    res.writeHead(200, { 'Content-Type': 'application/json' }).end('{"ok":true}');
  });
});

server.listen(PORT, () => console.log(`listening on :${PORT}${PATH}`));
