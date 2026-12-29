<?php

use App\Http\Middleware\AddSecurityHeaders;
use App\Http\Middleware\BlockBots;
use App\Http\Middleware\CheckBannedIp;
use App\Http\Middleware\CloudflareClientIp;
use App\Http\Middleware\HandleAppearance;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RejectMalformedInput;
use App\Services\IpBanService;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Middleware\AddLinkHeadersForPreloadedAssets;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // Trusted proxies come from config/trustedproxy.php.
        $middleware->prepend([AddSecurityHeaders::class, CloudflareClientIp::class]);
        $middleware->append(RejectMalformedInput::class);
        $middleware->encryptCookies(except: ['appearance']);

        $middleware->web(prepend: [
            BlockBots::class,
            CheckBannedIp::class,
        ]);

        $middleware->web(append: [
            HandleAppearance::class,
            HandleInertiaRequests::class,
            AddLinkHeadersForPreloadedAssets::class,
        ]);

        // A changed password signs out every other session.
        $middleware->authenticateSessions();
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // MCP clients get a 401 they can act on, never a redirect to the login page.
        $exceptions->shouldRenderJsonWhen(fn (Request $request, Throwable $e) => $request->is(IpBanService::JSON_PATHS) || $request->expectsJson());

        $exceptions->render(function (Throwable $e, Request $request) {
            // Probes end in an HTTP error (404, or 403 from the storage route's signature check); a crash is not a probe.
            if (! ($e instanceof HttpExceptionInterface)) {
                return null;
            }

            $service = app(IpBanService::class);

            // If IP is already banned, return 403 immediately
            if ($service->isBanned($request)) {
                return response('Access denied', 403);
            }

            // Any website can make its visitors' browsers ask for an address here: not their doing.
            if ($request->header('Sec-Fetch-Site') === 'cross-site') {
                return null;
            }

            $path = $request->path();

            // Handle storage paths - ban if file doesn't exist
            if (str_starts_with($path, 'storage/')) {
                $filePath = storage_path('app/public/'.ltrim(substr($path, 8), '/'));

                if (! file_exists($filePath)) {
                    Log::warning('Suspicious path access attempt', [
                        'category' => 'security',
                        'path' => $path,
                    ]);

                    $service->ban($request, "Non-existent storage file: {$path}");

                    return response('Access denied', 403);
                }

                // File exists - let normal 404 handling proceed
                return null;
            }

            // Only a path that matches no route is probing; a 404 from a matched route
            // (e.g. a payment deleted in another tab) must never ban the owner.
            if (! ($e instanceof NotFoundHttpException) || $request->route() !== null) {
                return null;
            }

            // Check if path should be banned
            if (! $service->shouldBanPath($path)) {
                return null;
            }

            Log::warning('Suspicious path access attempt', [
                'category' => 'security',
                'path' => $path,
            ]);

            $service->ban($request, "Non-existent route: {$path}");

            return response('Access denied', 403);
        });
    })->create();
