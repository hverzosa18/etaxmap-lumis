# Phase 1 gate (plan Day 30)

The plan's gate for Phase 1: **two LGUs configured on staging, isolation tests green, and parcel view, search and edit working on the map.** This page says which parts the automated checks already prove, and which still need a person or a server.

## Status (14 December 2026)

| Gate item | Status | How it is checked |
|---|---|---|
| Isolation tests green | **Done** | `tests/Feature/Tenancy`. Every API route is called with another LGU's ids, and lists are searched for its names and PINs. Row-level security is checked in the database itself. Runs on every push (CI). |
| Parcel view, search, edit (API) | **Done** | `tests/Feature/Parcels`: permissions by role, PIN rules, version conflicts, change history, tax status privacy, map loading, query counts. |
| Parcel view, search, edit (on screen) | **Needs people** | The bug bash below, in a browser, for each role. |
| Two LGUs configured on staging | **Needs a server** | There is no staging server yet. See "Getting staging up" below. |
| Backups restore | **Done in development; needs the server** | `infra/scripts/test-restore.sh` passed in development. Run it once on staging. |
| Performance (20,000 parcels, slow 3G) | **Done** | [performance.md](performance.md) |

## Getting staging up

1. A VPS with Docker. Point a domain at it (e.g. `staging.etaxmap.<lgu>.gov.ph`).
2. In GitHub, set the variable `STAGING_HOST` and the secrets `STAGING_USER` and `STAGING_SSH_KEY`. CI deploys to staging from `main` (`.github/workflows/ci.yml`), so this branch has to be merged into `main` first.
3. On the server, in `/opt/etaxmap`: copy `infra/compose.prod.yaml` and a filled-in `.env`. Set `APP_ENV=staging`, `APP_DOMAIN`, strong database and storage passwords, `BACKUP_ARCHIVE_PASSWORD` (keep a copy off the server) and `BACKUP_NOTIFY_EMAIL`.
4. `php artisan migrate --force`, then create the super admin.
5. As super admin, at `/admin`, create **two LGUs**, e.g. the pilot LGU and San Juan City as the second. Give each a System Admin.
6. Each System Admin sets the PIN format, classifications and tax rates, uploads barangay boundaries, and adds users for each role.
7. Run `infra/scripts/test-restore.sh` on the server.

## Bug bash (plan Day 29)

One person per role, each with their own account, in a normal browser. Use fake parcels for testing (`php artisan parcels:fake`; not on a server that holds real data). Write down anything wrong, with the page, what you did, and what you expected.

**Everyone**
- Sign in, sign out. Five wrong passwords lock the account for 5 minutes; a colleague on another network can still sign in.
- Header search: a full PIN with and without dashes, part of an owner's name with a typo, a lot number, a title number.
- Tax Map: zoom out (barangays only, "Zoom in to see parcels"), zoom in (parcels appear), pan, select a parcel, each tab, **Colour by**, base map, low-bandwidth mode.
- Parcels: each filter, **Show 50 more**, open a row on the map.
- Leave the app open past the session lifetime and click something: you return to sign-in, then to the same page.

**Viewer:** no **Edit parcel** button; no tax status anywhere (list, panel, map colours, history).

**Encoder:** edit details; the PIN field is locked; add a new owner; a mismatch with the titled area shows **Check area**; the History tab shows your change with your name.

**Tax Mapper and Assessor:** change a PIN (bad format and duplicates are refused under the field); set the assessment status (Assessed cannot be chosen).

**Two people at once:** both open the same parcel and edit it; the second to save gets **Load their version**, not a silent overwrite.

**Assessor and Treasurer:** tax status visible in the panel, list, map colours and history.

**System Admin:** LGU settings pages, a 422 on the add-user form shows under the field, deactivating a user signs them out.

**Two LGUs (staging):** sign in to each LGU in turn and confirm nothing of the other appears in search, lists, the map or history.

## After the gate

Phase 2 (Days 31–55): drawing, editing, splitting and merging parcels, PIN assignment, and importing the LGU's existing tax map.
