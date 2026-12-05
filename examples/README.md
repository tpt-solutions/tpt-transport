# Examples

Runnable recipes against the local stack (see [QUICKSTART](../docs/QUICKSTART.md)).

| Recipe | Status | Notes |
|---|---|---|
| [Driver check-in](driver-check-in/README.md) | Runs | Sign in, register a vehicle, post GPS pings, read history. Needs a driver account linked to a provider |
| [Passenger ETA widget](passenger-eta-widget/README.md) | Runs | `GET /api/traffic/getRoutes` returns a distance-based estimate (no live traffic). Labelled as an estimate in the output |
| [Operator webhook consumer](operator-webhook-consumer/README.md) | Runs | Receives the signed `trip.completed` webhook. Forged and stale signatures are rejected. Sent by `backend/scripts/webhooks.php dispatch` |
