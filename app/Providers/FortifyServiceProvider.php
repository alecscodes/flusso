<?php

namespace App\Providers;

use App\Actions\Fortify\CreateNewUser;
use App\Actions\Fortify\ResetUserPassword;
use App\Models\Setting;
use App\Models\User;
use App\Services\IpBanService;
use Illuminate\Auth\Events\Failed;
use Illuminate\Auth\Events\Login;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Laravel\Fortify\Contracts\FailedPasswordResetLinkRequestResponse;
use Laravel\Fortify\Features;
use Laravel\Fortify\Fortify;
use Laravel\Fortify\Http\Responses\SuccessfulPasswordResetLinkRequestResponse;

class FortifyServiceProvider extends ServiceProvider
{
    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Fortify::resetUserPasswordsUsing(ResetUserPassword::class);
        Fortify::createUsersUsing(CreateNewUser::class);

        // Never the Host header of the request: whoever asks for the mail chooses that one.
        ResetPassword::createUrlUsing(fn (User $user, string $token): string => rtrim((string) config('app.url'), '/').route('password.reset', ['token' => $token, 'email' => $user->email], absolute: false));

        // The same answer for an unknown address, so nobody can find out which one the owner signs in with.
        $this->app->bind(FailedPasswordResetLinkRequestResponse::class, fn () => new SuccessfulPasswordResetLinkRequestResponse(Password::RESET_LINK_SENT));

        $this->configureViews();
        $this->configureRateLimiting();
        $this->banRepeatedFailedLogins();
    }

    /**
     * Ban visitors who keep failing to sign in; a successful login starts the count again.
     */
    private function banRepeatedFailedLogins(): void
    {
        Event::listen(Failed::class, fn () => abort_if(app(IpBanService::class)->recordFailedLogin(request()), 403, 'Access denied'));
        Event::listen(Login::class, fn () => app(IpBanService::class)->forgetFailedLogins(request()));
    }

    /**
     * Render the authentication pages with Inertia.
     */
    private function configureViews(): void
    {
        Fortify::loginView(fn (Request $request) => Inertia::render('Auth/Login', [
            'canRegister' => Features::enabled(Features::registration()) && Setting::isRegistrationAllowed(),
            'status' => $request->session()->get('status'),
        ]));

        Fortify::resetPasswordView(fn (Request $request) => Inertia::render('Auth/ResetPassword', [
            'email' => $request->email,
            'token' => $request->route('token'),
        ]));

        Fortify::requestPasswordResetLinkView(fn (Request $request) => Inertia::render('Auth/ForgotPassword', [
            'status' => $request->session()->get('status'),
        ]));

        Fortify::registerView(function () {
            abort_unless(Setting::isRegistrationAllowed(), 403, 'Registration is currently disabled.');

            return Inertia::render('Auth/Register');
        });

        Fortify::twoFactorChallengeView(fn () => Inertia::render('Auth/TwoFactorChallenge'));

        Fortify::confirmPasswordView(fn () => Inertia::render('Auth/ConfirmPassword'));
    }

    /**
     * Limit the login and two-factor attempts.
     */
    private function configureRateLimiting(): void
    {
        RateLimiter::for('two-factor', function (Request $request): array {
            $userId = $request->session()->get('login.id');

            // The hour stops somebody who has the password from trying codes for weeks.
            return [Limit::perMinute(5)->by("minute:{$userId}"), Limit::perHour(20)->by("hour:{$userId}")];
        });

        RateLimiter::for('login', function (Request $request) {
            // This runs before the validation, so anything can be in the field.
            $username = $request->input(Fortify::username());

            return Limit::perMinute(5)->by(Str::transliterate(Str::lower(is_string($username) ? $username : '').'|'.$request->ip()));
        });
    }
}
