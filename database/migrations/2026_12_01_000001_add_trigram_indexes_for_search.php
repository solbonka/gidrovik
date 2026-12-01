<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        // Enable pg_trgm extension for GIN trigram indexes
        DB::statement('CREATE EXTENSION IF NOT EXISTS pg_trgm');

        Schema::table('products', function (Blueprint $table) {
            // GIN trigram indexes for LIKE '%...%' searches
            $table->index('name')->useRaw('gin(name gin_trgm_ops)');
            $table->index('code')->useRaw('gin(code gin_trgm_ops)');
            $table->index('article')->useRaw('gin(article gin_trgm_ops)');
        });

        Schema::table('product_characteristic_values', function (Blueprint $table) {
            // GIN trigram index on characteristic values for search
            $table->index('value')->useRaw('gin(value gin_trgm_ops)');
        });

        Schema::table('characteristics', function (Blueprint $table) {
            // Index for characteristic name search
            $table->index('name')->useRaw('gin(name gin_trgm_ops)');
        });

        // Additional indexes for racks/search performance
        Schema::table('locations', function (Blueprint $table) {
            $table->index('rack_id');
        });

        Schema::table('stock_movements', function (Blueprint $table) {
            // Index for incoming/outgoing movements count
            $table->index('from_location_id');
            $table->index('to_location_id');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->dropIndex(['name']);
            $table->dropIndex(['code']);
            $table->dropIndex(['article']);
        });

        Schema::table('product_characteristic_values', function (Blueprint $table) {
            $table->dropIndex(['value']);
        });

        Schema::table('characteristics', function (Blueprint $table) {
            $table->dropIndex(['name']);
        });

        Schema::table('locations', function (Blueprint $table) {
            $table->dropIndex(['rack_id']);
        });

        Schema::table('stock_movements', function (Blueprint $table) {
            $table->dropIndex(['from_location_id']);
            $table->dropIndex(['to_location_id']);
        });

        DB::statement('DROP EXTENSION IF EXISTS pg_trgm');
    }
};
