<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->string('tax_class')->nullable();
            $table->boolean('price_bound')->default(false);
            $table->string('gpsr_manufacturer')->nullable();
            $table->text('gpsr_address')->nullable();
            $table->string('gpsr_email')->nullable();
            $table->boolean('gpsr_outside_eu')->default(false);
            $table->text('gpsr_eu_responsible')->nullable();
            $table->text('gpsr_safety_instructions')->nullable();
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('products')) {
            return;
        }

        Schema::table('products', fn (Blueprint $table) => $table->dropColumn([
            'tax_class', 'price_bound', 'gpsr_manufacturer', 'gpsr_address', 'gpsr_email',
            'gpsr_outside_eu', 'gpsr_eu_responsible', 'gpsr_safety_instructions',
        ]));
    }
};
