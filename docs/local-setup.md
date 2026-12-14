# Local development setup

Everything runs in Docker: PHP, Composer, Node, PostgreSQL/PostGIS, Redis, object storage and GDAL. On your own machine you only need Docker Desktop, git and a terminal.

On **Windows**, the project must live **inside WSL2 (Ubuntu)**, not on `C:\`. Docker reads files on `C:\` through a slow share: Laravel takes about 8 seconds to start from `C:\` and about 0.3 seconds from Ubuntu, so every request and sign-in is many times slower. macOS and Linux users can skip the Windows-only steps.

## Which terminal?

Every command below is marked with where it runs. On Windows you will use two kinds of terminal, and their commands do not mix:

| Terminal | How you know | Paths look like |
|---|---|---|
| **PowerShell** (Windows) | Prompt starts with `PS C:\...>` | `C:\Users\...`, or `\\wsl.localhost\Ubuntu\home\<you>\...` for files inside Ubuntu |
| **Ubuntu** (WSL) | Prompt looks like `you@PC:~/etaxmap-lumis$` | `~/etaxmap-lumis`, or `/mnt/c/Users/...` for files on `C:\` |

To open an Ubuntu terminal from PowerShell:

```powershell
wsl -d Ubuntu
```

To run one Ubuntu command without leaving PowerShell, put `wsl -d Ubuntu --cd ~/etaxmap-lumis` in front of it, for example `wsl -d Ubuntu --cd ~/etaxmap-lumis docker compose ps`.

If you see `Sudo is disabled on this machine` or a path like `C:\mnt\c\...`, you typed an Ubuntu command into PowerShell.

## 1. One-time machine setup (Windows)

1. Install **Docker Desktop** and **Git for Windows**.
2. Install Ubuntu on WSL2 if it is not there yet, then restart Windows when asked. **PowerShell:**
   ```powershell
   wsl --install -d Ubuntu
   ```
   The first time Ubuntu opens, it asks you to create a Linux username and password. They are separate from your Windows account.
3. Docker Desktop → **Settings → Resources → WSL integration** → turn on **Ubuntu** → **Apply & restart**.
4. Let your Ubuntu user use Docker, then restart Ubuntu. **PowerShell** (replace `your-linux-user`):
   ```powershell
   wsl -d Ubuntu -u root usermod -aG docker your-linux-user
   ```
   ```powershell
   wsl --shutdown
   ```
   Check it in **Ubuntu**: `docker ps` should print a header line, not `permission denied`.
5. Set up git inside Ubuntu. It has its own settings, separate from Windows. These lines reuse your Windows GitHub sign-in and email. **Ubuntu:**
   ```bash
   git config --global user.name "your-github-username"
   git config --global user.email "$(git.exe config --global user.email | tr -d '\r')"
   git config --global credential.helper "/mnt/c/Program\ Files/Git/mingw64/bin/git-credential-manager.exe"
   ```
   GitHub does not accept account passwords for git. If a sign-in window appears the first time you fetch or push, sign in there.

## 2. Get the code

**Ubuntu:**

```bash
git clone https://github.com/hverzosa18/etaxmap-lumis.git ~/etaxmap-lumis
cd ~/etaxmap-lumis
```

## 3. First run

All in **Ubuntu**, from `~/etaxmap-lumis`.

1. Create your environment file:
   ```bash
   cp backend/.env.example backend/.env
   ```
   Optionally set `SEED_SUPER_ADMIN_PASSWORD` and `SEED_SANJUAN_ADMIN_PASSWORD` in `backend/.env` now. If you leave them empty, step 4 prints a random password for each account, once. Git ignores this file; never commit it.
2. Build and start the stack. The first start installs the PHP packages, which takes a few minutes:
   ```bash
   docker compose up -d --build
   docker compose logs -f app
   ```
   Press Ctrl+C when the log shows `ready to handle connections`.
3. Create the app key and the database tables:
   ```bash
   docker compose exec app php artisan key:generate
   docker compose exec app php artisan migrate
   ```
4. Add the starting data: roles, the City of San Juan with its 21 barangays, and the two sign-in accounts:
   ```bash
   docker compose exec app php artisan db:seed
   ```
5. Open http://localhost:5173 and sign in as `superadmin` or `sanjuan.admin`.

If you already have a `backend/.env` from an older copy of the project (for example on `C:\`), copy it instead of step 1 and skip `key:generate`. **PowerShell:**

```powershell
Copy-Item "C:\path\to\old\etaxmap-lumis\backend\.env" \\wsl.localhost\Ubuntu\home\your-linux-user\etaxmap-lumis\backend\.env
```

Your database survives moving the project folder: Docker keeps the data in volumes named after the project (`etaxmap_pgdata` and so on), not after the folder.

## 4. Every day

All in **Ubuntu**, from `~/etaxmap-lumis`.

| What | Command |
|---|---|
| Start everything | `docker compose up -d` |
| Stop everything (data is kept) | `docker compose down` |
| What is running | `docker compose ps` |
| Follow the logs | `docker compose logs -f app` (or `web`, `queue`, `vite`, `db`) |
| Apply new migrations after a pull | `docker compose exec app php artisan migrate` |
| Install new PHP packages after a pull | `docker compose exec app composer install` |
| Rebuild the PHP image after `infra/php/Dockerfile` changes in a pull | `docker compose build app && docker compose up -d` |
| Start over with a clean database | `docker compose exec app php artisan migrate:fresh --seed` |
| Add 2,000 fake parcels for testing (San Juan) | `docker compose exec app php artisan parcels:fake` (`--count=20000` for more, `--remove` to delete them) |
| Import the old GIS app's parcels (dump in `backend/storage/app/imports/`) | `docker compose exec app php artisan parcels:import-legacy storage/app/imports/gis-app-backup.sql --dry-run`, then without `--dry-run`: see [legacy-import.md](legacy-import.md) |
| Trace barangay outlines from parcels (provisional) | `docker compose exec app php artisan barangays:trace-outlines --dry-run`, then without `--dry-run`; `--replace` to trace again: see [barangay-outlines.md](barangay-outlines.md) |
| Make a database backup now | `docker compose exec app php artisan backup:run --only-db` |
| Check a backup restores (throwaway container) | `infra/scripts/test-restore.sh --backup-first` (in Ubuntu, from the project folder) |
| Run the 20,000-parcel performance check | `docker compose exec -e PERF=1 app ./vendor/bin/pest tests/Feature/Parcels/PerformanceTest.php` |
| Pick up changes to queued job code | `docker compose restart queue` |
| A shell inside the PHP container | `docker compose exec app bash` |
| The database prompt | `docker compose exec db psql -U etaxmap etaxmap` |

Never run `docker compose down -v`: `-v` deletes the database and uploaded files.

The Vite dev server reloads the web app when you save a file. PHP changes apply on the next request. The queue worker (Horizon) keeps old code in memory, so restart it after changing jobs.

### Addresses

| URL | What |
|---|---|
| http://localhost:5173 | The web app |
| http://localhost:8088/admin | Platform admin panel (super admins) |
| http://localhost:8088/api/health | API health check |
| http://localhost:8088/docs/api | API documentation |
| http://localhost:8088/horizon | Queue dashboard |
| http://localhost:8025 | Outgoing mail (Mailpit) |
| `localhost:5433` | PostgreSQL, user and password `etaxmap` |

Ports can be changed in a `.env` file in the project root: `FORWARD_DB_PORT`, `FORWARD_WEB_PORT`, `FORWARD_VITE_PORT`, `FORWARD_STORAGE_PORT`, `FORWARD_MAIL_PORT`.

## 5. Tests and checks

All in **Ubuntu**, from `~/etaxmap-lumis`. CI runs the same checks on every push.

| Check | Command |
|---|---|
| Backend tests (Pest) | `docker compose exec app ./vendor/bin/pest` |
| Frontend tests (Vitest) | `docker compose exec vite npx vitest run` |
| PHP code style (fix) | `docker compose exec app ./vendor/bin/pint` |
| PHP static analysis (Larastan) | `docker compose exec app ./vendor/bin/phpstan analyse --memory-limit=1G` |
| Frontend lint | `docker compose exec vite npm run lint:check` |
| Frontend type-check | `docker compose exec vite npm run type-check` |

Backend tests use their own database (`etaxmap_test`), so they never touch your dev data.

With `make` installed, `make test` and `make lint` run all of these. To install it, in **PowerShell:** `wsl -d Ubuntu -u root apt-get install -y make`.

## 6. Editing the code

- **VS Code:** install the **WSL** extension, then run `code .` in **Ubuntu** from `~/etaxmap-lumis`. VS Code then runs inside Ubuntu at full speed.
- **Claude Code:** run `claude` in **Ubuntu** from `~/etaxmap-lumis`.
- **Windows Explorer:** the project is at `\\wsl.localhost\Ubuntu\home\your-linux-user\etaxmap-lumis`. Fine for opening files. Avoid running git or builds from Windows on this path: it is slow, and Windows git reports "dubious ownership".

## 7. When something goes wrong

| You see | Cause and fix |
|---|---|
| Every request or sign-in takes seconds | The stack runs from a folder on `C:\`. Run `docker compose down` there, then start it from `~/etaxmap-lumis` in Ubuntu. |
| `permission denied ... /var/run/docker.sock` | Your Ubuntu user can't use Docker yet. Do step 4 of the machine setup. |
| `Sudo is disabled on this machine` | An Ubuntu command was typed into PowerShell. Use the Ubuntu terminal. |
| `Cannot find path 'C:\mnt\c\...'` | Same: a `/mnt/c/...` path only works in Ubuntu. |
| `Password authentication is not supported` | GitHub needs a token or a saved sign-in. Do step 5 of the machine setup. |
| `env file ... backend/.env not found` | Create `backend/.env` (first run, step 1). |
| `port is already allocated` | Another program or a second copy of this project uses the port. Stop it, or change the port in a root `.env` (see Addresses). |
| `server version mismatch` from `pg_dump` | The PHP image is older than its Dockerfile: `docker compose build app && docker compose up -d` |
| A boundary upload stays on "Reading…" | The queue worker is down or has old code: `docker compose restart queue`, then check `docker compose logs queue`. |
| `419` or "page expired" when signing in | Old cookies. Reload http://localhost:5173 and sign in again. |
