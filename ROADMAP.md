# Roadmap

Open work for TPT Transport, grouped by area. [todo.md](todo.md) is the detailed tracker: each item has its status and the reason it is open. Keep the two in step. When an item here is done, tick it in `todo.md` too.

Target dates are not set. Re-plan them when the list below changes.

## Security (before any public exposure)
- Default-deny route authorization for every controller, with a permission for each action. See [Route authorization policy](docs/DEVELOPER_GUIDE.md#route-authorization-policy).
- Real NFC tag authentication. It needs a per-tag secret and a provisioning design. Until then, `authenticate` is refused.
- Strict Content-Security-Policy for the frontends.

## Features that the backend does not have yet
- Payment disputes and refunds by passengers.
- Offline-to-online sync (`/sync/*`).
- Multi-device trips (QR and device fields in the trip API).
- Group invite codes that can be joined, and member-paid trips.
- Privacy data export and account deletion.
- Dashboard, payment methods and rate-limit end-to-end scenarios.

## Platform and tooling
- Mark PHPCS (PSR-12) as blocking in CI after the existing violations are cleared.
- Backend integration and security tests run against a live stack in CI.

## Ideas to evaluate (not committed)
- SMS and voice "next bus" bot built on the SMS inbound controller.
- MCP server or AI-readable open data for stops, arrivals and journey planning.
- Crowdsourced delay prediction from GPS data, compared with the schedule.
- Offline fare validation with signed QR codes.
- Step-free and wheelchair routing in the journey planner.
- Service what-if planner UI on top of the simulator.
- Promote the Wear OS app as a feature.

## Adoption
- GitHub template repository for operators.
- Starter kits: stop-display kiosk, GTFS-RT publisher, and a "bring your own GTFS" importer walkthrough.
- `make city-new`, which scaffolds from the city template and validates it.
- Demo dataset: a small realistic city for demos and screenshots.
- "First hour" guide: from clone to a live arrival in under 15 minutes.
