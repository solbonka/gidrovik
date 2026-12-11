<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\StoreStockInventoryRequest;
use App\Models\Category;
use App\Models\Location;
use App\Services\Admin\StockMovementService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Inertia\Inertia;
use Inertia\Response;

class StockInventoryController extends Controller
{
    public function __construct(
        private readonly StockMovementService $stockMovementService,
    ) {}

    public function create(): Response
    {
        $categories = Category::query()
            ->where('is_active', true)
            ->orderBy('name')
            ->get(['id', 'name']);

        $locations = Location::query()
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
            ]);

        return Inertia::render('admin/stock/Inventory', [
            'locations' => $locations,
            'categories' => $categories,
            'current_quantity' => null,
        ]);
    }

    public function current(Request $request): RedirectResponse
    {
        $validator = Validator::make($request->all(), [
            'product_id' => ['required', 'integer', 'exists:products,id'],
            'location_id' => ['required', 'integer', 'exists:locations,id'],
        ]);
        $validator->validate();

        $quantity = DB::table('product_location')
            ->where('product_id', (int) $request->product_id)
            ->where('location_id', (int) $request->location_id)
            ->value('quantity');

        return redirect()->back()->with('current_quantity', bcadd(
            (string) ($quantity ?? '0'),
            '0',
            3,
        ));
    }

    public function store(
        StoreStockInventoryRequest $request,
    ): RedirectResponse {
        $validated = $request->validated();

        $movement = $this->stockMovementService->inventory(
            productId: (int) $validated['product_id'],
            locationId: (int) $validated['location_id'],
            actualQuantity: (string) $validated['actual_quantity'],
            comment: $validated['comment'],
            userId: $request->user()?->id,
        );

        return to_route('admin.stock.inventory.create')
            ->with(
                'success',
                $movement
                    ? 'Инвентаризация завершена. Остаток скорректирован.'
                    : 'Инвентаризация завершена. Расхождений не обнаружено.',
            );
    }
}
