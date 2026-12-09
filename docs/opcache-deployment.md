# GFS Portal: production OPcache and Laravel caches (Docker)

How PHP OPcache and Laravel's config, route and view caches are set up for the Docker stack, how a deployment keeps them correct, and how to check or undo it. PowerShell commands run in the project folder on the server.

## 1. Why

The project folder is bind-mounted from Windows into `gfs_app`. With OPcache's default timestamp validation, PHP re-checks the modification time of every PHP file it uses at most every 2 seconds, and on the Windows bind mount those checks are slow. The server benchmark showed:

| | Before | After (`opcache.validate_timestamps=0`) |
|---|---|---|
| Warm response (TTFB) | periodic ~4 s | about 60–90 ms |
| First request after 65 s idle | 4.03 s | 69 ms |

These figures come from that benchmark, which used a temporary ini override. They were not re-measured with the image built from this change.

## 2. Settings

| Setting | Production (Docker) | Where |
|---|---|---|
| `opcache.enable` | `1` | `docker/php/opcache.ini`, built into the image |
| `opcache.memory_consumption` | `256` (MB per container) | same |
| `opcache.validate_timestamps` | `0`: files are never re-checked | same, as `${PHP_OPCACHE_VALIDATE_TIMESTAMPS:-0}` |
| `PHP_OPCACHE_VALIDATE_TIMESTAMPS` | not set (default `0`) | passed by `docker-compose.yml` to `gfs_app` and `gfs_scheduler` |
| Laravel config, routes, views | cached | built by the deploy scripts |

**Development keeps automatic validation.**
- The developer PC runs its own PHP (`C:\php-8.5.2\php.ini`: `validate_timestamps=1`, every 2 s) and never reads `docker/php/opcache.ini`. Nothing changes there.
- A Docker stack used for development sets `PHP_OPCACHE_VALIDATE_TIMESTAMPS=1` in its own `.env`, then applies it with `deploy-update.ps1 -Apply -ConfigOnly` (section 6).
- The production `.env` needs no change.

## 3. What validation off means

PHP-FPM keeps serving the compiled copy of every PHP file it has already loaded until PHP-FPM restarts. It ignores changes to these files, even when they are rewritten in place:

- application code, `vendor/` and the `composer` autoload files;
- `bootstrap/cache/config.php` and `routes-v7.php` (the Laravel caches);
- compiled Blade views in `storage/framework/views`.

**Rule: every change to PHP code or to a Laravel cache needs a PHP-FPM restart afterwards.** This includes `config:cache`, `config:clear`, `route:cache`, `route:clear`, `view:cache` and `view:clear`. The restart must come **after** the files are written.

Removing a cache is not an exception:
- After `view:clear`, Blade recompiles each view to the **same** file name. OPcache keeps returning the old compiled view.
- After `config:clear` or `route:clear`, the next rebuild writes `config.php` or `routes-v7.php` at the same path again, and the running workers would ignore it.

So the scripts always restart PHP-FPM after any cache change, and nothing in this document asks you to skip that.

`.env` is not a PHP file, but while the configuration is cached its values come from `config.php`, so an `.env` edit is also a cache change (section 6).

`gfs_scheduler` starts a fresh PHP process for every `schedule:run`, so it always reads the current files. Its OPcache lives only as long as one run. It is still stopped during a deployment (section 5) so that no task runs on half-updated files.

## 4. Shared caches: gfs_app and gfs_scheduler

Both containers mount the same project folder (`.:/var/www/html`), so there is **one** set of cache files (`bootstrap/cache`, `storage/framework/views`), not one per container.

- **Built once, as the runtime user.** The deploy scripts build the caches in one throw-away `gfs_app` container as `www-data`, the user the PHP-FPM workers run as:
  ```
  docker compose run --rm --no-deps -T --user www-data gfs_app sh -c "php artisan config:cache && php artisan route:cache && php artisan view:cache"
  ```
  Files written as root could not be replaced or recompiled by the workers later. The deploy then checks that the workers can read the cache files and write the cache folders (section 7).
- **Same settings in both containers.** A cached configuration freezes the `.env` values in force when it was built. Both containers get the same environment from `docker-compose.yml`, so the frozen values are right for both.
- **Artisan only inside the containers.** Never run `php artisan config:cache` or `route:cache` on the Windows host in this folder. A cache built there holds Windows paths that do not exist in the containers.
  - `reports:cache-preflight` reports such a cache as **FAIL** ("built for another folder").
  - To repair it, run `deploy-update.ps1 -Apply -ConfigOnly`.
