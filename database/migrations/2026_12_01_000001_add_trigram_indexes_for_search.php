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

        // GIN trigram indexes for LIKE '%...%' searches (unique names to avoid conflict with existing B-tree)
        DB::statement('CREATE INDEX products_name_trgm ON products USING gin (name gin_trgm_ops)');
        DB::statement('CREATE INDEX products_code_trgm ON products USING gin (code gin_trgm_ops)');
        DB::statement('CREATE INDEX products_article_trgm ON products USING gin (article gin_trgm_ops)');

        // GIN trigram index on characteristic values for search
        DB::statement('CREATE INDEX pcv_value_trgm ON product_characteristic_values USING gin (value gin_trgm_ops)');

        // Index for characteristic name search
        DB::statement('CREATE INDEX characteristics_name_trgm ON characteristics USING gin (name gin_trgm_ops)');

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
        Schema::table('locations', function (Blueprint $table) {
            $table->dropIndex(['rack_id']);
        });

        Schema::table('stock_movements', function (Blueprint $table) {
            $table->dropIndex(['from_location_id']);
            $table->dropIndex(['to_location_id']);
        });

        DB::statement('DROP INDEX IF EXISTS products_name_trgm');
        DB::statement('DROP INDEX IF EXISTS products_code_trgm');
        DB::statement('DROP INDEX IF EXISTS products_article_trgm');
        DB::statement('DROP INDEX IF EXISTS pcv_value_trgm');
        DB::statement('DROP INDEX IF EXISTS characteristics_name_trgm');

        DB::statement('DROP EXTENSION IF EXISTS pg_trgm');
    }
};
