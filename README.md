# mini-wms

A small warehouse and sales management system written in plain PHP 8.3, with
no framework: products, bin-level inventory with a stock movement ledger,
customers, orders with concurrency-safe reservation, a Shopify `orders/create`
webhook, and shipments through a carrier interface.

> **This is a sample project.** It exists to show how I build and maintain a
> plain-PHP business system. It is not used in production, and the shipping
> carrier is simulated: no real carrier is ever contacted.

## Status

The project was built in phases. All four are done, which makes this the first
release.

| Phase | Scope | State |
| ----- | ----- | ----- |
| 1 | Docker, migrations, router, container, auth, layout | done |
| 2 | Products, inventory, stock movements | done |
| 3 | Customers, orders, Shopify webhook | done |
| 4 | Shipments, cron, backups, CI, full README | done |

## What works today

- Sign in and out, with two roles. Clerks can view the catalogue and stock,
  receive and move stock, and work with customers and orders. Admins can also
  manage products and locations, adjust stock, delete customers and look after
  received webhooks.
- Products with SKU, barcode, unit price and a low stock threshold.
- Locations (bins) and the stock of each product in each location.
- Receiving, transfers between locations and adjustments. Every change is a
  line in the stock ledger, and the full history can be filtered by product,
  location and type.
- A warehouse map on the locations page: aisles and racks seen from the
  front, built from the location codes, with the stock of every bin.
- A dashboard with stock activity for the last 14 days, stock by location,
  low stock, orders by state and the latest movements.
- On each product page, how its stock is split between locations and how it
  changed over the last 30 days.
- Customers with a shipping address, searched by the start of a name or by
  email, and their orders.
- Orders entered by hand or received from Shopify. Stock is reserved when the
  order is created; if it is short, the order waits on hold and the screen says
  which products are missing and by how much. Orders on hold are retried after
  every receipt of goods, or with a button.
- Picking, which takes the reserved stock out of its locations.
- Shipping a picked order through the simulated carrier, with a tracking number,
  a tracking history on the order page, a list of shipments and the pending ones
  on the dashboard. Admins can read the tracking again at once.
- Scripts for cron: tracking sync, retry of orders on hold and a low stock
  report.
- A signed `orders/create` webhook from Shopify, and an admin page that lists
  the deliveries and retries the ones that failed.

The terms used in the code and on the screens are defined in
[docs/domain.md](docs/domain.md).

## Stack

- PHP 8.3, no framework. `mysqli` only: prepared statements, transactions,
  exceptions on error. No ORM, no PDO.
- MariaDB 11, Apache with `mod_rewrite`, OPcache enabled in the image.
- Server-rendered PHP templates, vanilla JavaScript, plain CSS. No npm.
- Composer only for PSR-4 autoload and dev tools (PHPUnit, PHPStan,
  PHP_CodeSniffer).

## Architecture

```
Browser
   |
public/index.php            front controller
   |
Core\App                    access control, CSRF check, security headers
   |
Core\Router  ->  Controller thin: parse input, call a service, return a Response
                     |
                  Service   business rules  <-  bin/*.php (run by cron)
                     |  \
                     |   CarrierInterface  ->  FakeCarrier (simulated)
                     |
                Repository  all SQL, one per aggregate, returns readonly DTOs
                     |
               Core\Database (mysqli)  ->  MariaDB
```

`config/container.php` wires the dependencies by hand and `config/routes.php`
lists every route with its access level (public, authenticated, admin,
webhook).

## Setup

Requirements: Docker with Compose.

```sh
cp .env.example .env
docker compose up -d --wait
docker compose exec app php bin/seed.php
```

The first start installs the Composer dependencies and applies the database
migrations; `--wait` returns once that is done and the app answers. The app is
then at <http://localhost:8080>.