- **Integration stack isolated.** The integration test stack (`docker-compose.integration.yml`, project `gfs_it`) mounts the same folder. It points `APP_CONFIG_CACHE`, `APP_ROUTES_CACHE` and `APP_EVENTS_CACHE` at files that do not exist, so it never uses production's cached settings.
- **Not touched by these caches or the deployment:**
  - the Smart Report Cache, sessions, login throttle counters, the Daily Cost Alert guard and scheduler locks, which all live in the app database;
  - the `gfs_mysql_data` volume;
  - `.env`.

  Logged-in users stay logged in across a deployment, because sessions live in the database.

## 5. Deployment

```powershell
powershell -ExecutionPolicy Bypass -File scripts\deploy-update.ps1           # dry run: prints every step, changes nothing
powershell -ExecutionPolicy Bypass -File scripts\deploy-update.ps1 -Apply
```

The script works in this order. Every step checks its exit code.

1. **Checks** (nothing changed yet): Docker, the compose file, `.env` present, no uncommitted tracked files, the branch, and migrations. Pending migrations without `-ApproveMigrations` stop the deployment here.
2. **App-database backup.**
3. **Scheduler stopped.** The script waits until `gfs_scheduler` runs no task and is between seconds 3 and 45 of a minute, then runs `docker compose stop gfs_scheduler`. Only checking that it is idle would not be enough: the next minute could start a task on half-updated files.
4. **Maintenance mode on.**
   - Visitors get a 503 page that was rendered beforehand, so the old PHP-FPM workers never run a mix of old and new code.
   - The script keeps a random one-time bypass secret for its own checks. It is never printed.
5. **Code update** (fast-forward only), `composer install` if `composer.lock` changed, and the asset build.
6. **PHP image check.** The image is rebuilt when `docker/` or `composer.lock` changed (or with `-Rebuild`) and tested with `php-fpm -t`. Then a throw-away container of the image must show:
   - `/usr/local/etc/php/conf.d/opcache.ini` identical to `docker/php/opcache.ini` (SHA-256);
   - no other ini file setting `opcache.validate_timestamps`;
   - with `PHP_OPCACHE_VALIDATE_TIMESTAMPS` unset: validation `0`, 256 MB, OPcache enabled.

   A stale image is rebuilt once automatically. The script also fails if `docker compose config` mounts any PHP ini over the image (for example a leftover benchmark override).
7. **Approved migrations**, if any.
8. **Caches** built once, as `www-data` (section 4).
9. **Restart and checks, still in maintenance mode:**
   - `gfs_app` is recreated. The new PHP-FPM starts with an empty OPcache.
   - nginx is tested (`nginx -t`) and reloaded, because it looks up the address of `gfs_app` only when it starts or reloads.
   - The **running PHP-FPM** is probed over FastCGI (`docker/php/fpm-probe.php`), which shows what the workers actually use rather than the command-line PHP (section 7).
   - OPcache is warmed up: the bootstrap, config, routes, app, compiled views and framework files are compiled. The budget is 120 s; it stops early if OPcache runs low on memory.
   - `/login` is loaded through nginx with the bypass. It must return the login form and a session cookie.
10. **Maintenance mode off.** `/login` is checked again without the bypass. `gfs_scheduler` is started with the new image and code.
11. **Verification:** `/up`, `docker compose ps`, and `reports:cache-preflight` in both containers.

The site is unavailable (503) from step 4 to step 10. That is usually under a minute, plus the time for composer, the asset build, an image build and the warm-up when they run.

**On failure:**
- **Before any file changed** (for example a failed image build in `-ConfigOnly`): the script ends maintenance mode and starts the scheduler again by itself.
- **After that:** the site **stays in maintenance mode** and the scheduler **stays stopped**, on purpose, and the script prints what to do. Fix the cause and run the script again, or roll back with `scripts\deploy-rollback.ps1 -To <commit> -Apply`. Both end maintenance mode and start the scheduler. A rerun is safe: it creates a new bypass secret and continues from the current state.

**The first deployment of this change** rebuilds the image automatically, because `docker/php/opcache.ini` changed. `docker-compose.yml` changed as well, so the script shows a WARN about `gfs_nginx`. The nginx configuration did not change, so you can ignore it; `-RecreateNginx` is not needed. nginx is reloaded in any case.

`scripts\deploy-rollback.ps1 -Apply` runs the same sequence for the earlier code. Before anything changes (also in a dry run), it checks that the target keeps the current Quinos connection settings ([quinos-connection.md](quinos-connection.md), section 5). Then: scheduler stopped, maintenance on, checkout, image check, caches, restart, probe, login checks, maintenance off, scheduler started.

