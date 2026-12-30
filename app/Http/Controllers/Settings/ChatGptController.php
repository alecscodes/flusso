<?php

namespace App\Http\Controllers\Settings;

use App\Exceptions\ChatGptSignInException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Settings\ChatGptUpdateRequest;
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

    /**
     * Start a sign-in and keep it in the session until the address is pasted.
     */
    public function store(Request $request, ChatGptConnection $chatGpt): RedirectResponse
    {
        $request->session()->put(self::SESSION_KEY, $chatGpt->begin($request->boolean('another_account')));

        return redirect()->route('settings.ai.edit');
    }

    /**
     * Finish the sign-in with the pasted address and use the plan from now on.
     */
    public function update(ChatGptUpdateRequest $request, ChatGptConnection $chatGpt, AiSettings $settings, AiManager $ai): RedirectResponse
    {
        $pending = $request->session()->get(self::SESSION_KEY);

        if (! is_array($pending)) {
            throw ValidationException::withMessages(['address' => 'This sign-in expired. Start again.']);
        }

        try {
            $chatGpt->complete($request->user(), $request->validated('address'), $pending);
        } catch (ChatGptSignInException $exception) {
            throw ValidationException::withMessages(['address' => $exception->getMessage()]);
        }

        $request->session()->forget(self::SESSION_KEY);
        $hadKey = $settings->hasApiKey();
        $settings->useChatGpt($chatGpt->models());
        $ai->forgetPlanLimit();

        if ($hadKey) {
            FlashToast::warning('ChatGPT is connected. The API key of the previous provider was removed: enter it again if you go back to it.');
        } elseif ($settings->all()['enabled']) {
            FlashToast::success("You're using your ChatGPT plan. Manage how much Flusso may use in ChatGPT settings.");
        } else {
            FlashToast::warning('ChatGPT is connected, but its models could not be listed: enter one below and enable AI.');
        }

        return redirect()->route('settings.ai.edit');
    }

    /**
     * Disconnect the plan, here and at OpenAI.
     */
    public function destroy(Request $request, ChatGptConnection $chatGpt): RedirectResponse
    {
        $request->session()->forget(self::SESSION_KEY);

        try {
            if ($chatGpt->disconnect()) {
                FlashToast::success('ChatGPT disconnected.');
            } else {
                FlashToast::warning('ChatGPT disconnected here, but OpenAI did not confirm it: remove Flusso in ChatGPT settings too.');
            }
        } catch (ChatGptSignInException $exception) {
            FlashToast::error($exception->getMessage());
        }

        return redirect()->route('settings.ai.edit');
    }
}
