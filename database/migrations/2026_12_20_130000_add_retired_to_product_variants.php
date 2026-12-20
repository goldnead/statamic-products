<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('product_variants', 'retired')) {
            Schema::table('product_variants', fn (Blueprint $table) => $table->boolean('retired')->default(false));
        }
    }

    public function down(): void
    {
        if (! Schema::hasColumn('product_variants', 'retired')) {
            return;
        }
        Schema::table('product_variants', fn (Blueprint $table) => $table->dropColumn('retired'));
    }
};
