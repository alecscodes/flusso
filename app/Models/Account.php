<?php

namespace App\Models;

use App\Services\SettlementService;
use Database\Factories\AccountFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class Account extends Model
{
    /** @use HasFactory<AccountFactory> */
    use HasFactory, SoftDeletes;

    protected $fillable = [
        'user_id',
        'name',
        'currency',
        'initial_balance',
        'is_savings',
        'alert_threshold',
    ];

    /**
     * Get the attributes that should be cast.
     */
    protected function casts(): array
    {
        return [
            'balance' => 'decimal:2',
            'initial_balance' => 'decimal:2',
            'is_savings' => 'boolean',
            'alert_threshold' => 'decimal:2',
        ];
    }

    /**
     * Get the user that owns the account.
     *
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Get the recurring payments for the account.
     *
     * @return HasMany<RecurringPayment, $this>
     */
    public function recurringPayments(): HasMany
    {
        return $this->hasMany(RecurringPayment::class);
    }

    /**
     * Get the payments for the account.
     *
     * @return HasMany<Payment, $this>
     */
    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class);
    }

    /**
     * The balance the ledger dictates: initial balance + income - expenses
     * - transfers out + amounts received by transfers in (soft-deleted rows excluded), summed in whole cents.
     */
    public function ledgerBalance(): string
    {
        $cents = Transaction::query()
            ->forAccount($this->id)
            ->selectRaw(
                "coalesce(sum(round(100 * case when to_account_id = ? then to_amount when type = 'income' then amount else -amount end)), 0) as cents",
                [$this->id],
            )
            ->value('cents');

        return SettlementService::decimal(SettlementService::cents($this->initial_balance) + (int) $cents);
    }

    /**
     * Store the ledger's balance; the only writer of `accounts.balance`.
     */
    public function recalculateBalance(): void
    {
        $this->forceFill(['balance' => $this->ledgerBalance()])->saveQuietly();
    }
}
