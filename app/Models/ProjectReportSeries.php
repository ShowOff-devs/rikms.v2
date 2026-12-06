<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ProjectReportSeries extends Model
{
    protected $table = 'project_report_series';

    protected $fillable = [
        'document_type',
        'reporting_year',
        'reporting_period',
        'period_start_date',
        'period_end_date',
    ];

    protected $casts = [
        'reporting_year' => 'integer',
        'period_start_date' => 'date',
        'period_end_date' => 'date',
    ];

    public function project()
    {
        return $this->belongsTo(Project::class);
    }

    public function researchVersions()
    {
        return $this->hasMany(Research::class);
    }
}
