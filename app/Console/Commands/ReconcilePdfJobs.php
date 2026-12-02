<?php

namespace App\Console\Commands;

use App\Jobs\ParsePdfDocumentJob;
use App\Services\PdfJobReconciliationService;
use App\Services\QueueJobPayloadInspector;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class ReconcilePdfJobs extends Command
{
    protected $signature = 'rikms:pdf-jobs:reconcile
        {--expect-database= : Required exact database identity}
        {--execute : Process explicitly selected READY_TO_PROCESS jobs synchronously}
        {--job=* : Queue job IDs selected for gated execution}
        {--confirm= : Must equal PROCESS_VALIDATED_PDF_JOB for execution}';

    protected $description = 'Dry-run reconciliation of queued PDF parsing jobs without unserializing payload objects';

    public function handle(QueueJobPayloadInspector $inspector, PdfJobReconciliationService $reconciler): int
    {
        $actualDatabase = (string) DB::connection()->getDatabaseName();
        $expectedDatabase = trim((string) $this->option('expect-database'));

        if ($expectedDatabase === '' || ! hash_equals($actualDatabase, $expectedDatabase)) {
            $this->components->error('Database identity rejected. Supply the exact expected database name.');

            return self::FAILURE;
        }

        $rows = DB::table((string) config('queue.connections.database.table', 'jobs'))
            ->where('queue', (string) config('queue.connections.database.queue', 'default'))
            ->orderBy('id')
            ->get(['id', 'queue', 'payload', 'attempts', 'reserved_at', 'available_at', 'created_at']);

        $seenFiles = [];
        $assessments = [];

        foreach ($rows as $row) {
            $references = $inspector->inspect((string) $row->payload);

            if (($references['class'] ?? null) !== ParsePdfDocumentJob::class) {
                continue;
            }

            $assessment = $this->assessReferences($references, $reconciler);
            $fileId = $references['file_id'] ?? null;

            if ($fileId !== null && isset($seenFiles[$fileId])) {
                $assessment = [
                    'classification' => PdfJobReconciliationService::DUPLICATE_WORK,
                    'reason' => 'Another pending row already references this file.',
                    'file' => $assessment['file'] ?? null,
                ];
            } elseif ($fileId !== null) {
                $seenFiles[$fileId] = true;
            }

            $assessments[] = compact('row', 'references', 'assessment');
        }

        $this->table(
            ['Job', 'Queue', 'Attempts', 'Research', 'File', 'Available', 'Classification', 'Reason'],
            collect($assessments)->map(fn (array $item): array => [
                $item['row']->id,
                $item['row']->queue,
                $item['row']->attempts,
                $item['references']['research_id'] ?? 'invalid',
                $item['references']['file_id'] ?? 'invalid',
                date(DATE_ATOM, (int) $item['row']->available_at),
                $item['assessment']['classification'],
                $item['assessment']['reason'],
            ])->all(),
        );

        $this->components->info('Dry-run inspection completed. No queue rows or result records were changed.');

        if (! $this->option('execute')) {
            return self::SUCCESS;
        }

        return $this->executeSelected($assessments);
    }

    /** @param array<string, mixed> $references */
    private function assessReferences(array $references, PdfJobReconciliationService $reconciler): array
    {
        if (! is_int($references['research_id'] ?? null) || ! is_int($references['file_id'] ?? null)) {
            return [
                'classification' => PdfJobReconciliationService::INVALID_REFERENCE,
                'reason' => 'The known scalar payload contract is incomplete.',
                'file' => null,
            ];
        }

        return $reconciler->assess(
            $references['research_id'],
            $references['file_id'],
            $references['agency_id'],
            $references['uploaded_by_user_id'],
        );
    }

    /** @param array<int, array<string, mixed>> $assessments */
    private function executeSelected(array $assessments): int
    {
        if (! filter_var(config('rikms.pdf_jobs.reconciliation_execution_enabled', false), FILTER_VALIDATE_BOOL)
            || $this->option('confirm') !== 'PROCESS_VALIDATED_PDF_JOB') {
            $this->components->error('Execution is disabled or confirmation is invalid.');

            return self::FAILURE;
        }

        $selected = collect($this->option('job'))->map(fn (mixed $id): int => (int) $id)->filter()->unique();

        if ($selected->isEmpty()) {
            $this->components->error('Execution requires at least one explicit --job ID.');

            return self::FAILURE;
        }

        foreach ($assessments as $item) {
            if (! $selected->contains((int) $item['row']->id)) {
                continue;
            }

            if ($item['assessment']['classification'] !== PdfJobReconciliationService::READY_TO_PROCESS) {
                $this->components->error("Job {$item['row']->id} is not READY_TO_PROCESS.");

                return self::FAILURE;
            }

            $references = $item['references'];
            app()->call([
                new ParsePdfDocumentJob(
                    $references['research_id'],
                    $references['file_id'],
                    $references['agency_id'],
                    $references['uploaded_by_user_id'],
                ),
                'handle',
            ]);
        }

        $this->components->info('Only explicitly selected, revalidated jobs were processed. Existing queue rows were not deleted.');

        return self::SUCCESS;
    }
}
