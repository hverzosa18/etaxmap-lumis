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

You need **Docker Desktop** and git; everything else runs in containers. On Windows, keep the project **inside WSL2 (Ubuntu)**, not on `C:\`, or every request takes seconds.

**[docs/local-setup.md](docs/local-setup.md)** has the full walkthrough: one-time machine setup, first run, everyday commands, tests, and fixes for common problems, with which terminal each command runs in. In short, from the project folder in Ubuntu (or any macOS/Linux terminal):

```bash
cp backend/.env.example backend/.env
docker compose up -d --build
docker compose exec app php artisan key:generate
docker compose exec app php artisan migrate --seed
```

Then open http://localhost:5173. The other addresses (admin panel, API docs, Horizon, Mailpit, database) are listed in the setup guide.

### Seeded accounts

`php artisan db:seed` creates the City of San Juan (Metro Manila), its 21 barangays, the LGU roles, and two accounts:

| Username | Who |
|---|---|
| `superadmin` | Platform super admin, not tied to any LGU |
| `sanjuan.admin` | System Admin for the City of San Juan |

Their passwords are `SEED_SUPER_ADMIN_PASSWORD` and `SEED_SANJUAN_ADMIN_PASSWORD` in `backend/.env`. Git ignores that file, so the passwords are never committed. They are read only when an account is first created. If a value is empty on a local machine, the seeder prints a random password once. In production the seeder stops until both are set.

Tests use a separate database (`etaxmap_test`), so running them never wipes your dev data.

## Where things stand

Phase 1 of the plan (Days 1–30) is built: sign-in, roles, tenant isolation, LGU settings, barangays, user management, the owner and parcel data model with its API, and the Tax Map and Parcels screens working on it (view, search, edit, change history), with rate limits and nightly backups. What the Phase 1 gate still needs from people is in [docs/phase-1-gate.md](docs/phase-1-gate.md). Phase 2 is under way: drawing tools (Week 6) and split, merge and PINs (Week 7). See the [user guide](docs/user-guide.md) for what each screen does.

| Module | State |
|---|---|
| Login and access | Sanctum cookie sign-in, 5-attempt lockout per account and address, API rate limit, session cookies HTTPS-only outside development, security headers in production. Roles and permission matrix, with pages and nav per permission. Field-app tokens. |
| Tenancy | Each request is scoped to the user's LGU in Laravel and by Postgres row-level security, with automated isolation tests and a per-LGU audit log |
| Platform admin | Filament panel at `/admin` for super admins to manage LGUs |
| Dashboard | Layout and empty states; parcel counts come with parcels (Day 73) |
| Owners and parcels (API) | Owners with fuzzy name search and duplicate warnings. Parcels with PIN (checked against the LGU's format, unique per LGU), barangay, lot/block/survey/title numbers, owner, class, shape and statuses. The database repairs invalid shapes and computes areas; mapped vs titled area is checked against the LGU's tolerance; edits use a version number so nobody overwrites someone else's changes. Filters, cursor paging, PIN lookup, and a map endpoint that returns GeoJSON built in SQL. Try them in the API docs at `/docs/api`. |
| Tax Map | Barangay boundaries; parcels loaded for the visible area only (from zoom 17), simplified for the zoom level and drawn on a canvas; colour by the LGU's own classes, assessment or tax status; details panel with tabs; edit form with an owner picker, field-level errors and a version check; base map choice. Drawing tools below. Measured with 20,000 parcels: see [docs/performance.md](docs/performance.md). |
| Search and Parcels screen | Header search by PIN, owner, lot or title number zooms to the parcel. Registry table with filters and cursor paging. |
| Change history | Each parcel's History tab: who changed what and when, from the audit log, in names rather than ids; tax status changes only for those allowed to see them |
| Old GIS app import | `php artisan parcels:import-legacy` brings in the 9,842 parcels of San Juan's earlier GIS app from its database dump: PINs padded to the format, barangays matched by name, shapes repaired, with a dry run and a report. Parcels without a class show as Not classified: see [docs/legacy-import.md](docs/legacy-import.md) |
| Drawing tools | Draw new parcels (saved as drafts in the barangay they lie in), edit shapes with corner editing, move and undo, snapping to neighbours with an adjustable distance, overlap checks that highlight overlaps and need confirming, earlier shapes kept on every change, and a distance/area measure tool (Leaflet-Geoman) |
| Split and merge | Split a parcel with one or more lines (PostGIS `ST_Split`) or merge neighbours in one barangay (`ST_Union`, closing gaps under 0.5 m), in one transaction with a version check. The new parcels are drafts without PINs; the old ones are retired, not deleted, and `parcel_lineage` links parents and children. Retired parcels are read-only and left out of the map and overlap checks. |
| PINs and sections | `PinGenerator` builds PINs from the LGU's format, LGU and barangay codes, the section and a per-section counter locked with `lockForUpdate()`, so no number is given twice (retired ones included). PIN Assignment screen: suggestions, assign one or many, typed PINs approved by an Assessor, retired PINs, sections. Tax map sections per barangay, drawn by hand or traced from parcels (`php artisan sections:trace`). `php artisan pins:learn-codes` fills the codes from existing PINs. See [docs/barangay-outlines.md](docs/barangay-outlines.md). |
| Barangay and city outlines | Provisional barangay outlines traced from the parcels (`php artisan barangays:trace-outlines`), replaced by official uploads; the city outline is the barangays merged, on its own map layer: see [docs/barangay-outlines.md](docs/barangay-outlines.md) |
| Backups | Nightly database backup to object storage, thinned out over time, with a missed-backup check and a tested restore script: see [docs/backups.md](docs/backups.md) |
| Import | Import Data screen: upload (Shapefile zip, GeoJSON, KML, GeoPackage, DXF/DWG, CSV, XLSX, ODS) → queued job on Horizon reads it with GDAL into a staging table (`parcel_import_rows`), reprojecting PRS92 / Luzon 1911 / UTM with ogr2ogr → column mapping (guessed from names) and CAD layer choice → validation report (errors, warnings, review map, CSV) → commit in one transaction, new parcels as drafts with `source_ref` `import:{id}:{row}`. The page polls the job's progress. Spreadsheets are read by GDAL too, instead of Laravel Excel. See the user guide, section 8 |
| Export | Parcels screen → Export: the filtered list as GeoJSON, zipped Shapefile, KML, CSV or Excel, written by ogr2ogr from a filtered query in a queued job (`ProcessParcelExport`), stored per LGU and downloaded through the app (the object store is not public), kept 7 days (`exports:prune`). CSV and Excel come from GDAL rather than Laravel Excel, like imports. |
| Map layers and colours | Colour by class, assessment or tax status with a counted legend; status colours per LGU (`map_colors` in the LGU config, LGU Settings → Map colours). Georeferenced scans (GeoTIFF, or image plus world file) are warped and cut into XYZ tiles with GDAL (`ScanTiler`, `gdal2tiles.py`) on the queue, stored per LGU and shown with an opacity slider. Satellite and roads overlays come from tile providers set in `backend/config/map.php` (`MAP_SATELLITE_URL`, `MAP_ROADS_URL`, attribution and max zoom); both are off until a licensed provider is configured. |
| Vector tiles | `/api/tiles/parcels/{z}/{x}/{y}.mvt` built with `ST_AsMVT` for the user's LGU (row-level security applies), cached in Redis per LGU with a version bumped on every parcel change, ETag/304, its own rate limit. The Tax Map switches to them (Leaflet.VectorGrid) below zoom 17 or when the view holds more parcels than the GeoJSON limit. If PHP becomes the bottleneck, a Martin tile server can take over the same query. |
| Low-bandwidth mode | Tax Map toggle, remembered per device: shapes simplified as for two zoom levels out, no labels, base map, scans or roads. Nginx gzips JSON, GeoJSON and vector tiles (dev and prod); Brotli would need a module the official Nginx image lacks. |
| Printing | Tax Map → Print: the view as a PDF map sheet (A3, A4, long bond, letter) at a standard scale, with title block, logo, north arrow, scale bar and legend. Parcels, barangays and sections are drawn as SVG in the local UTM zone by PostGIS (`MapSheet`), in a Blade page that Gotenberg turns into a PDF. |
| Load test | k6 in a container against a fake LGU of 100,000 parcels (`php artisan loadtest:prepare`, `loadtest/`). It led to a 24-worker PHP-FPM pool and two owner-run database functions so map, tile, overlap and search queries use their indexes despite row-level security: see [docs/performance.md](docs/performance.md) |
| Phase 2 gate | [docs/phase-2-gate.md](docs/phase-2-gate.md): what is proven, and the usability session that needs the pilot's tax mappers |
| Reports | Parcel inventory table (empty); other reports Phases 7–8 |
| LGU Settings | Profile and logo, PIN format and codes, classification codes, tax rates (config checked against `backend/resources/schemas/lgu-config.schema.json`), users and roles, barangays with boundary upload (Shapefile or GeoJSON, read by GDAL on the queue) |

### Barangay list from the PSA

Platform staff load or refresh an LGU's barangays from the PSA's PSGC publication, saved as CSV:

```bash
docker compose exec app php artisan barangays:import 1381400000 storage/app/psgc.csv --dry-run
```

It matches existing barangays by code, then by name, fills in missing codes and adds new ones. It never deletes. Leave out `--dry-run` to save.

## Deployment

CI (`.github/workflows/ci.yml`) lints and tests both apps, builds the `app` and `web` images, pushes them to GHCR on `main`, and deploys to staging over SSH once the `STAGING_HOST` variable and SSH secrets are set. Servers run [`infra/compose.prod.yaml`](infra/compose.prod.yaml) behind Caddy for HTTPS. On each server, set `BACKUP_ARCHIVE_PASSWORD` and `BACKUP_NOTIFY_EMAIL` in `.env` and run the restore test once ([docs/backups.md](docs/backups.md)).