**Manual equivalent** (only if the scripts cannot be used; never `git pull` alone):

```powershell
docker compose stop -t 60 gfs_scheduler                                  # when no task is running
docker compose run --rm --no-deps -T --user www-data gfs_app php artisan down --render=errors::503 --retry=60
# code, composer and npm steps
docker compose build gfs_app gfs_scheduler                               # only when docker/ or composer.lock changed
docker compose run --rm --no-deps -T gfs_app php-fpm -t
docker compose run --rm --no-deps -T --user www-data gfs_app sh -c "php artisan config:cache && php artisan route:cache && php artisan view:cache"
docker compose up -d --no-deps --force-recreate gfs_app
docker compose exec -T gfs_nginx nginx -t
docker compose exec -T gfs_nginx nginx -s reload
docker compose exec -T gfs_app php docker/php/fpm-probe.php --warm       # every check PASS
docker compose exec -T --user www-data gfs_app php artisan up
docker compose up -d --no-deps --force-recreate gfs_scheduler
```

**Never** run any of these:

- `php artisan cache:clear`, `optimize:clear` or `key:generate` on an existing installation;
- `docker compose down -v`;
- any prune command.

The scripts refuse them.

## 6. After editing `.env`

While the configuration is cached, the app does not see `.env` edits. A person edits `.env`, then applies the change with the same safety steps as a deployment, without a code update:

```powershell
powershell -ExecutionPolicy Bypass -File scripts\deploy-update.ps1 -ConfigOnly           # dry run
powershell -ExecutionPolicy Bypass -File scripts\deploy-update.ps1 -Apply -ConfigOnly
```

This runs: scheduler stopped, maintenance on, image check, caches rebuilt, `gfs_app` recreated, nginx reloaded, PHP-FPM probe and warm-up, login checks, maintenance off, scheduler recreated.

It also covers settings passed to the containers as environment variables (`PHP_FPM_MAX_CHILDREN`, `PHP_OPCACHE_VALIDATE_TIMESTAMPS`), because both containers are recreated.

Do **not** run `config:cache` or `config:clear` alone, or with a plain `docker compose restart`: section 3 explains why. Use `-ConfigOnly`.

## 7. Verification

The scripts run these checks themselves. To run them by hand:

