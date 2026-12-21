# RetailPro data model

RetailPro is one application installation for one business. It is **not SaaS**: there is no subscription, billing-plan, tenant, or organization-account model, and business records do not carry tenant/client discriminator columns. Optional `store_locations` are branches or warehouses belonging to that same business.

The Laravel backend uses MySQL as its server database. Schema changes are grouped by business domain in Laravel migrations. Module enablement is an installation-level feature toggle, not a subscription entitlement. The future desktop application may use a separate local SQLite database to queue orders while offline and synchronize them to this MySQL backend when connectivity returns. The server exposes an idempotent endpoint for syncing completed offline sales; the desktop queue and conflict-resolution workflow remain client responsibilities.

## Modules and tables

### Platform, identity and access control

- `users`: staff login, contact, active status, legacy role compatibility.
- `roles`, `permissions`, `role_permission`, `user_role`: reusable roles, granular resource/action rights, role-to-permission grants, staff assignments and optional assignment expiry.
- `modules`: named functional areas and enablement/order configuration.
- `personal_access_tokens`: Sanctum API tokens.
- `password_reset_tokens`, `sessions`: Laravel account/session support.
- `cache`, `cache_locks`, `jobs`, `job_batches`, `failed_jobs`: Laravel infrastructure.

Permissions use stable slugs such as `inventory.stock.update` and `sales.sales.view`; route middleware enforces those slugs. Disabled modules deny their permissions, including for administrators. The core `administration` module cannot be disabled through the API. The `admin` legacy role bypasses individual permission grants only for enabled modules. Default roles are examples, not hard-coded client policy. Administrators can view/enable modules, create roles, assign permissions, and grant staff roles through the `/api/admin` endpoints. Login and `/api/auth/me` responses expose the user's active roles and permissions for UI navigation. Re-running `RbacSeeder` adds baseline grants without removing client-specific grants or changing module enablement.

### Business configuration and audit

- `store_locations`: branch/warehouse identity, address, timezone and default currency.
- `settings`: typed, grouped business-installation configuration, with flags for public or encrypted values.
- `currencies`: ISO currency definitions, base currency, symbol, and supported precision.
- `exchange_rates`: effective-dated manual rate history, with rate snapshots retained on sales and payments.
- `tax_jurisdictions`, `tax_jurisdiction_tax_rate`: local tax areas and applicable rates.
- `audit_logs`: actor, module, action, auditable record, before/after JSON and request details.

Store identity, currency, timezone, tax, receipts and integrations should be configured here or in encrypted deployment secrets rather than scattered constants.

### Catalog and pricing

- `products`: core SKU, barcode, unit, prices, stock compatibility fields, expiry compatibility field, descriptions and web visibility.
- `categories`: hierarchical categories; `brands`: brand catalog.
- `product_tags`, `product_tag`: product labeling.
- `product_attributes`, `product_attribute_values`: filterable catalog attributes.
- `product_variants`, `product_variant_attribute_value`: sellable size/color/pack variants.
- `product_media`: product and variant images/media.
- `tax_rates`, `product_tax_rate`: configurable product taxes.
- `price_lists`, `price_list_items`: effective-dated retail, wholesale and customer pricing.
- `sales_channels`: storefront, POS or marketplace identity, stock location, price list, currency, safety stock, allocation rule, and encrypted connector configuration.
- `channel_product`: channel-specific product publication state.
- `channel_customers`: mapping from external customer IDs to the shared KBMS customer record.

### Inventory and procurement

