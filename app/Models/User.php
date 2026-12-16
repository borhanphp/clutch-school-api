<?php

namespace App\Models;

use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;

class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasApiTokens, HasFactory, Notifiable;

    public const ROLES = ['admin', 'teacher', 'student', 'parent'];

    protected $fillable = ['name', 'email', 'password', 'role', 'phone', 'is_active'];

    protected $hidden = ['password', 'remember_token'];

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'is_active' => 'boolean',
        ];
    }

    public function teacher(): HasOne
    {
        return $this->hasOne(Teacher::class);
    }

    public function student(): HasOne
    {
        return $this->hasOne(Student::class);
    }

    public function guardian(): HasOne
    {
        return $this->hasOne(Guardian::class);
    }

    public function hasRole(string ...$roles): bool
    {
        return in_array($this->role, $roles, true);
    }

    public function isStaff(): bool
    {
        return $this->hasRole('admin', 'teacher');
    }

    /**
     * Student ids this user may view. null means "all students" (staff).
     *
     * @return array<int>|null
     */
    public function accessibleStudentIds(): ?array
    {
        if ($this->isStaff()) {
            return null;
        }

        if ($this->role === 'student') {
            return $this->student ? [$this->student->id] : [];
        }

        if ($this->role === 'parent' && $this->guardian) {
            return $this->guardian->students()->pluck('id')->all();
        }

        return [];
    }

    /**
     * Section ids of the user's own children (or own section). null means all (staff).
     *
     * @return array<int>|null
     */
    public function accessibleSectionIds(): ?array
    {
        $ids = $this->accessibleStudentIds();

        return $ids === null ? null : Student::whereIn('id', $ids)->whereNotNull('section_id')->pluck('section_id')->unique()->values()->all();
    }

    public function canAccessStudent(int $studentId): bool
    {
        $ids = $this->accessibleStudentIds();

        return $ids === null || in_array($studentId, $ids, true);
    }
}
