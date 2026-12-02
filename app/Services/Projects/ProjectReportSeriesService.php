<?php

namespace App\Services\Projects;

use App\Models\Agency;
use App\Models\Project;
use App\Models\ProjectReportSeries;
use App\Models\Research;
use App\Services\Reports\DocumentTypeResolver;
use App\Support\DocumentTypes;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class ProjectReportSeriesService
{
    public function __construct(private readonly DocumentTypeResolver $documentTypeResolver) {}

    /** @param array<string, mixed> $attributes */
    public function createProject(Agency $agency, array $attributes): Project
    {
        $validated = Validator::make($attributes, [
            'project_code' => ['nullable', 'string', 'max:120'],
            'title' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:50000'],
            'start_date' => ['nullable', 'date'],
            'end_date' => ['nullable', 'date', 'after_or_equal:start_date'],
        ])->validate();

        return DB::transaction(function () use ($agency, $validated): Project {
            $lockedAgency = Agency::query()->whereKey($agency->id)->lockForUpdate()->firstOrFail();

            return $lockedAgency->projects()->create($validated);
        });
    }

    /** @param array<string, mixed> $attributes */
    public function createSeries(Project $project, int $authoritativeAgencyId, array $attributes): ProjectReportSeries
    {
        return DB::transaction(function () use ($project, $authoritativeAgencyId, $attributes): ProjectReportSeries {
            $lockedProject = Project::query()->whereKey($project->id)->lockForUpdate()->firstOrFail();
            $this->assertAgencyOwnership($lockedProject, $authoritativeAgencyId);
            $validated = $this->validateSeriesAttributes($lockedProject, $attributes);

            return $lockedProject->reportSeries()->create($validated);
        });
    }

    public function associateResearch(
        Research $research,
        ProjectReportSeries $series,
        int $authoritativeAgencyId,
    ): Research {
        return DB::transaction(function () use ($research, $series, $authoritativeAgencyId): Research {
            $projectId = ProjectReportSeries::query()->whereKey($series->id)->value('project_id');

            if ($projectId === null) {
                throw ValidationException::withMessages([
                    'project_report_series_id' => ['The selected report series does not exist.'],
                ]);
            }

            $project = Project::query()->whereKey($projectId)->lockForUpdate()->firstOrFail();
            $lockedSeries = ProjectReportSeries::query()
                ->whereKey($series->id)
                ->where('project_id', $project->id)
                ->lockForUpdate()
                ->firstOrFail();
            $lockedResearch = Research::query()->whereKey($research->id)->lockForUpdate()->firstOrFail();

            $this->assertAgencyOwnership($project, $authoritativeAgencyId);

            if ((int) $lockedResearch->agency_id !== $authoritativeAgencyId) {
                throw ValidationException::withMessages([
                    'project_report_series_id' => ['The report and project must belong to the same agency.'],
                ]);
            }

            if ($this->documentTypeResolver->resolve($lockedResearch) !== $lockedSeries->document_type) {
                throw ValidationException::withMessages([
                    'project_report_series_id' => ['The report type does not match the selected report series.'],
                ]);
            }

            if ($lockedResearch->project_report_series_id !== null
                && (int) $lockedResearch->project_report_series_id !== (int) $lockedSeries->id) {
                throw ValidationException::withMessages([
                    'project_report_series_id' => ['A report cannot change its logical report-series identity.'],
                ]);
            }

            $this->assertRevisionChainIdentity($lockedResearch, $lockedSeries);
            $this->assertResearchPeriodMatchesSeries($lockedResearch, $lockedSeries);

            $lockedResearch->forceFill(['project_report_series_id' => $lockedSeries->id])->save();

            return $lockedResearch->refresh();
        });
    }

    public function assertResearchConsistency(Research $research): void
    {
        if ($research->project_report_series_id === null) {
            return;
        }

        $series = ProjectReportSeries::query()
            ->with('project')
            ->whereKey($research->project_report_series_id)
            ->first();

        if (! $series || ! $series->project) {
            throw ValidationException::withMessages([
                'project_report_series_id' => ['The report-series identity is no longer available.'],
            ]);
        }

        if ((int) $research->agency_id !== (int) $series->project->agency_id) {
            throw ValidationException::withMessages([
                'project_report_series_id' => ['The report and project must belong to the same agency.'],
            ]);
        }

        if ($this->documentTypeResolver->resolve($research) !== $series->document_type) {
            throw ValidationException::withMessages([
                'project_report_series_id' => ['The report type does not match its report series.'],
            ]);
        }

        $this->assertRevisionChainIdentity($research, $series);
        $this->assertResearchPeriodMatchesSeries($research, $series);
    }

    private function assertAgencyOwnership(Project $project, int $authoritativeAgencyId): void
    {
        if ((int) $project->agency_id !== $authoritativeAgencyId) {
            throw ValidationException::withMessages([
                'project_id' => ['The selected project does not belong to your agency.'],
            ]);
        }
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @return array<string, mixed>
     */
    private function validateSeriesAttributes(Project $project, array $attributes): array
    {
        $validated = Validator::make($attributes, [
            'document_type' => ['required', Rule::in(DocumentTypes::REPORTS)],
            'reporting_year' => ['nullable', 'integer', 'between:1900,'.((int) now()->addYear()->format('Y'))],
            'reporting_period' => ['required', Rule::in(['Q1', 'Q2', 'Q3', 'Q4', 'Annual', 'Final'])],
            'period_start_date' => ['nullable', 'date'],
            'period_end_date' => ['nullable', 'date', 'after_or_equal:period_start_date'],
        ])->after(function ($validator) use ($attributes, $project): void {
            $documentType = $attributes['document_type'] ?? null;
            $period = $attributes['reporting_period'] ?? null;

            if ($documentType === DocumentTypes::PROJECT_ACCOMPLISHMENT) {
                if (! in_array($period, ['Q1', 'Q2', 'Q3', 'Q4', 'Annual'], true)) {
                    $validator->errors()->add('reporting_period', 'PAR reporting period must be Q1, Q2, Q3, Q4, or Annual.');
                }

                if (! isset($attributes['reporting_year'])) {
                    $validator->errors()->add('reporting_year', 'Reporting year is required for a PAR series.');
                }
            }

            if ($documentType === DocumentTypes::TERMINAL_REPORT && $period !== 'Final') {
                $validator->errors()->add('reporting_period', 'Terminal Report series must use the Final reporting period.');
            }

            $start = isset($attributes['period_start_date']) ? strtotime((string) $attributes['period_start_date']) : false;
            $end = isset($attributes['period_end_date']) ? strtotime((string) $attributes['period_end_date']) : false;

            if ($start !== false && $project->start_date !== null && $start < $project->start_date->startOfDay()->timestamp) {
                $validator->errors()->add('period_start_date', 'Reporting period cannot begin before the project start date.');
            }

            if ($end !== false && $project->end_date !== null && $end > $project->end_date->endOfDay()->timestamp) {
                $validator->errors()->add('period_end_date', 'Reporting period cannot end after the project end date.');
            }
        })->validate();

        return $validated;
    }

    private function assertRevisionChainIdentity(Research $research, ProjectReportSeries $series): void
    {
        if ($research->revision_parent_id !== null) {
            $parentSeriesId = Research::query()
                ->whereKey($research->revision_parent_id)
                ->value('project_report_series_id');

            if ((int) $parentSeriesId !== (int) $series->id) {
                throw ValidationException::withMessages([
                    'project_report_series_id' => ['A revision must retain its parent report-series identity.'],
                ]);
            }
        }

        $hasDifferentRevision = Research::query()
            ->where('revision_parent_id', $research->id)
            ->where(function ($query) use ($series): void {
                $query
                    ->whereNull('project_report_series_id')
                    ->orWhere('project_report_series_id', '!=', $series->id);
            })
            ->exists();

        if ($hasDifferentRevision) {
            throw ValidationException::withMessages([
                'project_report_series_id' => ['Existing revisions must be reconciled before assigning a report series.'],
            ]);
        }
    }

    private function assertResearchPeriodMatchesSeries(Research $research, ProjectReportSeries $series): void
    {
        $research->loadMissing('reportDetail');

        if ($research->publication_year !== null
            && $series->reporting_year !== null
            && (int) $research->publication_year !== (int) $series->reporting_year) {
            throw ValidationException::withMessages([
                'project_report_series_id' => ['The report year does not match the selected report series.'],
            ]);
        }

        if ($research->reportDetail?->reporting_period !== null
            && $research->reportDetail->reporting_period !== $series->reporting_period) {
            throw ValidationException::withMessages([
                'project_report_series_id' => ['The reporting period does not match the selected report series.'],
            ]);
        }
    }
}
