#!/usr/bin/env bash
# Restore test (plan Day 28): proves last night's backup can actually be restored.
#
# Downloads the newest backup from object storage, restores it into a throwaway PostGIS
# container, and compares it with the live database. Nothing live is touched; the throwaway
# container is removed at the end.
#
#   infra/scripts/test-restore.sh                 # newest existing backup
#   infra/scripts/test-restore.sh --backup-first  # make a backup now, then restore it
#
# Run from anywhere on the machine that runs Docker Compose (development or the server).
# Production: COMPOSE="docker compose -f compose.prod.yaml" infra/scripts/test-restore.sh
set -euo pipefail
cd "$(dirname "$0")/../.."

COMPOSE=${COMPOSE:-docker compose}
IMAGE=${RESTORE_IMAGE:-postgis/postgis:16-3.4}
NAME=etaxmap-restore-test
TABLES="lgus users barangays boundary_imports owners parcels audits"
tmp=$(mktemp -d)
cleanup() { docker rm -f "$NAME" >/dev/null 2>&1 || true; rm -rf "$tmp"; }
trap cleanup EXIT

live_sql() { $COMPOSE exec -T db sh -c "psql -U \"\$POSTGRES_USER\" -d \"\$POSTGRES_DB\" -tAc \"$1\""; }
restored_sql() { docker exec "$NAME" psql -U postgres -d restored -tAc "$1"; }

if [[ "${1:-}" == "--backup-first" ]]; then
  echo "== Making a backup now"
  $COMPOSE exec -T app php artisan backup:run --only-db --no-interaction | tail -n 3
fi

echo "== 1. Fetching the newest backup"
out=$($COMPOSE exec -T app php artisan backups:download-latest)
echo "$out" | head -n -1 | sed 's/^/   /'
dump=$(echo "$out" | tail -n 1 | tr -d '\r')
$COMPOSE cp "app:/var/www/html/$dump" "$tmp/dump.sql.gz" >/dev/null
$COMPOSE exec -T app rm -rf storage/app/restore
echo "   $(du -h "$tmp/dump.sql.gz" | cut -f1) compressed"

echo "== 2. Starting a throwaway PostGIS container ($IMAGE)"
docker rm -f "$NAME" >/dev/null 2>&1 || true
docker run -d --name "$NAME" -e POSTGRES_PASSWORD=restore-test "$IMAGE" >/dev/null
# The image starts PostgreSQL once to run its set-up scripts, then restarts it.
for _ in $(seq 1 90); do
  if docker logs "$NAME" 2>&1 | grep -q "PostgreSQL init process complete" && docker exec "$NAME" pg_isready -U postgres -q; then break; fi
  sleep 1
done
docker exec "$NAME" createdb -U postgres -T template0 restored

echo "== 3. Restoring"
# The dump names the owner and app roles (OWNER TO / GRANT ... TO); create them first.
roles=$(gunzip -c "$tmp/dump.sql.gz" | grep -oE '(OWNER TO|^GRANT .* TO) [a-z_][a-z0-9_]*' | awk '{print $NF}' | sort -u | grep -vxE 'postgres|public' || true)
for role in $roles; do docker exec "$NAME" psql -U postgres -qc "CREATE ROLE $role NOLOGIN"; done
started=$(date +%s)
# pg_dump 16.10+ wraps the dump in \restrict / \unrestrict, which older psql (as in the PostGIS
# image) does not know. They guard against a tampered dump; this one comes from our own bucket.
gunzip -c "$tmp/dump.sql.gz" | sed -E '/^\\(un)?restrict /d' \
  | docker exec -i "$NAME" psql -q -v ON_ERROR_STOP=1 -U postgres -d restored >/dev/null
echo "   restored in $(( $(date +%s) - started )) s (roles: ${roles//$'\n'/, })"

echo "== 4. Comparing with the live database"
failed=0
printf '   %-26s %10s %10s\n' table live restored
for t in $TABLES; do
  live=$(live_sql "select count(*) from $t" | tr -d '\r')
  restored=$(restored_sql "select count(*) from $t")
  mark=""; if [[ "$live" != "$restored" ]]; then mark="  <- differs"; fi
  if [[ "$live" -gt 0 && "$restored" -eq 0 ]]; then failed=1; fi
  printf '   %-26s %10s %10s%s\n' "$t" "$live" "$restored" "$mark"
done
echo "   (Rows added since the backup was made show as differences; an empty table is a failure.)"

# The shapes came back as PostGIS geometry, and areas still match them.
bad=$(restored_sql "select count(*) from parcels where geom is not null and (not ST_IsValid(geom) or abs(ST_Area(geom::geography) - area_sqm) > 0.01)")
rls=$(restored_sql "select count(*) from pg_class where relrowsecurity and relname in ('parcels','owners','users','barangays','audits')")
echo "   parcels whose shape or area did not survive: $bad"
echo "   tables with row-level security switched on: $rls of 5"
if [[ "$bad" != "0" || "$rls" != "5" ]]; then failed=1; fi

if [[ $failed -ne 0 ]]; then echo "== RESTORE TEST FAILED"; exit 1; fi
echo "== Restore test passed. The throwaway container is removed."
