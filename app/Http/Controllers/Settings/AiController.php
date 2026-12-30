<?php

namespace App\Http\Controllers\Settings;

use App\Ai\Agents\ConnectionCheckAgent;
use App\Enums\AiFeature;
use App\Http\Controllers\Controller;
use App\Http\Requests\Settings\AiModelsRequest;
use App\Http\Requests\Settings\AiSettingsUpdateRequest;
use App\Services\Ai\AiManager;
use App\Services\Ai\AiSettings;
use App\Services\Ai\AiUsage;
use App\Services\Ai\ChatGptConnection;
use App\Services\Ai\ClaudeCode;
use App\Services\Ai\ModelCatalog;
use App\Services\Ai\ProviderFailure;
use App\Support\FlashToast;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Throwable;

class AiController extends Controller
{
    /**
     * Show the AI settings. The API key is never sent to the browser, only whether one is stored.
     */
    public function edit(Request $request, AiSettings $settings, AiManager $ai, AiUsage $usage, ChatGptConnection $chatGpt, ClaudeCode $claudeCode): Response
    {
        $config = $settings->all();
        $pending = $request->session()->get(ChatGptController::SESSION_KEY);

        return Inertia::render('Settings/Ai', [
            'config' => [
                'enabled' => $config['enabled'],
                'driver' => $config['driver'],
                'url' => $config['url'],
                'model' => $config['model'],
                'has_api_key' => $config['api_key'] !== null,
                'vision' => $config['vision'],
                'monthly_limit' => $config['monthly_limit'],
                'features' => $config['features'],
            ],
            'usage' => $usage->thisMonth(),
            'chatgpt' => [
                ...$chatGpt->status(),
                'sign_in_url' => is_array($pending) && $pending['expires_at'] > now()->getTimestamp() ? $pending['url'] : null,
                'usage_url' => ChatGptConnection::USAGE_URL,
                'limit_reached' => $ai->isPlanLimitReached(AiSettings::CHATGPT),
            ],
            'claudeCode' => ['installed' => $claudeCode->isInstalled(), 'home' => $claudeCode->home(), 'limit_reached' => $ai->isPlanLimitReached(AiSettings::CLAUDE_CODE)],
            'drivers' => AiSettings::DRIVERS,
            'features' => array_map(fn (AiFeature $feature) => $feature->value, AiFeature::cases()),
        ]);
    }

    /**
     * List the models of the provider in the form, saved or not, or say why that did not work.
     */
    public function models(AiModelsRequest $request, AiSettings $settings, ModelCatalog $catalog): JsonResponse
    {
        $config = $settings->fromForm($request->validated());
        $missing = $catalog->missing($config);

        if ($missing !== null) {
            return response()->json(['models' => [], 'problem' => $missing]);
        }

        try {
            return response()->json(['models' => $catalog->models($config), 'problem' => null]);
        } catch (Throwable $exception) {
            return response()->json([
                'models' => [],
                'problem' => ProviderFailure::describe($exception, $settings->usableKey($config)) ?? 'The provider did not list its models.',
            ]);
        }
    }

    /**
     * Save the AI settings, and say so when the stored key did not survive a change of provider.
     */
    public function update(AiSettingsUpdateRequest $request, AiSettings $settings): RedirectResponse
    {
        $hadKey = $settings->hasApiKey();

        $settings->save($request->validated());

        if ($hadKey && ! $settings->hasApiKey() && ! $request->boolean('clear_api_key')) {
            FlashToast::warning('AI settings saved. The stored key belonged to the previous provider, so it was removed: enter the key of the new one if it needs one.');
        } else {
            FlashToast::success('AI settings saved.');
        }

        return redirect()->route('settings.ai.edit');
    }

    /**
     * Send a tiny prompt with the saved settings to see whether the model answers.
     */
    public function test(AiManager $ai): RedirectResponse
    {
        if (! $ai->isEnabled()) {
            FlashToast::error('Save a complete configuration with AI enabled first.');

            return redirect()->route('settings.ai.edit');
        }

        $ai->forgetPlanLimit();
        $response = $ai->prompt(new ConnectionCheckAgent, 'Ping', timeout: 60);

        if ($response === null) {
            FlashToast::error($ai->problem() ?? 'The model did not answer. Check the URL, the key and the model name.');
        } else {
            FlashToast::success('The model answered.');
        }

        return redirect()->route('settings.ai.edit');
    }
}
