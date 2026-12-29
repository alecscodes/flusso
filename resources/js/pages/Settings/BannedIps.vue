<script setup lang="ts">
import { Pagination } from '@/components/data-display';
import { Badge, Button, Switch } from '@/components/ui';
import { useDate } from '@/composables';
import {
    cloudflare as cloudflareRoute,
    destroy as unbanIpRoute,
} from '@/routes/settings/banned-ips';
import type { PaginatedData } from '@/types';
import { Head, router } from '@inertiajs/vue3';
import { ShieldOff, Trash2 } from '@lucide/vue';

interface BannedIp {
    ip: string;
    reason: string | null;
    banned_at: string;
}

interface Props {
    bannedIps: PaginatedData<BannedIp>;
    access: {
        behind_cloudflare: boolean;
        through_cloudflare: boolean;
        your_ip: string | null;
        unknown_proxy: string | null;
    };
}

defineProps<Props>();

const { formatDate } = useDate();

const unbanIp = (ip: string): void => {
    if (confirm(`Are you sure you want to unban IP address ${ip}?`)) {
        router.delete(unbanIpRoute.url(), {
            data: { ip },
            preserveScroll: true,
        });
    }
};

const setCloudflare = (enabled: boolean): void => {
    router.patch(cloudflareRoute.url(), { enabled }, { preserveScroll: true });
};
</script>

<template>
    <Head title="Banned IPs" />

    <div class="space-y-8">
        <div>
            <h2 class="text-xl font-semibold text-foreground">
                Banned IP addresses ({{ bannedIps.total }})
            </h2>
            <p class="mt-1 text-sm text-muted-foreground">
                View and manage IP addresses that have been automatically banned
            </p>
        </div>

        <div
            class="space-y-3 rounded-2xl border border-border bg-card p-4 sm:p-6"
        >
            <div class="flex items-start justify-between gap-4">
                <div class="space-y-1">
                    <p
                        id="cloudflare-label"
                        class="text-sm font-medium text-foreground"
                    >
                        This site is behind Cloudflare
                    </p>
                    <p class="text-sm text-muted-foreground">
                        When on, Flusso reads the visitor's IP address from
                        Cloudflare's headers, but only when Cloudflare itself
                        sent the request. Turn it off if you do not use
                        Cloudflare.
                    </p>
                </div>
                <Switch
                    aria-labelledby="cloudflare-label"
                    :model-value="access.behind_cloudflare"
                    @update:model-value="setCloudflare"
                />
            </div>
            <p class="text-sm break-words text-muted-foreground">
                You came
                {{
                    access.through_cloudflare
                        ? 'through Cloudflare'
                        : 'without Cloudflare'
                }}
                just now, and Flusso sees your address as
                <span class="font-mono text-foreground">{{
                    access.your_ip ?? 'unknown'
                }}</span
                >.
                <template
                    v-if="
                        access.behind_cloudflare && !access.through_cloudflare
                    "
                >
                    If nobody reaches this site through Cloudflare, turn this
                    off.
                </template>
            </p>
            <p
                v-if="access.through_cloudflare && !access.behind_cloudflare"
                class="rounded-xl border border-amber-500/30 bg-amber-500/10 p-3 text-sm text-amber-700 dark:text-amber-300"
            >
                This site is behind Cloudflare, so turn this on. Until then
                Flusso cannot tell visitors apart and does not ban anybody who
                comes through Cloudflare.
            </p>
            <p
                v-if="access.unknown_proxy"
                class="rounded-xl border border-amber-500/30 bg-amber-500/10 p-3 text-sm text-amber-700 dark:text-amber-300"
            >
                Your visit came through
                <span class="font-mono">{{ access.unknown_proxy }}</span
                >, which Flusso does not trust. If that is your own proxy, set
                <span class="font-mono"
                    >TRUSTED_PROXIES={{ access.unknown_proxy }}</span
                >
                in <span class="font-mono">.env</span>: until then everybody
                shares its address, and one ban locks everybody out.
            </p>
        </div>

        <div
            v-if="bannedIps.data.length === 0"
            class="rounded-2xl border border-border bg-muted/30 p-6"
        >
            <div class="flex items-center gap-2 text-muted-foreground">
                <ShieldOff class="h-5 w-5" />
                <span class="font-medium">No banned IPs</span>
            </div>
            <p class="mt-2 text-sm text-muted-foreground">
                There are currently no banned IP addresses.
            </p>
        </div>

        <div v-else class="space-y-4">
            <div
                v-for="bannedIp in bannedIps.data"
                :key="bannedIp.ip"
                class="flex flex-col gap-4 rounded-2xl border border-border bg-card p-4 sm:flex-row sm:items-start sm:justify-between sm:p-6"
            >
                <div class="min-w-0 flex-1 space-y-2 overflow-hidden">
                    <span
                        class="block font-mono text-sm font-semibold break-all sm:text-base"
                    >
                        {{ bannedIp.ip }}
                    </span>
                    <div class="flex flex-wrap items-center gap-2">
                        <Badge
                            v-if="bannedIp.reason"
                            variant="secondary"
                            class="max-w-full text-xs whitespace-normal"
                        >
                            {{ bannedIp.reason }}
                        </Badge>
                        <span v-else class="text-sm text-muted-foreground">
                            No reason provided
                        </span>
                    </div>
                    <p class="text-sm text-muted-foreground">
                        Banned on
                        {{
                            formatDate(bannedIp.banned_at, {
                                hour: '2-digit',
                                minute: '2-digit',
                            })
                        }}
                    </p>
                </div>
                <Button
                    variant="outline"
                    size="sm"
                    class="w-full shrink-0 sm:w-auto"
                    @click="unbanIp(bannedIp.ip)"
                >
                    <Trash2 class="mr-2 h-4 w-4" />
                    Unban
                </Button>
            </div>
            <Pagination :paginator="bannedIps" label="banned IPs" />
        </div>
    </div>
</template>
