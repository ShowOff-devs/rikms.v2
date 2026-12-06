<?php

namespace App\Services\Reports;

use App\Models\Research;
use App\Support\DocumentTypes;
use Illuminate\Database\Eloquent\Builder;

class DocumentTypeResolver
{
    /**
     * Filter against the same explicit and legacy evidence used by inspect().
     */
    public function constrain(Builder $query, ?string $type, ?callable $legacyStudy = null, ?int $fileAgencyId = null): void
    {
        $terminal = DocumentTypes::TERMINAL_REPORT;
        $par = DocumentTypes::PROJECT_ACCOMPLISHMENT;
        $mysql = $query->getConnection()->getDriverName() === 'mysql';
        $explicit = $mysql ? 'BINARY research.document_type' : 'research.document_type';
        $fileType = $mysql ? 'BINARY research_files.file_type' : 'research_files.file_type';
        $category = $mysql ? "BINARY LOWER(COALESCE(research.category, ''))" : "LOWER(COALESCE(research.category, ''))";

        $evidence = function (Builder $legacy, string $report, bool $present) use ($category, $fileType, $terminal, $fileAgencyId): void {
            $phrase = $report === $terminal ? '%terminal report%' : '%project accomplishment%';
            $files = fn (Builder $files) => $files->whereRaw("$fileType = ?", [$report])
                ->where('status', 'active')->whereNull('archived_at')
                ->when($fileAgencyId !== null, fn (Builder $files) => $files->where('agency_id', $fileAgencyId));
            if ($present) {
                $legacy->where(fn (Builder $match) => $match->whereRaw("$category LIKE ?", [$phrase])
                    ->orWhereHas('files', $files));
            } else {
                $legacy->whereRaw("$category NOT LIKE ?", [$phrase])
                    ->whereDoesntHave('files', $files);
            }
        };

        $query->where(function (Builder $matches) use ($type, $legacyStudy, $explicit, $evidence, $terminal, $par): void {
            if ($type === null) {
                $matches->whereRaw("$explicit NOT IN (?, ?, ?)", DocumentTypes::ALL);
            } else {
                $matches->whereRaw("$explicit = ?", [$type]);
            }

            $matches->orWhere(function (Builder $legacy) use ($type, $legacyStudy, $evidence, $terminal, $par): void {
                $legacy->whereNull('research.document_type');
                foreach ([$terminal, $par] as $report) {
                    $evidence($legacy, $report, $type === null || $type === $report);
                }
                if ($type === DocumentTypes::RESEARCH_STUDY && $legacyStudy !== null) {
                    $legacyStudy($legacy);
                }
            });
        });
    }

    public function resolve(Research $research): ?string
    {
        return $this->inspect($research)['document_type'];
    }

    /**
     * @return array{document_type: ?string, source: string, evidence: list<string>, ambiguous: bool}
     */
    public function inspect(Research $research): array
    {
        if ($research->document_type !== null) {
            $valid = in_array($research->document_type, DocumentTypes::ALL, true);

            return [
                'document_type' => $valid ? $research->document_type : null,
                'source' => $valid ? 'explicit' : 'invalid-explicit',
                'evidence' => $valid ? [$research->document_type] : [],
                'ambiguous' => ! $valid,
            ];
        }

        $evidence = $this->legacyEvidence($research);

        if (count($evidence) > 1) {
            return [
                'document_type' => null,
                'source' => 'ambiguous-legacy',
                'evidence' => $evidence,
                'ambiguous' => true,
            ];
        }

        if (count($evidence) === 1) {
            return [
                'document_type' => $evidence[0],
                'source' => 'legacy',
                'evidence' => $evidence,
                'ambiguous' => false,
            ];
        }

        return [
            'document_type' => DocumentTypes::RESEARCH_STUDY,
            'source' => 'legacy-default',
            'evidence' => [],
            'ambiguous' => false,
        ];
    }

    /** @return list<string> */
    private function legacyEvidence(Research $research): array
    {
        $evidence = [];
        $category = str((string) $research->category)->lower()->toString();

        if (str_contains($category, 'terminal report')) {
            $evidence[] = DocumentTypes::TERMINAL_REPORT;
        }

        if (str_contains($category, 'project accomplishment')) {
            $evidence[] = DocumentTypes::PROJECT_ACCOMPLISHMENT;
        }

        $fileTypes = $research->relationLoaded('documentTypeFiles')
            ? $research->documentTypeFiles->pluck('file_type')
            : ($research->relationLoaded('files')
            ? $research->files
                ->where('status', 'active')
                ->whereNull('archived_at')
                ->pluck('file_type')
            : $research->files()
                ->where('status', 'active')
                ->whereNull('archived_at')
                ->pluck('file_type'));

        return collect($evidence)
            ->merge($fileTypes->filter(fn (?string $type): bool => in_array($type, DocumentTypes::REPORTS, true)))
            ->unique()
            ->sort()
            ->values()
            ->all();
    }
}
