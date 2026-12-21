# RetailPro Cloud

RetailPro Cloud is a single-business provisions-store management workspace with multiple stock locations. The Next.js dashboard provides a live sales, stock, and transaction overview; a Laravel 12 API is the source of truth for staff authentication, products, stock movements, checkout, customers, tax settings, reports, and marketplace orders.

## Run locally

Requirements: Node.js 22+, pnpm, PHP 8.2+, Composer, MySQL 8+, and PHP's PDO MySQL extension. PDO SQLite is only needed for the current fast test suite and the future desktop application's separate local database.

### Laravel API

```powershell
cd backend
Copy-Item .env.example .env
```

Create an empty MySQL database (use the same database name that you set as `DB_DATABASE` in `.env`):

```powershell
mysql -h 127.0.0.1 -P 3307 -u root -p -e "CREATE DATABASE retailpro CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;"
```

Set `DB_HOST`, `DB_PORT`, `DB_DATABASE`, `DB_USERNAME`, and `DB_PASSWORD` in `backend/.env` to match your MySQL server. This machine's MySQL server uses port `3307`; the checked-in `.env.example` now reflects that. Set `RETAILPRO_SEED_ADMIN_EMAIL`, `RETAILPRO_SEED_ADMIN_NAME`, and a unique `RETAILPRO_SEED_ADMIN_PASSWORD` of at least 16 characters. `php artisan migrate --seed` creates the administrator, RBAC records, and editable Ghana standard tax-rate defaults; it does not add sample products or sales. Configure `MARKETPLACE_API_KEY` before connecting the website, and set `API_ALLOWED_ORIGINS` to the comma-separated dashboard and website origins.

```powershell
composer install
php artisan key:generate
php artisan migrate --seed
php artisan serve --host 127.0.0.1 --port 8000
```

