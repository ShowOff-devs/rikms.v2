<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Project extends Model
{
    protected $fillable = [
        'project_code',
        'title',
        'description',
        'start_date',
        'end_date',
    ];

    protected $casts = [
        'start_date' => 'date',
        'end_date' => 'date',
    ];

    public function setProjectCodeAttribute(mixed $value): void
    {
        $normalized = is_string($value) ? mb_strtoupper(trim($value)) : null;
        $this->attributes['project_code'] = $normalized === '' ? null : $normalized;
    }

    public function agency()
    {
        return $this->belongsTo(Agency::class);
    }

    public function reportSeries()
    {
        return $this->hasMany(ProjectReportSeries::class);
    }
}
