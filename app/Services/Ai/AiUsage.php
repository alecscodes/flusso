<?php

namespace App\Services\Ai;

use Illuminate\Support\Facades\DB;

/**
 * How much AI was used each calendar month, and the owner's ceiling on it.
 */
class AiUsage
{
    /**
     * Count one more request, unless the month already has as many as allowed. A single conditional
     * update, so requests at the same time cannot pass the limit together.
     */
    public function reserve(?int $limit): bool
    {
        DB::table('ai_usages')->insertOrIgnore(['month' => $this->month(), 'created_at' => now(), 'updated_at' => now()]);

        return DB::table('ai_usages')
            ->where('month', $this->month())
            ->when($limit !== null, fn ($query) => $query->where('requests', '<', $limit))
            ->increment('requests', 1, ['updated_at' => now()]) === 1;
    }

    /**
     * Add the tokens of an answered request to the month.
     */
    public function record(int $inputTokens, int $outputTokens): void
    {
        DB::table('ai_usages')->where('month', $this->month())->incrementEach([
            'input_tokens' => max(0, $inputTokens),
            'output_tokens' => max(0, $outputTokens),
        ]);
    }

    /**
     * Get the usage of the current month.
     *
     * @return array{requests: int, input_tokens: int, output_tokens: int}
     */
    public function thisMonth(): array
    {
        $row = DB::table('ai_usages')->where('month', $this->month())->first();

        return [
            'requests' => (int) ($row->requests ?? 0),
            'input_tokens' => (int) ($row->input_tokens ?? 0),
            'output_tokens' => (int) ($row->output_tokens ?? 0),
        ];
    }

    /**
     * Get the current month as stored.
     */
    private function month(): string
    {
        return now()->format('Y-m');
    }
}
