<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class Event extends Model
{
    public const TYPES = ['holiday', 'event', 'exam', 'meeting', 'sports', 'cultural'];

    public const AUDIENCES = ['all', 'staff', 'students', 'parents'];

    protected $fillable = ['title', 'description', 'type', 'start_date', 'end_date', 'start_time', 'end_time', 'venue', 'audience', 'created_by'];

    protected function casts(): array
    {
        return ['start_date' => 'date:Y-m-d', 'end_date' => 'date:Y-m-d'];
    }

    /** Admins see everything; others see "all" plus their own audience. */
    public function scopeVisibleTo(Builder $query, User $user): Builder
    {
        $audiences = match ($user->role) {
            'admin' => self::AUDIENCES,
            'teacher' => ['all', 'staff'],
            'student' => ['all', 'students'],
            default => ['all', 'parents'],
        };

        return $query->whereIn('audience', $audiences);
    }
}
