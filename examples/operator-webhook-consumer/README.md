# Operator webhook consumer

Receives `trip.completed` events from TPT when a passenger trip ends on one of your routes, and checks that each
one really came from TPT.

Written for: transport operators who want completed-trip data pushed to their own systems.

## Set up on the TPT side

1. Ask TPT to configure your provider (the operator running the stack):

   ```bash
   php backend/scripts/webhooks.php configure <your-provider-code> https://your.host/hooks/tpt
   ```

   This prints a signing secret. It is shown once, so store it now. TPT keeps it encrypted.
2. TPT sends events only over HTTPS. Plain HTTP works only with `APP_ENV=development`, for local tests.
3. Run the dispatcher every minute (cron or a worker): `php backend/scripts/webhooks.php dispatch`.

## Run the consumer

```bash
TPT_WEBHOOK_SECRET=whsec_... PORT=4000 node consumer.mjs
```

Node 18 or later, no dependencies. Put it behind HTTPS in production (a reverse proxy works).

## What arrives

Headers: `X-TPT-Event`, `X-TPT-Delivery` (the delivery id; repeats on a retry), `X-TPT-Signature`
(`t=<unix seconds>,v1=<hex HMAC-SHA256 of "<t>.<body>">`).

Body for `trip.completed`:

```json
{
  "id": "<trip uuid>",
  "type": "trip.completed",
  "created_at": "2026-12-03T10:00:00+00:00",
  "data": {
    "trip_id": "<trip uuid>",
    "provider_code": "CBN",
    "route_code": "R1",
    "start_time": "...",
    "end_time": "...",
    "distance_km": 8.13,
    "fare_amount": 2.5
  }
}
```

No passenger identity is sent.

## Reliability

- Return 2xx once you have stored the event. Anything else is retried at 1, 5 and 30 minutes, four attempts in all,
  then the delivery is marked failed.
- Deliveries are not ordered. Use `created_at` and `trip_id`.
- The consumer ignores a delivery id it has already processed, so retries are safe.
- Reject a signature older than five minutes. The example does this.
