<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('onec_sales_docs', function (Blueprint $table) {
            // Ref_Key документа «Заказ покупателя» в 1С (поле БП_Заказ_Key)
            $table->string('order_guid', 64)->nullable()->after('onec_guid')->index();
        });
    }

    public function down(): void
    {
        Schema::table('onec_sales_docs', function (Blueprint $table) {
            $table->dropIndex(['order_guid']);
            $table->dropColumn('order_guid');
        });
    }
};
