<?php

namespace App\Models;

use App\Services\PublicResponseCache;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class Agency extends Model
{
    use SoftDeletes;

    protected $hidden = ['current_name', 'current_short_name'];

    protected $fillable = [
        'slug',
        'name',
        'short_name',
        'full_name',
        'type',
        'email',
        'contact_number',
        'website',
        'address',
        'description',
        'logo_path',
        'status',
        'archived_at',
        'archived_by',
        'archive_reason',
        'restored_at',
        'restored_by',
    ];

    protected $casts = [
        'archived_at' => 'datetime',
        'restored_at' => 'datetime',
    ];

    protected $appends = [
        'logo_url',
    ];

    protected static function booted(): void
    {
        $invalidate = function (): void {
            $cache = app(PublicResponseCache::class);
            $cache->invalidateAgencies();
            $cache->invalidateResearch();
        };

        static::saved($invalidate);
        static::deleted($invalidate);
        static::restored($invalidate);
    }

    public function scopeCurrent(Builder $query): Builder
    {
        return $query->whereNull('agencies.archived_at');
    }

    public function editVersion(): string
    {
        return hash('sha256', serialize($this->only([
            'name', 'short_name', 'type', 'description', 'website', 'email', 'address', 'status',
        ])));
    }

    public function getLogoUrlAttribute(): ?string
    {
        if (! $this->logo_path) {
            return null;
        }

        if (Str::startsWith($this->logo_path, ['http://', 'https://', '/storage/'])) {
            return $this->logo_path;
        }

        return Storage::disk('public')->url($this->logo_path);
    }

    public function users()
    {
        return $this->hasMany(User::class);
    }

    public function research()
    {
        return $this->hasMany(Research::class);
    }

    public function agencyAdmins()
    {
        return $this->users()->whereNull('archived_at')->where(function ($query): void {
            $query->where('role', 'agency_admin')
                ->orWhereHas('roles', fn ($roles) => $roles->where('slug', 'agency_admin'));
        })->orderBy('id');
    }

    public function projects()
    {
        return $this->hasMany(Project::class);
    }

    public function usableAgencyAdmins()
    {
        return $this->users()
            ->whereNull('archived_at')
            ->where('status', 'active')
            ->whereNotNull('email_verified_at')
            ->whereHas('roles', fn ($roles) => $roles->where('slug', 'agency_admin')->where('is_active', true));
    }

    public function researchFiles()
    {
        return $this->hasMany(ResearchFile::class);
    }

    public function notifications()
    {
        return $this->hasMany(Notification::class);
    }

    public function auditLogs()
    {
        return $this->hasMany(AuditLog::class);
    }

    public function archivedBy()
    {
        return $this->belongsTo(User::class, 'archived_by');
    }

    public function restoredBy()
    {
        return $this->belongsTo(User::class, 'restored_by');
    }

    public function securityEvents()
    {
        return $this->hasMany(SecurityEvent::class);
    }
}
