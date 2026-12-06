<?php

namespace App\Http\Requests\Agency;

use App\Models\Research;
use App\Services\Reports\ResearchFileTypePolicy;
use App\Support\DocumentTypes;

class ReplacePARMainPdfRequest extends StoreResearchFileRequest
{
    public function authorize(): bool
    {
        $research = $this->route('research');

        return $research instanceof Research
            && $research->superseded_by_id === null
            && $this->user()?->can('updateAgencyDraft', $research) === true
            && app(ResearchFileTypePolicy::class)->mainFileType($research) === DocumentTypes::PROJECT_ACCOMPLISHMENT;
    }

    public function rules(): array
    {
        return [
            ...parent::rules(),
            'expected_draft_version' => ['required', 'integer', 'min:0'],
            'expected_main_file_id' => ['required', 'integer', 'min:1'],
            'operation_id' => ['required', 'uuid'],
            'visibility' => ['prohibited'],
            'access_level' => ['prohibited'],
        ];
    }
}
