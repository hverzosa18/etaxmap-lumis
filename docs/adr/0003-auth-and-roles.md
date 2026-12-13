# ADR 0003 — Authentication and roles

**Status:** accepted · **Date:** 2026-12-13

## Decision
- Laravel Sanctum. The Vue web app uses SPA cookie authentication (session + CSRF) on the same origin. The field app (PWA) and integrations use Sanctum API tokens with abilities.
- Roles with `spatie/laravel-permission` in teams mode, where the team is the LGU: System Admin, Assessor, Appraiser, Tax Mapper, Encoder, Treasurer, Viewer, Field Staff, plus a platform super-admin.
- Laravel Policies enforce the role × action matrix on every endpoint; the UI hides what the role cannot do.
- SSO (e.g. Keycloak via Socialite) only if an LGU requires it.

## Implementation notes (2026-12-13)
- The web app signs in with `POST /api/auth/login` (username + password), checks the session with `GET /api/auth/me`, and signs out with `POST /api/auth/logout`. It calls `GET /sanctum/csrf-cookie` first.
- Teams mode uses `lgu_id` as the team key. Roles are global rows, and a user holds one role within their LGU (`User::setLguRole`).
- The platform super admin is the `users.is_super_admin` flag rather than a role, because spatie role assignments always need a team. `Gate::before` grants that account every ability.
- Login is limited to 5 failed attempts per username and IP address, followed by a 5-minute lockout. A deactivated user's session is ended on their next request.
