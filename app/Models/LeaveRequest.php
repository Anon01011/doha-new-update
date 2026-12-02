<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use App\Traits\Auditable;
use Carbon\Carbon;
use App\Models\User;

class LeaveRequest extends Model
{
    use Auditable, \App\Traits\BelongsToCompany;
    protected $fillable = [
        'employee_id',
        'company_id',
        'leave_type_id',
        'start_date',
        'end_date',
        'days_requested',
        'reason',
        'status',
        'manager_approval_status',
        'hr_approval_status',
        'approved_by',
        'approved_at',
        'manager_id',
        'manager_approved_at',
        'manager_approved_by',
        'hr_approved_by',
        'hr_approved_at',
        'rejection_reason',
        'rejection_reason_manager',
        'rejection_reason_hr',
        'rejected_by',
        'rejected_at',
        'approval_remarks',
        'attachment',
        'attachment_original_name',
    ];

    protected $appends = ['number_of_days', 'attachment_url'];

    protected $casts = [
        'start_date' => 'date:Y-m-d',
        'end_date' => 'date:Y-m-d',
        'days_requested' => 'decimal:2',
        'manager_approved_at' => 'datetime',
        'hr_approved_at' => 'datetime',
        'approved_at' => 'datetime',
        'rejected_at' => 'datetime',
    ];
    public function resolveRouteBinding($value, $field = null)
    {
        return $this->where($field ?? $this->getRouteKeyName(), $value)
            ->firstOrFail();
    }


    public function getAttachmentUrlAttribute()
    {
        return $this->attachment ? asset('storage/' . $this->attachment) : null;
    }

    public function getNumberOfDaysAttribute()
    {
        if (!is_null($this->days_requested) && (float)$this->days_requested > 0) {
            return (float) $this->days_requested;
        }

        if ($this->start_date && $this->end_date) {
            $start = Carbon::parse($this->start_date);
            $end = Carbon::parse($this->end_date);
            return $start->diffInDays($end) + 1;
        }

        return 0;
    }

    public function employee()
    {
        return $this->belongsTo(Employee::class);
    }

    public function leaveType()
    {
        return $this->belongsTo(LeaveType::class);
    }

    public function approver()
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    public function rejector()
    {
        return $this->belongsTo(User::class, 'rejected_by');
    }

    public function manager()
    {
        return $this->belongsTo(Employee::class, 'manager_id');
    }

    public function managerApprover()
    {
        return $this->belongsTo(User::class, 'manager_approved_by');
    }

    public function hrApprover()
    {
        return $this->belongsTo(User::class, 'hr_approved_by');
    }

    public function scopePending($query)
    {
        return $query->where('status', 'pending');
    }

    public function scopeApproved($query)
    {
        return $query->where('status', 'approved');
    }

    public function scopeRejected($query)
    {
        return $query->where('status', 'rejected');
    }
}
