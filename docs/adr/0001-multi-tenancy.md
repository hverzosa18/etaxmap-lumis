# ADR 0001 — Multi-tenancy: shared schema with `lgu_id`

**Status:** accepted · **Date:** 2026-12-13

## Context
Every LGU's data must be invisible to every other LGU. The system will serve many LGUs, and schema migrations must run across all of them.

## Decision
- One shared PostgreSQL schema. Every tenant table has a non-null `lgu_id`.
- A `BelongsToLgu` Eloquent trait adds a global scope (filters every query) and fills `lgu_id` on create.
- Postgres row-level security is the backstop: middleware runs `SET app.lgu_id = …` at the start of each request and each queued job; the app connects as a non-owner role so RLS policies apply.
- Every API endpoint gets an automated isolation test (user in LGU A cannot read or write LGU B).

## Consequences
Simple migrations and reporting across LGUs. The session variable must be reset per request/job (risk with persistent connections or Octane); isolation tests cover queued jobs too.

## Implementation notes (2026-12-14)
- `ResolveLgu` middleware (after `auth:sanctum`) fills the scoped `CurrentLgu` singleton, sets the spatie team, and runs `SET ROLE etaxmap_app` with `app.lgu_id` (and `app.rls_bypass = on` for super admins). It resets both when the request ends.
- `etaxmap_app` is a NOLOGIN, non-superuser, non-BYPASSRLS role. The app keeps connecting as the owner and switches with `SET ROLE` per request, so migrations, seeders, Horizon and the Filament panel run as the owner, which RLS does not restrict. This keeps everything on one connection, so tests and transactions behave normally.
- Policies are created with `App\Support\Tenancy\RowLevelSecurity::enable($table)`. These tables have it so far: `lgus` (on `id`), `barangays`, `users`, `audits`, `boundary_imports`, `boundary_import_features`, `owners` and `parcels`. `audits` is also append-only for the app role.
- `tests/Feature/Tenancy/IsolationTest.php` fails if:
  - an API route lacks `auth:sanctum` or `ResolveLgu`;
  - a table with `lgu_id` lacks RLS (the spatie role tables are exempt, with reasons);
  - any list route returns another LGU's data;
  - any route with an id in its path (`/barangays/{barangay}` and so on) reads or changes another LGU's record. `ResolveLgu` runs before route-model binding, so such records are simply not found (404).
- Queued jobs: a job that works on one LGU's data takes the LGU id and uses the `App\Jobs\Middleware\ActAsLgu` job middleware, which does what `ResolveLgu` does for a request and restores the previous state afterwards. `ProcessBoundaryImport` is the first such job.
