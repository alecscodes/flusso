<script setup lang="ts">
import {
    Avatar,
    Dropdown,
    DropdownItem,
    Modal,
    Separator,
} from '@/components/ui';
import { useAppearance } from '@/composables';
import { dashboard, logout } from '@/routes';
import { index as accountsIndex } from '@/routes/accounts';
import { index as categoriesIndex } from '@/routes/categories';
import { index as counterpartiesIndex } from '@/routes/counterparties';
import { index as insightsIndex } from '@/routes/insights';
import { index as paymentsIndex } from '@/routes/payments';
import { edit as profileEdit } from '@/routes/profile';
import { index as recurringPaymentsIndex } from '@/routes/planned-payments';
import { index as statementsIndex } from '@/routes/statements';
import { index as transactionsIndex } from '@/routes/transactions';
import { Link, usePage } from '@inertiajs/vue3';
import {
    Archive,
    ArrowLeftRight,
    CreditCard,
    LayoutDashboard,
    LogOut,
    Moon,
    MoreHorizontal,
    Receipt,
    RefreshCw,
    Settings,
    Sparkles,
    Sun,
    Tag,
    Users,
    Wallet,
} from '@lucide/vue';
import { computed, ref } from 'vue';
import { Toaster } from 'vue-sonner';

const page = usePage();
const { resolvedAppearance, isDark, toggleTheme } = useAppearance();
const user = computed(() => page.props.auth.user!);
const showMoreMenu = ref(false);

const navigation = [
    { name: 'Dashboard', href: dashboard.url(), icon: LayoutDashboard },
    { name: 'Accounts', href: accountsIndex.url(), icon: Wallet },
    {
        name: 'Transactions',
        href: transactionsIndex.url(),
        icon: ArrowLeftRight,
    },
    { name: 'Payments', href: paymentsIndex.url(), icon: Receipt },
];

const secondaryNavigation = [
    { name: 'Insights', href: insightsIndex.url(), icon: Sparkles },
    { name: 'Planned', href: recurringPaymentsIndex.url(), icon: RefreshCw },
    { name: 'Statements', href: statementsIndex.url(), icon: Archive },
    { name: 'Categories', href: categoriesIndex.url(), icon: Tag },
    { name: 'People', href: counterpartiesIndex.url(), icon: Users },
    { name: 'Settings', href: profileEdit.url(), icon: Settings },
];

// The Settings link opens the profile, but stands for every settings page.
const isActive = (href: string) =>
    page.url.startsWith(href === profileEdit.url() ? '/settings' : href);
</script>

