<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Laravel\Passport\AuthCode;
use Laravel\Passport\RefreshToken;
use Laravel\Passport\Token;

class ConnectedAppService
{
    /**
     * Cut off one app of the user, or all of them, with the codes it has not exchanged for a token yet.
     *
     * @return bool whether there was a connection to cut off
     */
    public function revoke(User $user, ?string $clientId = null): bool
    {
        return DB::transaction(function () use ($user, $clientId): bool {
            // Codes first, so none of them can become a new token meanwhile.
            AuthCode::where('user_id', $user->id)->when($clientId, fn ($query) => $query->where('client_id', $clientId))->update(['revoked' => true]);

            $tokens = Token::where('user_id', $user->id)->when($clientId, fn ($query) => $query->where('client_id', $clientId));
            RefreshToken::whereIn('access_token_id', $tokens->clone()->select('id'))->update(['revoked' => true]);

            return $tokens->where('revoked', false)->update(['revoked' => true]) > 0;
        });
    }
}
