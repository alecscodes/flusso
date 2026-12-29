<?php

namespace App\Models;

use App\Casts\DateOnly;
use App\Enums\TransactionType;
use App\Observers\TransactionObserver;
use Carbon\CarbonInterface;
use Database\Factories\TransactionFactory;
use Illuminate\Database\Eloquent\Attributes\ObservedBy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Prunable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * A transfer is ONE row: `account_id` is the source (amount in its currency),
 * `to_account_id` the destination and `to_amount` what arrived there (in the
 * destination's currency).
 *
 * @property string|null $to_amount
 */
#[ObservedBy(TransactionObserver::class)]
class Transaction extends Model
{
    /** @use HasFactory<TransactionFactory> */
    use HasFactory, Prunable, SoftDeletes;

    protected $fillable = [
        'user_id',
        'account_id',
        'category_id',
        'recurring_payment_id',
        'type',
        'amount',
        'currency',
        'description',
        'date',
        'to_account_id',
        'to_amount',
        'counterparty_id',
        'is_advance',
    ];

    /**
     * Mirrors the column defaults, so a freshly created transaction has the attributes too.
     *
     * @var array<string, mixed>
     */
    protected $attributes = ['counterparty_id' => null, 'is_advance' => false];

    /**
     * Get the attributes that should be cast.
     */
    protected function casts(): array
    {
        return [
            'type' => TransactionType::class,
            'amount' => 'decimal:2',
            'to_amount' => 'decimal:2',
            'is_advance' => 'boolean',
            'date' => DateOnly::class,
        ];
    }

    /**
     * Register the model's events.
     */
    protected static function booted(): void
    {
        // The database deletes the file rows together with the transaction, so they are read before it.
        static::forceDeleting(function (Transaction $transaction) {
            $transaction->load('files');
        });

        // Files go only when the row is gone for good, so a soft delete (e.g. marking a payment unpaid) can be restored.
        static::forceDeleted(function (Transaction $transaction) {
            $paths = $transaction->files->pluck('path');

            DB::afterCommit(fn () => Storage::disk('local')->delete(
                $paths->diff(TransactionFile::whereIn('path', $paths)->pluck('path'))->all(),
            ));
        });
    }

    /**
     * Soft-deleted transactions stay restorable for 30 days, then go for good
     * (pruning force-deletes one by one so their files go with them).
     *
     * @return Builder<Transaction>
     */
    public function prunable(): Builder
    {
        return static::onlyTrashed()->where('deleted_at', '<=', now()->subDays(30));
    }

    /**
     * Get the user that owns the transaction.
     *
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Get the account the money is booked on, archived or not.
     *
     * @return BelongsTo<Account, $this>
     */
    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class)->withTrashed();
    }

    /**
     * Get the account a transfer goes to, archived or not.
     *
     * @return BelongsTo<Account, $this>
     */
    public function toAccount(): BelongsTo
    {
        return $this->belongsTo(Account::class, 'to_account_id')->withTrashed();
    }

    /**
     * Get the category, deleted or not: history keeps its name.
     *
     * @return BelongsTo<Category, $this>
     */
    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class)->withTrashed();
    }

    /**
     * Get the planned payment (rule) the transaction paid.
     *
     * @return BelongsTo<RecurringPayment, $this>
     */
    public function recurringPayment(): BelongsTo
    {
        return $this->belongsTo(RecurringPayment::class);
    }

    /**
     * Get the person the transaction was for or from.
     *
     * @return BelongsTo<Counterparty, $this>
     */
    public function counterparty(): BelongsTo
    {
        return $this->belongsTo(Counterparty::class);
    }

    /**
     * Settlements that cover this expense (an advance), one per income.
     *
     * @return HasMany<TransactionSettlement, $this>
     */
    public function settlementsAsExpense(): HasMany
    {
        return $this->hasMany(TransactionSettlement::class, 'expense_transaction_id');
    }

    /**
     * Settlements this income pays, one per expense.
     *
     * @return HasMany<TransactionSettlement, $this>
     */
    public function settlementsAsIncome(): HasMany
    {
        return $this->hasMany(TransactionSettlement::class, 'income_transaction_id');
    }

    /**
     * Get the payment (occurrence) the transaction paid.
     *
     * @return HasOne<Payment, $this>
     */
    public function payment(): HasOne
    {
        return $this->hasOne(Payment::class);
    }

    /**
     * Get the files attached to the transaction.
     *
     * @return HasMany<TransactionFile, $this>
     */
    public function files(): HasMany
    {
        return $this->hasMany(TransactionFile::class);
    }

    /**
     * Transactions that touch the account: its own rows and incoming transfers.
     *
     * @param  Builder<Transaction>  $query
     * @return Builder<Transaction>
     */
    public function scopeForAccount(Builder $query, int $accountId): Builder
    {
        return $query->where(fn (Builder $query) => $query
            ->where('account_id', $accountId)
            ->orWhere('to_account_id', $accountId));
    }

    /**
     * Transactions in the category.
     *
     * @param  Builder<Transaction>  $query
     * @return Builder<Transaction>
     */
    public function scopeForCategory(Builder $query, int $categoryId): Builder
    {
        return $query->where('category_id', $categoryId);
    }

    /**
     * Expenses and income without a category (transfers never have one).
     *
     * @param  Builder<Transaction>  $query
     * @return Builder<Transaction>
     */
    public function scopeUncategorized(Builder $query): Builder
    {
        return $query
            ->whereIn('type', [TransactionType::Expense->value, TransactionType::Income->value])
            ->whereNull('category_id');
    }

    /**
     * Both bounds are inclusive; dates are compared as 'Y-m-d' strings.
     *
     * @param  Builder<Transaction>  $query
     * @return Builder<Transaction>
     */
    public function scopeInPeriod(Builder $query, CarbonInterface|string|null $startDate, CarbonInterface|string|null $endDate): Builder
    {
        return $query
            ->when($startDate, fn (Builder $query) => $query->where('date', '>=', Date::parse($startDate)->toDateString()))
            ->when($endDate, fn (Builder $query) => $query->where('date', '<=', Date::parse($endDate)->toDateString()));
    }

    /**
     * The transaction list filters (already validated), shared by the Transactions page and the MCP search.
     *
     * @param  Builder<Transaction>  $query
     * @param  array{search?: string|null, account_id?: int|string|null, category_id?: int|string|null, type?: string|null, date_start?: string|null, date_end?: string|null}  $filters
     * @return Builder<Transaction>
     */
    public function scopeFilter(Builder $query, array $filters): Builder
    {
        return $query
            ->when(filled($filters['search'] ?? null), fn (Builder $query) => $query->where(fn (Builder $query) => $query
                // % and _ are searched for as typed, not as wildcards.
                ->whereRaw("description like ? escape '!'", ['%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $filters['search']).'%'])
                ->when(is_numeric($filters['search']), fn (Builder $query) => $query->orWhere('amount', $filters['search'])->orWhere('to_amount', $filters['search']))))
            ->when(filled($filters['account_id'] ?? null), fn ($query) => $query->forAccount((int) $filters['account_id']))
            ->when(filled($filters['category_id'] ?? null), fn ($query) => $query->forCategory((int) $filters['category_id']))
            ->when(filled($filters['type'] ?? null), fn (Builder $query) => $query->where('type', $filters['type']))
            ->inPeriod($filters['date_start'] ?? null, $filters['date_end'] ?? null);
    }
}
