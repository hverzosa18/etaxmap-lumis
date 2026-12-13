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
