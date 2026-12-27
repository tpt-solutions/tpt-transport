# TPT Transport — To-do

Source: platform review (security, bugs, features, usability, adoption). Items are grouped by priority. Tick a box when the change is merged and verified.

## P0 — Security (fix before any public exposure)

- [x] **setup.php web-reachable.** Refuse to run unless `PHP_SAPI === 'cli'`; deny `setup.php`, `init_rbac.php`, `preload.php` and `/scripts/` in nginx. *Done: PHP guards verified over HTTP (404, empty body) and CLI still runs. nginx deny rules are written but not yet tested (nginx not installed here).*
- [x] **TokenController has no permission checks.** *Done: `createToken`, `bulkCreateTokens`, `processNFCTag`, `generatePrintedQR`, `getTokenAnalytics` require `system.admin`; `deactivateToken` and `reportLostStolen` allow staff or the token owner. `activateToken` is left open because it is gated by the activation code. Still to do: verify on a dev stack that a passenger gets 403. Note `processNFCTag` terminals will need a staff-level service account.*
- [~] **Fail-closed route authorization.** *Partly done: `ROUTE_PERMISSIONS` in `Application.php` enforces `system.admin` on all `token/*` and `rbac/*` routes and `routes.simulate` on `simulator/*`, after authentication. `token`, `rbac` and `simulator` are now read-protected (GET needs a token). Still open: default-deny for every other controller, which needs a full route inventory with a permission for each action. Admin and supportadmin rely on their own per-action checks.*
- [x] **Move auth token out of `localStorage`** (passenger, driver and admin clients). *Done: the server sets `auth_token` (access) and `refresh_token` (7 days, path `/api`) as HttpOnly, SameSite=Strict cookies on login, refresh and logout. The client keeps the token in memory only, sends `credentials: 'include'`, and restores the session on load from the refresh cookie. Cookie-authenticated writes must send `X-Requested-With`, or the middleware returns 403. CORS sends `Allow-Credentials` for allowed origins. The driver and admin clients use the same cookie flow. They no longer store tokens in `localStorage`, and the login body omits tokens when `X-Requested-With` is sent. Scripts without that header still get tokens in the body. Still open: add a strict CSP to the frontends.*
- [x] **Remove `?token=` query-string auth.** *Done: `AuthMiddleware::extractToken()` no longer reads the query string. The WebSocket server authenticates from the `auth_token` cookie on the handshake, after an origin check against `ALLOWED_ORIGINS`. nginx proxies `/ws`. Verified with a handshake script: allowed origin plus cookie authenticates, disallowed origin closes, bad cookie is rejected. Still open: the GDPR download link uses `?token=`. It is a separate feature and is left as is.*
- [x] **Extend production guards.** *Done in `backend/config/config.php`: `APP_ENV=production` now refuses to start when `JWT_SECRET`, `ENCRYPTION_MASTER_KEY`, `QR_TICKET_SIGNING_KEY` or `DB_PASS` are missing or set to dev placeholders. Tested both ways.*
- [~] **Verify `verifyTokenAuthentication` placeholder** in `TokenController` (NFC auth path, ~line 703). *Partly done: the always-`true` stub now fails closed. Every NFC `authenticate` is refused and logged as `nfc_authentication_unsupported`. A tag UID is public, so matching it proves nothing. Real verification needs a per-tag secret (for example a challenge-response HMAC with a key stored encrypted per token), and the schema has no such column. That is a design decision for the owner. Still open: choose the design, add the column and provisioning, then implement it.*

## P1 — Bugs and documentation drift

- [x] README Quick Start: now uses `make up` / `make seed`. *Done.*
- [x] README: removed `config/config.php.example` reference. *Done.*
- [x] README: `.env` is documented as not loaded; points to `.env.example`. A real `.env` loader is now in place (see P2).
- [x] README: `DB_PASSWORD` changed to `DB_PASS`. *Done.*
- [x] README: E2E command now runs the PHPUnit "E2E Tests" suite. *Done.*
- [x] README: passenger app described as vanilla JS + webpack. *Done.*
- [x] README: PHP badge now 8.4+. *Done.*
- [x] README roadmap: Q1/Q2 2026 dates replaced with "to be re-planned". *Done.*
- [x] `Application.php` cites a "todo.md GET decision" that did not exist. *Done: the policy is now written in `docs/DEVELOPER_GUIDE.md` ("Route authorization policy"), and the comment points there. The guide says the policy is not yet default-deny.*
- [x] CI: rename the "Security Scanner" step. *Done: no step has that name. The PHPStan step is already called "Run PHPStan static analysis". PHPCS stays informational until PSR-12 violations are cleared, so "make PHPCS blocking" is still open.*
- [x] Remove the duplicate `docs/CONTRIBUTING.md` or make it point to the root file. *Done: it now points to the root file. The old copy referred to files that do not exist.*
- [x] Unify `hasPermission` call sites. *Done: `RBAC::hasPermission($userId, $permission)` is the single implementation. `Auth`, `AuthMiddleware` and `User` delegate to it, and the 27 call sites that passed a `Request` now pass the user id. Behaviour change: `User::hasPermission` and the middleware now honour the super-admin rule that `RBAC` already applied. PHPStan is clean and the Unit suite passes.*

