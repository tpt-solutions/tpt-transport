# Examples

Runnable recipes against the local stack (see [QUICKSTART](../docs/QUICKSTART.md)).

| Recipe | Status | Notes |
|---|---|---|
| [Driver check-in](driver-check-in/README.md) | Runs | Sign in, register a vehicle, post GPS pings, read history. Needs a driver account linked to a provider |
| [Passenger ETA widget](passenger-eta-widget/README.md) | Runs | `GET /api/traffic/getRoutes` returns a distance-based estimate (no live traffic). Labelled as an estimate in the output |
| Operator webhook consumer | Not yet | The platform does not send outbound webhooks yet. Only inbound provider webhooks exist (`providerintegration/handleWebhook`) |
