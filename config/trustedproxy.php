<?php

use App\Support\TrustedProxies;

return [

    /*
    |--------------------------------------------------------------------------
    | Trusted Proxies
    |--------------------------------------------------------------------------
    |
    | Forwarded headers are only believed from these peers: private networks,
    | Cloudflare and the IPs or CIDR ranges listed in TRUSTED_PROXIES.
    |
    */

    'proxies' => TrustedProxies::ranges(env('TRUSTED_PROXIES')),

];
