# Barangay and city outlines

The Tax Map has two boundary layers:

- **Barangay boundary** (dashed red): one outline per barangay.
- **City boundary** (solid dark): the barangay outlines merged into one shape, worked out on
  request. It is not stored, so it changes as soon as a barangay outline changes.

A barangay outline comes from one of two places. `barangays.boundary_source` records which.

| Source | How | Shown as |
|---|---|---|
| `uploaded` | The official boundary file (Shapefile or GeoJSON), uploaded under **LGU Settings → Barangays → Upload boundaries** | Uploaded |
| `traced` | `php artisan barangays:trace-outlines`, which draws outlines from the parcels | Traced (provisional), plus a note under the map's layer list |

An upload always replaces a traced outline. Tracing never replaces an uploaded one.

## Tracing outlines from parcels

```
docker compose exec app php artisan barangays:trace-outlines --dry-run
docker compose exec app php artisan barangays:trace-outlines
```

| Option | |
|---|---|
| `--lgu=1381400000` | PSGC code of the LGU (San Juan by default) |
| `--replace` | Trace again barangays that already have a traced outline, e.g. after importing more parcels |
| `--dry-run` | Report what would be traced; change nothing |

How it works (`app/Domain/Gis/BarangayOutlineTracer.php`):

1. **The city's edge.** All parcels are merged. Gaps up to 50 m wide (streets) are closed and
   holes inside the city are filled.
2. **Split between barangays.** Each spot inside the city goes to the barangay of the nearest
   parcel edge, using points every 4 m along parcel edges and a Voronoi split. Neighbouring
   barangays therefore share one line, usually down the middle of the street between them.
3. **Smoothing.** Each shared line is smoothed by up to 10 m between the points where
   barangays meet. The outlines are then rebuilt from the smoothed lines, so neighbours keep
   exactly the same edge.
4. **Clean-up.** Each piece cut off from the rest of its barangay goes to the neighbour it shares
   the longest border with, so every barangay is one piece. Holes under 100 m² (rounding
   slivers) are filled.

The work is done in UTM zone 51N (metres); outlines are stored in WGS 84. Each traced barangay
gets a `boundary_updated` audit entry.

### San Juan, 14 December 2026

The 9,842 imported parcels gave 21 outlines, one piece each, in about 15 s:

- No overlaps and no gaps between barangays.
- The city covers 566 ha. San Juan's official land area is about 595 ha; the difference is
  mostly the roads and river banks along the city's edge, which have no parcels.
- 14 parcels lie outside their own barangay's outline. In the old data they were coded to one
  barangay but drawn inside another; check their barangay on the Tax Map.

**Limits.** A traced line follows the parcels, not the legal description. It is off wherever a
boundary runs through the middle of a block, or wherever the edge of the city has no parcels
(EDSA, the San Juan River). Use traced outlines to find your way and to check parcels, not as
legal boundaries.

## Replacing them with the official boundaries

1. Get the barangay boundary file. Ask the City Planning and Development Office or the
   Assessor's GIS provider first, as they usually have it. Otherwise, the PSA and NAMRIA
   publish administrative boundaries, including the Philippines boundaries dataset (COD-AB) on
   HDX, which has barangay level.
2. Under **LGU Settings → Barangays → Upload boundaries**, upload the zipped Shapefile or
   GeoJSON. Check the matches and save (see the user guide).
3. Uploaded barangays show as **Uploaded**. The **City boundary** stops being provisional once
   every barangay has an uploaded outline.

## Tax map sections and PIN codes (plan Week 7)

PINs need two things the old GIS app did not store: each barangay's PIN codes and the outline of each tax map section. Both can be filled from the imported parcels.

```bash
# Codes from existing PINs: a value every barangay shares becomes the LGU's code, the rest each barangay's own
docker compose exec app php artisan pins:learn-codes --dry-run
docker compose exec app php artisan pins:learn-codes

# Sections named by the parcels' section numbers, with outlines traced from the parcels
docker compose exec app php artisan sections:trace --dry-run
docker compose exec app php artisan sections:trace
```

Both take `--lgu=` (the LGU's PSGC code; San Juan, 1381400000, by default) and `--replace`.

- `pins:learn-codes` takes the most common value of each fixed PIN segment per barangay. Without `--replace` it fills only missing codes. For San Juan it gives city code 116 for the whole LGU, and the district (01/02) and barangay code for each barangay. San Juan's second segment is labelled *municipality* in the PIN format but holds the district.
- `sections:trace` adds a section for every barangay and section number found among active parcels, then traces the outlines that are missing, splitting each barangay between its sections (Voronoi cells of points along the parcel edges, clipped to the barangay and simplified by 2 m). Outlines drawn by hand are never changed; `--replace` redraws traced ones. A section whose parcels lie outside the barangay outline is left without one, and listed.
- On the San Juan data: 168 sections, 167 outlines (566 ha, the same as the barangays). Little Baguio section 10 has none: its one parcel lies outside the barangay outline.

Staff can also run the trace from **PIN Assignment → Sections → Trace from parcels**, and correct any outline there.
