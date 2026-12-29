<script setup lang="ts">
import { Pagination } from '@/components/data-display';
import {
    Badge,
    Button,
    Card,
    CardContent,
    Checkbox,
    EmptyState,
    Input,
    Label,
    SearchableSelect,
} from '@/components/ui';
import { useDate } from '@/composables';
import {
    lineStatuses,
    statementOrigin,
    statementPeriod,
} from '@/lib/statements';
import { formatAmount } from '@/lib/utils';
import {
    confirmAllSigns,
    confirmLineSign,
    flipAllSigns,
    destroy,
    download,
    flipLineSign,
    ignoreLine,
    importLines,
    index,
    reparse,
    restoreLine,
    show,
    update,
} from '@/routes/statements';
import type { PaginatedData } from '@/types';
import { Head, Link, router, useForm, usePoll } from '@inertiajs/vue3';
import { ArrowLeft, Download, FileText, RefreshCw, Trash2 } from '@lucide/vue';
import { computed, reactive, ref, watch } from 'vue';

interface StatementDetail {
    id: number;
    original_filename: string;
    institution: string | null;
    account_id: number | null;
    account_label: string | null;
    account_name: string | null;
    currency: string | null;
    period_start: string | null;
    period_end: string | null;
    parser: string | null;
    lines_truncated: boolean;
    text_truncated: boolean;
    date_order_assumed: boolean;
    parse_status: 'done' | 'pending_ai' | 'ai_partial' | 'ai_failed' | 'failed';
    sign_uncertain_count: number;
    lines_count: number;
    /** Lines with a date or an amount that could not be understood. */
    skipped_rows: number;
    has_text: boolean;
    counts: Record<string, number>;
    can_reparse: boolean;
    unmatched_totals: {
        currency: string | null;
        count: number;
        income: number;
        expense: number;
    }[];
}

interface Line {
    id: number;
    posted_on: string;
    amount: string;
    currency: string | null;
    description: string;
    parsed_by: string;
    sign_uncertain: boolean;
    match_status: string;
    matched_transaction: Candidate | null;
    suggested_category_id: number | null;
}

interface CategoryOption {
    id: number;
    name: string;
    type: string;
}

interface ImportDraft {
    selected: boolean;
    description: string;
    category_id: string;
    type: 'expense' | 'income';
}

interface Candidate {
    id: number;
    date: string;
    description: string | null;
    amount: string;
    type: string;
}

interface Props {
    statement: StatementDetail;
    lines: PaginatedData<Line>;
    candidates: Record<number, Candidate[]>;
    status: string | null;
    /** The account chosen to import a statement without one into. */
    importAccountId: number | null;
    accounts: { id: number; name: string; currency: string }[];
    categories: CategoryOption[];
}

const props = defineProps<Props>();

const { formatDate } = useDate();

const editing = ref(false);
const savedDetails = () => ({
    institution: props.statement.institution ?? '',
    account_label: props.statement.account_label ?? '',
    account_id: props.statement.account_id
        ? String(props.statement.account_id)
        : '',
    period_start: props.statement.period_start ?? '',
    period_end: props.statement.period_end ?? '',
});
const form = useForm(savedDetails());

// Opening and cancelling both start from what is saved.
const toggleEditing = (): void => {
    Object.assign(form, savedDetails());
    form.clearErrors();
    editing.value = !editing.value;
};

// The AI may fill in the bank and period while the page is open: take them over, except in fields being edited.
watch(savedDetails, (next, previous) => {
    for (const key of Object.keys(next) as (keyof typeof next)[]) {
        if (form[key] === previous[key]) {
            form[key] = next[key];
        }
    }
});

const accountOptions = computed(() =>
    props.accounts.map((account) => ({
        value: String(account.id),
        label: `${account.name} (${account.currency})`,
    })),
);

const tabs = [
    { value: null, label: 'All' },
    ...Object.entries(lineStatuses).map(([value, { label }]) => ({
        value,
        label,
    })),
];

const parserLabels: Record<string, string> = {
    revolut: 'Revolut CSV',
    csv: 'CSV',
    pdf: 'PDF text',
    ai: 'AI-parsed',
    none: 'No lines found',
};

const saveDetails = (): void => {
    form.patch(update.url(props.statement.id), {
        preserveScroll: true,
        onSuccess: () => {
            editing.value = false;
        },
    });
};

