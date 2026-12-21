<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;
use App\Services\CurrencyService;
use App\Services\InventoryValuationService;

Schedule::command('accounting:generate-recurring-journals')->dailyAt('00:05');
Schedule::command('accounting:reconcile-inventory-valuation')->dailyAt('00:10')->withoutOverlapping();

Artisan::command('accounting:reconcile-inventory-valuation', function (
    InventoryValuationService $service,
    CurrencyService $currencyService,
) {
    $reconciliation = $service->reconcileToday();
    $this->info('Inventory reconciliation '.$reconciliation->status.'; variance '.$reconciliation->variance.' '.$currencyService->baseCurrency()->code.'.');
})->purpose('Reconcile on-hand inventory valuation against configured general-ledger accounts');

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');
