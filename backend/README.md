# RetailPro Laravel API

The API server uses **MySQL**. SQLite is reserved for isolated PHPUnit tests and the future desktop application; it is not the backend's production database. This is a single-business installation, not a SaaS or subscription platform.

## Requirements

- PHP 8.2+ with `pdo_mysql`
- Composer
- MySQL 8+
- `pdo_sqlite` to run the current PHPUnit suite

## Local setup (PowerShell)

From the repository root:

```powershell
cd backend
Copy-Item .env.example .env
```

Create a database in MySQL. For the default values in `.env.example`:

```powershell
mysql -h 127.0.0.1 -P 3307 -u root -p -e "CREATE DATABASE retailpro CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;"
```

The example configuration uses port `3307` for this development machine. Update `DB_HOST`, `DB_PORT`, `DB_DATABASE`, `DB_USERNAME`, and `DB_PASSWORD` in `.env` to match your MySQL account. Set `RETAILPRO_SEED_ADMIN_EMAIL`, `RETAILPRO_SEED_ADMIN_NAME`, and a unique `RETAILPRO_SEED_ADMIN_PASSWORD` of at least 16 characters.

```powershell
composer install
php artisan key:generate
php artisan migrate --seed
php artisan serve --host 127.0.0.1 --port 8000
```

Check `http://127.0.0.1:8000/up` for the Laravel health response. The seeder creates the configured administrator and RBAC defaults only; it does not add sample products or sales. It does not reset an existing admin password or reactivate a deactivated account.

The default queue driver is database-backed. Start a worker in a separate terminal to deliver customer SMS and email notifications:

```powershell
php artisan queue:work database --tries=3
```

Configure an enabled Hubtel SMS or SMTP integration and active per-channel event templates in the admin API before expecting customer messages. SMTP passwords are stored encrypted and are never returned by the API. The test-email endpoint sends a real message to the supplied recipient.

## Tests

The default PHPUnit suite uses in-memory SQLite so it is isolated and does not modify the MySQL development database:

```powershell
php vendor\phpunit\phpunit\phpunit
```

The future desktop application will have a separate SQLite database and a durable offline order queue. Authenticated `GET /api/pos/bootstrap` stores a server catalog/tax snapshot for a location. `POST /api/sync/offline-sales` accepts completed sales with a client UUID and that snapshot, preserves the original price/tax basis, and safely replays identical submissions. It does not reject a completed sale for stock depletion: it records the sale, permits a negative location balance, and creates an offline stock conflict for manager review. Reusing an order UUID with different details returns `409`. The desktop SQLite queue, automatic retry orchestration, and its user-facing sync UI are not implemented here.

## Optional Redis

Redis is optional; MySQL remains the source of truth. When Redis and PHP's `phpredis` extension are available, start local Redis with Docker Desktop:

```powershell
docker run --name retailpro-redis --restart unless-stopped -p 127.0.0.1:6379:6379 -v retailpro-redis-data:/data -d redis:7-alpine redis-server --appendonly yes
```

Set `REDIS_CLIENT=phpredis`, `CACHE_STORE=redis`, and `QUEUE_CONNECTION=redis` in `.env`, then run `php artisan cache:clear` and `php artisan queue:work redis --tries=3 --backoff=5`. Keep the database-backed defaults until Redis is reachable and workers are supervised.

For route inventory, run `php artisan route:list --path=api`. See the repository [README](../README.md) for API routes and provider configuration notes.

Cashier shifts can be opened, reconciled, and closed through `/api/cashier-shifts`. Cashiers must have an open shift to complete POS sales; drawer cash-ins, cash-outs, and completed cash refunds are included in the cash-up summary. Cashier access is restricted to their own shifts, while managers and administrators can review and close any shift. Park a basket with `POST /api/pos/holds`, list or retrieve it with `GET /api/pos/holds`, and cancel it with `POST /api/pos/holds/{id}/cancel`. A hold does not reserve stock; checkout posts `pos_hold_id` to `POST /api/sales`, which uses the held items and revalidates current prices, tax and stock. Only the holding cashier or a manager/administrator can view, cancel, or check out that basket, and a hold can be converted only once.

Workforce profiles are linked to existing staff accounts through `/api/employees`; department records are managed through `/api/departments`. Managers manage shift definitions and assignments through `/api/shifts` and `/api/shift-assignments`; employees can view their own assignments. Overlapping assignments, including overnight shifts, are rejected. Clock-in may reference a scheduled assignment, which is marked completed after clock-out. Staff can clock themselves in and out through `/api/attendance/clock-in` and `/api/attendance/clock-out`; the API calculates worked minutes from server timestamps and prevents duplicate open records.

Inventory stock is location-aware, including separate balances for product variants. Read balances through `GET /api/inventory/stock`; create a transfer through `/api/inventory/transfers`, approve it to reserve product or variant stock at the source, dispatch it, and record one or more receiving batches. Short receipts require a discrepancy note when finalized. Purchase orders are assigned to a location, support product variants, and create GRN records on receipt. The migration seeds the primary location and backfills existing aggregate product stock into location balances. Stock counts use `/api/inventory/stock-counts`: count product or variant lines, submit them, then have a different authorized user approve them to post variances. Approval rejects stock that changed since counting so users must recount before posting. Offline shortages are tracked separately and reviewed through `/api/inventory/offline-conflicts`.

Administrators manage active stores and warehouses through `GET /api/locations`, `POST /api/locations`, and `PATCH /api/locations/{id}`. There must always be one active primary location; deactivating or demoting the current primary requires promoting another location first.

