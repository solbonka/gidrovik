<?php

namespace App\Http\Controllers\Admin;

use App\Enums\OrderStatus;
use App\Enums\ProductSegmentStatus;
use App\Enums\StockMovementType;
use App\Http\Controllers\Controller;
use App\Models\Location;
use App\Models\OneCRun;
use App\Models\OneCSaleDoc;
use App\Models\Order;
use App\Models\Product;
use App\Models\ProductSegment;
use App\Queue\Jobs\RunOneCSync;
use App\Services\Admin\ProductSegmentService;
use App\Services\Admin\StockMovementService;
use App\Services\OneC\OneCClient;
use App\Services\OrderStockService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Админка обмена с 1С: импорт номенклатуры/цен и продаж, выгрузка заказов.
 * Долгие операции выполняются в очереди (RunOneCSync), статус — поллингом.
 */
class OneCController extends Controller
{
    public function index(OneCClient $client): Response
    {
        return Inertia::render('admin/onec/Index', [
            'config' => [
                'enabled' => $client->isConfigured(),
                'base_url' => (string) config('onec.base_url'),
                'nomenclature_entity' => config('onec.nomenclature_entity'),
                'prices_entity' => config('onec.prices_entity'),
                'order_entity' => config('onec.order_entity'),
                'sales_entity' => config('onec.sales_entity'),
                'counterparty_name' => config('onec.counterparty_name'),
                'counterparty_ref' => config('onec.counterparty_ref'),
                'order_stock_location_id' => config('onec.order_stock_location_id'),
                'export_enabled' => (bool) config('onec.export_enabled', true),
            ],
            'stats' => [
                'products_total' => Product::query()->count(),
                'products_linked' => Product::query()->whereNotNull('onec_ref_key')->count(),
                'orders_pending' => $this->pendingOrdersCount(),
            ],
            'runs' => $this->runsPayload(),
            'progress' => $this->progressPayload(),
            'lastStats' => [
                'import' => Cache::get('onec.stats.import'),
                'export' => Cache::get('onec.stats.export'),
                'sales' => Cache::get('onec.stats.sales'),
            ],
        ]);
    }

