# Importing parcels from the old GIS app

San Juan's earlier GIS app (Laravel, PostgreSQL 14, January 2023) kept its parcels in a table
`san_juan_maps_09_27`. `php artisan parcels:import-legacy` reads that table straight from the
app's `pg_dump` file and adds its parcels to this system. You don't need a second database.

## What the old database holds

| Table | Rows | Used |
|---|---|---|
| `san_juan_maps_09_27` | 9,842 parcels | **Yes**: the table the old app worked on |
| `san_juan_maps_09_29` | 9,824 parcels | No: an earlier GIS export of the same area (see below) |
| `property_buildings`, `property_machineries`, `property_files` | 4, 4, 2 | No: test entries for one PIN, pointing at files that are not in the dump |
| `lines` | 21 lines | No: drawing lines, not parcels |
| `users`, `personal_access_tokens`, … | | No |

Each parcel row has a shape (MultiPolygon, EPSG:3857 web mercator), the barangay name and code,
the PIN, section and parcel numbers, the district, and a map marker. There are no owners, lot or
title numbers, land classes or assessments.

**Why `09_27` and not `09_29`.** The old app added timestamps and markers to `09_27` and edited it
from November 2022 to January 2023. Of its 9,056 markers, 99% fall inside their `09_27` shape but
only 42% inside the matching `09_29` shape. In `09_29`, shapes sit about 6 m west, with areas
around 16% different. `09_29` has full-length PINs, but `09_27`'s short PINs give the same
values once they are padded.

## What the import does

| Old | New |
|---|---|
| `pin_code` `116-02-018-01-09` | `pin` `116-02-018-01-009`, padded to the LGU's PIN format. PINs that cannot fit are dropped, with a remark. |
| `brgy_name` | `barangay_id`, matched by name. Accents, case, hyphens and "Sta"/"St" are ignored, so "Sta Lucia" = "Santa Lucia" and "Pasadena" = "Pasadeña". The import stops if a name is unknown. |
| `geom` (EPSG:3857) | `geom` in WGS 84. The parcels trigger repairs invalid shapes and computes `area_sqm`. |
| `section_code` | `section`, taken from the PIN |
| — | `classification` empty: shown as **Not classified** (grey on the map). The old app had no land class, so a guess would put wrong tax rates on parcels. |
| — | `assessment_status` **Unassessed**, or **Draft** if the parcel has no PIN |
| `fid` | `source_ref` `gis-app:san_juan_maps_09_27:<fid>`, to trace each parcel back to its old row |

**PINs used twice.** 11 PINs belong to two different shapes in the old data. The most recently
edited shape keeps the PIN. The other is imported as a draft without a PIN, with a remark naming
the old PIN and the old row that kept it. Exact copies (same PIN, same shape) are skipped. PINs
already used by other parcels in this system are not reused; those parcels also get a remark.

Everything runs in one transaction: either all of it is saved or none of it.

## Running it

Copy the dump into `backend/storage/app/imports/`. That folder is ignored by git, so the dump
is never committed. Then:

```
docker compose exec app php artisan parcels:import-legacy storage/app/imports/gis-app-backup.sql --dry-run
docker compose exec app php artisan parcels:import-legacy storage/app/imports/gis-app-backup.sql
```

The dry run does everything and then undoes it, so its report shows exactly what would happen.

| Option | Default | |
|---|---|---|
| `--table` | `san_juan_maps_09_27` | The parcel table in the dump |
| `--lgu` | `1381400000` | PSGC code of the LGU to import into (San Juan) |
| `--source-srid` | `3857` | Coordinate system of the old shapes |
| `--replace` | | Delete this table's earlier import and import it again |
| `--force` | | With `--replace`: also replace imported parcels that people have edited since (their edits are lost) |

Running the import a second time without `--replace` is refused, so nothing is doubled.

## Result in development (14 December 2026)

9,842 of 9,842 parcels were imported in 2.2 s, in 21 barangays, covering 465.5 ha.

- 9,831 have a PIN; 903 PINs were padded.
- 11 are drafts without a PIN, because they shared a PIN.
- 9 self-intersecting shapes were repaired.
- 0 were skipped.
- 328 pairs of parcels overlap by more than 1 m². They overlapped in the old data too; check them
  on the Tax Map.

Every barangay name matched, and every PIN's barangay and district digits agree with its
barangay and district columns.

## Afterwards

- **Barangay outlines.** `php artisan barangays:trace-outlines` draws provisional outlines from
  the imported parcels: see [barangay-outlines.md](barangay-outlines.md).
- **Classify parcels.** On the Parcels screen, set the class list to **Not classified**. Open
  each parcel and choose its class under **Edit parcel**.
- **Give PINs to the drafts.** Their remarks say which PIN they shared.
- **Owners, lot and title numbers** were not in the old app. They come from the Assessor's
  records (Phase 2 imports).
- **No History entry** marks the import. The import writes the rows directly, which is about 100×
  faster than saving them one at a time. `source_ref` records where each parcel came from;
  edits after the import appear in History as usual.
