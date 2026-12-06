<?php

namespace App\Services;

class QueueJobPayloadInspector
{
    /**
     * Inspect only the known Laravel JSON and serialized scalar contract. The
     * command payload is never passed to unserialize().
     *
     * @return array{class: ?string, research_id: ?int, file_id: ?int, agency_id: ?int, uploaded_by_user_id: ?int}|null
     */
    public function inspect(string $payload): ?array
    {
        $decoded = json_decode($payload, true);

        if (! is_array($decoded)) {
            return null;
        }

        $class = data_get($decoded, 'data.commandName') ?? data_get($decoded, 'displayName');
        $command = data_get($decoded, 'data.command');

        if (! is_string($class) || ! is_string($command)) {
            return null;
        }

        return [
            'class' => $class,
            'research_id' => $this->requiredInteger($command, 'researchId'),
            'file_id' => $this->requiredInteger($command, 'fileId'),
            'agency_id' => $this->nullableInteger($command, 'agencyId'),
            'uploaded_by_user_id' => $this->nullableInteger($command, 'uploadedByUserId'),
        ];
    }

    private function requiredInteger(string $command, string $property): ?int
    {
        $pattern = '/s:'.strlen($property).':"'.preg_quote($property, '/').'";i:(\d+);/';

        return preg_match($pattern, $command, $matches) === 1 ? (int) $matches[1] : null;
    }

    private function nullableInteger(string $command, string $property): ?int
    {
        $pattern = '/s:'.strlen($property).':"'.preg_quote($property, '/').'";(?:i:(\d+);|N;)/';

        return preg_match($pattern, $command, $matches) === 1 && isset($matches[1]) && $matches[1] !== ''
            ? (int) $matches[1]
            : null;
    }
}
