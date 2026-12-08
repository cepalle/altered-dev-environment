# altered-dev-environment

Local orchestrator for the Altered community projects, wired together on **.NET Aspire 17**. It clones missing repositories (full clones, all branches) or reuses your sibling checkouts, launches every service, and exposes a single dashboard with logs and start/stop controls.

## Run

```pwsh
./run.ps1      # Windows / PowerShell
./run.sh       # bash
```

The scripts check prerequisites — **.NET 10 SDK**, **Aspire CLI 17**, **Docker** — and offer to install any that are missing. If everything is installed, `aspire run` works directly (`aspire start` / `aspire stop` for background execution; stopping via CLI tears down containers cleanly). Every PostgreSQL instance is pinned to **17.6** for volume compatibility.

## What runs

| Service | URL (browser) | Source | Notes |
|---|---|---|---|
| `altered-auth` | http://auth.altered.local.gd:18080 | local | Keycloak 26.7.2, realm `players`, admin `admin`/`admin` |
| `altered-decks-api` | http://decks.altered.local.gd:8001 (or http://localhost:8001) | local | Legacy PHP/Symfony/FrankenPHP + Postgres; admin at `/admin/login` |
| `altered-deckapi` | http://deckapi.altered.local.gd:8006 (or http://localhost:8006) | local | DeckApi (C#/.NET 10) + Postgres: primary decks API, synced with local `altered-decks-api` |
| `altered-cardapi` | http://cardapi.altered.local.gd:8008 (or http://localhost:8008) | local | CardApi (C#/.NET 11) + Postgres: card referential, formats/ban lists, Frontier pools, Deckfmt, search index builds |
| `altered-gameapi` | http://gameapi.altered.local.gd:8009 (or http://localhost:8009) | mock (opt-in) | Lightweight PHP mock (`gameapi-mock`) for `/pages/tournaments`, admin tournament adjustments, and DeckApi tournament-decks sync |
| `altered-bga-api` | http://localhost:8007 | local | Board Game Arena gateway (C#) + Postgres; decks from DeckApi, cards from local uniques API, alt arts from AlteredOwnership |
| `altered-collection-api` | http://collection.altered.local.gd:8002 (or http://localhost:8002) | local | Physical playset collection API (Symfony/API Platform/FrankenPHP + Postgres); docs at `/api/docs` |
| `altered-ownership` | http://ownership.altered.local.gd:8003 | local | Re:Union Digital Collection (`AlteredOwnership`, C#/.NET 10 + Postgres + Redis): certified digital ownership, boosters, and alt arts |
| `altered-website` | http://website.altered.local.gd:18181 (or http://localhost:18181) | local | PHP 8.4 BFF/Admin + Angular 22 Full-SPA (`frontend/`) + MariaDB; Keycloak SSO via `main-site` |
| `altered-uniques-api` | http://uniques.altered.local.gd:8005 (or http://localhost:8005) | local | Rust in-memory search engine (`/api/v2/*`) over Unique and Non-Unique cards |
| `altered-uniques-ui` | http://localhost:8004 | local | Vite + React demo SPA for `altered-uniques-api` (HMR; browser → API direct) |
| `altered-dbgate` | http://localhost:18182 | local | Single web DB client pre-configured for all 7 enabled service databases |
| `cards` / `cdn` | https://cards.alteredcore.org | **prod** | Legacy card lookup (`ALTERED_CORE_URL` / `CARDS_API_URL`) and card images (`CDN_URL`) |

`*.local.gd` resolves publicly to `127.0.0.1` (as does `*.dev.localhost` in modern browsers), so OAuth flows work without editing your `hosts` file.

### Test users (realm `players`)

`alice` and `bob`, password `TestPassword1234`, with fixed Keycloak `sub` UUIDs and `pseudo` attributes seeded from `AlteredAuth/dev/clean.js`. On startup, `alice` (`11111111-1111-1111-1111-111111111111`) is automatically granted admin rights in `altered-decks-api`, `altered-deckapi`, `altered-ownership`, and `altered-website`.

### decks-api & DeckApi

