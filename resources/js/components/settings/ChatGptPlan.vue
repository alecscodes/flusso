<script setup lang="ts">
import ChatGptController from '@/actions/App/Http/Controllers/Settings/ChatGptController';
import { Button, Input, Label } from '@/components/ui';
import type { ChatGptStatus } from '@/types';
import { router } from '@inertiajs/vue3';
import { ref } from 'vue';

defineProps<{ status: ChatGptStatus; inUse: boolean }>();

const address = ref('');
const error = ref<string>();
const busy = ref<'start' | 'finish' | 'disconnect'>();

// Without `only`, the saved settings replace what is typed in the rest of the form.
const onlyChatGpt = { only: ['chatgpt', 'chatgptModels'] };

const visit = (action: NonNullable<typeof busy.value>) => ({
    preserveScroll: true,
    preserveState: true,
    onStart: () => (busy.value = action),
    onFinish: () => (busy.value = undefined),
});

const start = (anotherAccount = false) => {
    error.value = undefined;
    address.value = '';
    router.post(
        ChatGptController.store.url(),
        { another_account: anotherAccount },
        { ...visit('start'), ...onlyChatGpt },
    );
};

// Connecting also saves the provider and the model, so everything is reloaded.
const finish = () => {
    if (address.value === '' || busy.value !== undefined) {
        return;
    }

    error.value = undefined;
    router.patch(
        ChatGptController.update.url(),
        { address: address.value },
        {
            ...visit('finish'),
            onSuccess: () => (address.value = ''),
            onError: (errors) => (error.value = errors.address),
        },
    );
};

const disconnect = () => {
    router.delete(ChatGptController.destroy.url(), {
        ...visit('disconnect'),
        ...onlyChatGpt,
    });
};
</script>

<template>
    <div class="space-y-4 rounded-xl border border-border bg-muted/30 p-4">
        <template v-if="status.connected">
            <div class="space-y-1">
                <p class="text-sm font-medium text-foreground">
                    {{ inUse ? 'Using ChatGPT plan' : 'ChatGPT connected' }}
                </p>
                <p
                    v-if="status.email"
                    class="text-sm break-all text-muted-foreground"
                >
                    {{ status.email }}
                </p>
            </div>
            <p
                v-if="status.limit_reached"
                class="rounded-xl border border-amber-500/30 bg-amber-500/10 p-3 text-sm text-amber-700 dark:text-amber-300"
            >
                Usage limit reached. It can be the limit of your plan or the one
                you set for Flusso in ChatGPT.
            </p>
            <p class="text-sm text-muted-foreground">
                AI requests count towards the same limits as your ChatGPT. Under
                <strong>Manage usage</strong> you can give Flusso at most 10% to
                100% of the weekly limit and switch off the use of credits:
                without credits it never costs more than your plan.
            </p>
            <div class="flex flex-wrap gap-2">
                <a
                    :href="status.usage_url"
                    target="_blank"
                    rel="noopener noreferrer"
                    class="inline-flex h-10 items-center rounded-xl border border-input bg-background px-4 text-sm font-medium transition-colors hover:bg-muted"
                >
                    Manage usage
                </a>
                <Button
                    type="button"
                    variant="outline"
                    :loading="busy === 'disconnect'"
                    @click="disconnect"
                >
                    Disconnect
                </Button>
            </div>
        </template>

        <template v-else>
            <div class="space-y-1">
                <p class="text-sm font-medium text-foreground">
                    Use your ChatGPT plan
                </p>
                <p class="text-sm text-muted-foreground">
                    AI requests in Flusso count towards your ChatGPT plan, or
                    your credits if you allow it, instead of an API key. OpenAI
                    decides which plans qualify; it announced Plus and Pro. Only
                    you can use it, not the other users of this instance.
                </p>
            </div>

            <ol
                v-if="status.sign_in_url"
                class="list-decimal space-y-3 pl-5 text-sm text-foreground"
            >
                <li>
                    <a
                        :href="status.sign_in_url"
                        target="_blank"
                        rel="noopener noreferrer"
                        class="font-medium text-primary underline underline-offset-4"
                    >
                        Sign in at OpenAI
                    </a>
                    and allow Flusso to use your plan.
                </li>
                <li>
                    You land on a page that does not open, at
                    <span class="font-mono break-all">127.0.0.1:1455</span>.
                    That is expected: copy its whole address.
                </li>
                <li class="space-y-2">
                    <Label for="chatgpt_address">Paste the address here</Label>
                    <Input
                        id="chatgpt_address"
                        v-model="address"
                        :error="error"
                        placeholder="http://127.0.0.1:1455/auth/callback?code=…"
                        autocomplete="off"
                        @keydown.enter.prevent="finish"
                    />
                </li>
            </ol>

            <div class="flex flex-wrap gap-2">
                <Button
                    v-if="status.sign_in_url"
                    type="button"
                    :disabled="address === ''"
                    :loading="busy === 'finish'"
                    @click="finish"
                >
                    Connect
                </Button>
                <Button
                    type="button"
                    :variant="status.sign_in_url ? 'outline' : 'default'"
                    :loading="busy === 'start'"
                    @click="start()"
                >
                    {{
                        status.sign_in_url
                            ? 'Start again'
                            : 'Continue with ChatGPT'
                    }}
                </Button>
                <Button
                    v-if="status.known"
                    type="button"
                    variant="outline"
                    :disabled="busy !== undefined"
                    @click="start(true)"
                >
                    Use another account
                </Button>
            </div>
        </template>
    </div>
</template>
