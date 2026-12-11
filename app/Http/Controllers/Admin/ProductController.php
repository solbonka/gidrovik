<?php

namespace App\Http\Controllers\Admin;

use App\Enums\ProductSegmentStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\StoreProductRequest;
use App\Http\Requests\Admin\UpdateProductRequest;
use App\Models\Category;
use App\Models\Country;
use App\Models\Diameter;
use App\Models\Location;
use App\Models\Manufacturer;
use App\Models\Product;
use App\Models\ProductType;
use App\Models\Standard;
use App\Models\StockMovement;
use App\Models\Thread;
use App\Services\Admin\ProductService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

class ProductController extends Controller
{
    public function index(Request $request): Response
    {
        $products = Product::query()
            ->with([
                'category:id,name',
                'productType:id,name',
            ])
            ->when(
                $request->filled('search'),
                function ($query) use ($request) {
                    $search = mb_strtolower(
                        $request->string('search')->trim()->toString(),
                        'UTF-8',
                    );

                    $words = preg_split('/\s+/u', $search, -1, PREG_SPLIT_NO_EMPTY);

                    $query->where(function ($query) use ($words) {
                        foreach ($words as $word) {
                            $word = addcslashes($word, '%_\\');

                            $query->where(function ($query) use ($word) {
                                $query
                                    ->whereRaw(
                                        'LOWER(name) LIKE ?',
                                        ["%{$word}%"],
                                    )
                                    ->orWhereRaw(
                                        'LOWER(code) LIKE ?',
                                        ["%{$word}%"],
                                    )
                                    ->orWhereRaw(
                                        'LOWER(article) LIKE ?',
                                        ["%{$word}%"],
                                    );
                            });
                        }
                    });
                },
            )
            ->when(
                $request->filled('category_id'),
                fn ($query) => $query->where(
                    'category_id',
                    $request->integer('category_id'),
                ),
            )
            ->when(
                $request->filled('product_type_id'),
                fn ($query) => $query->where(
                    'product_type_id',
                    $request->integer('product_type_id'),
                ),
            )
            ->when(
                $request->filled('manufacturer_id'),
                fn ($query) => $query->where(
                    'manufacturer_id',
                    $request->integer('manufacturer_id'),
                ),
            )
            ->when(
                $request->filled('country_id'),
                fn ($query) => $query->where(
                    'country_id',
                    $request->integer('country_id'),
                ),
            )
            ->when(
                $request->filled('is_active') && $request->string('is_active')->toString() !== 'all',
                fn ($query) => $query->where(
                    'is_active',
                    $request->boolean('is_active'),
                ),
            )
            ->when(
                $request->filled('published') && $request->string('published')->toString() !== 'all',
                fn ($query) => $query->where(
                    'published',
                    $request->boolean('published'),
                ),
            )
            ->when(
                $request->string('price')->toString() === 'with',
                fn ($query) => $query->where('retail_price', '>', 0),
            )
            ->when(
                $request->string('price')->toString() === 'without',
                fn ($query) => $query->where('retail_price', '<=', 0),
            )
            ->when(
                $request->string('stock')->toString() === 'yes',
                fn ($query) => $query->whereExists(
                    DB::table('product_location')
                        ->selectRaw('1')
                        ->whereColumn('product_location.product_id', 'products.id')
                        ->where('quantity', '>', 0),
                ),
            )
            ->when(
                $request->string('stock')->toString() === 'no',
                fn ($query) => $query->whereNotExists(
                    DB::table('product_location')
                        ->selectRaw('1')
                        ->whereColumn('product_location.product_id', 'products.id')
                        ->where('quantity', '>', 0),
                ),
            )
            ->addSelect([
                'stock_quantity' => DB::table('product_location')
                    ->selectRaw('COALESCE(SUM(quantity), 0)')
                    ->whereColumn(
                        'product_location.product_id',
                        'products.id',
                    ),
            ])
            ->orderBy(
                $this->resolveSortColumn($request->string('sort')->toString()),
                $request->string('direction')->toString() === 'desc' ? 'desc' : 'asc',
            )
            ->orderBy('id')
            ->paginate(20)
            ->withQueryString();

        $products = $products->through(function ($product) {
            return [
                'id' => $product->id,
                'name' => $product->name,
                'code' => $product->code,
                'article' => $product->article,
                'is_active' => $product->is_active,
                'published' => $product->published,
                'is_featured' => $product->is_featured,
                'stock_quantity' => $product->stock_quantity,
                'retail_price' => $product->retail_price,
                'category' => $product->category ? [
                    'id' => $product->category->id,
                    'name' => $product->category->name,
                ] : null,
                'product_type' => $product->productType ? [
                    'id' => $product->productType->id,
                    'name' => $product->productType->name,
                    'category_id' => $product->productType->category_id,
                    'category' => $product->productType->category ? [
                        'id' => $product->productType->category->id,
                        'name' => $product->productType->category->name,
                    ] : null,
                ] : null,
            ];
        });

        return Inertia::render('admin/products/Index', [
            'products' => $products,
            'categories' => Category::query()
                ->where('is_active', true)
                ->orderBy('name')
                ->get(['id', 'name']),
            'productTypes' => ProductType::query()
                ->where('is_active', true)
                ->orderBy('name')
                ->get(['id', 'category_id', 'name']),
            'filters' => [
                'search' => $request->string('search')->toString(),
                'category_id' => $request->integer('category_id') ?: null,
                'product_type_id' => $request->integer('product_type_id') ?: null,
                'sort' => $request->string('sort')->toString(),
                'direction' => $request->string('direction')->toString() === 'desc' ? 'desc' : 'asc',
                'manufacturer_id' => $request->integer('manufacturer_id') ?: null,
                'country_id' => $request->integer('country_id') ?: null,
                'is_active' => $request->string('is_active')->toString(),
                'published' => $request->string('published')->toString(),
                'price' => $request->string('price')->toString(),
                'stock' => $request->string('stock')->toString(),
            ],
            'manufacturers' => Manufacturer::query()
                ->where('is_active', true)
                ->orderBy('name')
                ->get(['id', 'name']),
            'countries' => Country::query()
                ->orderBy('name')
                ->get(['id', 'name']),
        ]);
    }

