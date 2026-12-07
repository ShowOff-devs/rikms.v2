<?php

namespace App\Services;

use FilesystemIterator;
use RuntimeException;

final class PdfWatermarkTemporaryFile
{
    private function __construct(public readonly string $path) {}

    public static function create(): self
    {
        $directory = config('pdf.temp_directory');
        if (! is_dir($directory) && ! @mkdir($directory, 0700) && ! is_dir($directory)) {
            throw new RuntimeException('Unable to create the PDF watermark directory.');
        }

        if (is_link($directory)) {
            throw new RuntimeException('The PDF watermark directory must not be a symbolic link.');
        }

        $path = $directory.DIRECTORY_SEPARATOR.'watermark-'.bin2hex(random_bytes(16)).'.pdf';
        $stream = @fopen($path, 'xb');
        if ($stream === false) {
            throw new RuntimeException('Unable to create a PDF watermark temporary file.');
        }
        fclose($stream);

        return new self($path);
    }

    public static function pruneStale(): int
    {
        $directory = config('pdf.temp_directory');
        if (is_link($directory)) {
            throw new RuntimeException('The PDF watermark directory must not be a symbolic link.');
        }
        if (! is_dir($directory)) {
            return 0;
        }

        $removed = 0;
        $cutoff = now()->subDay()->getTimestamp();
        foreach (new FilesystemIterator($directory) as $file) {
            if ($file->isLink() || ! $file->isFile() || ! preg_match('/^watermark-[a-f0-9]{32}\.pdf$/D', $file->getFilename())) {
                continue;
            }

            $modified = @filemtime($file->getPathname());
            if ($modified !== false && $modified < $cutoff) {
                if (@unlink($file->getPathname())) {
                    $removed++;
                } elseif (is_file($file->getPathname())) {
                    throw new RuntimeException('Unable to remove a stale PDF watermark temporary file.');
                }
            }
        }

        return $removed;
    }

    public function delete(): void
    {
        @unlink($this->path);
    }

    public function __destruct()
    {
        $this->delete();
    }
}
