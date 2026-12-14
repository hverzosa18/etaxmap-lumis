# Phase 2 gate (plan Day 55)

The plan's gate for Phase 2: **the pilot's tax map imported, PINs valid and unique, and draw, split and merge working with history.** This page says what the automated checks and the data already prove, and what still needs the pilot LGU.

## Status (14 December 2026)

| Gate item | Status | How it is checked |
|---|---|---|
| Tax map imported | **Done for San Juan; needs the pilot's files** | San Juan's 9,842 parcels came from its earlier GIS app (`parcels:import-legacy`, [legacy-import.md](legacy-import.md)), all with valid shapes, in all 21 barangays. The pilot LGU's own Shapefile, CAD or Excel files go through Import Data (plan Week 8) once they arrive. |
| PINs valid | **Done (San Juan)** | All 9,831 PINs match the LGU's PIN format, and none disagrees with its barangay's code. 11 parcels have no PIN yet: PIN Assignment lists them. |
| PINs unique | **Done** | No duplicates in San Juan. The database refuses a second parcel with the same PIN in an LGU (`parcels_lgu_pin_unique`), and `PinGenerator` locks the counter so no number is given twice (`tests/Feature/Pins`). |
| Draw with history | **Done (automated)** | `tests/Feature/Parcels/DrawingTest.php`: drafts in the right barangay, overlap checks with tolerance, earlier shapes kept on every change, permissions. |
| Split and merge with history | **Done (automated)** | `tests/Feature/Parcels/SplitMergeTest.php`: splits with one or more lines, merges closing small gaps, old parcels retired with their PINs, lineage both ways, version checks, permissions. `ParcelHistoryTest.php`: who changed what, tax status hidden from those who may not see it. |
| Draw, split and merge on screen, by the pilot's mappers | **Needs people** | The usability session (Day 53): see below. Not done on San Juan's real parcels, which are kept as imported. |
| Performance at 100,000 parcels | **Done** | [performance.md](performance.md#load-test-with-100000-parcels-plan-day-52-14-december-2026): targets met up to 60 simultaneous users on a laptop. |

### Worth cleaning up in San Juan's data

**328 pairs of parcels overlap** by more than 1 m². They came that way from the old GIS app. Saving any of them again asks the mapper to confirm the overlap. A Tax Mapper should review them, barangay by barangay.

## Usability session and fixes (plan Days 53–54)

These need a pilot tax mapper for a morning, with someone writing down every stumble. Use a copy of the pilot's data, or fake parcels (`php artisan parcels:fake`), never real records you want to keep as they are.

1. Import the LGU's own tax map file (Import Data), check the report, import it.
2. Find a parcel by PIN, by owner and on the map; open each tab.
3. Draw a new parcel on an empty lot; edit a shape with snapping; measure a lot.
4. Split a parcel in two and in three; merge two neighbours; open the History tab of each, and the retired parcel.
5. Give the new parcels PINs (PIN Assignment).
6. Export the barangay to Shapefile and open it in QGIS; print the barangay at 1:2,500 on A3.
7. Turn on low-bandwidth mode and repeat steps 2 and 3.

Write each stumble down with the page, what they did and what they expected. Day 54 fixes the top ones.
