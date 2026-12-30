<script setup lang="ts">
import AiController from '@/actions/App/Http/Controllers/Settings/AiController';
import ChatGptPlan from '@/components/settings/ChatGptPlan.vue';
import ClaudeCode from '@/components/settings/ClaudeCode.vue';
import {
    Button,
    Checkbox,
    Input,
    Label,
    SearchableSelect,
} from '@/components/ui';
import { useAiModels } from '@/composables';
import type { ChatGptStatus } from '@/types';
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
        hint: 'Read what Flusso cannot read for sure in a statement: another language, an unusual layout.',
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
const apiKey = ref('');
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

// --- Models -------------------------------------------------------------------

const {
    models,
    problem: modelsProblem,
    loading: modelsLoading,
    load,
} = useAiModels(() => ({
    driver: driver.value,
    url: url.value,
    api_key: apiKey.value,
}));
const isTypingModel = ref(false);

const modelOptions = computed(() => {
    const options = models.value.map((item) => ({
        value: item.slug,
        label: item.name,
    }));

    // A model saved before stays selectable when the provider no longer lists it.
    return model.value === '' ||
        options.some((option) => option.value === model.value)
        ? options
        : [
              { value: model.value, label: `${model.value} (not listed)` },
              ...options,
          ];
});

const chooseModel = (value: string | number) => {
    model.value = String(value);

    // What a listed model can do is often known, so nobody has to tick it.
    const canSee = models.value.find((item) => item.slug === value)?.vision;
    vision.value = canSee ?? vision.value;
};

const loadModels = async () => {
    await load();

    // The first of a subscription is a good one to start with; elsewhere the price is the owner's choice.
    if (usesOwnLogin.value && model.value === '' && models.value.length > 0) {
        chooseModel(models.value[0].slug);
    }
};

// A saved URL, key or model belongs to one provider: never carry it over to another one.
watch(driver, (value) => {
    const isSaved = value === props.config.driver;

    url.value = isSaved ? (props.config.url ?? '') : '';
    model.value = isSaved ? (props.config.model ?? '') : '';
    vision.value = isSaved && props.config.vision;
    apiKey.value = '';
    isTypingModel.value = false;
});

watch([driver, () => props.chatgpt.connected], loadModels, {
    immediate: true,
});

watch(
    () => props.config,
    (config) => {
        enabled.value = config.enabled;
        url.value = config.url ?? '';
        model.value = config.model ?? '';
        monthlyLimit.value = config.monthly_limit ?? '';
        vision.value = config.vision;
        driver.value = config.driver;
        apiKey.value = '';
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

            <div v-if="!usesOwnLogin" class="space-y-2">
                <Label for="url">
                    Base URL{{
                        driver === 'openai-compatible' ? '' : ' (optional)'
                    }}
                </Label>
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
                    @change="loadModels"
                />
            </div>

            <div v-if="!usesOwnLogin" class="space-y-2">
                <Label for="api_key">API key</Label>
                <Input
                    id="api_key"
                    name="api_key"
                    type="password"
                    v-model="apiKey"
                    :error="errors.api_key"
                    :placeholder="
                        keyStillApplies
                            ? 'A key is stored. Type to replace it.'
                            : config.has_api_key
                              ? 'Enter the key of this provider (the stored one is removed)'
                              : 'Not needed for local models'
                    "
                    autocomplete="new-password"
                    @change="loadModels"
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

            <div class="space-y-2">
                <Label for="model">Model</Label>
                <SearchableSelect
                    v-if="models.length > 0 && !isTypingModel"
                    id="model"
                    name="model"
                    :model-value="model"
                    :options="modelOptions"
                    placeholder="Choose a model"
                    search-placeholder="Search models..."
                    :error="errors.model"
                    @update:model-value="chooseModel"
                />
                <Input
                    v-else
                    id="model"
                    name="model"
                    v-model="model"
                    :error="errors.model"
                    placeholder="The exact name at the provider"
                    autocomplete="off"
                />
                <p class="text-xs text-muted-foreground" role="status">
                    <template v-if="modelsLoading">
                        Asking the provider for its models…
                    </template>
                    <template v-else-if="models.length > 0">
                        A small, cheap model is enough for Flusso.
                        <button
                            type="button"
                            class="font-medium text-primary hover:underline"
                            @click="isTypingModel = !isTypingModel"
                        >
                            {{
                                isTypingModel
                                    ? 'Choose from the list'
                                    : 'Type a name instead'
                            }}
                        </button>
                    </template>
                    <template v-else>
                        {{ modelsProblem ?? 'No models to choose from yet.' }}
                        <button
                            type="button"
                            class="font-medium text-primary hover:underline"
                            @click="loadModels"
                        >
                            Try again
                        </button>
                    </template>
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
                except: ['config'],
            }"
            v-slot="{ processing }"
        >
            <Button type="submit" variant="outline" :loading="processing">
                Test the saved configuration
            </Button>
        </Form>
    </div>
</template>
