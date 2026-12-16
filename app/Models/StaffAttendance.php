<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class StaffAttendance extends Model
{
    public const STATUSES = ['present', 'absent', 'late', 'half_day', 'leave'];

    protected $fillable = ['teacher_id', 'date', 'status', 'check_in', 'check_out', 'remarks', 'recorded_by'];

    protected function casts(): array
    {
        return ['date' => 'date:Y-m-d'];
    }

    public function teacher(): BelongsTo
    {
        return $this->belongsTo(Teacher::class);
    }
}
