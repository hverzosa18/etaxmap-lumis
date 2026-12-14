# Tax map performance (plan Day 25)

The tax map loads parcels for the visible area only (`frontend/src/composables/useViewportParcels.ts`) from `GET /api/parcels/map`, which PostgreSQL answers as one GeoJSON text built in SQL (`ParcelMapController`).

## How it was measured

`backend/tests/Feature/Parcels/PerformanceTest.php` generates 20,000 parcels (20 × 25 m lots in a street grid) and requests the views a 1600 × 900 px map would at each zoom level, including the 10% margin the map loads around the view. The view is full of parcels from edge to edge, which is the worst case: real views also contain roads, rivers and open land.

Run it with:

```bash
docker compose exec -e PERF=1 app ./vendor/bin/pest tests/Feature/Parcels/PerformanceTest.php
```

"Slow 3G" is taken as 50 KB/s (about 400 kbit/s, the browser's Slow 3G preset). Sizes are gzipped, as Nginx sends them in production (`infra/nginx/prod.conf`).

## Results (14 December 2026)

| Zoom | Parcels | Server time | Download (gzip) | Slow 3G |
|---|---|---|---|---|
| 16 (not drawn) | 10,000 (cap reached) | 122 ms | 318 KB | 6.4 s |
| 17 | 4,968 | 63 ms | 160 KB | 3.2 s |
| 18 | 1,296 | 24 ms | 50 KB | 1.0 s |
| 19 | 336 | 13 ms | 13 KB | 0.3 s |

Generating the 20,000 parcels takes about 3 seconds. A search by owner name together with a PIN lookup takes about 50 ms.

## What was changed because of it

- **Parcels are drawn from zoom 17** (`MIN_PARCEL_ZOOM`). Further out, the map shows barangay boundaries and says "Zoom in to see parcels". At zoom 16 a full view is 10,000 parcels that are too small to tell apart, and over 6 seconds on slow 3G.
- **The map loads a 10% margin** around the view (`LOAD_MARGIN`), not more, so small pans need no new request without paying for parcels that are off screen.
- **The map request carries only what drawing needs:** id, PIN, class, assessment status, and tax status for those allowed to see it. The details panel loads everything else for one parcel when it is selected. This cut the download by about 30%.
- **Shapes are simplified below zoom 19** (`ST_SimplifyPreserveTopology`, half a screen pixel) and sent with fewer decimals. Stored shapes and areas are never simplified.
- **Parcels are drawn on a canvas**, not as one SVG element each.

## N+1 queries

Instead of watching Telescope by hand, a test checks that the parcel list and the map run the same number of SQL queries for 5 parcels as for 60, so a query per row would fail the test suite.

## Load test with 100,000 parcels (plan Day 52, 14 December 2026)

[k6](https://k6.io) in a container simulated tax mappers against the development stack: each opens the map (15 vector tiles at zoom 14), zooms in to street level (zoom 17 and 18 views of a 1600 × 900 px map), opens a parcel and searches by PIN or owner name, with 1 to 5 seconds between steps. It ran against a fake LGU of 100,000 parcels and 33,000 owners, plus San Juan's 9,842 parcels in the same database. How to run it: [loadtest/README.md](../loadtest/README.md).

Everything ran on one development laptop (12 CPUs, 7.6 GB for Docker): PostgreSQL, PHP, Nginx, Redis, Gotenberg, Vite and k6 itself, with Laravel in debug mode. A server running only the app will do better.

### Results, after the changes below

| Simultaneous users | Requests/s | Street view p95 | Tile p95 | Search p95 | Parcel p95 | Errors |
|---|---|---|---|---|---|---|
| 30 | 25 | 221 ms | 132 ms | 190 ms | 125 ms | 0 |
| 60 | 48 | 352 ms | 218 ms | 314 ms | 235 ms | 0 |
| 100 | 71 | 1.14 s | 0.99 s | 1.13 s | 0.99 s | 0 |

The targets (street view under 1 s, tiles and searches under 0.5 s, a parcel under 0.3 s, for 95% of requests) hold up to 60 users. At 100 the laptop's CPUs are full (PHP about 7 of 12, PostgreSQL about 4) and everything waits in turn, but nothing fails.

### What was changed because of it

| Change | Before | After |
|---|---|---|
| **PHP-FPM pool** (`infra/php/fpm-pool.conf`): 24 workers instead of the image's 5. With 5, every request queued behind them at 50 requests/s. | 100 users: average 1.24 s, 51 requests/s | 0.50 s, 66 requests/s |
| **Spatial index under row-level security** (`app_parcel_ids_in_box`, migration `2026_12_29_000100`). PostgreSQL only runs LEAKPROOF operators before the RLS policy check, and PostGIS's `&&` is not one, so map views, tiles, prints and overlap checks read *every* parcel of the LGU and filtered them. A function running as the table owner now finds the ids with the index, for the caller's own LGU only; the rows are still read under RLS. | Zoom 14 tile 420 ms, street view 160 ms, zoom 18 view 110 ms | 160 ms, 81 ms, 18 ms |
| **Search under row-level security** (`app_parcel_ids_matching`, migration `2026_12_29_000200`), for the same reason: LIKE is not LEAKPROOF, so the PIN, lot, title and owner-name indexes were not used. | PIN search 81 ms (read all 100,000 parcels) | 1.4 ms |
| **Caches at production start** (`infra/compose.prod.yaml`): `php artisan optimize` and `filament:optimize`. | | about 5 ms less per request |

OPcache was already on; with production settings (no file checks) it saved about 1 ms per request.

### Where the time goes now, and the next steps

- A request spends about 35 ms starting Laravel (service providers, Filament and Livewire included) and 5 to 15 ms on its own queries. Laravel Octane would keep the app in memory and remove most of the 35 ms. It needs care first: Octane reuses database connections between requests, and row-level security keeps the LGU on the connection (`RowLevelSecurity::actAs`), so every request must set and reset it without fail. Worth it if a deployment needs more than about 60 simultaneous users per server.
- The API tokens used by the test write `last_used_at` on every request; web users sign in with sessions in Redis and skip that write.
- A separate database server, or a Martin tile server for tiles, are the next steps after that. PHP is not yet the bottleneck for tiles: they are cached in Redis.

## If it is ever too slow

Vector tiles (plan Day 49) already carry the overview; see the load test above for the next steps.
