<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class LoanInstallment extends Model
{
    protected $fillable = [
        'loan_id',
        'installment_number',
        'due_date',
        'amount',
        'paid_amount',
        'paid_date',
        'status',
        'late_fee',
        'remarks',
    ];

    protected $casts = [
        'installment_number' => 'integer',
        'due_date' => 'date:Y-m-d',
        'amount' => 'decimal:2',
        'paid_amount' => 'decimal:2',
        'paid_date' => 'date:Y-m-d',
        'late_fee' => 'decimal:2',
    ];

    protected static function booted()
    {
        static::addGlobalScope('loan_company', function ($query) {
            if (app()->runningInConsole() || !\Illuminate\Support\Facades\Auth::hasUser()) {
                return;
            }

            $user = \Illuminate\Support\Facades\Auth::user();
            if ($user && !$user->isAdmin()) {
                $query->whereHas('loan');
            }
        });
    }

    public function loan()
    {
        return $this->belongsTo(Loan::class);
    }
}


