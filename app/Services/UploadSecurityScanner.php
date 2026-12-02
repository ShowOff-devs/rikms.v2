<?php

namespace App\Services;

use App\Contracts\MalwareScanner;
use App\Exceptions\MalwareScanException;
use Illuminate\Support\Facades\Storage;
use Throwable;

class UploadSecurityScanner
{
    public function __construct(private readonly MalwareScanner $malwareScanner) {}

    public function scanStoredFile(string $disk, string $path): ScannedUpload
    {
        return $this->scan($disk, $path, pdf: true);
    }

    public function scanStoredRaster(string $disk, string $path, int $maximumBytes): ScannedUpload
    {
        return $this->scan($disk, $path, pdf: false, maximumBytes: $maximumBytes);
    }

    private function scan(string $disk, string $path, bool $pdf, ?int $maximumBytes = null): ScannedUpload
    {
        $this->assertAuthorizedQuarantinePath($path);
        [$temporaryPath, $checksum, $size] = $this->stageStoredObject($disk, $path, $maximumBytes);

        try {
            $signatures = $pdf ? $this->matchingSignatures($temporaryPath) : [];
            $malware = $signatures === []
                ? $this->malwareScanner->scan($temporaryPath)
                : ['clean' => true, 'active' => false, 'engine' => 'not_run', 'signatures' => []];

            if (! is_bool($malware['clean'] ?? null)
                || ! is_bool($malware['active'] ?? null)
                || ! is_string($malware['engine'] ?? null)
                || trim($malware['engine']) === ''
                || ! is_array($malware['signatures'] ?? null)
                || collect($malware['signatures'])->contains(fn (mixed $signature): bool => ! is_string($signature))) {
                throw new MalwareScanException('malformed_response');
            }

            if (! $pdf && ! $malware['active']) {
                throw new MalwareScanException('unavailable');
            }

            $scan = [
                'clean' => $signatures === [] && $malware['clean'],
                'engine' => $pdf
                    ? ($malware['active'] ? 'built_in_pdf_guard+'.$malware['engine'] : 'built_in_pdf_guard')
                    : $malware['engine'],
                'signatures' => array_values(array_unique([...$signatures, ...$malware['signatures']])),
                'scanned_at' => now()->toISOString(),
                'malware_scanner' => [
                    'active' => $malware['active'],
                    'engine' => $malware['engine'],
                ],
            ];

            $scannedUpload = new ScannedUpload($temporaryPath, $scan, $checksum, $size);

            if (! $scannedUpload->hasExpectedIntegrity()) {
                throw new MalwareScanException('staged_content_changed');
            }

            return $scannedUpload;
        } catch (Throwable $exception) {
            @unlink($temporaryPath);

            throw $exception;
        }
    }

    /** @return array{string, string, int} */
    private function stageStoredObject(string $disk, string $path, ?int $typeMaximumBytes): array
    {
        $storage = Storage::disk($disk);

        try {
            if (! $storage->exists($path)) {
                throw new MalwareScanException('source_missing');
            }

            $expectedSize = $storage->size($path);
        } catch (MalwareScanException $exception) {
            throw $exception;
        } catch (Throwable) {
            throw new MalwareScanException('source_unreadable');
        }

        $maximumBytes = max(0, (int) config('rikms.uploads.clamav_stream_max_length_mb', 100)) * 1024 * 1024;
        $maximumBytes = min($maximumBytes, $typeMaximumBytes ?? $maximumBytes);

        if ($maximumBytes <= 0 || $expectedSize > $maximumBytes) {
            throw new MalwareScanException('stream_limit_exceeded');
        }

        $temporaryDirectory = $this->temporaryDirectory();
        $minimumFreeBytes = max(0, (int) config('rikms.uploads.scan_temp_min_free_mb', 64)) * 1024 * 1024;
        $freeBytes = @disk_free_space($temporaryDirectory);

        if ($freeBytes === false || $freeBytes < ($expectedSize + $minimumFreeBytes)) {
            throw new MalwareScanException('temporary_storage_unavailable');
        }

        $temporaryPath = @tempnam($temporaryDirectory, 'rikms-upload-');

        if (! is_string($temporaryPath) || $temporaryPath === '') {
            throw new MalwareScanException('temporary_storage_unavailable');
        }

        @chmod($temporaryPath, 0600);
        $source = null;
        $destination = null;

        try {
            try {
                $source = $storage->readStream($path);
            } catch (Throwable) {
                throw new MalwareScanException('source_unreadable');
            }

            if (! is_resource($source)) {
                throw new MalwareScanException('source_unreadable');
            }

            $destination = @fopen($temporaryPath, 'wb');

            if (! is_resource($destination)) {
                throw new MalwareScanException('temporary_storage_unavailable');
            }

            $hash = hash_init('sha256');
            $bytesRead = 0;
            $deadline = microtime(true) + max(1.0, (float) config('rikms.uploads.scan_read_timeout_seconds', 120));

            while (! feof($source)) {
                if (microtime(true) > $deadline) {
                    throw new MalwareScanException('source_read_timeout');
                }

                $chunk = fread($source, 1024 * 1024);

                if ($chunk === false) {
                    throw new MalwareScanException('source_read_failed');
                }

                if ($chunk === '') {
                    $metadata = stream_get_meta_data($source);

                    if (($metadata['timed_out'] ?? false) === true) {
                        throw new MalwareScanException('source_read_timeout');
                    }

                    if (! feof($source)) {
                        throw new MalwareScanException('source_read_failed');
                    }

                    continue;
                }

                $bytesRead += strlen($chunk);

                if ($bytesRead > $maximumBytes || $bytesRead > $expectedSize) {
                    throw new MalwareScanException('stream_limit_exceeded');
                }

                hash_update($hash, $chunk);
                $this->writeAll($destination, $chunk);
            }

            if ($bytesRead !== $expectedSize) {
                throw new MalwareScanException('source_truncated');
            }

            try {
                if ($storage->size($path) !== $expectedSize) {
                    throw new MalwareScanException('source_changed');
                }
            } catch (MalwareScanException $exception) {
                throw $exception;
            } catch (Throwable) {
                throw new MalwareScanException('source_unreadable');
            }

            fflush($destination);

            return [$temporaryPath, hash_final($hash), $bytesRead];
        } catch (Throwable $exception) {
            @unlink($temporaryPath);

            throw $exception;
        } finally {
            if (is_resource($source)) {
                fclose($source);
            }

            if (is_resource($destination)) {
                fclose($destination);
            }
        }
    }

