# Takar

Takar is a self-hosted kasir (POS), stock and restock-advice web app for one small shop.

## Run

```
docker compose up -d
```

Ports 80 and 443 are used by default. If they are taken, set `HTTP_PORT` and `HTTPS_PORT`
(for example `HTTP_PORT=8080 HTTPS_PORT=8443 docker compose up -d`). Set `SITE_ADDRESS` to your
domain for a real certificate; the default is `localhost`.

Set the Owner password (the first sign-in has no password until you do):

```
docker compose exec -it app php artisan takar:reset-owner-password
```

Then open https://localhost (add `:8443` if you changed `HTTPS_PORT`) and sign in with username `owner`.

## Backup and restore

The scheduler runs `php artisan takar:backup` every night at 01:00 shop time. It writes a `pg_dump`
file to `storage/backups` (the `backups` Docker volume) and keeps the newest 14. To back up now:

```
docker compose exec app php artisan takar:backup
```

To restore, copy the `.dump` file into the volume of a fresh install and restore it into the empty database:

```
docker compose cp takar-20261219-010000.dump app:/var/www/html/storage/backups/
docker compose exec app php artisan takar:restore takar-20261219-010000.dump
docker compose exec app php artisan stock:verify
```

`takar:restore {file}` refuses a database that already has products or sales; add `--force` to replace it.
The Owner can also download the newest backup and every table as CSV from Pengaturan > Data & cadangan.
Outside Docker, set `PG_BIN_DIR` to the folder that holds `pg_dump` and `pg_restore` (PostgreSQL 18) if they are not on the PATH.

## Tests

```
docker compose run --rm --build test
```
