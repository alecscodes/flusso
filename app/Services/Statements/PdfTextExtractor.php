<?php

namespace App\Services\Statements;

use Illuminate\Support\Facades\Process;

/**
 * Text of a PDF through poppler's `pdftotext -layout` (installed in the Docker
 * image). A thin class so tests can swap it: they never run the binary.
 */
class PdfTextExtractor
{
    /**
     * At most `$maxBytes` of the text of the file; a scanned PDF simply gives none. Throws when the
     * tool is missing or fails. The text goes through a file, because a small PDF can hold gigabytes of it.
     */
    public function extract(string $path, int $maxBytes): string
    {
        $output = (string) tempnam(sys_get_temp_dir(), 'statement');

        try {
            Process::timeout(60)->run(['pdftotext', '-layout', '-enc', 'UTF-8', $path, $output])->throw();

            return (string) file_get_contents($output, length: $maxBytes);
        } finally {
            unlink($output);
        }
    }
}
