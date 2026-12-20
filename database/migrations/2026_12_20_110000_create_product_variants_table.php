<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('products', 'options')) {
            Schema::table('products', fn (Blueprint $table) => $table->json('options')->nullable());
        }

        if (Schema::hasTable('product_variants')) {
            return;
        }

        Schema::create('product_variants', function (Blueprint $table) {
            $table->id();
            $table->foreignId('product_id')->index()->constrained()->cascadeOnDelete();
            $table->string('sku', 191)->unique();
            $table->json('options');
            $table->unsignedInteger('amount_cent')->nullable();
            $table->unsignedInteger('stock')->nullable();
            $table->boolean('active')->default(true);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('product_variants');
        if (Schema::hasColumn('products', 'options')) {
            Schema::table('products', fn (Blueprint $table) => $table->dropColumn('options'));
        }
    }
};
