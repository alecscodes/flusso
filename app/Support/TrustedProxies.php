<?php

namespace App\Support;

use Symfony\Component\HttpFoundation\IpUtils;

/**
 * The only peers whose client-IP headers are believed: a reverse proxy on a private
 * network (Traefik, Caddy, nginx in Docker), Cloudflare's edge, and whatever
 * TRUSTED_PROXIES adds. Anyone else could name any IP and dodge, or cause, a ban.
 */
class TrustedProxies
{
    /** https://www.cloudflare.com/ips/ */
    private const array CLOUDFLARE = [
        '173.245.48.0/20', '103.21.244.0/22', '103.22.200.0/22', '103.31.4.0/22', '141.101.64.0/18',
        '108.162.192.0/18', '190.93.240.0/20', '188.114.96.0/20', '197.234.240.0/22', '198.41.128.0/17',
        '162.158.0.0/15', '104.16.0.0/13', '104.24.0.0/14', '172.64.0.0/13', '131.0.72.0/22',
        '2400:cb00::/32', '2606:4700::/32', '2803:f800::/32', '2405:b500::/32', '2405:8100::/32',
        '2a06:98c0::/29', '2c0f:f248::/32',
    ];

    /**
     * @param  string|null  $extra  comma-separated IPs or CIDR ranges
     * @return list<string>
     */
    public static function ranges(?string $extra): array
    {
        $extra = array_map(trim(...), explode(',', (string) $extra));

        return [...IpUtils::PRIVATE_SUBNETS, ...self::CLOUDFLARE, ...array_values(array_filter($extra))];
    }

    public static function contains(?string $ip): bool
    {
        return $ip !== null && $ip !== '' && IpUtils::checkIp($ip, (array) config('trustedproxy.proxies'));
    }
}
