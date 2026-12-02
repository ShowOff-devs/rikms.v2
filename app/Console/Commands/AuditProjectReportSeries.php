<?php

namespace App\Console\Commands;

use App\Models\Project;
use App\Models\ProjectReportSeries;
use App\Models\Research;
use App\Services\Reports\DocumentTypeResolver;
use App\Support\DocumentTypes;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class AuditProjectReportSeries extends Command
{
    protected $signature = 'rikms:project-series-audit {--json : Emit machine-readable JSON}';

    protected $description = 'Dry-run project and report-series migration readiness without modifying records';

    public function handle(DocumentTypeResolver $resolver): int
    {
        $hasProjectSchema = Schema::hasTable('projects')
            && Schema::hasTable('project_report_series')
            && Schema::hasColumn('research', 'project_report_series_id');
        $summary = [
            'total_research_records' => 0,
            'explicitly_classified' => 0,
            'legacy_classified' => 0,
            'classification_conflicts' => 0,
            'par_records' => 0,
            'terminal_report_records' => 0,
            'reporting_year_distribution' => [],
            'reporting_period_distribution' => [],
            'revision_chains' => [
                'root_records_with_revisions' => 0,
                'revision_records' => 0,
                'consistent_series_identity' => 0,
                'missing_series_on_revision' => 0,
                'conflicting_series_identity' => 0,
            ],
            'project_schema_installed' => $hasProjectSchema,
            'projects' => $hasProjectSchema ? Project::query()->count() : 0,
            'report_series' => $hasProjectSchema ? ProjectReportSeries::query()->count() : 0,
            'potential_duplicate_series' => $hasProjectSchema ? $this->potentialDuplicateSeries() : [],
            'missing_project_identifiers' => 0,
            'agency_mismatches' => 0,
            'eligible_for_deterministic_association' => [],
            'requires_manual_review' => [],
        ];

        $relations = [
            'files' => fn ($query) => $query->where('status', 'active')->whereNull('archived_at'),
            'reportDetail',
            'revisionParent',
        ];

        if ($hasProjectSchema) {
            $relations[] = 'projectReportSeries.project';
        }

        Research::query()
            ->with($relations)
            ->withCount('revisions')
            ->orderBy('id')
            ->chunkById(200, function ($records) use ($resolver, &$summary): void {
                foreach ($records as $research) {
                    $inspection = $resolver->inspect($research);
                    $summary['total_research_records']++;

                    if ($inspection['source'] === 'explicit') {
                        $summary['explicitly_classified']++;
                    } elseif ($inspection['source'] === 'legacy') {
                        $summary['legacy_classified']++;
                    }

                    if ($inspection['ambiguous']) {
                        $summary['classification_conflicts']++;
                        $summary['requires_manual_review'][] = $research->id;
                    }

                    $documentType = $inspection['document_type'];
                    $isReport = in_array($documentType, DocumentTypes::REPORTS, true);

                    if ($documentType === DocumentTypes::PROJECT_ACCOMPLISHMENT) {
                        $summary['par_records']++;
                    } elseif ($documentType === DocumentTypes::TERMINAL_REPORT) {
                        $summary['terminal_report_records']++;
                    }

                    if ($isReport) {
                        $year = $research->publication_year === null ? 'not-reported' : (string) $research->publication_year;
                        $period = $research->reportDetail?->reporting_period ?? 'not-reported';
                        $summary['reporting_year_distribution'][$year] = ($summary['reporting_year_distribution'][$year] ?? 0) + 1;
                        $summary['reporting_period_distribution'][$period] = ($summary['reporting_period_distribution'][$period] ?? 0) + 1;

                        if ($research->project_report_series_id === null) {
                            $summary['missing_project_identifiers']++;

                            if ($research->revisionParent?->project_report_series_id !== null) {
                                $summary['eligible_for_deterministic_association'][] = $research->id;
                            } else {
                                $summary['requires_manual_review'][] = $research->id;
                            }
                        }
                    }

                    if ($research->projectReportSeries !== null
                        && (int) $research->agency_id !== (int) $research->projectReportSeries->project?->agency_id) {
                        $summary['agency_mismatches']++;
                        $summary['requires_manual_review'][] = $research->id;
                    }

                    if ((int) $research->revisions_count > 0) {
                        $summary['revision_chains']['root_records_with_revisions']++;
                    }

                    if ($research->revision_parent_id !== null) {
                        $summary['revision_chains']['revision_records']++;
                        $parentSeriesId = $research->revisionParent?->project_report_series_id;

                        if ($parentSeriesId === null || $research->project_report_series_id === null) {
                            $summary['revision_chains']['missing_series_on_revision']++;
                        } elseif ((int) $parentSeriesId === (int) $research->project_report_series_id) {
                            $summary['revision_chains']['consistent_series_identity']++;
                        } else {
                            $summary['revision_chains']['conflicting_series_identity']++;
                            $summary['requires_manual_review'][] = $research->id;
                        }
                    }
                }
            });

        ksort($summary['reporting_year_distribution']);
        ksort($summary['reporting_period_distribution']);
        $summary['eligible_for_deterministic_association'] = array_values(array_unique($summary['eligible_for_deterministic_association']));
        $summary['requires_manual_review'] = array_values(array_unique($summary['requires_manual_review']));

        if ($this->option('json')) {
            $this->line((string) json_encode($summary, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

            return self::SUCCESS;
        }

        $this->table(['Metric', 'Value'], [
            ['Research records', $summary['total_research_records']],
            ['Explicitly classified', $summary['explicitly_classified']],
            ['Legacy classified', $summary['legacy_classified']],
            ['PAR records', $summary['par_records']],
            ['Terminal Reports', $summary['terminal_report_records']],
            ['Classification conflicts', $summary['classification_conflicts']],
            ['Missing project identifiers', $summary['missing_project_identifiers']],
            ['Agency mismatches', $summary['agency_mismatches']],
        ]);
        $this->line('Manual review IDs: '.($summary['requires_manual_review'] === []
            ? 'none'
            : implode(', ', $summary['requires_manual_review'])));

        return self::SUCCESS;
    }

    /** @return list<array<string, int|string|null>> */
    private function potentialDuplicateSeries(): array
    {
        return DB::table('project_report_series')
            ->select([
                'project_id',
                'document_type',
                'reporting_year',
                'reporting_period',
                DB::raw('COUNT(*) AS series_count'),
            ])
            ->groupBy('project_id', 'document_type', 'reporting_year', 'reporting_period')
            ->havingRaw('COUNT(*) > 1')
            ->orderBy('project_id')
            ->get()
            ->map(fn ($row): array => [
                'project_id' => (int) $row->project_id,
                'document_type' => $row->document_type,
                'reporting_year' => $row->reporting_year === null ? null : (int) $row->reporting_year,
                'reporting_period' => $row->reporting_period,
                'series_count' => (int) $row->series_count,
            ])
            ->all();
    }
}
