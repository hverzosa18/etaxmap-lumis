# ADR 0003 — Authentication and roles

**Status:** accepted · **Date:** 2026-12-13

## Decision
- Laravel Sanctum. The Vue web app uses SPA cookie authentication (session + CSRF) on the same origin. The field app (PWA) and integrations use Sanctum API tokens with abilities.
- Roles with `spatie/laravel-permission` in teams mode, where the team is the LGU: System Admin, Assessor, Appraiser, Tax Mapper, Encoder, Treasurer, Viewer, Field Staff, plus a platform super-admin.
- Laravel Policies enforce the role × action matrix on every endpoint; the UI hides what the role cannot do.
- SSO (e.g. Keycloak via Socialite) only if an LGU requires it.
