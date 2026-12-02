<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PARCorrectiveAction extends Model
{
    protected $table = 'par_corrective_actions';

    protected $fillable = ['research_id', 'par_issue_id', 'description', 'owner', 'due_date', 'status', 'sort_order'];

    protected $casts = ['due_date' => 'date', 'sort_order' => 'integer'];

    public function research()
    {
        return $this->belongsTo(Research::class);
    }

    public function issue()
    {
        return $this->belongsTo(PARIssue::class, 'par_issue_id');
    }
}
