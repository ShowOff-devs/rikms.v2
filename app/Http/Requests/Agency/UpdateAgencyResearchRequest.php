<?php

namespace App\Http\Requests\Agency;

use App\Models\Research;
use App\Support\PublicMetadata;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class UpdateAgencyResearchRequest extends FormRequest
{
    private const LONG_TEXT_MAX = 50000;

    private const PERFORMANCE_ITEMS_MAX = 100;

    public function authorize(): bool
    {
        $research = $this->route('research');

        return $research instanceof Research
            && $this->user()?->can('updateAgencyDraft', $research) === true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'document_type' => ['prohibited'],
            'project_report_series_id' => ['prohibited'],
            'title' => ['sometimes', 'required', 'string', 'max:255'],
            'abstract' => ['sometimes', 'nullable', 'string', 'max:'.self::LONG_TEXT_MAX],
            'authors' => ['sometimes', 'nullable', 'array', 'max:25'],
            'authors.*' => ['string', 'max:255'],
            'keywords' => ['sometimes', 'nullable', 'array', 'max:25'],
            'keywords.*' => ['string', 'max:100'],
            'public_metadata_fields' => ['sometimes', 'nullable', 'array', 'max:14'],
            'public_metadata_fields.*' => ['string', Rule::in(PublicMetadata::acceptedKeys())],
            'public_metadata' => ['sometimes', 'nullable', 'array', 'max:14'],
            'public_metadata.*.key' => ['required_with:public_metadata', 'string', Rule::in(PublicMetadata::acceptedKeys())],
            'public_metadata.*.label' => ['required_with:public_metadata', 'string', 'max:120'],
            'public_metadata.*.value' => ['nullable', 'string', 'max:'.self::LONG_TEXT_MAX],
            'par_supplementary_metadata' => ['sometimes', 'array:methodology,review_of_related_literature,theoretical_framework,results_and_discussion'],
            'par_supplementary_metadata.*' => ['nullable', 'string', 'max:'.self::LONG_TEXT_MAX],
            'category' => ['sometimes', 'nullable', 'string', 'max:120'],
            'sdg_tags' => ['sometimes', 'nullable', 'array', 'max:17'],
            'sdg_tags.*' => ['string', 'max:50'],
            'sdgs' => ['sometimes', 'nullable', 'array', 'max:17'],
            'sdgs.*' => ['string', 'max:50'],
            'publication_year' => ['sometimes', 'nullable', 'integer', 'between:1900,'.((int) now()->addYear()->format('Y'))],
            'access_level' => ['sometimes', 'nullable', Rule::in(['public', 'restricted', 'private', 'embargoed', 'request_required'])],
            'embargo_until' => ['sometimes', 'nullable', 'date', 'after:today'],
            'external_url' => ['sometimes', 'nullable', 'url', 'max:255'],
            'research_owner_name' => ['sometimes', 'required', 'string', 'max:255'],
            'research_owner_email' => ['sometimes', 'required', 'email', 'max:255'],
            'notify_owner_access_requests' => ['sometimes', 'boolean'],
            'notify_owner_research_inquiries' => ['sometimes', 'boolean'],
            'send_owner_copy_to_admin' => ['sometimes', 'boolean'],
            'expected_updated_at' => ['sometimes', 'nullable', 'date'],
            'expected_draft_version' => ['sometimes', 'nullable', 'integer', 'min:0'],
            'expected_ai_file_id' => ['required_with:expected_ai_file_checksum,par_manual_metadata_reason', 'integer', 'min:1'],
            'par_manual_metadata_reason' => ['sometimes', 'required', 'string', 'max:1000'],
            'par_manual_metadata_verified' => ['exclude_without:par_manual_metadata_reason', 'accepted'],
            'expected_ai_file_checksum' => ['required_with:expected_ai_file_id', 'string', 'regex:/\A[a-f0-9]{64}\z/i'],
            'report_details' => ['sometimes', 'array'],
            'report_details.reporting_period' => ['nullable', Rule::in(['Q1', 'Q2', 'Q3', 'Q4', 'Annual', 'Final'])],
            'report_details.period_start_date' => ['nullable', 'date'],
            'report_details.period_end_date' => ['nullable', 'date', 'after_or_equal:report_details.period_start_date'],
            'report_details.project_start_date' => ['nullable', 'date'],
            'report_details.project_end_date' => ['nullable', 'date'],
            'report_details.allotted_budget' => ['nullable', 'numeric', 'min:0'],
            'report_details.released_amount' => ['nullable', 'numeric', 'min:0'],
            'report_details.obligated_amount' => ['nullable', 'numeric', 'min:0'],
            'report_details.utilized_amount' => ['nullable', 'numeric', 'min:0'],
            'report_details.physical_accomplishment_percent' => ['nullable', 'numeric', 'between:0,100'],
            'report_details.financial_as_of_date' => ['nullable', 'date'],
            'report_details.period_allotted_budget' => ['nullable', 'numeric', 'min:0'],
            'report_details.period_released_amount' => ['nullable', 'numeric', 'min:0'],
            'report_details.period_obligated_amount' => ['nullable', 'numeric', 'min:0'],
            'report_details.period_utilized_amount' => ['nullable', 'numeric', 'min:0'],
            'report_details.pap_categories' => ['nullable', 'array', 'max:20'],
            'report_details.pap_categories.*' => ['string', 'max:120'],
            'report_details.pap_description' => ['nullable', 'string', 'max:'.self::LONG_TEXT_MAX],
            'report_details.beneficiary_sectors' => ['nullable', 'array', 'max:5'],
            'report_details.beneficiary_sectors.*' => ['string', Rule::in(['government', 'academe', 'business', 'civil-society', 'media'])],
            'report_details.performance_remarks' => ['nullable', 'string', 'max:5000'],
            'report_details.last_wizard_step' => ['nullable', 'string', Rule::in(['details', 'ai-metadata', 'performance', 'pap-classification', 'financials', 'highlights', 'sdg-tagging', 'review'])],
            'performance_items' => ['sometimes', 'array', 'max:'.self::PERFORMANCE_ITEMS_MAX],
            'performance_items.*.id' => ['nullable', 'integer', 'min:1'],
            'performance_items.*.project_name' => ['nullable', 'string', 'max:255'],
            'performance_items.*.target_value' => ['nullable', 'string', 'max:120'],
            'performance_items.*.actual_value' => ['nullable', 'string', 'max:120'],
            'performance_items.*.target_numeric_value' => ['nullable', 'numeric', 'min:0'],
            'performance_items.*.actual_numeric_value' => ['nullable', 'numeric', 'min:0'],
            'performance_items.*.cumulative_target_value' => ['nullable', 'numeric', 'min:0'],
            'performance_items.*.cumulative_actual_value' => ['nullable', 'numeric', 'min:0'],
            'performance_items.*.physical_variance' => ['prohibited'],
            'performance_items.*.variance_explanation' => ['nullable', 'string', 'max:5000'],
            'performance_items.*.unit' => ['nullable', 'string', 'max:80'],
            'performance_items.*.accomplishment_percentage' => ['nullable', 'numeric', 'min:0'],
            'performance_items.*.project_status' => ['nullable', 'string', Rule::in(['not-reported', 'not-started', 'in-progress', 'substantially-complete', 'completed'])],
            'performance_items.*.remarks' => ['nullable', 'string', 'max:5000'],
            'performance_items.*.sort_order' => ['nullable', 'integer', 'min:0'],
            'report_highlights' => ['sometimes', 'array', 'max:10'],
            'report_highlights.*.id' => ['nullable', 'integer', 'min:1'],
            'report_highlights.*.title' => ['nullable', 'string', 'max:255'],
            'report_highlights.*.description' => ['nullable', 'string', 'max:'.self::LONG_TEXT_MAX],
            'report_highlights.*.is_featured' => ['sometimes', 'boolean'],
            'report_highlights.*.sort_order' => ['nullable', 'integer', 'min:0'],
            'par_issues' => ['sometimes', 'array', 'max:50'],
            'par_issues.*.id' => ['nullable', 'integer', 'min:1'],
            'par_issues.*.description' => ['nullable', 'string', 'max:5000'],
            'par_issues.*.impact' => ['nullable', 'string', 'max:5000'],
            'par_issues.*.status' => ['nullable', Rule::in(['open', 'monitoring', 'resolved'])],
            'par_issues.*.sort_order' => ['nullable', 'integer', 'min:0'],
            'par_corrective_actions' => ['sometimes', 'array', 'max:100'],
            'par_corrective_actions.*.id' => ['nullable', 'integer', 'min:1'],
            'par_corrective_actions.*.par_issue_id' => ['nullable', 'integer', 'min:1'],
            'par_corrective_actions.*.description' => ['nullable', 'string', 'max:5000'],
            'par_corrective_actions.*.owner' => ['nullable', 'string', 'max:255'],
            'par_corrective_actions.*.due_date' => ['nullable', 'date'],
            'par_corrective_actions.*.status' => ['nullable', Rule::in(['planned', 'in-progress', 'completed', 'deferred'])],
            'par_corrective_actions.*.sort_order' => ['nullable', 'integer', 'min:0'],
            'par_next_period_activities' => ['sometimes', 'array', 'max:100'],
            'par_next_period_activities.*.id' => ['nullable', 'integer', 'min:1'],
            'par_next_period_activities.*.activity' => ['nullable', 'string', 'max:5000'],
            'par_next_period_activities.*.target_value' => ['nullable', 'numeric', 'min:0'],
            'par_next_period_activities.*.target_unit' => ['nullable', 'string', 'max:80'],
            'par_next_period_activities.*.due_date' => ['nullable', 'date'],
            'par_next_period_activities.*.sort_order' => ['nullable', 'integer', 'min:0'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            $startDate = $this->safeDateTimestamp($this->input('report_details.project_start_date'));
            $endDate = $this->safeDateTimestamp($this->input('report_details.project_end_date'));

            if ($startDate !== null && $endDate !== null && $endDate < $startDate) {
                $validator->errors()->add('report_details.project_end_date', 'Project end date must not precede project start date.');
            }
        });
    }

    protected function prepareForValidation(): void
    {
        $this->merge($this->normalizeReportPayload($this->all()));
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function normalizeReportPayload(array $payload): array
    {
        if (array_key_exists('research_owner_name', $payload) && is_string($payload['research_owner_name'])) {
            $payload['research_owner_name'] = trim($payload['research_owner_name']);
        }

        if (array_key_exists('research_owner_email', $payload) && is_string($payload['research_owner_email'])) {
            $payload['research_owner_email'] = mb_strtolower(trim($payload['research_owner_email']));
        }

        if (isset($payload['report_details']) && is_array($payload['report_details'])) {
            foreach ([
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
                'pap_description',
                'performance_remarks',
                'last_wizard_step',
            ] as $key) {
                if (array_key_exists($key, $payload['report_details'])) {
                    $payload['report_details'][$key] = $this->emptyStringToNull($payload['report_details'][$key]);
                }
            }
        }

        if (isset($payload['performance_items']) && is_array($payload['performance_items'])) {
            $payload['performance_items'] = array_map(function (mixed $item): mixed {
                if (! is_array($item)) {
                    return $item;
                }

                foreach ([
                    'project_name',
                    'target_value',
                    'actual_value',
                    'target_numeric_value',
                    'actual_numeric_value',
                    'cumulative_target_value',
                    'cumulative_actual_value',
                    'variance_explanation',
                    'unit',
                    'accomplishment_percentage',
                    'project_status',
                    'remarks',
                ] as $key) {
                    $item[$key] = $this->emptyStringToNull($item[$key] ?? null);
                }

                return $item;
            }, $payload['performance_items']);
        }

        if (isset($payload['report_highlights']) && is_array($payload['report_highlights'])) {
            $payload['report_highlights'] = array_map(function (mixed $highlight): mixed {
                if (! is_array($highlight)) {
                    return $highlight;
                }

                foreach (['title', 'description'] as $key) {
                    $highlight[$key] = $this->emptyStringToNull($highlight[$key] ?? null);
                }

                return $highlight;
            }, $payload['report_highlights']);
        }

        foreach ([
            'par_issues' => ['description', 'impact', 'status'],
            'par_corrective_actions' => ['par_issue_id', 'description', 'owner', 'due_date', 'status'],
            'par_next_period_activities' => ['activity', 'target_value', 'target_unit', 'due_date'],
        ] as $collection => $fields) {
            if (! isset($payload[$collection]) || ! is_array($payload[$collection])) {
                continue;
            }

            $payload[$collection] = array_map(function (mixed $item) use ($fields): mixed {
                if (! is_array($item)) {
                    return $item;
                }

                foreach ($fields as $field) {
                    $item[$field] = $this->emptyStringToNull($item[$field] ?? null);
                }

                return $item;
            }, $payload[$collection]);
        }

        return $payload;
    }

    private function emptyStringToNull(mixed $value): mixed
    {
        return is_string($value) && trim($value) === '' ? null : $value;
    }

    private function safeDateTimestamp(mixed $value): ?int
    {
        if (! is_string($value) || trim($value) === '') {
            return null;
        }

        $timestamp = strtotime($value);

        return $timestamp === false ? null : $timestamp;
    }
}
