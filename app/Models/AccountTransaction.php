<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AccountTransaction extends Model
{
    public const METHODS = ['cash', 'card', 'bank', 'mobile', 'online', 'cheque']; // mobile: bKash, Nagad, Rocket...

    protected $fillable = [
        'type', 'account_category_id', 'amount', 'date', 'description', 'payee', 'method',
        'reference', 'teacher_id', 'period', 'created_by',
    ];

    protected function casts(): array
    {
        return ['amount' => 'float', 'date' => 'date:Y-m-d'];
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(AccountCategory::class, 'account_category_id');
    }

    public function teacher(): BelongsTo
    {
        return $this->belongsTo(Teacher::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
