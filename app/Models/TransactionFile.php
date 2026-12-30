<?php

namespace App\Models;

use Database\Factories\TransactionFileFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TransactionFile extends Model
{
    /** @use HasFactory<TransactionFileFactory> */
    use HasFactory;

    protected $fillable = [
        'transaction_id',
        'filename',
        'original_filename',
        'mime_type',
        'size',
        'path',
    ];

    /**
     * Get the attributes that should be cast.
     */
    protected function casts(): array
    {
        return [
            'size' => 'integer',
        ];
    }

    /**
     * Get the transaction the file is attached to.
     *
     * @return BelongsTo<Transaction, $this>
     */
    public function transaction(): BelongsTo
    {
        return $this->belongsTo(Transaction::class);
    }
}
