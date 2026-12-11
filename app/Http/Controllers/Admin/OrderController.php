<?php

namespace App\Http\Controllers\Admin;

use App\Enums\OrderStatus;
use App\Enums\ProductSegmentStatus;
use App\Enums\StockMovementType;
use App\Http\Controllers\Controller;
use App\Models\Location;
use App\Models\Order;
use App\Models\ProductSegment;
use App\Models\StockMovement;
use App\Models\Warehouse;
use App\Models\WarehouseStock;
use App\Queue\Jobs\SendOrderStatusChangedEmail;
use App\Services\Admin\ProductSegmentService;
use App\Services\Admin\StockMovementService;
use App\Services\OrderStockService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class OrderController extends Controller
{
    public function __construct(
        private readonly ProductSegmentService $productSegments,
        private readonly OrderStockService $orderStock,
    ) {}

    public function index(Request $request): Response
    {
        $validated = $request->validate([
            'search' => ['nullable', 'string', 'max:255'],
            'status' => ['nullable', 'string', 'in:'.implode(',', array_map(fn ($s) => $s->value, OrderStatus::cases()))],
            'date_from' => ['nullable', 'date'],
            'date_to' => ['nullable', 'date'],
        ]);

        $search = trim($validated['search'] ?? '');
        $status = $validated['status'] ?? '';
        $dateFrom = $validated['date_from'] ?? null;
        $dateTo = $validated['date_to'] ?? null;

        // Общие условия (поиск и даты) — без статуса, чтобы по ним же посчитать счётчики
        $baseQuery = Order::query();

        if ($search !== '') {
            $baseQuery->where(function ($q) use ($search) {
                $q->where('order_number', 'like', "%{$search}%")
                    ->orWhere('customer_name', 'ilike', "%{$search}%")
                    ->orWhere('customer_email', 'ilike', "%{$search}%")
                    ->orWhere('customer_phone', 'like', "%{$search}%");
            });
        }

        if ($dateFrom) {
            $baseQuery->whereDate('created_at', '>=', $dateFrom);
        }

        if ($dateTo) {
            $baseQuery->whereDate('created_at', '<=', $dateTo);
        }

        // Количество заказов по каждому статусу: ['new' => 5, 'confirmed' => 2, ...]
        $statusCounts = (clone $baseQuery)
            ->reorder()
            ->selectRaw('status, count(*) as total')
            ->groupBy('status')
            ->pluck('total', 'status')
            ->map(fn ($count) => (int) $count);

        $query = (clone $baseQuery)
            ->withCount('items')
            ->with('statusHistory');

        if ($status !== '') {
            $query->where('status', $status);
        }

        $orders = $query
            ->latest('id')
            ->paginate(25)
            ->withQueryString()
            ->through(function (Order $order): array {
                $lastStatus = $order->statusHistory->last();

                return [
                    'id' => $order->id,
                    'order_number' => $order->order_number,
                    'customer_name' => $order->customer_name,
                    'customer_email' => $order->customer_email,
                    'customer_phone' => $order->customer_phone,
                    'customer_organization' => $order->customer_organization,
                    'delivery_method' => $order->delivery_method === 'delivery' ? 'Доставка' : 'Самовывоз',
                    'total_amount' => number_format((float) $order->total_amount, 2, '.', ''),
                    'status' => $order->status->value,
                    'status_label' => $order->status->label(),
                    'status_color' => $order->status->color(),
                    'items_count' => $order->items_count,
                    'created_at' => $order->created_at->format('d.m.Y H:i'),
                    'last_status_change' => $lastStatus?->created_at?->format('d.m.Y H:i'),
                ];
            });

        return Inertia::render('admin/orders/Index', [
            'orders' => $orders,
            'filters' => [
                'search' => $search,
                'status' => $status,
                'date_from' => $dateFrom,
                'date_to' => $dateTo,
            ],
            'status_counts' => $statusCounts,
            'statuses' => collect(OrderStatus::cases())
                ->map(fn (OrderStatus $status): array => [
                    'value' => $status->value,
                    'label' => $status->label(),
                ])
                ->values(),
        ]);
    }

    public function show(Order $order): Response
    {
        $order->load(['items.product', 'items.segments', 'statusHistory.changedBy']);

        // Доступные отрезки для ручного выбора при комплектации
        $lengthProductIds = $order->items
            ->filter(fn ($item) => $item->product?->usesLengthStock())
            ->pluck('product_id')
            ->unique()
            ->all();

        $availableSegments = $lengthProductIds === []
            ? collect()
            : ProductSegment::query()
                ->whereIn('product_id', $lengthProductIds)
                ->where('status', ProductSegmentStatus::AVAILABLE)
                ->with('location:id,number', 'location.rack:id,code,name')
                ->orderBy('length_mm')
                ->get()
                ->groupBy('product_id');

        $orderData = [
            'id' => $order->id,
            'order_number' => $order->order_number,
            'onec_doc_number' => $order->onec_doc_number,
            'onec_exported_at' => $order->onec_exported_at?->format('d.m.Y H:i'),
            'customer_name' => $order->customer_name,
            'customer_email' => $order->customer_email,
            'customer_phone' => $order->customer_phone,
            'customer_organization' => $order->customer_organization,
            'delivery_method' => $order->delivery_method,
            'delivery_method_label' => $order->delivery_method === 'delivery' ? 'Доставка' : 'Самовывоз',
            'delivery_address' => $order->delivery_address,
            'comment' => $order->comment,
            'total_amount' => number_format((float) $order->total_amount, 2, '.', ''),
            'status' => $order->status->value,
            'status_label' => $order->status->label(),
            'status_color' => $order->status->color(),
            'created_at' => $order->created_at->format('d.m.Y H:i'),
            'items' => $order->items->map(fn ($item): array => [
                'id' => $item->id,
                'product_id' => $item->product_id,
                'name' => $item->product_name,
                'code' => $item->product_code ?? null,
                'article' => $item->article ?? null,
                'quantity' => (float) $item->quantity,
                'price' => number_format((float) $item->price, 2, '.', ''),
                'subtotal' => number_format((float) $item->subtotal, 2, '.', ''),
                'unit' => $item->product?->unit,
                'stock_mode' => $item->product?->usesLengthStock() ? 'length' : 'quantity',
                'length_mm' => $item->length_mm !== null ? (float) $item->length_mm : null,
                'segments' => $item->segments->map(fn ($segment): array => [
                    'id' => $segment->id,
                    'length_mm' => (float) $segment->length_mm,
                    'status' => $segment->status->value,
                    'status_label' => $segment->status->label(),
                ])->values(),
                'available_segments' => ($availableSegments[$item->product_id] ?? collect())->map(fn ($segment): array => [
                    'id' => $segment->id,
                    'length_mm' => (float) $segment->length_mm,
                    'location' => trim(($segment->location?->rack?->code ?? '').'-'.($segment->location?->number ?? '')),
                ])->values(),
            ]),
            'status_history' => $order->statusHistory->map(fn ($history): array => [
                'id' => $history->id,
                'from_status' => $history->from_status?->label(),
                'to_status' => $history->to_status->label(),
                'note' => $history->note,
                'changed_by' => $history->changedBy?->name,
                'created_at' => $history->created_at->format('d.m.Y H:i'),
            ]),
        ];

        return Inertia::render('admin/orders/Show', [
            'order' => $orderData,
            'stock' => $this->stockData($order),
            'statuses' => collect(OrderStatus::cases())
                ->map(fn (OrderStatus $status): array => [
                    'value' => $status->value,
                    'label' => $status->label(),
                ])
                ->values(),
        ]);
    }

    /**
     * Данные складского баланса и доступных ячеек для комплектации
     * количественных позиций заказа на продающем складе.
     *
     * @return array{warehouse_id: int, warehouse_name: ?string, items: array<int, array{balance: float, picked: float, ordered: float, cells: array<int, array{id: int, code: string, quantity: float, warehouse_id: int, warehouse: ?string}>}>}|null
     */
    private function stockData(Order $order): ?array
    {
        $warehouseId = $this->orderStock->saleWarehouseId();
        $warehouseIds = $this->orderStock->saleWarehouseIds();

        $productIds = $order->items
            ->filter(fn ($item) => ! $item->product?->usesLengthStock())
            ->pluck('product_id')
            ->unique()
            ->values()
            ->all();

        if ($warehouseId === null || $productIds === []) {
            return null;
        }

        $balances = WarehouseStock::query()
            ->where('warehouse_id', $warehouseId)
            ->whereIn('product_id', $productIds)
            ->pluck('quantity', 'product_id');

        $cells = DB::table('product_location as pl')
            ->join('locations', 'pl.location_id', '=', 'locations.id')
            ->join('racks', 'locations.rack_id', '=', 'racks.id')
            ->join('warehouses', 'racks.warehouse_id', '=', 'warehouses.id')
            ->whereIn('racks.warehouse_id', $warehouseIds === [] ? [$warehouseId] : $warehouseIds)
            ->whereNull('racks.archived_at')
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

        $picked = StockMovement::query()
            ->where('type', StockMovementType::PICK)
            ->where('comment', 'Комплектация '.$order->order_number)
            ->whereIn('product_id', $productIds)
            ->selectRaw('product_id, SUM(quantity) AS qty')
            ->groupBy('product_id')
            ->pluck('qty', 'product_id');

        $ordered = $order->items
            ->filter(fn ($item) => in_array($item->product_id, $productIds, true))
            ->groupBy('product_id')
            ->map(fn ($group) => (float) $group->sum('quantity'));

        $warehouseName = Warehouse::query()->whereKey($warehouseId)->value('name');

        return [
            'warehouse_id' => $warehouseId,
            'warehouse_name' => is_string($warehouseName) ? $warehouseName : null,
            'items' => collect($productIds)->mapWithKeys(function (int $productId) use (
                $balances, $cells, $picked, $ordered,
            ): array {
                return [$productId => [
                    'balance' => (float) ($balances[$productId] ?? 0),
                    'picked' => (float) ($picked[$productId] ?? 0),
                    'ordered' => (float) ($ordered[$productId] ?? 0),
                    'cells' => ($cells->get($productId) ?? collect())->map(fn ($cell): array => [
                        'id' => (int) $cell->location_id,
                        'code' => $cell->rack_code.'-'.$cell->number,
                        'quantity' => (float) $cell->quantity,
                        'warehouse_id' => (int) $cell->warehouse_id,
                        'warehouse' => $cell->warehouse_name,
                    ])->values()->all(),
                ]];
            })->all(),
        ];
    }

    /**
     * Комплектация: списание позиций заказа с выбранных ячеек
     * продающего склада (без изменения warehouse_stock).
     */
    public function pick(Request $request, Order $order, StockMovementService $stockMovements): RedirectResponse
    {
        $validated = $request->validate([
            'picks' => ['required', 'array', 'min:1'],
            'picks.*.product_id' => ['required', 'integer', 'exists:products,id'],
            'picks.*.location_id' => ['required', 'integer', 'exists:locations,id'],
            'picks.*.quantity' => ['required', 'numeric', 'gt:0'],
        ]);

        $warehouseId = $this->orderStock->saleWarehouseId();

        if ($warehouseId === null) {
            return back()->with('error', 'Не настроен склад продаж (ONEC_SALE_WAREHOUSE_ID).');
        }

        /** @var array<int, array{product_id: int, location_id: int|string, quantity: string}> $picks */
        $picks = $validated['picks'];

        $warehouseIds = $this->orderStock->saleWarehouseIds();
        $priorityIds = $warehouseIds === [] ? [$warehouseId] : $warehouseIds;

        $locationIds = collect($picks)
            ->pluck('location_id')
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->all();

        $locationWarehouses = Location::query()
            ->join('racks', 'locations.rack_id', '=', 'racks.id')
            ->whereIn('locations.id', $locationIds)
            ->whereIn('racks.warehouse_id', $priorityIds)
            ->whereNull('racks.archived_at')
            ->pluck('racks.warehouse_id', 'locations.id');

        // Списания и уже укомплектованное по складам — для компенсации
        // балансов при подборе с чужого приоритетного склада
        $productIds = collect($picks)->pluck('product_id')->map(fn ($id) => (int) $id)->unique()->all();
        $saleComment = 'Продажа по заказу '.$order->order_number;
        $pickComment = 'Комплектация '.$order->order_number;

        /** @var array<int, array<int, float|int|numeric-string>> $deductedByProduct */
        $deductedByProduct = [];

        /** @var array<int, array<int, float|int|numeric-string>> $pickedByProduct */
        $pickedByProduct = [];

        foreach (DB::table('stock_movements')
            ->where('type', StockMovementType::SALE)
            ->where('comment', $saleComment)
            ->whereIn('product_id', $productIds)
            ->whereNotNull('warehouse_id')
            ->selectRaw('product_id, warehouse_id, SUM(quantity) AS qty')
            ->groupBy('product_id', 'warehouse_id')
            ->get() as $row) {
            if (! is_numeric($row->qty)) {
                continue;
            }

            $deductedByProduct[(int) $row->product_id][(int) $row->warehouse_id] = $row->qty;
        }

        foreach (DB::table('stock_movements')
            ->where('type', StockMovementType::PICK)
            ->where('comment', $pickComment)
            ->whereIn('product_id', $productIds)
            ->whereNotNull('warehouse_id')
            ->selectRaw('product_id, warehouse_id, SUM(quantity) AS qty')
            ->groupBy('product_id', 'warehouse_id')
            ->get() as $row) {
            if (! is_numeric($row->qty)) {
                continue;
            }

            $pickedByProduct[(int) $row->product_id][(int) $row->warehouse_id] = $row->qty;
        }

        $comment = $pickComment;
        $userId = $request->user()?->id;

        DB::transaction(function () use (
            $picks,
            $locationWarehouses,
            $stockMovements,
            $comment,
            $userId,
            $priorityIds,
            $deductedByProduct,
            &$pickedByProduct,
        ): void {
            foreach ($picks as $pick) {
                $locationId = (int) $pick['location_id'];
                $sourceWarehouseId = $locationWarehouses[$locationId] ?? null;

                if ($sourceWarehouseId === null) {
                    throw ValidationException::withMessages([
                        'picks' => 'Ячейка не принадлежит складу продаж.',
                    ]);
                }

                $productId = (int) $pick['product_id'];
                $quantity = (string) $pick['quantity'];
                $credited = null;

                $stockMovements->pickForSale(
                    $productId,
                    $locationId,
                    $quantity,
                    $comment,
                    $userId,
                    $deductedByProduct[$productId] ?? [],
                    $pickedByProduct[$productId] ?? [],
                    $priorityIds,
                    $credited,
                );

                // Подобранное и компенсированные долги считаем исполненными
                $pickedByProduct[$productId][(int) $sourceWarehouseId] = bcadd(
                    (string) ($pickedByProduct[$productId][(int) $sourceWarehouseId] ?? '0'),
                    $quantity,
                    3,
                );

                foreach ((array) $credited as $warehouseId => $qty) {
                    $pickedByProduct[$productId][(int) $warehouseId] = bcadd(
                        (string) ($pickedByProduct[$productId][(int) $warehouseId] ?? '0'),
                        (string) $qty,
                        3,
                    );
                }
            }
        });

        return back()->with('success', 'Товар списан с ячеек.');
    }

    public function updateStatus(Request $request, Order $order): RedirectResponse
    {
        $validated = $request->validate([
            'status' => ['required', 'string', 'in:'.implode(',', array_map(fn ($s) => $s->value, OrderStatus::cases()))],
            'note' => ['nullable', 'string', 'max:1000'],
            'cut_width_mm' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'segments' => ['nullable', 'array'],
            'segments.*' => ['nullable', 'integer', 'min:1'],
        ]);

        $newStatus = OrderStatus::from($validated['status']);

        // Prevent changing final statuses
        if ($newStatus->isFinal()) {
            return back()->withErrors(['status' => 'Нельзя изменить заказ на финальный статус напрямую.']);
        }

        $oldStatus = $order->status;

        // При переходе в «Комплектуется» выполняем резку отрезков
        // для товаров с учётом по длине
        if ($newStatus === OrderStatus::Picking && $oldStatus !== OrderStatus::Picking) {
            $this->productSegments->cutForOrder(
                $order,
                auth()->id(),
                isset($validated['cut_width_mm']) ? (string) $validated['cut_width_mm'] : null,
                $validated['segments'] ?? [],
            );
        }

        $order->status = $newStatus;
        $order->save();

        $order->statusHistory()->create([
            'from_status' => $oldStatus,
            'to_status' => $newStatus,
            'note' => $validated['note'] ?? null,
            'changed_by' => auth()->id(),
        ]);

        // Send status change notification (async)
        SendOrderStatusChangedEmail::dispatch(
            $order,
            $newStatus->label(),
            $validated['note'] ?? null
        );

        return back()->with('success', 'Статус заказа обновлён.');
    }

    public function markAsCompleted(Order $order): RedirectResponse
    {
        $oldStatus = $order->status;

        $order->status = OrderStatus::Completed;
        $order->save();

        $order->statusHistory()->create([
            'from_status' => $oldStatus,
            'to_status' => OrderStatus::Completed,
            'note' => 'Заказ завершён через админ-панель',
            'changed_by' => auth()->id(),
        ]);

        // Send completion notification (async)
        SendOrderStatusChangedEmail::dispatch(
            $order,
            OrderStatus::Completed->label(),
            'Заказ завершён'
        );

        return back()->with('success', 'Заказ завершён.');
    }

    public function markAsCancelled(Request $request, Order $order): RedirectResponse
    {
        $validated = $request->validate([
            'reason' => ['nullable', 'string', 'max:1000'],
        ]);

        // Снимаем резервы отрезков и возвращаем уже вырезанный товар
        $this->productSegments->releaseForOrder($order, auth()->id());
        $this->productSegments->returnForOrder($order, auth()->id());

        // Возвращаем списанные количественные остатки (если списание было)
        $this->orderStock->restoreForOrder($order, auth()->id());

        $oldStatus = $order->status;

        $order->status = OrderStatus::Cancelled;
        $order->save();

        $order->statusHistory()->create([
            'from_status' => $oldStatus,
            'to_status' => OrderStatus::Cancelled,
            'note' => $validated['reason'] ?? 'Заказ отменён',
            'changed_by' => auth()->id(),
        ]);

        // Send cancellation notification (async)
        SendOrderStatusChangedEmail::dispatch(
            $order,
            OrderStatus::Cancelled->label(),
            $validated['reason'] ?? 'Заказ отменён'
        );

        return back()->with('success', 'Заказ отменён.');
    }
}
