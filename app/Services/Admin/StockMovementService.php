<?php

namespace App\Services\Admin;

use App\Enums\StockMovementType;
use App\Models\Location;
use App\Models\Product;
use App\Models\Rack;
use App\Models\StockMovement;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class StockMovementService
{
    private const MAX_QUANTITY = '999999999.999';

    private const INTEGER_UNITS = [
        'шт.',
        'упаковка',
        'комплект',
    ];

    private const DECIMAL_UNITS = [
        'м',
        'л',
    ];

    public function __construct(
        private readonly ProductSegmentService $productSegmentService,
    ) {}

    public function receipt(
        int $productId,
        int $locationId,
        string|int|float $quantity,
        ?string $comment,
        ?int $userId,
    ): StockMovement {
        $stockMode = Product::query()->whereKey($productId)->value('stock_mode');

        if ($stockMode === 'length') {
            $product = Product::query()->whereKey($productId)->firstOrFail();
            $quantity = $this->normalizeQuantity(
                $quantity,
                $product->unit,
            );

            return $this->productSegmentService->receiptSingle(
                $product->id,
                $locationId,
                $quantity,
                $comment,
                $userId,
            );
        }

        return DB::transaction(function () use (
            $productId,
            $locationId,
            $quantity,
            $comment,
            $userId,
        ): StockMovement {
            $product = Product::query()
                ->whereKey($productId)
                ->lockForUpdate()
                ->firstOrFail();

            $quantity = $this->normalizeQuantity(
                $quantity,
                $product->unit,
            );

            $location = Location::query()
                ->whereKey($locationId)
                ->lockForUpdate()
                ->firstOrFail();

            $stock = DB::table('product_location')
                ->where('product_id', $product->id)
                ->where('location_id', $location->id)
                ->lockForUpdate()
                ->first();

            $currentQuantity = (string) ($stock->quantity ?? '0');

            $this->assertMaximumQuantity(
                bcadd($currentQuantity, $quantity, 3),
                'quantity',
            );

            $now = now();

            if ($stock === null) {
                DB::table('product_location')->insert([
                    'product_id' => $product->id,
                    'location_id' => $location->id,
                    'quantity' => $quantity,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            } else {
                DB::table('product_location')
                    ->where('product_id', $product->id)
                    ->where('location_id', $location->id)
                    ->increment('quantity', $quantity, [
                        'updated_at' => $now,
                    ]);
            }

            $this->adjustWarehouseStock(
                $product->id,
                $this->warehouseIdOf($location),
                $quantity,
            );

            return StockMovement::query()->create([
                'product_id' => $product->id,
                'from_location_id' => null,
                'to_location_id' => $location->id,
                'warehouse_id' => $this->warehouseIdOf($location),
                'quantity' => $quantity,
                'type' => StockMovementType::RECEIPT,
                'comment' => $comment,
                'user_id' => $userId,
            ]);
        }, attempts: 3);
    }

    public function transfer(
        int $productId,
        int $fromLocationId,
        int $toLocationId,
        string|int|float $quantity,
        ?string $comment,
        ?int $userId,
    ): StockMovement {
        $this->assertQuantityStockMode($productId);

        if ($fromLocationId === $toLocationId) {
            throw ValidationException::withMessages([
                'to_location_id' => 'Исходная и целевая ячейки должны отличаться.',
            ]);
        }

        return DB::transaction(function () use (
            $productId,
            $fromLocationId,
            $toLocationId,
            $quantity,
            $comment,
            $userId,
        ): StockMovement {
            $product = Product::query()
                ->whereKey($productId)
                ->lockForUpdate()
                ->firstOrFail();

            $quantity = $this->normalizeQuantity(
                $quantity,
                $product->unit,
            );

            $locations = Location::query()
                ->whereIn('id', [$fromLocationId, $toLocationId])
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            if (
                ! $locations->has($fromLocationId)
                || ! $locations->has($toLocationId)
            ) {
                throw ValidationException::withMessages([
                    'location_id' => 'Одна из выбранных ячеек не существует.',
                ]);
            }

            $sourceStock = DB::table('product_location')
                ->where('product_id', $product->id)
                ->where('location_id', $fromLocationId)
                ->lockForUpdate()
                ->first();

            $availableQuantity = (string) ($sourceStock->quantity ?? '0');

            if (bccomp($availableQuantity, $quantity, 3) < 0) {
                throw ValidationException::withMessages([
                    'quantity' => sprintf(
                        'Недостаточно товара в исходной ячейке. Доступно: %s.',
                        $this->formatQuantity($availableQuantity),
                    ),
                ]);
            }

            $destinationStock = DB::table('product_location')
                ->where('product_id', $product->id)
                ->where('location_id', $toLocationId)
                ->lockForUpdate()
                ->first();

            $destinationQuantity = (string) ($destinationStock->quantity ?? '0');

            $this->assertMaximumQuantity(
                bcadd($destinationQuantity, $quantity, 3),
                'quantity',
            );

            $now = now();

            DB::table('product_location')
                ->where('product_id', $product->id)
                ->where('location_id', $fromLocationId)
                ->decrement('quantity', $quantity, [
                    'updated_at' => $now,
                ]);

            if ($destinationStock === null) {
                DB::table('product_location')->insert([
                    'product_id' => $product->id,
                    'location_id' => $toLocationId,
                    'quantity' => $quantity,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            } else {
                DB::table('product_location')
                    ->where('product_id', $product->id)
                    ->where('location_id', $toLocationId)
                    ->increment('quantity', $quantity, [
                        'updated_at' => $now,
                    ]);
            }

            $fromWarehouseId = $this->warehouseIdOf($locations->get($fromLocationId));
            $toWarehouseId = $this->warehouseIdOf($locations->get($toLocationId));

            if ($fromWarehouseId !== $toWarehouseId) {
                $this->adjustWarehouseStock($product->id, $fromWarehouseId, '-'.$quantity);
                $this->adjustWarehouseStock($product->id, $toWarehouseId, $quantity);
            }

            return StockMovement::query()->create([
                'product_id' => $product->id,
                'from_location_id' => $fromLocationId,
                'to_location_id' => $toLocationId,
                'warehouse_id' => $fromWarehouseId,
                'quantity' => $quantity,
                'type' => StockMovementType::TRANSFER,
                'comment' => $comment,
                'user_id' => $userId,
            ]);
        }, attempts: 3);
    }

    public function writeOff(
        int $productId,
        int $locationId,
        string|int|float $quantity,
        ?string $comment,
        ?int $userId,
    ): StockMovement {
        $this->assertQuantityStockMode($productId);

        return DB::transaction(function () use (
            $productId,
            $locationId,
            $quantity,
            $comment,
            $userId,
        ): StockMovement {
            $product = Product::query()
                ->whereKey($productId)
                ->lockForUpdate()
                ->firstOrFail();

            $quantity = $this->normalizeQuantity(
                $quantity,
                $product->unit,
            );

            $location = Location::query()
                ->whereKey($locationId)
                ->lockForUpdate()
                ->firstOrFail();

            $stock = DB::table('product_location')
                ->where('product_id', $product->id)
                ->where('location_id', $location->id)
                ->lockForUpdate()
                ->first();

            $currentQuantity = (string) ($stock->quantity ?? '0');

            if (bccomp($currentQuantity, $quantity, 3) < 0) {
                throw ValidationException::withMessages([
                    'quantity' => 'Недостаточно товара в выбранной ячейке.',
                ]);
            }

            $now = now();

            DB::table('product_location')
                ->where('product_id', $product->id)
                ->where('location_id', $location->id)
                ->decrement('quantity', $quantity, [
                    'updated_at' => $now,
                ]);

            $this->adjustWarehouseStock(
                $product->id,
                $this->warehouseIdOf($location),
                '-'.$quantity,
            );

            return StockMovement::query()->create([
                'product_id' => $product->id,
                'from_location_id' => $location->id,
                'to_location_id' => null,
                'warehouse_id' => $this->warehouseIdOf($location),
                'quantity' => $quantity,
                'type' => StockMovementType::WRITE_OFF,
                'comment' => $comment,
                'user_id' => $userId,
            ]);
        }, attempts: 3);
    }

    public function returnStock(
        int $productId,
        int $locationId,
        string|int|float $quantity,
        ?string $comment,
        ?int $userId,
    ): StockMovement {
        $product = Product::query()->whereKey($productId)->lockForUpdate()->firstOrFail();

        if ($product->usesLengthStock()) {
            return $this->productSegmentService->returnSingle(
                $productId,
                $locationId,
                $this->normalizeQuantity($quantity, $product->unit),
                $comment,
                $userId,
            );
        }

        return DB::transaction(function () use (
            $productId,
            $locationId,
            $quantity,
            $comment,
            $userId,
        ): StockMovement {
            $product = Product::query()
                ->whereKey($productId)
                ->lockForUpdate()
                ->firstOrFail();

            $quantity = $this->normalizeQuantity(
                $quantity,
                $product->unit,
            );

            $location = Location::query()
                ->whereKey($locationId)
                ->lockForUpdate()
                ->firstOrFail();

            $stock = DB::table('product_location')
                ->where('product_id', $product->id)
                ->where('location_id', $location->id)
                ->lockForUpdate()
                ->first();

            $currentQuantity = (string) ($stock->quantity ?? '0');

            $this->assertMaximumQuantity(
                bcadd($currentQuantity, $quantity, 3),
                'quantity',
            );

            $now = now();

            if ($stock === null) {
                DB::table('product_location')->insert([
                    'product_id' => $product->id,
                    'location_id' => $location->id,
                    'quantity' => $quantity,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            } else {
                DB::table('product_location')
                    ->where('product_id', $product->id)
                    ->where('location_id', $location->id)
                    ->increment('quantity', $quantity, [
                        'updated_at' => $now,
                    ]);
            }

            $this->adjustWarehouseStock(
                $product->id,
                $this->warehouseIdOf($location),
                $quantity,
            );

            return StockMovement::query()->create([
                'product_id' => $product->id,
                'from_location_id' => null,
                'to_location_id' => $location->id,
                'warehouse_id' => $this->warehouseIdOf($location),
                'quantity' => $quantity,
                'type' => StockMovementType::RETURN,
                'comment' => $comment,
                'user_id' => $userId,
            ]);
        }, attempts: 3);
    }

    public function inventory(
        int $productId,
        int $locationId,
        string|int|float $actualQuantity,
        ?string $comment,
        ?int $userId,
    ): ?StockMovement {
        $this->assertQuantityStockMode($productId);

        return DB::transaction(function () use (
            $productId,
            $locationId,
            $actualQuantity,
            $comment,
            $userId,
        ): ?StockMovement {
            $product = Product::query()
                ->whereKey($productId)
                ->lockForUpdate()
                ->firstOrFail();

            $actualQuantity = $this->normalizeQuantity(
                $actualQuantity,
                $product->unit,
                allowZero: true,
            );

            $location = Location::query()
                ->whereKey($locationId)
                ->lockForUpdate()
                ->firstOrFail();

            $stock = DB::table('product_location')
                ->where('product_id', $product->id)
                ->where('location_id', $location->id)
                ->lockForUpdate()
                ->first();

            $currentQuantity = (string) ($stock->quantity ?? '0');

            if (bccomp($currentQuantity, $actualQuantity, 3) === 0) {
                return null;
            }

            $difference = bccomp($actualQuantity, $currentQuantity, 3) < 0
                ? bcsub($currentQuantity, $actualQuantity, 3)
                : bcsub($actualQuantity, $currentQuantity, 3);

            $now = now();

            if ($stock === null) {
                DB::table('product_location')->insert([
                    'product_id' => $product->id,
                    'location_id' => $location->id,
                    'quantity' => $actualQuantity,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            } else {
                DB::table('product_location')
                    ->where('product_id', $product->id)
                    ->where('location_id', $location->id)
                    ->update([
                        'quantity' => $actualQuantity,
                        'updated_at' => $now,
                    ]);
            }

            $isShortage = bccomp($actualQuantity, $currentQuantity, 3) < 0;

            $this->adjustWarehouseStock(
                $product->id,
                $this->warehouseIdOf($location),
                bcsub($actualQuantity, $currentQuantity, 3),
            );

            $movementComment = trim(
                ($comment ?? '')
                .' Инвентаризация: было '
                .$this->formatQuantity($currentQuantity)
                .', стало '
                .$this->formatQuantity($actualQuantity)
                .'. '
                .($isShortage ? 'Недостача.' : 'Излишек.')
            );

            return StockMovement::query()->create([
                'product_id' => $product->id,
                'from_location_id' => $isShortage ? $location->id : null,
                'to_location_id' => $isShortage ? null : $location->id,
                'warehouse_id' => $this->warehouseIdOf($location),
                'quantity' => $difference,
                'type' => StockMovementType::INVENTORY,
                'comment' => $movementComment,
                'user_id' => $userId,
            ]);
        }, attempts: 3);
    }

    /**
     * Комплектация заказа: списывает товар из конкретной ячейки без
     * изменения warehouse_stock (баланс склада уже уменьшен при продаже).
     * Ячейка не может уйти в минус.
     */
    public function pickFromLocation(
        int $productId,
        int $locationId,
        string|int|float $quantity,
        ?string $comment,
        ?int $userId,
    ): StockMovement {
        $this->assertQuantityStockMode($productId);

        return DB::transaction(function () use (
            $productId,
            $locationId,
            $quantity,
            $comment,
            $userId,
        ): StockMovement {
            $product = Product::query()
                ->whereKey($productId)
                ->lockForUpdate()
                ->firstOrFail();

            $quantity = $this->normalizeQuantity($quantity, $product->unit);

            $location = Location::query()
                ->whereKey($locationId)
                ->lockForUpdate()
                ->firstOrFail();

            $stock = DB::table('product_location')
                ->where('product_id', $product->id)
                ->where('location_id', $location->id)
                ->lockForUpdate()
                ->first();

            $currentQuantity = (string) ($stock->quantity ?? '0');

            if (bccomp($currentQuantity, $quantity, 3) < 0) {
                throw ValidationException::withMessages([
                    'quantity' => 'Недостаточно товара в выбранной ячейке.',
                ]);
            }

            DB::table('product_location')
                ->where('product_id', $product->id)
                ->where('location_id', $location->id)
                ->decrement('quantity', $quantity, [
                    'updated_at' => now(),
                ]);

            return StockMovement::query()->create([
                'product_id' => $product->id,
                'from_location_id' => $location->id,
                'to_location_id' => null,
                'warehouse_id' => $this->warehouseIdOf($location),
                'quantity' => $quantity,
                'type' => StockMovementType::PICK,
                'comment' => $comment,
                'user_id' => $userId,
            ]);
        }, attempts: 3);
    }

    /**
     * Движение по балансу склада (warehouse_stock) без привязки к ячейке —
     * продажи/возвраты. signedQuantity со знаком: '-' списывает,
     * '+' возвращает. Баланс может уходить в минус.
     */
    public function warehouseMovement(
        int $productId,
        int $warehouseId,
        string $signedQuantity,
        StockMovementType $type,
        ?string $comment,
        ?int $userId,
    ): StockMovement {
        return DB::transaction(function () use (
            $productId,
            $warehouseId,
            $signedQuantity,
            $type,
            $comment,
            $userId,
        ): StockMovement {
            $this->adjustWarehouseStock($productId, $warehouseId, $signedQuantity);

            return StockMovement::query()->create([
                'product_id' => $productId,
                'from_location_id' => null,
                'to_location_id' => null,
                'warehouse_id' => $warehouseId,
                'quantity' => str_starts_with($signedQuantity, '-')
                    ? substr($signedQuantity, 1)
                    : $signedQuantity,
                'type' => $type,
                'comment' => $comment,
                'user_id' => $userId,
            ]);
        }, attempts: 3);
    }

    /**
     * id склада, которому принадлежит ячейка (через стеллаж).
     */
    private function warehouseIdOf(Location $location): ?int
    {
        $rack = $location->rack;

        return $rack instanceof Rack ? $rack->warehouse_id : null;
    }

    /**
     * Двигает баланс продаж склада (warehouse_stock). В отличие от
     * product_location может уходить в минус — «продано, но не
     * укомплектовано». signedQuantity — со знаком (+/-).
     */
    private function adjustWarehouseStock(
        int $productId,
        ?int $warehouseId,
        string $signedQuantity,
    ): void {
        if ($warehouseId === null) {
            return;
        }

        $stock = DB::table('warehouse_stock')
            ->where('product_id', $productId)
            ->where('warehouse_id', $warehouseId)
            ->lockForUpdate()
            ->first();

        $now = now();
        $newQuantity = bcadd((string) ($stock->quantity ?? '0'), $signedQuantity, 3);

        if ($stock === null) {
            DB::table('warehouse_stock')->insert([
                'product_id' => $productId,
                'warehouse_id' => $warehouseId,
                'quantity' => $newQuantity,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        } else {
            DB::table('warehouse_stock')
                ->where('product_id', $productId)
                ->where('warehouse_id', $warehouseId)
                ->update([
                    'quantity' => $newQuantity,
                    'updated_at' => $now,
                ]);
        }
    }

    private function assertQuantityStockMode(int $productId): void
    {
        $product = Product::query()->find($productId);

        if ($product?->usesLengthStock()) {
            throw ValidationException::withMessages([
                'product_id' => 'Товар с учётом по отрезкам: используйте операции со складскими отрезками.',
            ]);
        }
    }

    private function normalizeQuantity(
        string|int|float $quantity,
        string $unit,
        bool $allowZero = false,
    ): string {
        $value = trim((string) $quantity);

        if (! preg_match('/^\d+(?:\.\d{1,3})?$/', $value)) {
            throw ValidationException::withMessages([
                $allowZero ? 'actual_quantity' : 'quantity' => 'Введите корректное количество максимум с тремя знаками после запятой.',
            ]);
        }

        if (
            ! in_array($unit, self::INTEGER_UNITS, true)
            && ! in_array($unit, self::DECIMAL_UNITS, true)
        ) {
            throw ValidationException::withMessages([
                $allowZero ? 'actual_quantity' : 'quantity' => "Неподдерживаемая единица измерения: {$unit}.",
            ]);
        }

        if (
            in_array($unit, self::INTEGER_UNITS, true)
            && str_contains($value, '.')
        ) {
            throw ValidationException::withMessages([
                $allowZero ? 'actual_quantity' : 'quantity' => "Для единицы измерения «{$unit}» допускаются только целые количества.",
            ]);
        }

        if (
            bccomp($value, '0', 3) < 0
            || (! $allowZero && bccomp($value, '0', 3) === 0)
        ) {
            throw ValidationException::withMessages([
                $allowZero ? 'actual_quantity' : 'quantity' => $allowZero
                        ? 'Фактическое количество не может быть отрицательным.'
                        : 'Количество должно быть больше нуля.',
            ]);
        }

        $normalized = bcadd($value, '0', 3);

        $this->assertMaximumQuantity(
            $normalized,
            $allowZero ? 'actual_quantity' : 'quantity',
        );

        return $normalized;
    }

    private function assertMaximumQuantity(
        string $quantity,
        string $field,
    ): void {
        if (bccomp($quantity, self::MAX_QUANTITY, 3) > 0) {
            throw ValidationException::withMessages([
                $field => 'Количество превышает максимально допустимое значение 999999999.999.',
            ]);
        }
    }

    private function formatQuantity(string $quantity): string
    {
        return rtrim(rtrim($quantity, '0'), '.');
    }
}
