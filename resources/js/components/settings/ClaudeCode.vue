<script setup lang="ts">
import { computed } from 'vue';

const props = defineProps<{
    status: { installed: boolean; home: string; limit_reached: boolean };
}>();

// In an empty environment and folder, so the program sees none of Flusso's keys and files.
const run = computed(
    () =>
        `docker compose exec app env -i HOME=${props.status.home} TERM=xterm-256color PATH=/usr/local/bin:/usr/bin:/bin bash -c`,
);
const folder = 'mkdir -p "$HOME/flusso" && cd "$HOME/flusso"';
const install = computed(
    () =>
        `${run.value} '${folder} && curl -fsSL https://claude.ai/install.sh | bash'`,
);
const signIn = computed(
    () => `${run.value} '${folder} && "$HOME/.local/bin/claude"'`,
);
</script>

<template>
    <div class="space-y-4 rounded-xl border border-border bg-muted/30 p-4">
        <div class="space-y-1">
            <p class="text-sm font-medium text-foreground">
                {{
                    status.installed
                        ? 'Claude Code is installed on this server'
                        : 'Use your Claude subscription'
                }}
            </p>
            <p class="text-sm text-muted-foreground">
                Flusso starts the official Claude Code program, which you
                install and sign in yourself. It never sees your Claude login.
                Only you, the owner, can use it here. Never sign in with
                somebody else's subscription.
            </p>
        </div>

        <p
            v-if="status.limit_reached"
            class="rounded-xl border border-amber-500/30 bg-amber-500/10 p-3 text-sm text-amber-700 dark:text-amber-300"
        >
            The limit of your Claude subscription is used up for now.
        </p>

        <ol class="list-decimal space-y-3 pl-5 text-sm text-foreground">
            <li class="space-y-2">
                <span>Install it (again to update it):</span>
                <pre
                    class="rounded-lg bg-muted p-3 font-mono text-xs break-all whitespace-pre-wrap"
                    v-text="install"
                />
            </li>
            <li class="space-y-2">
                <span
                    >Sign in with your subscription, then leave with
                    <span class="font-mono">/exit</span>:</span
                >
                <pre
                    class="rounded-lg bg-muted p-3 font-mono text-xs break-all whitespace-pre-wrap"
                    v-text="signIn"
                />
            </li>
            <li>Save the settings below and test them.</li>
        </ol>

        <p class="text-xs text-muted-foreground">
            Requests count towards the same limits as your Claude. In Claude's
            own usage settings you decide whether it may go on, for extra money,
            after them. Anthropic allows you to sign in to Claude Code with your
            own subscription, but recommends API keys for apps and may change
            its rules.
        </p>
    </div>
</template>
