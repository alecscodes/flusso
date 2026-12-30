<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Arr;
use Symfony\Component\HttpFoundation\Response;

class RejectMalformedInput
{
    /**
     * Refuse text that is not UTF-8: once stored, it can never be sent to a page as JSON.
     *
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $isText = mb_check_encoding($request->input(), 'UTF-8')
            && array_all(Arr::flatten($request->allFiles()), fn (UploadedFile $file): bool => mb_check_encoding($file->getClientOriginalName(), 'UTF-8'));

        abort_unless($isText, 400);

        return $next($request);
    }
}