    private function assertAuthorizedQuarantinePath(string $path): void
    {
        $normalized = str_replace('\\', '/', trim($path));
        $prefix = trim((string) config('rikms.uploads.quarantine_prefix', 'research/quarantine'), '/').'/';

        if ($normalized === ''
            || str_starts_with($normalized, '/')
            || preg_match('/(^|\/)\.\.?($|\/)/', $normalized) === 1
            || ! str_starts_with($normalized, $prefix)) {
            throw new MalwareScanException('unauthorized_source');
        }
    }

    private function temporaryDirectory(): string
    {
        $directory = trim((string) config('rikms.uploads.scan_temp_directory', sys_get_temp_dir()));
        $resolved = $directory !== '' ? realpath($directory) : false;
        if (! is_string($resolved) || ! is_dir($resolved) || ! is_writable($resolved)) {
            throw new MalwareScanException('temporary_storage_unavailable');
        }

        $normalize = static function (string $path): string {
            $path = rtrim(str_replace('\\', '/', $path), '/').'/';

            return PHP_OS_FAMILY === 'Windows' ? strtolower($path) : $path;
        };
        $publicRoots = [public_path(), (string) config('filesystems.disks.public.root', '')];
        foreach ($publicRoots as $root) {
            if ($root !== '' && ($public = realpath($root))
                && str_starts_with($normalize($resolved), $normalize($public))) {
                throw new MalwareScanException('temporary_storage_unavailable');
            }
        }

        return $resolved;
    }

    /** @param resource $stream */
    private function writeAll($stream, string $payload): void
    {
        $offset = 0;

        while ($offset < strlen($payload)) {
            $written = fwrite($stream, substr($payload, $offset));

            if ($written === false || $written === 0) {
                throw new MalwareScanException('temporary_write_failed');
            }

            $offset += $written;
        }
    }

    /**
     * @return list<string>
     */
    private function matchingSignatures(string $absolutePath): array
    {
        $patterns = [
            'eicar-test-signature' => 'EICAR-STANDARD-ANTIVIRUS-TEST-FILE',
            'embedded-php-code' => '<?php',
            'pdf-javascript-action' => '/JavaScript',
            'pdf-short-javascript-action' => '/JS',
            'pdf-launch-action' => '/Launch',
            'pdf-embedded-file' => '/EmbeddedFile',
            'encrypted-pdf' => '/Encrypt',
        ];

        $handle = fopen($absolutePath, 'rb');

        if ($handle === false) {
            throw new MalwareScanException('temporary_file_unreadable');
        }

        $matches = [];
        $carry = '';
        $maxPatternLength = max(array_map('strlen', $patterns));

        try {
            while (! feof($handle)) {
                $chunk = fread($handle, 1024 * 1024);

                if ($chunk === false) {
                    throw new MalwareScanException('temporary_file_read_failed');
                }

                $window = $carry.$chunk;

                foreach ($patterns as $signature => $pattern) {
                    if (! in_array($signature, $matches, true) && str_contains($window, $pattern)) {
                        $matches[] = $signature;
                    }
                }

                $carry = substr($window, -($maxPatternLength - 1));
            }
        } finally {
            fclose($handle);
        }

        return $matches;
    }
}
