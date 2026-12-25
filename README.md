# FoodFlow: restaurant ordering platform

Online ordering, till and back office for restaurants, in plain PHP 8 and MySQL/MariaDB. No framework and no build step, so it runs on ordinary shared hosting.

This is a code sample from a live product. Hosting, billing, update and backup code has been removed, along with all credentials, images and customer data.

## What it does

| Area | Folder | Main features |
|---|---|---|
| Customer site | `index.php`, `customer/` | Menu, checkout, pre-orders, loyalty points, table booking, ordering from a table's QR code |
| Till | `cashier/` | Orders, shifts and cash-up, table bills, offline orders that upload when the internet returns |
| Waiters and riders | `waiter/`, `rider/` | Table orders, deliveries, earnings |
| Owner | `admin/` | Orders, menu, stock, branches, floor plan, bookings, staff, attendance, salaries, reports |

## Where to look first

- `config/order_helper.php`: prices every order and is the only place an order changes status. Prices sent by the browser are ignored; totals are rebuilt from the database.
- `config/cash_helper.php`: works out who holds the cash for each order, and what a drawer should contain.
- `config/dine_helper.php`: table bills shared between a waiter and customers' phones.
- `config/booking_helper.php`: bookings, including two people reserving the same table at the same moment.
- `cashier/offline.js`: the till's offline queue.
- `tests/`: 482 checks, including race conditions and upgrades from older database versions.

## Design choices

- **Money is decided on the server.** The browser sends item ids, options and quantities only.
- **Orders cannot be saved twice.** Offline orders carry a unique id, so a repeated upload does not create a second order.
- **Upgrades are tested.** Each migration runs against the schema that came just before it (`tests/fixtures/`).
- **Security.** Prepared statements, escaped output, hashed passwords, login lockout, cross-site POST blocking, and staff documents served only to the owner.

## Run it locally

You need PHP 8.1+ with `pdo_mysql`, `mbstring` and `gd`, and MySQL or MariaDB.

1. Create an empty database.
2. Copy `config/credentials.example.php` to `config/credentials.php` and fill it in.
3. Set up the site. The first password is written to the file you name:

   ```
   php install/new_site.php "Demo Kitchen" owner@example.com ../owner-login.txt
   ```

4. Start it with `php -S localhost:8000`, then open `http://localhost:8000` or `http://localhost:8000/admin/auth.php`.

PHP's built-in server ignores `.htaccess`. Use Apache for anything beyond a local look, because `.htaccess` blocks direct access to `config/`, `install/` and `tests/`.

## Run the tests

Each file rebuilds its own scratch database, whose name must start with `foodflow_test`:

```
FF_TEST_PORT=3306 FF_TEST_USER=root FF_TEST_PASS=secret php tests/cash_test.php
```

## Licence

Shared for review only. All rights reserved.
