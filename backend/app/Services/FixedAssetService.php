<?php

namespace App\Services;

use App\Models\FiscalPeriod;
use App\Models\FixedAsset;
use App\Models\FixedAssetDepreciationItem;
use App\Models\FixedAssetDepreciationRun;
use App\Models\LedgerAccount;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class FixedAssetService
{
    public function __construct(
        private readonly AccountingJournalService $journalService,
        private readonly CurrencyService $currencyService,
    ) {}

    public function createDraft(array $data, User $user): FixedAsset
    {
        return DB::transaction(function () use ($data, $user) {
            $accounts = LedgerAccount::query()
                ->whereIn('id', [
                    $data['fixed_asset_account_id'],
                    $data['accumulated_depreciation_account_id'],
                    $data['depreciation_expense_account_id'],
                    $data['funding_account_id'],
                ])
                ->where('is_active', true)
                ->get()
                ->keyBy('id');
            $currency = $data['currency_code'];
            $types = [
                $data['fixed_asset_account_id'] => 'asset',
                $data['accumulated_depreciation_account_id'] => 'asset',
                $data['depreciation_expense_account_id'] => 'expense',
            ];
            foreach ($types as $accountId => $type) {
                $account = $accounts->get($accountId);
                if (! $account || $account->type !== $type || $account->currency !== $currency) {
                    throw ValidationException::withMessages([
                        'fixed_asset_account_id' => ['Choose active accounts in the asset currency with the required account types.'],
                    ]);
                }
            }
            $funding = $accounts->get($data['funding_account_id']);
            if (! $funding || ! in_array($funding->type, ['asset', 'liability'], true) || $funding->currency !== $currency) {
                throw ValidationException::withMessages([
                    'funding_account_id' => ['The funding account must be an active asset or liability account in the asset currency.'],
                ]);
            }
            if (
                $data['fixed_asset_account_id'] === $data['accumulated_depreciation_account_id']
                || $data['fixed_asset_account_id'] === $data['funding_account_id']
            ) {
                throw ValidationException::withMessages([
                    'funding_account_id' => ['The fixed-asset, accumulated-depreciation, and funding accounts must be distinct.'],
                ]);
            }

            $costCents = $this->cents($data['cost']);
            $residualCents = $this->cents($data['residual_value'] ?? 0);
            if ($costCents <= 0 || $residualCents < 0 || $residualCents >= $costCents) {
                throw ValidationException::withMessages([
                    'residual_value' => ['Residual value must be non-negative and less than asset cost.'],
                ]);
            }

            return FixedAsset::create([
                'asset_number' => 'FA-'.now()->format('ymd').'-'.Str::upper(Str::random(6)),
                'name' => $data['name'],
                'category' => $data['category'] ?? null,
                'acquisition_date' => $data['acquisition_date'],
                'cost' => $this->amount($costCents),
                'residual_value' => $this->amount($residualCents),
                'useful_life_months' => $data['useful_life_months'],
                'depreciation_method' => $data['depreciation_method'],
                'reducing_balance_rate' => $data['reducing_balance_rate'] ?? null,
                'currency_code' => $currency,
                'exchange_rate' => number_format(
                    $this->currencyService->rateToBase($currency, Carbon::parse($data['acquisition_date'])->endOfDay()),
                    8,
                    '.',
                    '',
                ),
                'fixed_asset_account_id' => $data['fixed_asset_account_id'],
                'accumulated_depreciation_account_id' => $data['accumulated_depreciation_account_id'],
                'depreciation_expense_account_id' => $data['depreciation_expense_account_id'],
                'funding_account_id' => $data['funding_account_id'],
                'cost_centre_id' => $data['cost_centre_id'] ?? null,
                'accumulated_depreciation' => '0.00',
                'status' => 'draft',
                'created_by' => $user->id,
            ])->load(['assetAccount:id,code,name', 'depreciationExpenseAccount:id,code,name', 'creator:id,name']);
        });
    }

    public function approve(FixedAsset $fixedAsset, User $user): FixedAsset
    {
        return DB::transaction(function () use ($fixedAsset, $user) {
            $asset = FixedAsset::query()->lockForUpdate()->findOrFail($fixedAsset->id);
            if ($asset->status !== 'draft') {
                throw ValidationException::withMessages(['status' => ['Only draft fixed assets can be approved.']]);
            }
            if ($asset->created_by === $user->id) {
                throw ValidationException::withMessages(['fixed_asset' => ['The person who registered a fixed asset cannot approve it.']]);
            }
            $period = $this->openPeriod($asset->acquisition_date->toDateString());
            $amount = $asset->cost;
            $entry = $this->journalService->createDraft([
                'fiscal_period_id' => $period->id,
                'entry_date' => $asset->acquisition_date->toDateString(),
                'source_type' => FixedAsset::class,
                'source_id' => $asset->id,
                'description' => 'Acquisition of '.$asset->asset_number.' - '.$asset->name,
                'lines' => [
                    [
                        'ledger_account_id' => $asset->fixed_asset_account_id,
                        'cost_centre_id' => $asset->cost_centre_id,
                        'currency_code' => $asset->currency_code,
                        'exchange_rate' => $asset->exchange_rate,
                        'debit' => $amount,
                        'credit' => '0.00',
                    ],
                    [
                        'ledger_account_id' => $asset->funding_account_id,
                        'cost_centre_id' => $asset->cost_centre_id,
                        'currency_code' => $asset->currency_code,
                        'exchange_rate' => $asset->exchange_rate,
                        'debit' => '0.00',
                        'credit' => $amount,
                    ],
                ],
            ], $user, 'fixed-asset-acquisition:'.$asset->id);
            $posted = $this->journalService->post($entry, $user);
            $asset->update([
                'status' => 'active',
                'acquisition_journal_entry_id' => $posted->id,
                'approved_by' => $user->id,
                'approved_at' => now(),
            ]);

            return $asset->refresh()->load(['assetAccount:id,code,name', 'creator:id,name', 'approver:id,name']);
        });
    }

    public function depreciate(string $periodEnd, User $user): FixedAssetDepreciationRun
    {
        return DB::transaction(function () use ($periodEnd, $user) {
            $date = Carbon::parse($periodEnd);
            if (! $date->isLastOfMonth()) {
                throw ValidationException::withMessages(['period_end' => ['Depreciation runs must be dated on the last day of a month.']]);
            }
            $period = $this->openPeriod($periodEnd);
            if (FixedAssetDepreciationRun::query()->whereDate('period_end', $periodEnd)->exists()) {
                throw ValidationException::withMessages(['period_end' => ['A depreciation run already exists for this month.']]);
            }

            $periodStart = $date->copy()->startOfMonth();
            $assets = FixedAsset::query()
                ->where('status', 'active')
                ->whereDate('acquisition_date', '<', $periodStart->toDateString())
                ->where(fn ($query) => $query
                    ->whereNull('last_depreciated_on')
                    ->orWhereDate('last_depreciated_on', '<', $periodStart->toDateString()))
                ->lockForUpdate()
                ->orderBy('asset_number')
                ->get();
            $depreciations = $assets->map(function (FixedAsset $asset) use ($periodStart) {
                $monthsDue = $asset->last_depreciated_on
                    ? $asset->last_depreciated_on->copy()->addDay()->startOfMonth()->diffInMonths($periodStart) + 1
                    : $asset->acquisition_date->copy()->startOfMonth()->diffInMonths($periodStart);
                $monthsPosted = $asset->last_depreciated_on
                    ? $asset->acquisition_date->copy()->startOfMonth()->diffInMonths($asset->last_depreciated_on->copy()->startOfMonth())
                    : 0;
                $monthsToPost = min(max(1, $monthsDue), max(0, $asset->useful_life_months - $monthsPosted));
                $amountCents = $this->depreciationCents($asset, $monthsToPost);

                return ['asset' => $asset, 'months' => $monthsToPost, 'amount_cents' => $amountCents];
            })->filter(fn (array $item) => $item['amount_cents'] > 0)->values();
            if ($depreciations->isEmpty()) {
                throw ValidationException::withMessages([
                    'period_end' => ['There are no active fixed assets due for depreciation in this month.'],
                ]);
            }

            $run = FixedAssetDepreciationRun::create([
                'period_end' => $periodEnd,
                'status' => 'posted',
                'created_by' => $user->id,
            ]);
            $journalLines = [];
            foreach ($depreciations as $depreciation) {
                /** @var FixedAsset $asset */
                $asset = $depreciation['asset'];
                $amount = $this->amount($depreciation['amount_cents']);
                $journalLines[] = [
                    'ledger_account_id' => $asset->depreciation_expense_account_id,
                    'cost_centre_id' => $asset->cost_centre_id,
                    'currency_code' => $asset->currency_code,
                    'exchange_rate' => $asset->exchange_rate,
                    'debit' => $amount,
                    'credit' => '0.00',
                    'description' => 'Depreciation '.$asset->asset_number,
                ];
                $journalLines[] = [
                    'ledger_account_id' => $asset->accumulated_depreciation_account_id,
                    'cost_centre_id' => $asset->cost_centre_id,
                    'currency_code' => $asset->currency_code,
                    'exchange_rate' => $asset->exchange_rate,
                    'debit' => '0.00',
                    'credit' => $amount,
                    'description' => 'Accumulated depreciation '.$asset->asset_number,
                ];
            }
            $entry = $this->journalService->createDraft([
                'fiscal_period_id' => $period->id,
                'entry_date' => $periodEnd,
                'source_type' => FixedAssetDepreciationRun::class,
                'source_id' => $run->id,
                'description' => 'Fixed asset depreciation for '.$periodStart->format('F Y'),
                'lines' => $journalLines,
            ], $user, 'fixed-asset-depreciation:'.$periodEnd);
            $posted = $this->journalService->post($entry, $user);
            $run->update(['journal_entry_id' => $posted->id]);

            foreach ($depreciations as $depreciation) {
                /** @var FixedAsset $asset */
                $asset = $depreciation['asset'];
                $beforeCents = $this->cents($asset->accumulated_depreciation);
                $afterCents = $beforeCents + $depreciation['amount_cents'];
                $run->items()->create([
                    'fixed_asset_id' => $asset->id,
                    'period_end' => $periodEnd,
                    'depreciation_amount' => $this->amount($depreciation['amount_cents']),
                    'accumulated_before' => $this->amount($beforeCents),
                    'accumulated_after' => $this->amount($afterCents),
                ]);
                $asset->update([
                    'accumulated_depreciation' => $this->amount($afterCents),
                    'last_depreciated_on' => $periodEnd,
                ]);
            }

            return $run->refresh()->load(['journalEntry:id,entry_number,status,entry_date', 'items.asset:id,asset_number,name']);
        });
    }

    public function dispose(FixedAsset $fixedAsset, array $data, User $user): FixedAsset
    {
        return DB::transaction(function () use ($fixedAsset, $data, $user) {
            $asset = FixedAsset::query()->lockForUpdate()->findOrFail($fixedAsset->id);
            if ($asset->status !== 'active') {
                throw ValidationException::withMessages(['status' => ['Only active fixed assets can be disposed.']]);
            }
            $period = $this->openPeriod($data['disposed_on']);
            $accountIds = [
                $data['proceeds_account_id'],
                $data['gain_account_id'],
                $data['loss_account_id'],
            ];
            $accounts = LedgerAccount::query()
                ->whereIn('id', $accountIds)
                ->where('is_active', true)
                ->get()
                ->keyBy('id');
            $proceedsAccount = $accounts->get($data['proceeds_account_id']);
            $gainAccount = $accounts->get($data['gain_account_id']);
            $lossAccount = $accounts->get($data['loss_account_id']);
            if (
                ! $proceedsAccount || $proceedsAccount->type !== 'asset'
                || ! $gainAccount || $gainAccount->type !== 'income'
                || ! $lossAccount || $lossAccount->type !== 'expense'
                || $accounts->contains(fn (LedgerAccount $account) => $account->currency !== $asset->currency_code)
                || $proceedsAccount->id === $asset->fixed_asset_account_id
                || $proceedsAccount->id === $asset->accumulated_depreciation_account_id
            ) {
                throw ValidationException::withMessages([
                    'proceeds_account_id' => ['Disposal accounts must be active, use the asset currency, and have asset, income, and expense types respectively.'],
                ]);
            }

            $costCents = $this->cents($asset->cost);
            $accumulatedCents = $this->cents($asset->accumulated_depreciation);
            $proceedsCents = $this->cents($data['proceeds']);
            $carryingCents = max(0, $costCents - $accumulatedCents);
            $gainCents = max(0, $proceedsCents - $carryingCents);
            $lossCents = max(0, $carryingCents - $proceedsCents);
            $lines = [];
            if ($proceedsCents > 0) {
                $lines[] = $this->journalLine($proceedsAccount->id, $asset, $this->amount($proceedsCents), '0.00', 'Disposal proceeds');
            }
            if ($accumulatedCents > 0) {
                $lines[] = $this->journalLine(
                    $asset->accumulated_depreciation_account_id,
                    $asset,
                    $this->amount($accumulatedCents),
                    '0.00',
                    'Clear accumulated depreciation',
                );
            }
            if ($lossCents > 0) {
                $lines[] = $this->journalLine($lossAccount->id, $asset, $this->amount($lossCents), '0.00', 'Loss on disposal');
            }
            $lines[] = $this->journalLine($asset->fixed_asset_account_id, $asset, '0.00', $asset->cost, 'Remove asset cost');
            if ($gainCents > 0) {
                $lines[] = $this->journalLine($gainAccount->id, $asset, '0.00', $this->amount($gainCents), 'Gain on disposal');
            }
            $entry = $this->journalService->createDraft([
                'fiscal_period_id' => $period->id,
                'entry_date' => $data['disposed_on'],
                'source_type' => FixedAsset::class,
                'source_id' => $asset->id,
                'description' => 'Disposal of '.$asset->asset_number.' - '.$asset->name,
                'lines' => $lines,
            ], $user, 'fixed-asset-disposal:'.$asset->id);
            $posted = $this->journalService->post($entry, $user);
            $asset->update([
                'status' => 'disposed',
                'disposed_on' => $data['disposed_on'],
                'disposal_proceeds' => $this->amount($proceedsCents),
                'disposal_proceeds_account_id' => $proceedsAccount->id,
                'disposal_gain_account_id' => $gainAccount->id,
                'disposal_loss_account_id' => $lossAccount->id,
                'disposal_journal_entry_id' => $posted->id,
            ]);

            return $asset->refresh()->load('assetAccount:id,code,name');
        });
    }

    private function depreciationCents(FixedAsset $asset, int $monthsDue): int
    {
        $costCents = $this->cents($asset->cost);
        $residualCents = $this->cents($asset->residual_value);
        $accumulatedCents = $this->cents($asset->accumulated_depreciation);
        $remainingCents = max(0, $costCents - $residualCents - $accumulatedCents);
        if ($remainingCents === 0 || $monthsDue === 0) {
            return 0;
        }

        if ($asset->depreciation_method === 'straight_line') {
            $monthlyCents = (int) round(($costCents - $residualCents) / $asset->useful_life_months);

            return min($remainingCents, $monthlyCents * $monthsDue);
        }

        $rate = (float) $asset->reducing_balance_rate;
        $amountCents = 0;
        $carryingCents = $costCents - $accumulatedCents;
        for ($month = 0; $month < $monthsDue && $remainingCents > 0; $month++) {
            $monthly = (int) round($carryingCents * $rate / 12);
            $monthly = min($remainingCents, $monthly);
            $amountCents += $monthly;
            $carryingCents -= $monthly;
            $remainingCents -= $monthly;
            if ($monthly === 0) {
                break;
            }
        }

        return $amountCents;
    }

    private function journalLine(int $accountId, FixedAsset $asset, string $debit, string $credit, string $description): array
    {
        return [
            'ledger_account_id' => $accountId,
            'cost_centre_id' => $asset->cost_centre_id,
            'currency_code' => $asset->currency_code,
            'exchange_rate' => $asset->exchange_rate,
            'debit' => $debit,
            'credit' => $credit,
            'description' => $description,
        ];
    }

    private function openPeriod(string $date): FiscalPeriod
    {
        $period = FiscalPeriod::query()
            ->where('status', 'open')
            ->whereDate('starts_on', '<=', $date)
            ->whereDate('ends_on', '>=', $date)
            ->lockForUpdate()
            ->first();
        if (! $period) {
            throw ValidationException::withMessages(['entry_date' => ['The accounting date must be in an open fiscal period.']]);
        }

        return $period;
    }

    private function cents(string|int|float|null $amount): int
    {
        return (int) round((float) $amount * 100);
    }

    private function amount(int $cents): string
    {
        return number_format($cents / 100, 2, '.', '');
    }
}
