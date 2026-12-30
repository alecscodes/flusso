<?php

namespace App\Services;

use App\Models\Transaction;
use App\Models\TransactionFile;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Stores the attachments of transactions. Call it inside a database transaction:
 * what it stored is removed again when that rolls back.
 */
class FileUploadService
{
    /**
     * Store the uploaded files and attach them to the transaction.
     *
     * @param  array<int, UploadedFile>  $files
     */
    public function handleTransactionFiles(Transaction $transaction, array $files): void
    {
        foreach ($files as $file) {
            $path = $file->store('transaction-files', 'local');

            throw_unless(is_string($path), RuntimeException::class, 'The attachment could not be stored.');

            $this->removeOnRollBack($path);

            $transaction->files()->create([
                'filename' => basename($path),
                'original_filename' => $file->getClientOriginalName(),
                'mime_type' => $file->getMimeType(),
                'size' => $file->getSize(),
                'path' => $path,
            ]);
        }
    }

    /**
     * Attach a copy of a file that is already stored on the local disk. Every
     * transaction gets its own copy, so deleting one never takes the file of another.
     */
    public function attachStoredCopy(Transaction $transaction, string $sourcePath, string $originalFilename): TransactionFile
    {
        $disk = Storage::disk('local');
        $path = 'transaction-files/'.Str::uuid()->toString().'.'.pathinfo($sourcePath, PATHINFO_EXTENSION);

        throw_unless($disk->copy($sourcePath, $path), RuntimeException::class, 'The attachment could not be copied.');

        $this->removeOnRollBack($path);

        return $transaction->files()->create([
            'filename' => basename($path),
            'original_filename' => $originalFilename,
            'mime_type' => $disk->mimeType($sourcePath) ?: 'application/octet-stream',
            'size' => $disk->size($sourcePath),
            'path' => $path,
        ]);
    }

    /**
     * Delete the stored file if the open database transaction rolls back: no row would point to it.
     */
    private function removeOnRollBack(string $path): void
    {
        DB::afterRollBack(fn () => Storage::disk('local')->delete($path));
    }
}
