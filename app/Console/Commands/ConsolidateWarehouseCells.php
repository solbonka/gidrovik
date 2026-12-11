<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

class ConsolidateWarehouseCells extends Command
{
    protected $signature = 'stock:consolidate-cells
        {warehouse : ID склада}
        {location : ID целевой ячейки (должна принадлежать этому складу)}
        {--dry-run : Только показать, что будет перенесено}
        {--restore= : Путь к JSON-бэкапу для отката изменений}';

    protected $description = 'Переносит все остатки по ячейкам склада в одну целевую ячейку. '
        .'Перед изменением сохраняет бэкап product_location в storage/app/backups. '
        .'Баланс warehouse_stock не меняется.';

    public function handle(): int
    {
        $warehouseId = (int) $this->argument('warehouse');
        $targetLocationId = (int) $this->argument('location');
        $dryRun = (bool) $this->option('dry-run');
        $restore = $this->option('restore');

        if (is_string($restore) && $restore !== '') {
            return $this->restore($restore);
        }

        $targetWarehouseId = DB::table('locations')
            ->join('racks', 'locations.rack_id', '=', 'racks.id')
            ->where('locations.id', $targetLocationId)
            ->value('racks.warehouse_id');

        if ($targetWarehouseId === null) {
            $this->error("Ячейка {$targetLocationId} не найдена.");

            return self::FAILURE;
        }

        if ((int) $targetWarehouseId !== $warehouseId) {
            $this->error("Ячейка {$targetLocationId} принадлежит складу {$targetWarehouseId}, а не {$warehouseId}.");

            return self::FAILURE;
        }

        $locationIds = DB::table('locations')
            ->join('racks', 'locations.rack_id', '=', 'racks.id')
            ->where('racks.warehouse_id', $warehouseId)
            ->pluck('locations.id')
            ->map(fn ($id) => (int) $id)
            ->all();

        if ($locationIds === []) {
            $this->error("У склада {$warehouseId} нет ячеек.");

            return self::FAILURE;
        }

        // Суммы по товару по всем ячейкам склада (включая целевую)
        /** @var Collection<int, numeric-string> $totals */
        $totals = DB::table('product_location')
            ->whereIn('location_id', $locationIds)
            ->select('product_id')
            ->selectRaw('SUM(quantity) as total')
            ->groupBy('product_id')
            ->pluck('total', 'product_id')
            ->map(fn ($total): string => (string) $total);

        $sourceRows = DB::table('product_location')
            ->whereIn('location_id', $locationIds)
            ->where('location_id', '!=', $targetLocationId)
            ->count();

        $nonZero = $totals->filter(fn ($q) => bccomp((string) $q, '0', 3) !== 0)->count();

        $this->info(sprintf(
            'Склад %d: ячеек %d, товаров с остатками %d, строк на слияние %d',
            $warehouseId,
            count($locationIds),
            $nonZero,
            $sourceRows,
        ));

        if ($dryRun) {
            $this->info('Dry-run: изменений не внесено.');

            return self::SUCCESS;
        }

        // Бэкап всех строк product_location склада до изменений
        $backupRows = DB::table('product_location')
            ->whereIn('location_id', $locationIds)
            ->orderBy('id')
            ->get()
            ->map(fn ($row): array => (array) $row)
            ->all();

        $backupName = "product_location_wh{$warehouseId}_".now()->format('Ymd_His').'.json';
        $backupPath = "backups/{$backupName}";

        Storage::disk('local')->put(
            $backupPath,
            json_encode([
                'warehouse_id' => $warehouseId,
                'target_location_id' => $targetLocationId,
                'location_ids' => $locationIds,
                'created_at' => now()->toIso8601String(),
                'rows' => $backupRows,
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
        );

        $this->info('Бэкап сохранён: storage/app/'.$backupPath.' ('.count($backupRows).' строк)');
        $this->warn('Откат: php artisan stock:consolidate-cells '.$warehouseId.' '.$targetLocationId.' --restore=storage/app/'.$backupPath);

        DB::transaction(function () use ($totals, $locationIds, $targetLocationId): void {
            // Удаляем остатки со всех ячеек склада, кроме целевой
            DB::table('product_location')
                ->whereIn('location_id', $locationIds)
                ->where('location_id', '!=', $targetLocationId)
                ->delete();

            $now = now()->toDateTimeString();
            $rows = [];

            foreach ($totals as $productId => $total) {
                if (bccomp((string) $total, '0', 3) === 0) {
                    continue;
                }

                $rows[] = [
                    'product_id' => (int) $productId,
                    'location_id' => $targetLocationId,
                    'quantity' => (string) $total,
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }

            foreach (array_chunk($rows, 500) as $chunk) {
                DB::table('product_location')->upsert(
                    $chunk,
                    ['product_id', 'location_id'],
                    ['quantity', 'updated_at'],
                );
            }
        });

        $this->info("Готово: все остатки склада {$warehouseId} перенесены в ячейку {$targetLocationId}.");

        return self::SUCCESS;
    }

    /**
     * Откат: восстанавливает product_location из JSON-бэкапа.
     * ВАЖНО: работает корректно только до появления новых движений
     * по ячейкам склада после слияния.
     */
    private function restore(string $path): int
    {
        if (! Storage::disk('local')->exists($path)) {
            $this->error("Бэкап не найден: {$path}");

            return self::FAILURE;
        }

        $data = json_decode((string) Storage::disk('local')->get($path), true);

        if (! is_array($data) || ! isset($data['location_ids'], $data['rows']) || ! is_array($data['rows'])) {
            $this->error('Бэкап имеет неверный формат.');

            return self::FAILURE;
        }

        /** @var array<int, int> $locationIds */
        $locationIds = array_map('intval', (array) $data['location_ids']);
        $rows = $data['rows'];

        if (! $this->confirm(
            'Восстановить product_location из бэкапа? Текущие остатки по ячейкам склада будут заменены данными бэкапа.',
        )) {
            $this->info('Отменено.');

            return self::SUCCESS;
        }

        DB::transaction(function () use ($locationIds, $rows): void {
            DB::table('product_location')
                ->whereIn('location_id', $locationIds)
                ->delete();

            foreach (array_chunk($rows, 500) as $chunk) {
                DB::table('product_location')->insert($chunk);
            }
        });

        $this->info('Откат выполнен: восстановлено строк '.count($rows).'.');

        return self::SUCCESS;
    }
}
