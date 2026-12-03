# Offline QR fare ticket validator

Checks a signed TPT fare ticket on a validator device that may have no network. It verifies the Ed25519 signature and
the expiry, using TPT's published public key.

Written for: operators building ticket validators (gate readers, inspector apps).

## Get the public key

```
GET /api/qrtickets/publicKey
```

Returns `{"public_key": "<base64>", "algorithm": "Ed25519", "token_prefix": "TPT1."}`. Fetch it once and store it on the
validator. Rotating the key on TPT's side invalidates every ticket signed with the old one.

## Check a ticket

```bash
TPT_PUBLIC_KEY=<base64 public key> node validate.mjs "TPT1.<payload>.<signature>"
```

Exit code 0 means valid; 1 means invalid, with the reason printed. The same check is `verifyTicket()` in `validate.mjs`
for use in your own app.

## What offline checking cannot do

A valid ticket can still be used twice if it is copied. Offline checks cannot see that. To stop reuse, the validator
also calls the online redeem endpoint when it has network access:

```
POST /api/qrtickets/redeem   {"token": "TPT1...."}     (needs a token with the tickets.redeem permission)
```

The first redemption succeeds (`result: redeemed`). A second is refused with `already redeemed`. A ticket redeemed
elsewhere while this validator is offline is caught the next time it goes online.

## Token format

`TPT1.` + base64url(payload JSON) + `.` + base64url(signature over the payload bytes). The payload holds `v` (format
version, 1), `tid` (ticket id), `uid` (passenger id), `prod` (product), `iat` and `exp` (POSIX seconds).

Products and their validity are fixed on TPT's side: `single-ride` (90 minutes) and `day-pass` (24 hours).
