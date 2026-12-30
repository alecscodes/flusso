<?php

namespace App\Services\Receipts;

use Symfony\Component\Process\Process;
use Throwable;

/**
 * Text from a receipt photo with tesseract (installed in the Docker image), for
 * models that cannot look at images. Resolved from the container so tests can replace it.
 */
class ReceiptOcr
{
    /**
     * The text on the image, or null when none could be read.
     */
    public function read(string $imagePath): ?string
    {
        try {
            // One thread: its OpenMP threads stall for minutes while a local model keeps every core busy.
            $process = new Process(['tesseract', $imagePath, 'stdout', '-l', 'eng+ita+ron'], env: ['OMP_THREAD_LIMIT' => '1']);
            $process->setTimeout(60);
            $process->run();

            if (! $process->isSuccessful()) {
                return null;
            }

            $text = trim($process->getOutput());

            return $text === '' ? null : $text;
        } catch (Throwable) {
            return null;
        }
    }
}
