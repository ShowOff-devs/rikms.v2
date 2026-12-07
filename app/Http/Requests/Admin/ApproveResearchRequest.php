<?php

namespace App\Http\Requests\Admin;

use App\Models\Research;
use Illuminate\Foundation\Http\FormRequest;

class ApproveResearchRequest extends FormRequest
{
    public function authorize(): bool
    {
        $research = $this->route('research');

        return $research instanceof Research
            && $this->user()?->can('moderate', $research) === true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'notes' => ['nullable', 'string', 'max:2000'],
            'reviewed_pdf_id' => ['nullable', 'required_with:reviewed_pdf_checksum', 'integer', 'min:1'],
            'reviewed_pdf_checksum' => ['nullable', 'required_with:reviewed_pdf_id', 'string', 'size:64', 'regex:/\A[a-fA-F0-9]+\z/'],
        ];
    }
}