## P2 — Missing features

- [x] Add a `ROADMAP.md`, or track open work as GitHub issues and link them here. *Done: `ROADMAP.md` lists open work and links back here. Creating GitHub issues is not done. That needs your go-ahead.*
- [x] **Passenger API tests were not runnable.** *Fixed: `jest.setup.js` was missing, `api.js` did not export the class, and the tests were never run. All 28 `api.test.js` cases pass now. Tests were updated for cookie auth, and `api.js` now also fixes a real bug: GET query parameters were set on `config.url`, which `fetch` ignores, so filters were never sent.*
- [~] Add tests for the passenger app beyond `api.test.js`. *Partly done: `js/utils/imageUtils.test.js` covers WebP detection, the image fallback, lazy loading and preload (12 tests). The Jest suite is 43/43. A `babel.config.js` transforms `js/utils/` only under `NODE_ENV=test`, so the webpack build is unchanged. The webpack production build compiles. Still open: the rest of `js/` (`app.js`, `device-fingerprint.js`, `notifications.js`, `performance.js`, `pwa-*.js`) has no tests.*
- [x] **Fix ESLint config.** *Done: `frontend/passenger/eslint.config.js` is a flat config. `npm run lint` exits 0 with 0 errors and 147 warnings. CI now runs `npx eslint js/`. The warnings are not blocking yet.*
- [x] **Fix `refreshToken` deadlock.** *Fixed in `api.js`: a 401 from `/auth/refresh` no longer triggers another refresh. Regression tests are in `api.test.js` ("TPTApiClient regressions").*
- [x] **WebSocket auth regression tests.** *`tests/Unit/Core/WebSocketAuthTest.php` covers cookie parsing and origin checks.*
- [ ] Backend tests need a stack: `tests/Security` and `tests/Integration` need PostgreSQL and a running server. Run them in CI or on a dev stack. The Unit suite passes locally (37 tests).
- [x] Add a `.env` loader (`vlucas/phpdotenv`) or document the Docker-only configuration path. *Done: `vlucas/phpdotenv` 5.6 is in `backend/composer.json`. `config/config.php` loads the repo-root `.env` with `createUnsafeImmutable`, so variables already set in the shell, Compose or CI take precedence. Tested: file values load, shell values override them, and a missing file is ignored. The README now describes this. Local `composer require` needed `--ignore-platform-req=ext-pdo_pgsql`, because this machine has no pdo_pgsql.*

## P3 — Usability and automation

- [x] `make doctor`: check Docker, ports, required env vars and pending migrations. *Done in `scripts/doctor.sh`. It reported a real gap on the dev stack: `QR_TICKET_SIGNING_KEY` is not set, so QR tickets fail. That is a warning, because the key must be a real Ed25519 key and should not be committed.*
- [x] `make demo`: `up`, `migrate`, `seed`, then print URLs and seeded accounts with a warning to change the passwords. *Done. `make up` and `make seed` were run here. `make demo` itself was not run end to end, because it rebuilds the images.*
- [x] CI drift check: run `generate-openapi.php` and `generate-postman.php`, fail if output differs from committed files. *Done in the `security-scan` job. The committed spec was stale (228 paths against 277 generated), so the regenerated `backend/api-docs/openapi.json` and `docs/POSTMAN_COLLECTION.json` must be committed. Until then CI will fail this step.*
- [x] Add gitleaks to CI and a pre-commit hook running PHPCS on changed files. *Done: gitleaks runs in `security-scan`. The hook is in `.githooks/`, enabled with `make hooks`. It reports PHPCS violations and does not block, because existing violations and CRLF checkouts would block every commit. `PHPCS_STRICT=1` makes it block. Caution: gitleaks may flag the Ed25519 key already in `ci.yml`. This has not been run.*
- [ ] Add release-please or changesets for changelog and version automation. *Not done: `scripts/create-release.sh` already manages `CHANGELOG.md` and releases. Choose one tool and retire the other.*
- [x] Add a Codespaces badge (`.devcontainer` already exists). *Done in the README. The badge points to `PhillipC05/tpt-transport`. The git origin is `tpt-solutions/tpt-transport`, so check which one is right.*
- [x] Link the OpenAPI docs (`/api-docs/`) from the top of the README. *Done: the Developer Experience section links to it.*

## P4 — Innovation (ideas to evaluate)

- [ ] SMS / voice "next bus" bot built on `SmsinboundController`.
- [ ] MCP server or AI-readable open data (stops, arrivals, journey planning) as tools.
- [ ] Crowdsourced delay prediction from `crowdsourced_trajectories` and GPS analysis tables, compared with the schedule.
- [ ] Offline fare validation with signed QR codes, synced when connectivity returns.
- [ ] Step-free / wheelchair routing mode in the journey planner.
- [ ] Service what-if planner UI on top of `SimulatorController` (headways and capacity).
- [ ] Promote the Wear OS app (`frontend/passenger/wear-os-app.js`) as a feature.