const filterBy = (value: string | null): void => {
    router.get(
        show.url(props.statement.id),
        {
            ...(value ? { status: value } : {}),
            ...(props.importAccountId
                ? { import_account: props.importAccountId }
                : {}),
        },
        { preserveScroll: true, preserveState: true },
    );
};

// One change at a time: a second click on "Flip sign" would flip it back, and a new visit cancels the running one.
const working = ref(false);
const writeOptions = {
    preserveScroll: true,
    onStart: () => {
        working.value = true;
    },
    onFinish: () => {
        working.value = false;
    },
};

const readAgain = (): void => {
    router.post(reparse.url(props.statement.id), {}, writeOptions);
};

const remove = (): void => {
    if (
        window.confirm(
            'Delete this statement and its file for good? This cannot be undone.',
        )
    ) {
        router.delete(destroy.url(props.statement.id));
    }
};

const count = (status: string): number => {
    return props.statement.counts[status] ?? 0;
};

const drafts = reactive<Record<number, ImportDraft>>({});
const importAccountId = ref(
    String(props.statement.account_id ?? props.importAccountId ?? ''),
);
const importErrors = ref<Record<string, string>>({});

// Lines without a currency are booked in the one of the account they are imported into.
const accountCurrency = computed(
    () =>
        props.statement.currency ??
        props.accounts.find(
            (account) => String(account.id) === importAccountId.value,
        )?.currency,
);

// The look-alikes of an unlinked statement depend on the account it is imported into.
const checkAgainstAccount = (): void => {
    router.get(
        show.url(props.statement.id),
        {
            ...(props.status ? { status: props.status } : {}),
            ...(props.lines.current_page > 1
                ? { page: props.lines.current_page }
                : {}),
            ...(importAccountId.value
                ? { import_account: importAccountId.value }
                : {}),
        },
        {
            only: ['candidates', 'importAccountId', 'lines'],
            preserveScroll: true,
            preserveState: true,
            replace: true,
        },
    );
};

const lineType = (line: Line): 'expense' | 'income' => {
    return Number(line.amount) < 0 ? 'expense' : 'income';
};

watch(
    () => props.lines.data,
    (lines) => {
        for (const line of lines) {
            if (line.match_status !== 'unmatched') {
                continue;
            }

            const type = lineType(line);
            const suggested = line.suggested_category_id
                ? String(line.suggested_category_id)
                : '';
            const draft = drafts[line.id];

            if (!draft) {
                drafts[line.id] = {
                    selected: false,
                    description: line.description,
                    category_id: suggested,
                    type,
                };
            } else if (draft.type !== type) {
                // The sign was flipped: a category of the other kind no longer fits.
                draft.type = type;
                draft.category_id = suggested;
            }
        }
    },
    { immediate: true },
);

const unmatchedLines = computed(() =>
    props.lines.data.filter((line) => line.match_status === 'unmatched'),
);
const selectedLines = computed(() =>
    unmatchedLines.value.filter((line) => drafts[line.id]?.selected),
);
const allSelected = computed(
    () =>
        unmatchedLines.value.length > 0 &&
        selectedLines.value.length === unmatchedLines.value.length,
);

const toggleAll = (value: boolean): void => {
    for (const line of unmatchedLines.value) {
        drafts[line.id].selected = value;
    }
};

const categoryOptionsFor = (line: Line) => {
    return [
        { value: '', label: 'No category' },
        ...props.categories
            .filter((category) => category.type === lineType(line))
            .map((category) => ({
                value: String(category.id),
                label: category.name,
            })),
    ];
};

const importAllSummary = (): string => {
    const perCurrency = props.statement.unmatched_totals.map((total) => {
        const currency = total.currency ?? accountCurrency.value;

        return `${currency ?? 'Unknown currency'}: ${total.count} lines, income ${formatAmount(total.income, currency)}, expenses ${formatAmount(total.expense, currency)}`;
    });

    return [
        `Import all ${count('unmatched')} lines that are not in Flusso as transactions?`,
        ...perCurrency,
        'Lines already in Flusso are skipped, and a line in another currency than the account is refused.',
    ].join('\n');
};

