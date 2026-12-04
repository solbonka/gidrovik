<?php

namespace App\Console\Commands;

use App\Services\OneC\OneCClient;
use Illuminate\Console\Command;

class OneCProbe extends Command
{
    protected $signature = 'onec:probe
        {entity : Имя сущности, например Catalog_Номенклатура}
        {--limit=3 : Количество записей для выборки}
        {--keys : Показать только имена полей первой записи}';

    protected $description = 'Пробная выгрузка записей сущности 1С для анализа структуры полей';

    public function handle(OneCClient $client): int
    {
        if (! $client->isConfigured()) {
            $this->error('1С не настроена. Заполните ONEC_* в .env');

            return self::FAILURE;
        }

        $entity = $this->argument('entity');
        $entity = is_string($entity) ? $entity : '';
        $limit = max(1, (int) $this->option('limit'));

        try {
            $page = $client->getPage($entity, ['$top' => $limit]);
            $rows = $page['value'];
        } catch (\Throwable $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        if ($rows === []) {
            $this->warn("Сущность {$entity} пуста или недоступна");

            return self::SUCCESS;
        }

        $this->info("Сущность {$entity}: записей в выборке — ".count($rows));

        if ($this->option('keys')) {
            $this->line('Поля: '.implode(', ', array_keys($rows[0])));

            return self::SUCCESS;
        }

        foreach (array_slice($rows, 0, $limit) as $i => $row) {
            $this->newLine();
            $this->comment('--- Запись '.($i + 1).' ---');
            $this->line((string) json_encode($row, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT | JSON_PARTIAL_OUTPUT_ON_ERROR));
        }

        return self::SUCCESS;
    }
}
