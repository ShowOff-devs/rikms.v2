<?php

use App\Contracts\MalwareScanner;
use App\Exceptions\MalwareScanException;
use App\Models\AccessRequest;
use App\Models\Agency;
use App\Models\Research;
use App\Models\User;
use App\Services\AgencyUploadPermit;
use App\Services\MalwareScanner\ClamAvMalwareScanner;
use App\Services\MalwareScanner\NullMalwareScanner;
use App\Services\RequiredAuditWriter;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    Storage::fake('local');
    Storage::fake('public');
    config(['rikms.uploads.quarantine_disk' => 'local']);
});

function uploadTestAgency(string $suffix = 'main'): Agency
{
    return Agency::create([
        'slug' => 'upload-security-'.$suffix,
        'name' => 'Upload security '.$suffix,
        'short_name' => 'USA-'.$suffix,
        'type' => 'Government Agency',
        'status' => 'active',
    ]);
}

function uploadTestAdmin(Agency $agency): User
{
    return User::factory()->create([
        'agency_id' => $agency->id,
        'role' => 'agency_admin',
        'status' => 'active',
    ]);
}

function uploadTestResearch(User $user): Research
{
    return Research::create([
        'slug' => 'upload-security-'.str()->uuid(),
        'agency_id' => $user->agency_id,
        'uploaded_by' => $user->id,
        'title' => 'Upload security test',
        'status' => 'draft',
        'access_level' => 'request_required',
    ]);
}

function uploadTestJpegWithExif(): string
{
    $image = imagecreatetruecolor(30, 20);
    ob_start();
    imagejpeg($image);
    $jpeg = ob_get_clean();
    $tag = "2026:11:25 00:00:00\0";
    $exif = "Exif\0\0II".pack('vV', 42, 8)
        .pack('vvvVVV', 1, 0x0132, 2, strlen($tag), 26, 0).$tag;

    return substr($jpeg, 0, 2)."\xFF\xE1".pack('n', strlen($exif) + 2).$exif.substr($jpeg, 2);
}

test('a scanned JPEG is normalized as PNG, strips EXIF and is published only to the authenticated agency', function () {
    $agency = uploadTestAgency();
    $other = uploadTestAgency('other');
    $admin = uploadTestAdmin($agency);
    $jpeg = uploadTestJpegWithExif();
    expect($jpeg)->toContain("Exif\0\0")->toContain('2026:11:25');

    $this->actingAs($admin)->post('/api/agency/profile/logo', [
        'logo' => UploadedFile::fake()->createWithContent('photo.jpg', $jpeg),
        'agency_id' => $other->id,
    ])->assertCreated();

    $path = $agency->fresh()->logo_path;
    expect($path)->toMatch('#^agency-logos/'.$agency->id.'/[a-f0-9-]{36}\.png$#')
        ->and($other->fresh()->logo_path)->toBeNull()
        ->and(Storage::disk('local')->allFiles('research/quarantine'))->toBeEmpty()
        ->and(Storage::disk('public')->allFiles())->toBe([$path])
        ->and(Storage::disk('public')->mimeType($path))->toBe('image/png');
    $bytes = Storage::disk('public')->get($path);
    expect($bytes)->not->toContain('Exif')->not->toContain('2026:11:25');
    expect(getimagesizefromstring($bytes))->toMatchArray([0 => 30, 1 => 20, 2 => IMAGETYPE_PNG]);
});

test('a single-frame WebP is accepted and re-encoded as PNG', function () {
    $agency = uploadTestAgency();
    $admin = uploadTestAdmin($agency);
    $image = imagecreatetruecolor(30, 20);
    ob_start();
    imagewebp($image);
    $bytes = ob_get_clean();

    $this->actingAs($admin)->post('/api/agency/profile/logo', [
        'logo' => UploadedFile::fake()->createWithContent('image.webp', $bytes),
    ])->assertCreated();

    expect(Storage::disk('public')->mimeType($agency->fresh()->logo_path))->toBe('image/png');
});

