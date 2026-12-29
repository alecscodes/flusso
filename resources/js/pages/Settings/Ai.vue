<script setup lang="ts">
import AiController from '@/actions/App/Http/Controllers/Settings/AiController';
import ChatGptPlan from '@/components/settings/ChatGptPlan.vue';
import ClaudeCode from '@/components/settings/ClaudeCode.vue';
import { Button, Checkbox, Input, Label } from '@/components/ui';
import type { ChatGptModel, ChatGptStatus } from '@/types';
import { Form, Head } from '@inertiajs/vue3';
import { computed, reactive, ref, watch } from 'vue';

interface AiConfig {
    enabled: boolean;
    driver: string;
    url: string | null;
    model: string | null;
    has_api_key: boolean;
    vision: boolean;
    monthly_limit: number | null;
    features: Record<string, boolean>;
}

interface Props {
    config: AiConfig;
    usage: { requests: number; input_tokens: number; output_tokens: number };
    chatgpt: ChatGptStatus;
    claudeCode: { installed: boolean; home: string; limit_reached: boolean };
    chatgptModels?: ChatGptModel[];
    drivers: string[];
    features: string[];
}

const props = defineProps<Props>();

const featureLabels: Record<string, { name: string; hint: string }> = {
    categorize: {
        name: 'Category suggestions',
        hint: 'Suggest a category from the description (your history first, the model only for new text).',
    },
    receipts: {
        name: 'Receipt scanning',
        hint: 'Read a receipt photo into a total or into lines grouped by category.',
    },
    quick_entry: {
        name: 'Quick entry from text',
        hint: 'Type "coffee 2.5 cash" and get the form filled in.',
    },
    statements: {
        name: 'Bank statements',
        hint: 'Parse uploaded statements when the format is not a plain CSV.',
    },
    insights: {
        name: 'Insights',
        hint: 'Plain-language summaries of numbers Flusso computes itself.',
    },
};

const enabled = ref(props.config.enabled);
const vision = ref(props.config.vision);
const driver = ref(props.config.driver);
const url = ref(props.config.url ?? '');
const model = ref(props.config.model ?? '');
const monthlyLimit = ref<string | number>(props.config.monthly_limit ?? '');
const clearApiKey = ref(false);
const features = reactive<Record<string, boolean>>({
    ...props.config.features,
});

// The server drops a stored key when the provider or its URL changes, unless a new one is typed.
const keyStillApplies = computed(
    () =>
        props.config.has_api_key &&
        driver.value === props.config.driver &&
        url.value.trim() === (props.config.url ?? ''),
);

const usesChatGpt = computed(() => driver.value === 'chatgpt');
const usesClaudeCode = computed(() => driver.value === 'claude-code');
// These bring their own login, so there is no URL or key to enter.
const usesOwnLogin = computed(() => usesChatGpt.value || usesClaudeCode.value);
const isLocal = computed(() => driver.value === 'ollama');

// A saved URL belongs to one provider: never carry it over to another one.
watch(driver, (value) => {
    // Back to the saved provider: show what is saved for it.
    if (value === props.config.driver) {
        url.value = props.config.url ?? '';
        model.value = props.config.model ?? '';
        vision.value = props.config.vision;

        return;
    }

    url.value = '';

    // The smallest model is enough here and uses the least of a subscription.
    if (value === 'claude-code') {
        model.value = 'haiku';
        vision.value = true;
    }
});

// A model of another provider means nothing to the ChatGPT plan: take the first it offers.
watch([usesChatGpt, () => props.chatgptModels], ([isChatGpt, models]) => {
    if (!isChatGpt || !models?.length) {
        return;
    }

    if (!models.some((item) => item.slug === model.value)) {
        model.value = models[0].slug;
        vision.value = models[0].vision;
    }
});

// What the chosen ChatGPT model can do is known, so nobody has to tick it.
const onModelInput = (value: string | number) => {
    const known = props.chatgptModels?.find((item) => item.slug === value);

    if (usesChatGpt.value && known) {
        vision.value = known.vision;
    }
};

watch(
    () => props.config,
    (config) => {
        enabled.value = config.enabled;
        url.value = config.url ?? '';
        model.value = config.model ?? '';
        monthlyLimit.value = config.monthly_limit ?? '';
        vision.value = config.vision;
        driver.value = config.driver;
        clearApiKey.value = false;
        Object.assign(features, config.features);
    },
);

