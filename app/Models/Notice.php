<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Notice extends Model
{
    public const AUDIENCES = ['all', 'teachers', 'students', 'parents'];

    protected $fillable = ['title', 'body', 'audience', 'published_at', 'created_by'];

    protected function casts(): array
    {
        return ['published_at' => 'datetime'];
    }

    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /** Published notices whose audience includes the given user's role (admins see everything). */
    public function scopeVisibleTo(Builder $query, User $user): Builder
    {
        if ($user->role === 'admin') {
            return $query;
        }

        $audience = ['teacher' => 'teachers', 'student' => 'students', 'parent' => 'parents'][$user->role] ?? 'all';

        return $query->whereNotNull('published_at')
            ->where('published_at', '<=', now())
            ->whereIn('audience', ['all', $audience]);
    }
}
