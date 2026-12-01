<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** A penalty waived on a loan (installment penalties forgiven; no journal). */
class LoanPenaltyWaiver extends Model
{
    protected $fillable = ['loan_id', 'waive_date', 'amount', 'reason', 'lines', 'status', 'created_by', 'reversed_at', 'reversed_by'];

    protected $casts = [
        'waive_date'  => 'date',
        'amount'      => 'float',
        'lines'       => 'array',
        'reversed_at' => 'datetime',
    ];

    public function loan()
    {
        return $this->belongsTo(Loan::class);
    }

    public function createdBy()
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
