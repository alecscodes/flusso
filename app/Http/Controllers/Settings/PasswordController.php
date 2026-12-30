<?php

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use App\Http\Requests\Settings\PasswordUpdateRequest;
use App\Services\ConnectedAppService;
use App\Support\FlashToast;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

class PasswordController extends Controller
{
    /**
     * Show the user's password settings page.
     */
    public function edit(): Response
    {
        return Inertia::render('Settings/Password');
    }

    /**
     * Update the user's password and disconnect their apps, in case somebody else connected one.
     */
    public function update(PasswordUpdateRequest $request, ConnectedAppService $connectedApps): RedirectResponse
    {
        $hadApps = DB::transaction(function () use ($request, $connectedApps): bool {
            $request->user()->update([
                'password' => $request->validated('password'),
            ]);

            return $connectedApps->revoke($request->user());
        });

        FlashToast::success($hadApps ? 'Password updated. Connect your apps (e.g. Claude) again.' : 'Password updated.');

        return redirect()->route('user-password.edit');
    }
}