The seed script creates two demo users, `admin@example.com` and
`clerk@example.com`. Their passwords are the `SEED_ADMIN_PASSWORD` and
`SEED_CLERK_PASSWORD` values in your `.env`; the values in `.env.example` are
demo values for local use only. The script also creates a small demo
warehouse: 13 locations, 12 products, about three weeks of receipts, transfers
and adjustments, 8 customers, 14 orders in several states, 7 shipments (some
delivered, the latest still on their way) and two signed Shopify deliveries,
one of which fails on purpose. The history is replayed
through the same services the application uses, with a clock that the script
moves forward. The quantities and the order of the operations are fixed; the
dates are counted back from the day the script runs.

## Scheduled scripts

| Script | What it does | Suggested schedule |
| ------ | ------------ | ------------------ |
| `bin/sync-tracking.php` | Reads the tracking of the shipments that are due and prints the counts. | every 10 minutes |
| `bin/retry-on-hold.php` | Reserves stock for the orders on hold and prints how many. | every 15 minutes |
| `bin/low-stock-report.php` | Prints the products at or below their threshold; `--format=csv` for CSV. | every morning |

```sh
docker compose exec app php bin/sync-tracking.php
```

The first two take a lock under `storage/locks/`, so a run that starts while
the last one is still working leaves at once with exit code 0. A script exits
with a code other than 0 when it could not do its work, for example with the
database down, or when a shipment or an order failed with an unexpected error;
it then writes one line to stderr. A carrier that is down is not such an error:
the shipment is tried again later and the exit code stays 0.

On a plain server, install [docker/cron/crontab.example](docker/cron/crontab.example)
with `crontab -e`. With Docker, an optional service runs these PHP scripts in a
loop and writes their output to its log; the default `docker compose up` does
not start it:

```sh
docker compose --profile scheduler up -d
docker compose logs scheduler
```

## Backups

`bin/backup.sh` writes a compressed dump of the database to `storage/backups/`
and keeps the newest 14. `bin/restore.sh` loads one into a database.

```sh
docker compose exec app bash bin/backup.sh
```

[docs/backup.md](docs/backup.md) covers scheduling, retention and restoring. The
restore procedure was run against a scratch database and the copy compared with
the source; the commands and their output are in that document.

## Sending a signed test webhook

Shopify signs the raw body with the secret of the app. With the demo data
loaded, this sends an order the same way from a POSIX shell, using the
`SHOPIFY_WEBHOOK_SECRET` in your `.env`:

```sh
BODY='{"id":1001,"line_items":[{"sku":"MUG-WHT","quantity":1,"price":"6.50"}],"shipping_address":{"name":"Test Recipient","country_code":"US"}}'
SIG=$(printf '%s' "$BODY" | openssl dgst -sha256 -hmac "$(grep '^SHOPIFY_WEBHOOK_SECRET=' .env | cut -d= -f2-)" -binary | openssl base64)
curl -i -X POST http://localhost:8080/webhooks/shopify/orders-create -H 'Content-Type: application/json' -H "X-Shopify-Hmac-Sha256: $SIG" -H "X-Shopify-Webhook-Id: demo-$(date +%s)" -H 'X-Shopify-Topic: orders/create' -H 'X-Shopify-Shop-Domain: demo-shop.example' --data-binary "$BODY"
```

The answer is `{"status":"accepted"}` and the order appears under Orders. Send
it again with the same `id` and no second order is made; change the `id` for a
new one.

## Checks

```sh
docker compose exec app composer check
```

This runs, in order: `php -l` on every PHP file, PHP_CodeSniffer (PSR-12),
PHPStan (level 8, no baseline) and PHPUnit. The integration tests run against
a real MariaDB database (`mini_wms_test`), created by the `db` container on
its first start.

Templates are excluded from PHP_CodeSniffer and PHPStan on purpose: PSR-12
does not fit mixed HTML/PHP files. They are still linted with `php -l`.

On every push and pull request to `main`, the GitHub Actions workflow in
`.github/workflows/ci.yml` installs the dependencies on PHP 8.3, starts a
MariaDB 11 service and runs the same four checks as separate steps.

## Migrations

