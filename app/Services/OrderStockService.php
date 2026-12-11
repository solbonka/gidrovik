<?php

namespace App\Services;

use App\Enums\StockMovementType;
use App\Models\Location;
use App\Models\OneCSaleDoc;
use App\Models\Order;
use App\Models\Product;
use App\Models\Rack;
use App\Models\StockMovement;
use App\Models\Warehouse;
use App\Services\Admin\StockMovementService;
use Illuminate\Support\Facades\DB;

/**
 * Списание/возврат количественных остатков по балансу складов
 * (warehouse_stock). Склады продажи — приоритетный список
 * saleWarehouseIds(): списание идёт по порядку, каждый склад
 * отдаёт не больше своего положительного остатка, последний
 * (основной) может уходить в минус — «продано, но не укомплектовано».
 *
 * Физические ячейки (product_location) при продаже не трогаются:
 * их уменьшает комплектация заказа в админке или авто-пик
 * по складам, с которых реально списался товар.
 *
 * Товары с учётом по длине (stock_mode=length) не затрагиваются —
 * для них действует резерв/резка физических отрезков (ProductSegmentService).
 */
class OrderStockService
{
    public function __construct(
        private readonly StockMovementService $stockMovements,
    ) {}

    /**
     * Списывает остатки по всем количественным позициям заказа.
     * Идемпотентно: повторный вызов для уже списанного заказа — no-op.
     */
    public function deductForOrder(Order $order, ?int $userId): void
    {
        if ($this->saleWarehouseIds() === []) {
            return;
        }

        DB::transaction(function () use ($order, $userId): void {
            $order = Order::query()->whereKey($order->getKey())->lockForUpdate()->firstOrFail();

            if ($order->stock_deducted_at !== null) {
                return;
            }

            foreach ($order->items()->with('product')->get() as $item) {
                $product = $item->product;

                if (! $product instanceof Product || $product->usesLengthStock()) {
                    continue;
                }

                $this->deductAcrossWarehouses(
                    $product->id,
                    (string) $item->quantity,
                    StockMovementType::SALE,
                    'Продажа по заказу '.$order->order_number,
                    $userId,
                );
            }

            $order->update(['stock_deducted_at' => now()]);
        }, attempts: 3);
    }

    /**
     * Возвращает списанные остатки при отмене заказа — на те же
     * склады, с которых было списание (по движениям SALE заказа).
     */
    public function restoreForOrder(Order $order, ?int $userId): void
    {
        DB::transaction(function () use ($order, $userId): void {
            $order = Order::query()->whereKey($order->getKey())->lockForUpdate()->firstOrFail();

            if ($order->stock_deducted_at === null) {
                return;
            }

            $comment = 'Продажа по заказу '.$order->order_number;
            $productIds = $order->items()->pluck('product_id')->all();

            // Разбивка списания по складам — из движений SALE этого заказа
            $deducted = DB::table('stock_movements')
                ->where('type', StockMovementType::SALE)
                ->where('comment', $comment)
                ->whereIn('product_id', $productIds)
                ->whereNotNull('warehouse_id')
                ->selectRaw('product_id, warehouse_id, SUM(quantity) AS qty')
                ->groupBy('product_id', 'warehouse_id')
                ->get()
                ->groupBy('product_id');

            foreach ($order->items()->with('product')->get() as $item) {
                $product = $item->product;

                if (! $product instanceof Product || $product->usesLengthStock()) {
                    continue;
                }

                $rows = $deducted->get($product->id);

                if ($rows !== null && $rows->isNotEmpty()) {
                    foreach ($rows as $row) {
                        if ($row->warehouse_id === null) {
                            continue;
                        }

                        $this->stockMovements->warehouseMovement(
                            $product->id,
                            (int) $row->warehouse_id,
                            (string) $row->qty,
                            StockMovementType::RETURN,
                            'Возврат по заказу '.$order->order_number,
                            $userId,
                        );
                    }

                    continue;
                }

                // Fallback для заказов, списанных до разделения по складам
                $warehouseId = $this->saleWarehouseId();

                if ($warehouseId === null) {
                    continue;
                }

                $this->stockMovements->warehouseMovement(
                    $product->id,
                    $warehouseId,
                    (string) $item->quantity,
                    StockMovementType::RETURN,
                    'Возврат по заказу '.$order->order_number,
                    $userId,
                );
            }

            $order->update(['stock_deducted_at' => null]);
        }, attempts: 3);
    }

