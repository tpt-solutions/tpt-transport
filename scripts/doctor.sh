#!/usr/bin/env bash
# Checks the local development stack before you start work:
#   - Docker daemon is reachable
#   - ports 8000, 5432, 6379, 8080 are free, or held by this project's own containers
#   - the app container has the secrets the backend refuses to start without
#   - database migrations are applied
#
# Usage: make doctor   (or: bash scripts/doctor.sh from the repository root)
# Exits 1 if a required check fails. Warnings do not change the exit code.

COMPOSE="${COMPOSE:-docker compose}"
fail=0

ok()   { echo "ok    $1"; }
warn() { echo "WARN  $1"; }
bad()  { echo "FAIL  $1"; fail=1; }

# 1. Docker
if ! docker info >/dev/null 2>&1; then
  bad "Docker daemon is not reachable. Start Docker, then run this again."
  exit 1
fi
ok "Docker daemon is running"

# Services this project currently has running (empty if the stack is down)
running=$($COMPOSE ps --status running --services 2>/dev/null)

# 2. Ports
for port in 8000 5432 6379 8080; do
  if (exec 3<>"/dev/tcp/127.0.0.1/$port") >/dev/null 2>&1; then
    if [ -n "$running" ]; then
      ok "port $port is in use (expected while the stack runs)"
    else
      bad "port $port is in use by another program. Stop it or change the port in docker-compose.yml."
    fi
  else
    ok "port $port is free"
  fi
done

# 3. Secrets in the app container. Production refuses to start without these (config.php).
if echo "$running" | grep -qx app; then
  for var in JWT_SECRET ENCRYPTION_MASTER_KEY DB_PASS; do
    if $COMPOSE exec -T app printenv "$var" >/dev/null 2>&1; then
      ok "$var is set in the app container"
    else
      bad "$var is not set in the app container"
    fi
  done
  # QR tickets need a real Ed25519 key. The dev compose file does not set one, so QR features
  # fail until it is provided. Warn rather than fail, so the rest of the stack can be used.
  if $COMPOSE exec -T app printenv QR_TICKET_SIGNING_KEY >/dev/null 2>&1; then
    ok "QR_TICKET_SIGNING_KEY is set in the app container"
  else
    warn "QR_TICKET_SIGNING_KEY is not set, so QR tickets will fail. Create one with: php backend/scripts/qr-keys.php"
  fi
else
  warn "app container is not running, so its environment was not checked. Run make up."
fi

# 4. Pending migrations. Migrations are recorded in the "migrations" table by name (file name without .php).
if echo "$running" | grep -qx db; then
  applied=$($COMPOSE exec -T db psql -U postgres -d tpt_transport -tAc "SELECT migration FROM migrations" 2>/dev/null)
  pending=0
  for file in database/migrations/*.php; do
    name=$(basename "$file" .php)
    echo "$applied" | grep -qxF "$name" || pending=$((pending + 1))
  done
  if [ "$pending" -gt 0 ]; then
    warn "$pending pending migration(s). Run make migrate."
  else
    ok "all migrations are applied"
  fi
else
  warn "database container is not running, so migrations were not checked. Run make up."
fi

echo
if [ "$fail" -eq 0 ]; then
  echo "Doctor finished with no failures."
else
  echo "Doctor found failures. Fix the FAIL lines above."
fi
exit "$fail"
