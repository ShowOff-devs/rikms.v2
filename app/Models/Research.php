<?php

namespace App\Models;

use App\Services\PublicResponseCache;
use App\Support\Statuses;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class Research extends Model
{
    use SoftDeletes;

    protected $table = 'research';

    protected $hidden = ['par_creation_key_hash', 'par_supplementary_metadata'];

    protected $fillable = [
        'slug',
        'agency_id',
        'uploaded_by',
        'revision_parent_id',
        'active_revision_parent_id',
        'superseded_by_id',
        'revision_number',
        'title',
        'abstract',
        'authors',
        'document_path',
        'publication_year',
        'category',
        'document_type',
        'sdgs',
        'keywords',
        'public_metadata',
        'public_metadata_fields',
        'par_supplementary_metadata',
        'status',
        'access_level',
        'downloads',
        'embargo_until',
        'external_url',
        'research_owner_name',
        'research_owner_email',
        'notify_owner_access_requests',
        'notify_owner_research_inquiries',
        'send_owner_copy_to_admin',
        'submitted_at',
        'approved_at',
        'published_at',
        'approved_by',
        'archived_at',
        'archived_by',
        'archive_reason',
        'restored_at',
        'restored_by',
    ];

    protected $casts = [
        'authors' => 'array',
        'sdgs' => 'array',
        'keywords' => 'array',
        'public_metadata' => 'array',
        'public_metadata_fields' => 'array',
        'par_supplementary_metadata' => 'encrypted:array',
        'downloads' => 'integer',
        'revision_number' => 'integer',
        'embargo_until' => 'date',
        'notify_owner_access_requests' => 'boolean',
        'notify_owner_research_inquiries' => 'boolean',
        'send_owner_copy_to_admin' => 'boolean',
        'submitted_at' => 'datetime',
        'approved_at' => 'datetime',
        'published_at' => 'datetime',
        'archived_at' => 'datetime',
        'restored_at' => 'datetime',
    ];

    protected static function booted(): void
    {
        static::saving(function (Research $research): void {
            $research->active_revision_parent_id = $research->carriesActiveRevisionIdentity()
                ? $research->revision_parent_id
                : null;
        });

        static::deleting(function (Research $research): void {
            if ($research->active_revision_parent_id !== null) {
                $research->forceFill(['active_revision_parent_id' => null])->saveQuietly();
            }
        });

        $invalidate = fn (): mixed => app(PublicResponseCache::class)->invalidateResearch();

        static::saved($invalidate);
        static::deleted($invalidate);
        static::restored($invalidate);
    }

    private function carriesActiveRevisionIdentity(): bool
    {
        return $this->revision_parent_id !== null
            && in_array($this->status, [
                Statuses::RESEARCH_DRAFT,
                Statuses::RESEARCH_SUBMITTED,
                Statuses::RESEARCH_UNDER_REVIEW,
                'approved',
                'rejected',
            ], true)
            && $this->archived_at === null
            && $this->deleted_at === null;
    }

    public function agency()
    {
        return $this->belongsTo(Agency::class);
    }

    public function uploader()
    {
        return $this->belongsTo(User::class, 'uploaded_by');
    }

    public function approver()
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    public function accessRequests()
    {
        return $this->hasMany(AccessRequest::class);
    }

    public function archiveRecords()
    {
        return $this->morphMany(ArchiveRecord::class, 'archivable');
    }

    public function openArchiveRecords()
    {
        return $this->archiveRecords()->whereNull('restored_at');
    }

    public function approvals()
    {
        return $this->hasMany(ResearchApproval::class);
    }

    public function latestModerationDecision()
    {
        return $this->hasOne(ResearchApproval::class)->ofMany(['id' => 'max'], fn ($query) => $query->whereNull('closed_at'));
    }

    public function files()
    {
        return $this->hasMany(ResearchFile::class);
    }

    public function documentTypeFiles()
    {
        return $this->files()->where('status', 'active')->whereNull('archived_at');
    }

    public function reportDetail()
    {
        return $this->hasOne(ResearchReportDetail::class);
    }

    public function projectReportSeries()
    {
        return $this->belongsTo(ProjectReportSeries::class);
    }

    public function performanceItems()
    {
        return $this->hasMany(ResearchPerformanceItem::class)->orderBy('sort_order');
    }

    public function reportHighlights()
    {
        return $this->hasMany(ResearchReportHighlight::class)->orderBy('sort_order');
    }

    public function parIssues()
    {
        return $this->hasMany(PARIssue::class)->orderBy('sort_order');
    }

    public function parCorrectiveActions()
    {
        return $this->hasMany(PARCorrectiveAction::class)->orderBy('sort_order');
    }

    public function parNextPeriodActivities()
    {
        return $this->hasMany(PARNextPeriodActivity::class)->orderBy('sort_order');
    }

    public function analyticsEvents()
    {
        return $this->hasMany(ResearchAnalyticsEvent::class);
    }

    public function scopePubliclyVisible(Builder $query): Builder
    {
        return $query
            ->where('research.status', Statuses::RESEARCH_PUBLISHED)
            ->whereNull('research.archived_at')
            ->whereNull('research.superseded_by_id')
            ->whereHas('agency', function (Builder $query): void {
                $query
                    ->where('status', 'active')
                    ->whereNull('archived_at');
            })
            ->where(function (Builder $query): void {
                $query
                    ->whereNull('research.access_level')
                    ->orWhere('research.access_level', '!=', 'private');
            });
    }

    public function revisionParent()
    {
        return $this->belongsTo(self::class, 'revision_parent_id');
    }

    public function revisions()
    {
        return $this->hasMany(self::class, 'revision_parent_id');
    }

    public function supersededBy()
    {
        return $this->belongsTo(self::class, 'superseded_by_id');
    }

    public function archivedBy()
    {
        return $this->belongsTo(User::class, 'archived_by');
    }

    public function restoredBy()
    {
        return $this->belongsTo(User::class, 'restored_by');
    }
}
