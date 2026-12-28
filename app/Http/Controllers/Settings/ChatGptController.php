<?php

namespace App\Http\Controllers\Settings;

use App\Exceptions\ChatGptSignInException;
use App\Http\Controllers\Controller;
use App\Services\Ai\AiManager;
use App\Services\Ai\AiSettings;
use App\Services\Ai\ChatGptConnection;
use App\Support\FlashToast;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * Connects the owner's ChatGPT plan: start, paste the address they land on, disconnect.
 */
class ChatGptController extends Controller
{
    public const string SESSION_KEY = 'chatgpt_sign_in';

    public function store(Request $request, ChatGptConnection $chatGpt): RedirectResponse
    {
        $request->session()->put(self::SESSION_KEY, $chatGpt->begin($request->boolean('another_account')));

        return redirect()->route('settings.ai.edit');
    }

    public function update(Request $request, ChatGptConnection $chatGpt, AiSettings $settings, AiManager $ai): RedirectResponse
    {
        $validated = $request->validate(['address' => ['required', 'string', 'max:8000']]);
        $pending = $request->session()->get(self::SESSION_KEY);

        if (! is_array($pending)) {
            throw ValidationException::withMessages(['address' => 'This sign-in expired. Start again.']);
        }

        try {
            $chatGpt->complete($request->user(), $validated['address'], $pending);
        } catch (ChatGptSignInException $exception) {
            throw ValidationException::withMessages(['address' => $exception->getMessage()]);
        }

        $request->session()->forget(self::SESSION_KEY);
        $ai->forgetPlanLimit();
        $hadKey = $settings->hasApiKey();
        $settings->useChatGpt($chatGpt->models());

        if ($hadKey) {
            FlashToast::warning('ChatGPT is connected. The API key of the previous provider was removed: enter it again if you go back to it.');
        } elseif ($settings->all()['enabled']) {
            FlashToast::success("You're using your ChatGPT plan. Manage how much Flusso may use in ChatGPT settings.");
        } else {
            FlashToast::warning('ChatGPT is connected, but its models could not be listed: enter one below and enable AI.');
        }

        return redirect()->route('settings.ai.edit');
    }

    public function destroy(Request $request, ChatGptConnection $chatGpt): RedirectResponse
    {
        $request->session()->forget(self::SESSION_KEY);

        if ($chatGpt->disconnect()) {
            FlashToast::success('ChatGPT disconnected.');
        } else {
            FlashToast::warning('ChatGPT disconnected here, but OpenAI did not confirm it: remove Flusso in ChatGPT settings too.');
        }

        return redirect()->route('settings.ai.edit');
    }
}
