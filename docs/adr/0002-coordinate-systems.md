# ADR 0002 — Coordinate systems

**Status:** accepted · **Date:** 2026-12-13

## Decision
- Store all geometry in WGS84 (EPSG:4326).
- Compute official areas and distances in metres in UTM zone 51N (EPSG:32651), or with `geography` casts.
- Parcel areas: a database trigger repairs each shape (`ST_MakeValid`, polygons only) and sets `parcels.area_sqm` from `ST_Area(geom::geography)` on every insert or shape change, so every writer (API, imports, scripts) gets the same area.
- Imports reproject from PRS92 (EPSG:3121–3125) and Luzon 1911 (EPSG:25391–25395) with GDAL `ogr2ogr`.
- Spatial logic lives in PostGIS SQL behind the `App\Domain\Gis` service layer, not spread across PHP.

## Consequences
One storage SRID keeps the web map and exports simple. Every area shown to users must come from the server's projected calculation; the frontend's quick area is for display only.
