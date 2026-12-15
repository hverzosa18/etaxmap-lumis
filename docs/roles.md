# Roles and what they can do

The role review of plan Day 74 (December 2026), after Weeks 1-14. Each user holds one role in their
LGU (ADR 0003). The server checks every request against the table below; the screens hide what a
role cannot do. The platform super admin is not a role and passes every check.

The table is printed by `php artisan roles:matrix` from `App\Enums\Permission::matrix()`; run it
again and paste the result here whenever the matrix changes. LGU Settings → Users & roles shows
the same table to System Admins.

## Who each role is for

| Role | For |
|---|---|
| System Admin | Sets up the LGU: settings, users, barangays, imports, integrations. Does not edit parcels. |
| Assessor | Head of the assessment office: everything about parcels; approves PIN requests and FAAS. |
| Appraiser | Values property: buildings, machinery, documents and FAAS; does not change parcel details. |
| Tax Mapper | Keeps the tax map: draws parcels, assigns PINs, imports maps, records what is on parcels. |
| Encoder | Enters records: parcel details, owners, buildings, machinery, businesses, documents. |
| Treasurer | Treasury office: sees parcels, tax payment status and reports. |
| Viewer | Read-only: other offices (planning, engineering, the BPLO) and auditors. |
| Field Staff | Field inspectors using the field app; sees parcels. |

## The matrix

| Can … | System Admin | Assessor | Appraiser | Tax Mapper | Encoder | Treasurer | Viewer | Field Staff |
|---|:-:|:-:|:-:|:-:|:-:|:-:|:-:|:-:|
| Change LGU settings and integration keys | ✓ |  |  |  |  |  |  |  |
| Add users, set their roles and passwords | ✓ |  |  |  |  |  |  |  |
| Read the audit log and recent activity | ✓ | ✓ |  |  |  |  |  |  |
| See barangays | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ |
| Add barangays and their outlines | ✓ |  |  |  |  |  |  |  |
| See parcels, owners, buildings, machinery, businesses and documents | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ |
| Change parcel details and owners |  | ✓ |  | ✓ | ✓ |  |  |  |
| Draw, split and merge parcels; sections |  | ✓ |  | ✓ |  |  |  |  |
| Import tax maps and data; map scans | ✓ |  |  | ✓ |  |  |  |  |
| Assign PINs |  | ✓ |  | ✓ |  |  |  |  |
| Approve PIN requests |  | ✓ |  |  |  |  |  |  |
| Retire and restore a parcel on its own |  | ✓ |  |  |  |  |  |  |
| Record buildings and their photos |  | ✓ | ✓ | ✓ | ✓ |  |  |  |
| Record and import machinery |  | ✓ | ✓ | ✓ | ✓ |  |  |  |
| Record, link and import businesses |  | ✓ |  | ✓ | ✓ |  |  |  |
| Add and remove parcel documents |  | ✓ | ✓ | ✓ | ✓ |  |  |  |
| Prepare FAAS (Phase 5) |  | ✓ | ✓ |  |  |  |  |  |
| Approve FAAS (Phase 5) |  | ✓ |  |  |  |  |  |  |
| See tax payment status |  | ✓ |  |  |  | ✓ |  |  |
| See reports and export the inventory | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ |  |
| Collect data in the field app (Phase 6) |  |  |  | ✓ |  |  |  | ✓ |

## What the review checked

- **Every API route has a check.** `IsolationTest` signs in as another LGU's System Admin and
  calls every route with a record id: none answers with another LGU's data. Each feature's tests
  call its routes with a role that may not use them and expect 403.
- **Least privilege for the System Admin.** It sets the LGU up but edits no parcel, owner,
  building, machine, business or document, so a shared admin account cannot change the registry.
  It can see reports, and run imports (setting up the LGU often starts with one).
- **Tax status is for the Assessor and the Treasurer only.** Other roles never receive it: the
  parcel API, history, exports, map tiles, map colours and printed maps leave it out for them.
- **Who changed what** (the audit log and the dashboard's recent activity) is for the System
  Admin and the Assessor.
- **Integration keys** (LGU Settings → Integrations) are made by a System Admin, can send
  businesses and do nothing else, and stop working when that admin loses the role.
- **New in Week 14:** documents (Assessor, Appraiser, Tax Mapper, Encoder) and the inventory
  export (everyone who sees reports). Field Staff see no reports: the field app has none.

## Open questions for the pilot LGU

- Should Encoders also draw parcels in some offices (today only Tax Mappers and the Assessor)?
- Should the Appraiser edit businesses (gross sales matter for some valuations)?
- Should exporting the parcel list (Parcels → Export, with owners) be limited? Today every role
  that sees parcels can export it, Viewers and Field Staff included; tax status is left out unless
  the role may see it.
