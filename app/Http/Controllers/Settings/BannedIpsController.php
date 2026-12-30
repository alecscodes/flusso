<?php

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use App\Http\Requests\Settings\UnbanIpRequest;
use App\Services\IpBanService;
use App\Support\FlashToast;
use App\Support\TrustedProxies;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

class BannedIpsController extends Controller
{
    /**
     * Display the banned IPs page.
     */
    public function index(Request $request): Response
    {
        $peer = $request->server('REMOTE_ADDR');
        $bannedIps = DB::table('banned_ips')
            ->orderBy('created_at', 'desc')
            ->orderBy('id', 'desc')
            ->paginate(50)
            ->through(fn ($ip) => [
                'ip' => $ip->ip,
                'reason' => $ip->reason,
                'banned_at' => Date::parse($ip->created_at)->toIso8601String(),
            ]);

        return Inertia::render('Settings/BannedIps', [
            'bannedIps' => $bannedIps,
            'access' => [
                'behind_cloudflare' => TrustedProxies::behindCloudflare(),
                'through_cloudflare' => TrustedProxies::cameThroughCloudflare($request),
                'your_ip' => $request->ip(),
                // A public address that passes visitors on without being trusted: a ban would hit all of them.
                'unknown_proxy' => $request->server('HTTP_X_FORWARDED_FOR') !== null && ! TrustedProxies::contains($peer) && ! TrustedProxies::isCloudflare($peer) ? $peer : null,
            ],
        ]);
    }

    /**
     * Unban a specific IP address.
     */
    public function destroy(UnbanIpRequest $request, IpBanService $ipBanService): RedirectResponse
    {
        $ip = $request->validated('ip');

        if ($ipBanService->unban($ip)) {
            FlashToast::success("IP address {$ip} has been unbanned.");
        } else {
            FlashToast::error("IP address {$ip} was not found in the banned list.");
        }

        return redirect()->route('settings.banned-ips.index');
    }
}
