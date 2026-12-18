# Deploying TSP App

## Every deploy: `deploy/deploy.sh`

Run on the VPS as the user that owns the app files:

```
deploy/deploy.sh
```

It stops at the first problem:

1. Refuses to run if any `DB_*` variable is set in the shell, because it would override `.env`.
2. `php artisan config:clear`, so a stale `bootstrap/cache/config.php` can't point at another database.
3. Asks the database server which database Laravel is connected to, and aborts unless it is `.env`'s `DB_DATABASE`. It checks this again after `git pull` and `composer install`.
4. Takes a `mysqldump` backup with the `.env` credentials into `$BACKUP_DIR` (default `~/tsp-backups`, outside the web root), gzipped. It aborts if the dump is empty, has no "Dump completed" line, or the gzip is corrupt.
5. Enters maintenance mode, then runs `git pull --ff-only` and `composer install --no-dev`.
6. Lists the pending migrations and asks you to type `yes` before `migrate --force`.
7. Runs `config:cache`, `route:cache`, `view:cache` and `queue:restart`, then `up`.
8. Smoke tests: `GET /register` must give 404 and `POST /api/deriveTSP` without a token must give 401.

If it fails before migrating, it brings the site back up. If it fails during or after migrating, the site stays in maintenance mode and the backup path is printed.

## Once: reconcile the `migrations` table with the schema

Use this when the `migrations` table doesn't match the migration files, for example rows written under other names.

```
php artisan config:clear
php artisan migrations:baseline --expect=tspapp
```

- **Read-only:** every unrecorded migration's `up()` runs in pretend mode, so its SQL is captured but never executed. Each table, column, index and foreign key it would create or drop is then checked in `information_schema`.
- **Report:** each unrecorded migration is classified as
  - **applied:** every effect exists;
  - **not applied:** no effect exists, so `migrate` will run it;
  - **ambiguous:** partly present, or not verifiable (data changes, column modifications, a foreign key with a different `ON DELETE` rule).

  The report also lists recorded migrations whose effects are missing, and rows in `migrations` that have no matching file.
- **Output:** writes `storage/app/migration-baseline-<db>-<time>.sql`. It inserts **only** the "applied" migrations, in batch 1, which keeps them away from `migrate:rollback`. Each insert is guarded by `DATABASE() = '<db>'` and by "row not already there". Ambiguous items appear in it as comments for you to decide.
- **The command never runs the SQL.** Review the file, then run it yourself: `mysql --database=tspapp < storage/app/migration-baseline-....sql`.
