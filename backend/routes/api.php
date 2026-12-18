<?php

use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\AccessControlController;
use App\Http\Controllers\Api\AccountingController;
use App\Http\Controllers\Api\AdminNotificationController;
use App\Http\Controllers\Api\CashierShiftController;
use App\Http\Controllers\Api\CurrencyController;
use App\Http\Controllers\Api\CustomerController;
use App\Http\Controllers\Api\DashboardController;
use App\Http\Controllers\Api\DepartmentController;
use App\Http\Controllers\Api\EmployeeController;
use App\Http\Controllers\Api\AttendanceController;
use App\Http\Controllers\Api\InventoryController;
use App\Http\Controllers\Api\InventoryTransferController;
use App\Http\Controllers\Api\IntegrationApiController;
use App\Http\Controllers\Api\LeaveController;
use App\Http\Controllers\Api\LoyaltyController;
use App\Http\Controllers\Api\OfflineSaleSyncController;
use App\Http\Controllers\Api\MarketplaceController;
use App\Http\Controllers\Api\PaymentWebhookController;
use App\Http\Controllers\Api\PayrollController;
use App\Http\Controllers\Api\PosBootstrapController;
use App\Http\Controllers\Api\PosHoldController;
use App\Http\Controllers\Api\ProductController;
use App\Http\Controllers\Api\ProductVariantController;
use App\Http\Controllers\Api\PurchaseOrderController;
use App\Http\Controllers\Api\ProviderIntegrationController;
use App\Http\Controllers\Api\ReportController;
use App\Http\Controllers\Api\SaleController;
use App\Http\Controllers\Api\SalesChannelController;
use App\Http\Controllers\Api\SaleReturnController;
use App\Http\Controllers\Api\StaffController;
use App\Http\Controllers\Api\StockCountController;
use App\Http\Controllers\Api\StoreLocationController;
use App\Http\Controllers\Api\ShiftController;
use App\Http\Controllers\Api\SupplierController;
use App\Http\Controllers\Api\TaxRateController;
use App\Http\Controllers\Api\TaxSubmissionController;
use Illuminate\Support\Facades\Route;

Route::post('/auth/login', [AuthController::class, 'login'])->middleware('throttle:10,1');

Route::prefix('webhooks/payments')->middleware('throttle:120,1')->group(function () {
    Route::post('/paystack/{code}', [PaymentWebhookController::class, 'paystack']);
    Route::post('/hubtel_checkout/{code}', [PaymentWebhookController::class, 'hubtel']);
});

Route::middleware(['marketplace.key', 'throttle:60,1'])->prefix('marketplace')->group(function () {
    Route::get('/products', [MarketplaceController::class, 'products']);
    Route::post('/orders', [MarketplaceController::class, 'createOrder']);
    Route::post('/orders/{trackingToken}/payment', [MarketplaceController::class, 'initializePayment']);
    Route::get('/orders/{trackingToken}', [MarketplaceController::class, 'trackOrder']);
});

