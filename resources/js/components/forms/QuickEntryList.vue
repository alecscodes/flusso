<script setup lang="ts">
import { Button } from '@/components/ui';
import { useDate } from '@/composables';
import { formatAmount } from '@/lib/utils';
import type { Account, Category } from '@/types';
import type { QuickEntry } from '@/types/suggestions';
import { Sparkles } from '@lucide/vue';
import { computed, ref } from 'vue';

const props = defineProps<{
    entries: QuickEntry[];
    accounts: Account[];
    categories: Category[];
    /** A save is running: no entry can be added or edited meanwhile. */
    saving: boolean;
}>();

const emit = defineEmits<{
    load: [entry: QuickEntry];
    save: [entry: QuickEntry];
}>();

const { formatDate } = useDate();
// An entry is only saved on the second tap, so a stray tap never books anything.
const confirming = ref<QuickEntry | null>(null);

const rows = computed(() =>
    props.entries.map((entry, index) => {
        const account = props.accounts.find((a) => a.id === entry.account_id);
        const category = props.categories.find(
            (c) => c.id === entry.category_id && c.type === entry.type,
        );

        return {
            index,
            entry,
            account,
            category,
            label: entry.description || 'No description',
            amount: formatAmount(
                entry.amount,
                account?.currency ?? entry.currency,
            ),
        };
    }),
);

const save = (entry: QuickEntry) => {
    if (confirming.value !== entry) {
        confirming.value = entry;

        return;
    }

    confirming.value = null;
    emit('save', entry);
};

const load = (entry: QuickEntry) => {
    confirming.value = null;
    emit('load', entry);
};
</script>

<template>
    <ul class="space-y-2">
        <li
            v-for="row in rows"
            :key="`${row.index}-${row.entry.amount}-${row.entry.description}`"
            class="rounded-xl border border-border bg-muted/30 p-3 text-sm"
        >
            <div class="flex items-start justify-between gap-3">
                <span class="min-w-0 truncate font-medium">{{
                    row.label
                }}</span>
                <span
                    :class="[
                        'shrink-0 font-semibold',
                        row.entry.type === 'income'
                            ? 'text-emerald-700 dark:text-emerald-400'
                            : 'text-rose-700 dark:text-rose-400',
                    ]"
                >
                    {{ row.entry.type === 'income' ? '+' : '-'
                    }}{{ row.amount }}
                </span>
            </div>
            <p
                class="mt-1 flex flex-wrap items-center gap-x-2 text-xs text-muted-foreground"
            >
                <span>{{ row.account?.name ?? 'No account found' }}</span>
                <span
                    v-if="row.category"
                    class="inline-flex items-center gap-1"
                >
                    <Sparkles
                        v-if="row.entry.source === 'ai'"
                        class="h-3 w-3"
                    />
                    {{ row.category.name }}
                </span>
                <span>{{ formatDate(row.entry.date) }}</span>
            </p>
            <div class="mt-2 flex flex-wrap justify-end gap-2">
                <Button
                    type="button"
                    variant="outline"
                    size="sm"
                    :disabled="saving"
                    @click="load(row.entry)"
                >
                    Edit in form
                </Button>
                <Button
                    type="button"
                    size="sm"
                    :disabled="!row.account || saving"
                    :title="row.account ? undefined : 'Choose an account first'"
                    @click="save(row.entry)"
                >
                    {{ confirming === row.entry ? 'Tap again to add' : 'Add' }}
                </Button>
            </div>
        </li>
    </ul>
</template>
