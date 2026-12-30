<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class RejectArrayInput
{
    /**
     * Refuse lists on the Fortify routes: it changes some fields as text before validating them.
     *
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        abort_if(array_any($request->input(), fn (mixed $value): bool => is_array($value)), 400);

        return $next($request);
    }
}
