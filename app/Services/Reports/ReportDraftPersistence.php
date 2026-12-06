<?php

namespace App\Services\Reports;

use App\Models\Research;
use App\Models\ResearchReportHighlight;
use Illuminate\Validation\ValidationException;

class ReportDraftPersistence
{
    public function __construct(private readonly PerformanceCalculationService $performanceCalculation) {}

    /** @param array<string, mixed> $validated */
    public function persist(Research $research, array $validated, ?int $actorId = null, bool $versionDetails = true): void
    {
        if (array_key_exists('report_details', $validated) && is_array($validated['report_details'])) {
            $detailPayload = collect($validated['report_details'])
                ->only([
                    'reporting_period',
                    'period_start_date',
                    'period_end_date',
                    'project_start_date',
                    'project_end_date',
                    'allotted_budget',
                    'released_amount',
                    'obligated_amount',
                    'utilized_amount',
                    'physical_accomplishment_percent',
                    'financial_as_of_date',
                    'period_allotted_budget',
                    'period_released_amount',
                    'period_obligated_amount',
                    'period_utilized_amount',
                    'pap_categories',
                    'pap_description',
                    'beneficiary_sectors',
                    'performance_remarks',
                    'last_wizard_step',
                ])
                ->all();

            if ($detailPayload !== []) {
                if ($versionDetails) {
                    $detailPayload['draft_version'] = (int) ($research->reportDetail?->draft_version ?? 0) + 1;
                }
                $research->reportDetail()->updateOrCreate([], $detailPayload);
            }
        }

        if (array_key_exists('performance_items', $validated) && is_array($validated['performance_items'])) {
            $retainedIds = [];

            foreach (array_values($validated['performance_items']) as $index => $item) {
                if (! is_array($item) || $this->isBlankPerformanceItem($item)) {
                    continue;
                }

                $canonical = $this->performanceCalculation->canonicalize($item);
                $payload = collect($canonical)
                    ->only([
                        'project_name',
                        'target_value',
                        'actual_value',
                        'target_numeric_value',
                        'actual_numeric_value',
                        'cumulative_target_value',
                        'cumulative_actual_value',
                        'physical_variance',
                        'variance_explanation',
                        'unit',
                        'accomplishment_percentage',
                        'project_status',
                        'remarks',
                    ])
                    ->all();
                $payload['sort_order'] = (int) ($item['sort_order'] ?? $index);
                $itemId = $item['id'] ?? null;

                if ($itemId !== null) {
                    $record = $research->performanceItems()->whereKey($itemId)->first();

                    if (! $record) {
                        throw ValidationException::withMessages([
                            'performance_items' => ['A performance item does not belong to this report.'],
                        ]);
                    }

                    $record->update($payload);
                } else {
                    $record = $research->performanceItems()->create($payload);
                }

                $retainedIds[] = (int) $record->id;
            }

            $research->performanceItems()
                ->when($retainedIds !== [], fn ($query) => $query->whereNotIn('id', $retainedIds))
                ->delete();
        }

        if (array_key_exists('report_highlights', $validated) && is_array($validated['report_highlights'])) {
            $retainedIds = [];

            foreach (array_values($validated['report_highlights']) as $index => $highlight) {
                if (! is_array($highlight) || $this->isBlankHighlight($highlight)) {
                    continue;
                }

                $payload = collect($highlight)->only([
                    'title',
                    'description',
                    'is_featured',
                    'sort_order',
                ])->all();
                $payload['sort_order'] = (int) ($highlight['sort_order'] ?? $index);
                $highlightId = $highlight['id'] ?? null;

                if ($highlightId !== null) {
                    $record = $research->reportHighlights()->whereKey($highlightId)->first();

                    if (! $record) {
                        throw ValidationException::withMessages([
                            'report_highlights' => ['A highlight does not belong to this report.'],
                        ]);
                    }

                    $record->update($payload);
                } else {
                    $record = $research->reportHighlights()->create($payload);
                }

                $retainedIds[] = (int) $record->id;
            }

            $research->reportHighlights()
                ->when($retainedIds !== [], fn ($query) => $query->whereNotIn('id', $retainedIds))
                ->get()
                ->each(function (ResearchReportHighlight $highlight) use ($actorId): void {
                    $highlight->files()->update([
                        'status' => 'archived',
                        'archived_at' => now(),
                        'archived_by' => $actorId,
                        'archive_reason' => 'Highlight removed from report draft.',
                    ]);
                    $highlight->delete();
                });
        }
    }

    /** @param array<string, mixed> $item */
    private function isBlankPerformanceItem(array $item): bool
    {
        foreach ([
            'project_name',
            'target_value',
            'actual_value',
            'target_numeric_value',
            'actual_numeric_value',
            'cumulative_target_value',
            'cumulative_actual_value',
            'physical_variance',
            'variance_explanation',
            'unit',
            'accomplishment_percentage',
            'remarks',
        ] as $key) {
            if (! array_key_exists($key, $item)) {
                continue;
            }

            $value = $item[$key];

            if ($value !== null && (! is_string($value) || trim($value) !== '')) {
                return false;
            }
        }

        return true;
    }

    /** @param array<string, mixed> $highlight */
    private function isBlankHighlight(array $highlight): bool
    {
        return collect(['title', 'description'])->every(function (string $key) use ($highlight): bool {
            $value = $highlight[$key] ?? null;

            return $value === null || (is_string($value) && trim($value) === '');
        });
    }
}
