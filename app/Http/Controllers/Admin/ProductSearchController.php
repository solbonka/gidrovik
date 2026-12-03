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
        $ids = collect($request->input('ids', []))
            ->map(fn ($value) => (int) $value)
            ->filter(fn ($id) => $id > 0)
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

        $productIds = $products->pluck('id')->all();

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

        $data = [];
        foreach ($products as $product) {
            $data[] = [
                'id' => (int) $product->id,
                'name' => (string) $product->name,
                'code' => $product->code ?? null,
                'article' => $product->article ?? null,
                'unit' => $product->unit ?? null,
                'stock_mode' => $product->stock_mode ?? 'quantity',
                'minimum_stock' => $product->minimum_stock,
                'stock_quantity' => $stockQuantities[$product->id] ?? 0,
                'characteristics' => implode(', ', $characteristics[$product->id] ?? []),
                'category_id' => $product->category_id,
            ];
        }

        return response()->json($data);
    }
}
