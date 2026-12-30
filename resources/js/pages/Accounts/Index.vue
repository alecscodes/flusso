<script setup lang="ts">
import { AccountCard } from '@/components/data-display';
import { AccountForm } from '@/components/forms';
import { Button, EmptyState, Modal } from '@/components/ui';
import { useCurrency, useLastValue } from '@/composables';
import { archiveAccount } from '@/lib/accounts';
import {
    store as accountStore,
    update as accountUpdate,
} from '@/routes/accounts';
import type { Account } from '@/types';
import { Head } from '@inertiajs/vue3';
import { Plus, Wallet } from '@lucide/vue';
import { ref } from 'vue';

interface Props {
    accounts: Account[];
    availableBalance: number;
    totalBalance: number;
    savingsBalance: number;
    primaryCurrency: string;
}

defineProps<Props>();

const { formatCurrency } = useCurrency();

const showCreateModal = ref(false);
const showEditModal = ref(false);
const editingAccount = ref<Account | null>(null);
// A closing dialog keeps its content until it has faded out.
const lastEditingAccount = useLastValue(editingAccount);

const openEditModal = (account: Account) => {
    editingAccount.value = account;
    showEditModal.value = true;
};

const closeEditModal = () => {
    showEditModal.value = false;
    editingAccount.value = null;
};
</script>

<template>
    <Head title="Accounts" />

    <div class="space-y-8">
        <div
            class="flex flex-col gap-4 sm:flex-row sm:items-center sm:justify-between"
        >
            <div>
                <h1
                    class="text-3xl font-semibold tracking-tight text-foreground"
                >
                    Accounts
                </h1>
                <p class="mt-1 text-muted-foreground">
                    Manage your bank accounts, wallets, and credit cards
                </p>
            </div>
            <Button @click="showCreateModal = true">
                <Plus class="h-4 w-4" />
                Add account
            </Button>
        </div>

        <div v-if="accounts.length > 0" class="space-y-4">
            <div
                class="rounded-2xl border border-border bg-gradient-to-r from-primary/5 to-accent/5 p-6"
            >
                <p class="text-sm font-medium text-muted-foreground">
                    Available balance
                </p>
                <p
                    class="mt-1 text-4xl font-semibold tracking-tight text-foreground"
                >
                    {{ formatCurrency(availableBalance, primaryCurrency) }}
                </p>
                <p class="mt-1 text-sm text-muted-foreground">
                    Across
                    {{ accounts.filter((a) => !a.is_savings).length }}
                    regular account{{
                        accounts.filter((a) => !a.is_savings).length !== 1
                            ? 's'
                            : ''
                    }}
                </p>
            </div>

            <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
                <div class="rounded-xl border border-border bg-muted/30 p-4">
                    <p class="text-sm font-medium text-muted-foreground">
                        Total balance (including savings)
                    </p>
                    <p
                        class="mt-1 text-2xl font-semibold tracking-tight text-foreground"
                    >
                        {{ formatCurrency(totalBalance, primaryCurrency) }}
                    </p>
                </div>

                <div
                    v-if="savingsBalance > 0"
                    class="rounded-xl border border-border bg-green-50 p-4 dark:bg-green-950/20"
                >
                    <p
                        class="text-sm font-medium text-green-700 dark:text-green-300"
                    >
                        Savings balance
                    </p>
                    <p
                        class="mt-1 text-2xl font-semibold tracking-tight text-green-700 dark:text-green-300"
                    >
                        {{ formatCurrency(savingsBalance, primaryCurrency) }}
                    </p>
                    <p class="mt-1 text-xs text-green-700 dark:text-green-400">
                        Across
                        {{ accounts.filter((a) => a.is_savings).length }}
                        savings account{{
                            accounts.filter((a) => a.is_savings).length !== 1
                                ? 's'
                                : ''
                        }}
                    </p>
                </div>
            </div>
        </div>

        <div
            v-if="accounts.length > 0"
            class="grid grid-cols-1 gap-6 sm:grid-cols-2 lg:grid-cols-3"
        >
            <AccountCard
                v-for="account in accounts"
                :key="account.id"
                :account="account"
                @edit="openEditModal"
                @delete="archiveAccount"
            />
        </div>

        <EmptyState
            v-else
            title="No accounts yet"
            description="Create your first account to start tracking your finances"
            :icon="Wallet"
        >
            <template #action>
                <Button @click="showCreateModal = true">
                    <Plus class="h-4 w-4" />
                    Add your first account
                </Button>
            </template>
        </EmptyState>

        <Modal
            :open="showCreateModal"
            title="Add account"
            description="Add a new bank account, wallet, or credit card"
            @close="showCreateModal = false"
        >
            <AccountForm
                :action="accountStore.url()"
                method="post"
                @success="showCreateModal = false"
                @cancel="showCreateModal = false"
            />
        </Modal>

        <Modal
            :open="showEditModal"
            title="Edit account"
            description="Update your account details"
            @close="closeEditModal"
        >
            <AccountForm
                v-if="lastEditingAccount"
                :key="lastEditingAccount.id"
                :account="lastEditingAccount"
                :action="accountUpdate.url(lastEditingAccount)"
                method="patch"
                @success="closeEditModal"
                @cancel="closeEditModal"
            />
        </Modal>
    </div>
</template>
