<script setup lang="ts">
import { Head, Link, router } from '@inertiajs/vue3';
import { computed, onBeforeUnmount, ref, watch } from 'vue';
import {
    CheckCheck,
    ChevronLeft,
    ChevronRight,
    PackageSearch,
    Search,
    Tags,
    X,
} from '@lucide/vue';
import { Checkbox } from '@/components/ui/checkbox';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import AdminLayout from '@/layouts/AdminLayout.vue';

defineOptions({
    layout: AdminLayout,
});

interface Category {
    id: number;
    name: string;
}

interface ProductType {
    id: number;
    category_id: number;
    name: string;
}

interface Product {
    id: number;
    name: string;
    code: string | null;
    article: string | null;
    unit: string | null;
    retail_price: number | string | null;
}

interface PaginationLink {
    url: string | null;
    label: string;
    active: boolean;
}

interface PaginatedProducts {
    data: Product[];
    current_page: number;
    last_page: number;
    from: number | null;
    to: number | null;
    total: number;
    links: PaginationLink[];
}

interface Props {
    products: PaginatedProducts;
    uncategorizedTotal: number;
    categories: Category[];
    productTypes: ProductType[];
    filters: { search: string };
}

const props = defineProps<Props>();

const priceFormat = new Intl.NumberFormat('ru-RU', {
    maximumFractionDigits: 2,
});

const formatPrice = (value: number | string | null | undefined): string => {
    const price = Number(value ?? 0);

    return price > 0 ? `${priceFormat.format(price)} ₽` : '—';
};

/* ---------- Поиск ---------- */

const search = ref(props.filters.search ?? '');

let debounceTimer: ReturnType<typeof setTimeout> | undefined;

const submitSearch = (): void => {
    clearTimeout(debounceTimer);

    router.get(
        '/admin/products/uncategorized',
        { search: search.value || undefined },
        {
            preserveState: true,
            preserveScroll: true,
            replace: true,
        },
    );
};

watch(search, () => {
    clearTimeout(debounceTimer);
    debounceTimer = setTimeout(submitSearch, 350);
});

onBeforeUnmount(() => clearTimeout(debounceTimer));

/* ---------- Выбор товаров ---------- */

const selectedIds = ref<Set<number>>(new Set());

const pageIds = computed(() => props.products.data.map((p) => p.id));

const allPageSelected = computed(
    () =>
        pageIds.value.length > 0 &&
        pageIds.value.every((id) => selectedIds.value.has(id)),
);

const somePageSelected = computed(
    () =>
        !allPageSelected.value &&
        pageIds.value.some((id) => selectedIds.value.has(id)),
);

const headerChecked = computed<boolean | 'indeterminate'>(() => {
    if (allPageSelected.value) return true;
    if (somePageSelected.value) return 'indeterminate';

    return false;
});

const togglePage = (checked: boolean | 'indeterminate'): void => {
    const next = new Set(selectedIds.value);

    if (checked === true) {
        pageIds.value.forEach((id) => next.add(id));
    } else {
        pageIds.value.forEach((id) => next.delete(id));
    }

    selectedIds.value = next;
};

const toggleProduct = (id: number, checked: boolean | 'indeterminate'): void => {
    const next = new Set(selectedIds.value);

    if (checked === true) {
        next.add(id);
    } else {
        next.delete(id);
    }

    selectedIds.value = next;
};

const clearSelection = (): void => {
    selectedIds.value = new Set();
};

// При смене страницы убираем из выбора товары, которых уже нет в выдаче
watch(
    () => props.products.data,
    () => {
        const visible = new Set(pageIds.value);
        selectedIds.value = new Set(
            [...selectedIds.value].filter((id) => visible.has(id)),
        );
    },
);

/* ---------- Назначение категории ---------- */

const assignCategoryId = ref<string>('');
const assignTypeId = ref<string>('');
const assigning = ref(false);

const availableTypes = computed(() =>
    assignCategoryId.value === ''
        ? []
        : props.productTypes.filter(
              (type) => String(type.category_id) === assignCategoryId.value,
          ),
);

watch(assignCategoryId, () => {
    if (
        assignTypeId.value !== '' &&
        !availableTypes.value.some((t) => String(t.id) === assignTypeId.value)
    ) {
        assignTypeId.value = '';
    }
});

const canAssign = computed(
    () =>
        selectedIds.value.size > 0 &&
        assignCategoryId.value !== '' &&
        !assigning.value,
);

const submitAssign = (): void => {
    if (!canAssign.value) return;

    assigning.value = true;

    router.post(
        '/admin/products/assign-category',
        {
            product_ids: [...selectedIds.value],
            category_id: Number(assignCategoryId.value),
            product_type_id:
                assignTypeId.value !== '' ? Number(assignTypeId.value) : null,
        },
        {
            preserveScroll: true,
            onFinish: () => {
                assigning.value = false;
            },
            onSuccess: () => {
                clearSelection();
                assignTypeId.value = '';
            },
        },
    );
};

/* ---------- Пагинация ---------- */

