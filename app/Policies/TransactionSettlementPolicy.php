<?php

namespace App\Policies;

use App\Models\TransactionSettlement;
use App\Models\User;

class TransactionSettlementPolicy
{
    /**
     * Determine whether the user can delete the model.
     */
    public function delete(User $user, TransactionSettlement $settlement): bool
    {
        return $user->id === $settlement->income->user_id;
    }
}
