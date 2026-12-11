<script setup lang="ts">
import { Head, Link, router } from '@inertiajs/vue3';
import { ArrowLeft, ChevronDown, Package, Search } from '@lucide/vue';
import { computed, ref, watch } from 'vue';

import AdminLayout from '@/layouts/AdminLayout.vue';
import Pagination from '@/components/admin/Pagination.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';

defineOptions({ layout: AdminLayout });

interface SaleSegment {
    id: number;
    length_mm: number;
    location: string | null;
}

interface PickCell {
    id: number;
    code: string;
    quantity: number;
    warehouse_id?: number;
    warehouse?: string | null;
    is_sale_warehouse?: boolean;
}

interface SaleItem {
    name: string | null;
    ref?: string | null;
    product_id?: number | null;
    quantity: number | null;
    result: 'deducted' | 'unmatched' | 'length_mode' | 'consumed';
    segment_id?: number | null;
    segments?: SaleSegment[];
    pick_cells?: PickCell[];
    picked_qty?: number;
}

interface SaleDocStats {
    deducted?: number;
    unmatched?: number;
    length_mode?: number;
    items?: SaleItem[];
}

interface SaleDoc {
    id: number;
    doc_type: string;
    onec_guid: string;
    doc_number: string | null;
    doc_date: string | null;
    items_count: number;
    stats: SaleDocStats | null;
    unpicked?: number;
    processed_at: string | null;
    reverted_at: string | null;
}

interface SiteOrder {
    onec_guid: string;
    order_number: string;
    onec_doc_number: string | null;
}

interface OrderGroup {
    order_guid: string | null;
    docs_count: number;
    last_doc_date: string | null;
    site_order: SiteOrder | null;
    onec_number: string | null;
    docs_truncated: boolean;
    docs: SaleDoc[];
}

interface PaginationData {
    links: Array<{ url: string | null; label: string; active: boolean }>;
    total: number;
    current_page: number;
    last_page: number;
}

const props = defineProps<{
    groups: OrderGroup[];
    pagination: PaginationData;
    search?: string;
    pending?: boolean;
    pick?: boolean;
}>();

const searchQuery = ref(props.search ?? '');
const pendingOnly = ref(props.pending ?? false);
const pickOnly = ref(props.pick ?? false);

function applySearch(): void {
    router.get('/admin/onec/sales', {
        search: searchQuery.value.trim() || undefined,
        pending: pendingOnly.value || undefined,
        pick: pickOnly.value || undefined,
    }, { preserveState: true });
}

const expandedGroups = ref<Record<string, boolean>>({});
const expandedDocs = ref<Record<number, boolean>>({});

// В режиме фильтров раскрываем всё сразу — видно, что требует списания
watch([pendingOnly, pickOnly, () => props.groups], () => {
    if (!pendingOnly.value && !pickOnly.value) {
        return;
    }

    const groups: Record<string, boolean> = {};
    const docs: Record<number, boolean> = {};

    for (const group of props.groups) {
        groups[groupKey(group)] = true;
        for (const doc of group.docs) {
            docs[doc.id] = true;
        }
    }

    expandedGroups.value = groups;
    expandedDocs.value = docs;
}, { immediate: true });

function groupKey(group: OrderGroup): string {
    return group.order_guid ?? '__none__';
}

function toggleGroup(group: OrderGroup): void {
    const key = groupKey(group);
    expandedGroups.value = { ...expandedGroups.value, [key]: !expandedGroups.value[key] };
}

function toggleDoc(id: number): void {
    expandedDocs.value = { ...expandedDocs.value, [id]: !expandedDocs.value[id] };
}

const resultLabels: Record<string, { label: string; class: string }> = {
    deducted: { label: 'Списано', class: 'text-emerald-600 dark:text-emerald-400' },
    consumed: { label: 'Списано (отрезок)', class: 'text-emerald-600 dark:text-emerald-400' },
    unmatched: { label: 'Нет на сайте', class: 'text-amber-600 dark:text-amber-400' },
    length_mode: { label: 'Учёт по длине', class: 'text-sky-600 dark:text-sky-400' },
};

/* ---------- Списание length-позиций с отрезка ---------- */

const consumeOpenKey = ref<string | null>(null);
const consumeLoading = ref(false);
const consumeForm = ref({ segment_id: '', length_mm: '', sold_at: '' });

