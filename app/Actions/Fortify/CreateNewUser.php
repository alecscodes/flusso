<?php

namespace App\Actions\Fortify;

use App\Concerns\PasswordValidationRules;
use App\Concerns\ProfileValidationRules;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Laravel\Fortify\Contracts\CreatesNewUsers;

class CreateNewUser implements CreatesNewUsers
{
    use PasswordValidationRules, ProfileValidationRules;

    /**
     * Validate and create a newly registered user.
     *
     * @param  array<string, string>  $input
     */
    public function create(array $input): User
    {
        $this->ensureRegistrationIsAllowed();

        Validator::make($input, [
            ...$this->profileRules(),
            'password' => $this->passwordRules(),
            'terms' => ['accepted'],
        ])->validate();

        return DB::transaction(function () use ($input): User {
            // Again, now that nobody else can write: two people may open a new instance at the same moment.
            $this->ensureRegistrationIsAllowed();

            // The first user closes the registration behind them.
            if (User::doesntExist()) {
                Setting::set('registration_enabled', '0');
            }

            return User::create([
                'name' => $input['name'],
                'email' => $input['email'],
                'password' => $input['password'],
            ]);
        });
    }

    /**
     * Refuse the registration while it is closed.
     *
     * @throws ValidationException
     */
    private function ensureRegistrationIsAllowed(): void
    {
        if (! Setting::isRegistrationAllowed()) {
            throw ValidationException::withMessages(['email' => __('Registration is currently disabled.')]);
        }
    }
}