Route::prefix('integration/v1')->group(function () {
    Route::get('/openapi.json', [IntegrationApiController::class, 'openApi']);

    Route::middleware('integration.client')->group(function () {
        Route::get('/products', [IntegrationApiController::class, 'products'])->middleware('integration.scope:catalog:read');
        Route::get('/products/{productId}', [IntegrationApiController::class, 'product'])->whereNumber('productId')->middleware('integration.scope:catalog:read');
        Route::get('/categories', [IntegrationApiController::class, 'categories'])->middleware('integration.scope:catalog:read');
        Route::get('/prices', [IntegrationApiController::class, 'prices'])->middleware('integration.scope:catalog:read');
        Route::get('/availability', [IntegrationApiController::class, 'availability'])->middleware('integration.scope:availability:read');
        Route::post('/orders', [IntegrationApiController::class, 'createOrder'])->middleware('integration.scope:orders:write');
        Route::get('/orders/{externalOrderId}', [IntegrationApiController::class, 'order'])->middleware('integration.scope:orders:read');
        Route::post('/orders/{externalOrderId}/cancel', [IntegrationApiController::class, 'cancelOrder'])->middleware('integration.scope:orders:write');
        Route::post('/orders/{externalOrderId}/payments', [IntegrationApiController::class, 'payments'])->middleware('integration.scope:orders:write');
        Route::post('/orders/{externalOrderId}/returns', [IntegrationApiController::class, 'returnOrder'])->middleware('integration.scope:orders:write');
        Route::put('/customers/{externalId}', [IntegrationApiController::class, 'upsertCustomer'])->middleware('integration.scope:customers:write');
        Route::get('/webhooks/subscriptions', [IntegrationApiController::class, 'webhookSubscriptions'])->middleware('integration.scope:webhooks:manage');
        Route::post('/webhooks/subscriptions', [IntegrationApiController::class, 'createWebhookSubscription'])->middleware('integration.scope:webhooks:manage');
        Route::patch('/webhooks/subscriptions/{subscriptionId}', [IntegrationApiController::class, 'updateWebhookSubscription'])->whereNumber('subscriptionId')->middleware('integration.scope:webhooks:manage');
        Route::post('/webhooks/subscriptions/{subscriptionId}/rotate', [IntegrationApiController::class, 'rotateWebhookSecret'])->whereNumber('subscriptionId')->middleware('integration.scope:webhooks:manage');
        Route::delete('/webhooks/subscriptions/{subscriptionId}', [IntegrationApiController::class, 'deleteWebhookSubscription'])->whereNumber('subscriptionId')->middleware('integration.scope:webhooks:manage');
        Route::get('/sync/status', [IntegrationApiController::class, 'syncStatus'])->middleware('integration.scope:sync:read');
    });
});

