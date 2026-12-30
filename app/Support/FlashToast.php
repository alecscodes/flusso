<?php

namespace App\Support;

use Inertia\Inertia;

class FlashToast
{
    /**
     * Show a success message on the next page.
     */
    public static function success(string $message): void
    {
        Inertia::flash('toast', ['type' => 'success', 'message' => $message]);
    }

    /**
     * Show an error message on the next page.
     */
    public static function error(string $message): void
    {
        Inertia::flash('toast', ['type' => 'error', 'message' => $message]);
    }

    /**
     * Show a warning message on the next page.
     */
    public static function warning(string $message): void
    {
        Inertia::flash('toast', ['type' => 'warning', 'message' => $message]);
    }

    /**
     * Show an info message on the next page.
     */
    public static function info(string $message): void
    {
        Inertia::flash('toast', ['type' => 'info', 'message' => $message]);
    }
}
