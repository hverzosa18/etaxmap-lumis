# Barangay and city outlines

The Tax Map has two boundary layers:

- **Barangay boundary** (dashed red): one outline per barangay.
- **City boundary** (solid dark): the barangay outlines merged into one shape, worked out on
  request. It is not stored, so it changes as soon as a barangay outline changes.

A barangay outline comes from one of three places. `barangays.boundary_source` records which.

| Source | How | Shown as |
|---|---|---|
| `uploaded` | The official boundary file (Shapefile or GeoJSON), uploaded under **LGU Settings → Barangays → Upload boundaries** | Uploaded |
| `traced` | `php artisan barangays:trace-outlines`, which draws outlines from the parcels | Traced (provisional), plus a note under the map's layer list |
| `drawn` | Edited on the Tax Map by a System Admin (see below) | Edited on map |

An upload replaces any outline. Tracing replaces only traced outlines (with `--replace`), never
an uploaded or edited one. Every outline that is replaced, by an edit or by an upload, is kept
in `barangay_boundary_versions` with who replaced it, how and why.

## Editing an outline on the map

For a small correction (one corner, a shared edge along a creek), a System Admin can edit the
outline on the Tax Map instead of uploading a file:

1. In **LGU Settings → Barangays**, select **Edit outline** (or **Draw outline** for a barangay
   without one). The Tax Map opens with the outline ready to edit.
2. Drag a corner to move it, drag a midpoint to add one, right-click a corner to remove it.
   Ctrl+Z undoes. Corners snap to parcels and to the neighbouring barangays' outlines, so a
   shared edge can be followed exactly. **Simplify corners** removes the corners within the
   chosen distance (0.25 to 5 m) of the outline in one step, keeping those on a neighbour's
   edge; the same button is in the parcel and section editors.
3. Type the reason for the change, e.g. the survey or agreement it follows, and select
   **Save outline**.
4. If the new outline overlaps a neighbouring barangay (by more than 1 m²) or leaves some of
   the barangay's parcels outside, nothing is saved yet: the overlap is shown in red with the
   number of parcels left outside. Adjust the outline, or select **Save anyway**.

The barangay layer and the city outline follow at once, and so do the barangay's sections:
whenever a barangay outline changes (edited, uploaded or traced again), its traced sections are
traced again inside the new outline. Sections drawn by hand are left as drawn; check them on the
Sections layer. The change is in the audit log
(`boundary_updated`, with the reason). **Earlier outlines** in the same card lists the outlines
it replaced: **Show** draws one on the map, **Bring back** loads it into the editor to save
again. Only System Admins can edit outlines (`barangays.manage`); others can view them.

A barangay boundary is a legal limit. Edit an official (uploaded) outline only to match a
corrected official boundary or a settled boundary agreement; for wholesale changes, upload the
official file instead.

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
   no barangay has a traced outline left (uploaded or edited ones both count).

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
