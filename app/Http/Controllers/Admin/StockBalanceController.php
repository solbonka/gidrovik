<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Category;
use App\Models\Location;
use App\Models\Product;
use App\Models\Rack;
use App\Models\Warehouse;
use App\Services\OrderStockService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

class StockBalanceController extends Controller
{
    public function index(Request $request): Response
    {
        $search = trim((string) $request->input('search', ''));
        $categoryId = $request->input('category_id');
        $rackId = $request->input('rack_id');
        $stock = (string) $request->input('stock', 'all');

        $allowedStockFilters = [
            'all',
            'in_stock',
            'out_of_stock',
            'below_minimum',
        ];

        if (! in_array($stock, $allowedStockFilters, true)) {
            $stock = 'all';
        }

        $productsQuery = Product::query()
            ->with([
                'category:id,name',
                'locations' => function ($query): void {
                    $query
                        ->wherePivot('quantity', '!=', 0)
                        ->with('rack:id,code,name');
                },
            ])
            ->addSelect([
                'stock_quantity' => DB::table('product_location as pl')
                    ->selectRaw('COALESCE(SUM(pl.quantity), 0)')
                    ->whereColumn('pl.product_id', 'products.id'),
            ])
            ->addSelect([
                'stock_deficit' => DB::raw(
                    'CASE
                        WHEN products.minimum_stock IS NOT NULL THEN
                            GREATEST(
                                products.minimum_stock - COALESCE(
                                    (
                                        SELECT SUM(pl.quantity)
                                        FROM product_location AS pl
                                        WHERE pl.product_id = products.id
                                    ),
                                    0
                                ),
                                0
                            )
                        ELSE 0
                    END AS stock_deficit'
                ),
            ]);

        if ($search !== '') {
            $words = preg_split(
                '/\s+/u',
                mb_strtolower($search, 'UTF-8'),
                -1,
                PREG_SPLIT_NO_EMPTY,
            );

            $productsQuery->where(function (Builder $query) use ($words): void {
                foreach ($words as $word) {
                    $word = addcslashes($word, '%_\\');

                    $query->where(function (Builder $query) use ($word): void {
                        $query
                            ->where('products.name', 'ilike', "%{$word}%")
                            ->orWhere('products.code', 'ilike', "%{$word}%")
                            ->orWhere('products.article', 'ilike', "%{$word}%");
                    });
                }
            });
        }

        if ($categoryId !== null && $categoryId !== '') {
            $productsQuery->where('products.category_id', $categoryId);
        }

        if ($rackId !== null && $rackId !== '') {
            $productsQuery->whereHas(
                'locations',
                function (Builder $query) use ($rackId): void {
                    $query->whereHas(
                        'rack',
                        fn (Builder $rackQuery) => $rackQuery->whereKey($rackId),
                    );
                },
            );
        }

        switch ($stock) {
            case 'in_stock':
                $productsQuery->whereRaw(
                    'COALESCE(
                        (
                            SELECT SUM(pl.quantity)
                            FROM product_location AS pl
                            WHERE pl.product_id = products.id
                        ),
                        0
                    ) > 0'
                );
                break;

            case 'out_of_stock':
                $productsQuery->whereRaw(
                    'COALESCE(
                        (
                            SELECT SUM(pl.quantity)
                            FROM product_location AS pl
                            WHERE pl.product_id = products.id
                        ),
                        0
                    ) <= 0'
                );
                break;

