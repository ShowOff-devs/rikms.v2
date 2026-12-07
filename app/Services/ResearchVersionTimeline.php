<?php

namespace App\Services;

use App\Models\Research;
use Illuminate\Database\Eloquent\Collection;

class ResearchVersionTimeline
{
    private const MAX_VERSIONS = 100;

    private const COLUMNS = [
        'id', 'agency_id', 'title', 'status', 'revision_number', 'revision_parent_id',
        'superseded_by_id', 'uploaded_by', 'approved_by', 'created_at', 'submitted_at',
        'approved_at', 'published_at', 'archived_at', 'restored_at',
    ];

    public function forResearch(Research $selected): array
    {
        $query = Research::query()->where('agency_id', $selected->agency_id)->select(self::COLUMNS);
        $versions = (new Collection([$selected]))->keyBy('id');
        $version = $selected;
        $incomplete = false;

        // Start with the selected branch, so its ancestors are retained even
        // if the family contains more branches than the response can display.
        while ($version->revision_parent_id !== null) {
            if ($versions->count() >= self::MAX_VERSIONS || $versions->has($version->revision_parent_id)) {
                $incomplete = true;
                break;
            }

            $parent = (clone $query)->find($version->revision_parent_id);
            if (! $parent) {
                $incomplete = true;
                break;
            }

            $versions->put($parent->id, $parent);
            $version = $parent;
        }

        $frontier = $versions->values();
        while ($frontier->isNotEmpty()) {
            $remaining = self::MAX_VERSIONS - $versions->count();
            $children = (clone $query)
                ->where(function ($query) use ($frontier): void {
                    $query->whereIn('revision_parent_id', $frontier->modelKeys())
                        ->orWhereIn('id', $frontier->pluck('superseded_by_id')->filter()->unique()->all());
                })
                ->whereNotIn('id', $versions->modelKeys())
                ->orderBy('revision_number')
                ->orderBy('id')
                ->limit($remaining + 1)
                ->get();

            $frontier = $children->take($remaining);
            foreach ($frontier as $child) {
                $versions->put($child->id, $child);
            }

            if ($children->count() > $remaining) {
                $incomplete = true;
                break;
            }
        }

        $versions->load(['uploader:id,name', 'approver:id,name']);
        $selected->loadMissing('agency:id,name');

        return [
            'agency' => $selected->agency?->name,
            'incomplete' => $incomplete || $versions->contains(fn (Research $version): bool => $version->superseded_by_id !== null
                && ! $versions->has($version->superseded_by_id)),
            'versions' => $versions
                ->sortBy(['revision_number', 'created_at', 'id'])
                ->values()
                ->map(fn (Research $version): array => $this->versionPayload($version, $versions)),
        ];
    }

    private function versionPayload(Research $version, Collection $versions): array
    {
        $successor = $versions->get($version->superseded_by_id);
        $events = [
            ['label' => $version->revision_parent_id ? 'Revision created' : 'Record created', 'date' => $version->created_at, 'actor' => $version->uploader?->name],
            ['label' => 'Last submitted', 'date' => $version->submitted_at, 'actor' => null],
            ['label' => 'Approved', 'date' => $version->approved_at, 'actor' => $version->approver?->name],
            ['label' => 'Published', 'date' => $version->published_at, 'actor' => null],
            ['label' => 'Archived', 'date' => $version->archived_at, 'actor' => null],
            ['label' => 'Last restored', 'date' => $version->restored_at, 'actor' => null],
            ['label' => 'Superseded', 'date' => $successor?->published_at, 'actor' => null],
        ];

        return [
            'id' => $version->id,
            'title' => $version->title,
            'status' => $version->status,
            'revision_number' => $version->revision_number,
            'parent_id' => $versions->get($version->revision_parent_id)?->id,
            'superseded_by_id' => $successor?->id,
            'events' => collect($events)->filter(fn (array $event): bool => $event['date'] !== null)
                ->sortBy('date')->values()->map(fn (array $event): array => [
                    'label' => $event['label'],
                    'at' => $event['date']->toISOString(),
                    'actor' => $event['actor'],
                ]),
        ];
    }
}
