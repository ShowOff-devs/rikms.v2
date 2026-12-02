<?php

namespace App\Services;

use Illuminate\Support\Facades\Storage;
use Throwable;

class QuarantinedUploadStorage
{
    public function cleanup(string $disk, string $path): bool
    {
        try {
            return ! Storage::disk($disk)->exists($path) || Storage::disk($disk)->delete($path);
        } catch (Throwable) {
            return false;
        }
    }

    public function promote(string $quarantineDisk, string $quarantinePath, string $storageDisk, string $path): bool
    {
        try {
            if ($quarantineDisk === $storageDisk) {
                return Storage::disk($quarantineDisk)->move($quarantinePath, $path);
            }

            $stream = Storage::disk($quarantineDisk)->readStream($quarantinePath);

            if (! is_resource($stream)) {
                return false;
            }

            try {
                $stored = Storage::disk($storageDisk)->writeStream($path, $stream);
            } finally {
                fclose($stream);
            }

            if (! $stored) {
                Storage::disk($storageDisk)->delete($path);

                return false;
            }

            if (! Storage::disk($quarantineDisk)->delete($quarantinePath)) {
                Storage::disk($storageDisk)->delete($path);

                return false;
            }

            return true;
        } catch (Throwable) {
            try {
                Storage::disk($storageDisk)->delete($path);
            } catch (Throwable) {
                // The caller records the sanitized promotion failure.
            }

            return false;
        }
    }

    public function promoteScanned(
        ScannedUpload $scannedUpload,
        string $quarantineDisk,
        string $quarantinePath,
        string $storageDisk,
        string $path,
    ): bool {
        $destinationTouched = false;
        $stream = null;

        try {
            if (! $scannedUpload->isClean()
                || ! $scannedUpload->hasExpectedIntegrity()
                || Storage::disk($storageDisk)->exists($path)) {
                return false;
            }

            $stream = $scannedUpload->openVerifiedStream();
            $destinationTouched = true;
            $destinationWritten = Storage::disk($storageDisk)->writeStream($path, $stream);

            if (! $destinationWritten || ! $this->destinationMatches($storageDisk, $path, $scannedUpload)) {
                Storage::disk($storageDisk)->delete($path);

                return false;
            }

            if (! Storage::disk($quarantineDisk)->delete($quarantinePath)) {
                Storage::disk($storageDisk)->delete($path);

                return false;
            }

            return true;
        } catch (Throwable) {
            if ($destinationTouched) {
                try {
                    Storage::disk($storageDisk)->delete($path);
                } catch (Throwable) {
                    // The caller records the sanitized promotion failure.
                }
            }

            return false;
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }

            $scannedUpload->close();
        }
    }

    private function destinationMatches(string $disk, string $path, ScannedUpload $scannedUpload): bool
    {
        $stream = Storage::disk($disk)->readStream($path);

        if (! is_resource($stream)) {
            return false;
        }

        $hash = hash_init('sha256');
        $bytes = 0;

        try {
            while (! feof($stream)) {
                $chunk = fread($stream, 1024 * 1024);

                if ($chunk === false) {
                    return false;
                }

                if ($chunk === '') {
                    $metadata = stream_get_meta_data($stream);

                    if (($metadata['timed_out'] ?? false) === true || ! feof($stream)) {
                        return false;
                    }

                    continue;
                }

                $bytes += strlen($chunk);

                if ($bytes > $scannedUpload->size()) {
                    return false;
                }

                hash_update($hash, $chunk);
            }
        } finally {
            fclose($stream);
        }

        return $bytes === $scannedUpload->size()
            && hash_equals($scannedUpload->checksum(), hash_final($hash));
    }
}
