<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('product_stock_hold_sets')) {
            Schema::create('product_stock_hold_sets', function (Blueprint $table) {
                $table->unsignedBigInteger('payment_id')->primary();
            });
        }

        DB::table('product_stock_hold_sets')->insertOrIgnoreUsing(
            ['payment_id'], DB::table('product_stock_holds')->select('payment_id')->distinct()
        );
    }

    public function down(): void
    {
        Schema::dropIfExists('product_stock_hold_sets');
    }
};
