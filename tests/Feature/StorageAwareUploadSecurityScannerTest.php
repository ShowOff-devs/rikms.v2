<?php

use App\Contracts\MalwareScanner;
use App\Exceptions\MalwareScanException;
use App\Services\QuarantinedUploadStorage;
use App\Services\UploadSecurityScanner;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    $this->scanTempDirectory = sys_get_temp_dir().DIRECTORY_SEPARATOR.'rikms-scan-'.str()->uuid();
    mkdir($this->scanTempDirectory, 0700, true);

    config()->set([
        'rikms.uploads.scan_temp_directory' => $this->scanTempDirectory,
        'rikms.uploads.scan_temp_min_free_mb' => 0,
        'rikms.uploads.scan_read_timeout_seconds' => 10,
        'rikms.uploads.clamav_stream_max_length_mb' => 100,
    ]);
});

afterEach(function () {
    foreach (glob($this->scanTempDirectory.DIRECTORY_SEPARATOR.'*') ?: [] as $path) {
        @unlink($path);
    }

    @rmdir($this->scanTempDirectory);
});

test('a remote quarantine object is streamed scanned and promoted from the exact scanned bytes', function () {
    Storage::fake('upload_quarantine_s3');
    Storage::fake('private_uploads_s3');
    $path = 'research/quarantine/'.str()->uuid().'.pdf';
    $destination = 'research/42/accepted.pdf';
    $scannedBytes = testPdfContent(32 * 1024);
    $replacementBytes = testPdfContent(33 * 1024);
    Storage::disk('upload_quarantine_s3')->put($path, $scannedBytes);

    $scanned = app(UploadSecurityScanner::class)->scanStoredFile('upload_quarantine_s3', $path);
    Storage::disk('upload_quarantine_s3')->put($path, $replacementBytes);

    expect($scanned->isClean())->toBeTrue()
        ->and($scanned->checksum())->toBe(hash('sha256', $scannedBytes));

    $promoted = app(QuarantinedUploadStorage::class)->promoteScanned(
        $scanned,
        'upload_quarantine_s3',
        $path,
        'private_uploads_s3',
        $destination,
    );

    expect($promoted)->toBeTrue()
        ->and(Storage::disk('private_uploads_s3')->get($destination))->toBe($scannedBytes)
        ->and(Storage::disk('upload_quarantine_s3')->exists($path))->toBeFalse()
        ->and(glob($this->scanTempDirectory.DIRECTORY_SEPARATOR.'*'))->toBe([]);
});

test('local quarantine clean content uses the same bounded staging workflow', function () {
    Storage::fake('upload_quarantine');
    $path = 'research/quarantine/'.str()->uuid().'.pdf';
    $content = testPdfContent(16 * 1024);
    Storage::disk('upload_quarantine')->put($path, $content);

    $scanned = app(UploadSecurityScanner::class)->scanStoredFile('upload_quarantine', $path);

    expect($scanned->isClean())->toBeTrue()
        ->and($scanned->size())->toBe(strlen($content))
        ->and($scanned->checksum())->toBe(hash('sha256', $content))
        ->and(glob($this->scanTempDirectory.DIRECTORY_SEPARATOR.'*'))->toHaveCount(1);

    $scanned->close();

    expect(glob($this->scanTempDirectory.DIRECTORY_SEPARATOR.'*'))->toBe([]);
});

test('infected remote content is rejected and temporary staging is removed', function () {
    Storage::fake('upload_quarantine_s3');
    $path = 'research/quarantine/'.str()->uuid().'.pdf';
    $content = testPdfContent(8192).'EICAR-STANDARD-ANTIVIRUS-TEST-FILE';
    Storage::disk('upload_quarantine_s3')->put($path, $content);

    $scanned = app(UploadSecurityScanner::class)->scanStoredFile('upload_quarantine_s3', $path);

    expect($scanned->isClean())->toBeFalse()
        ->and($scanned->result()['signatures'])->toContain('eicar-test-signature');

    $scanned->close();

    expect(glob($this->scanTempDirectory.DIRECTORY_SEPARATOR.'*'))->toBe([]);
});

test('missing and unauthorized quarantine objects fail closed', function () {
    Storage::fake('upload_quarantine_s3');
    $scanner = app(UploadSecurityScanner::class);

    foreach ([
        ['research/quarantine/missing.pdf', 'source_missing'],
        ['research/private/not-quarantine.pdf', 'unauthorized_source'],
        ['../quarantine/traversal.pdf', 'unauthorized_source'],
    ] as [$path, $reason]) {
        try {
            $scanner->scanStoredFile('upload_quarantine_s3', $path);
            $this->fail("Expected {$reason}.");
        } catch (MalwareScanException $exception) {
            expect($exception->reason)->toBe($reason);
        }
    }

    expect(glob($this->scanTempDirectory.DIRECTORY_SEPARATOR.'*'))->toBe([]);
});

