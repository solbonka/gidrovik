<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table) {
            // Ref_Key номенклатуры в 1С (OData) — для точного сопоставления
            $table->string('onec_ref_key', 64)->nullable()->index()->after('code');
        });

        Schema::table('orders', function (Blueprint $table) {
            // Ref_Key документа заказа в 1С и факт выгрузки
            $table->string('onec_guid', 64)->nullable()->index()->after('status');
            $table->timestamp('onec_exported_at')->nullable()->after('onec_guid');
            // Факт списания остатков на сайте по заказу (для возврата при отмене)
            $table->timestamp('stock_deducted_at')->nullable()->after('onec_exported_at');
        });

        // Остатки по заказам могут уходить в минус — нужна знаковая decimal-колонка
        Schema::table('product_location', function (Blueprint $table) {
            $table->decimal('quantity', 12, 3)->default(0)->change();
        });
    }

    public function down(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->dropIndex(['onec_ref_key']);
            $table->dropColumn('onec_ref_key');
        });

        Schema::table('orders', function (Blueprint $table) {
            $table->dropIndex(['onec_guid']);
            $table->dropColumn(['onec_guid', 'onec_exported_at', 'stock_deducted_at']);
        });

        Schema::table('product_location', function (Blueprint $table) {
            $table->unsignedInteger('quantity')->default(0)->change();
        });
    }
};
