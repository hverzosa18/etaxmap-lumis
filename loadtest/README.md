# Load test (plan Day 52)

[k6](https://k6.io) simulates tax mappers using the map and parcel API against the development stack: open the map (vector tiles at zoom 14), zoom in to street level (GeoJSON parcels at zoom 17 and 18), open a parcel, search by PIN or owner name, with pauses between steps. Results and what was changed because of them: [docs/performance.md](../docs/performance.md).

It runs against a **fake LGU of its own** ("Load Test City (fake data)", PSGC 9999900000), so real LGUs' data is never touched.

## Run it

From the repository root, with the stack up (`docker compose up -d`):

```bash
# 1. Fake LGU, 100,000 fake parcels, 100 fake Tax Mappers with API tokens (about 40 s)
docker compose exec app php artisan loadtest:prepare

# 2. The test: ramps up to 100 simultaneous users over 4.5 minutes
docker compose --profile loadtest run --rm k6 run /scripts/map.js

#    or another peak, e.g. 30 users
docker compose --profile loadtest run --rm -e PEAK_VUS=30 k6 run /scripts/map.js

# 3. Remove the fake LGU, its parcels, users and tokens
docker compose exec app php artisan loadtest:prepare --remove
```

Options of `loadtest:prepare`: `--count=` parcels (up to 100,000), `--users=` users and tokens (one per simulated user, since the API rate limit is per user).

The tokens and the test area are written to `backend/storage/app/private/loadtest/` (git-ignored), read by the k6 container and never printed. They reach only the fake LGU and expire after two days. The command refuses to run in production.

## Reading the result

k6 prints each request kind's response times (`kind:tile`, `kind:map`, `kind:detail`, `kind:search`) and checks them against the thresholds in `map.js`: 95% of street-level views under 1 s, tiles and searches under 0.5 s, parcel details under 0.3 s, and under 1% errors.

On a development machine the whole stack, k6 included, shares one computer, so the numbers are worse than a server's; compare runs on the same machine.
