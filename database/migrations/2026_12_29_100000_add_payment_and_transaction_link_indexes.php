<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        $this->unlinkDuplicates();

        Schema::table('payments', function (Blueprint $table) {
            $table->unique('transaction_id');
        });
        Schema::table('transactions', function (Blueprint $table) {
            $table->index('recurring_payment_id');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('transactions', function (Blueprint $table) {
            $table->dropIndex(['recurring_payment_id']);
        });
        Schema::table('payments', function (Blueprint $table) {
            $table->dropUnique(['transaction_id']);
        });
    }

    /**
     * One transaction pays one payment. Where several point at the same one, the payment of the
     * rule that booked it (else the oldest) keeps the link; the others are open again and logged,
     * so the owner sees them and decides.
     */
    private function unlinkDuplicates(): void
    {
        $shared = DB::table('payments')->whereNotNull('transaction_id')->groupBy('transaction_id')->havingRaw('count(*) > 1')->pluck('transaction_id');

        foreach ($shared as $transactionId) {
            $bookedBy = DB::table('transactions')->where('id', $transactionId)->value('recurring_payment_id');
            $payments = DB::table('payments')->where('transaction_id', $transactionId)->orderBy('id')->get(['id', 'recurring_payment_id']);
            $kept = $payments->firstWhere('recurring_payment_id', $bookedBy) ?? $payments->first();
            $opened = $payments->pluck('id')->reject(fn (int $id) => $id === $kept->id);

            DB::table('payments')->whereIn('id', $opened)->update(['transaction_id' => null]);
            Log::warning("Payments {$opened->implode(', ')} shared transaction {$transactionId} with payment {$kept->id} and are unpaid again.");
        }
    }
};
