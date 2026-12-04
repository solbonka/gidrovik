<script setup lang="ts">
import { Head, Link, router } from '@inertiajs/vue3';
import { ArrowLeft, ArrowRightLeft, Loader2, PackageSearch, Search, Warehouse as WarehouseIcon } from '@lucide/vue';
import { ref } from 'vue';

import AdminLayout from '@/layouts/AdminLayout.vue';
import Pagination from '@/components/admin/Pagination.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';

defineOptions({ layout: AdminLayout });

interface DeficitCell {
    id: number;
    code: string;
    quantity: number;
    warehouse?: string;
}

interface DeficitItem {
    id: number;
    name: string;
    code: string | null;
    article: string | null;
    unit: string;
    balance: number;
    deficit: number;
    available: number;
    other_available: number;
    cells: DeficitCell[];
    other_cells: DeficitCell[];
    pickable_qty: number;
    transfer_qty: number;
    missing_qty: number;
}

interface Paginator {
    data: DeficitItem[];
    links: Array<{ url: string | null; label: string; active: boolean }>;
    total: number;
    from: number | null;
    to: number | null;
    current_page: number;
    last_page: number;
}

const props = defineProps<{
    warehouse: { id: number; name: string } | null;
    warehouse_locations?: Array<{ id: number; code: string }>;
    items: Paginator | null;
    summary: { total: number; full: number; transfer: number; partial: number; none: number } | null;
    filters: { search: string; status: string; sort: string };
}>();

const filterForm = ref({
    search: props.filters.search,
    status: props.filters.status,
    sort: props.filters.sort,
});

function applyFilters(): void {
    router.get('/admin/stock/warehouse-deficit', {
        search: filterForm.value.search || undefined,
        status: filterForm.value.status !== 'all' ? filterForm.value.status : undefined,
        sort: filterForm.value.sort !== 'deficit' ? filterForm.value.sort : undefined,
    }, { preserveState: true });
}

const fmt = (value: number | string | null | undefined): string => {
    const n = Number(value ?? 0);

    return Number.isFinite(n)
        ? n.toLocaleString('ru-RU', { maximumFractionDigits: 3 })
        : '0';
};

const cellsLabel = (item: DeficitItem, other: boolean): string => {
    const cells = other ? item.other_cells : item.cells;
    const shown = cells.slice(0, 4).map((c) =>
        other ? `${c.warehouse}: ${c.code} (${fmt(c.quantity)})` : `${c.code}: ${fmt(c.quantity)}`,
    );
    const rest = cells.length - shown.length;

    return shown.join(', ') + (rest > 0 ? `, ещё ${rest}` : '');
};

/* ---------- Перемещение на склад продаж ---------- */

const transferOpenId = ref<number | null>(null);
const transferLoading = ref(false);
const transferForm = ref({ from_location_id: '', to_location_id: '', quantity: '', comment: '' });

function toggleTransfer(item: DeficitItem): void {
    if (transferOpenId.value === item.id) {
        transferOpenId.value = null;

        return;
    }

    const from = item.other_cells[0];
    const toId =
        item.cells[0]?.id ??
        props.warehouse_locations?.[0]?.id ??
        0;

    transferForm.value = {
        from_location_id: from ? String(from.id) : '',
        to_location_id: String(toId),
        quantity: String(Math.min(item.transfer_qty, from?.quantity ?? item.transfer_qty)),
        comment: `Перемещение на ${props.warehouse?.name ?? 'склад продаж'}`,
    };
    transferOpenId.value = item.id;
}

function selectedFromCell(item: DeficitItem): DeficitCell | undefined {
    return item.other_cells.find((c) => c.id === Number(transferForm.value.from_location_id));
}

function submitTransfer(item: DeficitItem): void {
    const fromId = Number(transferForm.value.from_location_id);
    const toId = Number(transferForm.value.to_location_id);
    const qty = Number(transferForm.value.quantity);

    if (!fromId || !toId || !Number.isFinite(qty) || qty <= 0) {
        return;
    }

    transferLoading.value = true;

    router.post('/admin/stock/operation', {
        operation: 'transfer',
        product_id: item.id,
        from_location_id: fromId,
        to_location_id: toId,
        quantity: qty,
        comment: transferForm.value.comment || null,
    }, {
        preserveScroll: true,
        onFinish: () => {
            transferLoading.value = false;
        },
    });
}
</script>

