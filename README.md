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

## Demo shop

Takar can fill an empty install with a made-up warung sembako, so you can try every screen with a year of data:

```
TAKAR_DEMO=true docker compose up -d
```

Outside Docker, set `TAKAR_DEMO=true` in `.env` and run `php artisan db:seed --class=DemoSeeder`.
The data is synthetic: no real shop, customer or sale is in it, and every screen says so
(a "Demo" badge on the till and "Data contoh (sintetis)" on Owner pages while `TAKAR_DEMO=true`).
Sign in as `owner` or `kasir` with the password from `DEMO_PASSWORD` (default `takar-demo`; it is never printed).
The seeder refuses a database that already has products or sales, so it never mixes into a real shop.

How the data is made (`pos/database/seeders/DemoSeeder.php`, details in `docs/seed-generator.md`):

- 46 products in 10 categories from 4 suppliers; sembako lines sell as pcs, renceng and dus, four units have grosir prices, and every unit except three loose items (galon, telur, gas) has an EAN-13 barcode.
- 50,000 sales (`DEMO_SALES`) over the last 53 weeks: more on weekends, more at the after-work peak, a Ramadan rise and a Lebaran-week spike, from a fixed random seed. Every price, discount and total is computed by the app's own pricing rules in whole rupiah, and every line is in the stock ledger.
- Weekly supplier deliveries keep stock up; one product runs out at the end.
- The rest goes through the real code: one past and one running promo, two tills that sync offline sales (one oversells and opens a stock gap), and yesterday closed with its cash count.

Check the result with `php artisan stock:verify`. `php tests/perf/checkout.php` (from `pos/`) measures checkout at the server against the demo; it rolls back everything it sells.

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
