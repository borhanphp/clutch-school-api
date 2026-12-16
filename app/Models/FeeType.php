<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class FeeType extends Model
{
    public const FREQUENCIES = ['one_time', 'monthly', 'term', 'annual'];

    protected $fillable = ['name', 'amount', 'frequency', 'school_class_id', 'description'];

    protected function casts(): array
    {
        return ['amount' => 'float'];
    }

    public function schoolClass(): BelongsTo
    {
        return $this->belongsTo(SchoolClass::class);
    }

    public function invoices(): HasMany
    {
        return $this->hasMany(FeeInvoice::class);
    }
}
