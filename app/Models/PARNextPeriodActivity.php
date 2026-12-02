<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PARNextPeriodActivity extends Model
{
    protected $table = 'par_next_period_activities';

    protected $fillable = ['research_id', 'activity', 'target_value', 'target_unit', 'due_date', 'sort_order'];

    protected $casts = ['target_value' => 'decimal:4', 'due_date' => 'date', 'sort_order' => 'integer'];

    public function research()
    {
        return $this->belongsTo(Research::class);
    }
}