    private function resolveSortColumn(string $sort): string
    {
        return match ($sort) {
            'code' => 'code',
            'article' => 'article',
            'stock' => 'stock_quantity',
            'price' => 'retail_price',
            'published' => 'published',
            'featured' => 'is_featured',
            'created_at' => 'created_at',
            default => 'name',
        };
    }

    public function show(Product $product): Response
    {
        $product->load([
            'category:id,name,slug',
            'productType:id,name,slug',
            'characteristicValues.characteristic:id,name,slug,type,unit',
            'connections.standard:id,code,name',
            'connections.diameter:id,value,unit',
            'connections.thread:id,system,designation,name',
            'locations.rack:id,code,name',
            'manufacturer:id,name',
            'country:id,name',
        ]);

        $stockQuantity = rtrim(
            rtrim(
                bcadd(
                    (string) DB::table('product_location')
                        ->where('product_id', $product->id)
                        ->sum('quantity'),
                    '0',
                    3,
                ),
                '0'
            ),
            '.'
        );

        $segmentsData = [];
        $allLocations = [];
        $segmentStats = [
            'total_mm' => '0',
            'max_mm' => '0',
            'count' => 0,
        ];

        if ($product->usesLengthStock()) {
            $segments = $product->segments()
                ->with('location.rack:id,code,name')
                ->orderByDesc('length_mm')
                ->get();

            $segmentsData = $segments
                ->map(fn ($segment): array => [
                    'id' => $segment->id,
                    'length_mm' => (string) $segment->length_mm,
                    'status' => $segment->status->value,
                    'status_label' => $segment->status->label(),
                    'parent_segment_id' => $segment->parent_segment_id,
                    'created_at' => $segment->created_at?->toDateTimeString(),
                    'location' => $segment->location ? [
                        'id' => $segment->location->id,
                        'number' => $segment->location->number,
                        'rack' => $segment->location->rack ? [
                            'id' => $segment->location->rack->id,
                            'code' => $segment->location->rack->code,
                            'name' => $segment->location->rack->name,
                        ] : null,
                    ] : null,
                ])
                ->values()
                ->all();

            $activeStatuses = array_map(
                fn ($status) => $status->value,
                ProductSegmentStatus::stockCounting(),
            );

            $activeSegments = $segments
                ->filter(fn ($segment) => in_array($segment->status->value, $activeStatuses, true));

            $totalMm = '0';
            $maxMm = '0';

            foreach ($activeSegments as $segment) {
                $totalMm = bcadd($totalMm, (string) $segment->length_mm, 3);

                if (bccomp((string) $segment->length_mm, $maxMm, 3) > 0) {
                    $maxMm = (string) $segment->length_mm;
                }
            }

            $segmentStats = [
                'total_mm' => $totalMm,
                'max_mm' => $maxMm,
                'count' => $activeSegments->count(),
            ];

            $allLocations = Location::query()
                ->selectable()
                ->with('rack:id,code,name')
                ->orderBy('rack_id')
                ->orderBy('number')
                ->get()
                ->map(fn (Location $location): array => [
                    'id' => $location->id,
                    'number' => $location->number,
                    'code' => $location->code,
                    'rack' => $location->rack ? [
                        'id' => $location->rack->id,
                        'code' => $location->rack->code,
                        'name' => $location->rack->name,
                    ] : null,
                ])
                ->values()
                ->all();
        }

        return Inertia::render('admin/products/Show', [
            'segments' => $segmentsData,
            'allLocations' => $allLocations,
            'segmentStats' => $segmentStats,
            'product' => [
                'id' => $product->id,
                'name' => $product->name,
                'code' => $product->code,
                'article' => $product->article,
                'minimum_stock' => $product->minimum_stock,
                'angle' => $product->angle,
                'description' => $product->description,
                'retail_price' => $product->retail_price,
                'published' => $product->published,
                'is_featured' => $product->is_featured,
                'featured_position' => $product->featured_position,
                'slug' => $product->slug,
                'meta_title' => $product->meta_title,
                'meta_description' => $product->meta_description,
                'is_active' => $product->is_active,
                'unit' => $product->unit,
                'stock_mode' => $product->stock_mode?->value ?? 'quantity',
                'allow_cutting' => (bool) $product->allow_cutting,
                'cut_width_mm' => $product->cut_width_mm,
                'min_remainder_mm' => $product->min_remainder_mm,
                'min_sale_length_mm' => $product->min_sale_length_mm,
                'manufacturer' => $product->manufacturer ? [
                    'id' => $product->manufacturer->id,
                    'name' => $product->manufacturer->name,
                ] : null,
                'country' => $product->country ? [
                    'id' => $product->country->id,
                    'name' => $product->country->name,
                ] : null,

                'category' => $product->category
                    ? [
                        'id' => $product->category->id,
                        'name' => $product->category->name,
                        'slug' => $product->category->slug,
                    ]
                    : null,

                'product_type' => $product->productType
                    ? [
                        'id' => $product->productType->id,
                        'name' => $product->productType->name,
                        'slug' => $product->productType->slug,
                    ]
                    : null,

                'stock_quantity' => $stockQuantity,

                'characteristics' => $product->characteristicValues
                    ->map(fn ($item) => [
                        'id' => $item->id,
                        'characteristic_id' => $item->characteristic_id,
                        'name' => $item->characteristic->name,
                        'slug' => $item->characteristic->slug,
                        'type' => $item->characteristic->type,
                        'unit' => $item->characteristic->unit,
                        'value' => $item->value,
                    ])
                    ->values(),

                'connections' => $product->connections
                    ->map(fn ($connection) => [
                        'id' => $connection->id,
                        'position' => $connection->position,
                        'standard' => $connection->standard
                            ? [
                                'id' => $connection->standard->id,
                                'code' => $connection->standard->code,
                                'name' => $connection->standard->name,
                            ]
                            : null,
                        'diameter' => $connection->diameter
                            ? [
                                'id' => $connection->diameter->id,
                                'value' => $connection->diameter->value,
                                'unit' => $connection->diameter->unit,
                            ]
                            : null,
                        'thread' => $connection->thread
                            ? [
                                'id' => $connection->thread->id,
                                'system' => $connection->thread->system,
                                'designation' => $connection->thread->designation,
                                'name' => $connection->thread->name,
                            ]
                            : null,
                    ])
                    ->values(),

                'locations' => $product->locations
                    ->map(fn ($location) => [
                        'id' => $location->id,
                        'code' => $location->code,
                        'rack' => $location->rack
                            ? [
                                'id' => $location->rack->id,
                                'code' => $location->rack->code,
                                'name' => $location->rack->name,
                            ]
                            : null,
                        'number' => $location->number,
                        'quantity' => rtrim(
                            rtrim(
                                bcadd(
                                    (string) $location->pivot->quantity,
                                    '0',
                                    3,
                                ),
                                '0'
                            ),
                            '.'
                        ),
                    ])
                    ->values(),
            ],
        ]);
    }

