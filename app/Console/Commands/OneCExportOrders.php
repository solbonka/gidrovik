<?php

namespace App\Console\Commands;

use App\Enums\OrderStatus;
use App\Models\Order;
use App\Models\OrderItem;
use App\Services\OneC\OneCClient;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class OneCExportOrders extends Command
{
    protected $signature = 'onec:export-orders
        {--limit= : Максимум заказов за запуск}
        {--order= : Номер конкретного заказа (ORD-YYYY-NNNNN)}
        {--status= : Фильтр по статусу (new, confirmed, ...)}
        {--dry-run : Только показать формируемые документы, без POST в 1С}';

    protected $description = 'Выгрузка заказов с сайта в 1С документами (OData)';

    public function handle(OneCClient $client): int
    {
        if (! $client->isConfigured()) {
            $this->error('1С не настроена. Заполните ONEC_* в .env');

            return self::FAILURE;
        }

        if (! config('onec.export_enabled', true) && ! $this->option('dry-run')) {
            $this->error('Выгрузка заказов в 1С отключена (ONEC_EXPORT_ENABLED=false).');

            return self::FAILURE;
        }

        $entity = (string) config('onec.order_entity');
        $orderFields = (array) config('onec.order_fields', []);
        $itemFields = (array) config('onec.order_item_fields', []);

        if (! $this->option('dry-run')) {
            $backfilled = $this->backfillDocNumbers($client, $entity);

            if ($backfilled > 0) {
                $this->info("Дозаполнены номера документов 1С: {$backfilled}");
            }
        }

        // Реквизиты шапки, общие для всех заказов
        $refs = $this->resolveRefs($client);

        $counterpartyRef = $refs['counterparty'];

        $query = Order::query()
            ->with('items.product')
            ->whereNull('onec_exported_at')
            ->whereNull('onec_guid')
            ->where('status', '!=', OrderStatus::Cancelled->value)
            ->orderBy('id');

        if ($orderNumber = $this->option('order')) {
            $query->where('order_number', $orderNumber);
        }

        if ($status = $this->option('status')) {
            $query->where('status', $status);
        }

        $limit = $this->option('limit');

        if (is_numeric($limit) && (int) $limit > 0) {
            $query->limit((int) $limit);
        }

        $orders = $query->get();

        if ($orders->isEmpty()) {
            $this->info('Нет заказов для выгрузки.');

            Cache::put('onec.stats.export', ['exported' => 0, 'failed' => 0, 'total' => 0], now()->addDay());
            Cache::put('onec.progress.export', [
                'stage' => 'done',
                'processed' => 0,
                'total' => 0,
                'updated_at' => now()->toIso8601String(),
            ], now()->addDay());

            return self::SUCCESS;
        }

        $this->info("Заказов к выгрузке: {$orders->count()}");

        if ($counterpartyRef === null) {
            $this->warn('Контрагент не определён (ONEC_COUNTERPARTY_REF / ONEC_COUNTERPARTY_NAME) — документы могут не пройти запись.');
        }

        // Кэш Ref_Key номенклатуры по коду товара (для позиций без onec_ref_key)
        $refKeyCache = [];

        $exported = 0;
        $failed = 0;
        $exportedOrders = [];
        $failedOrders = [];
        $dryRun = (bool) $this->option('dry-run');
        $total = $orders->count();

        $this->reportProgress(0, $total);

        foreach ($orders as $order) {
            try {
                $payload = $this->buildPayload($order, $orderFields, $itemFields, $refs, $client, $refKeyCache);
            } catch (\Throwable $e) {
                $failed++;
                $failedOrders[] = $order->order_number;
                $this->reportProgress($exported + $failed, $total);
                $this->error("{$order->order_number}: {$e->getMessage()}");

                continue;
            }

            if ($dryRun) {
                $this->line((string) json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
                $exported++;
                $exportedOrders[] = $order->order_number;
                $this->reportProgress($exported + $failed, $total);

                continue;
            }

            try {
                $guid = DB::transaction(function () use ($client, $entity, $payload, $order): string {
                    $guid = $client->post($entity, $payload);

                    $order->update([
                        'onec_guid' => $guid,
                        'onec_exported_at' => now(),
                    ]);

                    return $guid;
                });

                $docNumber = $this->fetchDocNumber($client, $entity, $guid);

                if ($docNumber !== null) {
                    $order->update(['onec_doc_number' => $docNumber]);
                }

                $exported++;
                $exportedOrders[] = $order->order_number.($docNumber !== null ? " → {$docNumber}" : '');
                $this->reportProgress($exported + $failed, $total);
                $this->info("{$order->order_number} → 1С ({$guid}".($docNumber !== null ? ", № {$docNumber}" : '').')');
            } catch (\Throwable $e) {
                $failed++;
                $failedOrders[] = $order->order_number;
                $this->reportProgress($exported + $failed, $total);
                $this->error("{$order->order_number}: ошибка выгрузки — {$e->getMessage()}");
            }
        }

        $this->newLine();
        $this->info("Выгружено: {$exported}, ошибок: {$failed}");

        Cache::put('onec.stats.export', [
            'exported' => $exported,
            'failed' => $failed,
            'total' => $total,
            'exported_orders' => implode(', ', $exportedOrders),
            'failed_orders' => implode(', ', $failedOrders),
        ], now()->addDay());
        Cache::put('onec.progress.export', [
            'stage' => 'done',
            'processed' => $total,
            'total' => $total,
            'updated_at' => now()->toIso8601String(),
        ], now()->addDay());

        return $failed > 0 ? self::FAILURE : self::SUCCESS;
    }

    /**
     * Прогресс выгрузки для админки (читается через OneCController::status).
     */
    private function reportProgress(int $processed, int $total): void
    {
        Cache::put('onec.progress.export', [
            'stage' => 'export',
            'processed' => $processed,
            'total' => $total,
            'updated_at' => now()->toIso8601String(),
        ], now()->addDay());
    }

    /**
     * Номер созданного в 1С документа (например «ИП47776») по его Ref_Key.
     */
    private function fetchDocNumber(OneCClient $client, string $entity, string $guid): ?string
    {
        try {
            $page = $client->getPage($entity, [
                '$filter' => "Ref_Key eq guid'{$guid}'",
                '$select' => 'Ref_Key,Number',
                '$top' => 1,
            ]);

            $number = $page['value'][0]['Number'] ?? null;

            return is_string($number) && $number !== '' ? $number : null;
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Дозаполняет onec_doc_number для заказов, выгруженных до появления этого поля.
     */
    private function backfillDocNumbers(OneCClient $client, string $entity): int
    {
        $updated = 0;

        Order::query()
            ->whereNotNull('onec_guid')
            ->whereNull('onec_doc_number')
            ->orderBy('id')
            ->chunkById(100, function ($orders) use ($client, $entity, &$updated): void {
                foreach ($orders as $order) {
                    $number = $this->fetchDocNumber($client, $entity, (string) $order->onec_guid);

                    if ($number !== null) {
                        $order->update(['onec_doc_number' => $number]);
                        $updated++;
                    }
                }
            });

        return $updated;
    }

    /**
     * Резолвит Ref_Key контрагента и договора (из конфига или поиском в 1С).
     *
     * @return array{counterparty: ?string, contract: ?string}
     */
    private function resolveRefs(OneCClient $client): array
    {
        $counterparty = $this->str(config('onec.counterparty_ref'));

        if ($counterparty === null) {
            $name = $this->str(config('onec.counterparty_name'));

            if ($name !== null) {
                $counterparty = $this->findCounterpartyRef($client, $name);
            }
        }

        $contract = $this->str(config('onec.contract_ref'));

        if ($contract === null && $counterparty !== null) {
            $contract = $this->findContractRef($client, $counterparty);
        }

        return ['counterparty' => $counterparty, 'contract' => $contract];
    }

    private function findCounterpartyRef(OneCClient $client, string $name): ?string
    {
        $entity = (string) config('onec.counterparty_entity');
        $escaped = str_replace("'", "''", $name);

        try {
            $page = $client->getPage($entity, [
                '$filter' => "Description eq '{$escaped}'",
                '$top' => 10,
            ]);
        } catch (\Throwable $e) {
            $this->warn("Не удалось найти контрагента «{$name}»: {$e->getMessage()}");

            return null;
        }

        foreach ($page['value'] as $row) {
            // Пропускаем папки-группы контрагентов
            if (($row['IsFolder'] ?? false) === true) {
                continue;
            }

            $ref = $row['Ref_Key'] ?? null;

            if (is_string($ref) && $ref !== '') {
                $this->info("Контрагент «{$name}» → {$ref}");

                return $ref;
            }
        }

        $this->warn("Контрагент «{$name}» не найден в {$entity}");

        return null;
    }

    private function findContractRef(OneCClient $client, string $counterpartyRef): ?string
    {
        $entity = (string) config('onec.contract_entity');

        try {
            $page = $client->getPage($entity, [
                '$filter' => "Owner_Key eq guid'{$counterpartyRef}'",
                '$top' => 20,
            ]);
        } catch (\Throwable $e) {
            $this->warn("Не удалось найти договор контрагента: {$e->getMessage()}");

            return null;
        }

        $organizationRef = $this->str(config('onec.organization_ref'));
        $best = null;
        $bestScore = -1;

        foreach ($page['value'] as $row) {
            if (($row['DeletionMark'] ?? false) === true || ($row['ДоговорЗакрыт'] ?? false) === true) {
                continue;
            }

            $ref = $row['Ref_Key'] ?? null;

            if (! is_string($ref) || $ref === '') {
                continue;
            }

            // Приоритет: договор с покупателем (+2), нашей организации (+1)
            $score = 0;

            $contractKind = (string) ($row['ВидДоговора'] ?? '');

            if (str_contains($contractKind, 'Покупател')) {
                $score += 2;
            }

            if ($organizationRef !== null && ($row['Организация_Key'] ?? null) === $organizationRef) {
                $score += 1;
            }

            if ($score > $bestScore) {
                $bestScore = $score;
                $best = $ref;

                if ($score >= 3) {
                    break;
                }
            }
        }

        if ($best !== null) {
            if ($bestScore < 2) {
                $this->warn('Договор «с покупателем» не найден, используется первый доступный');
            }

            $this->info("Договор контрагента → {$best}");

            return $best;
        }

        $this->warn('Договор контрагента не найден — задайте ONEC_CONTRACT_REF вручную');

        return null;
    }

    /**
     * @param  array<string, mixed>  $orderFields
     * @param  array<string, mixed>  $itemFields
     * @param  array{counterparty: ?string, contract: ?string}  $refs
     * @param  array<string, string|null>  $refKeyCache
     * @return array<string, mixed>
     */
    private function buildPayload(
        Order $order,
        array $orderFields,
        array $itemFields,
        array $refs,
        OneCClient $client,
        array &$refKeyCache,
    ): array {
        $payload = [];

        // Дата документа — дата создания заказа на сайте (формат 1С без таймзоны)
        $payload[$orderFields['date'] ?? 'Date'] = $order->created_at?->format('Y-m-d\TH:i:s')
            ?? now()->format('Y-m-d\TH:i:s');

        if (isset($orderFields['due_date'])) {
            $payload[$orderFields['due_date']] = $payload[$orderFields['date'] ?? 'Date'];
        }

        // Реквизиты шапки (поля *_Key принимают GUID строкой)
        $organizationRef = $this->str(config('onec.organization_ref'));
        $warehouseRef = $this->str(config('onec.warehouse_ref'));
        $responsibleRef = $this->str(config('onec.responsible_ref'));

        if ($organizationRef !== null && isset($orderFields['organization'])) {
            $payload[$orderFields['organization']] = $organizationRef;
        }

        if ($refs['counterparty'] !== null && isset($orderFields['counterparty'])) {
            $payload[$orderFields['counterparty']] = $refs['counterparty'];
        }

        if ($refs['contract'] !== null && isset($orderFields['contract'])) {
            $payload[$orderFields['contract']] = $refs['contract'];
        }

        if ($warehouseRef !== null && isset($orderFields['warehouse'])) {
            $payload[$orderFields['warehouse']] = $warehouseRef;
        }

        if ($responsibleRef !== null && isset($orderFields['responsible'])) {
            $payload[$orderFields['responsible']] = $responsibleRef;
        }

        if (isset($orderFields['private_person'])) {
            $payload[$orderFields['private_person']] = true;
        }

        $commentField = $orderFields['comment'] ?? 'Комментарий';

        $payload[$commentField] = implode("\n", array_filter([
            "Заказ с сайта {$order->order_number}",
            "Клиент: {$order->customer_name} ({$order->customer_phone}, {$order->customer_email})",
            $order->customer_organization ? "Организация: {$order->customer_organization}" : null,
            $order->comment ? "Комментарий клиента: {$order->comment}" : null,
            $order->delivery_method === 'delivery'
                ? "Доставка: {$order->delivery_address}"
                : 'Самовывоз',
        ]));

        $itemsField = $orderFields['items'] ?? 'Товары';
        $items = [];
        $lineNumber = 0;

        foreach ($order->items as $item) {
            $product = $item->product;

            $refKey = $product?->onec_ref_key;

            // Запасной вариант: ищем номенклатуру в 1С по коду товара
            if (($refKey === null || $refKey === '') && $product !== null && $product->code) {
                $code = (string) $product->code;

                if (! array_key_exists($code, $refKeyCache)) {
                    $refKeyCache[$code] = $this->findOneCRefKey($client, $code);
                }

                $refKey = $refKeyCache[$code];
            }

            if ($refKey === null || $refKey === '') {
                throw new \RuntimeException(
                    "Позиция «{$item->product_name}» не сопоставлена с номенклатурой 1С (нет Ref_Key и не найдено по коду «{$product?->code}»)"
                );
            }

            $quantity = $this->itemQuantity($item);
            $price = (float) $item->price;
            $amount = (float) $item->subtotal;

            $lineNumber++;

            $line = [
                ($itemFields['nomenclature'] ?? 'Номенклатура_Key') => $refKey,
                ($itemFields['quantity'] ?? 'Количество') => $quantity,
                ($itemFields['price'] ?? 'Цена') => $price,
                ($itemFields['amount_no_discount'] ?? 'СуммаБезСкидки') => $amount,
                ($itemFields['amount'] ?? 'СуммаСоСкидкой') => $amount,
            ];

            if (isset($itemFields['line_number'])) {
                $line[$itemFields['line_number']] = $lineNumber;
            }

            if (isset($itemFields['line_uid'])) {
                $line[$itemFields['line_uid']] = (string) Str::uuid();
            }

            $items[] = $line;
        }

        if ($items === []) {
            throw new \RuntimeException('В заказе нет позиций');
        }

        $payload[$itemsField] = $items;

        $totalField = $orderFields['total'] ?? 'СуммаДокумента';

        if ($totalField !== '') {
            $payload[$totalField] = (float) $order->total_amount;
        }

        return $payload;
    }

    /**
     * Количество для выгрузки: для штучных позиций с длиной куска
     * отдаём метраж (length_mm × quantity / 1000), иначе — quantity как есть.
     */
    private function itemQuantity(OrderItem $item): float
    {
        if ($item->length_mm !== null) {
            return round(((float) $item->length_mm * (float) $item->quantity) / 1000, 3);
        }

        return (float) $item->quantity;
    }

    private function findOneCRefKey(OneCClient $client, string $code): ?string
    {
        $entity = (string) config('onec.nomenclature_entity');
        $codeField = (string) (config('onec.fields.code') ?: 'Code');

        $escaped = str_replace("'", "''", $code);

        $page = $client->getPage($entity, [
            '$filter' => "{$codeField} eq '{$escaped}'",
            '$top' => 1,
        ]);

        $refField = (string) (config('onec.fields.ref_key') ?: 'Ref_Key');
        $refKey = $page['value'][0][$refField] ?? null;

        return is_string($refKey) && $refKey !== '' ? $refKey : null;
    }

    private function str(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $value = trim($value);

        return $value !== '' ? $value : null;
    }
}
