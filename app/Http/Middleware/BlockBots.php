<?php

namespace App\Http\Middleware;

use App\Services\IpBanService;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

class BlockBots
{
    private const array BOT_PATTERNS = [
        'bot', 'spider', 'scraper', 'crawl', 'slurp', 'sogou', 'ia_archiver',
        'ahrefs', 'semrush', 'facebookexternalhit', 'embedly', 'quora', 'pinterest', 'whatsapp',
        'flipboard', 'tumblr', 'skypeuripreview', 'nuzzel', 'qwantify', 'bitrix', 'wget',
        'curl', 'python', 'java', 'php', 'ruby', 'scrapy', 'http',
        'libwww', 'lwp-trivial', 'rest-client',
    ];

    /**
     * Handle an incoming request.
     */
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->is(IpBanService::CONNECTOR_PATHS)) {
            return $next($request);
        }

        $userAgent = strtolower($request->userAgent() ?? '');

        // Many bots send no user agent at all.
        abort_if($userAgent === '' || Str::contains($userAgent, self::BOT_PATTERNS), 403, 'Access denied');

        $response = $next($request);

        $response->headers->set('X-Robots-Tag', 'noindex, nofollow, noarchive, nosnippet, noimageindex');

        return $response;
    }
}