const driverLabels: Record<string, string> = {
    ollama: 'Ollama (local, free)',
    'openai-compatible': 'OpenAI-compatible server',
    openai: 'OpenAI (API key)',
    chatgpt: 'ChatGPT plan (no API key)',
    anthropic: 'Anthropic Claude (API key)',
    'claude-code': 'Claude subscription (Claude Code)',
    gemini: 'Google Gemini',
    openrouter: 'OpenRouter',
    groq: 'Groq',
    mistral: 'Mistral',
    deepseek: 'DeepSeek',
    xai: 'xAI',
};

const number = new Intl.NumberFormat('en-US');

const urlHints: Record<string, string> = {
    ollama: 'http://localhost:11434 (or http://ollama:11434 in Docker)',
    'openai-compatible':
        'Required, e.g. http://localhost:1234/v1 (LM Studio, vLLM, a gateway)',
};
</script>

<template>
    <Head title="AI" />

    <div class="space-y-8">
        <div>
            <h2 class="text-xl font-semibold text-foreground">AI</h2>
            <p class="mt-1 text-sm text-muted-foreground">
                Use any model you like: a local one through Ollama, or a hosted
                one (OpenAI, Anthropic, Gemini, OpenRouter…), or your ChatGPT or
                Claude subscription. Everything keeps working without it.
            </p>
        </div>

        <Form
            v-bind="AiController.update.form()"
            :options="{ preserveScroll: true }"
            :reset-on-success="['api_key']"
            class="space-y-6"
            v-slot="{ errors, processing, recentlySuccessful }"
        >
            <input type="hidden" name="enabled" :value="enabled ? '1' : '0'" />
            <input type="hidden" name="vision" :value="vision ? '1' : '0'" />
            <input
                type="hidden"
                name="clear_api_key"
                :value="clearApiKey ? '1' : '0'"
            />

            <div
                class="flex flex-row items-start gap-3 rounded-xl border border-border bg-muted/30 p-4"
            >
                <Checkbox id="enabled" v-model="enabled" class="mt-0.5" />
                <div class="space-y-1">
                    <Label
                        for="enabled"
                        class="cursor-pointer text-sm font-medium"
                    >
                        Enable AI features
                    </Label>
                    <p class="text-sm text-muted-foreground">
                        Only the text you submit to an AI feature is sent to the
                        provider you choose. Balances and account names are not.
                    </p>
                    <p v-if="errors.enabled" class="text-sm text-destructive">
                        {{ errors.enabled }}
                    </p>
                </div>
            </div>

            <div class="space-y-2">
                <Label for="driver">Provider</Label>
                <select
                    id="driver"
                    name="driver"
                    v-model="driver"
                    class="flex h-11 w-full rounded-xl border border-input bg-background px-4 py-2 text-base focus:border-primary focus:ring-2 focus:ring-ring focus:outline-none md:text-sm"
                >
                    <option v-for="item in drivers" :key="item" :value="item">
                        {{ driverLabels[item] ?? item }}
                    </option>
                </select>
                <p v-if="errors.driver" class="text-sm text-destructive">
                    {{ errors.driver }}
                </p>
                <p
                    v-if="driver === 'anthropic'"
                    class="text-xs text-muted-foreground"
                >
                    To use your Claude subscription (Pro, Max) instead of an API
                    key, choose “Claude subscription (Claude Code)”.
                </p>
            </div>

            <ClaudeCode v-if="usesClaudeCode" :status="claudeCode" />

            <ChatGptPlan
                v-if="usesChatGpt"
                :status="chatgpt"
                :in-use="config.driver === 'chatgpt' && config.enabled"
            />

            <div class="space-y-2">
                <Label for="model">Model</Label>
                <Input
                    id="model"
                    name="model"
                    v-model="model"
                    :error="errors.model"
                    :list="usesChatGpt ? 'chatgpt-models' : undefined"
                    :placeholder="
                        usesChatGpt
                            ? 'Filled in once ChatGPT is connected'
                            : 'e.g. qwen3:4b, gpt-5-mini, claude-haiku-5-5'
                    "
                    autocomplete="off"
                    @update:model-value="onModelInput"
                />
                <p v-if="usesClaudeCode" class="text-xs text-muted-foreground">
                    haiku, sonnet or opus. haiku is enough for Flusso and uses
                    the least of your subscription.
                </p>
                <template v-if="usesChatGpt && chatgpt.connected">
                    <p
                        v-if="chatgptModels === undefined"
                        class="h-4 w-48 animate-pulse rounded bg-muted"
                    />
                    <p v-else class="text-xs text-muted-foreground">
                        {{
                            chatgptModels.length
                                ? `Your plan offers: ${chatgptModels.map((item) => item.slug).join(', ')}. The smaller ones use less of it.`
                                : 'The models of your plan could not be listed.'
                        }}
                    </p>
                    <datalist id="chatgpt-models">
                        <option
                            v-for="item in chatgptModels ?? []"
                            :key="item.slug"
                            :value="item.slug"
                        >
                            {{ item.name }}
                        </option>
                    </datalist>
                </template>
            </div>

            <div v-if="!usesOwnLogin" class="space-y-2">
                <Label for="url">Base URL (optional)</Label>
                <Input
                    id="url"
                    name="url"
                    type="url"
                    v-model="url"
                    :error="errors.url"
                    :placeholder="
                        urlHints[driver] ??
                        'Leave empty for the provider default'
                    "
                    autocomplete="off"
                />
            </div>

            <div v-if="!usesOwnLogin" class="space-y-2">
                <Label for="api_key">API key</Label>
                <Input
                    id="api_key"
                    name="api_key"
                    type="password"
                    :error="errors.api_key"
                    :placeholder="
                        keyStillApplies
                            ? 'A key is stored. Type to replace it.'
                            : config.has_api_key
                              ? 'Enter the key of this provider (the stored one is removed)'
                              : 'Not needed for local models'
                    "
                    autocomplete="off"
                />
                <div v-if="config.has_api_key" class="flex items-center gap-2">
                    <Checkbox id="clear_api_key" v-model="clearApiKey" />
                    <Label for="clear_api_key" class="cursor-pointer text-sm">
                        Remove the stored key
                    </Label>
                </div>
                <p class="text-xs text-muted-foreground">
                    Stored encrypted, never shown again.
                </p>
            </div>

            <div
                class="flex flex-row items-start gap-3 rounded-xl border border-border bg-muted/30 p-4"
            >
                <Checkbox id="vision" v-model="vision" class="mt-0.5" />
                <div class="space-y-1">
                    <Label
                        for="vision"
                        class="cursor-pointer text-sm font-medium"
                    >
                        This model can read images
                    </Label>
                    <p class="text-sm text-muted-foreground">
                        Receipt photos go to the model directly. Otherwise they
                        are read with OCR first, which is lighter on a small
                        local model.
                    </p>
                </div>
            </div>

            <div v-if="!isLocal" class="space-y-2">
                <Label for="monthly_limit">Monthly limit of AI requests</Label>
                <Input
                    id="monthly_limit"
                    name="monthly_limit"
                    type="number"
                    min="1"
                    v-model="monthlyLimit"
                    :error="errors.monthly_limit"
                    placeholder="No limit"
                />
                <p class="text-xs text-muted-foreground">
                    This month: {{ number.format(usage.requests) }} requests,
                    {{ number.format(usage.input_tokens) }} tokens sent and
                    {{ number.format(usage.output_tokens) }} received. After the
                    limit Flusso works without AI until next month.
                    <template v-if="!usesOwnLogin">
                        With an API key, set a spending limit at the provider
                        too: that is the real ceiling on the cost.
                    </template>
                </p>
            </div>

            <div class="space-y-3">
                <h3 class="text-sm font-medium text-foreground">Features</h3>
                <div
                    v-for="feature in props.features"
                    :key="feature"
                    class="flex flex-row items-start gap-3 rounded-xl border border-border p-4"
                >
                    <Checkbox
                        :id="`feature_${feature}`"
                        v-model="features[feature]"
                        class="mt-0.5"
                    />
                    <input
                        type="hidden"
                        :name="`features[${feature}]`"
                        :value="features[feature] ? '1' : '0'"
                    />
                    <div class="space-y-1">
                        <Label
                            :for="`feature_${feature}`"
                            class="cursor-pointer text-sm font-medium"
                        >
                            {{ featureLabels[feature]?.name ?? feature }}
                        </Label>
                        <p class="text-sm text-muted-foreground">
                            {{ featureLabels[feature]?.hint }}
                        </p>
                    </div>
                </div>
            </div>

            <div class="flex items-center justify-end gap-4">
                <p
                    v-show="recentlySuccessful"
                    role="status"
                    class="text-sm text-muted-foreground"
                >
                    Saved.
                </p>
                <Button type="submit" :loading="processing">
                    Save settings
                </Button>
            </div>
        </Form>

        <Form
            v-bind="AiController.test.form()"
            :options="{
                preserveScroll: true,
                except: ['config', 'chatgptModels'],
            }"
            v-slot="{ processing }"
        >
            <Button type="submit" variant="outline" :loading="processing">
                Test the saved configuration
            </Button>
        </Form>
    </div>
</template>
