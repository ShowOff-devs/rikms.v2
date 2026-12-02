<?php

namespace App\Services;

use App\Exceptions\UploadConstraintException;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;

final class SafeAgencyImageUpload
{
    public function __construct(
        private readonly UploadSecurityScanner $scanner,
        private readonly QuarantinedUploadStorage $storage,
    ) {}

    /** @return array{maxKiB: int, maxDimension: int, maxPixels: int} */
    public function limits(): array
    {
        return [
            'maxKiB' => min(8192, max(1, (int) config('rikms.uploads.image_max_kib'))),
            'maxDimension' => min(4096, max(1, (int) config('rikms.uploads.image_max_dimension'))),
            'maxPixels' => min(4_000_000, max(1, (int) config('rikms.uploads.image_max_pixels'))),
        ];
    }

    /** Store only the normalized pixels on the public disk. */
    public function store(Request $request, UploadedFile $upload, string $directory): string
    {
        $disk = (string) config('rikms.uploads.quarantine_disk');
        $maximumBytes = $this->limits()['maxKiB'] * 1024;
        $prefix = trim((string) config('rikms.uploads.quarantine_prefix'), '/');
        $quarantine = $prefix.'/images/'.Str::uuid().'.upload';
        $path = $directory.'/'.Str::uuid().'.png';
        $scanned = null;
        $output = null;
        $publicWriteStarted = false;
        $quarantineWriteStarted = false;

        try {
            $this->assertPrivateDisk($disk);
            $quarantineWriteStarted = true;
            if (! $upload->storeAs(dirname($quarantine), basename($quarantine), ['disk' => $disk, 'visibility' => 'private'])) {
                throw $this->unavailable();
            }

            $scanned = $this->scanner->scanStoredRaster($disk, $quarantine, $maximumBytes);
            if (! $scanned->isClean()) {
                Log::warning('Agency image rejected by malware scanner.');

                throw new UploadConstraintException('The image failed the malware safety check.');
            }

            $stream = $scanned->openVerifiedStream();
            try {
                $bytes = stream_get_contents($stream, 1 + $maximumBytes);
            } finally {
                fclose($stream);
            }

            if (! is_string($bytes) || strlen($bytes) !== $scanned->size()) {
                throw $this->unavailable();
            }

            $image = $this->decode($bytes, $upload->getClientMimeType());
            imagesavealpha($image, true);
            $output = fopen('php://temp', 'w+b');
            if (! is_resource($output) || ! imagepng($image, $output)
                || fseek($output, -12, SEEK_END) !== 0
                || fread($output, 12) !== "\0\0\0\0IEND\xAE\x42\x60\x82" || ! rewind($output)) {
                throw $this->unavailable();
            }

            AgencyUploadPermit::assertCurrent($request);
            $publicWriteStarted = true;
            if (! Storage::disk('public')->writeStream($path, $output, [
                'visibility' => 'public',
                'ContentType' => 'image/png',
            ])) {
                throw $this->unavailable();
            }

            return $path;
        } catch (Throwable $exception) {
            if ($publicWriteStarted) {
                $this->removeNewImage($path);
            }

            if ($exception instanceof UploadConstraintException) {
                throw $exception;
            }

            Log::warning('Agency image could not be processed.', ['exception_class' => $exception::class]);

            throw $this->unavailable();
        } finally {
            if (is_resource($output)) {
                fclose($output);
            }

            $scanned?->close();
            if ($quarantineWriteStarted && ! $this->storage->cleanup($disk, $quarantine)) {
                Log::warning('Agency image quarantine cleanup failed.');
            }
        }
    }

    public function removeNewImage(string $path): void
    {
        if (! $this->storage->cleanup('public', $path)) {
            Log::warning('Agency image cleanup failed.');
        }
    }

    private function decode(string $bytes, string $declaredMime): \GdImage
    {
        if (! extension_loaded('gd')) {
            throw $this->unavailable();
        }

        $type = match (true) {
            str_starts_with($bytes, "\xFF\xD8\xFF") => IMAGETYPE_JPEG,
            str_starts_with($bytes, "\x89PNG\r\n\x1a\n") => IMAGETYPE_PNG,
            str_starts_with($bytes, 'RIFF') && substr($bytes, 8, 4) === 'WEBP' => IMAGETYPE_WEBP,
            default => throw new UploadConstraintException('Upload a JPEG, PNG, or WebP image.', statusCode: 415),
        };

        $info = @getimagesizefromstring($bytes);
        if (! is_array($info) || $info[2] !== $type || $info[0] < 1 || $info[1] < 1) {
            throw $this->invalidImage();
        }

        if (! in_array($declaredMime, ['', 'application/octet-stream', $info['mime']], true)) {
            throw new UploadConstraintException('The image content does not match its declared format.', statusCode: 415);
        }

        ['maxDimension' => $dimension, 'maxPixels' => $pixels] = $this->limits();
        if ($info[0] > $dimension || $info[1] > $dimension || $pixels < $info[0] * $info[1]) {
            throw new UploadConstraintException("Image limits are {$dimension} pixels per side and {$pixels} total pixels.");
        }

        $bytes = $this->verifiedDecoderInput($bytes, $type, $info[0], $info[1]);

        set_error_handler(fn () => throw $this->invalidImage(), E_WARNING | E_NOTICE);
        try {
            $image = imagecreatefromstring($bytes);
        } finally {
            restore_error_handler();
        }

        if (! $image || imagesx($image) !== $info[0] || imagesy($image) !== $info[1]) {
            throw $this->invalidImage();
        }

        return $image;
    }