Numbered `.sql` files in `database/migrations/`, applied in order by
`bin/migrate.php`, which records each version in `schema_migrations`.

```sh
docker compose exec app php bin/migrate.php
```

MariaDB commits DDL implicitly, so a migration that fails halfway leaves its
earlier statements applied. Undo that part by hand, fix the file and run the
migrations again. Keeping one schema change per file makes this rare.

## Design decisions

- **Typed config object.** `Core\Config` is a readonly object built from the
  environment, so a missing variable fails at startup and not in the middle
  of a request.
- **Transactions join, they do not nest.** `Database::transaction()` called
  inside another transaction joins it. Any exception rolls back the whole
  thing, and a deadlock marks the transaction as rollback-only even if the
  calling code catches the exception.
- **READ COMMITTED.** The connection uses READ COMMITTED. With the default
  isolation level, MariaDB 11.8 rejects a `SELECT ... FOR UPDATE` on a row
  that another session changed after the transaction first read it. Stock
  reservation depends on locking reads, so they must see the latest
  committed row.
- **Matched rows.** The connection uses `MYSQLI_CLIENT_FOUND_ROWS`, so an
  `UPDATE` returns the number of rows it matched. Zero always means that the
  row does not exist, even when the new values equal the old ones.
- **Stock is a ledger.** The `stock` table holds the current balance and
  `stock_movements` holds every change. Only `StockService` writes to them,
  always both in one transaction, after locking the balance row with
  `SELECT ... FOR UPDATE`. A transfer locks its two rows in a fixed order so
  two opposite transfers cannot deadlock. The columns are unsigned and a
  CHECK constraint keeps reserved at or below on hand, so the database
  refuses a negative balance even if the code is wrong.
- **Deadlocks are retried.** Stock writes run through
  `Database::retryOnDeadlock()`, which repeats the transaction a few times
  when the database picks it as a deadlock victim. Only the outermost level
  retries.
- **One code, one product.** A SKU cannot equal another product's barcode,
  so a scanned code always names a single product.
- **Charts without a library.** The charts are inline SVG. Small PHP classes
  compute the scales and the shapes, the templates only print them, and each
  chart comes with a table of the same numbers. There is no chart library
  and no JavaScript involved.
- **The warehouse map comes from the codes.** A location code with three
  parts is read as aisle, rack and level. The fill of a bin is relative to
  the fullest location, because the system stores no capacity.
- **Movement times come from the application clock.** `StockService` takes
  the time from an injected `Clock`, which makes the history testable and
  lets the seed script build a believable one.
- **Money is integer cents.** Prices are parsed from text to cents without
  going through a float.
- **Keyset pagination.** The product, stock, movement, customer, order and
  webhook event lists page from the last row seen (by `sku`, `id`, or name and
  `id`), not by OFFSET, so a deep page costs the same as the first one.
- **Prefix search.** The product search matches the start of the SKU or the
  name, or the exact barcode. This keeps the query on the indexes.
- **Typed route parameters.** `{id:int}` only matches digits and reaches the
  controller as an integer, so a malformed id is a 404.
- **Login throttling without personal data.** Attempts are counted per email
  and per IP address, but the table only stores an HMAC of each value.
  The attempt is recorded before the password is checked, so parallel
  requests cannot get past the limit.
- **CSRF on every POST.** The check lives in `Core\App`, not in the
  controllers, so a new form cannot forget it. The one exception is the
  webhook route: Shopify has no session to take a token from, and the request
  is authenticated by its signature.
- **Errors.** Users get a generic error page. The log gets the exception
  class, the source location and a short trace. For database errors only the
  error code is logged, because driver messages can quote row values.
- **Reservation is all or nothing.** Every line of an order is reserved in
  one transaction or none is. The stock rows of all its products are locked in
  one global order, so two orders that share products cannot deadlock each
  other by locking them in opposite orders.
- **On hold instead of failing.** Running short is a normal event in a
  warehouse, not an error. The order is saved first and reserved second, so a
  shortage leaves a saved order that is retried when goods arrive.
