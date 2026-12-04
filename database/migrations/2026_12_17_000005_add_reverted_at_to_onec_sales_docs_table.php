<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('onec_sales_docs', function (Blueprint $table) {
            // Когда документ был отменён/распроведён в 1С и списание сторнировано
            $table->timestamp('reverted_at')->nullable()->after('processed_at');
        });
    }

    public function down(): void
    {
        Schema::table('onec_sales_docs', function (Blueprint $table) {
            $table->dropColumn('reverted_at');
        });
    }
};
