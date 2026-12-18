<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('inventory_transfers', function (Blueprint $table) {
            $table->id();
            $table->string('transfer_number', 40)->unique();
            $table->foreignId('from_location_id')->constrained('store_locations')->restrictOnDelete();
            $table->foreignId('to_location_id')->constrained('store_locations')->restrictOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('dispatched_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('received_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('status', 24)->default('requested')->index();
            $table->text('notes')->nullable();
            $table->text('discrepancy_notes')->nullable();
            $table->text('cancellation_reason')->nullable();
            $table->timestamp('approved_at')->nullable();
            $table->timestamp('dispatched_at')->nullable();
            $table->timestamp('received_at')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->timestamps();
            $table->index(['from_location_id', 'status']);
            $table->index(['to_location_id', 'status']);
        });

        Schema::create('inventory_transfer_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('inventory_transfer_id')->constrained()->cascadeOnDelete();
            $table->foreignId('product_id')->constrained()->restrictOnDelete();
            $table->decimal('requested_quantity', 12, 3);
            $table->decimal('dispatched_quantity', 12, 3)->default(0);
            $table->decimal('received_quantity', 12, 3)->default(0);
            $table->text('discrepancy_note')->nullable();
            $table->timestamps();
            $table->unique(['inventory_transfer_id', 'product_id']);
        });

        DB::transaction(function () {
            $primaryLocation = DB::table('store_locations')
                ->where('is_primary', true)
                ->where('is_active', true)
                ->orderBy('id')
                ->first();

            if (! $primaryLocation) {
                $primaryLocation = DB::table('store_locations')
                    ->where('code', 'MAIN')
                    ->first();

                if ($primaryLocation) {
                    DB::table('store_locations')
                        ->where('id', $primaryLocation->id)
                        ->update(['is_primary' => true, 'is_active' => true, 'updated_at' => now()]);
                } else {
                    $locationId = DB::table('store_locations')->insertGetId([
                        'code' => 'MAIN',
                        'name' => 'Main Store',
                        'location_type' => 'store',
                        'country' => 'GH',
                        'timezone' => 'Africa/Accra',
                        'currency' => 'GHS',
                        'is_primary' => true,
                        'is_active' => true,
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]);
                    $primaryLocation = (object) ['id' => $locationId];
                }
            }

            foreach (DB::table('products')->orderBy('id')->get(['id', 'stock', 'reorder_level']) as $product) {
                $balances = DB::table('location_stock')
                    ->where('product_id', $product->id)
                    ->whereNull('product_variant_id');
                $currentMilli = (int) round((float) (clone $balances)->sum('stock') * 1000);
                $legacyMilli = (int) round((float) $product->stock * 1000);
                $primaryBalance = (clone $balances)
                    ->where('store_location_id', $primaryLocation->id)
                    ->first();

                if (! $primaryBalance) {
                    DB::table('location_stock')->insert([
                        'store_location_id' => $primaryLocation->id,
                        'product_id' => $product->id,
                        'product_variant_id' => null,
                        'stock' => number_format(max(0, $legacyMilli - $currentMilli) / 1000, 3, '.', ''),
                        'reserved_stock' => '0.000',
                        'reorder_level' => $product->reorder_level,
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]);
                } elseif ($legacyMilli > $currentMilli) {
                    DB::table('location_stock')
                        ->where('id', $primaryBalance->id)
                        ->update([
                            'stock' => number_format(((int) round((float) $primaryBalance->stock * 1000) + $legacyMilli - $currentMilli) / 1000, 3, '.', ''),
                            'updated_at' => now(),
                        ]);
                }

                if ($currentMilli > $legacyMilli) {
                    DB::table('products')
                        ->where('id', $product->id)
                        ->update(['stock' => number_format($currentMilli / 1000, 3, '.', '')]);
                }
            }

            DB::table('sales')
                ->whereNull('store_location_id')
                ->update(['store_location_id' => $primaryLocation->id]);

            if (Schema::hasColumn('purchase_orders', 'store_location_id')) {
                DB::table('purchase_orders')
                    ->whereNull('store_location_id')
                    ->update(['store_location_id' => $primaryLocation->id]);
            }
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('inventory_transfer_items');
        Schema::dropIfExists('inventory_transfers');
    }
};
