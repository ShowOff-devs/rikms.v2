<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class AuditAgencyTenantIntegrity extends Command
{
    protected $signature = 'rikms:audit-agency-tenant-integrity
        {--expect-database= : Required exact database identity}';

    protected $description = 'Read-only audit of agency ownership consistency for research files and access requests';

    public function handle(): int
    {
        $actualDatabase = (string) DB::connection()->getDatabaseName();
        $expectedDatabase = trim((string) $this->option('expect-database'));

        if ($expectedDatabase === '' || ! hash_equals($actualDatabase, $expectedDatabase)) {
            $this->components->error('Database identity rejected. Supply the exact expected database name.');

            return self::FAILURE;
        }

        $fileMismatches = DB::table('research_files as files')
            ->join('research', 'research.id', '=', 'files.research_id')
            ->where(function ($query): void {
                $query->whereNull('files.agency_id')
                    ->orWhereNull('research.agency_id')
                    ->orWhereColumn('files.agency_id', '<>', 'research.agency_id');
            })
            ->orderBy('files.id')
            ->get([
                'files.id as record_id',
                'files.research_id',
                'files.report_highlight_id',
                'files.agency_id as record_agency_id',
                'research.agency_id as research_agency_id',
            ]);

        $accessRequestMismatches = DB::table('access_requests as access_requests')
            ->join('research', 'research.id', '=', 'access_requests.research_id')
            ->where(function ($query): void {
                $query->whereNull('access_requests.agency_id')
                    ->orWhereNull('research.agency_id')
                    ->orWhereColumn('access_requests.agency_id', '<>', 'research.agency_id');
            })
            ->orderBy('access_requests.id')
            ->get([
                'access_requests.id as record_id',
                'access_requests.research_id',
                'access_requests.agency_id as record_agency_id',
                'research.agency_id as research_agency_id',
            ]);

        $rows = $fileMismatches->map(fn ($row): array => [
            'research_file',
            $row->record_id,
            $row->research_id,
            $row->record_agency_id ?? 'null',
            $row->research_agency_id ?? 'null',
            $row->report_highlight_id === null ? 'main' : 'supporting',
        ])->concat($accessRequestMismatches->map(fn ($row): array => [
            'access_request',
            $row->record_id,
            $row->research_id,
            $row->record_agency_id ?? 'null',
            $row->research_agency_id ?? 'null',
            'request',
        ]))->values();

        $this->table(
            ['Type', 'Record', 'Research', 'Record agency', 'Research agency', 'Role'],
            $rows->all(),
        );

        if ($rows->isNotEmpty()) {
            $this->components->warn('Tenant mismatches found. This command is read-only and made no repairs.');

            return self::FAILURE;
        }

        $this->components->info('No cross-agency research-file or access-request mismatches were found. No records were changed.');

        return self::SUCCESS;
    }
}
