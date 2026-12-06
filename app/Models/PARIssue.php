<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PARIssue extends Model
{
    protected $table = 'par_issues';

    protected $fillable = ['research_id', 'description', 'impact', 'status', 'sort_order'];

    protected $casts = ['sort_order' => 'integer'];

    public function research()
    {
        return $this->belongsTo(Research::class);
    }

    public function correctiveActions()
    {
        return $this->hasMany(PARCorrectiveAction::class, 'par_issue_id');
    }
}
