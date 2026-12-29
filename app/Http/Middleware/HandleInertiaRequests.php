<?php

namespace App\Http\Middleware;

use App\Services\CurrencyService;
use Illuminate\Http\Request;
use Illuminate\Validation\Rules\Password;
use Inertia\Middleware;

class HandleInertiaRequests extends Middleware
{
    /**
     * The root template that's loaded on the first page visit.
     *
     * @see https://inertiajs.com/server-side-setup#root-template
     *
     * @var string
     */
    protected $rootView = 'app';

    /**
     * Define the props that are shared by default.
     *
     * @see https://inertiajs.com/shared-data
     *
     * @return array<string, mixed>
     */
    public function share(Request $request): array
    {
        return [
            ...parent::share($request),
            'name' => config('app.name'),
            'passwordRules' => Password::defaults()->toPasswordRulesString(),
            'auth' => [
                'user' => $request->user(),
                'canManageInstance' => (bool) $request->user()?->can('manage-instance'),
            ],
            // A closure, so it runs after the controller has added up the page's totals.
            'missingRates' => fn (): array => app(CurrencyService::class)->missingRates(),
        ];
    }
}
