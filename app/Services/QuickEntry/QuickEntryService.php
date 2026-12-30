<?php

namespace App\Services\QuickEntry;

use App\Enums\AiFeature;
use App\Enums\TransactionType;
use App\Models\User;
use App\Services\CategorySuggestionService;
use App\Support\DescriptionMatcher;
use Illuminate\Support\Collection;

/**
 * Turns free text into proposed transactions for the add-transaction form. The
 * text is read locally; the owner's history then picks the category, and only
 * when it cannot and AI is on does the model see the leftover description plus
 * the owner's category names (never accounts, balances or amounts). Nothing here writes.
 */
class QuickEntryService
{
    /** Bounds the model calls one request can cause. */
    private const MAX_AI_CALLS = 5;

    /**
     * Create a new quick entry service instance.
     */
    public function __construct(
        private readonly QuickEntryParser $parser,
        private readonly CategorySuggestionService $categorySuggestions,
    ) {}

    /**
     * Read the text into proposed entries, each with the category the owner most likely wants.
     *
     * @return array{entries: list<array{type: string, amount: string, currency: string|null, account_id: int|null, category_id: int|null, description: string|null, date: string, source: 'history'|'ai'|null}>, unparsed: list<string>}
     */
    public function parse(User $user, string $text): array
    {
        $parsed = $this->parser->parse($text, $this->accountsOf($user), now((string) config('app.timezone'))->startOfDay()->toImmutable());

        $modelAnswers = true;
        $aiCalls = 0;

        /** @var array<string, Collection<int, array{normalized: string, description: string, category_id: int, count: int}>> $histories */
        $histories = [];
        /** @var array<string, int|null> $answers */
        $answers = [];
        $entries = [];

        foreach ($parsed['entries'] as $entry) {
            $categoryId = null;
            $source = null;

            if ($entry['description'] !== null) {
                $type = TransactionType::from($entry['type']);
                $histories[$type->value] ??= $this->categorySuggestions->history($user, $type);
                $match = $this->categorySuggestions->fromHistory($histories[$type->value], $entry['description']);

                if ($match !== null) {
                    $categoryId = $match['category_id'];
                    $source = 'history';
                } elseif (DescriptionMatcher::normalize($entry['description']) !== '') {
                    $key = $type->value.'|'.DescriptionMatcher::normalize($entry['description']);

                    if ($modelAnswers && ! array_key_exists($key, $answers) && $aiCalls < self::MAX_AI_CALLS) {
                        $aiCalls++;
                        $suggestion = $this->categorySuggestions->fromAi($user, $entry['description'], $type, AiFeature::QuickEntry);
                        $modelAnswers = $suggestion !== false;
                        $answers[$key] = $suggestion['category_id'] ?? null;
                    }

                    $categoryId = $answers[$key] ?? null;
                    $source = $categoryId !== null ? 'ai' : null;
                }
            }

            $entries[] = [
                'type' => $entry['type'],
                'amount' => $entry['amount'],
                'currency' => $entry['currency'],
                'account_id' => $entry['account_id'],
                'category_id' => $categoryId,
                'description' => $entry['description'],
                'date' => $entry['date'],
                'source' => $source,
            ];
        }

        return ['entries' => $entries, 'unparsed' => $parsed['unparsed']];
    }

    /**
     * Only the owner's own active accounts are ever matched.
     *
     * @return array<int, array{id: int, name: string, currency: string}>
     */
    private function accountsOf(User $user): array
    {
        $accounts = [];

        foreach ($user->accounts()->orderBy('id')->get(['id', 'name', 'currency']) as $account) {
            $accounts[] = ['id' => $account->id, 'name' => (string) $account->name, 'currency' => (string) $account->currency];
        }

        return $accounts;
    }
}