    public function store(
        StoreProductRequest $request,
        ProductService $productService,
    ): RedirectResponse {
        $productService->create($request->validated());

        return to_route('admin.products.index')
            ->with('success', 'Товар успешно создан.');
    }

    public function edit(Product $product): Response
    {
        $product->load([
            'characteristicValues',
            'connections',
        ]);

        $categories = Category::query()
            ->where('is_active', true)
            ->with([
                'productTypes' => fn ($query) => $query
                    ->where('is_active', true)
                    ->orderBy('name'),

                'characteristics' => fn ($query) => $query
                    ->where('is_active', true)
                    ->orderBy('category_characteristic.sort_order'),
            ])
            ->orderBy('name')
            ->get();

        return Inertia::render('admin/products/Edit', [
            'product' => [
                'id' => $product->id,
                'category_id' => $product->category_id,
                'product_type_id' => $product->product_type_id,
                'name' => $product->name,
                'code' => $product->code,
                'article' => $product->article,
                'minimum_stock' => $product->minimum_stock,
                'angle' => $product->angle,
                'description' => $product->description,
                'retail_price' => $product->retail_price,
                'published' => $product->published,
                'is_featured' => $product->is_featured,
                'featured_position' => $product->featured_position,
                'slug' => $product->slug,
                'meta_title' => $product->meta_title,
                'meta_description' => $product->meta_description,
                'is_active' => $product->is_active,
                'unit' => $product->unit,
                'stock_mode' => $product->stock_mode?->value ?? 'quantity',
                'allow_cutting' => (bool) $product->allow_cutting,
                'cut_width_mm' => $product->cut_width_mm,
                'min_remainder_mm' => $product->min_remainder_mm,
                'min_sale_length_mm' => $product->min_sale_length_mm,
                'manufacturer_id' => $product->manufacturer_id,
                'country_id' => $product->country_id,

                'characteristics' => $product->characteristicValues
                    ->mapWithKeys(fn ($item) => [
                        (string) $item->characteristic_id => $item->value,
                    ]),

                'connections' => $product->connections
                    ->map(fn ($connection) => [
                        'position' => $connection->position,
                        'standard_id' => $connection->standard_id,
                        'diameter_id' => $connection->diameter_id,
                        'thread_id' => $connection->thread_id,
                    ])
                    ->values(),
            ],

            'categories' => $categories,

            'standards' => Standard::query()
                ->where('is_active', true)
                ->orderBy('name')
                ->get(['id', 'code', 'name']),

            'diameters' => Diameter::query()
                ->where('is_active', true)
                ->orderBy('value')
                ->get(['id', 'value', 'unit']),

            'threads' => Thread::query()
                ->where('is_active', true)
                ->orderBy('system')
                ->orderBy('designation')
                ->get([
                    'id',
                    'system',
                    'designation',
                    'name',
                ]),

            'manufacturers' => Manufacturer::query()
                ->where('is_active', true)
                ->orderBy('name')
                ->get(['id', 'name']),

            'countries' => Country::query()
                ->orderBy('name')
                ->get(['id', 'name']),
        ]);
    }

