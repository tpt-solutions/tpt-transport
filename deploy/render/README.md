# Deploying to Render

One web service (nginx and php-fpm in one container) and one Postgres database, defined in
[render.yaml](../../render.yaml). Built from [Dockerfile](Dockerfile).

Written for: the person setting up the first Render deployment of the platform.

## What was checked, and what was not

Checked here, in Docker against the local compose database:

- the image builds, and the PHP modules the app needs are loaded (`pdo_pgsql`, `gd`, OPcache)
- migrations apply to an empty database, PostGIS is created, and running them again changes nothing
- the container serves `/api/health` (200), the passenger page at `/passenger/` (200), `/api/city/index` (200),
  and an authenticated route without a token (401)

Not checked, because there is no Render account in this environment:

- that Render's managed Postgres lets the migrations run `CREATE EXTENSION postgis`. Render's docs say PostGIS
  is supported on PostgreSQL 13 and later (not on the free plan), but community threads report permission
  errors on enabling extensions. **Check the first pre-deploy log.** If it fails, the migrations need a
  superuser step or a different database host.
- the blueprint itself. Apply it once and read the build and pre-deploy logs.

## Before the first deploy

1. Push the branch that contains `render.yaml` to GitHub. Render builds from the repository.
2. In the Render dashboard, choose **New > Blueprint** and select the repository and branch.
3. Fill in `ALLOWED_ORIGINS` when Render asks. Use the public URL of the service, for example
   `https://tpt-transport.onrender.com`, plus any front end that calls the API. Use commas, no spaces.
   The URL is not known until the service exists, so you can set it after the first deploy and redeploy.

## Settings the blueprint sets

| Variable | Source | Notes |
|---|---|---|
| `DB_HOST`, `DB_PORT`, `DB_NAME`, `DB_USER`, `DB_PASS` | the `tpt-transport-db` database | from Render |
| `JWT_SECRET` | generated | Render generates it once and keeps it |
| `ENCRYPTION_MASTER_KEY` | generated | **Do not change it after data exists.** Stored phone numbers, dates of birth and encryption keys are encrypted with it. A new key makes the stored values unreadable, and the app writes a new key row |
| `SESSION_DRIVER` | `file` | Sessions are per container. Keep one instance, or add Redis and the phpredis extension first |
| `EMAIL_VERIFICATION_REQUIRED` | `false` | Mail is not configured (`MAIL_DRIVER=log`) |

Plan and region are in `render.yaml` (`starter` web service, `basic-256mb` Postgres 16). Check current prices in
the Render dashboard before you apply the blueprint.

## After the first deploy

```bash
curl https://<your-service>.onrender.com/api/health
# {"status":"ok", ...}
```

The pre-deploy step runs `php /var/www/database/migrate.php` before traffic moves to a new deploy.
A failed migration stops the deploy and keeps the previous version running.

## Known limits

- Mail is not delivered (`MAIL_DRIVER=log`), so password reset emails do not arrive. See `.env.example`.
- The container runs php-fpm and nginx under a small start script. If php-fpm dies, requests get 502 and the
  health check fails, but nothing restarts php-fpm on its own. Render restarts the service only when the
  container exits.
- The compose stack and this image both build from the repository, but they are separate files:
  [Dockerfile](../../Dockerfile) and [nginx.conf](../../nginx.conf) for compose,
  [deploy/render/](.) for Render. Changes to the routing or headers in `nginx.conf` need the same change in
  `deploy/render/default.conf`.
