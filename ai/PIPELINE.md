# Pipeline Config

## Test Command

`php vendor/bin/phpunit`

Note: Cloud runs PHP 8.6 (composer `config.platform.php` is 8.6; `require.php` stays ^8.4) and Node 26. On Laravel 13 a normal `composer install` works with advisory blocking on.

### Postgres test run

The default run uses sqlite in-memory (`phpunit.xml`). To run the same suite against Postgres, start a throwaway local container and override the DB environment (real environment variables win over `phpunit.xml`):

```
docker run -d --name pgtest -e POSTGRES_PASSWORD=<throwaway> -e POSTGRES_DB=app_test -p 127.0.0.1:55432:5432 postgres:19
DB_CONNECTION=pgsql DB_HOST=127.0.0.1 DB_PORT=55432 DB_DATABASE=app_test DB_USERNAME=postgres DB_PASSWORD=<throwaway> php vendor/bin/phpunit
DB_CONNECTION=pgsql DB_HOST=127.0.0.1 DB_PORT=55432 DB_DATABASE=app_test DB_USERNAME=postgres DB_PASSWORD=<throwaway> php artisan migrate:fresh
docker rm -f pgtest
```

### MySQL test run

Cloud now uses MySQL 8.4 (Postgres compatibility is kept and still tested). Same idea, with a `mysql:8.4` container:

```
docker run -d --name mytest -e MYSQL_ROOT_PASSWORD=<throwaway> -e MYSQL_DATABASE=app_test -p 127.0.0.1:53307:3306 mysql:8.4
DB_CONNECTION=mysql DB_HOST=127.0.0.1 DB_PORT=53307 DB_DATABASE=app_test DB_USERNAME=root DB_PASSWORD=<throwaway> php vendor/bin/phpunit
docker rm -f mytest
```

The import command tests also need a scratch MySQL source database (separate from the target): set `SOURCE_DB_HOST`, `SOURCE_DB_PORT`, `SOURCE_DB_DATABASE`, `SOURCE_DB_USERNAME`, `SOURCE_DB_PASSWORD`; they skip otherwise. The tests drop and recreate the four source tables, so never point them at real data.

### Cloud environment variables (names only)

`APP_NAME`, `APP_ENV`, `APP_KEY`, `APP_DEBUG`, `APP_URL`, `DB_CONNECTION` (mysql), `DB_HOST`, `DB_PORT`, `DB_DATABASE`, `DB_USERNAME`, `DB_PASSWORD` (or `DATABASE_URL`), `SESSION_DRIVER` (database), `CACHE_STORE` (database), `QUEUE_CONNECTION`, `LOG_CHANNEL`, `MAIL_MAILER`, `MAIL_HOST`, `MAIL_PORT`, `MAIL_USERNAME`, `MAIL_PASSWORD`, `MAIL_ENCRYPTION`, `MAIL_FROM_ADDRESS`, `MAIL_FROM_NAME`.

Sessions and cache default to the `database` driver (the filesystem is ephemeral and may be multi-replica); the `sessions`, `cache` and `jobs` tables are created by migrations. On Postgres, run `php artisan app:pg-reset-sequences` after any data import with explicit ids (`app:import-from-mysql` does this itself; on a MySQL target it pins AUTO_INCREMENT to max(id)+1).

## CI Check Name

none

## Code Review Checks

- adversarial

## Base Branch

`cloud-move`

PRD work targets `cloud-move`, never `main`. `main` auto-deploys to the live site through Forge, so nothing may be committed, pushed or merged to it by the pipeline. Merging `cloud-move` into `main` is a maintainer-only step.

## Maintainer-Only Steps

Laravel Cloud actions (provisioning, environment variables, deployments, data import) and DNS changes are performed by the maintainer, never by the pipeline. Issues covering them are HITL.

### Data import

`php artisan migrate:fresh --force` on the target, then `php artisan app:import-from-mysql --force` with the source connection configured through `SOURCE_DB_HOST`, `SOURCE_DB_PORT`, `SOURCE_DB_DATABASE`, `SOURCE_DB_USERNAME`, `SOURCE_DB_PASSWORD`. It imports roles, life_log_categories, users that have a role, and life_logs, resets sequences, and prints count, max(id) and life_logs checksum verification (exit code non-zero on mismatch), so it can be rerun at cutover.
