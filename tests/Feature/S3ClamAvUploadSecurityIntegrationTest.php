<?php

use App\Contracts\MalwareScanner;
use App\Services\MalwareScanner\ClamAvClient;
use App\Services\MalwareScanner\ClamAvMalwareScanner;
use App\Services\QuarantinedUploadStorage;
use App\Services\UploadSecurityScanner;
use Aws\S3\S3Client;
use Illuminate\Support\Facades\Storage;

test('real S3-compatible storage and ClamAV INSTREAM preserve exact clean bytes and reject malware', function () {
    if (env('RIKMS_S3_CLAMAV_INTEGRATION') !== '1') {
        $this->markTestSkipped('Disposable S3 and ClamAV integration endpoints are not configured.');
    }

    $endpoint = (string) env('RIKMS_TEST_S3_ENDPOINT');
    $key = (string) env('RIKMS_TEST_S3_KEY');
    $secret = (string) env('RIKMS_TEST_S3_SECRET');
    $region = (string) env('RIKMS_TEST_S3_REGION', 'us-east-1');
    $quarantineBucket = (string) env('RIKMS_TEST_S3_QUARANTINE_BUCKET');
    $storageBucket = (string) env('RIKMS_TEST_S3_STORAGE_BUCKET');
    $temporaryDirectory = sys_get_temp_dir().DIRECTORY_SEPARATOR.'rikms-s3-scan-'.str()->uuid();
    mkdir($temporaryDirectory, 0700, true);

    $client = new S3Client([
        'version' => 'latest',
        'region' => $region,
        'endpoint' => $endpoint,
        'use_path_style_endpoint' => true,
        'credentials' => ['key' => $key, 'secret' => $secret],
    ]);

    foreach ([$quarantineBucket, $storageBucket] as $bucket) {
        $client->createBucket(['Bucket' => $bucket]);
    }

    config()->set([
        'filesystems.disks.phase7d2_quarantine' => [
            'driver' => 's3',
            'key' => $key,
            'secret' => $secret,
            'region' => $region,
            'bucket' => $quarantineBucket,
            'endpoint' => $endpoint,
            'use_path_style_endpoint' => true,
            'visibility' => 'private',
            'throw' => true,
        ],
        'filesystems.disks.phase7d2_storage' => [
            'driver' => 's3',
            'key' => $key,
            'secret' => $secret,
            'region' => $region,
            'bucket' => $storageBucket,
            'endpoint' => $endpoint,
            'use_path_style_endpoint' => true,
            'visibility' => 'private',
            'throw' => true,
        ],
        'rikms.uploads.scan_temp_directory' => $temporaryDirectory,
        'rikms.uploads.scan_temp_min_free_mb' => 0,
        'rikms.uploads.scan_read_timeout_seconds' => 30,
        'rikms.uploads.clamav_host' => (string) env('RIKMS_TEST_CLAMAV_HOST', '127.0.0.1'),
        'rikms.uploads.clamav_port' => (int) env('RIKMS_TEST_CLAMAV_PORT', 3310),
        'rikms.uploads.clamav_timeout_seconds' => 30,
        'rikms.uploads.clamav_stream_max_length_mb' => 100,
    ]);
    Storage::forgetDisk('phase7d2_quarantine');
    Storage::forgetDisk('phase7d2_storage');
    $this->app->instance(MalwareScanner::class, new ClamAvMalwareScanner);

    $cleanPath = 'research/quarantine/clean.pdf';
    $destination = 'research/42/clean.pdf';
    $infectedPath = 'research/quarantine/infected.pdf';
    $cleanBytes = testPdfContent(64 * 1024);
    $eicar = 'X5O!P%@AP[4\\PZX54(P^)7CC)7}$EICAR-STANDARD-ANTIVIRUS-TEST-FILE!$H+H*';
    try {
        Storage::disk('phase7d2_quarantine')->put($cleanPath, $cleanBytes);
        $scanned = app(UploadSecurityScanner::class)->scanStoredFile('phase7d2_quarantine', $cleanPath);

        expect($scanned->isClean())->toBeTrue()
            ->and($scanned->result()['malware_scanner'])->toBe(['active' => true, 'engine' => 'clamav'])
            ->and(app(QuarantinedUploadStorage::class)->promoteScanned(
                $scanned,
                'phase7d2_quarantine',
                $cleanPath,
                'phase7d2_storage',
                $destination,
            ))->toBeTrue()
            ->and(Storage::disk('phase7d2_storage')->get($destination))->toBe($cleanBytes);

        $clamClient = new ClamAvClient;
        $socket = $clamClient->connect();

        try {
            $clamClient->write($socket, "zINSTREAM\0");
            $clamClient->write($socket, pack('N', strlen($eicar)).$eicar);
            $clamClient->write($socket, pack('N', 0));
            $clamResponse = $clamClient->readResponse($socket);
        } finally {
            fclose($socket);
        }

        expect($clamResponse)->toMatch('/^stream: .+ FOUND$/');

        Storage::disk('phase7d2_quarantine')->put($infectedPath, testPdfContent(8192).$eicar);
        $infected = app(UploadSecurityScanner::class)->scanStoredFile('phase7d2_quarantine', $infectedPath);
        expect($infected->isClean())->toBeFalse();
        $infected->close();
    } finally {
        Storage::forgetDisk('phase7d2_quarantine');
        Storage::forgetDisk('phase7d2_storage');

        foreach ([$quarantineBucket, $storageBucket] as $bucket) {
            $objects = $client->listObjectsV2(['Bucket' => $bucket]);
            $keys = collect($objects['Contents'] ?? [])->pluck('Key')->map(fn (string $objectKey): array => ['Key' => $objectKey])->all();

            if ($keys !== []) {
                $client->deleteObjects(['Bucket' => $bucket, 'Delete' => ['Objects' => $keys]]);
            }

            $client->deleteBucket(['Bucket' => $bucket]);
        }

        foreach (glob($temporaryDirectory.DIRECTORY_SEPARATOR.'*') ?: [] as $path) {
            @unlink($path);
        }

        @rmdir($temporaryDirectory);
    }
});
