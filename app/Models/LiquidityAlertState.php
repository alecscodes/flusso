<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Remembers what an account was last alerted about (per kind), so an unchanged
 * condition is not notified again until it clears.
 */
class LiquidityAlertState extends Model
{
    protected $fillable = [
        'account_id',
        'kind',
        'signature',
        'notified_at',
    ];

    /**
     * Get the attributes that should be cast.
     */
    protected function casts(): array
    {
        return [
            'notified_at' => 'datetime',
        ];
    }

    /**
     * The account the alert was about, archived or not.
     *
     * @return BelongsTo<Account, $this>
     */
    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class)->withTrashed();
    }
}
