<script setup lang="ts">
import { Head, Link, router } from '@inertiajs/vue3';
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
import {
    ArrowDownToLine,
    ArrowUpFromLine,
    CheckCircle2,
    Clock,
    Database,
    Loader2,
    Package,
    RefreshCw,
    ShoppingCart,
    TriangleAlert,
    XCircle,
} from '@lucide/vue';

import AdminLayout from '@/layouts/AdminLayout.vue';
import { Button } from '@/components/ui/button';

defineOptions({ layout: AdminLayout });

/* ---------- Типы ---------- */

interface OneCConfig {
    enabled: boolean;
    base_url: string;
    nomenclature_entity: string | null;
    prices_entity: string | null;
    order_entity: string | null;
    sales_entity: string | null;
    counterparty_name: string | null;
    counterparty_ref: string | null;
    order_stock_location_id: string | number | null;
    export_enabled: boolean;
}

interface PageStats {
    products_total: number;
    products_linked: number;
    orders_pending: number;
}

interface ProgressInfo {
    stage?: string;
    loaded?: number;
    processed?: number;
    total?: number;
    stats?: Record<string, number>;
    updated_at?: string | null;
}

interface RunStats {
    [key: string]: number | string | null;
}

interface OneCRunItem {
    id: number;
    type: 'import' | 'export' | 'sales';
    type_label: string;
    status: 'queued' | 'running' | 'success' | 'failed';
    params: Record<string, boolean | string> | null;
    stats: RunStats | null;
    error: string | null;
    created_at: string | null;
    started_at: string | null;
    finished_at: string | null;
}

/* ---------- Пропсы ---------- */

const props = defineProps<{
    config: OneCConfig;
    stats: PageStats;
    runs: OneCRunItem[];
    progress: Record<'import' | 'export' | 'sales', ProgressInfo | null>;
    lastStats: Record<'import' | 'export' | 'sales', RunStats | null>;
}>();

/* ---------- Состояние ---------- */

const runs = ref<OneCRunItem[]>(props.runs);
const progress = ref<Record<'import' | 'export' | 'sales', ProgressInfo | null>>(props.progress);
const pageStats = ref<PageStats>(props.stats);
const lastStats = ref<Record<'import' | 'export' | 'sales', RunStats | null>>(props.lastStats);

const form = ref({
    create_new: true,
    sync_names: false,
    dry_run: false,
});

const salesForm = ref({
    since: '',
    dry_run: false,
});

const submitting = ref<'import' | 'export' | 'sales' | null>(null);
let pollTimer: ReturnType<typeof setInterval> | null = null;

/* ---------- Вычисляемое ---------- */

const runningRun = computed(() =>
    runs.value.find((r) => r.status === 'queued' || r.status === 'running') ?? null
);

const runningType = computed<'import' | 'export' | 'sales' | null>(() =>
    runningRun.value?.type ?? null
);

const isRunning = computed(() => runningRun.value !== null);

const activeProgress = computed<ProgressInfo | null>(() =>
    runningType.value ? progress.value[runningType.value] : null
);

const progressPercent = computed(() => {
    const p = activeProgress.value;
    if (!p || !p.total || p.total <= 0) {
        return null;
    }
    const done = p.processed ?? p.loaded ?? 0;
    return Math.min(100, Math.round((done / p.total) * 100));
});

/* ---------- Подписи ---------- */

const statusStyles: Record<string, { label: string; class: string }> = {
    queued: { label: 'В очереди', class: 'bg-amber-500/10 text-amber-600 dark:text-amber-400' },
    running: { label: 'Выполняется', class: 'bg-sky-500/10 text-sky-600 dark:text-sky-400' },
    success: { label: 'Успешно', class: 'bg-emerald-500/10 text-emerald-600 dark:text-emerald-400' },
    failed: { label: 'Ошибка', class: 'bg-rose-500/10 text-rose-600 dark:text-rose-400' },
};

const numberFormat = new Intl.NumberFormat('ru-RU');

