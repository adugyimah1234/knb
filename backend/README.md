# RetailPro Laravel API

The API server uses **MySQL**. SQLite is reserved for isolated PHPUnit tests and the future desktop application; it is not the backend's production database. This is a single-business installation, not a SaaS or subscription platform.

## Requirements

- PHP 8.2+ with `pdo_mysql`
- Composer
- MySQL 8+
- `pdo_sqlite` to run the current PHPUnit suite

## Deploy the API to Namecheap cPanel

The dashboard and storefront do not need to be hosted with this API. They need to be publicly reachable and configured to use the API's HTTPS URL.

### Prepare cPanel

1. Create an API subdomain such as `api.example.com`, enable its SSL certificate, and set its document root to the Laravel `public` directory. Keep the Laravel application files, `.env`, `vendor`, and `storage` outside the web document root. Never make the project root or `.env` publicly accessible.
2. In cPanel, select PHP 8.2 or newer and confirm the CLI PHP version also has `pdo_mysql`, `fileinfo`, `mbstring`, `openssl`, and `xml`. Create a MySQL database and database user, then grant that user all privileges on the new database.
3. Upload the contents of this `backend` directory to a private directory in your cPanel home directory (for example, `~/apps/retailpro-api`). Do not upload `.env`, `.git`, or local database files. Use cPanel Terminal/SSH to install dependencies from `composer.lock`:

   ```sh
   cd ~/apps/retailpro-api
   composer install --no-dev --prefer-dist --optimize-autoloader
   ```

   If cPanel cannot point the subdomain document root at the private `public` directory, configure a separate web root containing only Laravel's `public` files and point its front controller to the private application directory. Do not solve this by placing the entire Laravel project under `public_html`.

### Configure and migrate

Create `.env` in the private project directory. Set at least:

```dotenv
APP_ENV=production
APP_DEBUG=false
APP_URL=https://api.example.com
FRONTEND_URL=https://your-dashboard.example.com
API_ALLOWED_ORIGINS=https://your-dashboard.example.com,https://your-storefront.example.com
SANCTUM_STATEFUL_DOMAINS=your-dashboard.example.com,your-storefront.example.com
DB_CONNECTION=mysql
DB_HOST=localhost
DB_PORT=3306
DB_DATABASE=cpanelprefix_retailpro
DB_USERNAME=cpanelprefix_dbuser
DB_PASSWORD=use-a-unique-database-password
```

Use the exact database host, database name, and username shown in cPanel; shared hosts commonly prefix database names and users. Set `APP_KEY` with `php artisan key:generate` for a new installation. **When moving an existing installation and importing its database, preserve its original `APP_KEY`** so encrypted provider credentials and other encrypted settings remain readable. Do not copy the development `.env` wholesale or expose secrets in source control.

For a new, empty database, configure the initial administrator credentials in `.env` and run:

```sh
php artisan migrate --force --seed
```

To move existing data, first back up and import the MySQL database and copy `storage/app/public` (uploads) to the new server. Preserve the existing `APP_KEY`; then run only `php artisan migrate --force`. Never run `migrate:fresh` against production.

Make `storage` and `bootstrap/cache` writable by the cPanel account, then run:

```sh
php artisan storage:link
php artisan optimize
```

Use cPanel's selected PHP CLI binary if plain `php` points to a different version. If symlinks are disabled on the hosting plan, ask Namecheap support for the supported Laravel public-storage setup.

### Scheduler, queue, and verification

Create cPanel cron jobs using the PHP 8.2+ CLI binary selected for the account. Run Laravel's scheduler every minute:

```sh
cd /home/CPANELUSER/apps/retailpro-api && /path/to/php artisan schedule:run >> /dev/null 2>&1
```

For database-backed queued email/SMS notifications, either configure a supervised queue worker if the plan supports it, or add a once-per-minute cron job:

```sh
cd /home/CPANELUSER/apps/retailpro-api && /path/to/php artisan queue:work database --stop-when-empty --tries=3 --timeout=50 >> /dev/null 2>&1
```

After deployment, `https://api.example.com/up` should return HTTP 200. Set the dashboard's `NEXT_PUBLIC_API_URL` to `https://api.example.com/api` and rebuild/redeploy the dashboard. Set the storefront's API-base variable to the same URL in its own project. Keep `API_ALLOWED_ORIGINS` limited to the exact HTTPS origins serving those apps. Update payment-provider webhook URLs to the new API domain and verify them with the provider before testing live payments.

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

