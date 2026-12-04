<?php

namespace App\Services;

use App\Enums\StockMovementType;
use App\Models\Location;
use App\Models\OneCSaleDoc;
use App\Models\Order;
use App\Models\Product;
use App\Models\Rack;
use App\Models\StockMovement;
use App\Services\Admin\StockMovementService;
use Illuminate\Support\Facades\DB;

/**
 * Списание/возврат количественных остатков по балансу склада
 * (warehouse_stock, ONEC_SALE_WAREHOUSE_ID — либо склад локации
 * ONEC_ORDER_STOCK_LOCATION_ID как fallback).
 *
 * Баланс склада может уходить в минус — «продано, но не укомплектовано».
 * Физические ячейки (product_location) при продаже не трогаются:
 * их уменьшает комплектация заказа в админке.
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
        $warehouseId = $this->saleWarehouseId();

        if ($warehouseId === null) {
            return;
        }

        DB::transaction(function () use ($order, $warehouseId, $userId): void {
            $order = Order::query()->whereKey($order->getKey())->lockForUpdate()->firstOrFail();

            if ($order->stock_deducted_at !== null) {
                return;
            }

            foreach ($order->items()->with('product')->get() as $item) {
                $product = $item->product;

                if (! $product instanceof Product || $product->usesLengthStock()) {
                    continue;
                }

                $this->stockMovements->warehouseMovement(
                    $product->id,
                    $warehouseId,
                    '-'.(string) $item->quantity,
                    StockMovementType::SALE,
                    'Продажа по заказу '.$order->order_number,
                    $userId,
                );
            }

            $order->update(['stock_deducted_at' => now()]);
        }, attempts: 3);
    }

    /**
     * Возвращает списанные остатки при отмене заказа.
     */
    public function restoreForOrder(Order $order, ?int $userId): void
    {
        $warehouseId = $this->saleWarehouseId();

        if ($warehouseId === null) {
            return;
        }

        DB::transaction(function () use ($order, $warehouseId, $userId): void {
            $order = Order::query()->whereKey($order->getKey())->lockForUpdate()->firstOrFail();

            if ($order->stock_deducted_at === null) {
                return;
            }

            foreach ($order->items()->with('product')->get() as $item) {
                $product = $item->product;

                if (! $product instanceof Product || $product->usesLengthStock()) {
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
     */
    public function deductExternalSale(Product $product, string $quantity, string $comment): void
    {
        $warehouseId = $this->saleWarehouseId();

        if ($warehouseId === null) {
            return;
        }

        $this->stockMovements->warehouseMovement(
            $product->id,
            $warehouseId,
            '-'.$quantity,
            StockMovementType::SALE,
            $comment,
            null,
        );
    }

    /**
     * Сторно списания по документу продажи 1С, который был отменён
     * (распроведён или помечен на удаление). Возвращает товары обратно.
     *
     * Источник количеств — product_id из сохранённого состава документа
     * (stats.items); для документов, импортированных до этого, —
     * движения StockMovement по комментарию «Продажа 1С №…».
     *
     * @return int количество товаров, по которым выполнено сторно
     */
    public function restoreExternalSaleDoc(OneCSaleDoc $doc): int
    {
        $warehouseId = $this->saleWarehouseId();

        if ($warehouseId === null) {
            return 0;
        }

        $byProduct = [];

        foreach ((array) ($doc->stats['items'] ?? []) as $item) {
            if (($item['result'] ?? null) !== 'deducted') {
                continue;
            }

            $productId = $item['product_id'] ?? null;
            $quantity = $item['quantity'] ?? null;

            if ($productId === null || ! is_numeric($quantity) || (float) $quantity <= 0) {
                continue;
            }

            $byProduct[(int) $productId] = ($byProduct[(int) $productId] ?? 0.0) + (float) $quantity;
        }

        if ($byProduct === [] && is_string($doc->doc_number) && $doc->doc_number !== '') {
            $prefix = $doc->doc_type === 'production' ? 'Выпуск продукции 1С' : 'Продажа 1С';
            $comment = $prefix.' №'.$doc->doc_number;

            foreach (
                StockMovement::query()
                    ->where('type', StockMovementType::SALE)
                    ->where(function ($query) use ($warehouseId): void {
                        $query->where('warehouse_id', $warehouseId)
                            ->orWhere('from_location_id', $this->legacyLocationId());
                    })
                    ->where('comment', $comment)
                    ->selectRaw('product_id, SUM(quantity) as qty')
                    ->groupBy('product_id')
                    ->pluck('qty', 'product_id') as $productId => $quantity
            ) {
                $byProduct[(int) $productId] = (float) $quantity;
            }
        }

        $restored = 0;
        $docLabel = $doc->doc_number ?? $doc->onec_guid;

        foreach ($byProduct as $productId => $quantity) {
            $product = Product::query()->find($productId);

            if (! $product instanceof Product || $product->usesLengthStock() || $quantity <= 0) {
                continue;
            }

            $this->stockMovements->warehouseMovement(
                $productId,
                $warehouseId,
                (string) $quantity,
                StockMovementType::RETURN,
                'Возврат по отмене продажи 1С '.$docLabel,
                null,
            );

            $restored++;
        }

        return $restored;
    }

    /**
     * Склад, с баланса которого продаются товары: ONEC_SALE_WAREHOUSE_ID,
     * иначе — склад локации ONEC_ORDER_STOCK_LOCATION_ID.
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
     * Легаси-локация списаний (ONEC_ORDER_STOCK_LOCATION_ID) — для
     * обратной совместимости со старыми движениями StockMovement.
     */
    private function legacyLocationId(): ?int
    {
        $id = config('onec.order_stock_location_id');

        return is_numeric($id) && (int) $id > 0 ? (int) $id : null;
    }
}
