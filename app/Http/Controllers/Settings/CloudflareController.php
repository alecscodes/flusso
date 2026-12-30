<?php

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use App\Http\Requests\Settings\CloudflareUpdateRequest;
use App\Support\FlashToast;
use App\Support\TrustedProxies;
use Illuminate\Http\RedirectResponse;

class CloudflareController extends Controller
{
    /**
     * Say whether Cloudflare is in front of this site, so its headers can be believed.
     */
    public function __invoke(CloudflareUpdateRequest $request): RedirectResponse
    {
        $enabled = $request->boolean('enabled');

        // Without its headers everybody would look like Cloudflare, and one ban would lock everybody out.
        if (! $enabled && TrustedProxies::cameThroughCloudflare($request)) {
            FlashToast::error('You are visiting through Cloudflare right now, so this has to stay on.');

            return redirect()->route('settings.banned-ips.index');
        }

        TrustedProxies::setBehindCloudflare($enabled);
        FlashToast::success($enabled ? 'Cloudflare headers are used again.' : 'Cloudflare headers are ignored from now on.');

        return redirect()->route('settings.banned-ips.index');
    }
}
