<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('onec_sales_docs', function (Blueprint $table) {
            // Тип документа-источника: sale — реализация, production — выпуск продукции
            $table->string('doc_type', 20)->default('sale')->after('onec_guid')->index();
        });
    }

    public function down(): void
    {
        Schema::table('onec_sales_docs', function (Blueprint $table) {
            $table->dropIndex(['doc_type']);
            $table->dropColumn('doc_type');
        });
    }
};