    public function update(
        UpdateProductRequest $request,
        Product $product,
        ProductService $productService,
    ): RedirectResponse {
        $productService->update(
            $product,
            $request->validated(),
        );

        return to_route('admin.products.show', $product)
            ->with('success', 'Товар успешно обновлён.');
    }

    public function togglePublished(Product $product): RedirectResponse
    {
        $product->update(['published' => ! $product->published]);

        return redirect()->back()->with('success', 'Статус публикации изменён');
    }

    public function toggleFeatured(Product $product): RedirectResponse
    {
        $isFeatured = ! $product->is_featured;

        $product->update([
            'is_featured' => $isFeatured,
            'featured_position' => $isFeatured
                ? $product->featured_position
                : null,
        ]);

        return redirect()->back()->with('success', 'Статус популярного товара изменён');
    }

    public function destroy(Product $product): RedirectResponse
    {
        return DB::transaction(function () use ($product): RedirectResponse {
            $lockedProduct = Product::query()
                ->whereKey($product->id)
                ->lockForUpdate()
                ->firstOrFail();

            $hasStock = DB::table('product_location')
                ->where('product_id', $lockedProduct->id)
                ->where('quantity', '>', 0)
                ->exists();

            if ($hasStock) {
                return back()->with(
                    'error',
                    'Товар нельзя удалить: на складе есть остаток.',
                );
            }

            $hasMovements = StockMovement::query()
                ->where('product_id', $lockedProduct->id)
                ->exists();

            if ($hasMovements) {
                return back()->with(
                    'error',
                    'Товар нельзя удалить: по нему есть история складских движений.',
                );
            }

            $lockedProduct->delete();

            return to_route('admin.products.index')
                ->with('success', 'Товар успешно удалён.');
        });
    }
}
