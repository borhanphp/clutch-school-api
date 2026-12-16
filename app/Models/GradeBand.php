<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class GradeBand extends Model
{
    protected $fillable = ['grading_scale_id', 'grade', 'min_percent', 'grade_point', 'remark', 'is_fail'];

    protected function casts(): array
    {
        return ['min_percent' => 'float', 'grade_point' => 'float', 'is_fail' => 'boolean'];
    }

    public function scale(): BelongsTo
    {
        return $this->belongsTo(GradingScale::class, 'grading_scale_id');
    }
}