## P5 — Adoption: templates and examples

- [ ] GitHub template repository ("Use this template") that gives an operator a working stack with their config wired in.
- [ ] More starter kits: stop-display kiosk, GTFS-RT publisher, "bring your own GTFS" importer walkthrough using a small public feed.
- [ ] `make city-new`: scaffold from `docs/templates/city.template.json` and validate with `backend/scripts/validate-city.php`.
- [ ] Demo dataset: a small realistic city (one bus route, one train line, a few hundred stops) for demos and screenshots.
- [ ] "First hour" guide: clone to a passenger seeing a live arrival in under 15 minutes. Measure it.

## Found during dev-stack verification

Verified on `docker compose` (nginx, PHP-FPM, PostgreSQL) on this machine:
- [x] Helper scripts (`setup.php`, `init_rbac.php`, `scripts/*`, `websocket.php`) return 404 through nginx. The deny rules return 404, not 403.
- [x] Passenger login sets HttpOnly `auth_token` and `refresh_token` cookies. Logout sends deletions for both. Refresh works from the cookie alone.
- [x] Passenger gets 403 on `token/createToken`, `token/getTokenAnalytics` and `rbac/getRoles`, with or without `X-Requested-With`. Requests with no cookie get 401.
- [x] Admin can create a token (201), and gets 200 on analytics and RBAC. A cookie-authenticated write without `X-Requested-With` gets 403.
- [x] CORS sends `Access-Control-Allow-Credentials: true` for `http://localhost:3000`.
- [x] **Fixed: admin login failed with nginx 502/404** ("upstream sent too big header"). The JWT (about 3.2 KB for admin) went out in both the body and `Set-Cookie`, which overflowed nginx's default FastCGI buffer. Set `fastcgi_buffer_size 16k` and `fastcgi_buffers 8 16k`.
- [x] **Shrink the access token.** *Done: `AuthManager::generateUserTokens` issues access tokens with no permission list. The admin token went from 3176 to 372 characters. RBAC is read from the database on each request via `RBAC::hasPermission`, so permission changes apply immediately.*
- [x] **Migration index failures.** *Done in `2026_12_06_000000_add_performance_indexes.php`: `assigned_to` now maps to `assigned_agent_id`. Indexes for `audit_log.severity` and the missing `provider_vehicle_locations` table were removed. `createIndex()` rethrows instead of skipping. Existing databases are repaired by `2026_12_07_000000_repair_support_ticket_assigned_index.php`. A fresh migrate chain completes with exit 0.*
- [x] **Login rate limit blocks local testing.** `auth-credentials` allows 10 POSTs per 900 s per IP, so a short test run locks itself out. *Done: `make reset-ratelimits` truncates `rate_limits` on the dev database. It was run and succeeded.*
- [ ] **Default seeded passwords** (`admin123` and so on) are still active on the dev stack. Keep them out of any shared or staging environment.

## E2E tests removed until the backend has the features

The E2E suite now calls the real `/controller/action` routes. These scenarios were removed because the backend has no matching action yet. Add them back when the feature exists.
- [ ] **Payment disputes and refunds by the passenger.** No dispute actions. `processRefund` needs admin permission. (`UserJourneyTest::testPaymentDisputeJourney`)
- [ ] **Offline-to-online sync.** No `/sync/*` controller. (`UserJourneyTest::testOfflineToOnlineSynchronizationJourney`)
- [ ] **Multi-device trips** (Wear OS QR and device-type completion). The QR and device fields are not in the trip API. (`UserJourneyTest::testMultiDeviceSynchronizationJourney`)
- [ ] **Group join by invite code, and member-paid trips.** The invite action sends an invitation but there is no join action. (`UserJourneyTest::testGroupManagementJourney` (member steps), `ComplexScenariosTest::testLargeGroupScenario`)
- [ ] **Privacy export and account deletion.** Only privacy settings exist. (`UserJourneyTest::testPrivacyManagementJourney`, now reduced to reading settings)
- [ ] **Rate-limit scenario.** It needs a seeded rate-limit policy and a 60-second wait. Restore it with a short, deterministic policy. (`ComplexScenariosTest::testRateLimitingScenario`)
- [ ] **User dashboard.** No `/user/dashboard` action. (`ComplexScenariosTest::testCrossServiceIntegrationScenario`, reduced)
- [ ] **Payment methods and card payments.** No `/payments/methods`. (`ComplexScenariosTest::testCrossServiceIntegrationScenario`, reduced)
- [ ] **Frontend calls with no backend action:** `/payments/gift`, `/payments/redeem-gift`, `/providers`, `/routes`, `/support/stats`, `/support/kb/articles/{id}`, `/notifications/subscribe`. `frontend/passenger/sw.js` also caches `/api/routes`.
