# Examples

Runnable recipes against the local stack (see [QUICKSTART](../docs/QUICKSTART.md)).

| Recipe | Status | Notes |
|---|---|---|
| [Driver check-in](driver-check-in/README.md) | Runs | Sign in, register a vehicle, post GPS pings, read history. Needs a driver account linked to a provider |
| Passenger ETA widget | Not yet | `GET /api/traffic/getRoutes` returns 500: `TrafficAwareRoute::findOptimalRoutes()` does not exist. Needs a routing implementation first |
| Operator webhook consumer | Not yet | The platform does not send outbound webhooks yet. Only inbound provider webhooks exist (`providerintegration/handleWebhook`) |
