<?php

namespace App\Policies;

use App\Models\Counterparty;
use App\Models\User;

class CounterpartyPolicy
{
    /**
     * Determine whether the user can view any models.
     */
    public function viewAny(User $user): bool
    {
        return true;
    }

    /**
     * Determine whether the user can view the model.
     */
    public function view(User $user, Counterparty $counterparty): bool
    {
        return $user->id === $counterparty->user_id;
    }

    /**
     * Determine whether the user can create models.
     */
    public function create(User $user): bool
    {
        return true;
    }

    /**
     * Determine whether the user can update the model.
     */
    public function update(User $user, Counterparty $counterparty): bool
    {
        return $user->id === $counterparty->user_id;
    }

    /**
     * Determine whether the user can delete the model.
     */
    public function delete(User $user, Counterparty $counterparty): bool
    {
        return $user->id === $counterparty->user_id;
    }
}
