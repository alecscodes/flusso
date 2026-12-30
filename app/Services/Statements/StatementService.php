<?php

namespace App\Services\Statements;

use App\Enums\StatementLineStatus;
use App\Enums\StatementParseStatus;
use App\Enums\StatementReadOutcome;
use App\Jobs\ParseStatementWithAi;
use App\Models\Statement;
use App\Models\StatementLine;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * The statement vault: keeps the file for good, reads its text and lines, indexes
 * it for search and matches its lines against the account's transactions.
 */
class StatementService
{
    /** Hard cap per file, in kilobytes. */
    public const MAX_SIZE_KB = 20480;

    /** Longest text kept (and indexed) per statement; a normal statement is under 1 MB. */
    public const MAX_TEXT_BYTES = 5_000_000;

    private const MAX_DESCRIPTION_CHARACTERS = 500;

    /**
     * Create a new statement service instance.
     */
    public function __construct(
        private readonly PdfTextExtractor $pdfText,
        private readonly StatementParser $parser,
        private readonly AiLineParser $ai,
        private readonly StatementSearchIndex $index,
        private readonly StatementMatcher $matcher,
    ) {}

    /**
     * Keep an uploaded file. The same file (by SHA-256) is never stored twice for a user.
     *
     * @param  array{institution?: string|null, account_label?: string|null, account_id?: int|string|null, period_start?: string|null, period_end?: string|null}  $meta
     * @return array{statement: Statement, created: bool}
     */
    public function store(User $user, UploadedFile $file, array $meta = []): array
    {
        $hash = (string) hash_file('sha256', (string) $file->getRealPath());
        $existing = $user->statements()->where('sha256', $hash)->first();

        if ($existing !== null) {
            return ['statement' => $existing, 'created' => false];
        }

        $isPdf = strtolower($file->getClientOriginalExtension()) === 'pdf';
        $path = 'statements/'.$user->id.'/'.Str::uuid()->toString().($isPdf ? '.pdf' : '.csv');

        // Streamed to the disk, so a 20 MB upload is not held in memory.
        if (Storage::disk('local')->putFileAs(dirname($path), $file, basename($path)) === false) {
            throw new RuntimeException('The statement file could not be stored.');
        }

        try {
            $statement = $user->statements()->create([
                'account_id' => filled($meta['account_id'] ?? null) ? (int) $meta['account_id'] : null,
                'institution' => $this->blankToNull($meta['institution'] ?? null),
                'account_label' => $this->blankToNull($meta['account_label'] ?? null),
                'period_start' => $this->blankToNull($meta['period_start'] ?? null),
                'period_end' => $this->blankToNull($meta['period_end'] ?? null),
                'original_filename' => $this->safeFilename($file->getClientOriginalName()),
                'mime_type' => $isPdf ? 'application/pdf' : 'text/csv',
                'size' => (int) $file->getSize(),
                'sha256' => $hash,
                'path' => $path,
                // Until it is read: an upload cut off half-way must not look like a statement without lines.
                'parse_status' => StatementParseStatus::Failed,
            ]);
        } catch (UniqueConstraintViolationException) {
            // Two uploads of the same file raced: keep the first.
            Storage::disk('local')->delete($path);

            return ['statement' => $user->statements()->where('sha256', $hash)->firstOrFail(), 'created' => false];
        } catch (Throwable $exception) {
            Storage::disk('local')->delete($path);

            throw $exception;
        }

        $this->process($statement);

        return ['statement' => $statement->refresh(), 'created' => true];
    }

    /**
     * Read the file. When that breaks off, what the statement already had stays: it shows
     * that the file could not be read, and can be read again.
     */
    public function process(Statement $statement): StatementReadOutcome
    {
        try {
            return $this->read($statement);
        } catch (Throwable $exception) {
            report($exception);

            Statement::query()->whereKey($statement->id)->update(['parse_status' => StatementParseStatus::Failed->value]);

            return StatementReadOutcome::Failed;
        }
    }

