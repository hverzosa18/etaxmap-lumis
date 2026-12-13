# eTaxMap / LUMIS

Tax mapping, parcel registry and real property assessment for Philippine local government units (LGUs).

- **Backend:** Laravel 13 (PHP 8.4) JSON API · Sanctum · Horizon · Magellan (PostGIS) · Scramble (OpenAPI)
- **Frontend:** Vue 3 + TypeScript + Vite · Pinia · Vue Router · TanStack Query · Leaflet · Tailwind
- **Database:** PostgreSQL 16 + PostGIS 3
- **Runtime:** Docker for every environment

The plan lives in [`docs/development-plan.pdf`](docs/development-plan.pdf), the clickable UI prototype in [`docs/prototype.html`](docs/prototype.html), and the end-user guide in [`docs/user-guide.md`](docs/user-guide.md). Architecture decisions are in [`docs/adr`](docs/adr).

## Repository layout

| Path | What |
|---|---|
| `backend/` | Laravel API (`app/Domain/*` for domain code, `app/Domain/Gis` for PostGIS) |
| `frontend/` | Vue app (`src/views` = modules, `src/data/reference.ts` = types, classifications, helpers) |
| `infra/` | Dockerfiles, Nginx, Postgres init, SeaweedFS config, production Compose file |
| `docs/` | Development plan, prototype, ADRs |
| `compose.yaml` | Local development stack |

## Getting started

You need **Docker Desktop** only. PHP, Composer, Node and Postgres all run in containers.

```powershell
Copy-Item backend/.env.example backend/.env
```

```powershell
docker compose up -d --build
```

```powershell
docker compose exec app php artisan key:generate
```

```powershell
docker compose exec app php artisan migrate
```

Then open:

| URL | Service |
|---|---|
| http://localhost:5173 | Web app (Vite dev server, hot reload). Sign in with a seeded account (below). |
| http://localhost:8088/api/health | API health: database, Redis, object storage |
| http://localhost:8088/docs/api | OpenAPI docs (Scramble) |
| http://localhost:8088/horizon | Queue dashboard (Horizon) |
| http://localhost:8088/admin | Platform admin panel (Filament): super admins create and edit LGUs |
| http://localhost:8025 | Outgoing mail (Mailpit) |
| localhost:5433 | PostgreSQL (`etaxmap` / `etaxmap`) |

Host ports can be changed in a root `.env` file (`FORWARD_DB_PORT`, `FORWARD_WEB_PORT`, `FORWARD_VITE_PORT`, `FORWARD_STORAGE_PORT`, `FORWARD_MAIL_PORT`).

On macOS, Linux or WSL the `Makefile` wraps these: `make setup`, `make up`, `make test`, `make lint`.

## Everyday commands

```powershell
docker compose exec app ./vendor/bin/pest
```

```powershell
docker compose exec vite npx vitest run
```

```powershell
docker compose exec app ./vendor/bin/pint
```

```powershell
docker compose exec app php artisan migrate:fresh
```

```powershell
docker compose down
```

### Seeded accounts

`php artisan db:seed` creates the City of San Juan (Metro Manila), its 21 barangays, the LGU roles, and two accounts:

| Username | Who |
|---|---|
| `superadmin` | Platform super admin, not tied to any LGU |
| `sanjuan.admin` | System Admin for the City of San Juan |

Their passwords are `SEED_SUPER_ADMIN_PASSWORD` and `SEED_SANJUAN_ADMIN_PASSWORD` in `backend/.env`. Git ignores that file, so the passwords are never committed. They are read only when an account is first created. If a value is empty on a local machine, the seeder prints a random password once. In production the seeder stops until both are set.

Tests use a separate database (`etaxmap_test`), so running them never wipes your dev data.

## Where things stand

Weeks 0–2 of the plan (Days 1–15): the stack runs end to end, with sign-in, roles, tenant isolation, LGU settings, barangays and user management. The Vue screens follow the prototype. There is no sample data: screens start empty until the matching API endpoints are built. See the [user guide](docs/user-guide.md) for what each screen does.

| Module | State |
|---|---|
| Login and access | Sanctum cookie sign-in, 5-attempt lockout. Roles and permission matrix, with pages and nav per permission. Field-app tokens. |
| Tenancy | Each request is scoped to the user's LGU in Laravel and by Postgres row-level security, with automated isolation tests and a per-LGU audit log |
| Platform admin | Filament panel at `/admin` for super admins to manage LGUs |
| Dashboard | Layout and empty states; parcel counts come with parcels (Day 73) |
| Tax Map | Leaflet map with the barangay boundary layer, colour-by with the LGU's own classes, parcel details panel. No parcels until import (Week 8); drawing tools in Phase 2 |
| Parcels | Registry table with search and filters; empty until import |
| Import, PIN Assignment | Placeholders listing the planned steps (Phase 2) |
| Reports | Parcel inventory table (empty); other reports Phases 7–8 |
| LGU Settings | Profile and logo, PIN format, classification codes, tax rates (config checked against `backend/resources/schemas/lgu-config.schema.json`), users and roles, barangays with boundary upload (Shapefile or GeoJSON, read by GDAL on the queue) |

### Barangay list from the PSA

Platform staff load or refresh an LGU's barangays from the PSA's PSGC publication, saved as CSV:

```bash
docker compose exec app php artisan barangays:import 1381400000 storage/app/psgc.csv --dry-run
```

It matches existing barangays by code, then by name, fills in missing codes and adds new ones. It never deletes. Leave out `--dry-run` to save.

## Deployment

CI (`.github/workflows/ci.yml`) lints and tests both apps, builds the `app` and `web` images, pushes them to GHCR on `main`, and deploys to staging over SSH once the `STAGING_HOST` variable and SSH secrets are set. Servers run [`infra/compose.prod.yaml`](infra/compose.prod.yaml) behind Caddy for HTTPS.
