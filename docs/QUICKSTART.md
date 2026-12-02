# Quickstart

Get the API running locally with a PostgreSQL database, demo data, and a working
endpoint. Takes a few minutes once Docker is installed.

Requires: Docker with Compose, `make` (optional; the commands below are what the Makefile runs).

## 1. Clone and configure

```bash
git clone <your-fork-url> tpt-transport
cd tpt-transport
cp .env.example .env
```

The compose file already sets development values, so `.env` is only needed if you
want to override them. The app refuses to encrypt without `ENCRYPTION_MASTER_KEY`;
the compose file provides a development placeholder. Never use that value in production.

## 2. Start the stack and apply migrations

```bash
make up          # docker compose up -d --build, then migrations
```

Equivalent:

```bash
docker compose up -d --build
docker compose exec app php /var/www/database/migrate.php
```

Schema comes from `database/migrations/` only (there is no separate schema file).

## 3. Load demo data

```bash
make seed        # docker compose exec app php /var/www/database/seed.php
```

## 4. Check it works

```bash
curl http://localhost:8000/api/health
# {"status":"ok"}

curl http://localhost:8000/api/city/index
# JSON list of cities, including the demo city
```

Create an account, log in, and use the returned `token` on protected (non-GET) routes:

```bash
curl -X POST http://localhost:8000/api/auth/register \
  -H "Content-Type: application/json" \
  -d '{"email":"you@example.com","password":"Str0ng!Passw0rd","first_name":"Ada","last_name":"Lovelace","phone":"+15550001234"}'

curl -X POST http://localhost:8000/api/auth/login \
  -H "Content-Type: application/json" \
  -d '{"email":"you@example.com","password":"Str0ng!Passw0rd"}'
# {"token":"eyJ...","refresh_token":"...",...}   send as: Authorization: Bearer <token>
```

Five wrong passwords lock the account for a while (HTTP 423 on the next attempt).

Routes follow `/api/{controller}/{action}`; see the README for the convention.

## 5. Run the tests (optional)

```bash
make test
```

## 6. Open the passenger app

The passenger PWA is served from the same origin as the API:

- http://localhost:8000/passenger/

It serves the source files in `frontend/passenger/` directly; the page loads them unbundled,
so no build step is needed for this. Its API client uses the same-origin `/api` path, which is
why it works from this URL.

The production bundles (`npm ci --legacy-peer-deps && npm run build`, output in
`frontend/passenger/dist/`) are not used by this page yet. The install needs
`--legacy-peer-deps` because of a peer-dependency conflict in `package.json`.

## Not covered yet

- **Some admin and support endpoints** depend on tables that no migration creates yet
  (see the schema gap in `todo.md`). Those return HTTP 500 until the schema is extended.
