<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class FeeInvoice extends Model
{
    protected $fillable = ['student_id', 'academic_year_id', 'fee_type_id', 'title', 'amount', 'discount', 'due_date', 'status', 'notes'];

    protected $appends = ['paid_amount', 'net_amount', 'balance'];

    protected function casts(): array
    {
        return ['amount' => 'float', 'discount' => 'float', 'due_date' => 'date:Y-m-d'];
    }

    public function feeType(): BelongsTo
    {
        return $this->belongsTo(FeeType::class);
    }

    /** Amount payable after discount / scholarship. */
    public function getNetAmountAttribute(): float
    {
        return round($this->amount - (float) $this->discount, 2);
    }

    public function student(): BelongsTo
    {
        return $this->belongsTo(Student::class);
    }

    public function academicYear(): BelongsTo
    {
        return $this->belongsTo(AcademicYear::class);
    }

    public function payments(): HasMany
    {
        return $this->hasMany(FeePayment::class);
    }

    public function getPaidAmountAttribute(): float
    {
        if (array_key_exists('payments_sum_amount', $this->attributes)) {
            return round((float) $this->attributes['payments_sum_amount'], 2);
        }

        return round((float) $this->payments()->sum('amount'), 2);
    }

    public function getBalanceAttribute(): float
    {
        return round($this->net_amount - $this->paid_amount, 2);
    }

    /** Recalculate unpaid / partial / paid from the recorded payments. */
    public function refreshStatus(): void
    {
        unset($this->attributes['payments_sum_amount']);
        $paid = (float) $this->payments()->sum('amount');
        $this->status = $paid + 0.001 >= $this->net_amount ? 'paid' : ($paid <= 0 ? 'unpaid' : 'partial');
        $this->save();
    }
}
