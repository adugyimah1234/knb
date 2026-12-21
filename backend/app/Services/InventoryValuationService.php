<?php

namespace App\Services;

use App\Models\InventoryValuationConfig;
use App\Models\InventoryValuationReconciliation;
use App\Models\JournalEntryLine;
use App\Models\LedgerAccount;
use App\Models\LocationStock;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

class InventoryValuationService
{
    public function __construct(private readonly CurrencyService $currencyService) {}

    public function configure(array $accountIds, User $user): InventoryValuationConfig
    {
        $accounts = $this->validateAccounts($accountIds);
        $config = InventoryValuationConfig::query()->updateOrCreate(
            ['id' => 1],
            [
                'ledger_account_ids' => $accounts->pluck('id')->all(),
                'configured_by' => $user->id,
            ],
        );

        return $config->load('configurator:id,name');
    }

    public function settings(): ?InventoryValuationConfig
    {
        return InventoryValuationConfig::query()->with('configurator:id,name')->find(1);
    }

    public function report(?array $accountIds = null): array
    {
        if ($accountIds === null) {
            $accountIds = $this->settings()?->ledger_account_ids;
        }
        if (! is_array($accountIds) || $accountIds === []) {
            throw ValidationException::withMessages([
                'ledger_account_ids' => ['Configure inventory valuation ledger accounts or provide them in the report request.'],
            ]);
        }
        $accounts = $this->validateAccounts($accountIds);
        $accountIds = $accounts->pluck('id')->all();
        $baseCurrency = $this->currencyService->baseCurrency()->code;

        $valuationCents = 0;
        $unpricedQuantityMilli = 0;
        foreach (LocationStock::query()->with(['product:id,cost_price', 'variant:id,cost_price'])->get() as $stock) {
            $quantityMilli = (int) round((float) $stock->stock * 1000);
            if ($quantityMilli === 0) {
                continue;
            }

            $cost = $stock->variant?->cost_price ?? $stock->product?->cost_price;
            if ($cost === null || (float) $cost <= 0) {
                $unpricedQuantityMilli += $quantityMilli;
                continue;
            }

            $unitCostCents = (int) round((float) $cost * 100);
            $valuationCents += (int) round($quantityMilli * $unitCostCents / 1000);
        }

        $ledgerBalances = JournalEntryLine::query()
            ->whereIn('ledger_account_id', $accountIds)
            ->whereHas('entry', fn ($query) => $query->where('status', 'posted'))
            ->selectRaw('ledger_account_id, COALESCE(SUM(debit_base - credit_base), 0) as balance')
            ->groupBy('ledger_account_id')
            ->pluck('balance', 'ledger_account_id');
        $ledgerBalanceCents = $accounts->sum(
            fn (LedgerAccount $account) => (int) round((float) $ledgerBalances->get($account->id, 0) * 100),
        );
        $varianceCents = $valuationCents - $ledgerBalanceCents;
        $hasUnpricedStock = $unpricedQuantityMilli !== 0;

        return [
            'currency' => $baseCurrency,
            'valuation_method' => 'current_on_hand_quantity_at_current_product_or_variant_cost_price',
            'inventory_value' => $this->amount($valuationCents),
            'ledger_balance' => $this->amount($ledgerBalanceCents),
            'variance' => $this->amount($varianceCents),
            'status' => $varianceCents === 0 && ! $hasUnpricedStock ? 'reconciled' : 'variance',
            'alert' => $varianceCents !== 0 || $hasUnpricedStock,
            'unpriced_stock_quantity' => number_format($unpricedQuantityMilli / 1000, 3, '.', ''),
            'inventory_ledger_accounts' => $accounts->map(fn (LedgerAccount $account) => [
                'id' => $account->id,
                'code' => $account->code,
                'name' => $account->name,
                'balance' => number_format((float) $ledgerBalances->get($account->id, 0), 2, '.', ''),
            ])->values()->all(),
            'ledger_account_ids' => $accountIds,
        ];
    }

    public function reconcileToday(): InventoryValuationReconciliation
    {
        $accountIds = $this->settings()?->ledger_account_ids;
        if (! is_array($accountIds) || $accountIds === []) {
            throw new \LogicException('Configure inventory valuation ledger accounts before running the daily reconciliation.');
        }

        $report = $this->report($accountIds);

        return InventoryValuationReconciliation::query()->updateOrCreate(
            ['reconciliation_date' => today()->toDateString()],
            [
                'ledger_account_ids' => $report['ledger_account_ids'],
                'inventory_value' => $report['inventory_value'],
                'ledger_balance' => $report['ledger_balance'],
                'variance' => $report['variance'],
                'unpriced_stock_quantity' => $report['unpriced_stock_quantity'],
                'status' => $report['status'],
                'computed_at' => now(),
            ],
        );
    }

    public function recentReconciliations(): Collection
    {
        return InventoryValuationReconciliation::query()
            ->orderByDesc('reconciliation_date')
            ->limit(90)
            ->get();
    }

    private function validateAccounts(array $accountIds): Collection
    {
        $accounts = LedgerAccount::query()->whereIn('id', $accountIds)->orderBy('code')->get();
        $baseCurrency = $this->currencyService->baseCurrency()->code;
        if ($accounts->count() !== count(array_unique($accountIds)) || $accounts->contains(
            fn (LedgerAccount $account) => ! $account->is_active || $account->type !== 'asset' || $account->currency !== $baseCurrency,
        )) {
            throw ValidationException::withMessages([
                'ledger_account_ids' => ['Choose distinct active base-currency asset accounts used for inventory valuation.'],
            ]);
        }

        return $accounts;
    }

    private function amount(int $cents): string
    {
        return number_format($cents / 100, 2, '.', '');
    }
}
