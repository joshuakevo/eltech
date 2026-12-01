<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class Loan extends Model
{
    use HasFactory, SoftDeletes;

    /** Repayment frequencies: key => [label, months between installments]. */
    public const FREQUENCIES = [
        'monthly'        => ['Monthly', 1],
        'quarterly'      => ['Quarterly (every 3 months)', 3],
        'every_4_months' => ['Every 4 months', 4],
    ];

    public static function stepMonthsFor(?string $frequency): int
    {
        return self::FREQUENCIES[$frequency ?: 'monthly'][1] ?? 1;
    }

    public static function frequencyLabel(?string $frequency): string
    {
        return self::FREQUENCIES[$frequency ?: 'monthly'][0] ?? ucfirst((string) $frequency);
    }

    /** Sidebar badges (layouts/app) are cached for a minute — refresh them when this changes. */
    protected static function booted(): void
    {
        static::saved(fn () => \Illuminate\Support\Facades\Cache::forget('nav_counts'));
        static::deleted(fn () => \Illuminate\Support\Facades\Cache::forget('nav_counts'));
    }

    protected $fillable = [
        'loan_number', 'client_id', 'loan_product_id', 'principal', 'interest_rate',
        'interest_method', 'repayment_frequency', 'term_months', 'disbursement_date', 'maturity_date',
        'outstanding_principal', 'outstanding_interest', 'outstanding_penalty',
        'penalty_brought_forward', 'penalty_bf_imported',
        'interest_accrued_to', 'interest_carried', 'installment_amount', 'backdated_interest', 'arrears_bf_since', 'arrears_bf_amount', 'arrears_bf_as_at',
        'application_fee', 'application_fee_rate', 'application_fee_method',
        'management_fee', 'management_fee_rate', 'management_fee_method',
        'insurance_fee', 'insurance_fee_rate', 'insurance_fee_method',
        'fee_savings_account_id',
        'status', 'approved_by', 'approved_at', 'created_by', 'notes',
    ];

    protected $casts = [
        'principal'             => 'float',
        'interest_rate'         => 'float',
        'outstanding_principal' => 'float',
        'outstanding_interest'  => 'float',
        'outstanding_penalty'   => 'float',
        'interest_accrued_to'   => 'date',
        'interest_carried'      => 'float',
        'backdated_interest'    => 'boolean',
        'arrears_bf_since'      => 'date',
        'arrears_bf_as_at'      => 'date',
        'arrears_bf_amount'     => 'float',
        'installment_amount'    => 'float',
        'application_fee'       => 'float',
        'application_fee_rate'  => 'float',
        'management_fee'        => 'float',
        'management_fee_rate'   => 'float',
        'insurance_fee'         => 'float',
        'insurance_fee_rate'    => 'float',
        'disbursement_date'     => 'date',
        'maturity_date'         => 'date',
        'approved_at'           => 'datetime',
    ];

    public function client()
    {
        return $this->belongsTo(Client::class);
    }

    public function product()
    {
        return $this->belongsTo(LoanProduct::class, 'loan_product_id');
    }

    public function schedules()
    {
        return $this->hasMany(LoanSchedule::class)->orderBy('installment_no');
    }

    public function repayments()
    {
        return $this->hasMany(LoanRepayment::class)->orderBy('payment_date');
    }

    public function guarantors()
    {
        return $this->hasMany(LoanGuarantor::class);
    }

    public function comments()
    {
        return $this->hasMany(LoanComment::class)->latest();
    }

    public function approvedBy()
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    public function createdBy()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function feeSavingsAccount()
    {
        return $this->belongsTo(SavingsAccount::class, 'fee_savings_account_id');
    }

    public function getTotalFeesAttribute(): float
    {
        return $this->application_fee + $this->management_fee + $this->insurance_fee;
    }

    public function getTotalOutstandingAttribute(): float
    {
        return $this->outstanding_principal + $this->outstanding_interest + $this->outstanding_penalty;
    }

    public function getTotalPaidAttribute(): float
    {
        return $this->repayments()->sum('amount');
    }

    public function isOverdue(): bool
    {
        if ($this->status !== 'active') return false;
        return $this->schedules()
            ->where('due_date', '<', now()->toDateString())
            ->where('status', '!=', 'paid')
            ->exists();
    }

    /**
     * Locked-Up Loans (the old system's frozen NPL book) are tracked manually:
     * no schedule, no due dates, no further interest/penalty accrual. Repayments
     * just reduce outstanding_principal/outstanding_interest directly until the
     * loan closes.
     */
    /** Can take a repayment: active loans, Locked-Up loans (defaulted), and closed loans still owing a penalty brought forward. */
    public function acceptsRepayment(): bool
    {
        return $this->status === 'active'
            || ($this->isLockedUp() && $this->status === 'defaulted')
            || ($this->status === 'closed' && $this->penaltyStillOwed() > 0.005);
    }

    /** Penalty already charged and not paid: brought forward from the old system + charged on installments. */
    public function penaltyStillOwed(): float
    {
        return round(max(0, (float) $this->penalty_brought_forward)
            + (float) $this->schedules()->reorder()->selectRaw('COALESCE(SUM(GREATEST(penalty_charged - penalty_paid - penalty_waived, 0)), 0) as owed')->value('owed'), 2);   // reorder: the relation sorts by installment_no, which MySQL rejects next to SUM()
    }

    public function isLockedUp(): bool
    {
        return optional($this->product)->name === 'Locked-Up Loans';
    }

    /** Interest charged by hand on a Locked-Up loan (oldest first). */
    public function lockedUpCharges()
    {
        return $this->hasMany(LockedUpInterestCharge::class)->orderBy('charge_date')->orderBy('id');
    }

    public function interestCharges()
    {
        return $this->hasMany(LoanInterestCharge::class)->orderBy('to_date');
    }

    /** True once the loan is on day-based interest (charged by Run Loans on each due date). */
    public function isDayBasedInterest(): bool
    {
        return $this->interest_accrued_to !== null;
    }

    /** Flat loans charge the same interest every installment (not by days). Locked-Up loans are never flat-charged. */
    public function isFlatInterest(): bool
    {
        return $this->interest_method === 'flat' && !$this->isLockedUp();
    }

    /** Flat interest per installment: original principal × annual rate × months per installment ÷ 12. */
    public function flatPeriodInterest(): float
    {
        return round((float) $this->principal * (float) $this->interest_rate / 100 * self::stepMonthsFor($this->repayment_frequency) / 12, 2);
    }
}