- `inventory_movements`: append-only stock movement history, including unit-cost snapshots where the movement drives an accounting variance.
- `location_stock`: on-hand and reserved balance per location/product/variant.
- `product_units`, `product_unit_conversions`: reusable units and product-specific pack/carton/single conversion factors.
- `product_batches`: lot/serial, supplier, purchase reference, expiration and cost.
- `stock_reservations`: quantities reserved by carts, orders or other workflows.
- `stock_counts`, `stock_count_items`: draft/counting/submitted/approved counts for products or variants, per-line physical-count timestamps, and approved variances.
- `inventory_transfers`, `inventory_transfer_items`: location-to-location product or variant requests, reservations, dispatches, receipts, discrepancies, and dispatch-time unit-cost snapshots for shortage posting.
- `suppliers`, `supplier_products`: supplier records and supplier-specific item cost/lead times.
- `purchase_requisitions`, `purchase_requisition_items`: internal purchase requests and approvals.
- `purchase_orders`, `purchase_order_items`: supplier orders for products or variants and ordered/received quantities.
- `purchase_receipts`, `purchase_receipt_items`: auditable partial or complete product/variant receipts and optional batch association.

`location_stock` is authoritative for location-aware operations. The migration backfills legacy `products.stock` into the primary location; `products.stock` remains a synchronized aggregate for compatibility. Purchase receipts, adjustments, sales, returns and transfers update both values in one transaction. Movement records document each physical change; they should not be edited to repair balances. Stock counts require complete entries and independent approval before posting variances.

### Sales and customer commerce

- `customers`, `customer_addresses`: customer account, contact, billing and delivery destinations.
- `customer_groups`, `customer_group_customer`: reusable customer segmentation.
- `carts`, `cart_items`: guest or registered customer shopping sessions.
- `wishlists`: saved products.
- `product_reviews`: moderated customer product feedback.
- `coupons`, `coupon_redemptions`: time/usage-limited discount codes and their applications.
- `promotions`: configurable pricing/merchandising rules.
- `loyalty_accounts`, `loyalty_transactions`: points balance and immutable accrual/redemption history.
- `loyalty_program_settings`: enabled state, configurable base-currency earn rate, and optional redemption points per base-currency unit (zero disables redemption).
- `customer_accounts`, `customer_account_transactions`: credit limits, receivables, running customer balance and transaction history.
- `quotes`, `quote_items`: quotations that may be converted into a sale.
- `preorders`: advance orders with expected fulfillment and deposit.
- `sales`: POS, online and other-channel order/invoice header, customer and location snapshot, totals, payment state, addresses, currency, delivery compatibility fields, and optional unique client order ID/payload hash for idempotent desktop sync.
- `pos_holds`, `pos_hold_items`: cashier-owned suspended POS baskets with item identity snapshots and one-time conversion to a sale; holds do not reserve inventory.
- `sales.exchange_rate`, `sales.base_*`: transaction-time conversion snapshot and base-currency totals.
- `sale_status_events`: append-only order lifecycle history.
- `sale_items`: product/variant, sold quantity, price/tax and unit-cost snapshots.
- `sale_payments`: tender lines preserving original amount/currency and exchange-rate/base-amount snapshots.
- `sale_returns`, `sale_return_items`: completed-return timestamp, returned items, condition and refund basis.
- `refunds`: refund tender, reference, provider response and processing status.

An order is represented by one `sales` record regardless of sales channel; `source` distinguishes POS, website, marketplace, and future channels. Sale item names, price, tax and address snapshots preserve historical receipts even when catalog/customer data changes.

### Fulfillment and delivery

- `delivery_zones`, `delivery_methods`, `delivery_zone_rates`: delivery coverage, services and prices.
- `rider_profiles`: rider-specific vehicle, availability and latest location.
- `shipments`: delivery workflow, assignment, tracking, COD and fulfillment timestamps.
- `delivery_status_events`: append-only tracking/status history and location events.
- `delivery_proofs`: recipient, confirmation code, signature/photo metadata and notes.

### Workforce and attendance

