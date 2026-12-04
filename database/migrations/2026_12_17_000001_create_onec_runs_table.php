<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('onec_runs', function (Blueprint $table) {
            $table->id();
            // import | export
            $table->string('type', 16);
            // queued | running | success | failed
            $table->string('status', 16)->default('queued')->index();
            // Параметры запуска (create_new, sync_names, dry_run и т.п.)
            $table->json('params')->nullable();
            // Итоговая статистика команды
            $table->json('stats')->nullable();
            // Текстовый вывод команды (хвост)
            $table->text('output')->nullable();
            $table->text('error')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('onec_runs');
    }
};
