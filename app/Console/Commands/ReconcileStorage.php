<?php

namespace App\Console\Commands;

use App\Models\Mongo\AiMetadata;
use App\Models\Mongo\PdfParsingResult;
use App\Models\Mongo\SdgClassification;
use App\Models\ResearchFile;
use App\Services\AiStatusReconciliationService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;
use League\Flysystem\Local\LocalFilesystemAdapter;
use Throwable;

class ReconcileStorage extends Command
{
    protected $signature = 'rikms:storage-reconcile
        {--repair : Remove unreferenced/stale objects and mark missing metadata records}
        {--quarantine-hours=24 : Minimum age for abandoned quarantine objects}';

    protected $description = 'Reconcile research metadata, private objects, quarantine objects, and MongoDB AI results';

    /** @var array<string, string> */
    private array $storageNamespaces = [];

    public function handle(AiStatusReconciliationService $aiReconciliation): int
    {
        $this->storageNamespaces = [];
        $repair = (bool) $this->option('repair');

        if ($repair && ! config('rikms.uploads.reconciliation_repair_enabled')) {
            $this->error('Repair is disabled. Review a dry run, then set STORAGE_RECONCILIATION_REPAIR_ENABLED=true.');

            return self::FAILURE;
        }

        $counts = [
            'missing_objects' => 0,
            'unreferenced_objects' => 0,
            'stale_quarantine_objects' => 0,
            'orphaned_ai_results' => 0,
            'ai_identity_conflicts' => 0,
            'ai_checksum_conflicts' => 0,
            'ai_status_mismatches' => 0,
            'check_errors' => 0,
            'repaired' => 0,
        ];

        $references = $this->inspectMetadata($counts, $repair);
        $this->inspectPrivateObjects($references, $counts, $repair);
        $this->inspectQuarantine($counts, $repair);
        $this->inspectMongo($aiReconciliation, $counts, $repair);

        $this->table(['Check', 'Count'], collect($counts)->map(fn (int $count, string $key): array => [$key, $count])->values()->all());

        $issues = $counts['missing_objects']
            + $counts['unreferenced_objects']
            + $counts['stale_quarantine_objects']
            + $counts['orphaned_ai_results']
            + $counts['ai_identity_conflicts']
            + $counts['ai_checksum_conflicts']
            + $counts['ai_status_mismatches']
            + $counts['check_errors'];

        if ($issues === 0) {
            $this->info('Storage metadata and objects are consistent.');

            return self::SUCCESS;
        }

        $repair ? $this->warn('Storage inconsistencies were repaired where safe.') : $this->warn('Storage inconsistencies found; no changes were made.');

        return $repair && $counts['repaired'] >= $issues ? self::SUCCESS : self::FAILURE;
    }

    /** @param array<string, int> $counts @return array<string, true> */
    private function inspectMetadata(array &$counts, bool $repair): array
    {
        $references = [];

        ResearchFile::withTrashed()->orderBy('id')->chunkById(250, function ($files) use (&$counts, &$references, $repair): void {
            foreach ($files as $file) {
                $key = $this->objectKey($file->disk, $file->path);

                if ($file->status !== 'deleted') {
                    $references[$key] = true;
                }

                if ($file->status === 'deleted') {
                    continue;
                }

                try {
                    $exists = Storage::disk($file->disk)->exists($file->path);
                } catch (Throwable) {
                    $exists = false;
                }

                if ($exists) {
                    continue;
                }

                $counts['missing_objects']++;

                if ($repair) {
                    $metadata = is_array($file->metadata) ? $file->metadata : [];
                    $metadata['storage_reconciliation'] = [
                        'status' => 'missing',
                        'checked_at' => now()->toISOString(),
                    ];
                    $file->forceFill(['status' => 'missing', 'metadata' => $metadata])->save();
                    $counts['repaired']++;
                }
            }
        });

        return $references;
    }