Check `http://127.0.0.1:8000/up` for the Laravel health response. The seeder creates the configured administrator, RBAC defaults, and Ghana standard tax rates (NHIL 2.5%, GETFund Levy 2.5%, VAT 15%); it does not add sample products or sales. GRA states that these rates apply separately to the same base under reforms effective 1 January 2026. Rates are editable in Settings and the idempotent seeder preserves existing edits. For an existing installation, run `php artisan db:seed --class=GhanaStandardTaxRatesSeeder` to add any missing defaults. The rates should be assigned only to applicable products. Source: [Ghana Revenue Authority – VAT reforms](https://gra.gov.gh/domestic-tax/tax-types/vat/). The seeder does not reset an existing admin password or reactivate a deactivated account.

The default queue driver is database-backed. Start a worker in a separate terminal to deliver customer SMS and email notifications:

```powershell
php artisan queue:work database --tries=3
```

The customer-message migration installs editable SMS and email defaults for order received, payment confirmed, order packed, out-for-delivery, and delivered events. Administrators can edit subjects, message bodies, and active status in Settings > Message templates. Available placeholders are `{sale_number}`, `{customer_name}`, `{total}`, `{currency}`, and `{delivery_status}`. Configure an enabled Hubtel SMS or SMTP integration before expecting delivery. SMTP passwords are stored encrypted and are never returned by the API. The test-email endpoint sends a real message to the supplied recipient.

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

The staff sales register at `GET /api/sales` supports search (`q`), payment status, source, delivery status, and date-range filters. `GET /api/sales/{id}` returns sale lines, payment tenders, return history, and refund status. Delivery operators can load active rider accounts from `GET /api/delivery/riders`, advance eligible marketplace/storefront orders through the delivery sequence, and assign carrier tracking. Create partial returns through `POST /api/sales/{id}/returns`; complete pending refunds through `POST /api/refunds/{id}/complete` after the cash or provider transfer is processed.

Workforce profiles are linked to existing staff accounts through `/api/employees`; department records are managed through `/api/departments`. Managers manage shift definitions and assignments through `/api/shifts` and `/api/shift-assignments`; employees can view their own assignments. Overlapping assignments, including overnight shifts, are rejected. Clock-in may reference a scheduled assignment, which is marked completed after clock-out. Staff can clock themselves in and out through `/api/attendance/clock-in` and `/api/attendance/clock-out`; the API calculates worked minutes from server timestamps and prevents duplicate open records.

Inventory stock is location-aware, including separate balances for product variants. Read balances through `GET /api/inventory/stock`; create a transfer through `/api/inventory/transfers`, approve it to reserve product or variant stock at the source, dispatch it, and record one or more receiving batches. Short receipts require a discrepancy note when finalized. Purchase orders are assigned to a location, support product variants, and create GRN records on receipt. The migration seeds the primary location and backfills existing aggregate product stock into location balances. Stock counts use `/api/inventory/stock-counts`: count product or variant lines, submit them, then have a different authorized user approve them to post variances. Approval rejects stock that changed since counting so users must recount before posting. Direct/count adjustments and finalized transfer shortages create durable accounting events using unit-cost snapshots from the adjustment or transfer dispatch; configure `stock_adjustment_gain`, `stock_adjustment_loss`, and `inventory_transfer_variance` posting rules. Missing/zero cost remains a visible pending event. Offline shortages are tracked separately and reviewed through `/api/inventory/offline-conflicts`.

Administrators manage active stores and warehouses through `GET /api/locations`, `POST /api/locations`, and `PATCH /api/locations/{id}`. There must always be one active primary location; deactivating or demoting the current primary requires promoting another location first.

The accounting journal API is under `/api/accounting`: configure ledger accounts, non-overlapping fiscal periods, and cost centres; create balanced draft journals; and post them in an open period. Posted journals cannot be edited or deleted, only reversed into an open period. Paid sales, payroll, purchase receipts, completed sale returns, stock-count/direct adjustments, and transfer shortages can post automatically when their event-specific rules and an open fiscal period are configured; incomplete postings remain visible under `/api/accounting/posting-events` and can be retried after setup is corrected. Trial balance, income statement, balance sheet, general ledger, budget-versus-actual, cash-flow, current inventory valuation, and tax-return summary reports are available under `/api/accounting/reports`.

Manual journals must be posted by someone other than their creator. Recurring journal templates support monthly, quarterly, and annual periods at `/api/accounting/recurring-journals`; the scheduled `accounting:generate-recurring-journals` Artisan command checks due schedules daily at 00:05 in the application timezone. `POST /api/accounting/recurring-journals/{id}/generate` can also create the next due journal as a draft; it still requires independent approval. Each generated entry must fall in an open fiscal period, otherwise generation fails and is reported for correction. Templates can be paused or resumed with `PATCH /api/accounting/recurring-journals/{id}`. Journal support documents can be uploaded as PDF, PNG, or JPEG files at `/api/accounting/journals/{id}/attachments`; files are private and downloaded through the authenticated attachment endpoint.

Create a bank account at `POST /api/accounting/bank-accounts` and link it to an active asset ledger account with the same currency. Import a CSV or OFX statement using `POST /api/accounting/bank-accounts/{id}/statements/import`; CSV headers must include `transaction_date` (or `date`) and signed `amount`, with optional `reference` and `description`. Supply the statement reference, date range, opening balance, and closing balance in the request. Imports attempt exact date, currency, and amount matches against posted lines in the linked ledger account. Review remaining unmatched lines at `/api/accounting/bank-statements/{statementId}`, match them to posted journal lines, then reconcile. Reconciliation is blocked until every line is matched and opening balance plus statement movements equals the closing balance. Download an authenticated CSV of imported statement lines and their match details from `GET /api/accounting/bank-statements/{statementId}/export`. Bank account numbers are masked in API responses.

The cash-flow report classifies posted movements through ledger account metadata. Mark bank, till, and other cash-equivalent asset accounts with `is_cash_equivalent: true`; set `cash_flow_category` to `operating`, `investing`, or `financing` on their non-cash counterpart accounts. Movements whose counterpart accounts are missing a single consistent classification are reported as `unclassified`, not silently assigned to an activity.

Create supplier bills at `POST /api/accounting/supplier-bills` against a purchase order with received goods, referencing receipt-item IDs and quantities. A received quantity cannot be billed more than once. Bills snapshot the purchase order currency and exchange rate, compute their subtotal from the received unit costs, and accept a separately supplied tax total. A different authorized staff member must approve each bill. Configure `supplier_bill_approved` posting rules for goods-received-not-invoiced, recoverable purchase tax, and accounts payable. Record full or partial payments at `/api/accounting/supplier-bills/{id}/settlements`; settlement dates must be in an open fiscal period and the payment ledger account must be an active same-currency asset account. Configure `supplier_bill_settled` rules for accounts payable and supplier payment. Supplier debit notes can be drafted and approved independently at `/api/accounting/supplier-bills/{id}/debit-notes`; the adjustment account must be active and in the bill currency, and the same user cannot create and approve a note. Configure `supplier_debit_note_approved` rules to reduce accounts payable and credit the selected adjustment account. `GET /api/accounting/reports/payables-aging` returns current, 1–30, 31–60, 61–90, and over-90-day outstanding balances grouped by currency, net of completed settlements and approved debit notes. Bill, debit-note, and settlement posting events are retained and can be retried if posting rules or periods are corrected.

Fixed assets are managed at `/api/accounting/fixed-assets`. Register a draft with its acquisition date, cost, residual value, useful life, depreciation method, currency, ledger accounts and optional cost centre; the acquisition-date exchange rate is snapshotted. Another authorized user must approve it, which posts the acquisition journal in an open fiscal period. Monthly depreciation runs are created at `/api/accounting/fixed-assets/depreciation-runs` with a month-end `period_end`; straight-line is calculated by useful life, while reducing-balance uses an annual decimal rate (for example `0.20` for 20%). Runs catch up depreciation due since the prior run, post the expense and accumulated-depreciation journal, and cannot be duplicated for a month. Dispose of an active asset at `/api/accounting/fixed-assets/{id}/dispose` with proceeds and same-currency asset, gain, and loss accounts; the system posts the proceeds, clears cost and accumulated depreciation, and records the gain or loss. All acquisition, depreciation, and disposal dates must be in open fiscal periods.

Initial opening balances can be entered as a balanced draft at `POST /api/accounting/periods/{id}/opening-balances` and must be independently approved; this is blocked if earlier posted ledger history exists. For annual periods, prepare closing entries at `POST /api/accounting/periods/{id}/year-end-close` with the base-currency retained-earnings account, then have another user post the draft and close the period. Closing resets income and expense account balances using their base-currency carrying values, preserves the period's income-statement and budget results, and creates the next annual open period. Once the close draft is created, the period is frozen against additional journals and reversals.

Create foreign-currency revaluation drafts at `POST /api/accounting/currency-revaluations` with an `as_of` date, an active base-currency FX gain income account, and an FX loss expense account. The system compares posted foreign-currency asset/liability balances with effective-dated exchange rates, creates a balanced draft journal and itemized audit trail, and requires a different authorized user to post the journal. One revaluation run is allowed per date. This is a manual workflow; review rates and revalue before closing periods where required by the accounting policy.

Configure inventory valuation ledger accounts with `PUT /api/accounting/inventory-valuation/settings` and `ledger_account_ids`. `GET /api/accounting/reports/inventory-valuation` compares current on-hand stock valued at current product/variant `cost_price` with posted balances in the selected base-currency asset accounts; `alert` is true for any difference or unpriced stock. The `accounting:reconcile-inventory-valuation` command stores one reconciliation per day, and the scheduler runs it daily at 00:10 in the application timezone. Review history at `/api/accounting/reports/inventory-valuation/reconciliations`. This is a current-cost comparison, not historical FIFO/average-cost valuation.

`GET /api/accounting/reports/tax-return?period_start=YYYY-MM-DD&period_end=YYYY-MM-DD` summarizes stored tax-rate breakdowns for paid sales and completed returns in the selected period, converted to base currency. The report is for review/export only; GRA E-VAT submission remains deliberately blocked until the company supplies official specifications and credentials. Confirm accounting policies, tax treatments, exchange rates, and configured posting accounts with the company's accountant before production use.

Currency setup is available under `/api/currencies`: configure active currencies, effective-dated manual exchange rates against the single base currency, and the base currency before financial transactions exist. POS bootstrap exposes active currencies and converted catalog prices. Sales and payments retain their original amounts, snapshot their effective rates, and record base-currency totals; split payments may use different active currencies when the converted amounts reconcile exactly. Cashier cash-up reports base-currency equivalents. POS currently supports two-decimal currencies; payment providers may impose additional currency restrictions.

Payroll APIs are under `/api/hr/payroll`: accountants can configure effective-dated fixed or percentage deduction/contribution rules, create draft runs from employee pay frequencies and base salaries, approve runs, and record one payout per employee in any active currency. `base_salary` is treated as the amount for one configured pay period; employees without a matching pay frequency are excluded. Payroll is calculated in the configured base currency. Rules are intentionally configurable rather than embedding statutory rates. Confirm tax, pension and other statutory calculations with the business accountant and applicable authorities. Employee salary fields are hidden from staff without payroll-view permission. Paid runs create pending accounting events until balanced `payroll_paid` posting rules and an open fiscal period are configured.

Loyalty points are configured at `/api/loyalty/program`; when enabled, linked customers earn the configured points per base-currency unit on paid sales. Set `redemption_points_per_base_currency` above zero to enable checkout redemption; `POST /api/sales` accepts `points_to_redeem` for a linked customer, and records the value as a payment tender (not a tax discount). Returns split the refunded amount between the original loyalty tender and the selected cash/card/mobile-money method, restore redeemed points, and reverse earned points proportionally after all refund tenders complete. Configure an accounting posting rule for `payment_loyalty_redemption` against the loyalty liability account; without it, the accounting event remains pending. Authorized staff can view the immutable ledger or make reasoned manual adjustments under `/api/customers/{customer}/loyalty`. Redemption is disabled by default; confirm the point valuation and liability treatment with the business accountant.

## Website cart and checkout API

The public cart API is under `/api/store/v1` and does not use staff login. Start with `GET /api/store/v1/cart`; keep the returned `data.cart_token` and send it as `X-Cart-Token` on later cart requests. Add, update, and remove items under `/cart/items`; save billing and shipping addresses with `PUT /cart/customer`; apply or remove coupons under `/cart/coupon`. Coupon codes are case-insensitive, and active dates, minimum spend, maximum discount, and global/per-customer redemption limits are checked. Redemptions count when payment succeeds, not when a cart is created.

Use `GET /cart/shipping-rates` after setting a shipping address. Zones must match both configured region and postal-code constraints, and rates are filtered by the cart's total shippable weight. Select an available rate with `POST /cart/shipping-rate`, passing its `method_code` and `zone_rate_id`; the selected rate is cleared if later cart or address changes make it unavailable. Free-delivery thresholds are applied to the merchandise subtotal.

`POST /checkout` creates a pending marketplace sale, stores the customer and addresses, and deducts stock. The response includes a `tracking_token`; initialize payment separately through `POST /api/marketplace/orders/{trackingToken}/payment` with the configured `X-Marketplace-Key`. That marketplace API key is server-to-server only and must not be exposed in browser code. Configure `MARKETPLACE_API_KEY` and a payment-provider integration before enabling live checkout. Checkout calculates coupon discounts before tax and retains the coupon on the sale; successful payment records one coupon redemption. Expired cart tokens return a validation error and must not be reused.

## Versioned storefront and channel API

Manage storefront/marketplace channels at `/api/admin/sales-channels`. Each channel is bound to an active stock location, currency, optional price list, safety-stock threshold, and sandbox/live flag. Publish products individually at `/api/admin/sales-channels/{channel}/products/{product}`. Create a scoped client under `/api/admin/sales-channels/{channel}/clients`; the generated secret is shown once, stored only as a hash, and can be rotated or revoked. Optional IP and origin restrictions and per-client rate limits are enforced and requests are retained in the channel request log.

The versioned API is under `/api/integration/v1`; its OpenAPI document is `GET /api/integration/v1/openapi.json`. Integration requests send `X-API-Key-Id` and `X-API-Key-Secret`. Supported scopes include `catalog:read`, `availability:read`, `orders:read`, `orders:write`, `customers:write`, and `sync:read`. Products, categories, prices, and available-to-promise stock are scoped to published products and the client's channel. `POST /orders` validates current channel prices/taxes, reserves inventory, matches the customer to the shared KBMS record, and is idempotent by external order ID and payload. The same order can initialize payment through a configured provider, read its verified transaction status, be cancelled before fulfilment, or request a return. A channel order's reservation becomes a physical stock deduction when staff dispatch it through the existing delivery workflow; carrier and tracking details are recorded with the shipment status.

Signed channel webhooks use an encrypted per-subscription secret, event IDs, HMAC-SHA256 signatures, queued delivery, bounded backoff, dead-letter status, and administrator replay at `/api/admin/sales-channels/{channel}/webhook-deliveries/{delivery}/replay`. Webhook targets must use HTTPS and public addresses; redirects and private/reserved IP destinations are rejected. Marketplace-specific adapters, channel migration tooling, basket promotions/loyalty evaluation, and multi-location allocation rules remain to be implemented before the channel requirements are acceptance-complete.

Managers configure leave types through `/api/leave-types`; staff submit requests to `/api/leave-requests`, and authorized managers review them through `/api/leave-requests/{id}/review`. Requests use inclusive calendar days and may not overlap other pending or approved leave. A manager cannot review their own request. Annual leave allowance values are informational only; accrual, balance tracking, and payroll deduction are not implemented.

Sale returns on paid Paystack orders can initiate an automatic provider refund through `POST /api/refunds/{id}/complete`. The original refund remains pending while Paystack reports pending settlement and becomes completed when the API reports processed/success/completed. Cash refunds are not allowed for online sales. Hubtel automatic refunds are currently blocked until the merchant refund API is confirmed.

Sent Hubtel SMS notifications can be checked through `POST /api/admin/notifications/{id}/refresh-sms-status`. The provider result is retained inside the notification's JSON data for audit and dashboard display. SMS delivery receipt support depends on the deployed Hubtel environment exposing message-status lookup.

GRA E-VAT submission readiness is available through `/api/sales/{sale}/tax-submissions`, `/api/tax-submissions`, and `/api/tax-submissions/{submission}/submit`. Drafts snapshot the sale, customer, totals, line items, and tax breakdown. Submission attempts are recorded and explicitly blocked until GRA's official registration, credentials, and API specification are provided; the backend does not claim or simulate a live GRA acceptance.
