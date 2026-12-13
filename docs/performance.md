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

## If it is ever too slow

The next step is vector tiles: `ST_AsMVT` on the server and a vector tile layer in Leaflet. Tiles are cached by the browser and are several times smaller than GeoJSON. This needs a Leaflet plugin and is not worth it at current sizes.
