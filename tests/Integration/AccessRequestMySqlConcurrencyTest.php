<?php

use App\Models\AccessRequest;
use App\Models\Agency;
use App\Models\AuditLog;
use App\Models\Research;
use App\Models\User;
use App\Services\ResearchModerationTransitionService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Symfony\Component\Process\Process;
use Tests\TestCase;

uses(TestCase::class);

test('concurrent approval waits for the research archive and rechecks eligibility', function () {
    if (DB::connection()->getDriverName() !== 'mysql') {
        $this->markTestSkipped('Independent MySQL connections are required.');
    }

    $this->artisan('migrate')->assertSuccessful();
    Notification::fake();
    $agency = Agency::create([
        'slug' => 'access-lock-'.str()->random(10),
        'name' => 'Access lock test agency',
        'short_name' => 'ALTA',
        'type' => 'Government Agency',
        'status' => 'active',
    ]);
    $agencyAdmin = User::factory()->create(['agency_id' => $agency->id, 'role' => 'agency_admin', 'status' => 'active']);
    $superAdmin = User::factory()->create(['role' => 'super_admin', 'status' => 'active']);
    $research = Research::create([
        'slug' => 'access-lock-'.str()->random(10),
        'agency_id' => $agency->id,
        'uploaded_by' => $agencyAdmin->id,
        'title' => 'Access request lock test',
        'status' => 'published',
        'published_at' => now(),
        'access_level' => 'restricted',
    ]);
    testRestrictedMainPdf($research);
    $access = AccessRequest::create([
        'research_id' => $research->id,
        'agency_id' => $agency->id,
        'requester_email' => 'lock@example.test',
        'status' => 'pending',
    ]);

    $process = new Process([
        PHP_BINARY,
        base_path('tests/Support/approve_access_request.php'),
        (string) $agencyAdmin->id,
        (string) $access->id,
    ], base_path(), timeout: 15);

    Research::updated(function (Research $record) use ($research, $process): void {
        if ($record->is($research) && $record->wasChanged('status') && $record->status === 'archived') {
            $process->start();
            expect($process->waitUntil(fn (string $type, string $output): bool => str_contains($output, 'research-lock-attempt')))
                ->toBeTrue($process->getOutput().$process->getErrorOutput());
            expect($process->isRunning())->toBeTrue();
        }
    });

    try {
        $request = Request::create('/archive', 'POST', ['reason' => 'Isolated concurrency verification']);
        $request->setUserResolver(fn () => $superAdmin);
        app(ResearchModerationTransitionService::class)->transition($request, $research, ResearchModerationTransitionService::ARCHIVE);

        $process->wait();
        expect($process->getOutput())->toContain('status=409')
            ->and($research->fresh()->status)->toBe('archived')
            ->and($access->fresh()->status)->toBe('pending')
            ->and($access->fresh()->access_token_hash)->toBeNull()
            ->and(AuditLog::where('event', 'access_request.approved')->where('auditable_id', $access->id)->exists())->toBeFalse();
    } finally {
        if ($process->isRunning()) {
            $process->stop();
        }
    }
});
