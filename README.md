# Takar

Takar is a self-hosted kasir (POS), stock and restock-advice web app for one small shop.
It sells offline, tracks stock in one base unit (pcs) with dus/renceng on top, advises what to restock, and keeps the shop's data on the shop's own server.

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
The first start builds the images, so it takes a few minutes; the Owner password step needs the stack up.

### Why HTTPS

Offline selling (service worker), camera scanning and Bluetooth printing only work in a secure context.
Caddy serves HTTPS for you, so plain `http://192.168.x.x` on the LAN is not supported. `SITE_ADDRESS` (default `localhost`) decides the certificate:

- **Same machine (testing):** `localhost` uses Caddy's own local certificate; accept the browser warning once. `https://localhost` works only on the machine that runs Takar.
- **A phone or tablet as the till, server on the LAN:** a device cannot use `localhost`. Set `SITE_ADDRESS` to the server's LAN IP address (for example `192.168.1.10`; give the server a fixed address in your router). Put it in a file named `.env` next to `docker-compose.yml` (`SITE_ADDRESS=192.168.1.10`) and run `docker compose up -d`; a variable typed in front of one command is forgotten by the next plain `docker compose up -d`, which goes back to `localhost`. Caddy signs an IP address with its local CA, which the device does not trust yet, so install the CA on the device once: copy `root.crt` out of the `caddydata` volume (`docker compose cp proxy:/data/caddy/pki/authorities/local/root.crt .`) and move it to the device. Android: Settings > Security > Encryption & credentials > Install a certificate > CA certificate. iOS: install the profile, then turn on full trust under Settings > General > About > Certificate Trust Settings. Until then the browser warns and the service worker (offline selling) will not register. A name such as `takar.lan` is not supported: Caddy would try a public certificate for it and fail.
- **A real domain** (best for a till on mobile data too): set `SITE_ADDRESS=kasir.example.com`; Caddy gets a Let's Encrypt certificate that every device trusts. This needs the domain pointing at the server and the server's **public ports 80 and 443** reachable. With `HTTP_PORT=8080 HTTPS_PORT=8443` issuance fails, so keep the defaults for a real domain.

## How it fits together

```mermaid
flowchart LR
  till["Till (browser, Alpine.js)<br/>IndexedDB outbox + service worker"] --> caddy
  owner["Owner screens (browser, Livewire)"] --> caddy
  caddy["Caddy (HTTPS)"] --> app["Laravel app"]
  app --> db[("PostgreSQL 18")]
  worker["Queue worker"] --> db
  scheduler["Scheduler (backup 01:00, forecast 02:00)"] --> db
  worker -- "RefreshForecasts job only" --> forecast["Forecast service (FastAPI)"]
```

- The till and the Owner screens talk to Laravel through Caddy. The till keeps a copy of the catalog and an outbox of unsent sales on the device.
- Only the queued `RefreshForecasts` job calls the forecast service. Selling never waits on it, and works with it stopped.
- The scheduler container runs the nightly backup and the forecast refresh; the worker container runs queued jobs.

## Offline limits

After one online load, the till searches, scans, builds a cart and sells (Tunai and manual QRIS) with no connection, and prints receipts.
A till that never loaded online must connect once first. Unsent sales go to the server by themselves, oldest first, when the connection returns.

Does not work offline: voids, returns, stock changes, catalog changes and all Owner screens. Offline sales cannot exceed the device's last known stock.

- **Browser data holds unsent sales.** Clearing site data, "clear browser data", or removing the home-screen app deletes sales that were not sent yet. The till asks the browser for persistent storage and warns if it is refused. It refuses sign-out while sales are unsent.
- **After a deploy**, the service worker caches the old build until its `VERSION` (in `pos/public/sw.js`) is bumped. Bump it on every deploy; devices pick up the new build the next time they are online.
- **Browser support.** Offline selling works in any current browser with a service worker and IndexedDB. Only the camera (`BarcodeDetector`) and direct Bluetooth printing (Web Bluetooth) are limited to browsers that have them, mainly Chrome on Android; the camera button is hidden where the browser lacks it.

## Demo shop

Takar can fill an empty install with a made-up warung sembako, so you can try every screen with a year of data.
Put the demo settings in the `.env` file next to `docker-compose.yml`, so every later `docker compose up -d` keeps them
(a variable typed in front of one command is forgotten by the next, and the demo labels would vanish while the synthetic data stays):

```
TAKAR_DEMO=true
DEMO_PASSWORD=choose-a-password
```

Then run `docker compose up -d`. `DEMO_PASSWORD` must be at least 8 characters, or setup stops and the app does not start.
It is a demo-only secret: anyone who can run `docker inspect` on the server can read it.

Outside Docker, set `TAKAR_DEMO=true` in `pos/.env` and run `php artisan db:seed --class=DemoSeeder`.
The data is synthetic: no real shop, customer or sale is in it, and every screen says so
(a "Demo" badge on the till and "Data contoh (sintetis)" on Owner pages while `TAKAR_DEMO=true`).
Sign in as `owner` or `kasir` with the password from `DEMO_PASSWORD` (default `takar-demo`; it is never printed).
The seeder refuses to run unless `TAKAR_DEMO=true`, and refuses a database that already has products or sales, so it never mixes into a real shop.

How the data is made (`pos/database/seeders/DemoSeeder.php`):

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

## Printing

Receipts are 58 mm, 32 columns. The print button writes ESC/POS to a Bluetooth LE printer from Chrome on Android; if that fails or the browser has no Web Bluetooth,
it opens the browser print dialog. For a classic-Bluetooth (non-BLE) printer, pair it in Android, install the RawBT app and pick RawBT in Chrome's print dialog.
**No printer has been tested on real hardware yet** (spec section 9 lists it as open). Do not assume a model works until one is recorded here.

## Barcode scanners

Keyboard-mode (Bluetooth or USB) scanners work on the till with no field selected, but must send an **Enter suffix** after each code (most do by default).
A scanner with no suffix is not detected. Hardware has not been tested yet (open item).

## Operations notes

- **Day closing vs reports.** Tutup kasir measures drawer cash on the day it moved. Reports measure what each sale finally earned, so a return made tomorrow reduces tomorrow's drawer cash, while reports lower the original sale's day. The two can differ on such days; that is intended.
- **Queue timing.** The database queue's `retry_after` is 90 seconds (`DB_QUEUE_RETRY_AFTER`), shorter than the 150-second `RefreshForecasts` timeout. With one worker (the default) this is harmless. If you run more than one worker, raise `DB_QUEUE_RETRY_AFTER` above 150, or a long forecast run may be picked up twice.

## Tests

```
docker compose run --rm --build test
```
