<?php

namespace App\Http\Requests\Admin;

use App\Support\Statuses;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class AccessMonitoringFilterRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'agency_id' => ['sometimes', 'integer', 'min:1'],
            'agency' => ['sometimes', 'nullable', 'string', 'max:255'],
            'status' => ['sometimes', Rule::in(Statuses::ACCESS_REQUESTS)],
            'decision_status' => ['sometimes', Rule::in(Statuses::ACCESS_REQUESTS)],
            'statuses' => ['bail', 'sometimes', 'string', 'max:100', function (string $attribute, string $value, Closure $fail): void {
                if (array_diff(array_map('trim', explode(',', $value)), Statuses::ACCESS_REQUESTS) !== []) {
                    $fail('Select valid access request statuses.');
                }
            }],
            'research_id' => ['sometimes', 'integer', 'min:1'],
            'requester_email' => ['sometimes', 'nullable', 'string', 'max:255'],
            'organization' => ['sometimes', 'nullable', 'string', 'max:255'],
            'access_level' => ['sometimes', 'nullable', 'string', 'max:50'],
            'search' => ['sometimes', 'nullable', 'string', 'max:500'],
            'date_from' => ['sometimes', 'date_format:Y-m-d'],
            'date_to' => ['sometimes', 'date_format:Y-m-d', ...($this->filled('date_from') ? ['after_or_equal:date_from'] : [])],
            'timezone' => ['sometimes', 'timezone:all'],
            'page' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'min:1'],
            'sort' => ['sometimes', Rule::in(['asc', 'desc'])],
            'format' => ['sometimes', Rule::in(['csv'])],
        ];
    }

    public function validationData(): array
    {
        return $this->query();
    }
}