- **Two idempotency keys for the webhook.** The webhook id stops the same
  delivery from being stored twice, and the Shopify order id stops one order
  from being created twice by different deliveries. Both are unique keys in
  the database.
- **A stateless webhook route.** It starts no session and checks no CSRF
  token. The HMAC signature of the raw body is what authenticates it.
- **200 once the event is stored.** Processing can fail for reasons Shopify
  cannot fix, such as an unknown SKU. The event keeps the reason and an admin
  retries it, instead of the sender repeating the same request.
- **No query strings in the access log.** Searches are GET requests, so a
  searched email address would end up there. The Apache log records the path
  only, and no Referer header.
- **The carrier is behind an interface, and simulated.** `ShipmentService` only
  knows `CarrierInterface`. `FakeCarrier` keeps its own records, derives the
  tracking number from the order number and moves a parcel on with the clock,
  so shipping can be tried and tested without any outside service.
- **The carrier is called outside the transaction.** A slow carrier must not
  hold row locks. The order number is the idempotency reference: if the save
  fails after the carrier answered, shipping again gets the same tracking
  number. The save then locks the order, and a unique key allows one shipment
  per order.
- **Sync with backoff, one run at a time.** A failed tracking read is retried
  with a doubling wait and given up after 10 attempts instead of being repeated
  forever. A `flock` on a lock file keeps two cron runs apart, and the system
  frees it if a run dies.
- **A short lock wait.** The connection sets `innodb_lock_wait_timeout` to 5
  seconds instead of 50, so a locked row cannot stall a request for minutes. An
  action on an order or shipment that gives up asks to try again.

## Known limits

- The per-IP login limit uses the address Apache sees. Behind Docker Desktop
  or a reverse proxy every request comes from the same address, so the limit
  is shared by all clients. A real deployment needs `mod_remoteip` with a
  trusted proxy list.
- Sessions are stored in files inside the `app` container, so recreating the
  container signs everybody out.
- The low stock views add up stock over all active products that have a
  threshold. That is fine for a small catalogue and would need a summary
  table for a large one.
- A location page lists every product stored there without paging.
- Forms have no one-time token. The submit button is disabled after the
  first click, but resending a request by hand records the movement twice.
- Locations are listed and offered in drop-downs without paging, which suits
  a few hundred bins, not tens of thousands.
- There is no user management screen. Users come from the seed script.
- Orders cannot be cancelled.
- The only carrier is simulated.
- The simulated carrier keeps its parcels in the application's own database, so
  restoring a backup also rolls the "carrier" back, which a real carrier would
  not do.
- An order keeps the shipping address it was created with, and orders cannot be
  edited, so an order created without an address cannot be shipped.
- Backups stay on the same machine and are not encrypted. The crontab example
  mails the errors of a run, but nothing alerts when a backup does not run at
  all. Copying them elsewhere is left to whoever runs the system.
- One shipment per order: no partial shipments and no returns.
- No notification e-mails are sent. The low stock report is only printed, and
  mailing it is left to cron.
- Discounts, shipping costs, tax and currency of Shopify orders are ignored.
- A Shopify order fails to import if it has a free line item, a line without a
  SKU (a custom item or a tip), a SKU longer than 64 characters, the same SKU
  on two lines at different prices, or more than 100 lines. The event shows
  the reason.
- An order can have at most 100 lines.
- Reservation is all or nothing, so a smaller, newer order can overtake a
  large one that is on hold.
- Orders on hold are all retried within one request. With many thousands of
  them it could run past the PHP time limit; the orders reserved by then stay
  reserved.
- The stored webhook payload contains personal data, and no job deletes it
  after a while.
- The development setup bind-mounts the project into the `app` container, so
  the container can read the whole `.env` file, not only the variables that
  Compose passes to it.
- The CSS uses `light-dark()` and `:has()`, so it needs a browser from 2024
  or later (Chrome 123, Firefox 121, Safari 17.5).
