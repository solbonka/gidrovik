<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Product;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class ProductSearchController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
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

        // Build search words once
        $searchWords = $query !== ''
            ? array_values(array_filter(array_map(
                fn (string $word) => trim($word),
                preg_split('/\s+/u', $query) ?: [],
            )))
            : [];

        $productsQuery = Product::query()
            ->where('is_active', true)
            ->with(['characteristicValues.characteristic:id,name']);

        if ($ids !== []) {
            $productsQuery->whereIn('id', $ids);
        } elseif (! empty($searchWords)) {
            // Use ILIKE for GIN trigram index compatibility
            foreach ($searchWords as $word) {
                $like = '%'.mb_strtolower($word).'%';
                $productsQuery->where(function ($q) use ($like): void {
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

            $productsQuery
                ->when($categoryId, fn ($q) => $q->where('category_id', $categoryId))
                ->orderBy('name')
                ->limit($limit);
        } else {
            $productsQuery
                ->when($categoryId, fn ($q) => $q->where('category_id', $categoryId))
                ->orderBy('name')
                ->limit($limit);
        }

        $products = $productsQuery->get([
            'id',
            'name',
            'code',
            'article',
            'unit',
            'stock_mode',
            'minimum_stock',
            'category_id',
        ]);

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

        return response()->json(
            $products
                ->map(fn (Product $product): array => [
                    'id' => $product->id,
                    'name' => $product->name,
                    'code' => $product->code,
                    'article' => $product->article,
                    'unit' => $product->unit,
                    'stock_mode' => $product->stock_mode?->value ?? 'quantity',
                    'minimum_stock' => $product->minimum_stock,
                    'stock_quantity' => $stockQuantities[$product->id] ?? 0,
                    'characteristics' => $product->characteristicValues
                        ->map(fn ($cv) => $cv->characteristic
                            ? $cv->characteristic->name.': '.$cv->value
                            : null)
                        ->filter()
                        ->implode(', '),
                    'category_id' => $product->category_id,
                ])
                ->values(),
        );
    }
}
