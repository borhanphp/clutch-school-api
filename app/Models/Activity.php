<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Activity extends Model
{
    public const CATEGORIES = ['club', 'sport', 'arts', 'academic', 'community'];

    protected $fillable = ['name', 'category', 'description', 'teacher_id', 'schedule', 'venue', 'capacity', 'fee', 'is_active'];

    protected function casts(): array
    {
        return ['is_active' => 'boolean', 'fee' => 'float', 'capacity' => 'integer'];
    }

    public function teacher(): BelongsTo
    {
        return $this->belongsTo(Teacher::class);
    }

    public function students(): BelongsToMany
    {
        return $this->belongsToMany(Student::class)->withPivot(['role', 'joined_on'])->withTimestamps();
    }

    public function achievements(): HasMany
    {
        return $this->hasMany(Achievement::class);
    }

    /** Admins, and the teacher in charge, manage members. */
    public function managedBy(User $user): bool
    {
        return $user->role === 'admin' || ($this->teacher_id !== null && $user->teacher?->id === $this->teacher_id);
    }
}