    /**
     * Списание по продаже, проведённой в 1С вне сайта (импорт реализаций).
     * Остаток может уйти в минус — корректировка выполняется в 1С.
     *
     * @return array<int, numeric-string> разбивка списания: warehouse_id => количество
     */
    public function deductExternalSale(Product $product, string $quantity, string $comment): array
    {
        if ($this->saleWarehouseIds() === [] || $product->usesLengthStock()) {
            return [];
        }

        return $this->deductAcrossWarehouses(
            $product->id,
            $quantity,
            StockMovementType::SALE,
            $comment,
            null,
        );
    }

    /**
     * Сторно списания по документу продажи 1С, который был отменён
     * (распроведён или помечен на удаление). Возвращает товары
     * на те же склады, с которых было списание.
     *
     * Источник количеств — stats.items (warehouses/picked_cells);
     * для документов, импортированных до этого, — движения
     * StockMovement по комментарию «Продажа 1С №…».
     *
     * @return int количество товаров, по которым выполнено сторно
     */
    public function restoreExternalSaleDoc(OneCSaleDoc $doc): int
    {
        // product_id => [warehouse_id => количество к возврату]
        $byProduct = [];

        foreach ((array) ($doc->stats['items'] ?? []) as $item) {
            if (! is_array($item) || ($item['result'] ?? null) !== 'deducted') {
                continue;
            }

            $productId = $item['product_id'] ?? null;
            $quantity = $item['quantity'] ?? null;

            if ($productId === null || ! is_numeric($quantity) || (float) $quantity <= 0) {
                continue;
            }

            $product = Product::query()->find((int) $productId);

            if (! $product instanceof Product || $product->usesLengthStock()) {
                continue;
            }

            // Разбивка по складам: новые документы хранят её в stats,
            // старые — вся сумма на основном складе продаж
            $warehouses = $this->deductedWarehousesMap($item);

            // Позиции, отмеченные «уже укомплектованными», частично вернули
            // баланс склада — сторнируем только реально списанное
            $returned = $this->returnedWarehousesMap($item, $warehouses);

            foreach ($warehouses as $warehouseId => $deductedQty) {
                $effective = bcsub((string) $deductedQty, (string) ($returned[$warehouseId] ?? '0'), 3);

                if (bccomp($effective, '0', 3) <= 0) {
                    continue;
                }

                $byProduct[(int) $productId][(int) $warehouseId] =
                    bcadd((string) ($byProduct[(int) $productId][(int) $warehouseId] ?? '0'), $effective, 3);
            }
        }

        if ($byProduct === [] && is_string($doc->doc_number) && $doc->doc_number !== '') {
            $prefix = $doc->doc_type === 'production' ? 'Выпуск продукции 1С' : 'Продажа 1С';
            $comment = $prefix.' №'.$doc->doc_number;
            $warehouseIds = $this->saleWarehouseIds();
            $primaryId = $this->saleWarehouseId();
            $legacyLocationId = $this->legacyLocationId();

            $rows = StockMovement::query()
                ->where('type', StockMovementType::SALE)
                ->where(function ($query) use ($warehouseIds, $primaryId, $legacyLocationId): void {
                    if ($warehouseIds !== []) {
                        $query->whereIn('warehouse_id', $warehouseIds);
                    } elseif ($primaryId !== null) {
                        $query->where('warehouse_id', $primaryId);
                    }

                    if ($legacyLocationId !== null) {
                        $query->orWhere('from_location_id', $legacyLocationId);
                    }
                })
                ->where('comment', $comment)
                ->get(['product_id', 'warehouse_id', 'from_location_id', 'quantity']);

            foreach ($rows as $row) {
                $product = Product::query()->find((int) $row->product_id);

                if (! $product instanceof Product || $product->usesLengthStock()) {
                    continue;
                }

                $warehouseId = $row->warehouse_id !== null
                    ? (int) $row->warehouse_id
                    : $this->warehouseIdOfLocation((int) $row->from_location_id);

                if ($warehouseId === null) {
                    continue;
                }

                $pid = (int) $row->product_id;
                $byProduct[$pid][$warehouseId] = bcadd(
                    (string) ($byProduct[$pid][$warehouseId] ?? '0'),
                    (string) $row->quantity,
                    3,
                );
            }
        }

        $restored = 0;
        $docLabel = $doc->doc_number ?? $doc->onec_guid;

        foreach ($byProduct as $productId => $warehouses) {
            $product = Product::query()->find($productId);

            if (! $product instanceof Product || $product->usesLengthStock()) {
                continue;
            }

            foreach ($warehouses as $warehouseId => $quantity) {
                if (bccomp((string) $quantity, '0', 3) <= 0) {
                    continue;
                }

                $this->stockMovements->warehouseMovement(
                    $productId,
                    (int) $warehouseId,
                    (string) $quantity,
                    StockMovementType::RETURN,
                    'Возврат по отмене продажи 1С '.$docLabel,
                    null,
                );

                $restored++;
            }
        }

        // Возвращаем товары в ячейки, с которых они были списаны
        // при комплектации (авто и вручную) — picked_cells в stats.items.
        // Баланс склада уже возвращён выше через warehouseMovement.
        foreach ((array) ($doc->stats['items'] ?? []) as $item) {
            if (! is_array($item) || empty($item['product_id'])) {
                continue;
            }

            $product = Product::query()->find((int) $item['product_id']);

            if (! $product instanceof Product || $product->usesLengthStock()) {
                continue;
            }

            foreach ((array) ($item['picked_cells'] ?? []) as $cell) {
                if (! is_array($cell)) {
                    continue;
                }

                $locationId = $cell['location_id'] ?? null;
                $cellQty = $cell['quantity'] ?? null;

                if (! is_numeric($locationId) || ! is_numeric($cellQty) || (float) $cellQty <= 0) {
                    continue;
                }

                $this->stockMovements->returnToLocation(
                    $product->id,
                    (int) $locationId,
                    (string) $cellQty,
                    'Возврат по отмене '.($doc->doc_type === 'production' ? 'выпуска' : 'продажи').' 1С '.$docLabel,
                    null,
                );
            }
        }

        return $restored;
    }

