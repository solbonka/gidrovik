<?php

namespace App\Queue\Jobs;

use App\Models\OneCRun;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * Фоновый запуск обмена с 1С (импорт номенклатуры/продаж, выгрузка заказов).
 *
 * Долгие OData-операции не должны выполняться в веб-запросе —
 * job ставится в очередь (RabbitMQ), прогресс пишется в кэш
 * (onec.progress.*), итог — в onec_runs.
 */
class RunOneCSync implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /** Без повторов: частичный импорт/экспорт не должен перезапускаться молча */
    public int $tries = 1;

    public int $timeout = 3600;

    /**
     * @param  'import'|'export'|'sales'  $type
     * @param  array<string, mixed>  $params  опции artisan-команды
     */
    public function __construct(
        public string $type,
        public array $params = [],
        public ?int $runId = null,
    ) {}

    public function handle(): void
    {
        $run = $this->runId !== null ? OneCRun::query()->find($this->runId) : null;

        $run?->update([
            'status' => 'running',
            'started_at' => now(),
        ]);

        try {
            $command = match ($this->type) {
                'import' => 'onec:import',
                'sales' => 'onec:import-sales',
                default => 'onec:export-orders',
            };

            $exitCode = Artisan::call($command, $this->params);
            $output = mb_substr(Artisan::output(), -60000);

            $run?->update([
                'status' => $exitCode === 0 ? 'success' : 'failed',
                'stats' => Cache::get("onec.stats.{$this->type}"),
                'output' => $output,
                'error' => $exitCode === 0 ? null : 'Команда завершилась с кодом '.$exitCode,
                'finished_at' => now(),
            ]);
        } catch (Throwable $e) {
            $run?->update([
                'status' => 'failed',
                'error' => $e->getMessage(),
                'finished_at' => now(),
            ]);

            throw $e;
        }
    }
}