- **`altered-deckapi` (`DeckApi`)** is the primary C# decks service (built from `build/Dockerfile`, `app` stage; restart the resource to pick up C# changes).
  - **Auth**: local realm JWTs with `read-decks` / `write-deck` scopes.
  - **Cards**: defaults to prod `https://search.altered.re` so boot does not block on a cold Rust build; override with `"DeckApi": { "UniquesSearchUrl": "http://altered-uniques-api:8080" }` in `appsettings.Local.json`.
  - **Legacy sync**: when `decks` is enabled, `DeckApi` replays writes to the local PHP `altered-decks-api` and pulls changes from it on reads.
  - **Keys**: `X-Api-Key: dev-maintenance-key` (maintenance), `dev-bga-key` (BGA read-any-deck).
- **`altered-decks-api`** is the legacy Symfony/FrankenPHP service (`altered-decks-pg-data` volume).
- **Sealed pools (`altered-draft`)**: both deck APIs validate sealed decks against `altered-draft` on the host (`http://host.docker.internal:8080` by default; override via `AlteredDraftUrl` in `appsettings.Local.json`). When `altered-draft` is not running, only sealed deck verification fails; other formats are unaffected.

### cardapi (CardApi)

`altered-cardapi` (`Altered-Re-Union/CardApi`, C#/.NET 11) is the canonical card referential, format/ban-list manager, Frontier pool publisher, and search-index builder:

- **Seed**: one-shot `altered-cardapi-seed` runs `import-cardsdata --release --if-empty`, cloning the latest public `CardsData` release tag (pin with `"CardApi": { "SeedTag": "v3" }`) into `altered-cardapi-pg-data` and `altered-cardapi-cardsdata`.
- **Local public storage**: `.data/cardapi/public` on the host, served at `http://altered-cardapi:8080/storage/public/` (`manifest.json`, pools, `deck-formats.json`, `deckfmt/`, `search/full_index.tar.zst`). `DeckApi` polls rules from it every 30 s, and `altered-uniques-api` automatically uses its index/pools once published (restart the AppHost after the first index build).
- **Admin**: `X-Api-Key: dev-admin-key` (plus `X-Actor: <name>` on writes).

### gameapi-mock

`altered-gameapi` is an opt-in lightweight PHP mock ([gameapi-mock/server.php](gameapi-mock/server.php)) for testing tournament reports (`/pages/tournaments`, `/pages/tournament?id=…`), admin player result adjustments (*Admin > Tournaments*), and DeckApi's tournament-deck sync (`GET /api/tournament-decks`) locally when GameApi is not running:

- **Enable**: set `"Services": { "gameapi-mock": { "Enabled": true } }` in `appsettings.Local.json`.
- **Endpoints**: `/api/tournaments`, `/api/tournaments/modes`, `/api/tournaments/{id}/players`, `/api/tournaments/{id}/players/{bgaUserId}/adjustment` (`Bearer dev-adjustment-key`), `/api/tournament-decks` (`Bearer dev-deckapi-key`), `/healthz`, and `POST /api/admin/mock/reset`.

### bga (altered-bga-api)

`altered-bga-api` is the gateway Board Game Arena calls (`altered-bga-migrations` runs EF migrations into `altered-bga-pg-data` before startup):

- **Decks**: `/api/bga/decks`, `/api/bga/decks/{id}`, and `/api/bga/cards/{ref}` read from `DeckApi` (`dev-bga-key`) with format inclusion (`standard ⊃ frontier ⊃ nuc`, `singleton ⊃ singleton_nuc`, `sandbox ⊃ all but test`).
- **Cards & alt arts**: card details come from the local `altered-uniques-api` when enabled (otherwise `Bga:UniquesSearchUrl`, defaulting to prod); alt-art resolution and ownership checks call `altered-ownership`. Sealed pools use `altered-draft` on the host.
- Manual test: `curl -H "Authorization: Bearer <token>" "http://localhost:8007/api/bga/decks?eventFormat=STANDARD"`.

### collection-api & ownership

- **`altered-collection-api`** (`altered-core-collection-api`): physical self-reported collection & playset tracker on Symfony/FrankenPHP + Postgres (`altered-collection-pg-data`), built with the local FrankenPHP scaffold in [collection/](collection/) and wired to the website via `COLLECTION_API_URL`.
- **`altered-ownership`** (`AlteredOwnership`): certified Re:Union Digital Collection platform (ASP.NET Core .NET 10 SPA + Minimal API, built from `build/Dockerfile` `app` stage) backed by Postgres (`altered-ownership-pg-data`) and ephemeral Redis (`altered-ownership-redis`). Wired to local Keycloak (`ownership-frontend` client), to the website (`OWNERSHIP_API_URL` / `OWNERSHIP_WEB_URL`), and to `altered-bga-api` (`Ownership__BaseUrl`).

### website (alteredcore-website)

`altered-website` runs PHP 8.4 + Apache (BFF APIs + `/admin/*`) and serves the unified **Angular 22 Full-SPA** (`frontend/`) with MariaDB (`altered-website-db-data`, initialized via `docker/init-db.sh` with prefix `dev_`).

- **Frontend build required**: `frontend/dist/` is git-ignored; build it in your `alteredcore-website` checkout (`cd frontend && npm ci && npm run build`, or `npm start` / watch during SPA work) so `spa-entry.php` finds `frontend/dist/app-manifest.json`.
- **Dev config ([website/config.local.php](website/config.local.php))**: bind-mounted read-only over the checkout's `config.local.php`, wiring:
  - **Auth**: local Keycloak (`main-site` client, scopes `openid profile email read-decks write-deck read-collection`).
  - **Decks & Collection**: `DECKS_API_URL` → `http://altered-deckapi:8080` (`DECKS_API_MAINTENANCE_KEY = dev-maintenance-key`), `COLLECTION_API_URL` → `http://altered-collection-api:80`.
  - **Digital Ownership**: `OWNERSHIP_API_URL` → `http://altered-ownership:8080`, `OWNERSHIP_WEB_URL` → `http://ownership.altered.local.gd:8003`.
  - **CardApi**: `CARDAPI_URL` → `http://altered-cardapi:8080` (`dev-admin-key`) for all 7 admin *Referential* pages (`cardref-banlists`, `cardref-formats`, `cardref-rulings`, `cardref-cards`, `cardref-lore`, `cardref-releases`, `cardref-index`) and `uniquesFrontierFormat()`; `CARDAPI_PUBLIC_URL` → `http://localhost:8008` emitted to the browser via `spaPublicServiceUrl('CARDAPI')`.
  - **GameApi**: `TOURNAMENTS_API_URL` → `http://altered-gameapi:8080` (`dev-adjustment-key`) when `gameapi-mock` is enabled.
  - **Cards & Search**: `UNIQUES_API_URL` (`http://altered-uniques-api:8080`) handles server-side PHP batch hydration and owned-unique queries inside the container, while `UNIQUES_API_PUBLIC_URL` (`http://localhost:8005`) is emitted to the browser via `spaPublicServiceUrl('UNIQUES_API')`; legacy `CARDS_API_URL` and `CDN_URL` read from prod.
  - **Logging**: `ERROR_LOG_TARGET` → `php://stderr` so PHP logs show up in Aspire / `docker logs`.
- **Seed & prod content mirror**: `AC_STACK_SEED=1` and `AC_STACK_MIRROR=1` load the main menu (`docker/stack/seed.php`) and mirror public `altered.re` articles/pages/menus/images (`docker/stack/mirror-prod.php`) once per DB volume. Force a refresh with `docker exec <altered-website-container> php docker/stack/mirror-prod.php --force`.

### uniques (uniques-search-api) & uniques-ui

`altered-uniques-api` (`Altered-Re-Union/uniques-search-api`) is the Rust/Axum in-memory search engine (`/api/v2/*`) serving **both Unique and Non-Unique** cards. In this stack, `altered-website`, `altered-decks-api`, `altered-bga-api`, and `altered-cardapi` are wired to it.

- **Build**: runs `cargo run -p uniques-http-api --release` inside `docker/dev/Dockerfile` (`rust:1.86`) with Cargo build artifacts cached in the `altered-uniques-api-target` volume (`docker volume rm altered-uniques-api-target` for a clean rebuild).
- **Index resolution order**:
  1. `Uniques:IndexPath` in `appsettings.Local.json` (local `.tar.zst` archive or `ALL_SETS` directory, relative to the checkout or absolute).
  2. `.data/cardapi/public/search/full_index.tar.zst` when built by the local `CardApi` (`POST /api/admin/search-index`; checked at AppHost startup).
  3. `Uniques:IndexUrl` in `appsettings.Local.json`, or by default the prod archive `https://altered-reunion-formats-prod.s3.fr-par.scw.cloud/search/full_index.tar.zst` (`INDEX__SOURCE=http`).
- **Formats**: uses `Uniques:FormatsDirectory` if set (must contain `manifest.json` + pool files; bump `version` in both to trigger hot-reload), else pools published in `.data/cardapi/public`, else the committed dev formats in `uniques-search-api/formats/` via [`uniques/local.toml`](uniques/local.toml).
- **`altered-uniques-ui`**: runs `demo-ui/` via Vite HMR on **http://localhost:8004** (use `localhost`, not `*.local.gd`, due to Vite's host allowlist), calling `http://localhost:8005` directly from the browser (`VITE_API_BASE_URL`).

### dbgate

`altered-dbgate` (http://localhost:18182) is a single web DB client pre-seeded with connections for every enabled service database (`decks`, `deckapi`, `cardapi`, `bga`, `collection`, `ownership` on PostgreSQL, and `website` on MariaDB). It intentionally omits graph reference edges to individual DB servers so the Aspire dashboard graph stays uncluttered.

## Configuration

- `appsettings.json` — committed defaults (`Services:*:Enabled`).
- `appsettings.Local.json` — **git-ignored** local overrides (copy from `appsettings.Local.json.example`): `ReposDirectory` (default: parent folder of this repo), `RepoPaths:<Name>` for individual checkouts elsewhere, `AlteredDraftUrl`, `CardApi:SeedTag`, `DeckApi:UniquesSearchUrl`, `Uniques:IndexPath` / `IndexUrl` / `FormatsDirectory`, and service toggles.

## How the auth wiring works

Keycloak uses `http://auth.altered.local.gd:18080` everywhere (`KC_HOSTNAME` and each backend's `KEYCLOAK_BASE_URL`):

- **Browser**: `*.local.gd` resolves to `127.0.0.1` → host port `0.0.0.0:18080`.
- **Containers**: `--add-host auth.altered.local.gd:host-gateway` routes server-side OIDC/JWKS calls back to the host's `0.0.0.0:18080` port (`*.localhost` cannot be used because container libc short-circuits it to container loopback).

`altered-auth` builds `AlteredAuth/build/Dockerfile` (which compiles the custom Java SPI validators and the React `altered-account-ui` JAR) and runs `start-dev --import-realm` with an ephemeral H2 store (`KC_DB=dev-file`). `AlteredAuth/dev/realm-export.json` and `AlteredAuth/build/themes` are bind-mounted with theme caching disabled, so FreeMarker/CSS theme edits reload live, whereas changes to `build/account-console` or Java SPI providers require rebuilding the `altered-auth` container. To change the realm seed, re-run `node dev/clean.js` in `AlteredAuth` and restart `altered-auth`.

## Getting a token for manual API testing

Confidential clients like `toxicity-deckbuilder` require browser consent; log in via the browser authorization-code flow as `alice`, or use `DEV_AUTH_ENABLED=true` on services that support HS256 dev tokens (`iss: "dev"` signed with `APP_SECRET` / `Auth:DevSigningKey`).

## Test data seeding

Once the Aspire stack is running, populate idempotent test data across events, website CMS & features, decks, physical collection, and digital ownership + boosters without deleting existing data:

```pwsh
./seed.ps1      # Windows / PowerShell
./seed.sh       # bash
```

Requires **Node.js 20+** (zero npm dependencies). Options:
- `--only=events,website,decks,collection,ownership` (or `--only events,decks`) — seed specific modules only. In PowerShell, quoting (`./seed.ps1 '--only=events,decks'`) is recommended; `seed.ps1` also re-joins unquoted comma arguments automatically.
- `--dry-run` — preview actions without mutating databases or files.
- `--help` / `-h` — print CLI usage and optional environment overrides (`DECKS_API_URL`, `COLLECTION_API_URL`, `ALTERED_CORE_URL`, `ALTERED_REPOS_DIR`, `WEBSITE_DB_PASSWORD`, `PG_PASSWORD`).

The `decks` module creates fixtures (plus starter/contest decks) via `altered-decks-pg` and, when `altered-deckapi` is running, runs `dotnet /app/DeckApi.dll import-legacy` to sync decks, upvotes, and `view_count` into `DeckApi` (`:8006`, which `altered-website` reads).

Note: seeding merges seeded tournaments into the tracked file `alteredcore-website/features/events/data/bga-tournaments.json` (preserving existing non-seed entries) and copies brand logos into the git-ignored `alteredcore-website/uploads/p_reunion-events/brands/`.

## Adding or disabling a service

Toggle `Services:<name>:Enabled` in `appsettings.Local.json` to disable an enabled service (or enable `gameapi-mock`), or register new resources in `apphost.cs` (`repoUrls`).
