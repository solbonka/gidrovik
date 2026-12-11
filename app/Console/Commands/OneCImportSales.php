<?php

namespace App\Console\Commands;

use App\Models\OneCSaleDoc;
use App\Models\Product;
use App\Services\Admin\StockMovementService;
use App\Services\OneC\OneCClient;
use App\Services\OrderStockService;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Импорт проведённых документов расхода из 1С для списания остатков на сайте.
 *
 * Источники (config/onec.php):
 *  - sale       — Document_РеализацияТоваровУслуг (продажи вне сайта)
 *  - production — Document_ОтчетПроизводстваЗаСмену (материалы выпуска)
 *
 * Продажи, проведённые в 1С вне интернет-магазина (в офисе, по телефону и т.п.),
 * не создают заказ на сайте — поэтому остатки product_location
 * уменьшаются здесь по документам 1С.
 *
 * Идемпотентность: обработанные документы фиксируются в onec_sales_docs
 * (с типом doc_type), повторный запуск их пропускает. Уход остатка
 * в минус разрешён. Если документ позже распроводят или пометят на
 * удаление — списание сторнируется; при повторном проведении — списывается снова.
 *
 * Стратегия загрузки ТЧ: при малом числе новых документов тянем ТЧ
 * каждого документа отдельным запросом; при массовом первичном импорте —
 * загружаем таблицу ТЧ целиком и группируем по документу.
 */
class OneCImportSales extends Command
{
    /** Порог числа новых документов, выше которого ТЧ грузится оптом */
    private const BULK_ITEMS_THRESHOLD = 500;

    protected $signature = 'onec:import-sales
        {--since= : Начальная дата документов YYYY-MM-DD (по умолчанию — с последней обработанной)}
        {--type= : Тип документа: sale|production (по умолчанию — все)}
        {--dry-run : Только разбор, без записи в БД}';

    protected $description = 'Импорт продаж и выпуска продукции из 1С, списание остатков на сайте';

    public function handle(OneCClient $client, OrderStockService $stockService, StockMovementService $stockMovements): int
    {
        ini_set('memory_limit', '1G');

        if (! $client->isConfigured()) {
            $this->error('1С не настроена. Заполните ONEC_* в .env (см. .env.example)');

            return self::FAILURE;
        }

        $hasSaleWarehouse = (is_numeric(config('onec.sale_warehouse_id')) && (int) config('onec.sale_warehouse_id') > 0)
            || (is_numeric(config('onec.order_stock_location_id')) && (int) config('onec.order_stock_location_id') > 0);

        if (! $hasSaleWarehouse) {
            $this->error('Не задан склад продаж: ONEC_SALE_WAREHOUSE_ID или ONEC_ORDER_STOCK_LOCATION_ID — остатки некуда списывать.');

            return self::FAILURE;
        }

        $typeFilter = $this->option('type');
        $typeFilter = is_string($typeFilter) && $typeFilter !== '' ? $typeFilter : null;

        $stats = [
            'docs_new' => 0,
            'docs_processed' => 0,
            'docs_skipped_processed' => 0,
            'docs_skipped_unposted' => 0,
            'docs_skipped_deleted' => 0,
            'docs_reverted' => 0,
            'docs_reposted' => 0,
            'lines_total' => 0,
            'lines_deducted' => 0,
            'lines_unmatched' => 0,
            'lines_length_mode' => 0,
            'lines_restored' => 0,
            'lines_picked' => 0,
        ];

        $dryRun = (bool) $this->option('dry-run');
        $failed = false;

        foreach ($this->sources() as $type => $source) {
            if ($typeFilter !== null && $type !== $typeFilter) {
                continue;
            }

            $this->newLine();
            $this->info("=== {$source['label']} ({$source['entity']}) ===");

            if (! $this->processSource($client, $stockService, $stockMovements, $type, $source, $stats, $dryRun)) {
                $failed = true;
            }
        }

        $this->printStats($stats);

        Cache::put('onec.stats.sales', $stats, now()->addDay());
        $this->reportProgress('done', $stats['docs_processed']);

        return $failed ? self::FAILURE : self::SUCCESS;
    }

