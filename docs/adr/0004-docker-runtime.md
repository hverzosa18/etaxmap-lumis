# ADR 0004 — Docker for every environment

**Status:** accepted · **Date:** 2026-12-13

## Decision
- Local development, CI and servers all run the same containers. Developers install only Docker.
- One custom PHP 8.4-FPM image (with GDAL) runs the API, the Horizon queue worker and the scheduler.
- Local stack: `compose.yaml` (PostGIS, Redis, SeaweedFS, app, queue, scheduler, Nginx, Vite, Gotenberg, Mailpit).
- Servers: `infra/compose.prod.yaml` with images built in CI and pushed to GHCR, Caddy for HTTPS.
- Object storage is any S3-compatible service through Laravel's `s3` disk. Locally that is SeaweedFS: MinIO stopped publishing free Docker images in 2025.

## Consequences
One-command setup and identical behaviour across environments. Laravel Sail is not used because the image needs GDAL and PostGIS-specific tooling.
