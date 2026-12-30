<?php

namespace App\Http\Middleware;

use App\Support\TrustedProxies;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class CloudflareClientIp
{
    /**
     * Traefik replaces X-Forwarded-For with the Cloudflare edge IP, so $request->ip()
     * would return Cloudflare. CF-Connecting-IP has the visitor's address, but only
     * counts when Cloudflare itself sent the request: from anybody else it is a claim.
     */
    public function handle(Request $request, Closure $next): Response
    {
        if (! TrustedProxies::behindCloudflare()) {
            TrustedProxies::withoutCloudflare();

            return $next($request);
        }

        $ip = $request->header('CF-Connecting-IP');

        if ($ip !== null && TrustedProxies::cameThroughCloudflare($request)) {
            $request->headers->set('X-Forwarded-For', $ip);
        }

        return $next($request);
    }
}
