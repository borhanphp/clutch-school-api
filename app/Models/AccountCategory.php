<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class AccountCategory extends Model
{
    public const TYPES = ['income', 'expense'];

    /** Expense category used by payroll; created on demand. */
    public const SALARIES = 'Salaries';

    protected $fillable = ['name', 'type'];

    public function transactions(): HasMany
    {
        return $this->hasMany(AccountTransaction::class);
    }
}