const submitImport = (everyUnmatched: boolean): void => {
    if (everyUnmatched && !window.confirm(importAllSummary())) {
        return;
    }

    const chosen = everyUnmatched ? unmatchedLines.value : selectedLines.value;

    // A selected line that looks like transactions already in Flusso is only imported after an explicit "Import anyway".
    const lookAlikes = everyUnmatched
        ? []
        : chosen.filter((line) => props.candidates[line.id]?.length);
    const force = new Set<number>();

    if (lookAlikes.length > 0) {
        if (
            !window.confirm(
                `${lookAlikes.length} selected line(s) look like transactions that are already in Flusso (see "Could be one of"). Importing them would create duplicates.\n\nImport anyway?`,
            )
        ) {
            return;
        }

        lookAlikes.forEach((line) => force.add(line.id));
    }

    importErrors.value = {};
    router.post(
        importLines.url(props.statement.id),
        {
            account_id: importAccountId.value,
            import_all: everyUnmatched,
            lines: chosen.map((line) => ({
                id: line.id,
                description: drafts[line.id].description,
                category_id: drafts[line.id].category_id || null,
                force: force.has(line.id),
            })),
        },
        {
            ...writeOptions,
            onError: (errors) => {
                importErrors.value = errors;
            },
            onSuccess: () => toggleAll(false),
        },
    );
};

const confirmSign = (line: Line): void => {
    router.post(
        confirmLineSign.url({ statement: props.statement.id, line: line.id }),
        {},
        writeOptions,
    );
};

const changeAllSigns = (flip: boolean): void => {
    const action = flip ? flipAllSigns : confirmAllSigns;
    const count = props.statement.sign_uncertain_count;
    const question = flip
        ? `Turn all ${count} uncertain lines into money OUT (expenses)? Use this only when every unsigned amount in this statement is money out.`
        : `Confirm all ${count} uncertain lines as money IN (income)?`;

    if (window.confirm(question)) {
        router.post(action.url(props.statement.id), {}, writeOptions);
    }
};

const flipSign = (line: Line): void => {
    router.post(
        flipLineSign.url({ statement: props.statement.id, line: line.id }),
        {},
        writeOptions,
    );
};

// While the AI reads the file in the background, look for the result every few seconds.
const poll = usePoll(
    5000,
    { only: ['statement', 'lines', 'candidates'] },
    { autoStart: false },
);

watch(
    () => props.statement.parse_status,
    (status) => (status === 'pending_ai' ? poll.start() : poll.stop()),
    { immediate: true },
);

const setAside = (line: Line, restore: boolean): void => {
    const route = restore ? restoreLine : ignoreLine;

    router.post(
        route.url({ statement: props.statement.id, line: line.id }),
        {},
        writeOptions,
    );
};
</script>