            case 'below_minimum':
                $productsQuery
                    ->where('products.is_active', true)
                    ->whereNotNull('products.minimum_stock')
                    ->whereRaw(
                        'COALESCE(
                            (
                                SELECT SUM(pl.quantity)
                                FROM product_location AS pl
                                WHERE pl.product_id = products.id
                            ),
                            0
                        ) < products.minimum_stock'
                    );

                $productsQuery
                    ->orderByDesc('stock_deficit')
                    ->orderBy('products.name');
                break;

            default:
                $productsQuery->orderBy('products.name');
                break;
        }

        $products = $productsQuery
            ->paginate(20)
            ->withQueryString()
            ->through(function (Product $product): array {
                $locations = $product->locations
                    ->map(fn ($location): array => [
                        'id' => $location->id,
                        'code' => $location->code,
                        'rack_code' => $location->rack?->code,
                        'rack_name' => $location->rack?->name,
                        'quantity' => (string) $location->pivot->quantity,
                    ])
                    ->values()
                    ->all();

                return [
                    'id' => $product->id,
                    'name' => $product->name,
                    'code' => $product->code,
                    'article' => $product->article,
                    'category' => $product->category?->name,
                    'unit' => $product->unit,
                    'stock_quantity' => rtrim(
                        rtrim(
                            bcadd(
                                (string) ($product->stock_quantity ?? '0'),
                                '0',
                                3,
                            ),
                            '0'
                        ),
                        '.'
                    ),
                    'minimum_stock' => $product->minimum_stock !== null
                        ? (string) $product->minimum_stock
                        : null,
                    'stock_deficit' => rtrim(
                        rtrim(
                            bcadd(
                                (string) ($product->stock_deficit ?? '0'),
                                '0',
                                3,
                            ),
                            '0'
                        ),
                        '.'
                    ),
                    'locations' => $locations,
                ];
            });

        return Inertia::render('admin/stock/Index', [
            'products' => $products,

            'categories' => Category::query()
                ->where('is_active', true)
                ->orderBy('name')
                ->get(['id', 'name']),

            'racks' => Rack::query()
                ->orderBy('code')
                ->get(['id', 'code', 'name']),

            'filters' => [
                'search' => $search,
                'category_id' => $categoryId !== null
                    ? (string) $categoryId
                    : '',
                'rack_id' => $rackId !== null
                    ? (string) $rackId
                    : '',
                'stock' => $stock,
            ],
        ]);
    }

    /**
     * Отчёт «Не хватает на складе»: товары с отрицательным складским
     * балансом (warehouse_stock) на складе продаж и остатки в ячейках
     * этого склада.
     */
    public function warehouseDeficit(Request $request, OrderStockService $orderStock): Response
    {
        $warehouseId = $orderStock->saleWarehouseId();

        $warehouse = $warehouseId !== null
            ? Warehouse::query()->find($warehouseId)
            : null;

        $search = trim((string) $request->input('search', ''));
        $status = (string) $request->input('status', 'all');
        $status = in_array($status, ['all', 'full', 'transfer', 'partial', 'none'], true) ? $status : 'all';
        $sort = (string) $request->input('sort', 'deficit');
        $sort = in_array($sort, ['deficit', 'deficit_asc', 'name', 'available', 'own', 'other', 'missing'], true)
            ? $sort
            : 'deficit';

        if ($warehouseId === null) {
            return Inertia::render('admin/stock/WarehouseDeficit', [
                'warehouse' => null,
                'items' => null,
                'summary' => null,
                'filters' => ['search' => $search, 'status' => $status, 'sort' => $sort],
            ]);
        }

        $negativeRows = DB::table('warehouse_stock')
            ->where('warehouse_id', $warehouseId)
            ->where('quantity', '<', 0)
            ->get(['product_id', 'quantity']);

        $negativeProductIds = $negativeRows->pluck('product_id');

        // Остатки в ячейках: на складе продаж и на остальных складах
        $cellTotals = function (bool $ownWarehouse) use ($warehouseId) {
            return DB::table('product_location as pl')
                ->join('locations', 'pl.location_id', '=', 'locations.id')
                ->join('racks', 'locations.rack_id', '=', 'racks.id')
                ->when(
                    $ownWarehouse,
                    fn ($query) => $query->where('racks.warehouse_id', $warehouseId),
                    fn ($query) => $query->where('racks.warehouse_id', '!=', $warehouseId),
                )
                ->where('pl.quantity', '>', 0)
                ->select('pl.product_id', DB::raw('SUM(pl.quantity) AS total'))
                ->groupBy('pl.product_id');
        };

        $ownTotals = $cellTotals(true)
            ->whereIn('pl.product_id', $negativeProductIds)
            ->pluck('total', 'product_id');

        $otherTotals = $cellTotals(false)
            ->whereIn('pl.product_id', $negativeProductIds)
            ->pluck('total', 'product_id');

        $summary = ['total' => 0, 'full' => 0, 'transfer' => 0, 'partial' => 0, 'none' => 0];

        foreach ($negativeRows as $row) {
            $deficit = -(float) $row->quantity;
            $own = (float) ($ownTotals[$row->product_id] ?? 0);
            $other = (float) ($otherTotals[$row->product_id] ?? 0);

            $summary['total']++;

            if ($own >= $deficit) {
                $summary['full']++;
            } elseif ($own + $other >= $deficit) {
                $summary['transfer']++;
            } elseif ($own + $other > 0) {
                $summary['partial']++;
            } else {
                $summary['none']++;
            }
        }

        $ownSub = $cellTotals(true);
        $otherSub = $cellTotals(false);

        $items = DB::table('warehouse_stock as ws')
            ->join('products', 'ws.product_id', '=', 'products.id')
            ->leftJoinSub($ownSub, 'own', 'own.product_id', '=', 'ws.product_id')
            ->leftJoinSub($otherSub, 'oth', 'oth.product_id', '=', 'ws.product_id')
            ->where('ws.warehouse_id', $warehouseId)
            ->where('ws.quantity', '<', 0)
            ->select([
                'ws.product_id',
                'products.name',
                'products.code',
                'products.article',
                'products.unit',
                'ws.quantity as warehouse_quantity',
                DB::raw('COALESCE(own.total, 0) AS own_total'),
                DB::raw('COALESCE(oth.total, 0) AS other_total'),
            ])
            ->when(
                $search !== '',
                function ($query) use ($search): void {
                    $term = '%'.addcslashes($search, '%_\\').'%';
                    $query->where(function ($q) use ($term): void {
                        $q->where('products.name', 'ilike', $term)
                            ->orWhere('products.code', 'ilike', $term)
                            ->orWhere('products.article', 'ilike', $term);
                    });
                },
            )
            ->when(
                $status === 'full',
                fn ($query) => $query->whereRaw('COALESCE(own.total, 0) >= -ws.quantity'),
            )
            ->when(
                $status === 'transfer',
                fn ($query) => $query->whereRaw(
                    'COALESCE(own.total, 0) < -ws.quantity AND COALESCE(own.total, 0) + COALESCE(oth.total, 0) >= -ws.quantity',
                ),
            )
            ->when(
                $status === 'partial',
                fn ($query) => $query->whereRaw(
                    'COALESCE(own.total, 0) + COALESCE(oth.total, 0) > 0 AND COALESCE(own.total, 0) + COALESCE(oth.total, 0) < -ws.quantity',
                ),
            )
            ->when(
                $status === 'none',
                fn ($query) => $query->whereRaw('COALESCE(own.total, 0) + COALESCE(oth.total, 0) <= 0'),
            )
            ->when(
                $sort === 'name',
                fn ($query) => $query->orderBy('products.name'),
            )
            ->when(
                $sort === 'available',
                fn ($query) => $query->orderByRaw('COALESCE(own.total, 0) + COALESCE(oth.total, 0)'),
            )
            ->when(
                $sort === 'own',
                fn ($query) => $query->orderByRaw('COALESCE(own.total, 0)'),
            )
            ->when(
                $sort === 'other',
                fn ($query) => $query->orderByDesc('other_total'),
            )
            ->when(
                $sort === 'missing',
                fn ($query) => $query->orderByRaw(
                    'GREATEST(0, -ws.quantity - COALESCE(own.total, 0) - COALESCE(oth.total, 0)) DESC',
                ),
            )
            ->when(
                $sort === 'deficit',
                fn ($query) => $query->orderBy('ws.quantity'),
            )
            ->when(
                $sort === 'deficit_asc',
                fn ($query) => $query->orderByDesc('ws.quantity'),
            )
            ->paginate(50)
            ->withQueryString();

        $productIds = collect($items->items())->pluck('product_id')->all();

        $cells = DB::table('product_location as pl')
            ->join('locations', 'pl.location_id', '=', 'locations.id')
            ->join('racks', 'locations.rack_id', '=', 'racks.id')
            ->join('warehouses', 'racks.warehouse_id', '=', 'warehouses.id')
            ->whereIn('pl.product_id', $productIds)
            ->where('pl.quantity', '>', 0)
            ->select([
                'pl.product_id',
                'pl.location_id',
                'pl.quantity',
                'racks.code as rack_code',
                'locations.number',
                'racks.warehouse_id',
                'warehouses.name as warehouse_name',
            ])
            ->get()
            ->groupBy('product_id');

        $items->through(function ($item) use ($cells, $warehouseId): array {
            $deficit = -(float) $item->warehouse_quantity;
            $ownAvailable = (float) $item->own_total;
            $otherAvailable = (float) $item->other_total;

            $ownCells = [];
            $otherCells = [];

            foreach ($cells->get($item->product_id, collect()) as $cell) {
                $entry = [
                    'id' => (int) $cell->location_id,
                    'code' => $cell->rack_code.'-'.$cell->number,
                    'quantity' => (float) $cell->quantity,
                ];

                if ((int) $cell->warehouse_id === $warehouseId) {
                    $ownCells[] = $entry;
                } else {
                    $otherCells[] = [
                        ...$entry,
                        'warehouse' => $cell->warehouse_name,
                    ];
                }
            }

            usort($ownCells, fn ($a, $b) => $b['quantity'] <=> $a['quantity']);
            usort($otherCells, fn ($a, $b) => $b['quantity'] <=> $a['quantity']);

            $pickable = min($deficit, $ownAvailable);
            $transferable = min($deficit - $pickable, $otherAvailable);
            $missing = $deficit - $pickable - $transferable;

            return [
                'id' => (int) $item->product_id,
                'name' => $item->name,
                'code' => $item->code,
                'article' => $item->article,
                'unit' => $item->unit ?: 'шт.',
                'balance' => (float) $item->warehouse_quantity,
                'deficit' => $deficit,
                'available' => $ownAvailable,
                'other_available' => $otherAvailable,
                'cells' => $ownCells,
                'other_cells' => $otherCells,
                'pickable_qty' => $pickable,
                'transfer_qty' => $transferable,
                'missing_qty' => $missing,
            ];
        });

        $warehouseLocations = Location::query()
            ->whereHas('rack', fn ($query) => $query
                ->where('warehouse_id', $warehouseId)
                ->whereNull('archived_at'))
            ->with('rack:id,code')
            ->orderBy('number')
            ->get(['id', 'rack_id', 'number'])
            ->map(fn ($location): array => [
                'id' => (int) $location->id,
                'code' => trim(($location->rack->code ?? '').'-'.$location->number, '-'),
            ])
            ->values();

        return Inertia::render('admin/stock/WarehouseDeficit', [
            'warehouse' => $warehouse !== null ? [
                'id' => $warehouse->id,
                'name' => $warehouse->name,
            ] : null,
            'warehouse_locations' => $warehouseLocations,
            'items' => $items,
            'summary' => $summary,
            'filters' => [
                'search' => $search,
                'status' => $status,
                'sort' => $sort,
            ],
        ]);
    }
}
