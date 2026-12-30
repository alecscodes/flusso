<?php

use App\Models\Payment;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

use function Pest\Laravel\actingAs;

test('payments that share a transaction are all kept and only the one it was booked for stays paid', function () {
    $user = User::factory()->create();
    [$first, $second] = plannedPayment($user, ['name' => 'Other', 'installments' => 2])->payments()->orderBy('id')->get()->all();
    $booked = plannedPayment($user, ['installments' => 1])->payments()->first();
    actingAs($user)->patch(route('payments.mark-paid', $booked))->assertRedirect();
    $transactionId = $booked->fresh()->transaction_id;

    $migration = require database_path('migrations/2026_12_29_100000_add_payment_and_transaction_link_indexes.php');
    $migration->down();
    DB::table('payments')->update(['transaction_id' => $transactionId]);
    Log::spy();

    $migration->up();

    expect(Payment::count())->toBe(3)
        ->and($booked->fresh()->transaction_id)->toBe($transactionId)
        ->and($first->fresh()->transaction_id)->toBeNull()
        ->and($second->fresh()->transaction_id)->toBeNull();
    Log::shouldHaveReceived('warning')->once()
        ->with("Payments {$first->id}, {$second->id} shared transaction {$transactionId} with payment {$booked->id} and are unpaid again.");
    expect(fn () => Payment::whereKey($first->id)->update(['transaction_id' => $transactionId]))->toThrow(UniqueConstraintViolationException::class);
});
