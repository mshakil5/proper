<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->json('hubrise_variants')->nullable()->after('sku_ref');
            $table->timestamp('catalog_synced_at')->nullable()->after('hubrise_variants');
            $table->string('attribute_sku_ref')->nullable()->after('attribute_price');
        });

        Schema::table('product_options', function (Blueprint $table) {
            $table->string('hubrise_ref')->nullable()->after('id');
            $table->boolean('is_active')->default(1)->after('is_required');
        });

        Schema::table('product_option_items', function (Blueprint $table) {
            $table->boolean('is_active')->default(1)->after('override_price');
        });
    }

    public function down(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->dropColumn(['hubrise_variants', 'catalog_synced_at', 'attribute_sku_ref']);
        });

        Schema::table('product_options', function (Blueprint $table) {
            $table->dropColumn(['hubrise_ref', 'is_active']);
        });

        Schema::table('product_option_items', function (Blueprint $table) {
            $table->dropColumn('is_active');
        });
    }
};
