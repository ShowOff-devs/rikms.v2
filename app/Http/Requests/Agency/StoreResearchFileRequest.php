<?php

namespace App\Http\Requests\Agency;

use App\Models\Research;
use App\Services\Reports\ResearchFileTypePolicy;
use App\Services\UploadLimitService;
use App\Services\UploadQuotaService;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\Rule;

class StoreResearchFileRequest extends FormRequest
{
    public function authorize(): bool
    {
        $research = $this->route('research');

        return $research instanceof Research
            && $this->user()?->can('uploadFile', $research) === true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $uploadLimit = app(UploadLimitService::class);
        $maxKb = $uploadLimit->effectiveUploadLimitKb();
        $research = $this->route('research');
        $expectedFileType = $research instanceof Research
            ? app(ResearchFileTypePolicy::class)->mainFileType($research)
            : null;

        return [
            'expected_draft_version' => ['sometimes', 'integer', 'min:0'],
            'upload_operation_id' => ['sometimes', 'uuid'],
            'file' => [
                'required',
                'file',
                'min:1',
                'mimes:pdf',
                'mimetypes:application/pdf',
                "max:{$maxKb}",
                function (string $attribute, mixed $value, Closure $fail) use ($expectedFileType): void {
                    if ($expectedFileType === null) {
                        $fail('This record has ambiguous document classification and cannot accept a main PDF.');
                    }
                },
                function (string $attribute, mixed $value, Closure $fail): void {
                    if (! $value instanceof UploadedFile || ! $this->hasPdfEnvelope($value)) {
                        $fail('Upload a valid PDF document.');
                    }
                },
                function (string $attribute, mixed $value, Closure $fail): void {
                    $research = $this->route('research');

                    if (! $value instanceof UploadedFile || ! $research instanceof Research) {
                        return;
                    }

                    $quota = app(UploadQuotaService::class);

                    if (! $quota->canStore((int) $research->agency_id, (int) $value->getSize())) {
                        $fail($quota->message());
                    }
                },
            ],
            'file_type' => [
                'nullable',
                'string',
                'max:80',
                function (string $attribute, mixed $value, Closure $fail) use ($expectedFileType): void {
                    if ($value !== null && $value !== $expectedFileType) {
                        $fail('The file type does not match this record.');
                    }
                },
            ],
            'visibility' => ['nullable', Rule::in(['private', 'agency', 'public'])],
            'access_level' => ['nullable', Rule::in(['public', 'restricted', 'private', 'embargoed'])],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        $uploadLimit = app(UploadLimitService::class);

        return [
            'file.required' => 'Upload a PDF research document.',
            'file.min' => 'Upload a PDF file that is not empty.',
            'file.mimes' => 'Upload a PDF document.',
            'file.mimetypes' => 'Upload a valid PDF document.',
            'file.max' => $uploadLimit->message(),
            'file.uploaded' => $uploadLimit->uploadedMessage(),
        ];
    }

    private function hasPdfEnvelope(UploadedFile $file): bool
    {
        $path = $file->getRealPath();

        if (! is_string($path) || $path === '') {
            return false;
        }

        $signature = @file_get_contents($path, false, null, 0, 5);
        $handle = @fopen($path, 'rb');

        if ($signature !== '%PDF-' || $handle === false) {
            return false;
        }

        $size = max(0, (int) $file->getSize());
        $tailLength = min(4096, $size);

        if ($tailLength === 0 || fseek($handle, -$tailLength, SEEK_END) !== 0) {
            fclose($handle);

            return false;
        }

        $tail = fread($handle, $tailLength);
        fclose($handle);

        return is_string($tail) && str_contains($tail, '%%EOF');
    }
}
