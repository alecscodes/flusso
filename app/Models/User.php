<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Exists;
use Laravel\Fortify\TwoFactorAuthenticatable;
use Laravel\Passport\Contracts\OAuthenticatable;
use Laravel\Passport\HasApiTokens;

#[Fillable(['name', 'email', 'password', 'reset_date', 'count_advances_until_settled'])]
#[Hidden(['password', 'two_factor_secret', 'two_factor_recovery_codes', 'remember_token'])]
class User extends Authenticatable implements OAuthenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasApiTokens, HasFactory, Notifiable, TwoFactorAuthenticatable;

    /**
     * Mirrors the column default, so a freshly created user has the attribute too.
     *
     * @var array<string, mixed>
     */
    protected $attributes = ['reset_date' => null, 'count_advances_until_settled' => true];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'count_advances_until_settled' => 'boolean',
            'two_factor_confirmed_at' => 'datetime',
        ];
    }

    /**
     * Get the accounts of the user.
     *
     * @return HasMany<Account, $this>
     */
    public function accounts(): HasMany
    {
        return $this->hasMany(Account::class);
    }

    /**
     * Get the categories of the user.
     *
     * @return HasMany<Category, $this>
     */
    public function categories(): HasMany
    {
        return $this->hasMany(Category::class);
    }

    /**
     * Get the transactions of the user.
     *
     * @return HasMany<Transaction, $this>
     */
    public function transactions(): HasMany
    {
        return $this->hasMany(Transaction::class);
    }

    /**
     * Get the counterparties of the user.
     *
     * @return HasMany<Counterparty, $this>
     */
    public function counterparties(): HasMany
    {
        return $this->hasMany(Counterparty::class);
    }

    /**
     * Get the statements of the user.
     *
     * @return HasMany<Statement, $this>
     */
    public function statements(): HasMany
    {
        return $this->hasMany(Statement::class);
    }

    /**
     * Get the recurring payments of the user.
     *
     * @return HasMany<RecurringPayment, $this>
     */
    public function recurringPayments(): HasMany
    {
        return $this->hasMany(RecurringPayment::class);
    }

    /**
     * Get the dismissed recurring payment suggestions of the user.
     *
     * @return HasMany<DismissedRecurringSuggestion, $this>
     */
    public function dismissedRecurringSuggestions(): HasMany
    {
        return $this->hasMany(DismissedRecurringSuggestion::class);
    }

    /**
     * Get the payments of the user.
     *
     * @return HasMany<Payment, $this>
     */
    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class);
    }

    /**
     * Validation: the value is the id of one of this user's live accounts,
     * or of `$keepArchived` (the account an edited row already uses).
     */
    public function ownedAccountRule(?int $keepArchived = null): Exists
    {
        return Rule::exists('accounts', 'id')->where('user_id', $this->id)
            ->using(fn ($query) => $query->where(fn ($query) => $query->whereNull('deleted_at')->when($keepArchived, fn ($query) => $query->orWhere('id', $keepArchived))));
    }

    /**
     * Validation: the value is the id of one of this user's live categories,
     * or of `$keepArchived` (the category an edited row already uses).
     */
    public function ownedCategoryRule(?int $keepArchived = null): Exists
    {
        return Rule::exists('categories', 'id')->where('user_id', $this->id)
            ->using(fn ($query) => $query->where(fn ($query) => $query->whereNull('deleted_at')->when($keepArchived, fn ($query) => $query->orWhere('id', $keepArchived))));
    }

    /**
     * The current financial period, from the reset day to the day before the next
     * one. The reset day is clamped to the month's length (31 -> Feb 28/29).
     * With `$at`, the period that contains that moment instead of the current one.
     *
     * @return array{start: CarbonImmutable, end: CarbonImmutable}
     */
    public function getFinancialPeriod(?CarbonInterface $at = null): array
    {
        $now = CarbonImmutable::instance($at ?? now());
        $month = $now->startOfMonth();

        if ($this->reset_date === null) {
            return ['start' => $month, 'end' => $month->endOfMonth()];
        }

        $resetDayIn = fn (CarbonImmutable $m): CarbonImmutable => $m->addDays(min((int) $this->reset_date, $m->daysInMonth) - 1);

        $start = $resetDayIn($month);

        if ($now->lt($start)) {
            $start = $resetDayIn($month->subMonth());
            $nextStart = $resetDayIn($month);
        } else {
            $nextStart = $resetDayIn($month->addMonth());
        }

        return ['start' => $start, 'end' => $nextStart->subDay()->endOfDay()];
    }
}
