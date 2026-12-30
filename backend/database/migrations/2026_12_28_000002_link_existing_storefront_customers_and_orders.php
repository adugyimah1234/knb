<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $accountCustomers = DB::table('customers')
            ->whereNotNull('account_email')
            ->orderBy('id')
            ->get(['id', 'account_email']);

        foreach ($accountCustomers as $account) {
            $email = mb_strtolower(trim((string) $account->account_email));
            if ($email === '') {
                continue;
            }

            $duplicates = DB::table('customers')
                ->where('id', '!=', $account->id)
                ->where(function ($query) use ($email) {
                    $query->whereRaw('LOWER(account_email) = ?', [$email])
                        ->orWhereRaw('LOWER(email) = ?', [$email]);
                })
                ->get(['id']);

            $tables = [
                'sales',
                'carts',
                'customer_addresses',
                'wishlists',
                'customer_payment_methods',
                'loyalty_accounts',
                'channel_customers',
                'coupon_redemptions',
                'pos_holds',
                'product_reviews',
                'quotes',
                'sale_returns',
                'stock_notifications',
                'preorders',
                'customer_accounts',
            ];

            foreach ($duplicates as $duplicate) {
                foreach ($tables as $table) {
                    if (! Schema::hasTable($table) || ! Schema::hasColumn($table, 'customer_id')) {
                        continue;
                    }

                    try {
                        DB::table($table)
                            ->where('customer_id', $duplicate->id)
                            ->update(['customer_id' => $account->id]);
                    } catch (Throwable) {
                        // A conflicting unique relationship is left intact for manual review.
                    }
                }

                DB::table('customers')->where('id', $duplicate->id)->delete();
            }

            DB::table('sales')
                ->where('source', 'marketplace')
                ->whereRaw('LOWER(customer_email) = ?', [$email])
                ->update(['customer_id' => $account->id]);
        }
    }

    public function down(): void
    {
        // Historical customer links are repaired data, not reversible schema data.
    }
};