function consumeKey(docId: number, itemIndex: number): string {
    return `${docId}:${itemIndex}`;
}

function openConsume(docId: number, itemIndex: number, item: SaleItem, docDate: string | null): void {
    const key = consumeKey(docId, itemIndex);

    if (consumeOpenKey.value === key) {
        consumeOpenKey.value = null;

        return;
    }

    const first = item.segments?.[0];
    consumeForm.value = {
        segment_id: first ? String(first.id) : '',
        length_mm: item.quantity ? String(Math.round(item.quantity * 1000)) : '',
        sold_at: docDate ?? '',
    };
    consumeOpenKey.value = key;
}

function submitConsume(docId: number, itemIndex: number): void {
    const segmentId = Number(consumeForm.value.segment_id);
    const lengthMm = Number(consumeForm.value.length_mm);

    if (!segmentId || !Number.isFinite(lengthMm) || lengthMm <= 0) {
        return;
    }

    consumeLoading.value = true;

    router.post(`/admin/onec/sales/${docId}/consume-length`, {
        item_index: itemIndex,
        segment_id: segmentId,
        length_mm: lengthMm,
        sold_at: consumeForm.value.sold_at || null,
    }, {
        preserveScroll: true,
        onFinish: () => {
            consumeLoading.value = false;
        },
    });
}

/* ---------- Комплектация quantity-позиций (списание с ячеек) ---------- */

const pickOpenKey = ref<string | null>(null);
const pickLoading = ref(false);
const pickForm = ref({ location_id: '', quantity: '' });

function pickKey(docId: number, itemIndex: number): string {
    return `pick:${docId}:${itemIndex}`;
}

function itemPicked(item: SaleItem): number {
    return Number(item.picked_qty ?? 0);
}

function itemRemaining(item: SaleItem): number {
    return Math.max(0, Number(item.quantity ?? 0) - itemPicked(item));
}

function openPick(docId: number, itemIndex: number, item: SaleItem): void {
    const key = pickKey(docId, itemIndex);

    if (pickOpenKey.value === key) {
        pickOpenKey.value = null;

        return;
    }

    const first = item.pick_cells?.[0];
    pickForm.value = {
        location_id: first ? String(first.id) : '',
        quantity: String(itemRemaining(item)),
    };
    pickOpenKey.value = key;
}

function submitPick(docId: number, itemIndex: number): void {
    const locationId = Number(pickForm.value.location_id);
    const quantity = Number(pickForm.value.quantity);

    if (!locationId || !Number.isFinite(quantity) || quantity <= 0) {
        return;
    }

    pickLoading.value = true;

    router.post(`/admin/onec/sales/${docId}/pick`, {
        item_index: itemIndex,
        location_id: locationId,
        quantity,
    }, {
        preserveScroll: true,
        onFinish: () => {
            pickLoading.value = false;
        },
    });
}

function markPicked(docId: number, itemIndex: number): void {
    pickLoading.value = true;

    router.post(`/admin/onec/sales/${docId}/mark-picked`, {
        item_index: itemIndex,
    }, {
        preserveScroll: true,
        onFinish: () => {
            pickLoading.value = false;
        },
    });
}

const numberFormat = new Intl.NumberFormat('ru-RU');

function fmt(value: number | string | null | undefined): string {
    if (value === null || value === undefined || value === '') {
        return '—';
    }
    return typeof value === 'number' ? numberFormat.format(value) : String(value);
}

function formatDate(value: string | null): string {
    if (!value) {
        return '—';
    }
    const d = new Date(value.length === 10 ? `${value}T00:00:00` : value);
    return Number.isNaN(d.getTime()) ? value : d.toLocaleDateString('ru-RU');
}

const groups = computed(() => props.groups);
const totalDocs = computed(() => groups.value.reduce((sum, g) => sum + g.docs_count, 0));
</script>

