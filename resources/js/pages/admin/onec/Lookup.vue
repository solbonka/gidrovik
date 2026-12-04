<script setup lang="ts">
import { Head, Link, router } from '@inertiajs/vue3';
import { ArrowLeft, Search } from '@lucide/vue';
import { ref } from 'vue';

import AdminLayout from '@/layouts/AdminLayout.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';

defineOptions({ layout: AdminLayout });

const props = defineProps<{
    entities: Record<string, { label: string; entity: string }>;
    type: string;
    guid: string;
    result: Record<string, unknown> | null;
    error: string | null;
}>();

const guidInput = ref(props.guid);
const selectedType = ref(props.type);

function search() {
    router.get('/admin/onec/lookup', {
        type: selectedType.value,
        guid: guidInput.value.trim(),
    }, { preserveScroll: true });
}

function formatValue(value: unknown): string {
    if (value === null || value === undefined) return '—';
    if (typeof value === 'boolean') return value ? 'Да' : 'Нет';
    if (Array.isArray(value)) return `${value.length} эл.`;
    if (typeof value === 'object') return JSON.stringify(value);
    return String(value);
}
</script>

<template>
    <Head title="Поиск в 1С" />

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
                <Search :size="24" />
            </div>
            <div>
                <h1 class="text-2xl font-bold tracking-tight sm:text-3xl">Поиск в 1С</h1>
                <p class="mt-1 text-sm text-muted-foreground">
                    Запись по GUID (Ref_Key)
                </p>
            </div>
        </header>

        <section class="rounded-2xl border bg-card p-4 shadow-sm sm:p-5">
            <form class="flex flex-col gap-3 sm:flex-row sm:items-end" @submit.prevent="search">
                <div class="w-full sm:w-72">
                    <label class="mb-1.5 block text-sm font-medium">Сущность</label>
                    <Select v-model="selectedType">
                        <SelectTrigger class="h-10 w-full rounded-xl">
                            <SelectValue />
                        </SelectTrigger>
                        <SelectContent>
                            <SelectItem
                                v-for="(entity, key) in entities"
                                :key="key"
                                :value="key"
                            >
                                {{ entity.label }}
                            </SelectItem>
                        </SelectContent>
                    </Select>
                </div>
                <div class="flex-1">
                    <label class="mb-1.5 block text-sm font-medium">GUID</label>
                    <Input
                        v-model="guidInput"
                        type="text"
                        placeholder="xxxxxxxx-xxxx-xxxx-xxxx-xxxxxxxxxxxx"
                        class="h-10 rounded-xl font-mono"
                    />
                </div>
                <Button type="submit" class="h-10 rounded-xl">
                    Найти
                </Button>
            </form>
            <p class="mt-2 text-xs text-muted-foreground">
                Сущность: {{ entities[selectedType]?.entity }}
            </p>
        </section>

        <p
            v-if="error"
            class="rounded-xl border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-600 dark:border-red-900 dark:bg-red-950/30 dark:text-red-400"
        >
            {{ error }}
        </p>

        <section v-if="result" class="rounded-2xl border bg-card shadow-sm">
            <div class="border-b px-4 py-3 sm:px-5">
                <h2 class="font-semibold">
                    {{ entities[selectedType]?.label }}
                </h2>
                <p class="mt-0.5 font-mono text-xs text-muted-foreground">{{ result.Ref_Key }}</p>
            </div>
            <div class="overflow-x-auto">
                <table class="w-full text-sm">
                    <tbody>
                        <tr
                            v-for="(value, key) in result"
                            :key="key"
                            class="border-b last:border-0"
                        >
                            <td class="w-72 px-4 py-2 align-top font-mono text-xs text-muted-foreground sm:px-5">
                                {{ key }}
                            </td>
                            <td class="px-4 py-2 break-all sm:px-5">{{ formatValue(value) }}</td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </section>
    </div>
</template>