    /**
     * Источники документов расхода: тип => настройки.
     *
     * @return array<string, array{label: string, entity: string, items_entity: string, orderby: string, doc_fields: array<string, string>, item_fields: array<string, string>, comment_prefix: string, pick_comment_prefix: string}>
     */
    private function sources(): array
    {
        $sources = [
            'sale' => [
                'label' => 'Продажи (реализации)',
                'entity' => (string) config('onec.sales_entity'),
                'items_entity' => (string) config('onec.sales_items_entity'),
                'orderby' => (string) (config('onec.sales_orderby') ?: 'Date'),
                'doc_fields' => (array) config('onec.sales_fields', []),
                'item_fields' => (array) config('onec.sales_item_fields', []),
                'comment_prefix' => 'Продажа 1С',
                'pick_comment_prefix' => 'Автокомплектация продажи 1С',
            ],
        ];

        if ((bool) config('onec.production_enabled', true)) {
            $sources['production'] = [
                'label' => 'Выпуск продукции (материалы)',
                'entity' => (string) config('onec.production_entity'),
                'items_entity' => (string) config('onec.production_items_entity'),
                'orderby' => (string) (config('onec.production_orderby') ?: 'Date'),
                'doc_fields' => (array) config('onec.sales_fields', []),
                'item_fields' => (array) config('onec.sales_item_fields', []),
                'comment_prefix' => 'Выпуск продукции 1С',
                'pick_comment_prefix' => 'Автокомплектация выпуска 1С',
            ];
        }

        return $sources;
    }