const prevLink = computed(() => props.products.links[0] ?? null);
const nextLink = computed(
    () => props.products.links[props.products.links.length - 1] ?? null,
);
const pageLinks = computed(() => props.products.links.slice(1, -1));
const hasPagination = computed(() => props.products.links.length > 3);

const pageButtonBase =
    'inline-flex h-9 min-w-9 items-center justify-center rounded-xl border px-3 text-sm font-medium transition';
</script>

<template>
    <Head title="Товары без категории" />

    <div class="space-y-5">
        <!-- Заголовок -->
        <header
            class="flex flex-col gap-4 sm:flex-row sm:items-center sm:justify-between"
        >
            <div class="flex items-center gap-4">
                <div
                    class="flex size-12 shrink-0 items-center justify-center rounded-2xl bg-primary text-primary-foreground shadow-sm"
                >
                    <PackageSearch :size="24" />
                </div>
                <div>
                    <h1 class="text-2xl font-bold tracking-tight sm:text-3xl">
                        Товары без категории
                    </h1>
                    <p class="mt-1 text-sm text-muted-foreground">
                        Осталось разобрать
                        <span class="font-semibold text-foreground">
                            {{ uncategorizedTotal.toLocaleString('ru-RU') }}
                        </span>
                        товаров. Выберите нужные и назначьте категорию.
                    </p>
                </div>
            </div>

            <Button as-child variant="outline" class="w-full sm:w-auto">
                <Link :href="'/admin/products'">
                    <Tags :size="18" class="mr-2" />
                    Все товары
                </Link>
            </Button>
        </header>

        <!-- Поиск -->
        <div class="rounded-2xl border bg-card p-4 shadow-sm sm:p-5">
            <div class="space-y-1.5">
                <Label for="uncat-search">Поиск</Label>

                <div class="relative">
                    <Search
                        :size="16"
                        class="pointer-events-none absolute top-1/2 left-3 -translate-y-1/2 text-muted-foreground"
                    />

                    <Input
                        id="uncat-search"
                        v-model="search"
                        type="search"
                        placeholder="Название, код или артикул"
                        class="h-10 rounded-xl pr-10 pl-9"
                    />

                    <Button
                        v-if="search"
                        type="button"
                        variant="ghost"
                        size="icon"
                        class="absolute top-1/2 right-1 size-8 -translate-y-1/2 rounded-lg text-muted-foreground"
                        @click="search = ''"
                    >
                        <X :size="15" />
                        <span class="sr-only">Очистить поиск</span>
                    </Button>
                </div>
            </div>
        </div>

        <!-- Панель массового назначения -->
        <div
            class="rounded-2xl border bg-card p-4 shadow-sm sm:p-5"
            :class="selectedIds.size > 0 ? 'border-primary/40 ring-1 ring-primary/20' : ''"
        >
            <div
                class="grid gap-3"
                :class="selectedIds.size > 0 ? 'lg:grid-cols-[auto_1fr_1fr_auto]' : 'lg:grid-cols-[1fr_1fr_auto]'"
            >
                <div
                    v-if="selectedIds.size > 0"
                    class="flex items-center gap-2 text-sm font-medium"
                >
                    <CheckCheck :size="18" class="text-primary" />
                    Выбрано: {{ selectedIds.size }}
                    <Button
                        type="button"
                        variant="ghost"
                        size="sm"
                        class="h-7 px-2 text-xs"
                        @click="clearSelection"
                    >
                        Сбросить
                    </Button>
                </div>

                <div class="space-y-1.5">
                    <Label for="assign-category">Категория</Label>

                    <Select v-model="assignCategoryId">
                        <SelectTrigger id="assign-category" class="h-10 w-full rounded-xl">
                            <SelectValue placeholder="Выберите категорию" />
                        </SelectTrigger>

                        <SelectContent>
                            <SelectItem
                                v-for="category in categories"
                                :key="category.id"
                                :value="category.id.toString()"
                            >
                                {{ category.name }}
                            </SelectItem>
                        </SelectContent>
                    </Select>
                </div>

                <div class="space-y-1.5">
                    <Label for="assign-type">Тип товара</Label>

                    <Select v-model="assignTypeId" :disabled="assignCategoryId === ''">
                        <SelectTrigger id="assign-type" class="h-10 w-full rounded-xl">
                            <SelectValue
                                :placeholder="
                                    assignCategoryId === ''
                                        ? 'Сначала выберите категорию'
                                        : 'Не указан'
                                "
                            />
                        </SelectTrigger>

                        <SelectContent>
                            <SelectItem value="">Не указан</SelectItem>

                            <SelectItem
                                v-for="type in availableTypes"
                                :key="type.id"
                                :value="type.id.toString()"
                            >
                                {{ type.name }}
                            </SelectItem>
                        </SelectContent>
                    </Select>
                </div>

                <div class="flex items-end">
                    <Button
                        type="button"
                        class="h-10 w-full rounded-xl lg:w-auto"
                        :disabled="!canAssign"
                        @click="submitAssign"
                    >
                        {{ assigning ? 'Назначение…' : 'Назначить' }}
                    </Button>
                </div>
            </div>
        </div>

        <!-- Таблица -->
        <section class="overflow-hidden rounded-2xl border bg-card shadow-sm">
            <div class="overflow-x-auto">
                <table class="w-full min-w-[640px] text-sm">
                    <thead>
                        <tr class="border-b bg-muted/40 text-left text-xs font-semibold uppercase tracking-wide text-muted-foreground">
                            <th class="w-10 px-4 py-3">
                                <Checkbox
                                    :model-value="headerChecked"
                                    aria-label="Выбрать все на странице"
                                    @update:model-value="togglePage"
                                />
                            </th>
                            <th class="px-4 py-3">Товар</th>
                            <th class="px-4 py-3">Код</th>
                            <th class="px-4 py-3">Артикул</th>
                            <th class="px-4 py-3">Ед.</th>
                            <th class="px-4 py-3 text-right">Цена</th>
                        </tr>
                    </thead>

                    <tbody class="divide-y">
                        <tr
                            v-for="product in products.data"
                            :key="product.id"
                            class="transition-colors"
                            :class="selectedIds.has(product.id) ? 'bg-primary/5' : 'hover:bg-muted/30'"
                        >
                            <td class="px-4 py-3">
                                <Checkbox
                                    :model-value="selectedIds.has(product.id)"
                                    :aria-label="`Выбрать ${product.name}`"
                                    @update:model-value="(v) => toggleProduct(product.id, v)"
                                />
                            </td>

                            <td class="max-w-md px-4 py-3">
                                <Link
                                    :href="`/admin/products/${product.id}/edit`"
                                    class="font-medium break-words hover:text-primary"
                                >
                                    {{ product.name }}
                                </Link>
                            </td>

                            <td class="px-4 py-3 font-mono text-xs text-muted-foreground">
                                {{ product.code || '—' }}
                            </td>

                            <td class="px-4 py-3 font-mono text-xs text-muted-foreground">
                                {{ product.article || '—' }}
                            </td>

                            <td class="px-4 py-3 text-muted-foreground">
                                {{ product.unit || '—' }}
                            </td>

                            <td class="px-4 py-3 text-right whitespace-nowrap tabular-nums">
                                {{ formatPrice(product.retail_price) }}
                            </td>
                        </tr>

                        <tr v-if="products.data.length === 0">
                            <td colspan="6" class="px-4 py-12 text-center">
                                <p class="text-sm text-muted-foreground">
                                    <template v-if="filters.search">
                                        По запросу «{{ filters.search }}» ничего не найдено.
                                    </template>
                                    <template v-else>
                                        Все товары разобраны — товаров без категории не осталось.
                                    </template>
                                </p>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>

            <!-- Пагинация -->
            <div
                v-if="hasPagination"
                class="flex flex-col gap-4 border-t px-5 py-4 sm:flex-row sm:items-center sm:justify-between"
            >
                <p class="text-sm text-muted-foreground">
                    Показано
                    <span class="font-medium text-foreground">
                        {{ products.from ?? 0 }}–{{ products.to ?? 0 }}
                    </span>
                    из
                    <span class="font-medium text-foreground">{{ products.total }}</span>
                    товаров
                </p>

                <nav
                    class="flex flex-wrap items-center justify-center gap-1"
                    aria-label="Навигация по страницам"
                >
                    <Link
                        v-if="prevLink?.url"
                        :href="prevLink.url"
                        preserve-scroll
                        preserve-state
                        :class="[pageButtonBase, 'gap-1 text-muted-foreground hover:border-primary/30 hover:text-primary']"
                    >
                        <ChevronLeft :size="16" />
                        Назад
                    </Link>
                    <span
                        v-else
                        :class="[pageButtonBase, 'cursor-not-allowed gap-1 border-transparent text-muted-foreground/40']"
                    >
                        <ChevronLeft :size="16" />
                        Назад
                    </span>

                    <template
                        v-for="(link, index) in pageLinks"
                        :key="`${index}-${link.label}`"
                    >
                        <Link
                            v-if="link.url"
                            :href="link.url"
                            preserve-scroll
                            preserve-state
                            :class="[
                                pageButtonBase,
                                link.active
                                    ? 'border-primary bg-primary text-primary-foreground shadow-xs'
                                    : 'text-muted-foreground hover:border-primary/30 hover:text-primary',
                            ]"
                            :aria-current="link.active ? 'page' : undefined"
                        >
                            {{ link.label }}
                        </Link>
                        <span
                            v-else
                            class="inline-flex h-9 min-w-9 items-center justify-center px-2 text-sm text-muted-foreground"
                        >
                            {{ link.label }}
                        </span>
                    </template>

                    <Link
                        v-if="nextLink?.url"
                        :href="nextLink.url"
                        preserve-scroll
                        preserve-state
                        :class="[pageButtonBase, 'gap-1 text-muted-foreground hover:border-primary/30 hover:text-primary']"
                    >
                        Далее
                        <ChevronRight :size="16" />
                    </Link>
                    <span
                        v-else
                        :class="[pageButtonBase, 'cursor-not-allowed gap-1 border-transparent text-muted-foreground/40']"
                    >
                        Далее
                        <ChevronRight :size="16" />
                    </span>
                </nav>
            </div>
        </section>
    </div>
</template>
