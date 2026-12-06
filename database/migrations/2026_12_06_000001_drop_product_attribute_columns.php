<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $existing = Schema::getColumnListing('products');

            $drop = array_values(array_intersect(
                ['has_attribute', 'attribute_name', 'attribute_price', 'attribute_sku_ref'],
                $existing
            ));

            if ($drop !== []) {
                $table->dropColumn($drop);
            }
        });
    }

    public function down(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $existing = Schema::getColumnListing('products');

            if (!in_array('has_attribute', $existing, true)) {
                $table->boolean('has_attribute')->default(0);
            }

            if (!in_array('attribute_name', $existing, true)) {
                $table->string('attribute_name')->nullable();
            }

            if (!in_array('attribute_price', $existing, true)) {
                $table->decimal('attribute_price', 10, 2)->default(0);
            }

            if (!in_array('attribute_sku_ref', $existing, true)) {
                $table->string('attribute_sku_ref')->nullable();
            }
        });
    }
};