    /**
     * Полный цикл по одному источнику: документы → ТЧ → списание.
     *
     * @param  array{label: string, entity: string, items_entity: string, orderby: string, doc_fields: array<string, string>, item_fields: array<string, string>, comment_prefix: string, pick_comment_prefix: string}  $source
     * @param  array<string, int>  $stats
     */
    private function processSource(
        OneCClient $client,
        OrderStockService $stockService,
        StockMovementService $stockMovements,
        string $type,
        array $source,
        array &$stats,
        bool $dryRun,
    ): bool {
        $entity = $source['entity'];
        $itemsEntity = $source['items_entity'];
        $docFields = $source['doc_fields'];
        $itemFields = $source['item_fields'];

        // Уже обработанные документы этого типа
        $processed = OneCSaleDoc::query()
            ->where('doc_type', $type)
            ->get()
            ->keyBy('onec_guid');

        // Нижняя граница по дате: --since > дата последнего обработанного > конфиг
        $sinceOption = $this->option('since');
        $since = (is_string($sinceOption) && $sinceOption !== '' ? $sinceOption : null)
            ?? $this->defaultSince($processed->isNotEmpty(), $type);

        // Жёсткий порог: не импортируем документы раньше ONEC_SALES_SINCE
        $floor = config('onec.sales_since');

        if (is_string($floor) && $floor !== '' && ($since === null || $since < $floor)) {
            $since = $floor;
        }

        $filter = [];

        if ($since !== null) {
            $filter[] = "Date ge datetime'{$since}T00:00:00'";
        }

        // Posted не фильтруем в запросе: нужно видеть документы,
        // которые после обработки были распроведены или помечены на удаление
        $query = [
            '$select' => implode(',', array_values(array_intersect_key(
                $docFields,
                array_flip(['ref_key', 'number', 'date', 'posted', 'deletion_mark', 'order_ref'])
            )) ?: ['Ref_Key', 'Number', 'Date', 'Posted', 'DeletionMark']),
            '$orderby' => $source['orderby'],
            '$filter' => implode(' and ', $filter),
        ];

        $this->info("Загрузка документов из {$entity} (с {$since})...");
        $this->reportProgress('docs', 0);

        $bar = $this->output->createProgressBar();
        $bar->setFormat(' %current% документов %elapsed:6s%');
        $bar->start();
        $loaded = 0;

        try {
            $docs = $client->getAll($entity, $query, 200, function (int $count) use ($bar, &$loaded): void {
                $bar->advance($count - $loaded);
                $loaded = $count;
                $this->reportProgress('docs', $count);
            });
        } catch (\Throwable $e) {
            $bar->finish();
            $this->newLine();
            $this->error($e->getMessage());

            return false;
        }

        $bar->finish();
        $this->newLine();

        $this->info('Получено документов: '.count($docs));
        $this->reportProgress('docs', count($docs));

        if ($since === null) {
            $this->warn('Дата начала не задана — будут обработаны ВСЕ документы в 1С. Для первого запуска рекомендуется --since=YYYY-MM-DD.');
        }

        /* ---------- Проход 1: фильтрация документов ---------- */

        $seen = [];
        // guid => ['number' => ?string, 'date' => ?string, 'order_guid' => ?string]
        $eligible = [];

        $orderRefField = $docFields['order_ref'] ?? 'БП_Заказ_Key';
        $zeroGuid = '00000000-0000-0000-0000-000000000000';

        foreach ($docs as $doc) {
            $guid = $this->str($doc[$docFields['ref_key'] ?? 'Ref_Key'] ?? null);

            if ($guid === null) {
                continue;
            }

            // Дедупликация на случай нестабильной пагинации 1С
            if (isset($seen[$guid])) {
                continue;
            }

            $seen[$guid] = true;

            $orderGuid = $this->str($doc[$orderRefField] ?? null);

            if ($orderGuid === $zeroGuid) {
                $orderGuid = null;
            }

            $posted = $doc[$docFields['posted'] ?? 'Posted'] ?? true;
            $deleted = $doc[$docFields['deletion_mark'] ?? 'DeletionMark'] ?? false;
            $cancelled = $deleted === true || $posted !== true;

            /** @var OneCSaleDoc|null $existing */
            $existing = $processed->get($guid);

            if ($existing !== null) {
                if ($cancelled) {
                    // Документ был проведён, а теперь распроведён/помечен — сторно
                    if ($existing->reverted_at === null) {
                        $stats['docs_reverted']++;

                        if (! $dryRun) {
                            $restored = $stockService->restoreExternalSaleDoc($existing);
                            $existing->update(['reverted_at' => now()]);
                            $stats['lines_restored'] += $restored;
                            $this->info("  Сторно по {$existing->doc_number}: товаров {$restored}");
                        }
                    }

                    continue;
                }

                if ($existing->reverted_at === null) {
                    $stats['docs_skipped_processed']++;

                    // Дозаполняем основание у уже обработанных документов
                    if ($orderGuid !== null && $existing->order_guid === null) {
                        $existing->update(['order_guid' => $orderGuid]);
                    }

                    continue;
                }

                // Документ отменялся, но снова проведён — обрабатываем повторно
                $stats['docs_reposted']++;
            } else {
                $stats['docs_new']++;
            }

            if ($deleted === true) {
                $stats['docs_skipped_deleted']++;

                continue;
            }

            if ($posted !== true) {
                $stats['docs_skipped_unposted']++;

                continue;
            }

            $docDate = $this->str($doc[$docFields['date'] ?? 'Date'] ?? null);

            $eligible[$guid] = [
                'number' => $this->str($doc[$docFields['number'] ?? 'Number'] ?? null),
                'date' => $docDate !== null ? substr($docDate, 0, 10) : null,
                'order_guid' => $orderGuid,
            ];
        }

        unset($docs, $seen);

        if ($eligible === []) {
            $this->info('Новых документов для обработки нет.');
            $this->newLine();

            return true;
        }

        /* ---------- Проход 2: загрузка ТЧ ---------- */

        $ownerField = $itemFields['owner'] ?? 'Ref_Key';
        $nomenclatureField = $itemFields['nomenclature'] ?? 'Номенклатура_Key';
        $quantityField = $itemFields['quantity'] ?? 'Количество';

        /** @var array<string, array<int, array<string, mixed>>> $itemsByDoc */
        $itemsByDoc = [];

        if (count($eligible) <= self::BULK_ITEMS_THRESHOLD) {
            // Инкрементальный режим: ТЧ каждого нового документа отдельным запросом
            $this->info('Загрузка ТЧ документов ('.count($eligible).')...');
            $this->reportProgress('items', 0);

            $itemBar = $this->output->createProgressBar();
            $itemBar->setFormat(' %current% документов %elapsed:6s%');
            $itemBar->start();
            $done = 0;

            foreach (array_keys($eligible) as $guid) {
                $itemsByDoc[$guid] = $this->fetchDocItems($client, $itemsEntity, $ownerField, $guid, $nomenclatureField, $quantityField);
                $itemBar->advance(1);
                $this->reportProgress('items', ++$done);
            }

            $itemBar->finish();
            $this->newLine();
        } else {
            // Первичный массовый импорт: таблица ТЧ целиком, группировка по документу
            $this->info("Загрузка табличной части {$itemsEntity} целиком...");
            $this->reportProgress('items', 0);

            $itemBar = $this->output->createProgressBar();
            $itemBar->setFormat(' %current% строк ТЧ %elapsed:6s%');
            $itemBar->start();
            $itemsLoaded = 0;

            try {
                $allItems = $client->getAll($itemsEntity, [
                    '$select' => "{$ownerField},{$nomenclatureField},{$quantityField}",
                    '$orderby' => $ownerField,
                ], 500, function (int $count) use ($itemBar, &$itemsLoaded): void {
                    $itemBar->advance($count - $itemsLoaded);
                    $itemsLoaded = $count;
                    $this->reportProgress('items', $count);
                });
            } catch (\Throwable $e) {
                $itemBar->finish();
                $this->newLine();
                $this->error($e->getMessage());

                return false;
            }

            $itemBar->finish();
            $this->newLine();

            foreach ($allItems as $line) {
                $owner = $this->str($line[$ownerField] ?? null);

                if ($owner !== null && isset($eligible[$owner])) {
                    $itemsByDoc[$owner][] = $line;
                }
            }

            unset($allItems);
            $this->info('Загружено строк ТЧ: '.array_sum(array_map('count', $itemsByDoc)));
        }

        /* ---------- Проход 3: батч-резолв товаров и списание ---------- */

        // Все Ref_Key номенклатуры из нужных строк — одним запросом
        $nomenclatureKeys = [];

        foreach ($itemsByDoc as $lines) {
            foreach ($lines as $line) {
                $key = $this->str($line[$nomenclatureField] ?? null);

                if ($key !== null) {
                    $nomenclatureKeys[$key] = true;
                }
            }
        }

        $products = $nomenclatureKeys === []
            ? collect()
            : Product::query()
                ->whereIn('onec_ref_key', array_keys($nomenclatureKeys))
                ->get()
                ->keyBy('onec_ref_key');

        $this->reportProgress('processing', 0);

        $procBar = $this->output->createProgressBar();
        $procBar->setFormat(' %current% документов %elapsed:6s%');
        $procBar->start();
        $processedCount = 0;
        $eligibleCount = count($eligible);

        foreach ($eligible as $guid => $meta) {
            $items = $itemsByDoc[$guid] ?? [];

            $docStats = $this->processDocItems(
                $items,
                $products,
                $nomenclatureField,
                $quantityField,
                $meta['number'],
                $source['comment_prefix'],
                $source['pick_comment_prefix'],
                $stockService,
                $stockMovements,
                $dryRun,
                $stats,
            );

            if (! $dryRun) {
                OneCSaleDoc::query()->updateOrCreate(
                    ['onec_guid' => $guid],
                    [
                        'doc_type' => $type,
                        'order_guid' => $meta['order_guid'],
                        'doc_number' => $meta['number'],
                        'doc_date' => $meta['date'],
                        'items_count' => count($items),
                        'stats' => $docStats,
                        'processed_at' => now(),
                        'reverted_at' => null,
                    ],
                );
            }

            $stats['docs_processed']++;
            $procBar->advance(1);
            $this->reportProgress('processing', ++$processedCount, $eligibleCount);
        }

        $procBar->finish();
        $this->newLine();

        return true;
    }

