<?php

namespace App\Console\Commands;

use App\Models\Product;
use App\Services\OneC\OneCClient;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class OneCImport extends Command
{
    protected $signature = 'onec:import
        {--dry-run : Только разбор, без записи в БД}
        {--sync-names : Обновлять также name/code/article товара из 1С}
        {--create-new : Создавать товары для позиций 1С, которых нет на сайте (кроме названий на «РВД»)}';

    protected $description = 'Импорт номенклатуры и розничных цен из 1С по OData';

    public function handle(OneCClient $client): int
    {
        ini_set('memory_limit', '2G');

        if (! $client->isConfigured()) {
            $this->error('1С не настроена. Заполните ONEC_* в .env (см. .env.example)');

            return self::FAILURE;
        }

        $entity = (string) config('onec.nomenclature_entity');
        $fields = (array) config('onec.fields', []);

        $this->info("Загрузка номенклатуры из {$entity}...");

        $this->reportProgress('nomenclature', 0);

        $query = $this->listQuery('onec.nomenclature_select', 'onec.nomenclature_orderby');
        $bar = $this->output->createProgressBar();
        $bar->setFormat(' %current% записей %elapsed:6s%');
        $bar->start();
        $loaded = 0;

        try {
            $items = $client->getAll($entity, $query, 200, function (int $count) use ($bar, &$loaded): void {
                $bar->advance($count - $loaded);
                $loaded = $count;
                $this->reportProgress('nomenclature', $count);
            });
        } catch (\Throwable $e) {
            $bar->finish();
            $this->newLine();
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $bar->finish();
        $this->newLine();

        $this->reportProgress('matching', 0);

        // Страховка от дублей при нестабильной пагинации 1С
        $before = count($items);
        $items = $this->dedupeByRefKey($items, $fields);

        if (count($items) !== $before) {
            $this->warn('Удалено дублей записей: '.($before - count($items)));
        }

        $this->info('Получено позиций: '.count($items));

        // Цены: ref_key номенклатуры => цена
        $prices = $this->loadPrices($client);

        $stats = [
            'matched_ref' => 0,
            'matched_code' => 0,
            'matched_article' => 0,
            'unmatched' => 0,
            'created' => 0,
            'skipped_rvd' => 0,
            'skipped_no_code' => 0,
            'prices_updated' => 0,
            'ref_keys_set' => 0,
            'names_updated' => 0,
            'skipped_empty' => 0,
            'skipped_inactive' => 0,
        ];

        $syncNames = (bool) $this->option('sync-names');
        $createNew = (bool) $this->option('create-new');
        $dryRun = (bool) $this->option('dry-run');

        // Занятые slug'и (unique-индекс) — пополняется по мере создания
        $usedSlugs = array_fill_keys(
            Product::query()->whereNotNull('slug')->pluck('slug')->all(),
            true
        );

        DB::transaction(function () use ($items, $prices, $fields, $syncNames, $createNew, $dryRun, &$usedSlugs, &$stats): void {
            foreach ($items as $row) {
                $refKey = $this->str($row[$fields['ref_key'] ?? 'Ref_Key'] ?? null);
                $name = $this->str($row[$fields['name'] ?? 'Description'] ?? null);
                $code = $this->str($row[$fields['code'] ?? 'Code'] ?? null);
                $article = $this->str($row[$fields['article'] ?? 'Артикул'] ?? null);

                // Пропускаем группы (папки) и помеченные на удаление
                $isFolder = (bool) ($row[$fields['is_folder'] ?? 'IsFolder'] ?? false);
                $deleted = (bool) ($row[$fields['deletion_mark'] ?? 'DeletionMark'] ?? false);

                if ($isFolder || $deleted) {
                    $stats['skipped_inactive']++;

                    continue;
                }

                if ($refKey === '' && $name === '' && $code === '') {
                    $stats['skipped_empty']++;

                    continue;
                }

                $product = $this->matchProduct($refKey, $code, $article, $stats);

                if ($product === null) {
                    if (! $createNew) {
                        $stats['unmatched']++;

                        continue;
                    }

                    // РВД (рукава высокого давления) не загружаем на сайт
                    if ($name !== null && preg_match('/^РВД/iu', $name) === 1) {
                        $stats['skipped_rvd']++;

                        continue;
                    }

                    // code — NOT NULL + UNIQUE, без него товар не создаём
                    if ($code === null) {
                        $stats['skipped_no_code']++;

                        continue;
                    }

                    $productName = $name ?? $code;
                    $price = $prices[$refKey ?? ''] ?? null;

                    $attributes = [
                        'name' => $productName,
                        'slug' => $this->uniqueSlug($productName, $code, $usedSlugs),
                        'code' => $code,
                        'article' => $article,
                        'onec_ref_key' => $refKey,
                        'retail_price' => $price ?? 0,
                        'unit' => 'шт.',
                        'stock_mode' => 'quantity',
                        'is_active' => true,
                        'published' => false,
                    ];

                    if (! $dryRun) {
                        Product::query()->create($attributes);
                    }

                    $stats['created']++;

                    continue;
                }

                $update = [];

                if ($refKey !== '' && $product->onec_ref_key !== $refKey) {
                    $update['onec_ref_key'] = $refKey;
                    $stats['ref_keys_set']++;
                }

                $price = $prices[$refKey] ?? null;

                if ($price !== null && bccomp((string) $product->retail_price, (string) $price, 2) !== 0) {
                    $update['retail_price'] = $price;
                    $stats['prices_updated']++;
                }

                if ($syncNames) {
                    if ($name !== '' && $product->name !== $name) {
                        $update['name'] = $name;
                        $update['slug'] = Str::slug($name);
                        $stats['names_updated']++;
                    }
                    if ($code !== '' && $product->code !== $code) {
                        $update['code'] = $code;
                    }
                    if ($article !== '' && $product->article !== $article) {
                        $update['article'] = $article;
                    }
                }

                if ($update !== [] && ! $dryRun) {
                    $product->update($update);
                }
            }
        });

        $this->newLine();
        $this->info('Итоги импорта:');
        $this->line("  Совпадений по Ref_Key 1С: {$stats['matched_ref']}");
        $this->line("  Совпадений по коду:      {$stats['matched_code']}");
        $this->line("  Совпадений по артикулу:  {$stats['matched_article']}");
        $this->line("  Не найдено в каталоге:   {$stats['unmatched']}");
        $this->line("  Создано новых товаров:   {$stats['created']}");

        if ($stats['skipped_rvd'] > 0) {
            $this->line("  Пропущено РВД:          {$stats['skipped_rvd']}");
        }

        if ($stats['skipped_no_code'] > 0) {
            $this->warn("  Пропущено без кода:     {$stats['skipped_no_code']}");
        }
        $this->line("  Обновлено цен:           {$stats['prices_updated']}");
        $this->line("  Проставлено Ref_Key:     {$stats['ref_keys_set']}");

        if ($syncNames) {
            $this->line("  Обновлено наименований: {$stats['names_updated']}");
        }

        if ($stats['skipped_empty'] > 0) {
            $this->warn("  Пропущено пустых записей: {$stats['skipped_empty']}");
        }

        if ($stats['skipped_inactive'] > 0) {
            $this->line("  Пропущено папок/помеченных: {$stats['skipped_inactive']}");
        }

        if ($dryRun) {
            $this->comment('Dry-run: запись не выполнялась.');
        }

        if ($prices === []) {
            $this->warn('Цены не загружены — проверьте ONEC_PRICES_ENTITY / ONEC_PRICE_TYPE_REF');
        }

        // Статистика для админки (OneCController::status)
        Cache::put('onec.stats.import', $stats, now()->addDay());
        Cache::put('onec.progress.import', [
            'stage' => 'done',
            'loaded' => count($items),
            'updated_at' => now()->toIso8601String(),
        ], now()->addDay());

        return self::SUCCESS;
    }

    /**
     * Прогресс выгрузки для админки (читается через OneCController::status).
     */
    private function reportProgress(string $stage, int $loaded): void
    {
        Cache::put('onec.progress.import', [
            'stage' => $stage,
            'loaded' => $loaded,
            'updated_at' => now()->toIso8601String(),
        ], now()->addDay());
    }

    /**
     * Загружает карту «Ref_Key номенклатуры => цена» из настроенной сущности цен.
     *
     * @return array<string, float>
     */
    private function loadPrices(OneCClient $client): array
    {
        $prices = [];

        $entity = config('onec.prices_entity');

        if (! is_string($entity) || $entity === '') {
            return $prices;
        }

        $priceFields = (array) config('onec.price_fields', []);
        $priceTypeRef = config('onec.price_type_ref');
        $recordSetField = $priceFields['record_set'] ?? 'RecordSet';

        $this->info("Загрузка цен из {$entity}...");

        $this->reportProgress('prices', 0);

        $bar = $this->output->createProgressBar();
        $bar->setFormat(' %current% записей регистра %elapsed:6s%');
        $bar->start();
        $loaded = 0;

        try {
            $records = $client->getAll(
                $entity,
                $this->listQuery('onec.prices_select', 'onec.prices_orderby'),
                200,
                function (int $count) use ($bar, &$loaded): void {
                    $bar->advance($count - $loaded);
                    $loaded = $count;
                    $this->reportProgress('prices', $count);
                }
            );
        } catch (\Throwable $e) {
            $bar->finish();
            $this->newLine();
            $this->warn("Не удалось загрузить цены ({$entity}): {$e->getMessage()}");

            return $prices;
        }

        $bar->finish();
        $this->newLine();

        // Регистр отдаёт записи-регистраторы с вложенным RecordSet.
        // Берём самую свежую цену (по Period) для каждого товара и вида цены.
        $latest = [];

        foreach ($records as $record) {
            $recordSet = $record[$recordSetField] ?? null;

            if ($recordSet === null) {
                continue;
            }

            // На случай, если RecordSet пришёл одиночным объектом
            if (isset($recordSet[$priceFields['owner'] ?? 'Номенклатура_Key'])) {
                $recordSet = [$recordSet];
            }

            if (! is_array($recordSet)) {
                continue;
            }

            foreach ($recordSet as $line) {
                if (! is_array($line)) {
                    continue;
                }

                if (($line[$priceFields['active'] ?? 'Active'] ?? true) === false) {
                    continue;
                }

                if (
                    is_string($priceTypeRef) && $priceTypeRef !== ''
                    && ($line[$priceFields['price_type'] ?? 'ТипЦен_Key'] ?? null) !== $priceTypeRef
                ) {
                    continue;
                }

                $ownerKey = $this->str($line[$priceFields['owner'] ?? 'Номенклатура_Key'] ?? null);
                $price = $this->toFloat($line[$priceFields['price'] ?? 'Цена'] ?? null);
                $period = (string) ($line[$priceFields['period'] ?? 'Period'] ?? '');

                if ($ownerKey === null || $price === null) {
                    continue;
                }

                if (! isset($latest[$ownerKey]) || strcmp($period, $latest[$ownerKey]['period']) > 0) {
                    $latest[$ownerKey] = ['period' => $period, 'price' => $price];
                }
            }
        }

        foreach ($latest as $ownerKey => $data) {
            $prices[$ownerKey] = $data['price'];
        }

        $this->info('Загружено цен: '.count($prices));

        return $prices;
    }

    /**
     * Матчит товар 1С с товаром сайта: Ref_Key -> code -> article.
     *
     * @param  array<string, int>  $stats
     */
    private function matchProduct(?string $refKey, ?string $code, ?string $article, array &$stats): ?Product
    {
        if ($refKey !== null && $refKey !== '') {
            $product = Product::query()->where('onec_ref_key', $refKey)->first();

            if ($product !== null) {
                $stats['matched_ref']++;

                return $product;
            }
        }

        if ($code !== null && $code !== '') {
            $product = Product::query()->where('code', $code)->first();

            if ($product !== null) {
                $stats['matched_code']++;

                return $product;
            }
        }

        if ($article !== null && $article !== '') {
            $product = Product::query()->where('article', $article)->first();

            if ($product !== null) {
                $stats['matched_article']++;

                return $product;
            }
        }

        return null;
    }

    /**
     * Генерирует уникальный slug (unique-индекс products_slug_unique).
     *
     * @param  array<string, true>  $usedSlugs
     */
    private function uniqueSlug(string $name, string $code, array &$usedSlugs): string
    {
        $base = Str::slug($name);

        if ($base === '') {
            $base = 'product-'.Str::slug($code);
        }

        $slug = $base;
        $i = 2;

        while (isset($usedSlugs[$slug])) {
            $slug = $base.'-'.$i++;
        }

        $usedSlugs[$slug] = true;

        return $slug;
    }

    /**
     * Формирует OData-запрос с $select/$orderby из конфига.
     *
     * @return array<string, string>
     */
    private function listQuery(string $selectKey, string $orderbyKey): array
    {
        $query = [];

        $select = config($selectKey);

        if (is_string($select) && trim($select) !== '') {
            $query['$select'] = trim($select);
        }

        $orderby = config($orderbyKey);

        if (is_string($orderby) && trim($orderby) !== '') {
            $query['$orderby'] = trim($orderby);
        }

        return $query;
    }

    /**
     * Убирает дубли по Ref_Key (страховка на случай пересечения страниц).
     *
     * @param  array<int, array<string, mixed>>  $items
     * @param  array<string, mixed>  $fields
     * @return array<int, array<string, mixed>>
     */
    private function dedupeByRefKey(array $items, array $fields): array
    {
        $refField = $fields['ref_key'] ?? 'Ref_Key';
        $seen = [];
        $result = [];

        foreach ($items as $row) {
            $key = $row[$refField] ?? null;

            if (is_string($key) && $key !== '') {
                if (isset($seen[$key])) {
                    continue;
                }

                $seen[$key] = true;
            }

            $result[] = $row;
        }

        return $result;
    }

    private function str(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $value = trim($value);

        return $value !== '' ? $value : null;
    }

    private function toFloat(mixed $value): ?float
    {
        if (is_int($value) || is_float($value)) {
            return (float) $value;
        }

        if (is_string($value) && is_numeric($value)) {
            return (float) $value;
        }

        return null;
    }
}