- `departments`, `employee_profiles`: organization structure, job and employment data.
- `shifts`, `shift_assignments`: reusable work periods and scheduled staff.
- `attendance_records`: clock-in/out, breaks, worked time and optional location capture.
- `leave_types`, `leave_requests`: leave policy and approvals.
- `payroll_rules`: configured fixed/percentage employee deductions and employer contributions with effective dates.
- `payroll_runs`, `payroll_run_items`: draft/approved/paid payroll calculations, earnings, deductions, employer contributions and currency snapshots.
- `payroll_payouts`: employee payout method, original currency and amount, converted base amount and payment reference.

The API supports shift definitions/assignments with overlap protection, employee clock-in/out linked to assignments, and leave-type/request/review workflows. Leave request duration currently counts inclusive calendar days. Leave allowance accrual and balance tracking are not implemented.

Authentication remains on `users`; employee-specific and potentially sensitive HR data lives in the HR module.

### Cash, expenses and accounting

- `cash_accounts`: till, petty-cash and other cash control accounts.
- `cashier_shifts`: opening float, expected/count totals and cashier reconciliation.
- `cash_movements`: sale-linked receipt, withdrawal, deposit and adjustment records.
- `expense_categories`, `expenses`, `expense_attachments`: operational spend, approval and receipt evidence.
- `bank_accounts`, `bank_transactions`: accounts and imported/reconciled statement activity; bank accounts link to their cash-equivalent ledger account.
- `bank_statement_imports`, `bank_statement_lines`: statement periods, signed transactions, exact ledger-line matches, and reconciliation status.
- `supplier_bills`, `supplier_bill_lines`, `supplier_bill_settlements`, `supplier_debit_notes`: supplier invoices matched to purchase-order receipt lines, independent approval state, immutable payment settlements, credit adjustments, and currency snapshots.
- `ledger_accounts`, `ledger_entries`: general ledger posting structure and debit/credit entries; journal ledger accounts also record cash-equivalent status and cash-flow activity classification.
- `fiscal_periods`, `journal_entries`, `journal_entry_lines`: non-overlapping open/closed periods and immutable balanced double-entry journals.
- `journal_entries` with `source_type` values `opening_balance` and `year_end_close`: approved initial balance postings and period-end income/expense closing entries; annual period close creates the next open fiscal period.
- `cost_centres`: optional shop/channel dimensions assigned to journal lines.
- `accounting_posting_rules`, `accounting_posting_events`: configurable source-to-account mappings and durable pending/posted event status.
- `currency_revaluation_runs`, `currency_revaluation_items`: dated revaluation drafts linked to independent journal approval, with per-account foreign balances, effective rates, carrying values, and adjustments.
- `inventory_valuation_configs`, `inventory_valuation_reconciliations`: configured base-currency inventory asset accounts and daily valuation-versus-ledger snapshots/alerts.
- `account_budgets`: account and period budget targets, optionally split by cost centre.
- `fixed_assets`: acquisition cost and currency snapshots, useful life and depreciation policy, ledger-account assignments, approval status, accumulated depreciation, and posted acquisition/disposal journal references.
- `fixed_asset_depreciation_runs`, `fixed_asset_depreciation_items`: one posted month-end run and journal per period, with per-asset depreciation and accumulated-balance snapshots.
- `recurring_journals`, `recurring_journal_lines`: active recurrence schedules and balanced journal templates; generated entries remain ordinary drafts subject to independent approval.
- `journal_entry_attachments`: private, append-only document metadata linked to journal entries; file contents live on the private filesystem disk and are served through authenticated downloads.

Financial posting should be transactional and balanced. Avoid deriving financial history from mutable product or sale summaries alone.

Currency revaluations are prepared at `POST /api/accounting/currency-revaluations`; draft journals require independent approval. Inventory valuation is compared against explicitly configured asset accounts using current product/variant cost, with a daily scheduled snapshot and dashboard history. Tax return reports aggregate immutable sale tax snapshots and completed return credits, but do not submit data to GRA.

### Integrations and operations