    /**
     * ТЧ одного документа (инкрементальный режим).
     *
     * @return array<int, array<string, mixed>>
     */
    private function fetchDocItems(OneCClient $client, string $entity, string $ownerField, string $docGuid, string $nomenclatureField, string $quantityField): array
    {
        // В 1С OData ссылочные поля (Ref_Key и *_Key) фильтруются литералом guid'...'
        try {
            return $client->getAll($entity, [
                '$select' => "{$ownerField},{$nomenclatureField},{$quantityField}",
                '$filter' => "{$ownerField} eq guid'{$docGuid}'",
                '$orderby' => 'LineNumber',
            ]);
        } catch (\Throwable $e) {
            Log::warning("onec:import-sales: не удалось загрузить ТЧ документа {$docGuid}: {$e->getMessage()}");
            $this->warn("ТЧ документа {$docGuid}: {$e->getMessage()}");

            return [];
        }
    }

    /**
     * Списывает строки документа: матчинг по onec_ref_key, пропуск
     * length-товаров (ими управляют отрезки) и товаров без связи с 1С.
     *
     * @param  array<int, array<string, mixed>>  $items
     * @param  Collection<string, Product>  $products
     * @param  array<string, int>  $stats
     * @return array{deducted: int, unmatched: int, length_mode: int, items: array<int, array<string, mixed>>}
     */
    private function processDocItems(
        array $items,
        Collection $products,
        string $nomenclatureField,
        string $quantityField,
        ?string $docNumber,
        string $commentPrefix,
        string $pickCommentPrefix,
        OrderStockService $stockService,
        StockMovementService $stockMovements,
        bool $dryRun,
        array &$stats,
    ): array {
        $docStats = ['deducted' => 0, 'unmatched' => 0, 'length_mode' => 0, 'items' => []];
        $comment = $commentPrefix.($docNumber !== null ? ' №'.$docNumber : '');
        $pickComment = $pickCommentPrefix.($docNumber !== null ? ' №'.$docNumber : '');

        foreach ($items as $line) {
            $stats['lines_total']++;

            $nomenclatureKey = $this->str($line[$nomenclatureField] ?? null);
            $quantity = $this->toFloat($line[$quantityField] ?? null);

            if ($nomenclatureKey === null || $quantity === null || $quantity <= 0) {
                $stats['lines_unmatched']++;
                $docStats['unmatched']++;
                $docStats['items'][] = [
                    'name' => null,
                    'ref' => $nomenclatureKey,
                    'quantity' => $quantity,
                    'result' => 'unmatched',
                ];

                continue;
            }

            /** @var Product|null $product */
            $product = $products->get($nomenclatureKey);

            if (! $product instanceof Product) {
                $stats['lines_unmatched']++;
                $docStats['unmatched']++;
                $docStats['items'][] = [
                    'name' => null,
                    'ref' => $nomenclatureKey,
                    'quantity' => $quantity,
                    'result' => 'unmatched',
                ];

                continue;
            }

            if ($product->usesLengthStock()) {
                $stats['lines_length_mode']++;
                $docStats['length_mode']++;
                $docStats['items'][] = [
                    'name' => $product->name,
                    'product_id' => $product->id,
                    'quantity' => $quantity,
                    'result' => 'length_mode',
                ];

                continue;
            }

            $pickedQty = '0';
            $pickedCells = [];
            $deductedWarehouses = [];

            if (! $dryRun) {
                // Списание по приоритету складов: сначала остатки
                // приоритетных складов, остаток — на основной (может в минус).
                $deductedWarehouses = $stockService->deductExternalSale($product, (string) $quantity, $comment);

                // Авто-комплектация по каждому складу, с которого списался
                // товар; неукомплектованный остаток менеджер добирает вручную.
                foreach ($deductedWarehouses as $warehouseId => $warehouseQty) {
                    $pickResult = $stockMovements->autoPickFromWarehouse(
                        $product->id,
                        (int) $warehouseId,
                        (string) $warehouseQty,
                        $pickComment,
                        null,
                    );
                    $pickedQty = bcadd($pickedQty, $pickResult['total'], 3);
                    $pickedCells = array_merge($pickedCells, $pickResult['cells']);
                }
            }

            if (bccomp($pickedQty, '0', 3) > 0) {
                $stats['lines_picked']++;
            }

            $stats['lines_deducted']++;
            $docStats['deducted']++;
            $docStats['items'][] = [
                'name' => $product->name,
                'product_id' => $product->id,
                'quantity' => $quantity,
                'warehouses' => array_map(
                    fn (string $qty): float => (float) $qty,
                    $deductedWarehouses,
                ),
                'picked_qty' => (float) $pickedQty,
                'picked_cells' => array_map(
                    fn (array $cell): array => [
                        'location_id' => $cell['location_id'],
                        'quantity' => (float) $cell['quantity'],
                    ],
                    $pickedCells,
                ),
                'result' => 'deducted',
            ];
        }

        return $docStats;
    }

