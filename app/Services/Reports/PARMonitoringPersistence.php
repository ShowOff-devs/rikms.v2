<?php

namespace App\Services\Reports;

use App\Models\Research;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Validation\ValidationException;

class PARMonitoringPersistence
{
    /** @param array<string, mixed> $validated */
    public function persist(Research $research, array $validated): void
    {
        if (array_key_exists('performance_items', $validated)) {
            $research->performanceItems()->get()->each(function ($item): void {
                $target = $this->nullableNumber($item->target_numeric_value);
                $actual = $this->nullableNumber($item->actual_numeric_value);

                $item->update([
                    'physical_variance' => $target !== null && $actual !== null
                        ? round($actual - $target, 4)
                        : null,
                ]);
            });
        }

        $this->sync($research->parIssues(), $validated, 'par_issues', [
            'description', 'impact', 'status', 'sort_order',
        ]);

        $this->assertIssueOwnership($research, $validated['par_corrective_actions'] ?? null);
        $this->sync($research->parCorrectiveActions(), $validated, 'par_corrective_actions', [
            'par_issue_id', 'description', 'owner', 'due_date', 'status', 'sort_order',
        ]);

        $this->sync($research->parNextPeriodActivities(), $validated, 'par_next_period_activities', [
            'activity', 'target_value', 'target_unit', 'due_date', 'sort_order',
        ]);
    }

    /**
     * @param  HasMany<Model, Research>  $relation
     * @param  array<string, mixed>  $validated
     * @param  list<string>  $fields
     */
    private function sync(HasMany $relation, array $validated, string $key, array $fields): void
    {
        if (! array_key_exists($key, $validated) || ! is_array($validated[$key])) {
            return;
        }

        $retainedIds = [];

        foreach (array_values($validated[$key]) as $index => $item) {
            if (! is_array($item) || $this->isBlank($item, $fields)) {
                continue;
            }

            $payload = collect($item)->only($fields)->all();
            if (in_array('status', $fields, true) && ($payload['status'] ?? null) === null) {
                unset($payload['status']);
            }
            $payload['sort_order'] = (int) ($item['sort_order'] ?? $index);
            $id = $item['id'] ?? null;

            if ($id !== null) {
                $record = $relation->whereKey($id)->first();

                if (! $record) {
                    throw ValidationException::withMessages([
                        $key => ['A monitoring record does not belong to this PAR.'],
                    ]);
                }

                $record->update($payload);
            } else {
                $record = $relation->create($payload);
            }

            $retainedIds[] = (int) $record->getKey();
        }

        $relation->when($retainedIds !== [], fn ($query) => $query->whereNotIn('id', $retainedIds))->delete();
    }

    /** @param list<string> $fields */
    private function isBlank(array $item, array $fields): bool
    {
        return collect($fields)->every(function (string $field) use ($item): bool {
            $value = $item[$field] ?? null;

            return $value === null || (is_string($value) && trim($value) === '');
        });
    }

    private function assertIssueOwnership(Research $research, mixed $actions): void
    {
        if (! is_array($actions)) {
            return;
        }

        $issueIds = collect($actions)
            ->filter(fn (mixed $action): bool => is_array($action) && isset($action['par_issue_id']))
            ->pluck('par_issue_id')
            ->map(fn (mixed $id): int => (int) $id)
            ->unique();

        if ($issueIds->isEmpty()) {
            return;
        }

        if ($research->parIssues()->whereKey($issueIds)->count() !== $issueIds->count()) {
            throw ValidationException::withMessages([
                'par_corrective_actions' => ['A corrective action references an issue outside this PAR.'],
            ]);
        }
    }

    private function nullableNumber(mixed $value): ?float
    {
        return $value === null || $value === '' || ! is_numeric($value) ? null : (float) $value;
    }
}
