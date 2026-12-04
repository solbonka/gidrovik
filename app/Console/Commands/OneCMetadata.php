<?php

namespace App\Console\Commands;

use App\Services\OneC\OneCClient;
use Illuminate\Console\Command;

class OneCMetadata extends Command
{
    protected $signature = 'onec:metadata
        {--out= : Сохранить $metadata в файл}';

    protected $description = 'Получить $metadata OData-интерфейса 1С и список доступных сущностей';

    public function handle(OneCClient $client): int
    {
        if (! $client->isConfigured()) {
            $this->error('1С не настроена. Заполните ONEC_ENABLED, ONEC_BASE_URL, ONEC_USERNAME, ONEC_PASSWORD в .env');

            return self::FAILURE;
        }

        $this->info('Загрузка $metadata из 1С...');

        try {
            $xml = $client->metadata();
        } catch (\Throwable $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        // Ищем EntitySet: <EntitySet Name="Catalog_Номенклатура" EntityType="...">
        preg_match_all('/<EntitySet\s+Name="([^"]+)"/', $xml, $matches);
        $entitySets = $matches[1];

        $this->info('Доступные EntitySet ('.count($entitySets).'):');

        foreach ($entitySets as $name) {
            $kind = str_starts_with($name, 'Catalog_') ? 'Catalog'
                : (str_starts_with($name, 'Document_') ? 'Document'
                : (str_starts_with($name, 'InformationRegister_') || str_starts_with($name, 'AccumulationRegister_') ? 'Register' : 'Other'));

            $this->line("  [{$kind}] {$name}");
        }

        $path = $this->option('out');

        if (is_string($path) && $path !== '') {
            file_put_contents($path, $xml);
            $this->info('XML $metadata сохранён в '.$path);
        } else {
            $default = storage_path('app/onec_metadata.xml');
            file_put_contents($default, $xml);
            $this->comment('Полный $metadata сохранён в '.$default);
        }

        return self::SUCCESS;
    }
}