Route::middleware(['auth:sanctum', 'active.staff'])->group(function () {
    Route::post('/auth/logout', [AuthController::class, 'logout']);
    Route::get('/auth/me', [AuthController::class, 'me']);
    Route::get('/dashboard', DashboardController::class)->middleware('permission:dashboard.overview.view');
    Route::get('/pos/bootstrap', PosBootstrapController::class)->middleware('permission:pos.checkout.view');

    Route::get('/products', [ProductController::class, 'index'])->middleware('permission:catalog.products.view');
    Route::get('/products/{product}', [ProductController::class, 'show'])->middleware('permission:catalog.products.view');
    Route::get('/products/{product}/variants', [ProductVariantController::class, 'index'])->middleware('permission:catalog.variants.view');
    Route::post('/products/{product}/variants', [ProductVariantController::class, 'store'])->middleware('permission:catalog.variants.create');
    Route::patch('/products/{product}/variants/{variant}', [ProductVariantController::class, 'update'])->middleware('permission:catalog.variants.update');
    Route::delete('/products/{product}/variants/{variant}', [ProductVariantController::class, 'destroy'])->middleware('permission:catalog.variants.delete');
    Route::post('/products', [ProductController::class, 'store'])->middleware('permission:catalog.products.create');
    Route::put('/products/{product}', [ProductController::class, 'update'])->middleware('permission:catalog.products.update');
    Route::patch('/products/{product}', [ProductController::class, 'update'])->middleware('permission:catalog.products.update');
    Route::delete('/products/{product}', [ProductController::class, 'destroy'])->middleware('permission:catalog.products.delete');

    Route::get('/inventory/movements', [InventoryController::class, 'index'])->middleware('permission:inventory.movements.view');
    Route::get('/inventory/stock', [InventoryController::class, 'stock'])->middleware('permission:inventory.stock.view');
    Route::get('/inventory/offline-conflicts', [InventoryController::class, 'conflicts'])->middleware('permission:inventory.stock.view');
    Route::post('/inventory/offline-conflicts/{conflict}/resolve', [InventoryController::class, 'resolveConflict'])->middleware('permission:inventory.stock.update');
    Route::post('/inventory/adjustments', [InventoryController::class, 'adjust'])->middleware('permission:inventory.stock.update');
    Route::get('/inventory/transfers', [InventoryTransferController::class, 'index'])->middleware('permission:inventory.transfers.view');
    Route::post('/inventory/transfers', [InventoryTransferController::class, 'store'])->middleware('permission:inventory.transfers.create');
    Route::get('/inventory/transfers/{inventoryTransfer}', [InventoryTransferController::class, 'show'])->middleware('permission:inventory.transfers.view');
    Route::post('/inventory/transfers/{inventoryTransfer}/approve', [InventoryTransferController::class, 'approve'])->middleware('permission:inventory.transfers.approve');
    Route::post('/inventory/transfers/{inventoryTransfer}/dispatch', [InventoryTransferController::class, 'dispatch'])->middleware('permission:inventory.transfers.update');
    Route::post('/inventory/transfers/{inventoryTransfer}/receive', [InventoryTransferController::class, 'receive'])->middleware('permission:inventory.transfers.update');
    Route::post('/inventory/transfers/{inventoryTransfer}/cancel', [InventoryTransferController::class, 'cancel'])->middleware('permission:inventory.transfers.update');
    Route::get('/inventory/stock-counts', [StockCountController::class, 'index'])->middleware('permission:inventory.stock-counts.view');
    Route::post('/inventory/stock-counts', [StockCountController::class, 'store'])->middleware('permission:inventory.stock-counts.create');
    Route::get('/inventory/stock-counts/{stockCount}', [StockCountController::class, 'show'])->middleware('permission:inventory.stock-counts.view');
    Route::post('/inventory/stock-counts/{stockCount}/start', [StockCountController::class, 'start'])->middleware('permission:inventory.stock-counts.update');
    Route::patch('/inventory/stock-counts/{stockCount}/items/{stockCountItem}', [StockCountController::class, 'updateItem'])->middleware('permission:inventory.stock-counts.update');
    Route::post('/inventory/stock-counts/{stockCount}/submit', [StockCountController::class, 'submit'])->middleware('permission:inventory.stock-counts.update');
    Route::post('/inventory/stock-counts/{stockCount}/approve', [StockCountController::class, 'approve'])->middleware('permission:inventory.stock-counts.approve');
    Route::post('/inventory/stock-counts/{stockCount}/cancel', [StockCountController::class, 'cancel'])->middleware('permission:inventory.stock-counts.update');

    Route::get('/locations', [StoreLocationController::class, 'index'])->middleware('permission:administration.locations.view');
    Route::post('/locations', [StoreLocationController::class, 'store'])->middleware('permission:administration.locations.create');
    Route::patch('/locations/{storeLocation}', [StoreLocationController::class, 'update'])->middleware('permission:administration.locations.update');
    Route::get('/currencies', [CurrencyController::class, 'index'])->middleware('permission:accounting.ledger.view');
    Route::post('/currencies', [CurrencyController::class, 'store'])->middleware('permission:accounting.ledger.create');
    Route::patch('/currencies/{currency}', [CurrencyController::class, 'update'])->middleware('permission:accounting.ledger.update');
    Route::get('/currencies/{currency}/rates', [CurrencyController::class, 'rates'])->middleware('permission:accounting.ledger.view');
    Route::post('/currencies/{currency}/rates', [CurrencyController::class, 'storeRate'])->middleware('permission:accounting.ledger.create');
    Route::post('/currencies/base', [CurrencyController::class, 'setBase'])->middleware('permission:accounting.ledger.update');

    Route::get('/suppliers', [SupplierController::class, 'index'])->middleware('permission:purchasing.suppliers.view');
    Route::post('/suppliers', [SupplierController::class, 'store'])->middleware('permission:purchasing.suppliers.create');
    Route::patch('/suppliers/{supplier}', [SupplierController::class, 'update'])->middleware('permission:purchasing.suppliers.update');

    Route::get('/purchase-orders', [PurchaseOrderController::class, 'index'])->middleware('permission:purchasing.purchase-orders.view');
    Route::post('/purchase-orders', [PurchaseOrderController::class, 'store'])->middleware('permission:purchasing.purchase-orders.create');
    Route::get('/purchase-orders/{purchaseOrder}', [PurchaseOrderController::class, 'show'])->middleware('permission:purchasing.purchase-orders.view');
    Route::post('/purchase-orders/{purchaseOrder}/send', [PurchaseOrderController::class, 'send'])->middleware('permission:purchasing.purchase-orders.approve');
    Route::post('/purchase-orders/{purchaseOrder}/receive', [PurchaseOrderController::class, 'receive'])->middleware('permission:purchasing.receipts.create');

    Route::get('/tax-rates', [TaxRateController::class, 'index'])->middleware('permission:catalog.tax-rates.view');
    Route::post('/tax-rates', [TaxRateController::class, 'store'])->middleware('permission:catalog.tax-rates.create');
    Route::put('/tax-rates/{taxRate}', [TaxRateController::class, 'update'])->middleware('permission:catalog.tax-rates.update');
    Route::patch('/tax-rates/{taxRate}', [TaxRateController::class, 'update'])->middleware('permission:catalog.tax-rates.update');
    Route::get('/tax-submissions', [TaxSubmissionController::class, 'index'])->middleware('permission:catalog.tax-rates.view');
    Route::post('/sales/{sale}/tax-submissions', [TaxSubmissionController::class, 'draft'])->middleware('permission:catalog.tax-rates.create');
    Route::post('/tax-submissions/{submission}/submit', [TaxSubmissionController::class, 'submit'])->middleware('permission:catalog.tax-rates.update');

    Route::get('/reports/sales', [ReportController::class, 'sales'])->middleware('permission:accounting.reports.view');
    Route::get('/reports/inventory', [ReportController::class, 'inventory'])->middleware('permission:accounting.reports.view');
    Route::get('/accounting/accounts', [AccountingController::class, 'accounts'])->middleware('permission:accounting.ledger.view');
    Route::post('/accounting/accounts', [AccountingController::class, 'storeAccount'])->middleware('permission:accounting.ledger.create');
    Route::get('/accounting/periods', [AccountingController::class, 'periods'])->middleware('permission:accounting.ledger.view');
    Route::post('/accounting/periods', [AccountingController::class, 'storePeriod'])->middleware('permission:accounting.ledger.create');
    Route::post('/accounting/periods/{fiscalPeriod}/close', [AccountingController::class, 'closePeriod'])->middleware('permission:accounting.ledger.approve');
    Route::get('/accounting/budgets', [AccountingController::class, 'budgets'])->middleware('permission:accounting.ledger.view');
    Route::post('/accounting/budgets', [AccountingController::class, 'storeBudget'])->middleware('permission:accounting.ledger.create');
    Route::get('/accounting/reports/budget-vs-actual', [AccountingController::class, 'budgetVsActual'])->middleware('permission:accounting.reports.view');
    Route::get('/accounting/cost-centres', [AccountingController::class, 'costCentres'])->middleware('permission:accounting.ledger.view');
    Route::post('/accounting/cost-centres', [AccountingController::class, 'storeCostCentre'])->middleware('permission:accounting.ledger.create');
    Route::get('/accounting/journals', [AccountingController::class, 'journals'])->middleware('permission:accounting.ledger.view');
    Route::post('/accounting/journals', [AccountingController::class, 'storeJournal'])->middleware('permission:accounting.ledger.create');
    Route::post('/accounting/journals/{journalEntry}/post', [AccountingController::class, 'postJournal'])->middleware('permission:accounting.ledger.approve');
    Route::post('/accounting/journals/{journalEntry}/reverse', [AccountingController::class, 'reverseJournal'])->middleware('permission:accounting.ledger.approve');
    Route::get('/accounting/posting-rules', [AccountingController::class, 'postingRules'])->middleware('permission:accounting.ledger.view');
    Route::post('/accounting/posting-rules', [AccountingController::class, 'storePostingRule'])->middleware('permission:accounting.ledger.create');
    Route::patch('/accounting/posting-rules/{postingRule}', [AccountingController::class, 'updatePostingRule'])->middleware('permission:accounting.ledger.update');
    Route::get('/accounting/posting-events', [AccountingController::class, 'postingEvents'])->middleware('permission:accounting.ledger.view');
    Route::post('/accounting/posting-events/{postingEvent}/retry', [AccountingController::class, 'retryPostingEvent'])->middleware('permission:accounting.ledger.update');
    Route::get('/accounting/reports/trial-balance', [AccountingController::class, 'trialBalance'])->middleware('permission:accounting.reports.view');
    Route::get('/accounting/reports/income-statement', [AccountingController::class, 'incomeStatement'])->middleware('permission:accounting.reports.view');
    Route::get('/accounting/reports/balance-sheet', [AccountingController::class, 'balanceSheet'])->middleware('permission:accounting.reports.view');
    Route::get('/accounting/reports/general-ledger', [AccountingController::class, 'generalLedger'])->middleware('permission:accounting.reports.view');

    Route::get('/sales', [SaleController::class, 'index'])->middleware('permission:sales.sales.view');
    Route::get('/pos/holds', [PosHoldController::class, 'index'])->middleware('permission:pos.checkout.view');
    Route::post('/pos/holds', [PosHoldController::class, 'store'])->middleware('permission:pos.checkout.create');
    Route::get('/pos/holds/{posHold}', [PosHoldController::class, 'show'])->middleware('permission:pos.checkout.view');
    Route::post('/pos/holds/{posHold}/cancel', [PosHoldController::class, 'cancel'])->middleware('permission:pos.checkout.update');
    Route::post('/sales', [SaleController::class, 'store'])->middleware('permission:pos.checkout.create');
    Route::post('/sync/offline-sales', [OfflineSaleSyncController::class, 'store'])->middleware('permission:pos.checkout.create');
    Route::get('/sales/{sale}', [SaleController::class, 'show'])->middleware('permission:sales.sales.view');
    Route::patch('/sales/{sale}/delivery', [SaleController::class, 'updateDelivery'])->middleware('permission:delivery.shipments.update');
    Route::post('/sales/{sale}/cancel', [SaleController::class, 'cancel'])->middleware('permission:sales.sales.delete');
    Route::post('/sales/{sale}/mark-paid', [SaleController::class, 'markPaid'])->middleware('permission:sales.sales.update');
    Route::post('/sales/{sale}/returns', [SaleReturnController::class, 'store'])->middleware('permission:sales.returns.create');
    Route::post('/refunds/{refund}/complete', [SaleReturnController::class, 'completeRefund'])->middleware('permission:sales.refunds.update');
    Route::get('/cashier-shifts', [CashierShiftController::class, 'index'])->middleware('permission:pos.cashier-shifts.view');
    Route::post('/cashier-shifts', [CashierShiftController::class, 'store'])->middleware('permission:pos.cashier-shifts.create');
    Route::post('/cashier-shifts/{cashierShift}/close', [CashierShiftController::class, 'close'])->middleware('permission:pos.cashier-shifts.update');
    Route::post('/cashier-shifts/{cashierShift}/movements', [CashierShiftController::class, 'recordMovement'])->middleware('permission:pos.cash-movements.create');

    Route::get('/customers', [CustomerController::class, 'index'])->middleware('permission:customers.customers.view');
    Route::post('/customers', [CustomerController::class, 'store'])->middleware('permission:customers.customers.create');
    Route::get('/customers/{customer}', [CustomerController::class, 'show'])->middleware('permission:customers.customers.view');
    Route::patch('/customers/{customer}', [CustomerController::class, 'update'])->middleware('permission:customers.customers.update');
    Route::get('/loyalty/program', [LoyaltyController::class, 'settings'])->middleware('permission:customers.loyalty.view');
    Route::patch('/loyalty/program', [LoyaltyController::class, 'updateSettings'])->middleware('permission:customers.loyalty.update');
    Route::get('/customers/{customer}/loyalty', [LoyaltyController::class, 'customerAccount'])->middleware('permission:customers.loyalty.view');
    Route::post('/customers/{customer}/loyalty/adjustments', [LoyaltyController::class, 'adjust'])->middleware('permission:customers.loyalty.update');

    Route::get('/staff', [StaffController::class, 'index'])->middleware('permission:administration.users.view');
    Route::post('/staff', [StaffController::class, 'store'])->middleware('permission:administration.users.create');
    Route::patch('/staff/{user}', [StaffController::class, 'update'])->middleware('permission:administration.users.update');

    Route::get('/departments', [DepartmentController::class, 'index'])->middleware('permission:hr.departments.view');
    Route::post('/departments', [DepartmentController::class, 'store'])->middleware('permission:hr.departments.create');
    Route::patch('/departments/{department}', [DepartmentController::class, 'update'])->middleware('permission:hr.departments.update');
    Route::get('/employees', [EmployeeController::class, 'index'])->middleware('permission:hr.employees.view');
    Route::post('/employees', [EmployeeController::class, 'store'])->middleware('permission:hr.employees.create');
    Route::get('/employees/{user}', [EmployeeController::class, 'show'])->middleware('permission:hr.employees.view');
    Route::patch('/employees/{user}', [EmployeeController::class, 'update'])->middleware('permission:hr.employees.update');
    Route::get('/attendance', [AttendanceController::class, 'index'])->middleware('permission:hr.attendance.view');
    Route::post('/attendance/clock-in', [AttendanceController::class, 'clockIn'])->middleware('permission:hr.attendance.create');
    Route::post('/attendance/clock-out', [AttendanceController::class, 'clockOut'])->middleware('permission:hr.attendance.update');
    Route::get('/shifts', [ShiftController::class, 'index'])->middleware('permission:hr.shifts.view');
    Route::post('/shifts', [ShiftController::class, 'store'])->middleware('permission:hr.shifts.create');
    Route::patch('/shifts/{shift}', [ShiftController::class, 'update'])->middleware('permission:hr.shifts.update');
    Route::get('/shift-assignments', [ShiftController::class, 'assignments'])->middleware('permission:hr.shifts.view');
    Route::post('/shift-assignments', [ShiftController::class, 'assign'])->middleware('permission:hr.shifts.create');
    Route::patch('/shift-assignments/{shiftAssignment}', [ShiftController::class, 'updateAssignment'])->middleware('permission:hr.shifts.update');
    Route::get('/leave-types', [LeaveController::class, 'types'])->middleware('permission:hr.leave.view');
    Route::post('/leave-types', [LeaveController::class, 'storeType'])->middleware('permission:hr.leave.update');
    Route::patch('/leave-types/{leaveType}', [LeaveController::class, 'updateType'])->middleware('permission:hr.leave.update');
    Route::get('/leave-requests', [LeaveController::class, 'requests'])->middleware('permission:hr.leave.view');
    Route::post('/leave-requests', [LeaveController::class, 'request'])->middleware('permission:hr.leave.create');
    Route::post('/leave-requests/{leaveRequest}/review', [LeaveController::class, 'review'])->middleware('permission:hr.leave.approve');

    Route::get('/hr/payroll/rules', [PayrollController::class, 'rules'])->middleware('permission:hr.payroll.view');
    Route::post('/hr/payroll/rules', [PayrollController::class, 'storeRule'])->middleware('permission:hr.payroll.create');
    Route::patch('/hr/payroll/rules/{payrollRule}', [PayrollController::class, 'updateRule'])->middleware('permission:hr.payroll.update');
    Route::get('/hr/payroll/runs', [PayrollController::class, 'runs'])->middleware('permission:hr.payroll.view');
    Route::post('/hr/payroll/runs', [PayrollController::class, 'createRun'])->middleware('permission:hr.payroll.create');
    Route::get('/hr/payroll/runs/{payrollRun}', [PayrollController::class, 'show'])->middleware('permission:hr.payroll.view');
    Route::post('/hr/payroll/runs/{payrollRun}/approve', [PayrollController::class, 'approve'])->middleware('permission:hr.payroll.approve');
    Route::post('/hr/payroll/runs/{payrollRun}/pay', [PayrollController::class, 'pay'])->middleware('permission:hr.payroll.update');
    Route::post('/hr/payroll/runs/{payrollRun}/cancel', [PayrollController::class, 'cancel'])->middleware('permission:hr.payroll.update');

    Route::prefix('admin')->group(function () {
        Route::get('/sales-channels', [SalesChannelController::class, 'index'])->middleware('permission:integrations.api-clients.view');
        Route::post('/sales-channels', [SalesChannelController::class, 'store'])->middleware('permission:integrations.api-clients.create');
        Route::patch('/sales-channels/{channel}', [SalesChannelController::class, 'update'])->middleware('permission:integrations.api-clients.update');
        Route::get('/sales-channels/{channel}/products', [SalesChannelController::class, 'products'])->middleware('permission:integrations.api-clients.view');
        Route::patch('/sales-channels/{channel}/products/{product}', [SalesChannelController::class, 'setProductPublished'])->middleware('permission:integrations.api-clients.update');
        Route::get('/sales-channels/{channel}/clients', [SalesChannelController::class, 'clients'])->middleware('permission:integrations.api-clients.view');
        Route::post('/sales-channels/{channel}/clients', [SalesChannelController::class, 'createClient'])->middleware('permission:integrations.api-clients.create');
        Route::post('/sales-channels/{channel}/clients/{client}/rotate', [SalesChannelController::class, 'rotateClient'])->middleware('permission:integrations.api-clients.update');
        Route::delete('/sales-channels/{channel}/clients/{client}', [SalesChannelController::class, 'revokeClient'])->middleware('permission:integrations.api-clients.update');
        Route::get('/sales-channels/{channel}/requests', [SalesChannelController::class, 'requests'])->middleware('permission:integrations.api-clients.view');
        Route::get('/sales-channels/{channel}/webhook-deliveries', [SalesChannelController::class, 'webhookDeliveries'])->middleware('permission:integrations.api-clients.view');
        Route::post('/sales-channels/{channel}/webhook-deliveries/{delivery}/replay', [SalesChannelController::class, 'replayWebhook'])->middleware('permission:integrations.api-clients.update');
        Route::get('/modules', [AccessControlController::class, 'modules'])->middleware('permission:administration.modules.view');
        Route::patch('/modules/{module}', [AccessControlController::class, 'updateModule'])->middleware('permission:administration.modules.update');
        Route::get('/permissions', [AccessControlController::class, 'permissions'])->middleware('permission:administration.permissions.view');
        Route::get('/roles', [AccessControlController::class, 'roles'])->middleware('permission:administration.roles.view');
        Route::post('/roles', [AccessControlController::class, 'storeRole'])->middleware('permission:administration.roles.create');
        Route::patch('/roles/{role}', [AccessControlController::class, 'updateRole'])->middleware('permission:administration.roles.update');
        Route::put('/roles/{role}/permissions', [AccessControlController::class, 'syncRolePermissions'])->middleware('permission:administration.roles.update');
        Route::put('/users/{user}/roles', [AccessControlController::class, 'syncUserRoles'])->middleware('permission:administration.users.update');
        Route::get('/integrations', [ProviderIntegrationController::class, 'index'])->middleware('permission:integrations.providers.view');
        Route::post('/integrations', [ProviderIntegrationController::class, 'store'])->middleware('permission:integrations.providers.create');
        Route::patch('/integrations/{integration}', [ProviderIntegrationController::class, 'update'])->middleware('permission:integrations.providers.update');
        Route::post('/integrations/{integration}/send-test-sms', [ProviderIntegrationController::class, 'sendTestSms'])->middleware('permission:integrations.providers.update');
        Route::post('/integrations/{integration}/send-test-email', [ProviderIntegrationController::class, 'sendTestEmail'])->middleware('permission:integrations.providers.update');
        Route::get('/notification-templates', [AdminNotificationController::class, 'templates'])->middleware('permission:integrations.notifications.view');
        Route::post('/notification-templates', [AdminNotificationController::class, 'storeTemplate'])->middleware('permission:integrations.notifications.create');
        Route::patch('/notification-templates/{template}', [AdminNotificationController::class, 'updateTemplate'])->middleware('permission:integrations.notifications.update');
        Route::get('/notifications', [AdminNotificationController::class, 'notifications'])->middleware('permission:integrations.notifications.view');
        Route::post('/notifications/{notification}/retry', [AdminNotificationController::class, 'retry'])->middleware('permission:integrations.notifications.update');
        Route::post('/notifications/{notification}/refresh-sms-status', [AdminNotificationController::class, 'refreshSmsStatus'])->middleware('permission:integrations.notifications.update');
    });
});
