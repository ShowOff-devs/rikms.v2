<?php

namespace App\Console\Commands;

use App\Models\AccessRequest;
use App\Services\RestrictedAccessEligibility;
use App\Support\Statuses;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class AuditAccessRequestEligibility extends Command
{
    protected $signature = 'rikms:audit-access-request-eligibility
        {--expect-database= : Required exact database identity}
        {--request= : Inspect a single access request ID}';

    protected $description = 'Read-only audit of pending requests for ineligible research';

    public function handle(RestrictedAccessEligibility $eligibility): int
    {
        $connection = DB::connection();
        $actual = $connection->getDriverName() === 'mysql'
            ? (string) $connection->scalar('SELECT DATABASE()', useReadPdo: false)
            : $connection->getDatabaseName();
        $expected = (string) $this->option('expect-database');
        $requestId = $this->option('request');

        if ($actual === '' || $expected === '' || ! hash_equals($actual, $expected)) {
            $this->error('Database identity rejected.');

            return self::FAILURE;
        }

        if ($requestId !== null && ! ctype_digit((string) $requestId)) {
            $this->error('Supply a numeric request ID.');

            return self::FAILURE;
        }

        $rows = [];
        $pending = AccessRequest::query()
            ->useWritePdo()
            ->with(['research' => fn ($query) => $query->withTrashed()->with('agency')])
            ->where('status', Statuses::ACCESS_REQUEST_PENDING)
            ->whereNull('archived_at')
            ->when($requestId !== null, fn ($query) => $query->whereKey($requestId));

        foreach ($pending->lazyById() as $request) {
            [$reason, $file] = $eligibility->inspect($request, $request->research);
            if ($reason === null && ! $eligibility->objectAvailable($file)) {
                $reason = 'document_unavailable';
            }

            if ($reason !== null) {
                $rows[] = [
                    $request->id,
                    $request->research_id,
                    $reason,
                    'Review manually and resolve eligibility before any approval.',
                ];
            }
        }

        $this->table(['Request ID', 'Research ID', 'Category', 'Disposition'], $rows);
        $this->info(count($rows).' ineligible pending request(s).');

        return self::SUCCESS;
    }
}