test('image rejection preserves the saved asset and cleans quarantine', function (string $case, int $status) {
    $agency = uploadTestAgency();
    $admin = uploadTestAdmin($agency);
    $old = 'agency-logos/'.$agency->id.'/saved.png';
    Storage::disk('public')->put($old, 'saved asset');
    $agency->update(['logo_path' => $old]);

    $upload = match ($case) {
        'svg' => UploadedFile::fake()->createWithContent('vector.svg', '<svg xmlns="http://www.w3.org/2000/svg"/>'),
        'spoofed' => UploadedFile::fake()->createWithContent('spoof.png', '<svg xmlns="http://www.w3.org/2000/svg"/>'),
        'mismatched-raster' => UploadedFile::fake()->createWithContent('spoof.png', uploadTestJpegWithExif()),
        'truncated' => UploadedFile::fake()->createWithContent('broken.jpg', substr(uploadTestJpegWithExif(), 0, -2)),
        'png-truncated' => UploadedFile::fake()->createWithContent(
            'broken.png',
            substr(UploadedFile::fake()->image('good.png')->getContent(), 0, -1),
        ),
        'dimension' => UploadedFile::fake()->image('wide.png', 2049, 10),
        'pixels' => UploadedFile::fake()->image('large.png', 2000, 1700),
        'size' => UploadedFile::fake()->image('large.png')->size(2049),
        default => UploadedFile::fake()->image('safe.png'),
    };

    if ($case === 'malware') {
        $this->mock(MalwareScanner::class)->shouldReceive('scan')->once()->andReturn([
            'clean' => false, 'active' => true, 'engine' => 'clamav', 'signatures' => ['Test-Signature'],
        ]);
    } elseif ($case === 'outage') {
        $this->mock(MalwareScanner::class)->shouldReceive('scan')->once()->andThrow(new MalwareScanException('unavailable'));
    } elseif ($case === 'disabled') {
        $this->app->instance(MalwareScanner::class, new NullMalwareScanner);
    } elseif ($case === 'unsafe-quarantine') {
        config(['rikms.uploads.quarantine_disk' => 'public']);
    }

    $this->actingAs($admin)->post('/api/agency/profile/logo', ['logo' => $upload], ['Accept' => 'application/json'])
        ->assertStatus($status)->assertJsonValidationErrors('logo');
    expect($agency->fresh()->logo_path)->toBe($old)
        ->and(Storage::disk('public')->allFiles())->toBe([$old])
        ->and(Storage::disk('local')->allFiles('research/quarantine'))->toBeEmpty();
})->with([
    ['svg', 415], ['spoofed', 415], ['mismatched-raster', 415], ['truncated', 422],
    ['png-truncated', 422], ['dimension', 422], ['pixels', 422], ['size', 413],
    ['malware', 422], ['outage', 503], ['disabled', 503], ['unsafe-quarantine', 503],
]);

test('an image audit failure preserves the active logo and removes the staged replacement', function () {
    $agency = uploadTestAgency();
    $admin = uploadTestAdmin($agency);
    $old = 'agency-logos/'.$agency->id.'/saved.png';
    Storage::disk('public')->put($old, 'saved asset');
    $agency->update(['logo_path' => $old]);
    $this->mock(RequiredAuditWriter::class)->shouldReceive('record')->once()->andThrow(new RuntimeException('Test audit failure'));

    $this->actingAs($admin)->post('/api/agency/profile/logo', [
        'logo' => UploadedFile::fake()->image('good.png'),
    ], ['Accept' => 'application/json'])->assertServerError();

    expect($agency->fresh()->logo_path)->toBe($old)
        ->and(Storage::disk('public')->allFiles())->toBe([$old])
        ->and(Storage::disk('local')->allFiles())->toBeEmpty();
});

test('document image analytics export and decision buckets limit independently with Retry-After', function () {
    foreach (['document-upload', 'image-upload', 'analytics', 'export', 'access-decision'] as $operation) {
        config(["rikms.agency_rate_limits.{$operation}.agency" => 1]);
    }
    Notification::fake();
    $agency = uploadTestAgency();
    $admin = uploadTestAdmin($agency);
    $other = uploadTestAdmin(uploadTestAgency('other'));
    $research = uploadTestResearch($admin);
    $access = AccessRequest::create([
        'agency_id' => $agency->id,
        'research_id' => $research->id,
        'requester_email' => 'requester@example.test',
        'status' => 'pending',
    ]);
    $documentUrl = "/api/agency/research/{$research->id}/files";

    $this->actingAs($other)->postJson($documentUrl)->assertForbidden();
    $this->postJson("/api/agency/access-requests/{$access->id}/approve")->assertForbidden();
    $this->actingAs($admin)->postJson($documentUrl)->assertUnprocessable();
    $this->postJson($documentUrl)->assertTooManyRequests()->assertHeader('Retry-After');

    $this->post('/api/agency/settings/profile-photo', ['photo' => UploadedFile::fake()->image('photo.png')])->assertCreated();
    $this->postJson('/api/agency/profile/logo')->assertTooManyRequests()->assertHeader('Retry-After');

    $this->getJson('/api/agency/analytics')->assertOk();
    $this->getJson('/api/agency/analytics/project-reports/summary')->assertTooManyRequests()->assertHeader('Retry-After');
    $this->get('/api/agency/analytics/export?format=pdf')->assertOk();
    $this->get('/api/agency/analytics/project-reports/export')->assertTooManyRequests()->assertHeader('Retry-After');

    $this->postJson("/api/agency/access-requests/{$access->id}/deny", ['public_denial_reason' => 'Not eligible.'])->assertOk();
    $this->postJson("/api/agency/access-requests/{$access->id}/approve")->assertTooManyRequests()->assertHeader('Retry-After');

    $this->actingAs($other)->getJson('/api/agency/analytics')->assertOk();
    $this->post('/api/agency/profile/logo', ['logo' => UploadedFile::fake()->image('logo.png')])->assertCreated();
});