test('permission failures and truncated remote streams fail closed and clean staging', function () {
    $denied = Mockery::mock(FilesystemAdapter::class);
    $denied->shouldReceive('exists')->once()->andReturnTrue();
    $denied->shouldReceive('size')->once()->andReturn(1024);
    $denied->shouldReceive('readStream')->once()->andThrow(new RuntimeException('denied'));
    Storage::shouldReceive('disk')->with('denied')->andReturn($denied);

    try {
        app(UploadSecurityScanner::class)->scanStoredFile('denied', 'research/quarantine/denied.pdf');
        $this->fail('Expected a read permission failure.');
    } catch (MalwareScanException $exception) {
        expect($exception->reason)->toBe('source_unreadable');
    }

    $shortStream = fopen('php://temp', 'w+b');
    fwrite($shortStream, 'short');
    rewind($shortStream);
    $truncated = Mockery::mock(FilesystemAdapter::class);
    $truncated->shouldReceive('exists')->once()->andReturnTrue();
    $truncated->shouldReceive('size')->once()->andReturn(1024);
    $truncated->shouldReceive('readStream')->once()->andReturn($shortStream);
    Storage::shouldReceive('disk')->with('truncated')->andReturn($truncated);

    try {
        app(UploadSecurityScanner::class)->scanStoredFile('truncated', 'research/quarantine/truncated.pdf');
        $this->fail('Expected a truncated stream failure.');
    } catch (MalwareScanException $exception) {
        expect($exception->reason)->toBe('source_truncated');
    }

    expect(glob($this->scanTempDirectory.DIRECTORY_SEPARATOR.'*'))->toBe([]);
});

test('oversized streams are rejected before opening and scanner errors remove staging', function () {
    Storage::fake('upload_quarantine_s3');
    config()->set('rikms.uploads.clamav_stream_max_length_mb', 1);
    $oversized = 'research/quarantine/oversized.pdf';
    Storage::disk('upload_quarantine_s3')->put($oversized, str_repeat('x', (1024 * 1024) + 1));

    try {
        app(UploadSecurityScanner::class)->scanStoredFile('upload_quarantine_s3', $oversized);
        $this->fail('Expected the stream limit to reject the object.');
    } catch (MalwareScanException $exception) {
        expect($exception->reason)->toBe('stream_limit_exceeded');
    }

    config()->set('rikms.uploads.clamav_stream_max_length_mb', 100);
    $failure = 'research/quarantine/scanner-failure.pdf';
    Storage::disk('upload_quarantine_s3')->put($failure, testPdfContent(8192));
    $this->app->instance(MalwareScanner::class, new class implements MalwareScanner
    {
        public function scan(string $absolutePath): array
        {
            throw new MalwareScanException('timeout');
        }
    });

    try {
        app(UploadSecurityScanner::class)->scanStoredFile('upload_quarantine_s3', $failure);
        $this->fail('Expected the scanner timeout.');
    } catch (MalwareScanException $exception) {
        expect($exception->reason)->toBe('timeout');
    }

    expect(glob($this->scanTempDirectory.DIRECTORY_SEPARATOR.'*'))->toBe([]);
});

test('concurrent scan objects use independent staging files', function () {
    Storage::fake('upload_quarantine_s3');
    $firstPath = 'research/quarantine/first.pdf';
    $secondPath = 'research/quarantine/second.pdf';
    Storage::disk('upload_quarantine_s3')->put($firstPath, testPdfContent(8192));
    Storage::disk('upload_quarantine_s3')->put($secondPath, testPdfContent(16384));

    $first = app(UploadSecurityScanner::class)->scanStoredFile('upload_quarantine_s3', $firstPath);
    $second = app(UploadSecurityScanner::class)->scanStoredFile('upload_quarantine_s3', $secondPath);

    expect(glob($this->scanTempDirectory.DIRECTORY_SEPARATOR.'*'))->toHaveCount(2)
        ->and($first->checksum())->not->toBe($second->checksum());

    $first->close();

    expect($second->hasExpectedIntegrity())->toBeTrue()
        ->and(glob($this->scanTempDirectory.DIRECTORY_SEPARATOR.'*'))->toHaveCount(1);

    $second->close();

    expect(glob($this->scanTempDirectory.DIRECTORY_SEPARATOR.'*'))->toBe([]);
});
