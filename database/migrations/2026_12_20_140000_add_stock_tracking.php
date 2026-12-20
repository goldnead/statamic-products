<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table) {
            if (! Schema::hasColumn('products', 'stock')) {
                $table->unsignedInteger('stock')->nullable();
            }
            if (! Schema::hasColumn('products', 'stock_held')) {
                $table->unsignedBigInteger('stock_held')->default(0);
            }
        });
        Schema::table('product_variants', function (Blueprint $table) {
            if (! Schema::hasColumn('product_variants', 'stock_held')) {
                $table->unsignedBigInteger('stock_held')->default(0);
            }
            if (! Schema::hasColumn('product_variants', 'stock_threshold')) {
                $table->unsignedInteger('stock_threshold')->nullable();
            }
            if (! Schema::hasColumn('product_variants', 'stock_low')) {
                $table->boolean('stock_low')->default(false);
            }
        });
        if (! Schema::hasTable('product_stock_holds')) {
            Schema::create('product_stock_holds', function (Blueprint $table) {
                $table->unsignedBigInteger('payment_id');
                $table->string('handle', 191);
                $table->unsignedBigInteger('quantity');
                $table->string('status', 16);
                $table->timestamps();
                $table->primary(['payment_id', 'handle']);
            });
        }
        if (! Schema::hasTable('product_stock_movements')) {
            Schema::create('product_stock_movements', function (Blueprint $table) {
                $table->id();
                $table->string('handle', 191);
                $table->unsignedBigInteger('payment_id')->nullable();
                $table->string('type', 16);
                $table->bigInteger('quantity')->nullable();
                $table->unsignedInteger('stock_before')->nullable();
                $table->unsignedInteger('stock_after')->nullable();
                $table->string('user_id')->nullable();
                $table->text('reason')->nullable();
                $table->timestamp('created_at');
            });
        }
        foreach (['handle', 'payment_id'] as $column) {
            if (! Schema::hasIndex('product_stock_movements', [$column])) {
                Schema::table('product_stock_movements', fn (Blueprint $table) => $table->index($column));
            }
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('product_stock_movements');
        Schema::dropIfExists('product_stock_holds');
        if (Schema::hasColumn('product_variants', 'stock_held')) {
            Schema::table('product_variants', fn (Blueprint $table) => $table->dropColumn(['stock_held', 'stock_threshold', 'stock_low']));
        }
        if (Schema::hasColumn('products', 'stock_held')) {
            Schema::table('products', fn (Blueprint $table) => $table->dropColumn(['stock', 'stock_held']));
        }
    }
};