test('MySQL admission caps concurrent requests across independent sessions and releases on rejection', function () {
    $database = DB::connection();
    if ($database->getDriverName() !== 'mysql') {
        $this->markTestSkipped('Requires an isolated MySQL instance.');
    }

    config([
        'rikms.uploads.in_flight_per_agency' => 1,
        'rikms.uploads.in_flight_global' => 1,
        'database.connections.upload_competitor' => $database->getConfig(),
    ]);
    $agency = uploadTestAgency();
    $admin = uploadTestAdmin($agency);
    $other = uploadTestAdmin(uploadTestAgency('other'));
    $competing = new AgencyUploadPermit(
        DB::connection('upload_competitor')->getPdo(),
        $database->getDatabaseName().'|'.config('cache.prefix'),
    );

    try {
        expect($competing->acquireSlot('agency:'.$agency->id, 1))->toBeTrue();
        expect($competing->acquireSlot('global', 1))->toBeTrue();

        $this->actingAs($admin)->postJson('/api/agency/profile/logo')->assertTooManyRequests()->assertHeader('Retry-After', '10');
        $this->actingAs($other)->postJson('/api/agency/profile/logo')->assertTooManyRequests();
        $competing->release();

        // A validation rejection must release both slots so a later request can finish.
        $this->actingAs($admin)->postJson('/api/agency/profile/logo')->assertUnprocessable();
        $this->post('/api/agency/profile/logo', ['logo' => UploadedFile::fake()->image('logo.png')])->assertCreated();
        expect(Storage::disk('public')->allFiles())->toHaveCount(1);
    } finally {
        $competing->release();
        DB::purge('upload_competitor');
    }
});

test('an upload that loses MySQL ownership cannot publish', function (string $kind) {
    if (DB::connection()->getDriverName() !== 'mysql') {
        $this->markTestSkipped('Requires an isolated MySQL instance.');
    }

    $agency = uploadTestAgency();
    $admin = uploadTestAdmin($agency);
    $this->mock(MalwareScanner::class)->shouldReceive('scan')->once()->andReturnUsing(function (): array {
        expect((int) DB::connection()->scalar('SELECT RELEASE_ALL_LOCKS()', useReadPdo: false))->toBe(2);

        return ['clean' => true, 'active' => true, 'engine' => 'fake', 'signatures' => []];
    });

    $research = uploadTestResearch($admin);
    [$url, $payload] = $kind === 'image'
        ? ['/api/agency/profile/logo', ['logo' => UploadedFile::fake()->image('logo.png')]]
        : ["/api/agency/research/{$research->id}/files", ['file' => testPdfUpload()]];
    $this->actingAs($admin)->post($url, $payload, ['Accept' => 'application/json'])->assertStatus(503);
    expect($agency->fresh()->logo_path)->toBeNull()
        ->and($research->files()->count())->toBe(0)
        ->and(Storage::disk('public')->allFiles())->toBeEmpty()
        ->and(Storage::disk('local')->allFiles())->toBeEmpty();
})->with(['image', 'document']);

test('a real ClamAV instance accepts a quarantined raster before publication', function () {
    if (env('RIKMS_S3_CLAMAV_INTEGRATION') !== '1') {
        $this->markTestSkipped('Requires the disposable ClamAV service.');
    }

    config([
        'rikms.uploads.clamav_host' => '127.0.0.1',
        'rikms.uploads.clamav_port' => (int) env('RIKMS_TEST_CLAMAV_PORT'),
        'rikms.uploads.clamav_timeout_seconds' => 15,
    ]);
    $this->app->instance(MalwareScanner::class, new ClamAvMalwareScanner);
    $admin = uploadTestAdmin(uploadTestAgency());
    $this->actingAs($admin)->post('/api/agency/profile/logo', [
        'logo' => UploadedFile::fake()->image('logo.png'),
    ], ['Accept' => 'application/json'])->assertCreated();
    $first = $admin->agency->fresh()->logo_path;
    expect(Storage::disk('local')->allFiles())->toBeEmpty()
        ->and(Storage::disk('public')->allFiles())->toBe([$first])
        ->and($admin->agency->fresh()->logo_path)->toBe($first);
});