<template>
    <Head title="Продажи 1С" />

    <div class="space-y-6 pb-4">
        <header class="flex items-center gap-4">
            <Link href="/admin/onec">
                <Button variant="ghost" size="icon" aria-label="Назад">
                    <ArrowLeft :size="20" />
                </Button>
            </Link>
            <div
                class="flex size-12 shrink-0 items-center justify-center rounded-2xl bg-primary text-primary-foreground shadow-sm"
            >
                <Package :size="24" />
            </div>
            <div>
                <h1 class="text-2xl font-bold tracking-tight sm:text-3xl">Продажи из 1С</h1>
                <p class="mt-1 text-sm text-muted-foreground">
                    Журнал реализаций и выпусков, списанных с остатков сайта
                </p>
            </div>
        </header>

        <form
            class="flex flex-col gap-3 rounded-2xl border bg-card p-4 shadow-sm sm:flex-row sm:items-end sm:p-5"
            @submit.prevent="applySearch"
        >
            <div class="flex-1">
                <label class="mb-1.5 block text-sm font-medium">Поиск</label>
                <div class="relative">
                    <Search :size="16" class="absolute left-3 top-1/2 -translate-y-1/2 text-muted-foreground" />
                    <Input
                        v-model="searchQuery"
                        type="text"
                        placeholder="Номер заказа, документа 1С, GUID, товар или код"
                        class="h-10 rounded-xl pl-9"
                    />
                </div>
            </div>
            <label class="flex h-10 cursor-pointer items-center gap-2 rounded-xl border px-3 text-sm">
                <input
                    v-model="pendingOnly"
                    type="checkbox"
                    class="h-4 w-4 rounded border-input"
                    @change="applySearch"
                />
                Ожидают списания по длине
            </label>
            <label class="flex h-10 cursor-pointer items-center gap-2 rounded-xl border px-3 text-sm">
                <input
                    v-model="pickOnly"
                    type="checkbox"
                    class="h-4 w-4 rounded border-input"
                    @change="applySearch"
                />
                Ожидают комплектации
            </label>
            <Button type="submit" class="h-10 rounded-xl">
                Найти
            </Button>
            <Button
                v-if="search || pendingOnly || pickOnly"
                type="button"
                variant="outline"
                class="h-10 rounded-xl"
                @click="searchQuery = ''; pendingOnly = false; pickOnly = false; applySearch()"
            >
                Сбросить
            </Button>
        </form>

        <section class="rounded-2xl border bg-card shadow-sm">
            <div class="overflow-x-auto">
                <table class="w-full min-w-[720px] text-sm">
                    <thead>
                        <tr class="border-b text-left text-xs text-muted-foreground">
                            <th class="px-4 py-2.5 font-medium sm:px-5">Заказ 1С</th>
                            <th class="px-4 py-2.5 font-medium">Документов</th>
                            <th class="px-4 py-2.5 font-medium">Последний документ</th>
                        </tr>
                    </thead>
                    <tbody>
                        <template v-for="group in groups" :key="groupKey(group)">
                            <tr
                                class="cursor-pointer border-b transition-colors hover:bg-muted/40"
                                @click="toggleGroup(group)"
                            >
                                <td class="px-4 py-2.5 pr-4 font-medium sm:px-5">
                                    <span class="inline-flex items-center gap-1.5">
                                        <ChevronDown
                                            :size="16"
                                            class="text-muted-foreground transition-transform"
                                            :class="{ '-rotate-90': !expandedGroups[groupKey(group)] }"
                                        />
                                        <template v-if="group.site_order">
                                            <Link
                                                :href="`/admin/orders/${group.site_order.order_number}`"
                                                class="text-primary hover:underline"
                                                @click.stop
                                            >
                                                {{ group.site_order.order_number }}
                                            </Link>
                                            <span
                                                v-if="group.site_order.onec_doc_number"
                                                class="text-xs text-muted-foreground"
                                            >
                                                (1С № {{ group.site_order.onec_doc_number }})
                                            </span>
                                        </template>
                                        <template v-else-if="group.onec_number">
                                            1С № {{ group.onec_number }}
                                        </template>
                                        <template v-else>
                                            <span class="text-muted-foreground">Без заказа</span>
                                        </template>
                                    </span>
                                </td>
                                <td class="px-4 py-2.5 pr-4">{{ fmt(group.docs_count) }}</td>
                                <td class="px-4 py-2.5 pr-4 text-muted-foreground">
                                    {{ formatDate(group.last_doc_date) }}
                                </td>
                            </tr>
                            <tr v-if="expandedGroups[groupKey(group)]" class="border-b bg-muted/30">
                                <td colspan="3" class="px-4 py-3 sm:px-8">
                                    <table class="w-full text-sm">
                                        <thead>
                                            <tr class="text-left text-xs text-muted-foreground">
                                                <th class="py-1.5 pr-4 font-medium">Документ</th>
                                                <th class="py-1.5 pr-4 font-medium">Дата</th>
                                                <th class="py-1.5 pr-4 font-medium">Строк</th>
                                                <th class="py-1.5 pr-4 font-medium">Списано</th>
                                                <th class="py-1.5 pr-4 font-medium">Не найдено</th>
                                                <th class="py-1.5 pr-4 font-medium">По длине</th>
                                                <th class="py-1.5 pr-4 font-medium">Комплект.</th>
                                                <th class="py-1.5 font-medium">Обработан</th>
                                            </tr>
                                        </thead>
                                        <tbody>
                                            <template v-for="doc in group.docs" :key="doc.id">
                                                <tr
                                                    class="cursor-pointer border-b border-border/50 transition-colors last:border-0 hover:bg-muted/40"
                                                    @click="toggleDoc(doc.id)"
                                                >
                                                    <td class="py-1.5 pr-4 font-medium">
                                                        {{ doc.doc_number ? `№ ${doc.doc_number}` : doc.onec_guid.slice(0, 8) }}
                                                        <span
                                                            v-if="doc.doc_type === 'production'"
                                                            class="ml-1 rounded-full bg-sky-500/10 px-2 py-0.5 text-xs font-medium text-sky-600 dark:text-sky-400"
                                                        >
                                                            выпуск
                                                        </span>
                                                        <span
                                                            v-if="doc.reverted_at"
                                                            class="ml-1 rounded-full bg-rose-500/10 px-2 py-0.5 text-xs font-medium text-rose-600 dark:text-rose-400"
                                                        >
                                                            отменён
                                                        </span>
                                                    </td>
                                                    <td class="py-1.5 pr-4 text-muted-foreground">
                                                        {{ formatDate(doc.doc_date) }}
                                                    </td>
                                                    <td class="py-1.5 pr-4">{{ fmt(doc.items_count) }}</td>
                                                    <td class="py-1.5 pr-4 text-emerald-600 dark:text-emerald-400">
                                                        {{ fmt(doc.stats?.deducted ?? 0) }}
                                                    </td>
                                                    <td class="py-1.5 pr-4 text-amber-600 dark:text-amber-400">
                                                        {{ fmt(doc.stats?.unmatched ?? 0) }}
                                                    </td>
                                                    <td class="py-1.5 pr-4">
                                                        <span
                                                            v-if="(doc.stats?.length_mode ?? 0) > 0"
                                                            class="rounded-full bg-sky-500/10 px-2 py-0.5 text-xs font-medium text-sky-600 dark:text-sky-400"
                                                        >{{ fmt(doc.stats?.length_mode ?? 0) }}</span>
                                                        <span v-else class="text-muted-foreground">—</span>
                                                    </td>
                                                    <td class="py-1.5 pr-4">
                                                        <span
                                                            v-if="(doc.unpicked ?? 0) > 0"
                                                            class="rounded-full bg-amber-500/10 px-2 py-0.5 text-xs font-medium text-amber-600 dark:text-amber-400"
                                                        >{{ fmt(doc.unpicked ?? 0) }}</span>
                                                        <span v-else class="text-muted-foreground">—</span>
                                                    </td>
                                                    <td class="py-1.5 text-xs text-muted-foreground">
                                                        {{ formatDate(doc.processed_at) }}
                                                    </td>
                                                </tr>
                                                <tr v-if="expandedDocs[doc.id]" class="border-b border-border/50 bg-muted/20">
                                                    <td colspan="8" class="px-4 py-2">
                                                        <table class="w-full text-sm">
                                                            <tbody>
                                                                <template
                                                                    v-for="(item, i) in doc.stats?.items ?? []"
                                                                    :key="i"
                                                                >
                                                                    <tr class="border-b border-border/40">
                                                                        <td class="py-1 pr-4">
                                                                            {{ item.name ?? `1С: ${item.ref ?? '—'}` }}
                                                                        </td>
                                                                        <td class="py-1 pr-4 text-right font-medium">
                                                                            {{ fmt(item.quantity) }}
                                                                        </td>
                                                                        <td class="py-1 text-right text-xs">
                                                                            <span :class="resultLabels[item.result]?.class">
                                                                                {{ resultLabels[item.result]?.label ?? item.result }}
                                                                            </span>
                                                                            <Button
                                                                                v-if="item.result === 'length_mode'"
                                                                                type="button"
                                                                                size="sm"
                                                                                variant="outline"
                                                                                class="ml-2 h-6 px-2 text-xs"
                                                                                @click="openConsume(doc.id, i, item, doc.doc_date)"
                                                                            >
                                                                                {{ consumeOpenKey === consumeKey(doc.id, i) ? 'Скрыть' : 'Списать' }}
                                                                            </Button>
                                                                            <Button
                                                                                v-if="item.result === 'deducted' && itemRemaining(item) > 0"
                                                                                type="button"
                                                                                size="sm"
                                                                                variant="outline"
                                                                                class="ml-2 h-6 px-2 text-xs"
                                                                                @click="openPick(doc.id, i, item)"
                                                                            >
                                                                                {{ pickOpenKey === pickKey(doc.id, i) ? 'Скрыть' : 'Укомплектовать' }}
                                                                            </Button>
                                                                            <Button
                                                                                v-if="item.result === 'deducted' && itemRemaining(item) > 0"
                                                                                type="button"
                                                                                size="sm"
                                                                                variant="ghost"
                                                                                class="ml-1 h-6 px-2 text-xs text-muted-foreground"
                                                                                title="Товар уже списан отдельно и отдан клиенту — не списывать с ячеек"
                                                                                :disabled="pickLoading"
                                                                                @click="markPicked(doc.id, i)"
                                                                            >
                                                                                Уже укомплектовано
                                                                            </Button>
                                                                            <span
                                                                                v-if="item.result === 'deducted' && itemPicked(item) > 0"
                                                                                class="ml-2 text-[11px] text-muted-foreground"
                                                                            >
                                                                                Укомпл.: {{ fmt(itemPicked(item)) }} / {{ fmt(item.quantity) }}
                                                                            </span>
                                                                        </td>
                                                                    </tr>
                                                                    <tr
                                                                        v-if="item.result === 'length_mode' && consumeOpenKey === consumeKey(doc.id, i)"
                                                                        class="border-b border-border/40"
                                                                    >
                                                                        <td colspan="3" class="py-1.5 pl-2">
                                                                            <div class="flex flex-wrap items-end gap-2 rounded-md border border-sky-200 bg-sky-50/60 px-2 py-2 dark:border-sky-900/50 dark:bg-sky-950/30">
                                                                                <label class="flex flex-col gap-0.5 text-[11px] text-muted-foreground">
                                                                                    Отрезок
                                                                                    <select
                                                                                        v-model="consumeForm.segment_id"
                                                                                        class="h-7 min-w-52 rounded-md border border-input bg-background px-1.5 text-xs"
                                                                                    >
                                                                                        <option value="" disabled>— выберите —</option>
                                                                                        <option
                                                                                            v-for="segment in item.segments ?? []"
                                                                                            :key="segment.id"
                                                                                            :value="String(segment.id)"
                                                                                        >
                                                                                            {{ fmt(segment.length_mm / 1000) }} м{{ segment.location ? ` · ${segment.location}` : '' }}
                                                                                        </option>
                                                                                    </select>
                                                                                </label>
                                                                                <label class="flex flex-col gap-0.5 text-[11px] text-muted-foreground">
                                                                                    Дата продажи
                                                                                    <Input
                                                                                        v-model="consumeForm.sold_at"
                                                                                        type="date"
                                                                                        class="h-7 w-36 text-xs"
                                                                                    />
                                                                                </label>
                                                                                <label class="flex flex-col gap-0.5 text-[11px] text-muted-foreground">
                                                                                    Длина, мм
                                                                                    <Input
                                                                                        v-model="consumeForm.length_mm"
                                                                                        type="number"
                                                                                        min="0"
                                                                                        step="1"
                                                                                        class="h-7 w-28 text-xs"
                                                                                    />
                                                                                </label>
                                                                                <Button
                                                                                    type="button"
                                                                                    size="sm"
                                                                                    :disabled="consumeLoading || !consumeForm.segment_id || !consumeForm.length_mm"
                                                                                    @click="submitConsume(doc.id, i)"
                                                                                >
                                                                                    Списать
                                                                                </Button>
                                                                                <span
                                                                                    v-if="(item.segments ?? []).length === 0"
                                                                                    class="text-[11px] text-amber-600 dark:text-amber-400"
                                                                                >Нет доступных отрезков — примите поступление</span>
                                                                            </div>
                                                                        </td>
                                                                    </tr>
                                                                    <tr
                                                                        v-if="item.result === 'deducted' && pickOpenKey === pickKey(doc.id, i)"
                                                                        class="border-b border-border/40"
                                                                    >
                                                                        <td colspan="3" class="py-1.5 pl-2">
                                                                            <div class="flex flex-wrap items-end gap-2 rounded-md border border-emerald-200 bg-emerald-50/60 px-2 py-2 dark:border-emerald-900/50 dark:bg-emerald-950/30">
                                                                                <label class="flex flex-col gap-0.5 text-[11px] text-muted-foreground">
                                                                                    Ячейка
                                                                                    <select
                                                                                        v-model="pickForm.location_id"
                                                                                        class="h-7 min-w-40 rounded-md border border-input bg-background px-1.5 text-xs"
                                                                                    >
                                                                                        <option value="" disabled>— выберите —</option>
                                                                                        <option
                                                                                            v-for="cell in item.pick_cells ?? []"
                                                                                            :key="cell.id"
                                                                                            :value="String(cell.id)"
                                                                                        >
                                                                                            {{ cell.code }}<template v-if="cell.warehouse"> ({{ cell.warehouse }})</template> — {{ fmt(cell.quantity) }}
                                                                                        </option>
                                                                                    </select>
                                                                                </label>
                                                                                <label class="flex flex-col gap-0.5 text-[11px] text-muted-foreground">
                                                                                    Количество
                                                                                    <Input
                                                                                        v-model="pickForm.quantity"
                                                                                        type="number"
                                                                                        min="0"
                                                                                        step="any"
                                                                                        class="h-7 w-28 text-xs"
                                                                                    />
                                                                                </label>
                                                                                <Button
                                                                                    type="button"
                                                                                    size="sm"
                                                                                    :disabled="pickLoading || !pickForm.location_id || !pickForm.quantity"
                                                                                    @click="submitPick(doc.id, i)"
                                                                                >
                                                                                    Списать с ячейки
                                                                                </Button>
                                                                                <span
                                                                                    v-if="(item.pick_cells ?? []).length === 0"
                                                                                    class="text-[11px] text-amber-600 dark:text-amber-400"
                                                                                >Нет товара на ячейках складов</span>
                                                                            </div>
                                                                        </td>
                                                                    </tr>
                                                                </template>
                                                                <tr v-if="!(doc.stats?.items ?? []).length">
                                                                    <td colspan="3" class="py-1.5 text-muted-foreground">
                                                                        Состав документа не сохранён (импортирован до обновления)
                                                                    </td>
                                                                </tr>
                                                            </tbody>
                                                        </table>
                                                    </td>
                                                </tr>
                                            </template>
                                            <tr v-if="group.docs_truncated">
                                                <td colspan="7" class="py-1.5 text-xs text-muted-foreground">
                                                    Показаны последние 100 документов группы
                                                </td>
                                            </tr>
                                        </tbody>
                                    </table>
                                </td>
                            </tr>
                        </template>
                        <tr v-if="groups.length === 0">
                            <td colspan="3" class="px-4 py-8 text-center text-muted-foreground sm:px-5">
                                {{ search ? 'По запросу ничего не найдено' : 'Продаж пока не импортировано' }}
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>

            <div class="border-t px-4 py-3 sm:px-5">
                <p class="mb-2 text-xs text-muted-foreground">
                    Групп: {{ fmt(pagination.total) }}, документов на странице: {{ fmt(totalDocs) }}
                </p>
                <Pagination
                    :links="pagination.links"
                    :total="pagination.total"
                    :current-page="pagination.current_page"
                    :last-page="pagination.last_page"
                />
            </div>
        </section>
    </div>
</template>