<template>
    <div class="min-h-screen bg-background pb-[env(safe-area-inset-bottom)]">
        <!-- Desktop sidebar -->
        <aside
            class="fixed inset-y-0 left-0 z-40 hidden w-72 flex-col border-r border-border bg-card lg:flex"
        >
            <div
                class="flex h-16 items-center gap-3 border-b border-border px-6"
            >
                <div
                    class="flex h-10 w-10 items-center justify-center rounded-xl bg-linear-to-br from-primary to-accent"
                >
                    <CreditCard class="h-5 w-5 text-white" />
                </div>
                <span class="text-xl font-semibold text-foreground"
                    >Flusso</span
                >
            </div>

            <nav aria-label="Main" class="flex-1 space-y-1 p-4">
                <Link
                    v-for="item in [...navigation, ...secondaryNavigation]"
                    :key="item.name"
                    :href="item.href"
                    :aria-current="isActive(item.href) ? 'page' : undefined"
                    :class="[
                        'flex items-center gap-3 rounded-xl px-4 py-3 text-sm font-medium transition-all',
                        isActive(item.href)
                            ? 'bg-primary text-primary-foreground shadow-lg shadow-primary/25'
                            : 'text-muted-foreground hover:bg-muted hover:text-foreground',
                    ]"
                >
                    <component :is="item.icon" class="h-5 w-5" />
                    {{ item.name }}
                </Link>
            </nav>

            <div class="border-t border-border p-4">
                <Dropdown align="right" width="md" wrapper-class="w-full">
                    <template #trigger="{ open }">
                        <button
                            type="button"
                            :aria-expanded="open"
                            class="flex w-full items-center justify-between rounded-xl bg-muted/50 p-3 transition-colors hover:bg-muted"
                        >
                            <div class="flex items-center gap-3">
                                <Avatar :name="user.name" />
                                <div class="min-w-0 text-left">
                                    <p
                                        class="truncate text-sm font-medium text-foreground"
                                    >
                                        {{ user.name }}
                                    </p>
                                    <p
                                        class="truncate text-xs text-muted-foreground"
                                    >
                                        {{ user.email }}
                                    </p>
                                </div>
                            </div>
                            <Settings
                                class="h-5 w-5 shrink-0 text-muted-foreground"
                            />
                        </button>
                    </template>
                    <template #default="{ close }">
                        <DropdownItem
                            :as="Link"
                            :href="profileEdit().url"
                            @click="close"
                        >
                            <Settings class="h-4 w-4" />
                            Settings
                        </DropdownItem>
                        <DropdownItem @click="toggleTheme">
                            <Sun v-if="isDark" class="h-4 w-4" />
                            <Moon v-else class="h-4 w-4" />
                            {{ isDark ? 'Light mode' : 'Dark mode' }}
                        </DropdownItem>
                        <Separator class="my-1" />
                        <DropdownItem
                            :as="Link"
                            :href="logout().url"
                            method="post"
                            destructive
                            @click="close"
                        >
                            <LogOut class="h-4 w-4" />
                            Sign out
                        </DropdownItem>
                    </template>
                </Dropdown>
            </div>
        </aside>

        <!-- Main Content -->
        <main class="flex min-h-screen flex-col lg:pl-72">
            <div
                class="flex-1 p-4 pb-[calc(5rem+env(safe-area-inset-bottom))] lg:p-8 lg:pb-8"
            >
                <p
                    v-if="page.props.missingRates.length > 0"
                    role="status"
                    class="mb-6 rounded-xl border border-amber-500/30 bg-amber-500/10 p-3 text-sm text-amber-800 dark:text-amber-300"
                >
                    Not included in totals, no exchange rate:
                    {{ page.props.missingRates.join(', ') }}.
                </p>
                <slot />
            </div>
        </main>

        <!-- Mobile Bottom Navigation -->
        <nav
            aria-label="Main"
            class="fixed right-0 bottom-0 left-0 z-50 border-t border-border bg-card/95 pb-[env(safe-area-inset-bottom)] backdrop-blur supports-backdrop-filter:bg-card/80 lg:hidden"
        >
            <div class="grid h-16 grid-cols-5">
                <Link
                    v-for="item in navigation"
                    :key="item.name"
                    :href="item.href"
                    :aria-current="isActive(item.href) ? 'page' : undefined"
                    :class="[
                        'relative flex flex-col items-center justify-center gap-1 transition-colors',
                        isActive(item.href)
                            ? 'text-primary'
                            : 'text-muted-foreground hover:text-foreground',
                    ]"
                >
                    <component
                        :is="item.icon"
                        class="h-5 w-5"
                        :class="isActive(item.href) ? 'text-primary' : ''"
                    />
                    <span class="text-xs font-medium">{{ item.name }}</span>

                    <!-- Active indicator -->
                    <div
                        v-if="isActive(item.href)"
                        class="absolute -top-1 h-1 w-8 rounded-full bg-primary"
                    />
                </Link>

                <!-- More Button -->
                <button
                    type="button"
                    aria-haspopup="dialog"
                    :aria-expanded="showMoreMenu"
                    class="relative flex flex-col items-center justify-center gap-1 text-muted-foreground transition-colors hover:text-foreground"
                    @click="showMoreMenu = true"
                >
                    <MoreHorizontal class="h-5 w-5" />
                    <span class="text-xs font-medium">More</span>
                </button>
            </div>
        </nav>

        <Modal :open="showMoreMenu" title="More" @close="showMoreMenu = false">
            <div class="space-y-2">
                <Link
                    v-for="item in secondaryNavigation"
                    :key="item.name"
                    :href="item.href"
                    class="flex items-center gap-3 rounded-xl p-3 text-muted-foreground hover:bg-muted hover:text-foreground"
                    @click="showMoreMenu = false"
                >
                    <component :is="item.icon" class="h-5 w-5" />
                    <span class="text-sm font-medium">{{ item.name }}</span>
                </Link>
                <div class="my-2 border-t border-border" />
                <button
                    type="button"
                    class="flex w-full items-center gap-3 rounded-xl p-3 text-muted-foreground hover:bg-muted hover:text-foreground"
                    @click="
                        toggleTheme();
                        showMoreMenu = false;
                    "
                >
                    <Sun v-if="isDark" class="h-5 w-5" />
                    <Moon v-else class="h-5 w-5" />
                    <span class="text-sm font-medium">
                        {{ isDark ? 'Light mode' : 'Dark mode' }}
                    </span>
                </button>
                <Link
                    :href="logout().url"
                    method="post"
                    as="button"
                    class="flex w-full items-center gap-3 rounded-xl p-3 text-destructive hover:bg-destructive/10"
                    @click="showMoreMenu = false"
                >
                    <LogOut class="h-5 w-5" />
                    <span class="text-sm font-medium">Sign out</span>
                </Link>
            </div>
        </Modal>

        <Toaster :theme="resolvedAppearance" position="top-right" />
    </div>
</template>
