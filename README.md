# mini-wms

A small warehouse and sales management system written in plain PHP 8.3, with
no framework: products, bin-level inventory with a stock movement ledger,
customers, orders with concurrency-safe reservation, a Shopify `orders/create`
webhook, and shipments through a carrier interface.

> **This is a sample project.** It exists to show how I build and maintain a
> plain-PHP business system. It is not used in production, and the shipping
> carrier is simulated: no real carrier is ever contacted.

## Status

The project is built in phases. This README is completed with the first
release (phase 4).

| Phase | Scope | State |
| ----- | ----- | ----- |
| 1 | Docker, migrations, router, container, auth, layout | done |
| 2 | Products, inventory, stock movements | done |
| 3 | Customers, orders, Shopify webhook | pending |
| 4 | Shipments, cron, backups, CI, full README | pending |

## What works today

- Sign in and out, with two roles. Clerks can view everything, receive stock
  and move it between locations. Admins can also manage products and
  locations and adjust stock.
- Products with SKU, barcode, unit price and a low stock threshold.
- Locations (bins) and the stock of each product in each location.
- Receiving, transfers between locations and adjustments. Every change is a
  line in the stock ledger, and the full history can be filtered by product,
  location and type.
- A warehouse map on the locations page: aisles and racks seen from the
  front, built from the location codes, with the stock of every bin.
- A dashboard with stock activity for the last 14 days, stock by location,
  low stock and the latest movements.
- On each product page, how its stock is split between locations and how it
  changed over the last 30 days.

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
                  Service   business rules
                     |
                Repository  all SQL, one per aggregate, returns readonly DTOs
                     |
               Core\Database (mysqli)  ->  MariaDB
```

`config/container.php` wires the dependencies by hand and `config/routes.php`
lists every route with its access level (public, authenticated, admin).

## Setup

Requirements: Docker with Compose.

```sh
cp .env.example .env
docker compose up -d
docker compose exec app php bin/seed.php
```

The first start installs the Composer dependencies and applies the database
migrations. The app is then at <http://localhost:8080>.

The seed script creates two demo users, `admin@example.com` and
`clerk@example.com`, plus a small demo inventory: 13 locations, 12 products
and about three weeks of receipts, transfers and adjustments. The history is
replayed through the same services the application uses, with a clock that
the script moves forward. The quantities and the order of the operations are
fixed; the dates are counted back from the day the script runs. Their passwords are the `SEED_ADMIN_PASSWORD` and
`SEED_CLERK_PASSWORD` values in your `.env`. The values in `.env.example` are
demo values for local use only.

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
- **Keyset pagination.** Product, stock and movement lists page by the last
  key seen (`sku` or `id`), not by OFFSET, so a deep page costs the same as
  the first one.
- **Prefix search.** The product search matches the start of the SKU or the
  name, or the exact barcode. This keeps the query on the indexes.
- **Typed route parameters.** `{id:int}` only matches digits and reaches the
  controller as an integer, so a malformed id is a 404.
- **Login throttling without personal data.** Attempts are counted per email
  and per IP address, but the table only stores an HMAC of each value.
  The attempt is recorded before the password is checked, so parallel
  requests cannot get past the limit.
- **CSRF on every POST.** The check lives in `Core\App`, not in the
  controllers, so a new form cannot forget it.
- **Errors.** Users get a generic error page. The log gets the exception
  class, the source location and a short trace. For database errors only the
  error code is logged, because driver messages can quote row values.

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
- The development setup bind-mounts the project into the `app` container, so
  the container can read the whole `.env` file, not only the variables that
  Compose passes to it.
- The CSS uses `light-dark()` and `:has()`, so it needs a browser from 2024
  or later (Chrome 123, Firefox 121, Safari 17.5).
