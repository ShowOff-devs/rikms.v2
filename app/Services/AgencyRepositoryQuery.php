<?php

namespace App\Services;

use App\Models\Research;
use App\Models\ResearchFile;
use App\Services\Reports\DocumentTypeResolver;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;

class AgencyRepositoryQuery
{
    public function __construct(private readonly DocumentTypeResolver $types) {}

    public function rows(Builder $scope, int $agencyId): QueryBuilder
    {
        $terminal = Research::query()->selectRaw('1')->whereColumn('research.id', 'source.id');
        $par = clone $terminal;
        $this->types->constrain($terminal, 'terminal-report', fileAgencyId: $agencyId);
        $this->types->constrain($par, 'project-accomplishment', fileAgencyId: $agencyId);

        $source = $scope->select([
            'research.id', 'research.title', 'research.abstract', 'research.authors',
            'research.keywords', 'research.sdgs', 'research.publication_year', 'research.updated_at',
            'agencies.short_name', 'agencies.name as agency_name',
        ])->leftJoin('agencies', 'agencies.id', '=', 'research.agency_id')
            ->selectRaw("COALESCE(research.category, 'Uncategorized') AS category")
            ->selectRaw("CASE
                WHEN research.status IN ('submitted', 'under_review') THEN 'pending'
                WHEN research.status = 'rejected' THEN 'revision-required'
                WHEN research.status IN ('draft', 'approved', 'published') THEN research.status
                ELSE 'unknown' END AS workflow_status")
            ->selectRaw("CASE
                WHEN COALESCE(research.external_url, '') <> '' THEN 'external-link'
                WHEN research.access_level IN ('public', 'restricted') THEN research.access_level
                WHEN research.access_level IN ('embargo', 'embargoed') THEN 'embargo'
                ELSE 'request-access' END AS access_type");

        $classified = $source->getConnection()->query()->fromSub($source, 'source')
            ->select('source.*')
            ->selectRaw(
                "CASE WHEN EXISTS ({$terminal->toSql()}) THEN 'terminal-report'
                    WHEN EXISTS ({$par->toSql()}) THEN 'project-accomplishment'
                    ELSE 'research-study' END AS repository_type",
                [...$terminal->getBindings(), ...$par->getBindings()],
            );

        return $source->getConnection()->query()->fromSub($classified, 'repository');
    }

    public function filter(QueryBuilder $query, array $filters): QueryBuilder
    {
        foreach ([
            'document_type' => 'repository_type',
            'status' => 'workflow_status',
            'year' => 'publication_year',
            'access_type' => 'access_type',
            'category' => 'category',
        ] as $filter => $column) {
            if (isset($filters[$filter])) {
                $query->where($column, $filters[$filter]);
            }
        }

        if (isset($filters['sdg'])) {
            $query->whereJsonContains('sdgs', $filters['sdg']);
        }

        $search = trim($filters['search'] ?? '');
        if ($search !== '') {
            $term = '%'.strtr(mb_strtolower($search), ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
            $query->where(function (QueryBuilder $matches) use ($term): void {
                foreach (['title', 'abstract', 'authors', 'short_name', 'agency_name', 'category', 'keywords', 'sdgs', 'publication_year'] as $column) {
                    $matches->orWhereRaw("LOWER(COALESCE($column, '')) LIKE ? ESCAPE '!'", [$term]);
                }
                foreach ([
                    'repository_type' => [
                        'research-study' => 'Research Study',
                        'terminal-report' => 'Terminal Report',
                        'project-accomplishment' => 'Project Accomplishment Report',
                    ],
                    'workflow_status' => ['revision-required' => 'Revision Requested'],
                    'access_type' => ['request-access' => 'Request Access', 'embargo' => 'Embargoed', 'restricted' => 'Access Restricted'],
                ] as $column => $labels) {
                    $matches->orWhereRaw("LOWER(REPLACE($column, '-', ' ')) LIKE ? ESCAPE '!'", [$term]);
                    foreach ($labels as $value => $label) {
                        $matches->orWhere(fn (QueryBuilder $alias) => $alias
                            ->where($column, $value)
                            ->whereRaw("LOWER(?) LIKE ? ESCAPE '!'", [$label, $term]));
                    }
                }
            });
        }

        return $query;
    }

    public function sort(QueryBuilder $query, string $sort): QueryBuilder
    {
        return match ($sort) {
            'oldest' => $query->orderBy('updated_at'),
            'title-asc' => $query->orderByRaw('LOWER(title) ASC'),
            'title-desc' => $query->orderByRaw('LOWER(title) DESC'),
            'status' => $query->orderBy('workflow_status'),
            'document-type' => $query->orderBy('repository_type'),
            default => $query->orderByDesc('updated_at'),
        };
    }

    public function summary(QueryBuilder $rows, ?int $fileAgencyId = null): array
    {
        $counts = array_fill_keys(['documentTypes', 'years', 'statuses', 'sdgs', 'accessTypes', 'categories'], []);
        $total = $aiTagged = 0;
        $rows->select('id', 'repository_type', 'publication_year', 'workflow_status', 'sdgs', 'access_type', 'category');

        if ($fileAgencyId !== null) {
            $rows->addSelect(['file_metadata' => ResearchFile::query()->select('metadata')
                ->whereColumn('research_id', 'repository.id')
                ->where('agency_id', $fileAgencyId)
                ->whereNull('report_highlight_id')
                ->whereNotIn('status', ['deleted', 'archived'])
                ->orderByRaw('COALESCE(uploaded_at, created_at) DESC')
                ->orderByDesc('id')->limit(1)]);
        }

        foreach ($rows->lazyById(500) as $row) {
            $total++;
            foreach ([
                'documentTypes' => $row->repository_type,
                'years' => $row->publication_year,
                'statuses' => $row->workflow_status,
                'accessTypes' => $row->access_type,
                'categories' => $row->category,
            ] as $dimension => $value) {
                if ($value !== null) {
                    $counts[$dimension][$value] = ($counts[$dimension][$value] ?? 0) + 1;
                }
            }
            foreach (array_unique(json_decode($row->sdgs ?? '[]', true) ?: []) as $sdg) {
                $counts['sdgs'][$sdg] = ($counts['sdgs'][$sdg] ?? 0) + 1;
            }
            $metadata = json_decode($row->file_metadata ?? '{}', true);
            if (! empty($metadata['ai_processing']) || ! empty($metadata['ai_metadata_status'])) {
                $aiTagged++;
            }
        }

        return ['counts' => array_map(fn (array $counts) => (object) $counts, $counts), 'total' => $total, 'aiTagged' => $aiTagged];
    }
}