    /**
     * Read the text, lines (replacing the open ones), search index and matches of the file.
     * The deterministic parsers answer here; when they leave something open and the model may be
     * asked, the statement waits for the queued ParseStatementWithAi job. Lines it already has
     * are only replaced once new ones exist.
     */
    private function read(Statement $statement): StatementReadOutcome
    {
        $disk = Storage::disk('local');

        $text = $statement->isPdf()
            ? $this->pdfText->extract($disk->path($statement->path), self::MAX_TEXT_BYTES + 1)
            : CsvReader::decode($disk->get($statement->path) ?? throw new RuntimeException('The statement file is missing.'));

        $textTruncated = strlen($text) > self::MAX_TEXT_BYTES;
        $text = mb_strcut((string) mb_convert_encoding(str_replace("\0", '', $text), 'UTF-8', 'UTF-8'), 0, self::MAX_TEXT_BYTES);
        $result = $this->parser->parse($text, ! $statement->isPdf());
        $needsAi = $result->isIncomplete() && $text !== '' && $this->ai->isAvailable();

        $outcome = $this->replaceLines($statement, $result, [
            'extracted_text' => $text === '' ? null : $text,
            'text_truncated' => $textTruncated,
            'parse_status' => $needsAi ? StatementParseStatus::PendingAi : StatementParseStatus::Done,
        ]);

        if ($needsAi && $outcome !== StatementReadOutcome::Refused) {
            $this->dispatchAiParse($statement);
        }

        return $outcome;
    }

    /**
     * The model-assisted read of a statement waiting for it (the queued job's work).
     * It fills in what the deterministic parsers left open. When they read nothing, whatever the
     * model finds replaces the lines, and nothing usable is a failed read.
     */
    public function completeWithAi(Statement $statement): void
    {
        if ($statement->parse_status !== StatementParseStatus::PendingAi) {
            return;
        }

        $text = (string) $statement->extracted_text;
        $read = $this->parser->parse($text, ! $statement->isPdf());
        $result = $read->lines === [] ? $this->ai->parse($text) : $this->ai->complete($read, $text);

        if ($result === null) {
            $this->markAiFailed($statement->id); // the lines read without it stay, flagged where they need a look

            return;
        }

        $outcome = $this->replaceLines($statement, $result, [
            'parse_status' => $result->partial ? StatementParseStatus::AiPartial : StatementParseStatus::Done,
        ], isFromAi: true);

        if ($outcome === StatementReadOutcome::Refused) {
            // The owner decided a line meanwhile: the lines they work with stay, and nothing is waited for any more.
            $this->stopWaiting($statement->id, StatementParseStatus::Done);
        }
    }

    /**
     * Mark a statement that is still waiting for the model as unreadable by it.
     */
    public function markAiFailed(int $statementId): void
    {
        $this->stopWaiting($statementId, StatementParseStatus::AiFailed);
    }

    /**
     * Give a statement that is still waiting for the model another status.
     */
    private function stopWaiting(int $statementId, StatementParseStatus $status): void
    {
        Statement::query()
            ->whereKey($statementId)
            ->where('parse_status', StatementParseStatus::PendingAi->value)
            ->update(['parse_status' => $status->value]);
    }

    /**
     * Parse again (for example after turning AI on). Refused once a line was imported or
     * ignored, or had its sign checked, because re-reading would lose that decision.
     */
    public function reprocess(Statement $statement): StatementReadOutcome
    {
        if ($this->hasDecidedLines($statement)) {
            return StatementReadOutcome::Refused;
        }

        return $this->process($statement);
    }

    /**
     * A line the owner imported, ignored or checked the sign of: re-reading the file would lose it.
     */
    private function hasDecidedLines(Statement $statement): bool
    {
        return $statement->lines()
            ->where(fn ($query) => $query
                ->whereIn('match_status', [StatementLineStatus::Imported->value, StatementLineStatus::Ignored->value])
                ->orWhere('sign_reviewed', true))
            ->exists();
    }