The accounting journal API is under `/api/accounting`: configure ledger accounts, non-overlapping fiscal periods, and cost centres; create balanced draft journals; and post them in an open period. Posted journals cannot be edited or deleted, only reversed into an open period. Paid sales and cost of goods sold post automatically when their rules and an open fiscal period are configured; incomplete postings remain visible under `/api/accounting/posting-events` and can be retried after setup is corrected. Trial balance, income statement, balance sheet, general ledger, and budget-versus-actual reports are available under `/api/accounting/reports`. Automatic postings for other event types, bank reconciliation, and cash-flow reporting are still outstanding.

Currency setup is available under `/api/currencies`: configure active currencies, effective-dated manual exchange rates against the single base currency, and the base currency before financial transactions exist. POS bootstrap exposes active currencies and converted catalog prices. Sales and payments retain their original amounts, snapshot their effective rates, and record base-currency totals; split payments may use different active currencies when the converted amounts reconcile exactly. Cashier cash-up reports base-currency equivalents. POS currently supports two-decimal currencies; payment providers may impose additional currency restrictions.

Payroll APIs are under `/api/hr/payroll`: accountants can configure effective-dated fixed or percentage deduction/contribution rules, create draft runs from employee pay frequencies and base salaries, approve runs, and record one payout per employee in any active currency. `base_salary` is treated as the amount for one configured pay period; employees without a matching pay frequency are excluded. Payroll is calculated in the configured base currency. Rules are intentionally configurable rather than embedding statutory rates. Confirm tax, pension and other statutory calculations with the business accountant and applicable authorities. Employee salary fields are hidden from staff without payroll-view permission. Paid runs create pending accounting events until balanced `payroll_paid` posting rules and an open fiscal period are configured.

Loyalty points are configured at `/api/loyalty/program`; when enabled, linked customers earn the configured points per base-currency unit on paid sales. Set `redemption_points_per_base_currency` above zero to enable checkout redemption; `POST /api/sales` accepts `points_to_redeem` for a linked customer, and records the value as a payment tender (not a tax discount). Returns split the refunded amount between the original loyalty tender and the selected cash/card/mobile-money method, restore redeemed points, and reverse earned points proportionally after all refund tenders complete. Configure an accounting posting rule for `payment_loyalty_redemption` against the loyalty liability account; without it, the accounting event remains pending. Authorized staff can view the immutable ledger or make reasoned manual adjustments under `/api/customers/{customer}/loyalty`. Redemption is disabled by default; confirm the point valuation and liability treatment with the business accountant.

## Versioned storefront and channel API

Manage storefront/marketplace channels at `/api/admin/sales-channels`. Each channel is bound to an active stock location, currency, optional price list, safety-stock threshold, and sandbox/live flag. Publish products individually at `/api/admin/sales-channels/{channel}/products/{product}`. Create a scoped client under `/api/admin/sales-channels/{channel}/clients`; the generated secret is shown once, stored only as a hash, and can be rotated or revoked. Optional IP and origin restrictions and per-client rate limits are enforced and requests are retained in the channel request log.

The versioned API is under `/api/integration/v1`; its OpenAPI document is `GET /api/integration/v1/openapi.json`. Integration requests send `X-API-Key-Id` and `X-API-Key-Secret`. Supported scopes include `catalog:read`, `availability:read`, `orders:read`, `orders:write`, `customers:write`, and `sync:read`. Products, categories, prices, and available-to-promise stock are scoped to published products and the client's channel. `POST /orders` validates current channel prices/taxes, reserves inventory, matches the customer to the shared KBMS record, and is idempotent by external order ID and payload. The same order can initialize payment through a configured provider, read its verified transaction status, be cancelled before fulfilment, or request a return. A channel order's reservation becomes a physical stock deduction when staff dispatch it through the existing delivery workflow; carrier and tracking details are recorded with the shipment status.

Signed channel webhooks use an encrypted per-subscription secret, event IDs, HMAC-SHA256 signatures, queued delivery, bounded backoff, dead-letter status, and administrator replay at `/api/admin/sales-channels/{channel}/webhook-deliveries/{delivery}/replay`. Webhook targets must use HTTPS and public addresses; redirects and private/reserved IP destinations are rejected. Marketplace-specific adapters, channel migration tooling, basket promotions/loyalty evaluation, and multi-location allocation rules remain to be implemented before the channel requirements are acceptance-complete.

Managers configure leave types through `/api/leave-types`; staff submit requests to `/api/leave-requests`, and authorized managers review them through `/api/leave-requests/{id}/review`. Requests use inclusive calendar days and may not overlap other pending or approved leave. A manager cannot review their own request. Annual leave allowance values are informational only; accrual, balance tracking, and payroll deduction are not implemented.

Sale returns on paid Paystack orders can initiate an automatic provider refund through `POST /api/refunds/{id}/complete`. The original refund remains pending while Paystack reports pending settlement and becomes completed when the API reports processed/success/completed. Cash refunds are not allowed for online sales. Hubtel automatic refunds are currently blocked until the merchant refund API is confirmed.

Sent Hubtel SMS notifications can be checked through `POST /api/admin/notifications/{id}/refresh-sms-status`. The provider result is retained inside the notification's JSON data for audit and dashboard display. SMS delivery receipt support depends on the deployed Hubtel environment exposing message-status lookup.

GRA E-VAT submission readiness is available through `/api/sales/{sale}/tax-submissions`, `/api/tax-submissions`, and `/api/tax-submissions/{submission}/submit`. Drafts snapshot the sale, customer, totals, line items, and tax breakdown. Submission attempts are recorded and explicitly blocked until GRA's official registration, credentials, and API specification are provided; the backend does not claim or simulate a live GRA acceptance.