The seeder creates the configured active admin account, reusable RBAC defaults, and standard Ghana VAT defaults: NHIL 2.5%, GETFund Levy 2.5%, and VAT 15%. GRA says these are calculated independently on the same base under the VAT reforms effective 1 January 2026. The rate records are created only when their codes do not already exist, so rerunning the seeder preserves administrator edits. They remain editable in Settings and must be assigned to applicable products; exempt and zero-rated products should be configured accordingly. Source: [Ghana Revenue Authority – VAT reforms](https://gra.gov.gh/domestic-tax/tax-types/vat/). The seeder never resets an existing account's password or activates a deactivated account. Confirm the Laravel health endpoint responds at `http://127.0.0.1:8000/up`; it does not require authentication. Do not create a SQLite database for the backend server.

The current PHPUnit configuration uses an in-memory SQLite database for fast isolated tests. Run it from `backend` with `php vendor\phpunit\phpunit\phpunit`. Use a separate MySQL test database when validating MySQL-specific behavior; never point tests at a database containing data you need.

### Optional Redis for cache and queues

MySQL remains the source of truth. Redis can be enabled for Laravel cache and queued jobs once a Redis server and PHP's `phpredis` extension are available. For local development with Docker Desktop, start Docker and run:

```powershell
docker run --name retailpro-redis --restart unless-stopped -p 127.0.0.1:6379:6379 -v retailpro-redis-data:/data -d redis:7-alpine redis-server --appendonly yes
```

In `backend/.env`, set `REDIS_CLIENT=phpredis`, `CACHE_STORE=redis`, and `QUEUE_CONNECTION=redis`; keep `REDIS_HOST=127.0.0.1` and `REDIS_PORT=6379`. Check the PHP extension with `php -m | Select-String redis`, then verify connectivity with `php artisan cache:clear` and run a worker using `php artisan queue:work redis --tries=3 --backoff=5`. Do not switch production queues until the Redis service, PHP extension, worker supervision, persistence, and failure/retry behavior are validated. Database-backed cache and queues remain the local defaults until then.

### Dashboard

From the repository root:

```powershell
Copy-Item .env.example .env.local
pnpm install --frozen-lockfile
pnpm dev
```

The default API URL is `http://127.0.0.1:8000/api`; override it with `NEXT_PUBLIC_API_URL` in `.env.local`. Open `http://localhost:3000/pages/auth/login` and sign in with the seeded staff account. Dashboard access requires a valid API token.

The authenticated Reports screen at `/reports` summarizes date-filtered sales, tax, cashier totals, top products, low stock, and products expiring within 30 days.

The Accounting screen at `/accounting` shows the income statement, balance sheet, and trial balance; lets authorized staff maintain ledger accounts and fiscal periods; creates and posts balanced journal drafts; configures automatic posting rules; and retries pending accounting events. Its Revaluation & tax tab prepares independently approvable foreign-currency revaluation journals, compares inventory at current cost with configured ledger balances, saves inventory accounts for scheduled daily checks, and summarizes sales tax and completed return credits. Its Payables & assets tab creates supplier bills from goods receipts, supports independent bill approval and settlement, shows AP aging, registers and approves fixed assets, and runs month-end depreciation. The Recurring & year-end tab manages journal schedules, generates due drafts, and prepares year-end closing journals that must be independently posted before a fiscal year is closed. Journal entries can also hold PDF/image supporting documents. The Bank reconciliation tab links ledger accounts, imports CSV/OFX statements, matches statement lines to posted entries, and reconciles verified statements. Tax reports do not submit returns to GRA.

Administrators use the same login and open `/settings`. The **Start here** tab presents the recommended setup sequence, with direct links to store locations, tax and currency, staff, role permissions, integrations, and product setup. Administrators can also create or deactivate staff accounts, set initial passwords, maintain employee profiles and departments, assign primary and additional roles, configure role permissions, and manage store locations, tax rates, currencies, and exchange-rate history. New staff passwords must be at least 12 characters. Confirm tax rates with the business accountant or GRA; E-VAT submission remains a manual external process until official integration details are provided.

## API

All staff routes use Laravel Sanctum bearer tokens. Sign in with `POST /api/auth/login`; send the returned token as `Authorization: Bearer <token>`. `POST /api/auth/logout` revokes the current token. Staff accounts are created by an administrator; public staff registration is disabled.

## Data model and modules

The Laravel backend uses MySQL and serves one business per installation; it has no SaaS subscriptions, billing plans, or tenant accounts. The future desktop app is planned to use a separate local SQLite database for offline order queuing and synchronization to the backend when online; that sync workflow is not implemented yet. Optional store locations are branches or warehouses within the same business. The schema covers configurable RBAC, catalog/e-commerce, inventory batches and locations, procurement, sales/refunds, delivery, workforce, finance, and provider integrations. See [backend/docs/DATA_MODEL.md](./backend/docs/DATA_MODEL.md) for table groups, relationships, configuration boundaries, and migration notes.

Role permissions use slugs such as `inventory.stock.update`. Admins can inspect and enable modules, inspect/create roles, grant/revoke permissions, and assign roles through `/api/admin/modules`, `/api/admin/permissions`, `/api/admin/roles`, and the corresponding role/user update routes. Disabled modules deny all their API permissions; the administration module cannot be disabled through the API. Login and `/api/auth/me` responses include active roles and permissions for permission-aware navigation. Seed reusable defaults with `php artisan db:seed --class=RbacSeeder`; it adds baseline grants without removing custom grants or changing module enablement.

| Area | Routes |
| --- | --- |
| Account | `POST /auth/login`, `GET /auth/me`, `POST /auth/logout` |
| Dashboard | `GET /dashboard` |
| Products | `GET, POST /products`, `GET, PUT, PATCH, DELETE /products/{id}` |
| Product catalog tools | `/catalog/brands`, `/catalog/categories`, `/catalog/tags`, `/catalog/brands/{id}/logo`, `/catalog/categories/{id}/image`, `POST /products/{id}/media`, `/admin/product-reviews` |
| External catalog integration | `/integration/v1/products`, `/integration/v1/products/batch`, `/integration/v1/categories`, `/integration/v1/brands`, `/integration/v1/tags`, `/integration/v1/products/{id}/media` |
| Inventory | `GET /inventory/stock`, `GET /inventory/movements`, `POST /inventory/adjustments`, `/inventory/transfers`, `/inventory/stock-counts` |
| Locations | `GET, POST /locations`, `PATCH /locations/{id}` |
| Administration | `/staff`, `/employees`, `/departments`, `/admin/roles`, `/admin/roles/{id}/permissions`, `/admin/users/{id}/roles`, `/admin/modules` |
| Checkout and offline sync | `GET, POST /sales`, `GET /sales/{id}`, `POST /sales/{id}/cancel`, `POST /sales/{id}/returns`, `POST /refunds/{id}/complete`, `GET /pos/bootstrap`, `POST /sync/offline-sales` |
| Customers and staff | `/customers` and administrator-managed `/staff` |
| Workforce | `/departments`, `/employees`, `/attendance`, `POST /attendance/clock-in`, `POST /attendance/clock-out` |
| Scheduling and leave | `/shifts`, `/shift-assignments`, `/leave-types`, `/leave-requests`, `POST /leave-requests/{id}/review` |
| Suppliers and purchasing | `/suppliers`, `/purchase-orders`, `/purchase-orders/{id}/send`, `/purchase-orders/{id}/receive` |
| Delivery | `GET /delivery/riders`, `PATCH /sales/{id}/delivery`, `POST /sales/{id}/mark-paid` |
| Returns and refunds | `POST /sales/{id}/returns`, `POST /refunds/{id}/complete` |
| Cashier shifts | `GET, POST /cashier-shifts`, `POST /cashier-shifts/{id}/close`, `POST /cashier-shifts/{id}/movements` |
| Tax and reports | `/tax-rates`, `GET /reports/sales`, `GET /reports/inventory` |
| GRA E-VAT submission readiness | `POST /sales/{id}/tax-submissions`, `GET /tax-submissions`, `POST /tax-submissions/{id}/submit` |
| Website | `GET /marketplace/products`, `POST /marketplace/orders`, `GET /marketplace/orders/{trackingToken}` |
| Admin integrations and notifications | `/admin/integrations`, `/admin/integrations/{id}/send-test-email`, `/admin/notification-templates`, `/admin/notifications`, `POST /admin/notifications/{id}/retry`, `POST /admin/notifications/{id}/refresh-sms-status` |
| Online payments | `POST /marketplace/orders/{trackingToken}/payment`; public provider callbacks at `/webhooks/payments/{paystack|hubtel_checkout}/{code}` |

Product CSV import accepts the RetailPro template and common WooCommerce export headers for prices, stock, categories, brands, and tags. Remote image URLs are not fetched and variation rows are reported for separate variant setup. Upload images through the product editor or authenticated media endpoints. Run `php artisan storage:link` and ensure the public disk is writable for uploaded images to be served. Storefront review submission is rate-limited and held for moderation at `POST /api/store/v1/products/{id}/reviews`; only approved reviews are returned by its GET route. The channel Integration API is documented at `GET /api/integration/v1/openapi.json`; API clients are channel-scoped and use `X-API-Key-Id` and `X-API-Key-Secret`. Staff manage channel clients, published products, webhook subscriptions, and delivery retries in Settings → API & webhooks.

Inventory balances are maintained per product and location, while `products.stock` remains a synchronized aggregate for existing clients. The migration backfills existing stock into the active primary location. POS, marketplace checkout, returns, purchase receipts, and adjustments update the selected location balance and aggregate together. Purchase receipts create GRN records. Transfers move through requested, approved (source quantity reserved), in-transit (dispatched stock leaves the source), and received; partial receipts and documented discrepancies are supported. Movement history records the location and post-movement balance.

POS sales lock product rows, validate available stock at the selected location, calculate configured per-product tax rates, reconcile cash/mobile-money/card or split-payment totals, save invoice lines, and write inventory movements in one database transaction. Inventory adjustment types enforce their direction: purchases and returns add stock; damage and expiry remove stock; general adjustments may go either way. Marketplace routes require the `X-Marketplace-Key` header and are disabled until `MARKETPLACE_API_KEY` is configured. Website orders reduce available stock at the primary location and receive a tracking token; cancelling a pending order restores stock once. Delivery updates must follow `pending → packed → out_for_delivery → delivered`.

The staff sales register at `GET /api/sales` supports `q`, `status`, `source`, `delivery_status`, `from`, and `to` filters. `GET /api/sales/{id}` includes sale items, payment tenders, return history, and refund status. Delivery staff can fetch active riders from `GET /api/delivery/riders`; returns are created at `POST /api/sales/{id}/returns` and pending refunds are completed through `POST /api/refunds/{id}/complete`.

POS clients bootstrap a server-stored catalog snapshot through authenticated `GET /api/pos/bootstrap`. Offline sync sends its `catalog_snapshot_id`, a stable UUID `client_order_id`, item IDs/quantities, the client completion timestamp, and actual payment lines to `POST /api/sync/offline-sales`. The server uses the saved snapshot prices and tax rules, so later catalog changes do not reprice a completed offline sale. It records the sale once even if current location stock is insufficient, allows the resulting balance to go negative, and creates a reviewable stock-conflict record. Replaying the same payload returns the original sale and conflicts; reusing the UUID with different details returns `409`. Managers can review and resolve exceptions through `/api/inventory/offline-conflicts`; resolving an exception records the review note and does not silently alter stock. The separate desktop SQLite queue and its user interface are still client work.

Staff can create partial returns against paid POS sales or verified online paid sales. Returned quantities cannot exceed the original sale after accounting for earlier returns. Each line records whether goods are restocked. Manual refund completion records a transfer that staff confirms already occurred. Paystack online refunds are initiated through the Paystack Refund API when the refund is completed; provider-pending refunds remain pending until provider settlement is confirmed. Hubtel refunds are explicitly blocked until the merchant refund API is confirmed. Paystack and Hubtel completion remain provider-specific.

Cashiers must open a shift before completing POS sales. Cash payments, completed cash refunds, and recorded drawer cash-in/cash-out movements are attributed to the shift. Closing records the counted cash, expected cash, variance, and closing user; expected cash is opening float plus cash sales and cash-in, less cash refunds and cash-out. Cashiers can view and close only their own shifts; managers and administrators can review and close any shift.

Employee profiles and departments are managed separately from staff login accounts. Admins/managers can link profiles to existing users and maintain department, job, employment, pay, and emergency-contact details. Managers create shift definitions, assign active staff, and review schedules; overlapping shifts are rejected, including overnight shifts. Employees can view their own schedule. Staff clock in/out for themselves; managers/admins can review attendance records. Duplicate open attendance records are prevented, scheduled shifts can be linked to clock-ins, and worked minutes are calculated server-side from clock times less recorded breaks.

Managers configure active leave types and review staff leave requests. Staff submit requests for inclusive calendar-date ranges; overlapping pending or approved leave is rejected, and managers cannot approve their own request. Annual leave allowances are stored on leave types for policy visibility; automatic accrual, balance tracking, and payroll deductions are not implemented.

API responses use a `data` envelope. Validation errors use Laravel's standard `422` response. List endpoints accept `per_page` from 1 to 100 (default 25); malformed filters and invalid sales date ranges return `422`. Bearer tokens expire after eight hours by default; change `SANCTUM_EXPIRATION` to adjust the lifetime. Staff account management is admin-only, while catalog, inventory, supplier, purchase, tax, report, and delivery operations are restricted by their assigned permissions. Deactivated accounts lose their existing tokens.

Products support SKU/barcode lookup, units of measure, expiry dates, and per-product tax settings. Stock counts capture location-specific quantities, require every line to be counted, and post variances only after approval by a different authorized user. Check `/api/reports/sales` for daily totals, cashier performance, top products, and tax collected; `/api/reports/inventory` and `/api/dashboard` expose low-stock and near-expiry warnings.

The API is implemented in [backend/routes/api.php](./backend/routes/api.php). Generate the complete route list with `php artisan route:list --path=api` from the backend directory. Run the focused API suite from `backend` with `php vendor\phpunit\phpunit\phpunit tests\Feature\RetailApiTest.php`.

## Payment and messaging integrations

Administrators with integration permissions configure providers in Settings → Payments & messaging or through `/api/admin/integrations`. These are shared business settings for this single-business installation, not personal payment accounts. Provider secrets are encrypted at rest and never returned by the API. Enable an integration and make it the default for its category; updates can replace credentials without exposing the saved values. The enabled default payment provider is the one advertised by `GET /marketplace/payment-provider` to the server-side storefront. Its fee disclosure is required before it can be enabled and is displayed before the shopper places an order; it is informational and does not add a surcharge to the sale total.

- Paystack (`driver: paystack`): configure a secret key (the public key is optional for the hosted redirect flow), GHS currency, accepted channels, and the storefront return URL ending in `/checkout/complete`. Use an `sk_test_...` key in test mode and an `sk_live_...` key in live mode; the dashboard offers a connection test. Register the integration's `webhook_url` in the Paystack dashboard. Both the return page and signed `charge.success` webhook verify the reference server-to-server before a sale is marked paid; the order's expected amount and currency are checked, and duplicate settlement is idempotent.
- Hubtel Checkout (`driver: hubtel_checkout`): configure `api_id` and `api_key`, plus `configuration.collection_account`, `return_url`, and `cancellation_url`. The callback URL is provided by the integration response. Hubtel production callbacks are not trusted as proof of payment; the backend reconciles the reference with Hubtel's transaction-status API before settlement. Configure source-IP allowlisting at the public ingress/network layer using Hubtel's current guidance.
- ExpressPay (`driver: expresspay`): configure the merchant ID and API key, `configuration.account_number`, a storefront return URL ending in `/checkout/complete`, and the account-specific `fee_disclosure`. Test mode uses ExpressPay's sandbox; live mode uses production. The backend submits an invoice, redirects the shopper to hosted checkout, then queries the returned token server-to-server and checks token, order ID, amount, and currency before settlement. The public ExpressPay merchant material documents card/mobile-money support, invoice submit, hosted checkout, and token query, but does not publish a merchant acquiring fee schedule or a signed payment webhook. Obtain current rates and any callback specification from ExpressPay/the merchant agreement. The public site's GHS 10 cap is for select consumer Visa money transfers, not the merchant checkout API, and is not used as a checkout fee.
- Hubtel SMS (`driver: hubtel_sms`): configure `client_id`, `client_secret`, and `configuration.sender_id` with an approved sender ID. Administrators can send a deliberate test message using `/api/admin/integrations/{id}/send-test-sms`; this sends a real SMS and may incur provider charges. Sent SMS records with a Hubtel message ID can be refreshed through `/api/admin/notifications/{id}/refresh-sms-status`; the provider result is stored as `delivery_status`, raw status, check time, and provider response in notification data.
- SMTP email (`driver: smtp`): configure `host`, `port`, `username`, `password`, `encryption` (`tls`, `ssl`, or `none`), `from_address`, and `from_name` through `/api/admin/integrations`. SMTP secrets are encrypted at rest and never returned by the API. Test delivery through `/api/admin/integrations/{id}/send-test-email`; it sends a real email.
- Customer notification templates: administrators manage templates with `/api/admin/notification-templates`. Create one template per channel (`sms` or `email`) for supported event codes `marketplace_order_created`, `payment_confirmed`, `delivery_packed`, `delivery_out_for_delivery`, and `delivery_delivered`. Variables are `{sale_number}`, `{customer_name}`, `{total}`, `{currency}`, and `{delivery_status}`; email templates also require a subject. Successful order creation, payment confirmation, and delivery transitions queue each configured channel through its enabled default provider. View delivery records at `/api/admin/notifications`; admins can retry failed messages at `/api/admin/notifications/{id}/retry`. Run `php artisan queue:work database --tries=3` to process the database queue.

Website checkout initialization uses `POST /api/marketplace/orders/{trackingToken}/payment` with the marketplace API key. The server-only storefront verifies provider returns through `POST /api/marketplace/orders/{trackingToken}/payment/verify`; only a Paystack reference or ExpressPay token associated with that order can be verified. ExpressPay settlement currently relies on the shopper returning to the storefront so the backend can query the token; no public webhook spec was found. Configure a reachable `APP_URL` for Hubtel callbacks, a valid Laravel `APP_KEY`, and production provider credentials before enabling live checkout. Use provider sandbox/test mode during setup. Paystack's documented API flow is [transaction initialization](https://paystack.com/docs/api/transaction/), [server-side verification](https://paystack.com/docs/payments/verify-payments/), and [signed webhooks](https://paystack.com/docs/payments/webhooks/). ExpressPay references are its [merchant-direct API overview](https://expresspaygh.com/developers/docs/accept-payments/merchant-direct-api) and [official PHP SDK](https://github.com/expresspaygh/expresspay-php-sdk). Ask ExpressPay's [merchant integration team](https://expresspaygh.com/integrations) for current account-specific rates and any callback documentation. Current scope includes online payment initialization, verified callbacks, queued SMS/email notifications, workforce profiles/scheduling/leave/attendance APIs, Paystack refunds, SMS delivery-status refresh, and an idempotent API endpoint for desktop offline-order sync. Ghana standard tax defaults (NHIL 2.5%, GETFund Levy 2.5%, VAT 15%) are seeded from current GRA guidance; they are editable and are not automatically attached to every product, since tax treatment varies by supply. GRA E-VAT payload drafts and submission records are available, but live submission is deliberately blocked until GRA supplies the official credentials and API specification. Hubtel automatic refunds, the desktop SQLite queue, and user-facing sync conflict resolution still require further implementation and requirements.
