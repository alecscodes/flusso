<?php

namespace Database\Factories;

use App\Models\Transaction;
use App\Models\TransactionFile;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<TransactionFile>
 */
class TransactionFileFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $filename = fake()->uuid().'.pdf';

        return [
            'transaction_id' => Transaction::factory(),
            'filename' => $filename,
            'original_filename' => 'receipt.pdf',
            'mime_type' => 'application/pdf',
            'size' => 1,
            'path' => 'transaction-files/'.$filename,
        ];
    }
}
