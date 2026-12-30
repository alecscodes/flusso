import { models as listModels } from '@/routes/settings/ai';
import type { AiModel } from '@/types';
import { useHttp } from '@inertiajs/vue3';
import { ref } from 'vue';

interface AiSource {
    driver: string;
    url: string;
    api_key: string;
}

/**
 * The models of the provider in the form, listed by the provider itself, or why it did not.
 */
export function useAiModels(source: () => AiSource) {
    const http = useHttp<AiSource>({ driver: '', url: '', api_key: '' });
    const models = ref<AiModel[]>([]);
    const problem = ref<string | null>(null);
    const loading = ref(false);
    // Only the newest request may set the list.
    let latestRequest = 0;

    const load = async (): Promise<void> => {
        const request = ++latestRequest;
        Object.assign(http, source());
        models.value = [];
        problem.value = null;
        loading.value = true;

        try {
            const answer = (await http.submit(listModels())) as
                { models: AiModel[]; problem: string | null } | undefined;

            if (request === latestRequest) {
                models.value = answer?.models ?? [];
                problem.value =
                    answer?.problem ??
                    http.errors.url ??
                    http.errors.api_key ??
                    null;
            }
        } catch {
            if (request === latestRequest) {
                problem.value =
                    http.errors.url ??
                    'The models could not be listed right now.';
            }
        } finally {
            if (request === latestRequest) {
                loading.value = false;
            }
        }
    };

    return { models, problem, loading, load };
}
