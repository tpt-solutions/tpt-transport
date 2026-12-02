# Driver check-in

A driver's app signs in, registers a vehicle (once), and posts GPS pings to
`/api/provider/updateVehicleLocation`. The script then reads the history back from
`/api/provider/getVehicleLocations/{vehicleId}`.

Written for: developers wiring a driver or operator app to TPT. Plain Node, no dependencies.

## Prerequisites

1. The stack is running (`make up`, then `make seed`). See [QUICKSTART](../../docs/QUICKSTART.md).
2. A driver account exists. Register one through `POST /api/auth/register`.
3. The account is linked to a transport provider. The API has no endpoint for this yet, so for
   a local demo set it in the database:

   ```bash
   docker compose exec db psql -U postgres -d tpt_transport -c \
     "UPDATE transport_providers
        SET contact_user_id = (SELECT id FROM users WHERE email = 'driver@example.com')
      WHERE code = 'CBN';"
   ```

   Until that link exists, `registerVehicle` returns 404 "Provider account not found".

## Run

```bash
TPT_API=http://localhost:8000/api \
TPT_EMAIL=driver@example.com \
TPT_PASSWORD='your-password' \
node checkin.mjs
```

Node 18 or later. Set `TPT_VEHICLE_ID` to post to an existing vehicle instead of registering a new one.

Expected output: `Signed in`, a registered vehicle id, three stored pings, and a history with three rows.

## What the requests look like

| Step | Request | Auth |
|---|---|---|
| Sign in | `POST /api/auth/login` with `email`, `password` | none |
| Register vehicle | `POST /api/provider/registerVehicle` with `vehicle_number`, `license_plate`, `vehicle_type`, `capacity` | Bearer token |
| Post ping | `POST /api/provider/updateVehicleLocation` with `vehicle_id`, `location` (`lat`, `lng`), `speed`, `heading`, `status` | Bearer token |
| Read history | `GET /api/provider/getVehicleLocations/{vehicleId}` | Bearer token |

Without a token the history read returns 401. It is a GET, but it is scoped to the provider's own vehicles.

## Notes

- `vehicle_type` must be one of `bus`, `train`, `ferry`, `taxi`, `van`, `other`.
- `status` is one of `active`, `inactive`, `maintenance`, `out_of_service`.
- Pings are stored as received. The API does not check that positions are plausible; the GPS spoofing detector is separate.
- Token expiry: the access token lasts about an hour. Call `POST /api/auth/refresh` with the `refresh_token` from login and store the new `refresh_token` each time, since each refresh rotates it.