    /**
     * Swap the statement's lines for the parse result and update its search index and matches,
     * in one transaction on the statement as it is now, so a concurrent import cannot be lost.
     * A result without lines never deletes the lines the statement already has (Kept). A decided
     * line stops everything (Refused), and so does a file read again while the model was reading it.
     *
     * @param  array<string, mixed>  $attributes  what else to save on the statement
     * @param  bool  $isFromAi  the model was asked, so the statement must still be waiting for it
     */
    private function replaceLines(Statement $statement, ParseResult $result, array $attributes, bool $isFromAi = false): StatementReadOutcome
    {
        return DB::transaction(function () use ($statement, $result, $attributes, $isFromAi) {
            Statement::query()->whereKey($statement->id)->lockForUpdate()->value('id');
            $statement->refresh();

            if ($this->hasDecidedLines($statement) || ($isFromAi && $statement->parse_status !== StatementParseStatus::PendingAi)) {
                return StatementReadOutcome::Refused;
            }

            if ($result->lines === [] && $statement->lines()->exists()) {
                // Nothing new to put in their place: keep the old lines (and the old text if none was read).
                $statement->forceFill(array_filter($attributes, fn (mixed $value, string $key) => $key !== 'extracted_text' || $value !== null, ARRAY_FILTER_USE_BOTH))->save();
                $this->indexAndMatch($statement);

                return StatementReadOutcome::Kept;
            }

            // A period read from the old lines follows the new ones; one the owner typed stays.
            $period = $statement->lines()->toBase()->selectRaw('min(posted_on) as first_day, max(posted_on) as last_day')->first();
            $startIsRead = in_array($statement->period_start?->toDateString(), [null, $period?->first_day], true);
            $endIsRead = in_array($statement->period_end?->toDateString(), [null, $period?->last_day], true);

            // The index rows of the old lines are found through the lines, so forget first.
            $this->index->forget($statement);
            $statement->lines()->delete();

            $now = now();

            foreach (array_chunk($result->lines, 200) as $chunk) {
                StatementLine::query()->insert(array_map(fn (ParsedLine $line) => [
                    'statement_id' => $statement->id,
                    'user_id' => $statement->user_id,
                    'posted_on' => $line->date,
                    'amount' => $line->amount,
                    'currency' => $line->currency,
                    'description' => mb_substr($line->description, 0, self::MAX_DESCRIPTION_CHARACTERS),
                    'parsed_by' => $line->parsedBy,
                    'sign_uncertain' => $line->signUncertain,
                    'match_status' => StatementLineStatus::Unmatched->value,
                    'created_at' => $now,
                    'updated_at' => $now,
                ], $chunk));
            }

            $statement->forceFill([
                ...$attributes,
                'parser' => $result->parser,
                'lines_truncated' => $result->truncated,
                'skipped_rows' => $result->skippedRows,
                'date_order_assumed' => $result->dateOrderAssumed,
                'parsed_at' => $now,
                'institution' => $statement->institution ?? $result->institution,
                'period_start' => $startIsRead ? $result->periodStart() : $statement->period_start,
                'period_end' => $endIsRead ? $result->periodEnd() : $statement->period_end,
            ])->save();
            $this->indexAndMatch($statement);

            return StatementReadOutcome::Replaced;
        });
    }

    /**
     * Bring the search index and the matches in step with the text and lines just saved.
     */
    private function indexAndMatch(Statement $statement): void
    {
        $this->index->index($statement);
        $this->matcher->match($statement);
    }

    /**
     * The upload must not fail because the queue is down: the statement is kept and shows the failure.
     */
    private function dispatchAiParse(Statement $statement): void
    {
        try {
            ParseStatementWithAi::dispatch($statement->id);
        } catch (Throwable $exception) {
            report($exception);

            $this->markAiFailed($statement->id);
        }
    }

    /**
     * The trimmed text, or null when nothing was typed.
     */
    private function blankToNull(mixed $value): ?string
    {
        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }

    /**
     * The name of the uploaded file without its path and control characters.
     */
    private function safeFilename(string $name): string
    {
        $name = basename(str_replace('\\', '/', $name));
        $name = trim((string) preg_replace('/[\x00-\x1F\x7F]/u', '', $name));

        return mb_substr($name !== '' ? $name : 'statement', 0, 250);
    }
}
