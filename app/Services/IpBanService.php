<?php

namespace App\Services;

use App\Support\TrustedProxies;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class IpBanService
{
    private const int CACHE_TTL = 3600;

    private const int MAX_LOGIN_ATTEMPTS = 2;

    private const int BAN_DAYS = 90;

    /** Machine endpoints that must answer with JSON, never a redirect or an HTML page. */
    public const array JSON_PATHS = ['mcp', 'mcp/*', 'oauth/token', 'oauth/register'];

    /**
     * Paths used by the Claude connector (MCP and OAuth discovery/token calls). Its
     * client has a library user agent and probes URLs that may not exist, so these
     * are neither blocked as bots nor ever the reason for a ban.
     */
    public const array CONNECTOR_PATHS = [...self::JSON_PATHS, 'oauth/authorize', 'oauth/token/refresh', '.well-known/oauth-*', '.well-known/openid-configuration'];

    /**
     * Determine if one of the visitor's addresses is banned.
     */
    public function isBanned(Request $request): bool
    {
        return array_any(
            $this->getAllRealClientIps($request),
            fn (string $ip): bool => Cache::remember("banned_ip_{$ip}", self::CACHE_TTL, fn () => DB::table('banned_ips')->where('ip', $ip)->exists()),
        );
    }

    /**
     * Ban every address of the visitor.
     */
    public function ban(Request $request, string $reason): void
    {
        // One Cloudflare address carries thousands of visitors. It only shows up here when the site is
        // behind Cloudflare and the setting says it is not.
        $allIps = array_values(array_filter(
            $this->getAllRealClientIps($request),
            fn (string $ip): bool => ! TrustedProxies::isCloudflare($ip),
        ));

        if ($allIps === []) {
            return;
        }

        $now = now();

        DB::table('banned_ips')->insertOrIgnore(
            array_map(fn (string $ip): array => ['ip' => $ip, 'reason' => $reason, 'created_at' => $now, 'updated_at' => $now], $allIps)
        );

        foreach ($allIps as $ip) {
            Cache::forget("banned_ip_{$ip}");
        }

        // Banning a proxy locks everybody out: say how to tell the app about it.
        if ($request->server('HTTP_X_FORWARDED_FOR') !== null && in_array((string) $request->server('REMOTE_ADDR'), $allIps, true)) {
            Log::warning('The banned IP sent forwarded headers. If it is your own reverse proxy, add it to TRUSTED_PROXIES and unban it.', [
                'category' => 'security',
                'ip' => $request->server('REMOTE_ADDR'),
            ]);
        }

        Log::warning('IP banned', [
            'category' => 'security',
            'ips' => $allIps,
            'reason' => $reason,
            'path' => $request->path(),
        ]);
    }

    /**
     * Count a failed login, and ban the visitor at the last allowed one.
     *
     * @return bool whether the visitor is banned now
     */
    public function recordFailedLogin(Request $request): bool
    {
        $ip = $this->getAllRealClientIps($request)[0] ?? null;

        if ($ip === null) {
            return false;
        }

        $key = "failed_login_{$ip}";

        Cache::add($key, 0, self::CACHE_TTL);
        $count = Cache::increment($key);

        Log::warning('Failed login attempt', [
            'category' => 'security',
            'ip' => $ip,
            'attempts' => $count,
        ]);

        if ($count < self::MAX_LOGIN_ATTEMPTS) {
            return false;
        }

        $this->ban($request, 'Failed login attempts');
        Cache::forget($key);

        return true;
    }

    /**
     * Forget the failed logins of a visitor who signed in after all.
     */
    public function forgetFailedLogins(Request $request): void
    {
        foreach ($this->getAllRealClientIps($request) as $ip) {
            Cache::forget("failed_login_{$ip}");
        }
    }

    /**
     * Unban one address.
     *
     * @return bool whether it was banned
     */
    public function unban(string $ip): bool
    {
        if ($this->lift(DB::table('banned_ips')->where('ip', $ip)) === 0) {
            return false;
        }

        Log::info('IP unbanned', [
            'category' => 'security',
            'ip' => $ip,
        ]);

        return true;
    }

    /**
     * Unban every address and return how many there were.
     */
    public function unbanAll(): int
    {
        return $this->lift(DB::table('banned_ips'));
    }

    /**
     * Unban the addresses whose ban has run its time and return how many there were.
     */
    public function unbanExpired(): int
    {
        return $this->lift(DB::table('banned_ips')->where('created_at', '<', now()->subDays(self::BAN_DAYS)));
    }

    /**
     * Determine if asking for this path, which matches no route, is a probe.
     */
    public function shouldBanPath(string $path): bool
    {
        // Browsers and password managers open /.well-known addresses by themselves.
        return ! Str::is(self::CONNECTOR_PATHS, $path)
            && ! Str::startsWith($path, ['assets', 'build', '.well-known'])
            && ! Str::endsWith($path, ['.js', '.css', '.map', '.ico', '.png', '.jpg', '.jpeg', '.gif', '.svg', '.woff', '.woff2', '.ttf', '.eot']);
    }

    /**
     * Delete the selected bans and return how many there were.
     */
    private function lift(Builder $bans): int
    {
        $ips = $bans->pluck('ip');
        $count = $bans->delete();

        foreach ($ips as $ip) {
            Cache::forget("banned_ip_{$ip}");
        }

        return $count;
    }

    /**
     * Get the visitor's own addresses, from the headers their connection may be believed about.
     *
     * @return list<string>
     */
    private function getAllRealClientIps(Request $request): array
    {
        $peer = $request->server('REMOTE_ADDR');

        // Connected directly, not through a known proxy: every header is the visitor's own claim.
        if (filled($peer) && ! TrustedProxies::contains($peer)) {
            return $this->extractPublicIps($peer);
        }

        $cameThroughCloudflare = filled($request->server('HTTP_CF_RAY')) || filled($request->server('HTTP_CF_VISITOR'));

        // Without CF-Connecting-IP the other headers cannot be trusted either.
        if ($cameThroughCloudflare && TrustedProxies::behindCloudflare()) {
            return array_values(array_unique([
                ...$this->extractPublicIps($request->server('HTTP_CF_CONNECTING_IPV6')),
                ...$this->extractPublicIps($request->server('HTTP_CF_CONNECTING_IP')),
            ]));
        }

        // Not behind Cloudflare: the proxy's own X-Real-IP, else the last X-Forwarded-For entry (the
        // one the proxy added; anything before it was sent by the visitor), else the peer itself.
        foreach (['HTTP_X_REAL_IP', 'HTTP_X_FORWARDED_FOR', 'REMOTE_ADDR'] as $header) {
            $ips = $this->extractPublicIps($request->server($header));

            if ($ips !== []) {
                return [end($ips)];
            }
        }

        return [];
    }

    /**
     * Get the valid public addresses of a comma-separated header, in their order.
     *
     * @return list<string>
     */
    private function extractPublicIps(?string $source): array
    {
        return array_values(array_filter(
            array_map(trim(...), explode(',', (string) $source)),
            fn (string $ip): bool => filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false,
        ));
    }
}
