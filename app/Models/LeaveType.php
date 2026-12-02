<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class LeaveType extends Model
{
    protected $fillable = [
        'name',
        'code',
        'company_id',
        'max_days_per_year',
        'min_notice_days',
        'carry_forward_allowed',
        'carry_forward_max_days',
        'requires_approval',
        'requires_attachment',
        'is_paid',
        'description',
        'is_active',
    ];

    protected $casts = [
        'max_days_per_year' => 'integer',
        'min_notice_days' => 'integer',
        'carry_forward_allowed' => 'boolean',
        'carry_forward_max_days' => 'integer',
        'requires_approval' => 'boolean',
        'requires_attachment' => 'boolean',
        'is_paid' => 'boolean',
        'is_active' => 'boolean',
    ];

    public function leaveRequests()
    {
        return $this->hasMany(LeaveRequest::class);
    }

    public function leaveBalances()
    {
        return $this->hasMany(LeaveBalance::class);
    }

    public function company()
    {
        return $this->belongsTo(Company::class);
    }

    protected static function booted()
    {
        static::addGlobalScope('company', function ($query) {
            if (app()->runningInConsole() || !\Illuminate\Support\Facades\Auth::hasUser()) {
                return;
            }

            $user = \Illuminate\Support\Facades\Auth::user();
            if (!$user || $user->isAdmin()) {
                return;
            }

            $assignedCompanyIds = $user->getAssignedCompanyIds();

            if ($assignedCompanyIds->isNotEmpty()) {
                // Allow leave types belonging to the user's assigned companies OR global leave types (null company_id)
                $query->where(function ($q) use ($assignedCompanyIds) {
                    $q->whereIn('leave_types.company_id', $assignedCompanyIds)
                        ->orWhereNull('leave_types.company_id');
                });
            } else {
                // Non-admin without assigned company may only see global leave types
                $query->whereNull('leave_types.company_id');
            }
        });
    }
}