    /** @param array<string, true> $references @param array<string, int> $counts */
    private function inspectPrivateObjects(array $references, array &$counts, bool $repair): void
    {
        $diskName = (string) config('rikms.uploads.storage_disk', 'private_uploads');

        try {
            $sharesQuarantine = $this->storageNamespace($diskName) === $this->storageNamespace(
                (string) config('rikms.uploads.quarantine_disk', 'upload_quarantine'),
            );

            foreach (Storage::disk($diskName)->allFiles('research') as $path) {
                if ($sharesQuarantine && str_starts_with($path, 'research/quarantine/')) {
                    continue;
                }

                if (isset($references[$this->objectKey($diskName, $path)])) {
                    continue;
                }

                $counts['unreferenced_objects']++;

                if ($repair && Storage::disk($diskName)->delete($path)) {
                    $counts['repaired']++;
                }
            }
        } catch (Throwable $exception) {
            $counts['check_errors']++;
            $this->warn('Private storage could not be enumerated: '.$exception->getMessage());
        }
    }

    private function objectKey(string $disk, string $path): string
    {
        $namespace = $this->storageNamespace($disk);

        if (DIRECTORY_SEPARATOR === '\\' && str_starts_with($namespace, 'local:')) {
            $path = mb_strtolower(str_replace('\\', '/', $path));
        }

        return $namespace.'|'.$path;
    }

    private function storageNamespace(string $disk): string
    {
        if (isset($this->storageNamespaces[$disk])) {
            return $this->storageNamespaces[$disk];
        }

        $namespace = 'disk:'.$disk;

        try {
            $filesystem = Storage::disk($disk);
            $root = $filesystem->getAdapter() instanceof LocalFilesystemAdapter
                ? realpath($filesystem->path(''))
                : false;

            if ($root !== false) {
                $namespace = 'local:'.(DIRECTORY_SEPARATOR === '\\' ? mb_strtolower($root) : $root);
            }
        } catch (Throwable) {
            // Invalid disks are reported by the object checks.
        }

        return $this->storageNamespaces[$disk] = $namespace;
    }

    /** @param array<string, int> $counts */
    private function inspectQuarantine(array &$counts, bool $repair): void
    {
        $diskName = (string) config('rikms.uploads.quarantine_disk', 'upload_quarantine');
        $hours = max(1, (int) $this->option('quarantine-hours'));
        $cutoff = now()->subHours($hours)->timestamp;

        try {
            foreach (Storage::disk($diskName)->allFiles('research/quarantine') as $path) {
                if (Storage::disk($diskName)->lastModified($path) > $cutoff) {
                    continue;
                }

                $counts['stale_quarantine_objects']++;

                if ($repair && Storage::disk($diskName)->delete($path)) {
                    $counts['repaired']++;
                }
            }
        } catch (Throwable $exception) {
            $counts['check_errors']++;
            $this->warn('Quarantine storage could not be enumerated: '.$exception->getMessage());
        }
    }

    /** @param array<string, int> $counts */
    private function inspectMongo(AiStatusReconciliationService $reconciler, array &$counts, bool $repair): void
    {
        if (! filled(config('database.connections.mongodb.dsn'))) {
            return;
        }

        try {
            foreach ($this->mongoPipelines() as $model => $pipeline) {
                $model::query()->orderBy('_id')->chunk(250, function ($results) use ($reconciler, &$counts, $repair, $pipeline): void {
                    foreach ($results as $result) {
                        [$check, $repaired] = $reconciler->reconcile($result, $pipeline, $repair);

                        if ($check === null) {
                            continue;
                        }

                        $counts[$check]++;
                        if ($repaired) {
                            $counts['repaired']++;
                        }
                    }
                });
            }
        } catch (Throwable $exception) {
            $counts['check_errors']++;
            $this->warn('MongoDB AI results could not be reconciled: '.$exception->getMessage());
        }
    }

    /** @return array<class-string, string> */
    private function mongoPipelines(): array
    {
        return [
            PdfParsingResult::class => 'pdf_parsing',
            AiMetadata::class => 'ai_metadata',
            SdgClassification::class => 'sdg_classification',
        ];
    }
}