<template>
    <Head title="Не хватает на складе" />

    <div class="space-y-6 pb-4">
        <header class="flex items-center gap-4">
            <Link href="/admin/stock">
                <Button variant="ghost" size="icon" aria-label="Назад">
                    <ArrowLeft :size="20" />
                </Button>
            </Link>
            <div
                class="flex size-12 shrink-0 items-center justify-center rounded-2xl bg-primary text-primary-foreground shadow-sm"
            >
                <WarehouseIcon :size="24" />
            </div>
            <div>
                <h1 class="text-2xl font-bold tracking-tight sm:text-3xl">
                    Не хватает на складе<template v-if="warehouse"> · {{ warehouse.name }}</template>
                </h1>
                <p class="mt-1 text-sm text-muted-foreground">
                    Товары с отрицательным складским балансом — продано, но не укомплектовано
                    с ячеек склада
                </p>
            </div>
        </header>

        <div
            v-if="!warehouse"
            class="rounded-2xl border border-amber-500/30 bg-amber-500/10 px-5 py-4 text-sm text-amber-700 dark:text-amber-400"
        >
            Склад продаж не настроен. Задайте <code>ONEC_SALE_WAREHOUSE_ID</code> в
            <code>.env</code> (или <code>ONEC_ORDER_STOCK_LOCATION_ID</code> — склад
            определится по его стеллажу).
        </div>

        <template v-else>
            <div class="grid grid-cols-2 gap-3 sm:grid-cols-3 lg:grid-cols-5">
                <div class="rounded-2xl border bg-card p-4 shadow-sm">
                    <p class="text-xs text-muted-foreground">Позиций в минусе</p>
                    <p class="mt-1 text-2xl font-bold">{{ fmt(summary?.total) }}</p>
                </div>
                <div class="rounded-2xl border bg-card p-4 shadow-sm">
                    <p class="text-xs text-muted-foreground">Укомплектовать с ячеек</p>
                    <p class="mt-1 text-2xl font-bold text-emerald-600 dark:text-emerald-400">
                        {{ fmt(summary?.full) }}
                    </p>
                </div>
                <div class="rounded-2xl border bg-card p-4 shadow-sm">
                    <p class="text-xs text-muted-foreground">Нужно перемещение</p>
                    <p class="mt-1 text-2xl font-bold text-sky-600 dark:text-sky-400">
                        {{ fmt(summary?.transfer) }}
                    </p>
                </div>
                <div class="rounded-2xl border bg-card p-4 shadow-sm">
                    <p class="text-xs text-muted-foreground">Частично (остаток докупить)</p>
                    <p class="mt-1 text-2xl font-bold text-amber-600 dark:text-amber-400">
                        {{ fmt(summary?.partial) }}
                    </p>
                </div>
                <div class="rounded-2xl border bg-card p-4 shadow-sm">
                    <p class="text-xs text-muted-foreground">Нет нигде — закупить</p>
                    <p class="mt-1 text-2xl font-bold text-rose-600 dark:text-rose-400">
                        {{ fmt(summary?.none) }}
                    </p>
                </div>
            </div>

            <form
                class="flex flex-col gap-3 rounded-2xl border bg-card p-4 shadow-sm sm:flex-row sm:items-end sm:p-5"
                @submit.prevent="applyFilters"
            >
                <div class="flex-1">
                    <label class="mb-1.5 block text-sm font-medium">Поиск</label>
                    <div class="relative">
                        <Search :size="16" class="absolute left-3 top-1/2 -translate-y-1/2 text-muted-foreground" />
                        <Input
                            v-model="filterForm.search"
                            type="text"
                            placeholder="Название, код или артикул"
                            class="h-10 rounded-xl pl-9"
                        />
                    </div>
                </div>
                <div class="sm:w-56">
                    <label class="mb-1.5 block text-sm font-medium">Статус</label>
                    <select
                        v-model="filterForm.status"
                        class="h-10 w-full rounded-xl border border-input bg-background px-3 text-sm"
                    >
                        <option value="all">Все</option>
                        <option value="full">Укомплектовать с ячеек</option>
                        <option value="transfer">Нужно перемещение</option>
                        <option value="partial">Частично</option>
                        <option value="none">Нет нигде</option>
                    </select>
                </div>
                <div class="sm:w-56">
                    <label class="mb-1.5 block text-sm font-medium">Сортировка</label>
                    <select
                        v-model="filterForm.sort"
                        class="h-10 w-full rounded-xl border border-input bg-background px-3 text-sm"
                    >
                        <option value="deficit">По убыванию дефицита</option>
                        <option value="deficit_asc">По возрастанию дефицита</option>
                        <option value="name">По названию</option>
                        <option value="available">По доступности (возр.)</option>
                        <option value="own">По ячейкам склада (возр.)</option>
                        <option value="other">По другим складам (убыв.)</option>
                        <option value="missing">По объёму докупки</option>
                    </select>
                </div>
                <Button type="submit" class="h-10 rounded-xl">
                    Применить
                </Button>
            </form>

            <section class="rounded-2xl border bg-card shadow-sm">
                <div class="overflow-x-auto">
                    <table class="w-full min-w-[1100px] text-sm">
                        <thead>
                            <tr class="border-b text-left text-xs text-muted-foreground">
                                <th class="px-4 py-2.5 font-medium sm:px-5">Товар</th>
                                <th class="px-4 py-2.5 font-medium">Баланс склада</th>
                                <th class="px-4 py-2.5 font-medium">Дефицит</th>
                                <th class="px-4 py-2.5 font-medium">Ячейки склада</th>
                                <th class="px-4 py-2.5 font-medium">Другие склады</th>
                                <th class="px-4 py-2.5 font-medium">Рекомендация</th>
                            </tr>
                        </thead>
                        <tbody>
                            <template v-for="item in items?.data ?? []" :key="item.id">
                            <tr class="border-b">
                                <td class="px-4 py-2.5 sm:px-5">
                                    <Link
                                        :href="`/admin/products/${item.id}`"
                                        class="font-medium text-primary hover:underline"
                                    >
                                        {{ item.name }}
                                    </Link>
                                    <p class="text-xs text-muted-foreground">
                                        {{ item.code || item.article || `#${item.id}` }}
                                    </p>
                                </td>
                                <td class="px-4 py-2.5">
                                    <span
                                        class="font-semibold"
                                        :class="
                                            item.balance < 0
                                                ? 'text-rose-600 dark:text-rose-400'
                                                : ''
                                        "
                                    >
                                        {{ fmt(item.balance) }} {{ item.unit }}
                                    </span>
                                </td>
                                <td class="px-4 py-2.5 font-semibold text-rose-600 dark:text-rose-400">
                                    {{ fmt(item.deficit) }} {{ item.unit }}
                                </td>
                                <td class="px-4 py-2.5 text-xs text-muted-foreground">
                                    <template v-if="item.cells.length">
                                        {{ cellsLabel(item, false) }}
                                    </template>
                                    <span v-else>—</span>
                                </td>
                                <td class="px-4 py-2.5 text-xs text-muted-foreground">
                                    <template v-if="item.other_cells.length">
                                        <span class="font-medium text-foreground">
                                            {{ fmt(item.other_available) }} {{ item.unit }}
                                        </span>
                                        <br />{{ cellsLabel(item, true) }}
                                    </template>
                                    <span v-else>—</span>
                                </td>
                                <td class="px-4 py-2.5">
                                    <div class="flex flex-col gap-2">
                                        <div class="flex flex-wrap items-center gap-1.5">
                                        <span
                                            v-if="item.missing_qty <= 0 && item.transfer_qty <= 0"
                                            class="inline-flex w-fit items-center gap-1 rounded-full bg-emerald-500/10 px-2.5 py-1 text-xs font-medium text-emerald-700 dark:text-emerald-400"
                                        >
                                            <PackageSearch :size="13" />
                                            Укомплектовать {{ fmt(item.pickable_qty) }}
                                        </span>
                                        <span
                                            v-else-if="item.missing_qty <= 0"
                                            class="inline-flex w-fit items-center gap-1 rounded-full bg-sky-500/10 px-2.5 py-1 text-xs font-medium text-sky-700 dark:text-sky-400"
                                        >
                                            <template v-if="item.pickable_qty > 0">
                                                Укомплектовать {{ fmt(item.pickable_qty) }} +
                                            </template>
                                            переместить {{ fmt(item.transfer_qty) }}
                                        </span>
                                        <span
                                            v-else-if="item.pickable_qty + item.transfer_qty > 0"
                                            class="inline-flex w-fit items-center gap-1 rounded-full bg-amber-500/10 px-2.5 py-1 text-xs font-medium text-amber-700 dark:text-amber-400"
                                        >
                                            <template v-if="item.pickable_qty > 0">
                                                Укомплектовать {{ fmt(item.pickable_qty) }}
                                            </template>
                                            <template v-if="item.transfer_qty > 0">
                                                <template v-if="item.pickable_qty > 0"> + </template>переместить
                                                {{ fmt(item.transfer_qty) }}
                                            </template>
                                            <template v-if="item.pickable_qty > 0 || item.transfer_qty > 0">
                                                +
                                            </template>
                                            докупить {{ fmt(item.missing_qty) }}
                                        </span>
                                        <span
                                            v-else
                                            class="inline-flex w-fit items-center gap-1 rounded-full bg-rose-500/10 px-2.5 py-1 text-xs font-medium text-rose-700 dark:text-rose-400"
                                        >
                                            Закупить {{ fmt(item.deficit) }} {{ item.unit }}
                                        </span>
                                        <Button
                                            v-if="item.other_cells.length"
                                            variant="outline"
                                            size="sm"
                                            class="h-7 rounded-lg px-2.5 text-xs"
                                            @click="toggleTransfer(item)"
                                        >
                                            <ArrowRightLeft :size="13" class="mr-1" />
                                            {{ transferOpenId === item.id ? 'Скрыть' : 'Переместить' }}
                                        </Button>
                                        </div>
                                    </div>
                                </td>
                            </tr>
                            <tr v-if="transferOpenId === item.id" class="border-b bg-muted/30">
                                <td colspan="6" class="px-4 py-3 sm:px-5">
                                    <form
                                        class="flex flex-wrap items-end gap-3"
                                        @submit.prevent="submitTransfer(item)"
                                    >
                                        <div>
                                            <label class="mb-1 block text-xs font-medium text-muted-foreground">
                                                Откуда (другой склад)
                                            </label>
                                            <select
                                                v-model="transferForm.from_location_id"
                                                class="h-9 rounded-lg border border-input bg-background px-2 text-sm"
                                                @change="transferForm.quantity = String(Math.min(item.transfer_qty, selectedFromCell(item)?.quantity ?? item.transfer_qty))"
                                            >
                                                <option
                                                    v-for="cell in item.other_cells"
                                                    :key="cell.id"
                                                    :value="String(cell.id)"
                                                >
                                                    {{ cell.warehouse }}: {{ cell.code }} — {{ fmt(cell.quantity) }} {{ item.unit }}
                                                </option>
                                            </select>
                                        </div>
                                        <div>
                                            <label class="mb-1 block text-xs font-medium text-muted-foreground">
                                                Куда ({{ warehouse?.name ?? 'склад' }})
                                            </label>
                                            <select
                                                v-model="transferForm.to_location_id"
                                                class="h-9 rounded-lg border border-input bg-background px-2 text-sm"
                                            >
                                                <option
                                                    v-for="loc in warehouse_locations ?? []"
                                                    :key="loc.id"
                                                    :value="String(loc.id)"
                                                >
                                                    {{ loc.code }}
                                                </option>
                                            </select>
                                        </div>
                                        <div>
                                            <label class="mb-1 block text-xs font-medium text-muted-foreground">
                                                Количество
                                            </label>
                                            <Input
                                                v-model="transferForm.quantity"
                                                type="number"
                                                min="0"
                                                step="any"
                                                class="h-9 w-32 rounded-lg"
                                            />
                                        </div>
                                        <div class="min-w-52 flex-1">
                                            <label class="mb-1 block text-xs font-medium text-muted-foreground">
                                                Комментарий
                                            </label>
                                            <Input
                                                v-model="transferForm.comment"
                                                type="text"
                                                class="h-9 rounded-lg"
                                            />
                                        </div>
                                        <Button
                                            type="submit"
                                            size="sm"
                                            class="h-9 rounded-lg"
                                            :disabled="transferLoading"
                                        >
                                            <Loader2 v-if="transferLoading" :size="14" class="mr-1 animate-spin" />
                                            Переместить
                                        </Button>
                                    </form>
                                </td>
                            </tr>
                            </template>
                            <tr v-if="items && !items.data.length">
                                <td colspan="6" class="px-4 py-8 text-center text-muted-foreground sm:px-5">
                                    Отрицательных складских остатков нет
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>

                <div v-if="items" class="flex items-center justify-between gap-4 border-t px-4 py-3 sm:px-5">
                    <p class="text-xs text-muted-foreground">
                        Показано {{ items.from ?? 0 }}–{{ items.to ?? 0 }} из {{ fmt(items.total) }}
                    </p>
                    <Pagination
                        :links="items.links"
                        :total="items.total"
                        :from="items.from"
                        :to="items.to"
                    />
                </div>
            </section>
        </template>
    </div>
</template>
