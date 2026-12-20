<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('product_catalogue_handles')) {
            Schema::create('product_catalogue_handles', function (Blueprint $table) {
                $table->string('handle', 191)->primary();
                $table->foreignId('product_id')->nullable()->unique()->constrained()->cascadeOnDelete();
                $table->foreignId('variant_id')->nullable()->unique()->constrained('product_variants')->cascadeOnDelete();
            });
        }

        DB::transaction(function () {
            foreach (['products' => ['handle', 'product_id'], 'product_variants' => ['sku', 'variant_id']] as $table => [$column, $owner]) {
                DB::table('product_catalogue_handles')->insertUsing(['handle', $owner],
                    DB::table($table)->select($column, 'id')->whereNotIn('id',
                        DB::table('product_catalogue_handles')->select($owner)->whereNotNull($owner)));
            }
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('product_catalogue_handles');
    }
};
