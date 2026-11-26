<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
|--------------------------------------------------------------------------
| purchase_items.taxable_amount
|--------------------------------------------------------------------------
|
| PurchaseController / PurchaseService and the PurchaseItem model save
| taxable_amount, but no migration created the column, so purchases failed
| on a freshly migrated database. Guarded so databases where the column was
| added manually are left unchanged.
|
*/

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('purchase_items', 'taxable_amount')) {
            return;
        }

        Schema::table('purchase_items', function (Blueprint $table) {
            $table->decimal('taxable_amount', 15, 2)
                ->default(0)
                ->after('discount');
        });
    }

    public function down(): void
    {
        // Intentionally left empty: the column may pre-date this migration
        // on existing databases, so it is not dropped on rollback.
    }
};