```powershell
# 1. The RUNNING PHP-FPM, asked over FastCGI (not the command-line PHP). Expect every check PASS:
#    PHP-FPM reached, OPcache in PHP-FPM (256 MB), OPcache file checks in PHP-FPM (validate_timestamps=0),
#    OPcache ini source in PHP-FPM (only opcache.ini sets it), Runtime user file access.
docker compose exec -T gfs_app php docker/php/fpm-probe.php

# 2. Read-only preflight of image, compose overrides and PHP-FPM (also part of deploy-preflight):
powershell -ExecutionPolicy Bypass -File scripts\deploy-preflight.ps1

# 3. Laravel preflight in both containers: "OPcache file checks (CLI)" PASS and "Laravel caches" PASS
docker compose exec -T gfs_app php artisan reports:cache-preflight
docker compose exec -T gfs_scheduler php artisan reports:cache-preflight

# 4. Laravel's own view: Config CACHED, Routes CACHED, Views CACHED
docker compose exec -T gfs_app php artisan about --only=cache

# 5. Response time: run once, wait at least 65 seconds, run again; both should be well under 1 s
curl.exe -s -o NUL -w "%{time_starttransfer}`n" http://localhost:8090/login
```

`php -i` inside the container shows the **command-line** PHP only. It reads the same ini files, but it is not proof of what the PHP-FPM workers use. The probe in step 1 is.

**Settings → Report Cache Management → System Health → Application and PHP** shows what the web workers themselves use:

- "config cached · routes cached";
- under OPcache, "File checks off · code changes need a PHP-FPM restart".

Under production, "File checks on" is shown in red.

What the checks report:

| Check | Where | PASS | WARN | FAIL |
|---|---|---|---|---|
| OPcache ini in the image | deploy scripts | image ini identical to `docker/php/opcache.ini`; only it sets validation; `0`, 256 MB, enabled | — | stale image, extra ini, other values |
| OPcache overrides (compose/.env) | deploy scripts | no ini mounted; variable `0` or unset | variable `1` in `.env`, or not passed | PHP ini mounted over the image |
| OPcache file checks in PHP-FPM | probe | validation off in the workers | on because the variable is `1` | on although the variable is not `1` |
| OPcache ini source in PHP-FPM | probe | only `opcache.ini` sets validation | — | another ini sets it, or none does |
| PHP-FPM restarted after the switch | probe (deploy only) | OPcache started after the caches were written | — | old workers still serving (**stops the deploy**) |
| Runtime user file access | probe | workers can write the cache folders and read the cache files | — | they cannot (**stops the deploy**) |
| OPcache warm-up | probe (deploy only) | files compiled | stopped early (time or memory) | — |
| OPcache file checks (CLI) | preflight | validation off, OPcache on, 256 MB | validation on in production, OPcache off, or less than 256 MB; in development, validation off | — |
| Laravel caches | preflight | config and routes cached | not cached, or `.env` saved after the config was cached | cache built for another folder |

## 8. Rollback

Take the smallest step that solves the problem. Each one restarts PHP-FPM through the script, because section 3 applies to removing caches too.

1. **Stop using the Laravel caches** (no code change). This removes the caches, then restarts PHP-FPM with the same safety steps:
   ```powershell
   powershell -ExecutionPolicy Bypass -File scripts\deploy-update.ps1 -Apply -ConfigOnly -SkipLaravelCaches
   ```
   The app then reads `.env` and `config/` on every request, which is slower. The next run without `-SkipLaravelCaches` builds the caches again.
2. **Turn timestamp validation back on** (no rebuild; slower again). A person adds `PHP_OPCACHE_VALIDATE_TIMESTAMPS=1` to `.env`, then runs:
   ```powershell
   powershell -ExecutionPolicy Bypass -File scripts\deploy-update.ps1 -Apply -ConfigOnly
   ```
   The probe then reports WARN ("development setting") instead of PASS. Remove the line and run `-ConfigOnly` again to return to `0`. This needs an image built from the new `opcache.ini`: older images have a fixed `0`.
3. **Undo this change completely.**
   - Revert its commit (`git revert <commit>`), then run `scripts\deploy-update.ps1 -Apply -Rebuild`.
   - `scripts\deploy-rollback.ps1 -To <commit>` is **not** enough. It rolls back the application code but always keeps the current `docker/`, `scripts/` and compose files, so this OPcache setup stays.

None of these steps touch the database, its volume, sessions, the Smart Report Cache or scheduler locks.

Application rollbacks (`deploy-rollback.ps1 -To <commit>`) refuse targets that would connect to Quinos with other settings than now. On production this means commits from before the `DB_REPORTS_*` variables, because they hard-code `utf8mb4`, which MySQL 5.0 refuses. The check runs before the backup, the scheduler stop and maintenance mode, also in a dry run. See [quinos-connection.md](quinos-connection.md), section 5.

## 9. Verified and not verified

**Verified on the development PC (no Docker):**
- The `${PHP_OPCACHE_VALIDATE_TIMESTAMPS:-0}` syntax resolves to `0` when the variable is unset or `0`, and to `1` when it is `1` (PHP 8.5; the syntax needs 8.3+, and the image uses 8.4).
- `config:cache` and `route:cache` succeed with 154 routes.
- The FastCGI probe against a real FastCGI server (`php-cgi`, standing in for PHP-FPM):
  - it reaches the worker and reports that worker's SAPI, ini files, OPcache and user;
  - it warms OPcache up and leaves no test files behind;
  - it answers 404 to requests without the probe parameter.
- The deploy and rollback scripts end to end against a simulated Docker CLI and a real Laravel app in maintenance mode. The scenarios were:
  - the normal path;
  - a failed cache build (the site stays in maintenance, the scheduler stays stopped);
  - a rerun after that failure;
  - a stale image with a failed rebuild in `-ConfigOnly` (automatic recovery);
  - a blocking probe failure;
  - a busy scheduler;
  - a rollback;
  - a dry run.

  The login check was run against the real maintenance mode: it fails without the bypass and passes with it.
- The test suite passes.

**Not verified (needs the Docker server):**
- The image build with the new `opcache.ini` and its SHA-256 check.
- `fpm-probe.php` inside the real `gfs_app`: that `/usr/local/etc/php/conf.d/opcache.ini` is the only file setting validation, that the workers run as `www-data`, and the file access results on the bind mount.
- `docker compose run --user www-data`, `artisan down/up` and the cache build in the real containers, including file ownership on the Windows bind mount.
- The scheduler stop (`/proc` scan inside `gfs_scheduler`), the nginx reload and the login check through the real nginx.
- The warm-up time on the bind mount, the length of the maintenance window, and response times after this change.

Check them with section 7 during the first deployment.
