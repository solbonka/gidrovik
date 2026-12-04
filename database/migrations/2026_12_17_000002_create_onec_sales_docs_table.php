<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('onec_sales_docs', function (Blueprint $table) {
            $table->id();

            // Ref_Key документа реализации в 1С (GUID)
            $table->string('onec_guid', 64)->unique();

            $table->string('doc_number', 64)->nullable();
            $table->date('doc_date')->nullable();

            // Сколько строк ТЧ «Товары» было в документе
            $table->unsignedInteger('items_count')->default(0);

            // Статистика обработки документа (сколько списано/не найдено)
            $table->json('stats')->nullable();

            $table->timestamp('processed_at')->nullable();

            $table->timestamps();

            $table->index('doc_date');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('onec_sales_docs');
    }
};