/* Русские подписи для ключей статистики обмена */
const statLabels: Record<string, string> = {
    matched_ref: 'Совпало по коду 1С',
    matched_code: 'Совпало по коду',
    matched_article: 'Совпало по артикулу',
    unmatched: 'Не найдено в каталоге сайта',
    created: 'Создано новых товаров',
    skipped_rvd: 'Пропущено РВД',
    skipped_no_code: 'Пропущено без кода',
    prices_updated: 'Обновлено цен',
    ref_keys_set: 'Проставлено кодов 1С',
    names_updated: 'Обновлено названий',
    skipped_empty: 'Пропущено пустых',
    skipped_inactive: 'Пропущено папок/помеченных',
    exported: 'Выгружено заказов',
    failed: 'Ошибок',
    total: 'Всего заказов',
    exported_orders: 'Выгруженные заказы',
    failed_orders: 'Заказы с ошибкой',
    docs_new: 'Новых документов продаж',
    docs_processed: 'Обработано документов',
    docs_skipped_processed: 'Уже обработано ранее',
    docs_skipped_unposted: 'Пропущено непроведённых',
    docs_skipped_deleted: 'Пропущено помеченных',
    docs_reverted: 'Отменено документов (сторно)',
    docs_reposted: 'Повторно проведено',
    lines_restored: 'Возвращено позиций',
    lines_total: 'Строк товаров в документах',
    lines_deducted: 'Списано позиций на сайте',
    lines_unmatched: 'Не найдено на сайте',
    lines_length_mode: 'Пропущено (учёт по длине)',
    lines_picked: 'Автокомплект с ячеек',
};

function statLabel(key: string): string {
    return statLabels[key] ?? key;
}

/* Русские подписи для параметров запуска */
const paramLabels: Record<string, string> = {
    create_new: 'новые товары',
    sync_names: 'синхр. названий',
    dry_run: 'dry-run',
    since: 'с даты',
};

function paramLabel(key: string): string {
    return paramLabels[key] ?? key.replace(/_/g, ' ');
}

function fmt(value: number | string | null | undefined): string {
    if (value === null || value === undefined || value === '') {
        return '—';
    }
    if (typeof value === 'number') {
        return numberFormat.format(value);
    }
    return String(value);
}

function stageLabel(stage: string | undefined): string {
    switch (stage) {
        case 'nomenclature':
            return 'Выгрузка номенклатуры';
        case 'prices':
            return 'Выгрузка цен';
        case 'matching':
            return 'Сопоставление с товарами сайта';
        case 'docs':
            return 'Выгрузка документов продаж';
        case 'items':
            return 'Загрузка строк продаж из 1С';
        case 'processing':
            return 'Списание остатков по документам';
        case 'export':
            return 'Выгрузка заказов';
        case 'done':
            return 'Завершено';
        default:
            return stage ?? 'Запуск';
    }
}

function statusLabel(status: string): { label: string; class: string } {
    return statusStyles[status] ?? { label: status, class: 'bg-muted text-muted-foreground' };
}

function formatDate(value: string | null): string {
    if (!value) {
        return '—';
    }
    const d = new Date(value);
    return Number.isNaN(d.getTime()) ? value : d.toLocaleString('ru-RU');
}

/* ---------- Действия ---------- */

function runImport(): void {
    submitting.value = 'import';
    router.post('/admin/onec/import', form.value, {
        preserveScroll: true,
        onFinish: () => {
            submitting.value = null;
            startPolling();
        },
    });
}

function runExport(): void {
    submitting.value = 'export';
    router.post('/admin/onec/export', {}, {
        preserveScroll: true,
        onFinish: () => {
            submitting.value = null;
            startPolling();
        },
    });
}

function runSalesImport(): void {
    submitting.value = 'sales';
    router.post('/admin/onec/sales-import', salesForm.value, {
        preserveScroll: true,
        onFinish: () => {
            submitting.value = null;
            startPolling();
        },
    });
}

/* ---------- Поллинг статуса ---------- */