- `api_clients`: credentials for authorized external API consumers, with hashes, scopes, origin/IP limits, expiry and status. These records are API access credentials, not tenant accounts.
- `api_client_requests`: per-client request status and source IP audit history.
- `channel_webhook_subscriptions`, `channel_webhook_deliveries`: channel-specific signed event delivery configuration, retry history and dead-letter/replay state.
- `webhook_endpoints`, `webhook_deliveries`: outbound event configuration, signed delivery attempts and retries.
- `payment_methods`, `payment_transactions`, `payment_webhooks`: configurable tenders, provider transactions and inbound callbacks.
- `tax_submissions`: e-invoicing/GRA submissions, document snapshots, retries and provider responses.
- `notification_templates`, `notifications`: reusable email/SMS/push templates and delivery state.
- `sync_runs`: external-system synchronization summaries.
- `import_jobs`, `export_jobs`: queued data interchange and error/result summaries.
- `idempotency_keys`: safe replay handling for retried checkout/payment/API requests.
- `outbox_events`: transactionally persisted events for reliable asynchronous integration delivery.

Provider credentials belong in encrypted settings or a secrets manager, never in source control. Provider payloads should be minimized/redacted to avoid retaining unnecessary personal or payment data.

The staff API can create partial returns for paid POS sales and verified online sales, record whether each returned line is restocked, and allocate the original line tax proportionally. Return quantities and pending/completed refund amounts are bounded by the original sale. Manual refunds remain pending until staff confirms that the transfer has already been issued. Paystack online refunds are initiated through the provider API when refund completion is requested; provider-pending refunds remain pending, and processed/successful refunds complete the sale-return workflow. Hubtel automatic refunds remain blocked until its merchant refund API is confirmed. Authenticated POS bootstrap stores a catalog/tax snapshot for offline pricing. Offline sync accepts a stable client UUID, posts the completed sale against its saved snapshot even if stock has since depleted, and records reviewable stock conflicts; identical retries return the original result, while UUID reuse with different details is rejected.

The current provider configuration API stores Paystack, Hubtel Checkout, Hubtel SMS, and SMTP settings in `provider_integrations`; credential arrays use Laravel's encrypted cast and are omitted from API responses. Payment checkout initialization is available for website marketplace orders. Paystack callbacks require a valid HMAC signature and are reconciled through Paystack's verify API; Hubtel callbacks are reconciled through its transaction-status API because production callbacks are unsigned. Neither a customer redirect nor a callback alone is treated as payment confirmation. Hubtel SMS and SMTP support administrator-triggered test messages; customer notifications can be configured per channel and retried.

## Relationships and operational rules

- One `users` record may hold multiple roles; each role grants multiple permissions.
- Products can have multiple tax rates, categories, tags and attributes; variants have their own SKU/barcode.
- Inventory is scoped by product, variant and optional store location; batches provide expiry/lot traceability.
- Sales have many items/payments and optional returns, refunds, shipments and tax submissions.
- Purchase receipts link to purchase order items and add inventory with batch provenance.
- Keep sale, receipt, refund, ledger and stock movement histories append-only; corrections should be compensating records.
- Snapshot names, identifiers, tax rates, addresses, currency and exchange rates on financial transactions.
- Use database transactions and row locks for checkout, receiving, reservations, refunds and cash-up.

## Client configuration boundary

Business-installation differences should normally be configured rather than implemented as code forks: store name/contact, region/timezone/currency, enabled modules, roles, tax rates/jurisdictions, units, price lists, payment methods, delivery zones, receipt settings, API/webhook credentials, and feature preferences. GRA, payment gateway, SMS/email, accounting and marketplace behavior remains behind provider adapters and should only be enabled when the business's provider details and requirements are known.

This schema is a broad retail/e-commerce foundation, not a claim that every optional workflow already has an API, dashboard screen, provider adapter, or accounting policy. Those modules can be implemented incrementally without forcing all clients to use them.