    /**
     * Дата, с которой начинать загрузку для данного типа документов.
     */
    private function defaultSince(bool $hasProcessed, string $docType): ?string
    {
        $sinceOption = $this->option('since');

        if (is_string($sinceOption) && $sinceOption !== '') {
            return $sinceOption;
        }

        // Последняя обработанная дата этого типа минус сутки
        // (на случай документов с одинаковой датой на границе)
        if ($hasProcessed) {
            $last = OneCSaleDoc::query()
                ->where('doc_type', $docType)
                ->max('doc_date');

            if ($last !== null) {
                return Carbon::parse($last)->subDay()->toDateString();
            }
        }

        $configured = config('onec.sales_since');

        if (is_string($configured) && $configured !== '') {
            return $configured;
        }

        return null;
    }

    /**
     * Прогресс для админки (читается через OneCController::status).
     */
    private function reportProgress(string $stage, int $processed, ?int $total = null): void
    {
        Cache::put('onec.progress.sales', array_filter([
            'stage' => $stage,
            'processed' => $processed,
            'total' => $total,
            'updated_at' => now()->toIso8601String(),
        ], fn (mixed $v): bool => $v !== null), now()->addDay());
    }

    /**
     * @param  array<string, int>  $stats
     */
    private function printStats(array $stats): void
    {
        $this->info('Итоги импорта продаж и выпуска:');
        $this->line("  Новых документов:         {$stats['docs_new']}");
        $this->line("  Обработано документов:    {$stats['docs_processed']}");
        $this->line("  Уже обработано ранее:     {$stats['docs_skipped_processed']}");
        $this->line("  Пропущено непроведённых: {$stats['docs_skipped_unposted']}");
        $this->line("  Пропущено помеченных:    {$stats['docs_skipped_deleted']}");
        $this->line("  Отменено (сторно):      {$stats['docs_reverted']}");
        $this->line("  Повторно проведено:     {$stats['docs_reposted']}");
        $this->line("  Строк товаров:           {$stats['lines_total']}");
        $this->line("  Списано позиций:         {$stats['lines_deducted']}");
        $this->line("  Автокомплект с ячеек:   {$stats['lines_picked']}");
        $this->line("  Возвращено позиций:      {$stats['lines_restored']}");
        $this->line("  Не найдено на сайте:     {$stats['lines_unmatched']}");
        $this->line("  Пропущено (длина):       {$stats['lines_length_mode']}");

        if ((bool) $this->option('dry-run')) {
            $this->warn('Dry-run: запись не выполнялась.');
        }
    }

    private function str(mixed $value): ?string
    {
        if (! is_scalar($value)) {
            return null;
        }

        $value = trim((string) $value);

        return $value === '' ? null : $value;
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
