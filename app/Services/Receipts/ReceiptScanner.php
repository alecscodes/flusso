<?php

namespace App\Services\Receipts;

use App\Ai\Agents\ReceiptReader;
use App\Enums\AiFeature;
use App\Enums\CategoryType;
use App\Enums\ReceiptScanMode;
use App\Models\User;
use App\Services\Ai\AiManager;
use DateTimeImmutable;
use Illuminate\Contracts\Support\Arrayable;
use Illuminate\Support\Str;
use Laravel\Ai\Files\Image;

/**
 * Turns a receipt image into a PROPOSAL (nothing is saved). The model only sees
 * the receipt and the names of the owner's expense categories; everything it
 * answers is validated here before it reaches the owner.
 *
 * @phpstan-type ReceiptLine array{description: string, amount: float, category_id: int|null}
 * @phpstan-type ReceiptProposal array{mode: string, merchant: string|null, date: string|null, total: float|null, category_id: int|null, lines: list<ReceiptLine>, skipped_lines: int}
 */
class ReceiptScanner
{
    public const MAX_LINES = 60;

    private const MAX_CATEGORIES = 100;

    private const MAX_TEXT_LENGTH = 8000;

    /**
     * Create a new receipt scanner instance.
     */
    public function __construct(
        private readonly AiManager $ai,
        private readonly ReceiptOcr $ocr,
    ) {}

    /**
     * Read a receipt image into what the owner reviews.
     *
     * @return ReceiptProposal
     *
     * @throws ReceiptScanException
     */
    public function scan(User $user, string $imagePath, ReceiptScanMode $mode): array
    {
        if (! $this->ai->isEnabled(AiFeature::Receipts)) {
            throw new ReceiptScanException('Receipt scanning is not available.');
        }

        $categories = $user->categories()
            ->where('type', CategoryType::Expense)
            ->orderBy('name')
            ->limit(self::MAX_CATEGORIES)
            ->get(['id', 'name']);

        $categoryList = $categories->map(fn ($category) => "{$category->id}: ".Str::limit($category->name, 60, ''))->implode("\n");

        $attachments = [];

        if ($this->ai->supportsVision()) {
            $attachments[] = Image::fromPath($imagePath);
            $receipt = 'The receipt is the attached image.';
        } else {
            $text = $this->ocr->read($imagePath);

            if ($text === null) {
                throw new ReceiptScanException('The text of the receipt could not be read. Try a sharper, well-lit photo or enter the transaction by hand.');
            }

            $receipt = "Receipt text:\n<receipt>\n".Str::limit($text, self::MAX_TEXT_LENGTH, '')."\n</receipt>";
        }

        $response = $this->ai->prompt(
            new ReceiptReader($mode),
            "Categories (id: name):\n{$categoryList}\n\n{$receipt}",
            $attachments,
        );

        if (! $response instanceof Arrayable) {
            throw new ReceiptScanException('The receipt could not be read. Try again or enter the transaction by hand.');
        }

        /** @var array<string, mixed> $data */
        $data = $response->toArray();

        return $this->proposal($data, $mode, $categories->pluck('id')->map(fn ($id) => (int) $id)->all());
    }

    /**
     * The checked answer of the model.
     *
     * @param  array<string, mixed>  $data
     * @param  list<int>  $categoryIds
     * @return ReceiptProposal
     *
     * @throws ReceiptScanException
     */
    private function proposal(array $data, ReceiptScanMode $mode, array $categoryIds): array
    {
        $total = ReceiptAmounts::parse($data['total'] ?? null);

        if ($mode === ReceiptScanMode::Total && $total === null) {
            throw new ReceiptScanException('The total of the receipt could not be found. Try again or enter the transaction by hand.');
        }

        $rawLines = $mode === ReceiptScanMode::Split && is_array($data['lines'] ?? null) ? $data['lines'] : [];
        $lines = $this->lines($rawLines, $categoryIds);

        if ($mode === ReceiptScanMode::Split && $lines === []) {
            throw new ReceiptScanException('No items were found on the receipt. Try again, or scan it as a single total.');
        }

        return [
            'mode' => $mode->value,
            'merchant' => $this->cleanText($data['merchant'] ?? null, 100),
            'date' => $this->validDate($data['date'] ?? null),
            'total' => $total,
            'category_id' => $this->allowedCategory($data['category_id'] ?? null, $categoryIds),
            'lines' => $lines,
            'skipped_lines' => count($rawLines) - count($lines),
        ];
    }

    /**
     * The lines with a readable amount, up to the most a receipt may have.
     *
     * @param  array<mixed>  $rawLines
     * @param  list<int>  $categoryIds
     * @return list<ReceiptLine>
     */
    private function lines(array $rawLines, array $categoryIds): array
    {
        $lines = [];

        foreach (array_slice($rawLines, 0, self::MAX_LINES) as $raw) {
            if (! is_array($raw)) {
                continue;
            }

            $amount = ReceiptAmounts::parse($raw['amount'] ?? null);

            if ($amount === null) {
                continue;
            }

            $lines[] = [
                'description' => $this->cleanText($raw['description'] ?? null, 100) ?? '',
                'amount' => $amount,
                'category_id' => $this->allowedCategory($raw['category_id'] ?? null, $categoryIds),
            ];
        }

        return $lines;
    }

    /**
     * The model may only pick one of the owner's own expense categories.
     *
     * @param  list<int>  $categoryIds
     */
    private function allowedCategory(mixed $value, array $categoryIds): ?int
    {
        if (is_string($value) && ctype_digit(trim($value))) {
            $value = (int) $value;
        }

        if (is_float($value) && floor($value) === $value) {
            $value = (int) $value;
        }

        return is_int($value) && in_array($value, $categoryIds, true) ? $value : null;
    }

    /**
     * A text of the model on one line and cut to the limit, or null when it is empty.
     */
    private function cleanText(mixed $value, int $limit): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $text = trim(preg_replace('/[\x00-\x1F\x7F\s]+/u', ' ', $value) ?? '');

        return $text === '' ? null : Str::limit($text, $limit, '');
    }

    /**
     * A plausible purchase date: not in the future and not older than five years.
     */
    private function validDate(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $value = trim($value);
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value);

        if ($date === false || $date->format('Y-m-d') !== $value) {
            return null;
        }

        if ($value > now()->toDateString() || $value < now()->subYears(5)->toDateString()) {
            return null;
        }

        return $value;
    }
}
