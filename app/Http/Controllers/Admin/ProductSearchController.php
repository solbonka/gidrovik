<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class ProductSearchController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        $t0 = microtime(true);

        $ids = collect($request->input('ids', []))
            ->map(fn ($value) => (int) $value)
            ->filter()
            ->unique()
            ->take(100)
            ->values()
            ->all();

        $query = trim($request->string('q')->toString());
        $categoryId = $request->integer('category_id') ?: null;
        $limit = min(100, max(10, $request->integer('limit') ?: 50));

        $searchWords = $query !== ''
            ? array_values(array_filter(array_map(
                fn (string $word) => trim($word),
                preg_split('/\s+/u', $query) ?: [],
            )))
            : [];

        // Query 1: products
        $products = DB::table('products')
            ->where('is_active', true);

        if ($ids !== []) {
            $products->whereIn('id', $ids);
        } elseif (! empty($searchWords)) {
            foreach ($searchWords as $word) {
                $like = '%'.mb_strtolower($word).'%';
                $products->where(function ($q) use ($like): void {
                    $q->whereRaw('name ILIKE ?', [$like])
                        ->orWhereRaw('code ILIKE ?', [$like])
                        ->orWhereRaw('article ILIKE ?', [$like])
                        ->orWhereExists(function ($sub) use ($like): void {
                            $sub->select(DB::raw(1))
                                ->from('product_characteristic_values')
                                ->join('characteristics', 'characteristics.id', '=', 'product_characteristic_values.characteristic_id')
                                ->whereColumn('product_characteristic_values.product_id', 'products.id')
                                ->whereRaw('product_characteristic_values.value ILIKE ?', [$like]);
                        });
                });
            }

            $products
                ->when($categoryId, fn ($q) => $q->where('category_id', $categoryId))
                ->orderBy('name')
                ->limit($limit);
        } else {
            $products
                ->when($categoryId, fn ($q) => $q->where('category_id', $categoryId))
                ->orderBy('name')
                ->limit($limit);
        }

        $products = $products->get(['id', 'name', 'code', 'article', 'unit', 'stock_mode', 'minimum_stock', 'category_id']);

        $t1 = microtime(true);

        $productIds = $products->pluck('id')->all();

        // Batch load stock quantities
        $stockQuantities = [];
        if (! empty($productIds)) {
            $stockQuantities = DB::table('product_location')
                ->select('product_id', DB::raw('SUM(quantity) as total_quantity'))
                ->whereIn('product_id', $productIds)
                ->where('quantity', '>', 0)
                ->groupBy('product_id')
                ->pluck('total_quantity', 'product_id')
                ->all();
        }

        $t2 = microtime(true);

        // Batch load characteristics
        $characteristics = [];
        if (! empty($productIds)) {
            $rows = DB::table('product_characteristic_values')
                ->join('characteristics', 'characteristics.id', '=', 'product_characteristic_values.characteristic_id')
                ->select('product_id', 'characteristics.name as characteristic_name', 'product_characteristic_values.value')
                ->whereIn('product_characteristic_values.product_id', $productIds)
                ->get();

            foreach ($rows as $row) {
                $characteristics[$row->product_id][] = $row->characteristic_name.': '.$row->value;
            }
        }

        $t3 = microtime(true);

        $result = $products
            ->map(fn ($product): array => [
                'id' => $product->id,
                'name' => $product->name,
                'code' => $product->code,
                'article' => $product->article,
                'unit' => $product->unit,
                'stock_mode' => $product->stock_mode ?? 'quantity',
                'minimum_stock' => $product->minimum_stock,
                'stock_quantity' => $stockQuantities[$product->id] ?? 0,
                'characteristics' => implode(', ', $characteristics[$product->id] ?? []),
                'category_id' => $product->category_id,
            ])
            ->values();

        $t4 = microtime(true);

        // Debug timing
        \Log::info('search timing', [
        //     'products_query' => round(($t1 - $t0) * 1000, 2) . 'ms',
        //     'stock_query' => round(($t2 - $t1) * 1000, 2) . 'ms',
        //     'char_query' => round(($t3 - $t2) * 1000, 2) . 'ms',
        //     'map' => round(($t4 - $t3) * 1000, 2) . 'ms',
        //     'total' => round(($t4 - $t0) * 1000, 2) . 'ms',
        // ]);

        return response()->json($result);
    }
}
