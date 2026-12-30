<?php

namespace App\Support;

use App\Models\Setting;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\HttpFoundation\IpUtils;
use Throwable;

/**
 * The only peers whose client-IP headers are believed: a reverse proxy on a private
 * network (Traefik, Caddy, nginx in Docker), Cloudflare's edge, and whatever
 * TRUSTED_PROXIES adds. Anyone else could name any IP and dodge, or cause, a ban.
 * Sites without Cloudflare can say so: then its headers are a visitor's own claim too.
 */
class TrustedProxies
{
    private const string CLOUDFLARE_KEY = 'behind_cloudflare';

    private const int CACHE_SECONDS = 600;

    /** https://www.cloudflare.com/ips/ */
    private const array CLOUDFLARE = [
        '173.245.48.0/20', '103.21.244.0/22', '103.22.200.0/22', '103.31.4.0/22', '141.101.64.0/18',
        '108.162.192.0/18', '190.93.240.0/20', '188.114.96.0/20', '197.234.240.0/22', '198.41.128.0/17',
        '162.158.0.0/15', '104.16.0.0/13', '104.24.0.0/14', '172.64.0.0/13', '131.0.72.0/22',
        '2400:cb00::/32', '2606:4700::/32', '2803:f800::/32', '2405:b500::/32', '2405:8100::/32',
        '2a06:98c0::/29', '2c0f:f248::/32',
    ];

    /**
     * List every trusted range, with the ones of the deployment added.
     *
     * @param  string|null  $extra  comma-separated IPs or CIDR ranges
     * @return list<string>
     */
    public static function ranges(?string $extra): array
    {
        $extra = array_map(trim(...), explode(',', (string) $extra));

        return [...IpUtils::PRIVATE_SUBNETS, ...self::CLOUDFLARE, ...array_values(array_filter($extra))];
    }

    /**
     * Determine if the headers of this peer are believed.
     */
    public static function contains(?string $ip): bool
    {
        return $ip !== null && $ip !== '' && IpUtils::checkIp($ip, (array) config('trustedproxy.proxies'));
    }

    /**
     * Whether Cloudflare's headers count. On until the owner says otherwise.
     */
    public static function behindCloudflare(): bool
    {
        // This runs before every request, even the health check of an instance without a database yet.
        try {
            return (bool) Cache::remember(self::CLOUDFLARE_KEY, self::CACHE_SECONDS, fn () => (int) Setting::get(self::CLOUDFLARE_KEY, 1));
        } catch (Throwable) {
            return true;
        }
    }

    /**
     * Remember whether Cloudflare is in front of this site.
     */
    public static function setBehindCloudflare(bool $enabled): void
    {
        Setting::set(self::CLOUDFLARE_KEY, $enabled ? '1' : '0');
        Cache::put(self::CLOUDFLARE_KEY, (int) $enabled, self::CACHE_SECONDS);
    }

    /**
     * Stop believing Cloudflare's addresses for this request.
     */
    public static function withoutCloudflare(): void
    {
        config(['trustedproxy.proxies' => array_values(array_diff((array) config('trustedproxy.proxies'), self::CLOUDFLARE))]);
    }

    /**
     * Whether an address belongs to Cloudflare, whatever the owner said about using it.
     */
    public static function isCloudflare(?string $ip): bool
    {
        return $ip !== null && IpUtils::checkIp($ip, self::CLOUDFLARE);
    }

    /**
     * Whether this request really came through Cloudflare. Its own headers prove nothing, because any visitor
     * can send them: the address that connected to the outermost proxy of this site has to be Cloudflare's.
     */
    public static function cameThroughCloudflare(Request $request): bool
    {
        $address = $request->server('REMOTE_ADDR');
        $forwardedFor = array_map(trim(...), explode(',', (string) $request->server('HTTP_X_FORWARDED_FOR')));

        while (self::contains($address) && ! self::isCloudflare($address)) {
            $address = array_pop($forwardedFor);
        }

        return self::isCloudflare($address);
    }
}