<template>
    <Head :title="statement.original_filename" />

    <div class="space-y-6">
        <Link
            :href="index.url()"
            class="inline-flex items-center gap-1 text-sm text-muted-foreground hover:text-foreground"
        >
            <ArrowLeft class="h-4 w-4" />
            All statements
        </Link>

        <div
            class="flex flex-col gap-4 sm:flex-row sm:items-start sm:justify-between"
        >
            <div class="min-w-0">
                <h1
                    class="text-3xl font-semibold tracking-tight break-all text-foreground"
                >
                    {{ statement.original_filename }}
                </h1>
                <p class="mt-1 text-muted-foreground">
                    {{ statementOrigin(statement) }} ·
                    {{ statementPeriod(statement) }}
                </p>
                <p class="mt-1 text-sm text-muted-foreground">
                    Read as
                    {{
                        parserLabels[statement.parser ?? 'none'] ??
                        statement.parser
                    }}
                    <template v-if="!statement.has_text">
                        · no text found in the file (a scan?), so it cannot be
                        searched
                    </template>
                </p>
            </div>
            <div class="flex flex-wrap gap-2">
                <Button
                    as="a"
                    :href="download.url(statement.id)"
                    variant="outline"
                >
                    <Download class="h-4 w-4" />
                    Download
                </Button>
                <Button
                    variant="outline"
                    :aria-expanded="editing"
                    @click="toggleEditing"
                >
                    Edit details
                </Button>
                <p
                    v-if="!statement.can_reparse"
                    class="self-center text-xs text-muted-foreground"
                >
                    Not read again once a line was imported, ignored or had its
                    sign checked.
                </p>
                <Button
                    v-if="statement.can_reparse"
                    variant="outline"
                    :disabled="working"
                    @click="readAgain"
                >
                    <RefreshCw class="h-4 w-4" />
                    Read again
                </Button>
                <Button variant="destructive" @click="remove">
                    <Trash2 class="h-4 w-4" />
                    Delete
                </Button>
            </div>
        </div>

        <Card v-if="editing">
            <CardContent class="pt-6">
                <form class="space-y-4" @submit.prevent="saveDetails">
                    <div class="grid gap-4 sm:grid-cols-2">
                        <div class="space-y-2">
                            <Label for="institution">Bank</Label>
                            <Input
                                id="institution"
                                v-model="form.institution"
                                :error="form.errors.institution"
                            />
                        </div>
                        <div class="space-y-2">
                            <Label for="account_label">Account name</Label>
                            <Input
                                id="account_label"
                                v-model="form.account_label"
                                :error="form.errors.account_label"
                            />
                        </div>
                        <div class="space-y-2">
                            <Label for="account_id">Flusso account</Label>
                            <SearchableSelect
                                id="account_id"
                                v-model="form.account_id"
                                search-placeholder="Search account..."
                                :options="[
                                    {
                                        value: '',
                                        label: 'None (account not in Flusso)',
                                    },
                                    ...accountOptions,
                                ]"
                                :error="form.errors.account_id"
                            />
                            <p class="text-xs text-muted-foreground">
                                With an account, lines are checked against its
                                transactions.
                            </p>
                        </div>
                        <div class="grid grid-cols-2 gap-4">
                            <div class="space-y-2">
                                <Label for="period_start">Period start</Label>
                                <Input
                                    id="period_start"
                                    v-model="form.period_start"
                                    type="date"
                                    :error="form.errors.period_start"
                                />
                            </div>
                            <div class="space-y-2">
                                <Label for="period_end">Period end</Label>
                                <Input
                                    id="period_end"
                                    v-model="form.period_end"
                                    type="date"
                                    :error="form.errors.period_end"
                                />
                            </div>
                        </div>
                    </div>
                    <div class="flex gap-2">
                        <Button type="submit" :loading="form.processing">
                            Save changes
                        </Button>
                        <Button
                            type="button"
                            variant="outline"
                            @click="toggleEditing"
                        >
                            Cancel
                        </Button>
                    </div>
                </form>
            </CardContent>
        </Card>

        <p
            v-if="statement.parse_status === 'pending_ai'"
            class="rounded-xl border border-primary/30 bg-primary/10 p-3 text-sm text-foreground"
            role="status"
        >
            Reading with AI… This can take a few minutes; the lines appear here
            when it is done.
        </p>
        <p
            v-else-if="statement.parse_status === 'ai_partial'"
            class="rounded-xl border border-amber-500/30 bg-amber-500/10 p-3 text-sm text-amber-700 dark:text-amber-300"
            role="status"
        >
            Only part of this file was read by the AI. The text is complete and
            searchable; you can try Read again.
        </p>
        <p
            v-else-if="statement.parse_status === 'failed'"
            class="rounded-xl border border-destructive/30 bg-destructive/10 p-3 text-sm text-destructive"
            role="alert"
        >
            This file could not be read. It is kept; you can try Read again.
        </p>
        <p
            v-else-if="statement.parse_status === 'ai_failed'"
            class="rounded-xl border border-destructive/30 bg-destructive/10 p-3 text-sm text-destructive"
            role="alert"
        >
            AI could not read this file. It is still kept and its text is
            searchable; you can try Read again.
        </p>
        <p
            v-if="statement.date_order_assumed"
            class="rounded-xl border border-amber-500/30 bg-amber-500/10 p-3 text-sm text-amber-700 dark:text-amber-300"
            role="status"
        >
            Date order assumed: day/month. Nothing in this statement shows
            whether 03/04 means 3 April or 4 March, so check the dates.
        </p>
        <div
            v-if="statement.sign_uncertain_count > 0"
            class="space-y-3 rounded-xl border border-amber-500/30 bg-amber-500/10 p-3 text-sm text-amber-700 dark:text-amber-300"
            role="status"
        >
            <p>
                {{ statement.sign_uncertain_count }}
                {{
                    statement.sign_uncertain_count === 1
                        ? 'line has'
                        : 'lines have'
                }}
                a sign that could not be told from the file and
                {{ statement.sign_uncertain_count === 1 ? 'is' : 'are' }} shown
                as money in. They are not imported until you check them: use
                Flip sign where the amount is money out, or Sign is right where
                it is money in.
            </p>
            <div class="flex flex-wrap gap-2">
                <Button
                    size="sm"
                    variant="outline"
                    :disabled="working"
                    @click="changeAllSigns(false)"
                >
                    Confirm all signs
                </Button>
                <Button
                    size="sm"
                    variant="outline"
                    :disabled="working"
                    @click="changeAllSigns(true)"
                >
                    Flip all uncertain signs
                </Button>
            </div>
        </div>
        <p
            v-if="statement.lines_truncated"
            class="rounded-xl border border-amber-500/30 bg-amber-500/10 p-3 text-sm text-amber-700 dark:text-amber-300"
            role="status"
        >
            Only the first {{ statement.lines_count }} lines were read; the full
            text is still stored and searchable.
        </p>
        <p
            v-if="statement.text_truncated"
            class="rounded-xl border border-amber-500/30 bg-amber-500/10 p-3 text-sm text-amber-700 dark:text-amber-300"
            role="status"
        >
            This file is so large that only its first part is searchable. The
            original file is kept in full and can be downloaded.
        </p>

        <p
            v-if="statement.skipped_rows > 0"
            class="rounded-xl border border-amber-500/30 bg-amber-500/10 p-3 text-sm text-amber-700 dark:text-amber-300"
            role="status"
        >
            {{ statement.skipped_rows }}
            {{ statement.skipped_rows === 1 ? 'row' : 'rows' }} could not be
            read. Compare the lines with the original file.
        </p>

        <div class="flex flex-wrap gap-2">
            <Badge variant="success">{{ count('matched') }} matched</Badge>
            <Badge variant="warning">
                {{ count('unmatched') }}
                {{ statement.account_id ? 'not in Flusso' : 'unchecked' }}
            </Badge>
            <Badge v-if="count('imported')" variant="secondary">
                {{ count('imported') }} imported
            </Badge>
            <Badge v-if="count('ignored')" variant="outline">
                {{ count('ignored') }} ignored
            </Badge>
        </div>

        <p
            v-if="!statement.account_id && statement.counts.unmatched"
            class="text-sm text-muted-foreground"
        >
            Link this statement to a Flusso account (Edit details) to see which
            lines are missing from your transactions.
        </p>

        <div class="flex flex-wrap gap-2">
            <Button
                v-for="tab in tabs"
                :key="tab.label"
                size="sm"
                :variant="status === tab.value ? 'default' : 'outline'"
                :aria-pressed="status === tab.value"
                @click="filterBy(tab.value)"
            >
                {{ tab.label }}
            </Button>
        </div>

        <Card v-if="count('unmatched') > 0">
            <CardContent class="space-y-3 pt-6">
                <div class="flex flex-wrap items-end gap-3">
                    <div v-if="!statement.account_id" class="space-y-2">
                        <Label for="import_account_id">Import into</Label>
                        <SearchableSelect
                            id="import_account_id"
                            v-model="importAccountId"
                            placeholder="Choose an account"
                            search-placeholder="Search account..."
                            class="sm:w-64"
                            :options="accountOptions"
                            @update:model-value="checkAgainstAccount"
                        />
                    </div>
                    <p v-else class="text-sm text-muted-foreground">
                        Importing into {{ statement.account_name }}
                    </p>
                    <Button
                        :disabled="selectedLines.length === 0 || working"
                        @click="submitImport(false)"
                    >
                        Import selected ({{ selectedLines.length }})
                    </Button>
                    <Button
                        variant="outline"
                        :disabled="working"
                        @click="submitImport(true)"
                    >
                        Import all unmatched ({{ count('unmatched') }})
                    </Button>
                </div>
                <p class="text-xs text-muted-foreground">
                    Tick the lines on this page to add as transactions. Amounts
                    are copied exactly; lines already in Flusso are detected and
                    skipped.
                </p>
                <p
                    v-for="(message, key) in importErrors"
                    :key="key"
                    class="text-sm text-destructive"
                    role="alert"
                >
                    {{ message }}
                </p>
            </CardContent>
        </Card>

        <EmptyState
            v-if="lines.data.length === 0"
            title="No lines to show"
            :description="
                statement.lines_count === 0
                    ? 'No transactions could be read from this file. It is still kept and its text is searchable.'
                    : 'No line has this status.'
            "
            :icon="FileText"
        />

        <Card v-else>
            <CardContent class="px-2 pt-4 sm:px-6 sm:pt-6">
                <div
                    v-if="unmatchedLines.length > 1"
                    class="mb-2 flex items-center gap-2 px-2 text-sm text-muted-foreground"
                >
                    <Checkbox
                        :model-value="allSelected"
                        aria-label="Select all lines on this page"
                        @update:model-value="toggleAll"
                    />
                    Select all on this page
                </div>
                <ul class="divide-y divide-border">
                    <li v-for="line in lines.data" :key="line.id" class="py-3">
                        <div
                            class="flex flex-wrap items-center gap-x-4 gap-y-1 text-sm"
                        >
                            <Checkbox
                                v-if="
                                    drafts[line.id] &&
                                    line.match_status === 'unmatched'
                                "
                                v-model="drafts[line.id].selected"
                                :aria-label="`Select ${line.description}`"
                            />
                            <span class="w-28 shrink-0 text-muted-foreground">
                                {{ formatDate(line.posted_on) }}
                            </span>
                            <span class="min-w-0 flex-1 break-words">
                                {{ line.description }}
                            </span>
                            <Badge
                                v-if="line.parsed_by === 'ai'"
                                variant="outline"
                            >
                                AI-parsed
                            </Badge>
                            <Badge
                                v-if="
                                    line.sign_uncertain &&
                                    ['unmatched', 'matched'].includes(
                                        line.match_status,
                                    )
                                "
                                variant="warning"
                                title="The file does not say whether this is money in or out."
                            >
                                Check sign
                            </Badge>
                            <span
                                :class="[
                                    'font-medium tabular-nums',
                                    Number(line.amount) < 0
                                        ? 'text-rose-700 dark:text-rose-400'
                                        : 'text-emerald-700 dark:text-emerald-400',
                                ]"
                            >
                                {{
                                    formatAmount(
                                        line.amount,
                                        line.currency ?? accountCurrency,
                                    )
                                }}
                            </span>
                            <Badge
                                :variant="
                                    lineStatuses[line.match_status].variant
                                "
                            >
                                {{ lineStatuses[line.match_status].label }}
                            </Badge>
                            <Button
                                v-if="
                                    line.sign_uncertain &&
                                    ['unmatched', 'matched'].includes(
                                        line.match_status,
                                    )
                                "
                                size="sm"
                                variant="ghost"
                                :disabled="working"
                                @click="confirmSign(line)"
                            >
                                Sign is right
                            </Button>
                            <Button
                                v-if="
                                    ['unmatched', 'matched'].includes(
                                        line.match_status,
                                    ) && Number(line.amount) !== 0
                                "
                                size="sm"
                                variant="ghost"
                                :disabled="working"
                                @click="flipSign(line)"
                            >
                                Flip sign
                            </Button>
                            <Button
                                v-if="line.match_status === 'unmatched'"
                                size="sm"
                                variant="ghost"
                                :disabled="working"
                                @click="setAside(line, false)"
                            >
                                Ignore
                            </Button>
                            <Button
                                v-else-if="line.match_status === 'ignored'"
                                size="sm"
                                variant="ghost"
                                :disabled="working"
                                @click="setAside(line, true)"
                            >
                                Restore
                            </Button>
                        </div>

                        <div
                            v-if="
                                drafts[line.id]?.selected &&
                                line.match_status === 'unmatched'
                            "
                            class="mt-2 grid gap-2 sm:grid-cols-2 sm:pl-8"
                        >
                            <Input
                                v-model="drafts[line.id].description"
                                :aria-label="`Description for ${line.description}`"
                                placeholder="Description"
                            />
                            <SearchableSelect
                                v-model="drafts[line.id].category_id"
                                :aria-label="`Category for ${line.description}`"
                                search-placeholder="Search category..."
                                :options="categoryOptionsFor(line)"
                            />
                        </div>

                        <p
                            v-if="line.matched_transaction"
                            class="mt-1 pl-0 text-xs text-muted-foreground sm:pl-32"
                        >
                            Matches
                            {{
                                line.matched_transaction.description ||
                                'a transaction'
                            }}
                            on {{ formatDate(line.matched_transaction.date) }}
                        </p>

                        <div
                            v-if="candidates[line.id]?.length"
                            class="mt-1 text-xs text-muted-foreground sm:pl-32"
                        >
                            Could be one of:
                            <span
                                v-for="candidate in candidates[line.id]"
                                :key="candidate.id"
                                class="mr-2 inline-block rounded bg-muted px-2 py-0.5"
                            >
                                {{ formatDate(candidate.date) }}
                                {{ candidate.description || candidate.type }}
                                {{
                                    formatAmount(
                                        candidate.amount,
                                        accountCurrency,
                                    )
                                }}
                            </span>
                        </div>
                    </li>
                </ul>

                <Pagination :paginator="lines" label="lines" class="mt-4" />
            </CardContent>
        </Card>
    </div>
</template>
