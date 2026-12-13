# Backups and restoring (plan Day 28)

## What is backed up, when, where

- **The database**, every night at 02:00 Manila time, by the `scheduler` container (`routes/console.php`): `pg_dump`, gzip-compressed and zipped, in the `etaxmap-backups` bucket of the object storage (`BACKUP_BUCKET`), under `etaxmap/` with the date and time (in UTC) as the name.
- **Not the files.** Uploaded files (logos, boundary files, later photos and documents) already live in object storage, which keeps its own copies. Code is in git and the container images.
- **Encryption:** set `BACKUP_ARCHIVE_PASSWORD` in staging and production and the zip is encrypted with AES-256. **Keep that password somewhere safe outside the server** (the LGU's password manager or a sealed envelope): without it a backup cannot be restored.
- **How long they are kept** (`config/backup.php`, cleanup at 01:30): every backup for 7 days, one a day for 16 days, one a week for 8 weeks, one a month for 4 months, one a year for 2 years. If the backups pass 5 GB, the oldest go first.
- **If a night is missed:** at 07:00, `backup:monitor` checks that the newest backup is less than a day old. Failures are emailed to `BACKUP_NOTIFY_EMAIL` when it is set, and are always in the log.

Make a backup by hand: `docker compose exec app php artisan backup:run --only-db`. List them: `docker compose exec app php artisan backup:list`.

## The restore test

A backup counts only once it has been restored. `infra/scripts/test-restore.sh` restores the newest backup into a throwaway PostGIS container, never the live database. It then compares the row counts with the live database, checks every parcel shape is valid with its area unchanged, and checks row-level security is still on.

```bash
infra/scripts/test-restore.sh --backup-first      # development: make a backup, then restore it
COMPOSE="docker compose -f compose.prod.yaml" infra/scripts/test-restore.sh   # on the server
```

Run it on the server after setting up backups, and then once a month. The first run, in development on 14 December 2026, restored 2,000 parcels, 666 owners, the users and the audit log in 2 seconds. All counts matched, every shape and area survived, and row-level security was on for all 5 tables checked.

The app image carries `pg_dump` 16 from the PostgreSQL project's repository, because Debian's version (15) refuses to dump a PostgreSQL 16 database.

## Restoring for real (the database is lost or damaged)

Practise this on staging first. It replaces the database, so everything entered since the backup is lost.

1. Stop everything that writes: `docker compose -f compose.prod.yaml stop app queue scheduler web`
2. Get the newest dump: `docker compose -f compose.prod.yaml run --rm app php artisan backups:download-latest`. It prints the dump's path inside the container, under `storage/app/restore/`. Copy it out with `docker compose -f compose.prod.yaml cp`, or run the steps below from a container that has the volume.
3. Recreate the database, as the database user from `.env`:
   ```bash
   docker compose -f compose.prod.yaml exec db dropdb -U "$DB_USERNAME" "$DB_DATABASE"
   docker compose -f compose.prod.yaml exec db createdb -U "$DB_USERNAME" -T template0 "$DB_DATABASE"
   ```
4. Load the dump (the `sed` removes `\restrict` lines that an older `psql` rejects):
   ```bash
   gunzip -c postgresql-etaxmap.sql.gz | sed -E '/^\\(un)?restrict /d' \
     | docker compose -f compose.prod.yaml exec -T db psql -v ON_ERROR_STOP=1 -U "$DB_USERNAME" -d "$DB_DATABASE"
   ```
5. Start again: `docker compose -f compose.prod.yaml up -d`, then sign in and check the newest parcels you expect to see.
