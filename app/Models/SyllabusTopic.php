<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SyllabusTopic extends Model
{
    public const STATUSES = ['planned', 'in_progress', 'completed'];

    protected $fillable = [
        'school_class_id', 'subject_id', 'academic_year_id', 'title', 'description', 'term',
        'planned_start', 'planned_end', 'status', 'completed_on', 'sort_order',
    ];

    protected function casts(): array
    {
        return [
            'planned_start' => 'date:Y-m-d',
            'planned_end' => 'date:Y-m-d',
            'completed_on' => 'date:Y-m-d',
            'sort_order' => 'integer',
        ];
    }

    public function schoolClass(): BelongsTo
    {
        return $this->belongsTo(SchoolClass::class);
    }

    public function subject(): BelongsTo
    {
        return $this->belongsTo(Subject::class);
    }
}