    public function import(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'create_new' => ['boolean'],
            'sync_names' => ['boolean'],
            'dry_run' => ['boolean'],
        ]);

        if ($this->hasRunning('import')) {
            return back()->with('error', 'Импорт уже выполняется — дождитесь завершения.');
        }

        $params = array_filter([
            '--create-new' => (bool) ($data['create_new'] ?? false),
            '--sync-names' => (bool) ($data['sync_names'] ?? false),
            '--dry-run' => (bool) ($data['dry_run'] ?? false),
        ], fn (mixed $v): bool => $v !== false);

        $run = OneCRun::query()->create([
            'type' => 'import',
            'status' => 'queued',
            'params' => $data,
        ]);

        RunOneCSync::dispatch('import', $params, $run->id);

        return back()->with('success', 'Импорт номенклатуры из 1С поставлен в очередь.');
    }

    public function export(): RedirectResponse
    {
        if (! config('onec.export_enabled', true)) {
            return back()->with('error', 'Выгрузка заказов в 1С отключена (ONEC_EXPORT_ENABLED=false).');
        }

        if ($this->hasRunning('export')) {
            return back()->with('error', 'Выгрузка заказов уже выполняется — дождитесь завершения.');
        }

        $run = OneCRun::query()->create([
            'type' => 'export',
            'status' => 'queued',
        ]);

        RunOneCSync::dispatch('export', [], $run->id);

        return back()->with('success', 'Выгрузка заказов в 1С поставлена в очередь.');
    }

    public function salesImport(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'since' => ['nullable', 'date_format:Y-m-d'],
            'dry_run' => ['boolean'],
        ]);

        if ($this->hasRunning('sales')) {
            return back()->with('error', 'Импорт продаж уже выполняется — дождитесь завершения.');
        }

        $params = array_filter([
            '--since' => $data['since'] ?? null,
            '--dry-run' => (bool) ($data['dry_run'] ?? false),
        ], fn (mixed $v): bool => $v !== null && $v !== false && $v !== '');

        $run = OneCRun::query()->create([
            'type' => 'sales',
            'status' => 'queued',
            'params' => $data,
        ]);

        RunOneCSync::dispatch('sales', $params, $run->id);

        return back()->with('success', 'Импорт продаж из 1С поставлен в очередь.');
    }

    /**
     * Журнал импортированных продаж 1С с составом документов.
     */
    public function sales(Request $request, OneCClient $client): Response
    {
        $perPage = 20;
        $page = max(1, $request->integer('page', 1));
        $search = trim((string) $request->query('search', ''));
        $pendingOnly = $request->boolean('pending');
        $pickOnly = $request->boolean('pick');

        // Группы = заказы 1С (order_guid), null — документы без основания
        $groupQuery = OneCSaleDoc::query()
            ->select('order_guid')
            ->selectRaw('MAX(doc_date) as last_doc_date')
            ->selectRaw('COUNT(*) as docs_count')
            ->groupBy('order_guid')
            ->orderByRaw('MAX(doc_date) DESC');

        // Только документы с позициями, ожидающими списания по длине
        // или комплектации с ячеек
        $pendingScope = function (Builder $query) use ($pendingOnly, $pickOnly): void {
            if ($pendingOnly && $pickOnly) {
                $query->where(function (Builder $q): void {
                    $q->whereRaw("COALESCE((stats->>'length_mode')::numeric, 0) > 0")
                        ->orWhereRaw(
                            "EXISTS (SELECT 1 FROM jsonb_array_elements((stats::jsonb)->'items') i "
                            ."WHERE i->>'result' = 'deducted' "
                            ."AND COALESCE((i->>'quantity')::numeric, 0) - COALESCE((i->>'picked_qty')::numeric, 0) > 0.0005)"
                        );
                });
            } elseif ($pendingOnly) {
                $query->whereRaw("COALESCE((stats->>'length_mode')::numeric, 0) > 0");
            } elseif ($pickOnly) {
                $query->whereRaw(
                    "EXISTS (SELECT 1 FROM jsonb_array_elements((stats::jsonb)->'items') i "
                    ."WHERE i->>'result' = 'deducted' "
                    ."AND COALESCE((i->>'quantity')::numeric, 0) - COALESCE((i->>'picked_qty')::numeric, 0) > 0.0005)"
                );
            }
        };

        $pendingScope($groupQuery);

        if ($search !== '') {
            $like = '%'.addcslashes($search, '%_\\').'%';

            // Документы, подходящие под поиск: номер/GUID документа,
            // состав (названия товаров в stats->items)
            $matchedGuids = OneCSaleDoc::query()
                ->where(function ($query) use ($like): void {
                    $query->where('doc_number', 'ilike', $like)
                        ->orWhere('onec_guid', 'ilike', $like)
                        ->orWhereRaw('stats::text ILIKE ?', [$like]);
                })
                ->pluck('order_guid');

            // Товары по коду/артикулу — находим документы, где они есть в составе
            $productIds = Product::query()
                ->where('code', 'ilike', $like)
                ->orWhere('article', 'ilike', $like)
                ->pluck('id')
                ->all();

            if ($productIds !== []) {
                $productGuids = OneCSaleDoc::query()
                    ->whereRaw(
                        "EXISTS (SELECT 1 FROM jsonb_array_elements((stats::jsonb)->'items') i "
                        ."WHERE (i->>'product_id')::int IN (".implode(',', array_fill(0, count($productIds), '?')).'))',
                        $productIds,
                    )
                    ->pluck('order_guid');

                $matchedGuids = $matchedGuids->merge($productGuids);
            }

            $hasNullMatch = $matchedGuids->contains(null);
            $matchedOrderGuids = $matchedGuids->filter()->unique()->values()->all();

            // Заказы сайта по номеру заказа или номеру документа 1С
            $siteOrderGuids = Order::query()
                ->where(function ($query) use ($like): void {
                    $query->where('order_number', 'ilike', $like)
                        ->orWhere('onec_doc_number', 'ilike', $like);
                })
                ->whereNotNull('onec_guid')
                ->pluck('onec_guid')
                ->all();

            $allowedGuids = array_values(array_unique(array_merge($matchedOrderGuids, $siteOrderGuids)));

            $groupQuery->where(function ($query) use ($allowedGuids, $hasNullMatch): void {
                if ($allowedGuids !== []) {
                    $query->whereIn('order_guid', $allowedGuids);
                }

                if ($hasNullMatch) {
                    $query->orWhereNull('order_guid');
                }

                if ($allowedGuids === [] && ! $hasNullMatch) {
                    $query->whereRaw('1 = 0');
                }
            });
        }

        $groupRows = $groupQuery->get();

        $totalGroups = $groupRows->count();
        $lastPage = max(1, (int) ceil($totalGroups / $perPage));
        $page = min($page, $lastPage);

        /** @var Collection<int, OneCSaleDoc> $pageGroups */
        $pageGroups = $groupRows->forPage($page, $perPage)->values();

        $orderGuids = $pageGroups->pluck('order_guid')->filter()->unique()->values()->all();
        $hasNullGroup = $pageGroups->contains(fn ($g): bool => $g->order_guid === null);

        // Документы страницы: по заказам + последние 100 «без заказа»
        $docsByOrder = $orderGuids === []
            ? collect()
            : tap(OneCSaleDoc::query()
                ->whereIn('order_guid', $orderGuids)
                ->orderByDesc('doc_date')
                ->orderByDesc('id'), fn ($q) => $pendingScope($q))
                ->get()
                ->groupBy('order_guid');

        $nullDocs = $hasNullGroup
            ? tap(OneCSaleDoc::query()
                ->whereNull('order_guid')
                ->orderByDesc('doc_date')
                ->orderByDesc('id')
                ->limit(100), fn ($q) => $pendingScope($q))
                ->get()
            : collect();

        // Заказы сайта, связанные с документами продаж через БП_Заказ_Key → orders.onec_guid
        $siteOrders = $orderGuids === []
            ? collect()
            : Order::query()
                ->whereIn('onec_guid', $orderGuids)
                ->get(['onec_guid', 'order_number', 'onec_doc_number'])
                ->keyBy('onec_guid');

        // Номера заказов покупателя в 1С для оснований без заказа на сайте
        $onecOrderNumbers = $this->fetchOneCOrderNumbers($client, $orderGuids, $siteOrders->keys()->all());

        $serializeDoc = function (OneCSaleDoc $doc): array {
            $stats = $doc->stats ?? [];

            // Позиции, списанные с баланса, но ещё не укомплектованные с ячеек
            $unpicked = 0;

            foreach ($stats['items'] ?? [] as $item) {
                if (is_array($item)
                    && ($item['result'] ?? null) === 'deducted'
                    && (float) ($item['quantity'] ?? 0) - (float) ($item['picked_qty'] ?? 0) > 0.0005
                ) {
                    $unpicked++;
                }
            }

            return [
                'id' => $doc->id,
                'doc_type' => $doc->doc_type,
                'onec_guid' => $doc->onec_guid,
                'doc_number' => $doc->doc_number,
                'doc_date' => $doc->doc_date?->toDateString(),
                'items_count' => $doc->items_count,
                'stats' => $stats,
                'unpicked' => $unpicked,
                'processed_at' => $doc->processed_at?->toIso8601String(),
                'reverted_at' => $doc->reverted_at?->toIso8601String(),
            ];
        };

        $groups = $pageGroups->map(function ($group) use ($docsByOrder, $nullDocs, $siteOrders, $onecOrderNumbers, $serializeDoc): array {
            $groupGuid = $group->getAttribute('order_guid');
            $docsCount = (int) $group->getAttribute('docs_count');
            $docs = $groupGuid === null
                ? $nullDocs
                : ($docsByOrder->get($groupGuid) ?? collect());

            return [
                'order_guid' => $groupGuid,
                'docs_count' => $docsCount,
                'last_doc_date' => $group->getAttribute('last_doc_date'),
                'site_order' => $groupGuid !== null ? ($siteOrders->get($groupGuid)?->only(['onec_guid', 'order_number', 'onec_doc_number'])) : null,
                'onec_number' => $groupGuid !== null ? ($onecOrderNumbers[$groupGuid] ?? null) : null,
                'docs_truncated' => $groupGuid === null && $nullDocs->count() < $docsCount,
                'docs' => $docs->map(fn (OneCSaleDoc $doc): array => $serializeDoc($doc))->values(),
            ];
        })->values();

        // Отрезки для length-позиций документов страницы — выбор при списании
        $lengthProductIds = [];

        foreach ($groups as $group) {
            foreach ($group['docs'] as $doc) {
                foreach ($doc['stats']['items'] ?? [] as $item) {
                    if (is_array($item)
                        && ($item['result'] ?? null) === 'length_mode'
                        && ! empty($item['product_id'])
                    ) {
                        $lengthProductIds[] = (int) $item['product_id'];
                    }
                }
            }
        }

        $lengthProductIds = collect(array_values(array_unique($lengthProductIds)))->values();

        $segmentsByProduct = $lengthProductIds->isEmpty()
            ? collect()
            : ProductSegment::query()
                ->with('location.rack:id,code')
                ->whereIn('product_id', $lengthProductIds)
                ->whereIn('status', array_map(
                    fn (ProductSegmentStatus $status): string => $status->value,
                    ProductSegmentStatus::stockCounting(),
                ))
                ->orderByDesc('length_mm')
                ->get()
                ->groupBy('product_id');

        if ($segmentsByProduct->isNotEmpty()) {
            $groups = $groups->map(function (array $group) use ($segmentsByProduct): array {
                /** @var Collection<int, array<string, mixed>> $docs */
                $docs = $group['docs'];
                $group['docs'] = $docs->map(function (array $doc) use ($segmentsByProduct): array {
                    foreach ($doc['stats']['items'] ?? [] as $itemIndex => $item) {
                        if (($item['result'] ?? null) !== 'length_mode' || empty($item['product_id'])) {
                            continue;
                        }

                        $doc['stats']['items'][$itemIndex]['segments'] = ($segmentsByProduct->get($item['product_id']) ?? collect())
                            ->map(function (ProductSegment $segment): array {
                                $segLocation = $segment->location;

                                return [
                                    'id' => (int) $segment->id,
                                    'length_mm' => (float) $segment->length_mm,
                                    'location' => $segLocation instanceof Location
                                        ? trim((($segLocation->rack->code ?? '').'-'.$segLocation->number), '-')
                                        : null,
                                ];
                            })
                            ->values()
                            ->all();
                    }

                    return $doc;
                })->values();

                return $group;
            })->values();
        }

        // Ячейки приоритетных складов продаж для списанных quantity-позиций —
        // комплектация. Сначала склады в порядке приоритета списания.
        $orderStockService = app(OrderStockService::class);
        $saleWarehouseId = $orderStockService->saleWarehouseId();
        $priorityWarehouseIds = $orderStockService->saleWarehouseIds();
        $priorityWarehouseIds = $priorityWarehouseIds === [] && $saleWarehouseId !== null
            ? [$saleWarehouseId]
            : $priorityWarehouseIds;

        if ($priorityWarehouseIds !== []) {
            $pickedProductIds = [];

            foreach ($groups as $group) {
                foreach ($group['docs'] as $doc) {
                    foreach ($doc['stats']['items'] ?? [] as $item) {
                        if (is_array($item)
                            && ($item['result'] ?? null) === 'deducted'
                            && ! empty($item['product_id'])
                        ) {
                            $pickedProductIds[] = (int) $item['product_id'];
                        }
                    }
                }
            }

            $pickedProductIds = array_values(array_unique($pickedProductIds));

            $cellsByProduct = $pickedProductIds === []
                ? collect()
                : DB::table('product_location')
                    ->join('locations', 'product_location.location_id', '=', 'locations.id')
                    ->join('racks', 'locations.rack_id', '=', 'racks.id')
                    ->join('warehouses', 'racks.warehouse_id', '=', 'warehouses.id')
                    ->whereIn('product_location.product_id', $pickedProductIds)
                    ->where('product_location.quantity', '>', 0)
                    ->whereIn('racks.warehouse_id', $priorityWarehouseIds)
                    ->whereNull('racks.archived_at')
                    ->orderByRaw(
                        'CASE WHEN racks.warehouse_id = ? THEN 0 ELSE 1 END',
                        [$saleWarehouseId ?? 0],
                    )
                    ->orderBy('warehouses.name')
                    ->orderBy('racks.code')
                    ->orderBy('locations.number')
                    ->get([
                        'product_location.product_id',
                        'product_location.location_id',
                        'product_location.quantity',
                        'locations.number',
                        'racks.code as rack_code',
                        'racks.warehouse_id',
                        'warehouses.name as warehouse_name',
                    ])
                    ->groupBy('product_id');

            if ($cellsByProduct->isNotEmpty()) {
                $groups = $groups->map(function (array $group) use ($cellsByProduct, $saleWarehouseId): array {
                    /** @var Collection<int, array<string, mixed>> $docs */
                    $docs = $group['docs'];
                    $group['docs'] = $docs->map(function (array $doc) use ($cellsByProduct, $saleWarehouseId): array {
                        foreach ($doc['stats']['items'] ?? [] as $itemIndex => $item) {
                            if (! is_array($item)
                                || ($item['result'] ?? null) !== 'deducted'
                                || empty($item['product_id'])
                            ) {
                                continue;
                            }

                            $doc['stats']['items'][$itemIndex]['pick_cells'] = ($cellsByProduct->get($item['product_id']) ?? collect())
                                ->map(fn ($cell): array => [
                                    'id' => (int) $cell->location_id,
                                    'code' => trim(($cell->rack_code ?? '').'-'.$cell->number, '-'),
                                    'quantity' => (float) $cell->quantity,
                                    'warehouse_id' => (int) $cell->warehouse_id,
                                    'warehouse' => $cell->warehouse_name,
                                    'is_sale_warehouse' => (int) $cell->warehouse_id === $saleWarehouseId,
                                ])
                                ->values()
                                ->all();
                        }

                        return $doc;
                    })->values();

                    return $group;
                })->values();
            }
        }

        $querySuffix = ($search !== '' ? '&search='.urlencode($search) : '')
            .($pendingOnly ? '&pending=1' : '')
            .($pickOnly ? '&pick=1' : '');

        // Пагинация групп (компонент ожидает links: prev … pages … next)
        $links = [[
            'url' => $page > 1 ? '/admin/onec/sales?page='.($page - 1).$querySuffix : null,
            'label' => '',
            'active' => false,
        ]];

        for ($i = 1; $i <= $lastPage; $i++) {
            $links[] = [
                'url' => "/admin/onec/sales?page={$i}".$querySuffix,
                'label' => (string) $i,
                'active' => $i === $page,
            ];
        }

        $links[] = [
            'url' => $page < $lastPage ? '/admin/onec/sales?page='.($page + 1).$querySuffix : null,
            'label' => '',
            'active' => false,
        ];

        return Inertia::render('admin/onec/Sales', [
            'groups' => $groups,
            'pagination' => [
                'links' => $links,
                'total' => $totalGroups,
                'current_page' => $page,
                'last_page' => $lastPage,
            ],
            'search' => $search,
            'pending' => $pendingOnly,
            'pick' => $pickOnly,
        ]);
    }

    /**
     * Ручное списание length-позиции документа продаж 1С с выбранного отрезка.
     */
    public function consumeSaleLength(
        Request $request,
        OneCSaleDoc $doc,
        ProductSegmentService $segments,
    ): RedirectResponse {
        $validated = $request->validate([
            'item_index' => ['required', 'integer', 'min:0'],
            'segment_id' => ['required', 'integer', 'exists:product_segments,id'],
            'length_mm' => ['nullable', 'numeric', 'gt:0'],
            'sold_at' => ['nullable', 'date'],
        ]);

        $stats = $doc->stats ?? [];
        $items = $stats['items'] ?? [];
        $item = $items[$validated['item_index']] ?? null;

        if (! is_array($item)
            || ($item['result'] ?? null) !== 'length_mode'
            || empty($item['product_id'])
        ) {
            return back()->with('error', 'Позиция не найдена или уже списана.');
        }

        $product = Product::query()->findOrFail((int) $item['product_id']);

        if (! $product->usesLengthStock()) {
            return back()->with('error', 'Товар не находится в режиме учёта по длине.');
        }

        $segment = ProductSegment::query()->findOrFail((int) $validated['segment_id']);

        if ($segment->product_id !== $product->id) {
            return back()->with('error', 'Отрезок принадлежит другому товару.');
        }

        // Длина: явная (мм) или количество документа (метры → мм)
        $lengthInput = $validated['length_mm'] ?? null;
        $quantity = $item['quantity'] ?? null;

        $lengthMm = is_numeric($lengthInput)
            ? (string) $lengthInput
            : (is_numeric($quantity) ? bcmul((string) $quantity, '1000', 3) : null);

        if ($lengthMm === null || bccomp($lengthMm, '0', 3) <= 0) {
            return back()->with('error', 'Не удалось определить длину списания.');
        }

        $comment = 'Продажа 1С'.($doc->doc_number ? ' №'.$doc->doc_number : '');

        $soldAt = isset($validated['sold_at'])
            ? Carbon::parse($validated['sold_at'])->startOfDay()
            : $doc->doc_date?->copy()->startOfDay();

        $segments->consumeForExternalSale($product, $segment, $lengthMm, $comment, $request->user()?->id, $soldAt);

        $items[$validated['item_index']]['result'] = 'consumed';
        $items[$validated['item_index']]['segment_id'] = (int) $segment->id;
        $items[$validated['item_index']]['sold_at'] = $soldAt?->toDateString();
        $stats['items'] = $items;
        $stats['length_mode'] = max(0, (int) ($stats['length_mode'] ?? 0) - 1);
        $stats['deducted'] = (int) ($stats['deducted'] ?? 0) + 1;
        $doc->stats = $stats;
        $doc->save();

        return back()->with('success', 'Отрезок списан по документу 1С.');
    }

    /**
     * Комплектация quantity-позиции документа продаж 1С: списание с ячейки
     * продающего склада (pick — баланс склада не трогаем, он уже списан импортом).
     */
    public function pickSaleItem(
        Request $request,
        OneCSaleDoc $doc,
        StockMovementService $stockMovements,
        OrderStockService $orderStock,
    ): RedirectResponse {
        $validated = $request->validate([
            'item_index' => ['required', 'integer', 'min:0'],
            'location_id' => ['required', 'integer', 'exists:locations,id'],
            'quantity' => ['required', 'numeric', 'gt:0'],
        ]);

        $stats = $doc->stats ?? [];
        $items = $stats['items'] ?? [];
        $item = $items[$validated['item_index']] ?? null;

        if (! is_array($item) || ($item['result'] ?? null) !== 'deducted' || empty($item['product_id'])) {
            return back()->with('error', 'Позиция не найдена или не списана.');
        }

        $product = Product::query()->findOrFail((int) $item['product_id']);

        if ($product->usesLengthStock()) {
            return back()->with('error', 'Товар с учётом по длине списывается через отрезки.');
        }

        $saleWarehouseId = $orderStock->saleWarehouseId();

        if ($saleWarehouseId === null) {
            return back()->with('error', 'Не настроен склад продаж (ONEC_SALE_WAREHOUSE_ID).');
        }

        // Нельзя укомплектовать больше проданного по документу
        $soldQty = (float) ($item['quantity'] ?? 0);
        $pickedQty = (float) ($item['picked_qty'] ?? 0);

        if ($pickedQty + (float) $validated['quantity'] > $soldQty + 0.0005) {
            return back()->with('error', 'Количество превышает проданное по документу.');
        }

        $comment = 'Комплектация продажи 1С'.($doc->doc_number ? ' №'.$doc->doc_number : '');

        // Разбивка списания по складам и уже укомплектованное —
        // для корректной компенсации балансов при подборе с чужого склада
        $deductedMap = $orderStock->deductedWarehousesMap($item);
        $pickedCells = (array) ($item['picked_cells'] ?? []);

        $locationIds = collect($pickedCells)
            ->pluck('location_id')
            ->map(fn ($id) => (int) $id)
            ->filter()
            ->unique()
            ->all();

        $locationWarehouses = $locationIds === []
            ? collect()
            : DB::table('locations')
                ->join('racks', 'locations.rack_id', '=', 'racks.id')
                ->whereIn('locations.id', $locationIds)
                ->pluck('racks.warehouse_id', 'locations.id');

        $pickedMap = [];
        $creditedMap = [];

        foreach ($pickedCells as $cell) {
            if (! is_array($cell)) {
                continue;
            }

            $warehouseId = $locationWarehouses[$cell['location_id'] ?? 0] ?? null;
            $cellQty = $cell['quantity'] ?? null;

            if ($warehouseId !== null && is_numeric($cellQty)) {
                $pickedMap[(int) $warehouseId] = ($pickedMap[(int) $warehouseId] ?? 0) + (float) $cellQty;
            }
        }

        foreach ((array) ($item['credited_warehouses'] ?? []) as $warehouseId => $qty) {
            if (is_numeric($warehouseId) && is_numeric($qty)) {
                $creditedMap[(int) $warehouseId] = ($creditedMap[(int) $warehouseId] ?? 0) + (float) $qty;
            }
        }

        // Компенсированные долги считаем исполненными наравне с подобранным
        foreach ($creditedMap as $warehouseId => $qty) {
            $pickedMap[$warehouseId] = ($pickedMap[$warehouseId] ?? 0) + $qty;
        }

        $creditedThisPick = null;

        $stockMovements->pickForSale(
            $product->id,
            (int) $validated['location_id'],
            (string) $validated['quantity'],
            $comment,
            $request->user()?->id,
            $deductedMap,
            $pickedMap,
            $orderStock->saleWarehouseIds(),
            $creditedThisPick,
        );

        if ($creditedThisPick !== null) {
            $existing = (array) ($items[$validated['item_index']]['credited_warehouses'] ?? []);

            foreach ($creditedThisPick as $warehouseId => $qty) {
                $existing[$warehouseId] = ($existing[$warehouseId] ?? 0) + (float) $qty;
            }

            $items[$validated['item_index']]['credited_warehouses'] = $existing;
        }

        $items[$validated['item_index']]['picked_qty'] = $pickedQty + (float) $validated['quantity'];

        // Фиксируем ячейку для сторно при отмене документа
        $pickedCells = $items[$validated['item_index']]['picked_cells'] ?? [];
        $pickedCells[] = [
            'location_id' => (int) $validated['location_id'],
            'quantity' => (float) $validated['quantity'],
        ];
        $items[$validated['item_index']]['picked_cells'] = $pickedCells;
        $stats['items'] = $items;
        $doc->stats = $stats;
        $doc->save();

        return back()->with('success', 'Товар списан с ячейки по документу 1С.');
    }

    /**
     * Пометка quantity-позиции как уже укомплектованной вне системы:
     * товар списан отдельно и отдан клиенту — списывать с ячеек не нужно.
     *
     * Импорт уже уменьшил баланс склада на полное количество позиции,
     * поэтому неукомплектованный остаток (продано минус подобранное
     * с ячеек) возвращается на баланс склада — иначе товар списался бы
     * дважды. Факт возврата сохраняется в stats (balance_returned_qty),
     * чтобы сторно документа не вернуло его повторно.
     */
    public function markSaleItemPicked(
        Request $request,
        OneCSaleDoc $doc,
        OrderStockService $orderStock,
        StockMovementService $stockMovements,
    ): RedirectResponse {
        $validated = $request->validate([
            'item_index' => ['required', 'integer', 'min:0'],
        ]);

        $stats = $doc->stats ?? [];
        $items = $stats['items'] ?? [];
        $item = $items[$validated['item_index']] ?? null;

        if (! is_array($item) || ($item['result'] ?? null) !== 'deducted' || empty($item['product_id'])) {
            return back()->with('error', 'Позиция не найдена или не списана.');
        }

        $product = Product::query()->findOrFail((int) $item['product_id']);

        if ($product->usesLengthStock()) {
            return back()->with('error', 'Товар с учётом по длине списывается через отрезки.');
        }

        $soldQty = (float) ($item['quantity'] ?? 0);
        $pickedQty = (float) ($item['picked_qty'] ?? 0);
        $returnedQty = (float) ($item['balance_returned_qty'] ?? 0);

        if ($soldQty <= 0) {
            return back()->with('error', 'Некорректное количество в документе.');
        }

        // Неукомплектованный остаток за вычетом уже возвращённого на баланс
        $toReturn = round(max(0.0, $soldQty - $pickedQty - $returnedQty), 3);

        if ($toReturn > 0) {
            // Возврат распределяем по складам списания в порядке приоритета,
            // не превышая остаток долга по каждому складу
            $deductedMap = $orderStock->deductedWarehousesMap($item);
            $returnedMap = $orderStock->returnedWarehousesMap($item, $deductedMap);
            $orderedIds = $orderStock->saleWarehouseIds();
            $keys = array_values(array_unique(array_merge(
                array_intersect($orderedIds, array_keys($deductedMap)),
                array_diff(array_keys($deductedMap), $orderedIds),
            )));

            $remaining = (string) $toReturn;
            $credited = [];

            foreach ($keys as $warehouseId) {
                if (bccomp($remaining, '0', 3) <= 0) {
                    break;
                }

                $cap = bcsub(
                    (string) ($deductedMap[$warehouseId] ?? '0'),
                    (string) ($returnedMap[$warehouseId] ?? '0'),
                    3,
                );

                if (bccomp($cap, '0', 3) <= 0) {
                    continue;
                }

                $take = bccomp($cap, $remaining, 3) >= 0 ? $remaining : $cap;
                $credited[$warehouseId] = $take;
                $remaining = bcsub($remaining, $take, 3);
            }

            // Остаток (если дедакшн не покрыл) — на основной склад продаж
            if (bccomp($remaining, '0', 3) > 0) {
                $primaryId = $orderStock->saleWarehouseId();

                if ($primaryId === null) {
                    return back()->with('error', 'Не настроен склад продаж (ONEC_SALE_WAREHOUSE_ID).');
                }

                $credited[$primaryId] = bcadd(
                    (string) ($credited[$primaryId] ?? '0'),
                    $remaining,
                    3,
                );
            }

            $comment = 'Уже укомплектовано по продаже 1С'.($doc->doc_number ? ' №'.$doc->doc_number : '');
            $userId = $request->user()?->id;

            foreach ($credited as $warehouseId => $qty) {
                $stockMovements->warehouseMovement(
                    $product->id,
                    (int) $warehouseId,
                    (string) $qty,
                    StockMovementType::RETURN,
                    $comment,
                    $userId,
                );
            }

            $existingReturned = (array) ($items[$validated['item_index']]['balance_returned_warehouses'] ?? []);

            foreach ($credited as $warehouseId => $qty) {
                $existingReturned[$warehouseId] = bcadd(
                    (string) ($existingReturned[$warehouseId] ?? '0'),
                    (string) $qty,
                    3,
                );
            }

            $items[$validated['item_index']]['balance_returned_warehouses'] = $existingReturned;
            $items[$validated['item_index']]['balance_returned_qty'] = $returnedQty + $toReturn;
        }

        $items[$validated['item_index']]['picked_qty'] = $soldQty;
        $stats['items'] = $items;
        $doc->stats = $stats;
        $doc->save();

        return back()->with('success', 'Позиция отмечена как уже укомплектованная.');
    }

    /**
     * Поиск записи 1С по GUID (Ref_Key) — для разбора «нет на сайте» и т.п.
     */
    public function lookup(Request $request, OneCClient $client): Response
    {
        $entities = [
            'nomenclature' => [
                'label' => 'Номенклатура',
                'entity' => (string) config('onec.nomenclature_entity'),
            ],
            'sale' => [
                'label' => 'Реализация товаров и услуг',
                'entity' => (string) config('onec.sales_entity'),
            ],
            'production' => [
                'label' => 'Отчет о производстве за смену',
                'entity' => (string) config('onec.production_entity'),
            ],
            'order' => [
                'label' => 'Заказ покупателя',
                'entity' => (string) config('onec.order_entity'),
            ],
        ];

        $type = $request->query('type', 'nomenclature');
        $type = is_string($type) && isset($entities[$type]) ? $type : 'nomenclature';

        $guid = trim((string) $request->query('guid', ''));

        $result = null;
        $error = null;

        if ($guid !== '') {
            if (! preg_match('/^[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}$/', $guid)) {
                $error = 'Неверный формат GUID (ожидается xxxxxxxx-xxxx-xxxx-xxxx-xxxxxxxxxxxx)';
            } elseif (! $client->isConfigured()) {
                $error = '1С не настроена';
            } else {
                try {
                    $page = $client->getPage($entities[$type]['entity'], [
                        '$filter' => "Ref_Key eq guid'{$guid}'",
                        '$top' => 1,
                    ]);

                    $result = $page['value'][0] ?? null;

                    if ($result === null) {
                        $error = 'Запись не найдена в 1С';
                    }
                } catch (\Throwable $e) {
                    $error = $e->getMessage();
                }
            }
        }

        return Inertia::render('admin/onec/Lookup', [
            'entities' => collect($entities)->map(fn (array $e): array => ['label' => $e['label'], 'entity' => $e['entity']]),
            'type' => $type,
            'guid' => $guid,
            'result' => $result,
            'error' => $error,
        ]);
    }

    /**
     * Номера документов «Заказ покупателя» в 1С по их Ref_Key — одним запросом.
     * Для оснований, которые не являются заказами сайта.
     *
     * @param  array<int, string>  $orderGuids
     * @param  array<int, string>  $siteOrderGuids
     * @return array<string, string>
     */
    private function fetchOneCOrderNumbers(OneCClient $client, array $orderGuids, array $siteOrderGuids): array
    {
        $missing = array_values(array_diff($orderGuids, $siteOrderGuids));

        if ($missing === [] || ! $client->isConfigured()) {
            return [];
        }

        try {
            $filter = implode(' or ', array_map(
                fn (string $guid): string => "Ref_Key eq guid'{$guid}'",
                $missing,
            ));

            $page = $client->getPage((string) config('onec.order_entity'), [
                '$filter' => $filter,
                '$select' => 'Ref_Key,Number',
                '$top' => count($missing),
            ]);
        } catch (\Throwable) {
            return [];
        }

        $numbers = [];

        foreach ($page['value'] as $row) {
            $guid = $row['Ref_Key'] ?? null;
            $number = $row['Number'] ?? null;

            if (is_string($guid) && is_string($number) && $number !== '') {
                $numbers[$guid] = $number;
            }
        }

        return $numbers;
    }

    /**
     * JSON-статус для поллинга из Vue (раз в несколько секунд во время выполнения).
     */
    public function status(): JsonResponse
    {
        return response()->json([
            'runs' => $this->runsPayload(),
            'progress' => $this->progressPayload(),
            'stats' => [
                'products_total' => Product::query()->count(),
                'products_linked' => Product::query()->whereNotNull('onec_ref_key')->count(),
                'orders_pending' => $this->pendingOrdersCount(),
            ],
        ]);
    }

    private function hasRunning(string $type): bool
    {
        return OneCRun::query()
            ->where('type', $type)
            ->whereIn('status', ['queued', 'running'])
            ->exists();
    }

    private function pendingOrdersCount(): int
    {
        return Order::query()
            ->whereNull('onec_exported_at')
            ->whereNull('onec_guid')
            ->where('status', '!=', OrderStatus::Cancelled->value)
            ->count();
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function runsPayload(): array
    {
        return OneCRun::query()
            ->latest('id')
            ->limit(20)
            ->get()
            ->map(fn (OneCRun $run): array => [
                'id' => $run->id,
                'type' => $run->type,
                'type_label' => match ($run->type) {
                    'import' => 'Импорт номенклатуры',
                    'sales' => 'Импорт продаж 1С',
                    default => 'Выгрузка заказов',
                },
                'status' => $run->status,
                'params' => $run->params,
                'stats' => $run->stats,
                'error' => $run->error,
                'created_at' => $run->created_at?->toIso8601String(),
                'started_at' => $run->started_at?->toIso8601String(),
                'finished_at' => $run->finished_at?->toIso8601String(),
            ])
            ->all();
    }

    /**
     * @return array<string, array{stage: string, processed?: int, total?: int, updated_at: ?string}|null>
     */
    private function progressPayload(): array
    {
        return [
            'import' => Cache::get('onec.progress.import'),
            'export' => Cache::get('onec.progress.export'),
            'sales' => Cache::get('onec.progress.sales'),
        ];
    }
}