    /**
     * Списывает quantity с балансов приоритетных складов по порядку:
     * каждый склад отдаёт не больше своего положительного остатка,
     * последний (основной) — остаток целиком, включая уход в минус.
     *
     * @return array<int, numeric-string> warehouse_id => списанное количество
     */
    public function deductAcrossWarehouses(
        int $productId,
        string $quantity,
        StockMovementType $type,
        string $comment,
        ?int $userId,
    ): array {
        $result = [];

        DB::transaction(function () use ($productId, $quantity, $type, $comment, $userId, &$result): void {
            $remaining = $quantity;
            $ids = $this->saleWarehouseIds();
            $lastIndex = count($ids) - 1;

            foreach ($ids as $index => $warehouseId) {
                if (bccomp($remaining, '0', 3) <= 0) {
                    break;
                }

                if ($index === $lastIndex) {
                    $take = $remaining;
                } else {
                    $balance = (string) (DB::table('warehouse_stock')
                        ->where('product_id', $productId)
                        ->where('warehouse_id', $warehouseId)
                        ->lockForUpdate()
                        ->value('quantity') ?? '0');

                    $available = bccomp($balance, '0', 3) > 0 ? $balance : '0';
                    $take = bccomp($available, $remaining, 3) >= 0 ? $remaining : $available;
                }

                if (bccomp($take, '0', 3) <= 0) {
                    continue;
                }

                $this->stockMovements->warehouseMovement(
                    $productId,
                    $warehouseId,
                    '-'.$take,
                    $type,
                    $comment,
                    $userId,
                );

                $result[$warehouseId] = bcadd((string) ($result[$warehouseId] ?? '0'), $take, 3);
                $remaining = bcsub($remaining, $take, 3);
            }
        }, attempts: 3);

        return $result;
    }

    /**
     * Список складов продаж в порядке списания: приоритетные из
     * ONEC_SALE_WAREHOUSE_IDS, основной (sale_warehouse_id) — последним.
     * Только существующие склады.
     *
     * @return array<int, int>
     */
    public function saleWarehouseIds(): array
    {
        $ids = [];

        $raw = config('onec.sale_warehouse_ids');

        if (is_string($raw) && trim($raw) !== '') {
            foreach (explode(',', $raw) as $part) {
                $id = (int) trim($part);

                if ($id > 0) {
                    $ids[] = $id;
                }
            }
        }

        $primary = $this->saleWarehouseId();

        if ($primary !== null) {
            // Основной склад — всегда последний: только он может уйти в минус
            $ids = array_values(array_diff($ids, [$primary]));
            $ids[] = $primary;
        }

        $ids = array_values(array_unique($ids));

        if ($ids === []) {
            return [];
        }

        $existing = Warehouse::query()
            ->whereIn('id', $ids)
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();

        return array_values(array_intersect($ids, $existing));
    }

