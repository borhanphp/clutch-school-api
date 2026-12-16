<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Mark extends Model
{
    protected $fillable = ['exam_id', 'student_id', 'subject_id', 'marks_obtained', 'max_marks', 'remarks'];

    protected function casts(): array
    {
        return ['marks_obtained' => 'float', 'max_marks' => 'float'];
    }

    public function exam(): BelongsTo
    {
        return $this->belongsTo(Exam::class);
    }

    public function student(): BelongsTo
    {
        return $this->belongsTo(Student::class);
    }

    public function subject(): BelongsTo
    {
        return $this->belongsTo(Subject::class);
    }

    /**
     * Grade for a percentage on the given scale (the default scale when none is given).
     *
     * @return array{grade: string, point: ?float, fail: bool, remark: ?string}
     */
    public static function grade(float $percent, ?GradingScale $scale = null): array
    {
        return ($scale ?? GradingScale::default())->grade($percent);
    }
}
