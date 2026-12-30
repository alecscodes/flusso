<script setup lang="ts">
import { show as showAccount } from '@/routes/accounts';
import type { AccountAtRisk } from '@/types';
import { Link } from '@inertiajs/vue3';
import { AlertCircle } from '@lucide/vue';

defineProps<{ accounts: AccountAtRisk[] }>();
</script>

<template>
    <ul
        v-if="accounts.length > 0"
        aria-label="Accounts that need money"
        class="divide-y divide-amber-500/20 rounded-xl border border-amber-500/30 bg-amber-500/10 px-4 text-sm"
    >
        <li v-for="account in accounts" :key="account.account_id">
            <Link
                :href="showAccount.url(account.account_id)"
                class="flex items-start gap-2 py-2 hover:underline"
            >
                <AlertCircle
                    class="mt-0.5 h-4 w-4 shrink-0 text-amber-600 dark:text-amber-400"
                />
                <span>
                    <span class="font-medium">{{ account.account_name }}</span>
                    {{ account.message }}
                </span>
            </Link>
        </li>
    </ul>
</template>