async function poll(): Promise<void> {
    try {
        const response = await fetch('/admin/onec/status', {
            headers: { Accept: 'application/json' },
        });

        if (!response.ok) {
            return;
        }

        const data = await response.json();

        runs.value = data.runs ?? runs.value;
        progress.value = data.progress ?? progress.value;
        pageStats.value = data.stats ?? pageStats.value;

        if (!runs.value.some((r) => r.status === 'queued' || r.status === 'running')) {
            stopPolling();
        }
    } catch {
        // Временная ошибка сети — следующий тик повторит
    }
}

function startPolling(): void {
    if (pollTimer !== null) {
        return;
    }
    pollTimer = setInterval(poll, 3000);
}

function stopPolling(): void {
    if (pollTimer !== null) {
        clearInterval(pollTimer);
        pollTimer = null;
    }
}

onMounted(() => {
    if (isRunning.value) {
        startPolling();
    }
});

onBeforeUnmount(stopPolling);
</script>

<template>
    <Head title="Обмен с 1С" />

    <div class="space-y-6 pb-4">
        <!-- Заголовок -->
        <header class="flex items-center gap-4">
            <div
                class="flex size-12 shrink-0 items-center justify-center rounded-2xl bg-primary text-primary-foreground shadow-sm"
            >
                <RefreshCw :size="24" />
            </div>
            <div>
                <h1 class="text-2xl font-bold tracking-tight sm:text-3xl">Обмен с 1С</h1>
                <p class="mt-1 text-sm text-muted-foreground">
                    Импорт номенклатуры, цен и продаж из 1С, выгрузка заказов
                </p>
                <div class="mt-2 flex gap-2">
                    <Button variant="outline" size="sm" as-child>
                        <Link href="/admin/onec/sales">Журнал продаж</Link>
                    </Button>
                    <Button variant="outline" size="sm" as-child>
                        <Link href="/admin/onec/lookup">Поиск по GUID</Link>
                    </Button>
                </div>
            </div>
        </header>

        <!-- Подключение -->
        <section
            class="flex flex-wrap items-center gap-3 rounded-2xl border bg-card p-4 shadow-sm"
        >
            <span
                class="inline-flex items-center gap-1.5 rounded-full px-3 py-1 text-xs font-medium"
                :class="config.enabled
                    ? 'bg-emerald-500/10 text-emerald-600 dark:text-emerald-400'
                    : 'bg-rose-500/10 text-rose-600 dark:text-rose-400'"
            >
                <CheckCircle2 v-if="config.enabled" :size="14" />
                <XCircle v-else :size="14" />
                {{ config.enabled ? '1С подключена' : '1С не настроена' }}
            </span>

            <span v-if="config.base_url" class="text-sm text-muted-foreground">
                {{ config.base_url }}
            </span>

            <span
                v-if="!config.order_stock_location_id"
                class="inline-flex items-center gap-1.5 rounded-full bg-amber-500/10 px-3 py-1 text-xs font-medium text-amber-600 dark:text-amber-400"
            >
                <TriangleAlert :size="14" />
                Не задана локация списания остатков (ONEC_ORDER_STOCK_LOCATION_ID)
            </span>
        </section>

        <!-- Сводка -->
        <section class="grid gap-4 sm:grid-cols-3" aria-label="Сводка">
            <div class="flex items-center gap-4 rounded-2xl border bg-card p-5 shadow-sm">
                <div class="flex size-11 shrink-0 items-center justify-center rounded-xl bg-sky-500/10 text-sky-600 dark:text-sky-400">
                    <Package :size="22" />
                </div>
                <div>
                    <div class="text-2xl font-bold">{{ fmt(pageStats.products_total) }}</div>
                    <div class="text-sm text-muted-foreground">Товаров на сайте</div>
                </div>
            </div>

            <div class="flex items-center gap-4 rounded-2xl border bg-card p-5 shadow-sm">
                <div class="flex size-11 shrink-0 items-center justify-center rounded-xl bg-emerald-500/10 text-emerald-600 dark:text-emerald-400">
                    <Database :size="22" />
                </div>
                <div>
                    <div class="text-2xl font-bold">{{ fmt(pageStats.products_linked) }}</div>
                    <div class="text-sm text-muted-foreground">Связано с 1С</div>
                </div>
            </div>

            <div class="flex items-center gap-4 rounded-2xl border bg-card p-5 shadow-sm">
                <div class="flex size-11 shrink-0 items-center justify-center rounded-xl bg-violet-500/10 text-violet-600 dark:text-violet-400">
                    <ShoppingCart :size="22" />
                </div>
                <div>
                    <div class="text-2xl font-bold">{{ fmt(pageStats.orders_pending) }}</div>
                    <div class="text-sm text-muted-foreground">Заказов к выгрузке</div>
                </div>
            </div>
        </section>

        <!-- Действия -->
        <section class="grid gap-4 lg:grid-cols-3">
            <!-- Импорт номенклатуры -->
            <div class="rounded-2xl border bg-card p-4 shadow-sm sm:p-5">
                <h2 class="text-base font-semibold">Импорт номенклатуры и цен</h2>
                <p class="mt-1 text-sm text-muted-foreground">
                    Обновляет цены и коды 1С у товаров сайта
                    {{ config.nomenclature_entity ? `(${config.nomenclature_entity})` : '' }}
                </p>

                <div class="mt-4 space-y-2.5">
                    <label class="flex items-center gap-2.5 text-sm">
                        <input
                            v-model="form.create_new"
                            type="checkbox"
                            class="size-4 rounded border-input"
                        />
                        Создавать новые товары (неопубликованные)
                    </label>
                    <label class="flex items-center gap-2.5 text-sm">
                        <input
                            v-model="form.sync_names"
                            type="checkbox"
                            class="size-4 rounded border-input"
                        />
                        Синхронизировать названия/артикулы
                    </label>
                    <label class="flex items-center gap-2.5 text-sm">
                        <input
                            v-model="form.dry_run"
                            type="checkbox"
                            class="size-4 rounded border-input"
                        />
                        Dry-run (без записи)
                    </label>
                </div>

                <Button
                    class="mt-4 w-full"
                    :disabled="!config.enabled || isRunning || submitting === 'import'"
                    @click="runImport"
                >
                    <Loader2 v-if="submitting === 'import' || runningType === 'import'" :size="16" class="mr-2 animate-spin" />
                    <ArrowDownToLine v-else :size="16" class="mr-2" />
                    Импортировать
                </Button>
            </div>

            <!-- Выгрузка заказов -->
            <div class="rounded-2xl border bg-card p-4 shadow-sm sm:p-5">
                <h2 class="text-base font-semibold">Выгрузка заказов</h2>
                <p class="mt-1 text-sm text-muted-foreground">
                    Создаёт документы заказов в 1С
                    {{ config.order_entity ? `(${config.order_entity})` : '' }}
                </p>

                <p
                    v-if="!config.export_enabled"
                    class="mt-3 rounded-xl border border-amber-200 bg-amber-50 px-3 py-2 text-sm text-amber-700 dark:border-amber-900 dark:bg-amber-950/30 dark:text-amber-400"
                >
                    Выгрузка отключена (ONEC_EXPORT_ENABLED=false)
                </p>

                <div class="mt-4 rounded-xl border bg-muted/40 p-3 text-sm text-muted-foreground">
                    К выгрузке: <span class="font-semibold text-foreground">{{ fmt(pageStats.orders_pending) }}</span> заказов
                </div>

                <Button
                    class="mt-4 w-full"
                    variant="secondary"
                    :disabled="!config.enabled || !config.export_enabled || isRunning || submitting === 'export'"
                    @click="runExport"
                >
                    <Loader2 v-if="submitting === 'export' || runningType === 'export'" :size="16" class="mr-2 animate-spin" />
                    <ArrowUpFromLine v-else :size="16" class="mr-2" />
                    Выгрузить заказы
                </Button>
            </div>

            <!-- Импорт продаж из 1С -->
            <div class="rounded-2xl border bg-card p-4 shadow-sm sm:p-5">
                <h2 class="text-base font-semibold">Импорт продаж из 1С</h2>
                <p class="mt-1 text-sm text-muted-foreground">
                    Проводит в остатки сайта документы «Реализация товаров и услуг»,
                    созданные в 1С вне интернет-магазина. Каждый документ
                    обрабатывается один раз — повторный запуск не спишет дважды.
                </p>

                <div class="mt-4 grid gap-3 sm:grid-cols-2">
                    <div>
                        <label class="text-sm font-medium" for="sales-since">
                            Начальная дата (необязательно)
                        </label>
                        <input
                            id="sales-since"
                            v-model="salesForm.since"
                            type="date"
                            class="mt-1.5 w-full rounded-xl border border-input bg-background px-3 py-2.5 text-sm shadow-xs outline-none transition focus-visible:border-ring focus-visible:ring-[3px] focus-visible:ring-ring/30"
                        />
                        <p class="mt-1 text-xs text-muted-foreground">
                            Пусто — с последней обработанной даты (или все документы при первом запуске)
                        </p>
                    </div>
                    <div class="flex items-end">
                        <label class="flex items-center gap-2.5 text-sm">
                            <input
                                v-model="salesForm.dry_run"
                                type="checkbox"
                                class="size-4 rounded border-input"
                            />
                            Dry-run (без списания остатков)
                        </label>
                    </div>
                </div>

                <Button
                    class="mt-4 w-full"
                    :disabled="!config.enabled || isRunning || submitting === 'sales'"
                    @click="runSalesImport"
                >
                    <Loader2 v-if="submitting === 'sales' || runningType === 'sales'" :size="16" class="mr-2 animate-spin" />
                    <ArrowDownToLine v-else :size="16" class="mr-2" />
                    Импортировать продажи
                </Button>
            </div>
        </section>

        <!-- Прогресс -->
        <div
            v-if="runningRun"
            class="rounded-2xl border bg-card p-4 shadow-sm sm:p-5"
        >
            <div class="flex items-center justify-between gap-3">
                <div class="flex items-center gap-2.5">
                    <Loader2 :size="18" class="animate-spin text-primary" />
                    <div>
                        <div class="font-semibold">{{ runningRun.type_label }}</div>
                        <div class="text-sm text-muted-foreground">
                            {{ stageLabel(activeProgress?.stage) }}
                            <template v-if="activeProgress?.processed !== undefined">
                                — {{ fmt(activeProgress.processed) }}{{ activeProgress.total ? ` / ${fmt(activeProgress.total)}` : '' }}
                            </template>
                            <template v-else-if="activeProgress?.loaded !== undefined">
                                — {{ fmt(activeProgress.loaded) }} записей
                            </template>
                        </div>
                    </div>
                </div>
                <span
                    class="rounded-full px-3 py-1 text-xs font-medium"
                    :class="statusLabel(runningRun.status).class"
                >
                    {{ statusLabel(runningRun.status).label }}
                </span>
            </div>

            <div
                v-if="progressPercent !== null"
                class="mt-4 h-2 w-full overflow-hidden rounded-full bg-muted"
            >
                <div
                    class="h-full rounded-full bg-primary transition-all"
                    :style="{ width: `${progressPercent}%` }"
                />
            </div>

            <div
                v-if="activeProgress?.stats && runningRun.type === 'import'"
                class="mt-3 flex flex-wrap gap-x-4 gap-y-1 text-xs text-muted-foreground"
            >
                <span>Совпало: {{ fmt((activeProgress.stats.matched_ref ?? 0) + (activeProgress.stats.matched_code ?? 0) + (activeProgress.stats.matched_article ?? 0)) }}</span>
                <span>Создано: {{ fmt(activeProgress.stats.created) }}</span>
                <span>Цены обновлены: {{ fmt(activeProgress.stats.prices_updated) }}</span>
                <span>Не найдено: {{ fmt(activeProgress.stats.unmatched) }}</span>
            </div>
        </div>

        <!-- Последние результаты -->
        <section
            v-for="type in (['import', 'export', 'sales'] as const)"
            :key="type"
            v-show="lastStats[type] && Object.keys(lastStats[type] ?? {}).length > 0"
            class="rounded-2xl border bg-card p-4 shadow-sm sm:p-5"
        >
            <h2 class="text-base font-semibold">
                Последний результат:
                {{ type === 'import' ? 'импорт номенклатуры' : type === 'export' ? 'выгрузка заказов' : 'импорт продаж' }}
            </h2>
            <div class="mt-3 grid gap-x-6 gap-y-1.5 sm:grid-cols-2 lg:grid-cols-3">
                <div
                    v-for="(v, k) in lastStats[type]"
                    :key="k"
                    class="flex items-baseline justify-between gap-3 text-sm"
                >
                    <span class="text-muted-foreground">{{ statLabel(String(k)) }}</span>
                    <span class="font-medium">{{ fmt(v) }}</span>
                </div>
            </div>
        </section>

        <!-- История запусков -->
        <section class="rounded-2xl border bg-card shadow-sm">
            <div class="flex items-center gap-2 border-b px-4 py-3 sm:px-5">
                <Clock :size="18" class="text-muted-foreground" />
                <h2 class="text-base font-semibold">История запусков</h2>
            </div>

            <div class="overflow-x-auto">
                <table class="w-full min-w-[720px] text-sm">
                    <thead>
                        <tr class="border-b text-left text-xs text-muted-foreground">
                            <th class="px-4 py-2.5 font-medium sm:px-5">Тип</th>
                            <th class="px-4 py-2.5 font-medium">Статус</th>
                            <th class="px-4 py-2.5 font-medium">Параметры</th>
                            <th class="px-4 py-2.5 font-medium">Статистика</th>
                            <th class="px-4 py-2.5 font-medium">Запущен</th>
                            <th class="px-4 py-2.5 font-medium">Завершён</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr
                            v-for="run in runs"
                            :key="run.id"
                            class="border-b last:border-0"
                        >
                            <td class="px-4 py-2.5 pr-4 sm:px-5">{{ run.type_label }}</td>
                            <td class="px-4 py-2.5 pr-4">
                                <span
                                    class="inline-flex rounded-full px-2.5 py-0.5 text-xs font-medium"
                                    :class="statusLabel(run.status).class"
                                >
                                    {{ statusLabel(run.status).label }}
                                </span>
                                <div
                                    v-if="run.error"
                                    class="mt-1 max-w-[220px] truncate text-xs text-rose-500"
                                    :title="run.error"
                                >
                                    {{ run.error }}
                                </div>
                            </td>
                            <td class="px-4 py-2.5 pr-4 text-xs text-muted-foreground">
                                <template v-if="run.params && Object.keys(run.params).length">
                                    <span v-for="(v, k) in run.params" :key="k" class="mr-2">
                                        {{ paramLabel(String(k)) }}={{ v ? 'да' : 'нет' }}
                                    </span>
                                </template>
                                <template v-else>—</template>
                            </td>
                            <td class="px-4 py-2.5 pr-4 text-xs text-muted-foreground">
                                <template v-if="run.stats">
                                    <div
                                        v-for="(v, k) in run.stats"
                                        :key="k"
                                        class="whitespace-nowrap"
                                    >
                                        {{ statLabel(String(k)) }}: <span class="font-medium text-foreground">{{ fmt(v) }}</span>
                                    </div>
                                </template>
                                <template v-else>—</template>
                            </td>
                            <td class="px-4 py-2.5 pr-4 text-xs text-muted-foreground">
                                {{ formatDate(run.started_at ?? run.created_at) }}
                            </td>
                            <td class="px-4 py-2.5 pr-4 text-xs text-muted-foreground">
                                {{ formatDate(run.finished_at) }}
                            </td>
                        </tr>
                        <tr v-if="runs.length === 0">
                            <td colspan="6" class="px-4 py-8 text-center text-muted-foreground sm:px-5">
                                Запусков ещё не было
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </section>
    </div>
</template>