    /**
     * Склад, с баланса которого продаются товары: ONEC_SALE_WAREHOUSE_ID,
     * иначе — склад локации ONEC_ORDER_STOCK_LOCATION_ID.
     * Основной склад продаж — последний в приоритетном списке.
     */
    public function saleWarehouseId(): ?int
    {
        $id = config('onec.sale_warehouse_id');

        if (is_numeric($id) && (int) $id > 0) {
            return (int) $id;
        }

        $locationId = $this->legacyLocationId();

        if ($locationId === null) {
            return null;
        }

        $rack = Location::query()
            ->whereKey($locationId)
            ->first()
            ?->rack;

        return $rack instanceof Rack ? $rack->warehouse_id : null;
    }

    /**
     * Разбивка списания позиции документа по складам:
     * stats.items[].warehouses (новые документы) либо весь объём
     * на основном складе продаж (старые).
     *
     * @param  array<string, mixed>  $item
     * @return array<int, numeric-string>
     */
    public function deductedWarehousesMap(array $item): array
    {
        $warehouses = $item['warehouses'] ?? null;

        if (is_array($warehouses) && $warehouses !== []) {
            $map = [];

            foreach ($warehouses as $warehouseId => $qty) {
                if (is_numeric($warehouseId) && is_numeric($qty) && (float) $qty > 0) {
                    $map[(int) $warehouseId] = (string) $qty;
                }
            }

            if ($map !== []) {
                return $map;
            }
        }

        $saleWarehouseId = $this->saleWarehouseId();
        $quantity = $item['quantity'] ?? null;

        if ($saleWarehouseId === null || ! is_numeric($quantity) || (float) $quantity <= 0) {
            return [];
        }

        return [$saleWarehouseId => (string) $quantity];
    }

    /**
     * Разбивка уже возвращённого на баланс количества по складам.
     * Для новых документов — stats.items[].balance_returned_warehouses;
     * скаляр balance_returned_qty распределяется по складам
     * в порядке приоритета.
     *
     * @param  array<string, mixed>  $item
     * @param  array<int, numeric-string>  $deductedMap
     * @return array<int, numeric-string>
     */
    public function returnedWarehousesMap(array $item, array $deductedMap): array
    {
        $returned = $item['balance_returned_warehouses'] ?? null;

        if (is_array($returned) && $returned !== []) {
            $map = [];

            foreach ($returned as $warehouseId => $qty) {
                if (is_numeric($warehouseId) && is_numeric($qty) && (float) $qty > 0) {
                    $map[(int) $warehouseId] = (string) $qty;
                }
            }

            if ($map !== []) {
                return $map;
            }
        }

        $scalar = $item['balance_returned_qty'] ?? 0;

        if (! is_numeric($scalar) || (float) $scalar <= 0 || $deductedMap === []) {
            return [];
        }

        // Распределяем скаляр по складам в порядке приоритета продаж
        $ordered = $this->saleWarehouseIds();
        $keys = array_values(array_unique(array_merge(
            array_intersect($ordered, array_keys($deductedMap)),
            array_diff(array_keys($deductedMap), $ordered),
        )));

        $remaining = (string) $scalar;
        $map = [];

        foreach ($keys as $warehouseId) {
            if (bccomp($remaining, '0', 3) <= 0) {
                break;
            }

            $cap = (string) $deductedMap[$warehouseId];
            $take = bccomp($cap, $remaining, 3) >= 0 ? $remaining : $cap;

            if (bccomp($take, '0', 3) <= 0) {
                continue;
            }

            $map[$warehouseId] = $take;
            $remaining = bcsub($remaining, $take, 3);
        }

        return $map;
    }

    private function warehouseIdOfLocation(?int $locationId): ?int
    {
        if ($locationId === null) {
            return null;
        }

        $rack = Location::query()
            ->whereKey($locationId)
            ->first()
            ?->rack;

        return $rack instanceof Rack ? $rack->warehouse_id : null;
    }

    /**
     * Легаси-локация списаний (ONEC_ORDER_STOCK_LOCATION_ID) — для
     * обратной совместимости со старыми движениями StockMovement.
     */
    private function legacyLocationId(): ?int
    {
        $id = config('onec.order_stock_location_id');

        return is_numeric($id) && (int) $id > 0 ? (int) $id : null;
    }
}
