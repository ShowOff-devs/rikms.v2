<?php

namespace App\Services;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;

class AdminResearchFilters
{
    public function scopeToAdmin(Builder $query, Request $request): Builder
    {
        return $query->when($request->user()->adminAccessScope() === 'agency', fn (Builder $query) => $query->where('agency_id', $request->user()->agency_id));
    }

    public function apply(Builder $query, Request $request): Builder
    {
        $agency = $request->query('agency_id', $request->query('agency'));
        $year = $request->query('publication_year', $request->query('year', $request->query('publicationYear')));
        $category = $request->query('category');
        $documentType = $request->query('document_type');

        return $this->scopeToAdmin($query, $request)
            ->when($request->boolean('moderation'), function (Builder $query): void {
                $query->where(function (Builder $query): void {
                    $query->whereIn('status', ['submitted', 'under_review', 'approved', 'rejected'])
                        ->orWhereHas('latestModerationDecision', fn (Builder $query) => $query->where('status', 'flagged'));
                });
            })
            ->when($agency !== null && $agency !== '' && $agency !== 'all', function (Builder $query) use ($agency): void {
                if (is_numeric($agency)) {
                    $query->where('agency_id', (int) $agency);
                } else {
                    $query->whereHas('agency', fn (Builder $query) => $query->where('short_name', $agency)->orWhere('name', $agency));
                }
            })
            ->when($request->filled('status'), fn (Builder $query) => $query->where('status', str_replace('-', '_', $request->string('status')->toString())))
            ->when($request->filled('moderation_status'), function (Builder $query) use ($request): void {
                $moderationStatus = $request->string('moderation_status')->toString();
                $statuses = match ($moderationStatus) {
                    'pending-review' => ['submitted'],
                    'needs-review' => ['under_review'],
                    'flagged' => [],
                    'resolved' => ['approved'],
                    default => [],
                };

                if ($moderationStatus === 'flagged') {
                    $query->where(function (Builder $query): void {
                        $query->where('status', 'rejected')
                            ->orWhereHas('latestModerationDecision', fn (Builder $query) => $query->where('status', 'flagged'));
                    });
                } elseif ($statuses !== []) {
                    $query->whereIn('status', $statuses);
                }
            })
            ->when($request->filled('issue_type'), fn (Builder $query) => $this->applyModerationIssueType($query, $request->string('issue_type')->toString()))
            ->when($year !== null && $year !== '' && $year !== 'all', fn (Builder $query) => $query->where('publication_year', (int) $year))
            ->when($category !== null && $category !== '' && $category !== 'all', fn (Builder $query) => $query->where('category', $category))
            ->when($request->filled('sdg') && $request->query('sdg') !== 'all', fn (Builder $query) => $query->whereJsonContains('sdgs', $request->string('sdg')->toString()))
            ->when($request->filled('access_level'), fn (Builder $query) => $query->where('access_level', $request->string('access_level')))
            ->when($documentType !== null && $documentType !== '' && $documentType !== 'all', fn (Builder $query) => $this->applyAdminResearchDocumentType($query, (string) $documentType))
            ->when($request->filled('keyword') || $request->filled('search'), function (Builder $query) use ($request): void {
                $keywords = preg_split('/\s+/', $request->string('keyword', $request->string('search')->toString())->trim()->toString(), flags: PREG_SPLIT_NO_EMPTY) ?: [];

                foreach ($keywords as $value) {
                    $keyword = '%'.$value.'%';
                    $query->where(function (Builder $query) use ($keyword): void {
                        $query->where('title', 'like', $keyword)
                            ->orWhere('abstract', 'like', $keyword)
                            ->orWhere('authors', 'like', $keyword)
                            ->orWhere('category', 'like', $keyword)
                            ->orWhereHas('agency', fn (Builder $query) => $query->where('name', 'like', $keyword)->orWhere('short_name', 'like', $keyword));
                    });
                }
            });
    }

    private function applyModerationIssueType(Builder $query, string $issueType): void
    {
        if ($issueType === 'incomplete_metadata') {
            $query->where(function (Builder $query): void {
                $query->where(function (Builder $query): void {
                    $query->where('status', 'rejected')
                        ->whereHas('latestModerationDecision', fn (Builder $query) => $query->where('issue_type', 'incomplete_metadata'));
                })->orWhere(function (Builder $query): void {
                    $query->where('status', '!=', 'rejected')
                        ->where(function (Builder $query): void {
                            $query->whereNull('abstract')
                                ->orWhere('abstract', '')
                                ->orWhereNull('publication_year')
                                ->orWhereNull('category')
                                ->orWhere('category', '')
                                ->orWhereNull('authors')
                                ->orWhere('authors', '[]')
                                ->orWhereNull('keywords')
                                ->orWhere('keywords', '[]');
                        });
                });
            });

            return;
        }

        if ($issueType === 'other_manual_review') {
            $query->where(function (Builder $query): void {
                $query->where(function (Builder $query): void {
                    $query->where('status', 'rejected')
                        ->whereHas('latestModerationDecision', fn (Builder $query) => $query->where('issue_type', 'other_manual_review'));
                })->orWhere(function (Builder $query): void {
                    $query->where('status', '!=', 'rejected')
                        ->whereNotNull('abstract')->where('abstract', '!=', '')
                        ->whereNotNull('publication_year')
                        ->whereNotNull('category')->where('category', '!=', '')
                        ->whereNotNull('authors')->where('authors', '!=', '[]')
                        ->whereNotNull('keywords')->where('keywords', '!=', '[]');
                });
            });

            return;
        }

        $query->whereHas('latestModerationDecision', function (Builder $query) use ($issueType): void {
            $query->where('issue_type', $issueType)
                ->whereIn('status', ['rejected', 'flagged']);
        });
    }

    private function applyAdminResearchDocumentType(Builder $query, string $documentType): void
    {
        if (in_array($documentType, ['terminal-report', 'project-accomplishment'], true)) {
            $query->where(function (Builder $query) use ($documentType): void {
                $query->where('document_type', $documentType)
                    ->orWhere(function (Builder $query) use ($documentType): void {
                        $query->whereNull('document_type')
                            ->where(function (Builder $query) use ($documentType): void {
                                $query->whereHas('files', fn (Builder $query) => $query->where('file_type', $documentType)->where('status', '!=', 'deleted')->whereNull('archived_at'))
                                    ->orWhere('category', 'like', $documentType === 'terminal-report' ? '%terminal report%' : '%project accomplishment%');
                            });
                    });
            });

            return;
        }

        if ($documentType === 'research-study') {
            $query->where(function (Builder $query): void {
                $query->where('document_type', 'research-study')
                    ->orWhere(function (Builder $query): void {
                        $query->whereNull('document_type')
                            ->whereDoesntHave('files', fn (Builder $query) => $query->whereIn('file_type', ['terminal-report', 'project-accomplishment'])->where('status', '!=', 'deleted')->whereNull('archived_at'))
                            ->where(function (Builder $query): void {
                                $query->whereNull('category')
                                    ->orWhere(function (Builder $query): void {
                                        $query->where('category', 'not like', '%terminal report%')
                                            ->where('category', 'not like', '%project accomplishment%');
                                    });
                            });
                    });
            });
        }
    }
}
