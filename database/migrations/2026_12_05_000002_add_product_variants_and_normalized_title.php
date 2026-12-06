<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->string('normalized_title', 255)->nullable()->after('title');
            $table->string('source', 20)->default('manual')->after('catalog_synced_at');
            $table->timestamp('archived_at')->nullable()->after('source');
            $table->index('normalized_title');
        });

        Schema::create('product_variants', function (Blueprint $table) {
            $table->id();
            $table->foreignId('product_id')->constrained('products')->cascadeOnDelete();
            $table->string('sku_ref', 64)->unique();
            $table->decimal('price', 10, 2)->default(0);
            $table->boolean('is_active')->default(1);
            $table->boolean('is_default')->default(0);
            $table->enum('attribute_type', ['meal_deal', 'size', 'dip', 'other'])->nullable();
            $table->string('attribute_name', 100)->nullable();
            $table->integer('sort_order')->default(0);
            $table->timestamps();
        });

        Schema::table('product_options', function (Blueprint $table) {
            $table->foreignId('variant_id')->nullable()->after('product_id')
                ->constrained('product_variants')->nullOnDelete();
        });

        Schema::table('product_option_items', function (Blueprint $table) {
            $table->string('display_name', 255)->nullable()->after('override_price');
            $table->string('size', 20)->nullable()->after('display_name');
        });
    }

    public function down(): void
    {
        Schema::table('product_option_items', function (Blueprint $table) {
            $table->dropColumn(['display_name', 'size']);
        });

        Schema::table('product_options', function (Blueprint $table) {
            $table->dropConstrainedForeignId('variant_id');
        });

        Schema::dropIfExists('product_variants');

        Schema::table('products', function (Blueprint $table) {
            $table->dropIndex(['normalized_title']);
            $table->dropColumn(['normalized_title', 'source', 'archived_at']);
        });
    }
};