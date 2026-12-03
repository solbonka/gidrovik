<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Category;
use App\Models\Product;
use App\Models\ProductType;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class UncategorizedProductsController extends Controller
{
    public function index(Request $request): Response
    {
        $search = trim($request->string('search')->toString());

        $products = Product::query()
            ->whereNull('category_id')
            ->when(
                $search !== '',
                fn ($query) => $query->where(function ($q) use ($search): void {
                    foreach (preg_split('/\s+/u', $search) ?: [] as $word) {
                        $like = "%{$word}%";
                        $q->where(function ($w) use ($like): void {
                            $w->whereRaw('LOWER(name) LIKE ?', [mb_strtolower($like)])
                                ->orWhereRaw('LOWER(code) LIKE ?', [mb_strtolower($like)])
                                ->orWhereRaw('LOWER(article) LIKE ?', [mb_strtolower($like)]);
                        });
                    }
                }),
            )
            ->orderBy('name')
            ->orderBy('id')
            ->paginate(50)
            ->withQueryString()
            ->through(fn (Product $product): array => [
                'id' => $product->id,
                'name' => $product->name,
                'code' => $product->code,
                'article' => $product->article,
                'unit' => $product->unit,
                'retail_price' => $product->retail_price,
            ]);

        return Inertia::render('admin/products/Uncategorized', [
            'products' => $products,
            'uncategorizedTotal' => Product::query()->whereNull('category_id')->count(),
            'categories' => Category::query()
                ->where('is_active', true)
                ->orderBy('name')
                ->get(['id', 'name']),
            'productTypes' => ProductType::query()
                ->where('is_active', true)
                ->orderBy('name')
                ->get(['id', 'category_id', 'name']),
            'filters' => [
                'search' => $search,
            ],
        ]);
    }

    public function assignCategory(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'product_ids' => ['required', 'array', 'min:1', 'max:500'],
            'product_ids.*' => ['integer', 'exists:products,id'],
            'category_id' => ['required', 'integer', 'exists:categories,id'],
            'product_type_id' => [
                'nullable',
                'integer',
                'exists:product_types,id',
                Rule::exists('product_types', 'id')->where('category_id', $request->integer('category_id')),
            ],
        ]);

        $updated = Product::query()
            ->whereNull('category_id')
            ->whereIn('id', $validated['product_ids'])
            ->update([
                'category_id' => $validated['category_id'],
                'product_type_id' => $validated['product_type_id'] ?? null,
            ]);

        return back()->with(
            'success',
            "Категория назначена: {$updated} из ".count($validated['product_ids']).' товаров.'
        );
    }
}
