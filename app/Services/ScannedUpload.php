<?php

namespace App\Services;

use App\Exceptions\MalwareScanException;

final class ScannedUpload
{
    private bool $closed = false;

    /**
     * @param  array{clean: bool, engine: string, signatures: list<string>, scanned_at: string, malware_scanner: array{active: bool, engine: string}}  $result
     */
    public function __construct(
        private readonly string $temporaryPath,
        private readonly array $result,
        private readonly string $checksum,
        private readonly int $size,
    ) {}

    /**
     * @return array{clean: bool, engine: string, signatures: list<string>, scanned_at: string, malware_scanner: array{active: bool, engine: string}}
     */
    public function result(): array
    {
        return $this->result;
    }

    public function isClean(): bool
    {
        return $this->result['clean'];
    }

    public function checksum(): string
    {
        return $this->checksum;
    }

    public function size(): int
    {
        return $this->size;
    }

    /** @return resource */
    public function openVerifiedStream()
    {
        if ($this->closed || ! $this->hasExpectedIntegrity()) {
            throw new MalwareScanException('staged_content_changed');
        }

        $stream = @fopen($this->temporaryPath, 'rb');

        if (! is_resource($stream)) {
            throw new MalwareScanException('temporary_file_unreadable');
        }

        return $stream;
    }

    public function hasExpectedIntegrity(): bool
    {
        if ($this->closed || ! is_file($this->temporaryPath)) {
            return false;
        }

        $size = @filesize($this->temporaryPath);
        $checksum = @hash_file('sha256', $this->temporaryPath);

        return $size === $this->size && is_string($checksum) && hash_equals($this->checksum, $checksum);
    }

    public function close(): void
    {
        if ($this->closed) {
            return;
        }

        $this->closed = true;

        if (is_file($this->temporaryPath)) {
            @unlink($this->temporaryPath);
        }
    }

    public function __destruct()
    {
        $this->close();
    }
}