    private function verifiedDecoderInput(string $bytes, int $type, int $width, int $height): string
    {
        $length = strlen($bytes);

        if ($type === IMAGETYPE_JPEG) {
            if (! str_ends_with($bytes, "\xFF\xD9")) {
                throw $this->invalidImage();
            }

            return $bytes;
        }

        if ($type === IMAGETYPE_WEBP) {
            if (unpack('V', substr($bytes, 4, 4))[1] !== $length - 8) {
                throw $this->invalidImage();
            }

            $frames = 0;
            for ($offset = 12; $offset + 8 <= $length;) {
                $chunk = substr($bytes, $offset, 4);
                $size = unpack('V', substr($bytes, $offset + 4, 4))[1];
                $end = $offset + 8 + $size + ($size % 2);
                if ($end > $length || in_array($chunk, ['ANIM', 'ANMF'], true)) {
                    throw $this->invalidImage();
                }

                if (in_array($chunk, ['VP8 ', 'VP8L'], true)) {
                    $frames++;
                    $frame = substr($bytes, $offset, $end - $offset);
                    $dimensions = @getimagesizefromstring('RIFF'.pack('V', 4 + strlen($frame)).'WEBP'.$frame);
                    if ($frames !== 1 || ! is_array($dimensions) || $dimensions[0] !== $width || $dimensions[1] !== $height) {
                        throw $this->invalidImage();
                    }
                }

                $offset = $end;
            }

            if ($offset !== $length || $frames !== 1) {
                throw $this->invalidImage();
            }

            return $bytes;
        }

        // Skip ancillary chunks before libpng sees them, including compressed color profiles and text.
        $png = substr($bytes, 0, 8);
        for ($offset = 8; $offset + 12 <= $length; $offset = $end) {
            $size = unpack('N', substr($bytes, $offset, 4))[1];
            $chunk = substr($bytes, $offset + 4, 4);
            $end = $offset + $size + 12;
            if ($end > $length || in_array($chunk, ['acTL', 'fcTL', 'fdAT'], true)
                || hash('crc32b', substr($bytes, $offset + 4, $size + 4), true) !== substr($bytes, $end - 4, 4)) {
                throw $this->invalidImage();
            }

            if (in_array($chunk, ['IHDR', 'PLTE', 'tRNS', 'IDAT', 'IEND'], true)) {
                $png .= substr($bytes, $offset, $end - $offset);
            } elseif (! ctype_lower($chunk[0])) {
                throw $this->invalidImage();
            }

            if ($chunk === 'IEND') {
                if ($size !== 0 || $end !== $length) {
                    throw $this->invalidImage();
                }

                return $png;
            }
        }

        throw $this->invalidImage();
    }

    private function assertPrivateDisk(string $disk): void
    {
        $config = config('filesystems.disks.'.$disk, []);
        if ($disk === 'public' || ($config['visibility'] ?? null) !== 'private' || ($config['serve'] ?? false)) {
            throw $this->unavailable();
        }

        if (($config['driver'] ?? null) === 'local') {
            $normalize = static function (string $path): string {
                $path = rtrim(str_replace('\\', '/', realpath($path) ?: $path), '/').'/';

                return PHP_OS_FAMILY === 'Windows' ? strtolower($path) : $path;
            };
            $root = $normalize(Storage::disk($disk)->path(''));
            if (str_starts_with($root, $normalize(public_path()))
                || str_starts_with($root, $normalize(Storage::disk('public')->path('')))) {
                throw $this->unavailable();
            }
        }
    }

    private function unavailable(): UploadConstraintException
    {
        return new UploadConstraintException('Image processing is temporarily unavailable. Please try again.', statusCode: 503);
    }

    private function invalidImage(): UploadConstraintException
    {
        return new UploadConstraintException('The image is malformed, truncated, or uses an unsupported variant.');
    }
}
