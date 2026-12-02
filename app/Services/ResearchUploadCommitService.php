<?php

namespace App\Services;

use App\Exceptions\AuthoritativeMainPdfException;
use App\Exceptions\UploadConstraintException;
use App\Models\Agency;
use App\Models\Research;
use App\Models\ResearchFile;
use App\Models\ResearchReportHighlight;
use App\Models\User;
use App\Services\Reports\ResearchFileTypePolicy;
use App\Support\DocumentTypes;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class ResearchUploadCommitService
{
    public function __construct(
        private readonly UploadQuotaService $quota,
        private readonly UploadAuditWriter $auditWriter,
        private readonly ResearchFileTypePolicy $fileTypePolicy,
        private readonly AuthoritativeMainPdfSelector $mainPdf,
    ) {}

    /** @param array<string, mixed> $attributes */
    public function commitMain(Request $request, int $researchId, array $attributes): ResearchFile
    {
        return DB::transaction(function () use ($request, $researchId, $attributes): ResearchFile {
            [$research, $user] = $this->lockScope($request, $researchId, 'uploadFile');
            $checksum = (string) ($attributes['checksum'] ?? '');
            $expectedFileType = $this->fileTypePolicy->mainFileType($research);

            if ($expectedFileType === null) {
                throw new UploadConstraintException('This record has ambiguous document classification and cannot accept a main PDF.');
            }

            if (($attributes['file_type'] ?? null) !== $expectedFileType) {
                throw new UploadConstraintException('The file type does not match this record.');
            }

            $version = $this->lockPARFileVersion($request, $research);
            if ($this->activeFiles($research)->where('checksum', $checksum)->exists()) {
                throw new UploadConstraintException('This PDF has already been uploaded for this research record.');
            }

            if (in_array($expectedFileType, ResearchFileTypePolicy::REPORT_MAIN_FILE_TYPES, true)
                && $this->activeFiles($research)
                    ->whereNull('report_highlight_id')
                    ->whereIn('file_type', ResearchFileTypePolicy::REPORT_MAIN_FILE_TYPES)
                    ->exists()
            ) {
                throw new UploadConstraintException(
                    'An active main PDF already exists. Remove it before uploading a replacement.',
                    'file',
                    409,
                );
            }

            $this->assertQuota((int) $research->agency_id, (int) ($attributes['size_bytes'] ?? 0));

            if ($version !== null) {
                $attributes['metadata']['par_initial_upload'] = ['operation_id' => $request->input('upload_operation_id')];
                $this->advancePARFileVersion($research, $version);
            }

            return $this->createFile($request, $research, $user, $attributes, 'research_file.uploaded')
                ->setRelation('research', $research);
        });
    }

    public function replacementTarget(Research $research, int $version, int $fileId, bool $lock = false): ResearchFile
    {
        $detail = $research->reportDetail();
        $current = ($lock ? $detail->lockForUpdate() : $detail)->first();
        if ($research->superseded_by_id !== null
            || $this->fileTypePolicy->mainFileType($research) !== DocumentTypes::PROJECT_ACCOMPLISHMENT
            || (int) ($current?->draft_version ?? 0) !== $version) {
            throw $this->replacementConflict();
        }

        try {
            $old = $this->mainPdf->select($research, (int) $research->agency_id, $lock);
        } catch (AuthoritativeMainPdfException) {
            throw $this->replacementConflict();
        }

        if ((int) $old->id !== $fileId || $this->activeFiles($research)
            ->whereNull('report_highlight_id')
            ->whereIn('file_type', ResearchFileTypePolicy::REPORT_MAIN_FILE_TYPES)
            ->whereKeyNot($old->id)->exists()) {
            throw $this->replacementConflict();
        }

        return $old;
    }

    /** @param array<string, mixed> $attributes */
    public function replacePARMain(Request $request, int $researchId, array $attributes, int $version, int $oldId, string $operation): ResearchFile
    {
        return DB::transaction(function () use ($request, $researchId, $attributes, $version, $oldId, $operation): ResearchFile {
            [$research, $user] = $this->lockScope($request, $researchId, 'updateAgencyDraft');
            $old = $this->replacementTarget($research, $version, $oldId, true);
            if ($this->activeFiles($research)->where('checksum', $attributes['checksum'])->exists()) {
                throw new UploadConstraintException('This PDF has already been uploaded for this research record.');
            }

            $this->assertQuota((int) $research->agency_id, (int) $attributes['size_bytes']);
            $oldValues = $old->only(['id', 'original_name', 'size_bytes', 'checksum', 'status']);
            $metadata = $old->metadata ?? [];
            if (is_array(data_get($metadata, 'ai_processing.run'))) {
                data_set($metadata, 'ai_processing.run.status', 'stale');
                data_set($metadata, 'ai_processing.run.updated_at', now()->toISOString());
            }
            $old->update(['status' => 'superseded', 'metadata' => $metadata]);
            $detail = $research->reportDetail()->updateOrCreate([], ['draft_version' => $version + 1]);
            $research->touch();
            $research->setRelation('reportDetail', $detail);
            $attributes = array_replace($attributes, [
                'file_type' => DocumentTypes::PROJECT_ACCOMPLISHMENT,
                'visibility' => 'private',
                'access_level' => 'restricted',
                'report_highlight_id' => null,
                'status' => 'active',
            ]);
            $attributes['metadata']['par_replacement'] = ['previous_file_id' => $old->id, 'operation_id' => $operation];
            $file = $this->createFile($request, $research, $user, $attributes, 'research_file.main_pdf_replaced', $oldValues, [
                'previous_file_id' => $old->id,
                'draft_version_before' => $version,
                'draft_version_after' => $version + 1,
            ]);

            return $file->setRelation('research', $research);
        });
    }

    private function replacementConflict(): UploadConstraintException
    {
        return new UploadConstraintException('The report or its active PDF changed. Review the current report before replacing the PDF.', 'file', 409);
    }

    /** @param array<string, mixed> $attributes */
    public function commitSupporting(
        Request $request,
        int $researchId,
        int $highlightId,
        int $maximumFiles,
        array $attributes,
    ): ResearchFile {
        return DB::transaction(function () use ($request, $researchId, $highlightId, $maximumFiles, $attributes): ResearchFile {
            [$research, $user] = $this->lockScope($request, $researchId, 'updateAgencyDraft');
            $version = $this->lockPARFileVersion($request, $research);
            $highlight = ResearchReportHighlight::query()
                ->whereKey($highlightId)
                ->where('research_id', $research->id)
                ->lockForUpdate()
                ->first();

            if (! $highlight) {
                throw new UploadConstraintException('The highlight does not belong to this report.', 'file', 404);
            }

            $activeFiles = $this->activeFiles($research)
                ->where('report_highlight_id', $highlight->id);

            if ((clone $activeFiles)->count() >= $maximumFiles) {
                throw new UploadConstraintException(
                    "A highlight may have at most {$maximumFiles} supporting files.",
                );
            }

            if ((clone $activeFiles)->where('checksum', (string) ($attributes['checksum'] ?? ''))->exists()) {
                throw new UploadConstraintException('This supporting file has already been uploaded.');
            }

            $this->assertQuota((int) $research->agency_id, (int) ($attributes['size_bytes'] ?? 0));
            if ($version !== null) {
                $this->advancePARFileVersion($research, $version);
            }

            $file = $this->createFile(
                $request,
                $research,
                $user,
                array_merge($attributes, ['report_highlight_id' => $highlight->id]),
                'report_highlight_file.uploaded',
            );

            return $version === null ? $file : $file->setRelation('research', $research);
        });
    }

    /** Caller holds the research row lock. */
    public function lockPARFileVersion(Request $request, Research $research): ?int
    {
        if ($this->fileTypePolicy->mainFileType($research) !== DocumentTypes::PROJECT_ACCOMPLISHMENT) {
            return null;
        }

        $version = (int) ($research->reportDetail()->lockForUpdate()->first()?->draft_version ?? 0);
        $expected = $request->input('expected_draft_version');
        if ($expected === null) {
            throw new UploadConstraintException('Reload this PAR before changing its files.', 'expected_draft_version');
        }
        if ((int) $expected !== $version) {
            throw new UploadConstraintException('The PAR draft changed. Reload it before changing its files.', 'expected_draft_version', 409);
        }

        return $version;
    }

    public function advancePARFileVersion(Research $research, int $version): void
    {
        $detail = $research->reportDetail()->updateOrCreate([], ['draft_version' => $version + 1]);
        $research->touch();
        $research->setRelation('reportDetail', $detail);
    }

    /** @return array{Research, User} */
    private function lockScope(Request $request, int $researchId, string $ability): array
    {
        $user = $request->user();

        if (! $user instanceof User || $user->agency_id === null || ! $user->isActive()) {
            throw new AuthorizationException;
        }

        Agency::query()->whereKey($user->agency_id)->lockForUpdate()->firstOrFail();

        $research = Research::query()
            ->whereKey($researchId)
            ->where('agency_id', $user->agency_id)
            ->lockForUpdate()
            ->first();

        $currentUser = $ability === 'updateAgencyDraft' ? $user->fresh() : $user;

        if (! $research || ! $currentUser || ! $currentUser->can($ability, $research)) {
            throw new AuthorizationException;
        }

        return [$research, $user];
    }

    private function activeFiles(Research $research)
    {
        return ResearchFile::query()
            ->where('research_id', $research->id)
            ->where('agency_id', $research->agency_id)
            ->where('status', 'active')
            ->whereNull('archived_at');
    }

    private function assertQuota(int $agencyId, int $additionalBytes): void
    {
        if (! $this->quota->canStore($agencyId, $additionalBytes)) {
            throw new UploadConstraintException($this->quota->message());
        }
    }

    /** @param array<string, mixed> $attributes */
    private function createFile(
        Request $request,
        Research $research,
        User $user,
        array $attributes,
        string $auditEvent,
        ?array $oldValues = null,
        ?array $auditMetadata = null,
    ): ResearchFile {
        AgencyUploadPermit::assertCurrent($request);

        $file = ResearchFile::create(array_merge($attributes, [
            'research_id' => $research->id,
            'agency_id' => $research->agency_id,
            'uploaded_by' => $user->id,
        ]));

        $this->auditWriter->record($request, $auditEvent, $file, $oldValues, $file->only([
            'id',
            'research_id',
            'report_highlight_id',
            'agency_id',
            'uploaded_by',
            'original_name',
            'mime_type',
            'size_bytes',
            'checksum',
            'status',
        ]), $auditMetadata);

        return $file;
    }
}
