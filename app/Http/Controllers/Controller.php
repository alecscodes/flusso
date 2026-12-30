<?php

namespace App\Http\Controllers;

use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;

abstract class Controller
{
    use AuthorizesRequests;

    /**
     * Send a request for a page past the last one to the last page, which is where the list shrank to.
     *
     * @param  LengthAwarePaginator<int, mixed>  $paginator
     */
    protected function redirectPastLastPage(LengthAwarePaginator $paginator): void
    {
        abort_if($paginator->currentPage() > $paginator->lastPage(), redirect()->to($paginator->url($paginator->lastPage())));
    }
}
