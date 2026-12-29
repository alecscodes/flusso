<?php

namespace App\Policies;

use App\Models\TransactionSettlement;
use App\Models\User;

class TransactionSettlementPolicy
{
    /**
     * Determine whether the user can delete the model (also while its income is in the trash).
     */
    public function delete(User $user, TransactionSettlement $settlement): bool
    {
        return $user->id === $settlement->income()->withTrashed()->value('user_id');
    }
}
