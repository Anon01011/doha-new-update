<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use App\Traits\Auditable;
use App\Models\Company;
use App\Models\User;
use App\Models\Task;

use Illuminate\Database\Eloquent\SoftDeletes;

class Project extends Model
{
    use Auditable, SoftDeletes, \App\Traits\BelongsToCompany;
    protected $fillable = [
        'name',
        'description',
        'status',
        'visibility',
        'budget',
        'priority',
        'category',
        'tags',
        'start_date',
        'end_date',
        'branch_id',
        'created_by',
    ];

    protected $casts = [
        'start_date' => 'date:Y-m-d',
        'end_date' => 'date:Y-m-d',
        'budget' => 'decimal:2',
        'tags' => 'array',
    ];

    public function branch()
    {
        return $this->belongsTo(Company::class, 'branch_id');
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function tasks()
    {
        return $this->hasMany(Task::class);
    }

    public function members()
    {
        return $this->hasMany(ProjectMember::class);
    }

    /**
     * Resolve project within the active BelongsToCompany scope, or if the
     * authenticated user is explicitly a project member / creator.
     */
    public function resolveRouteBinding($value, $field = null)
    {
        $column = $field ?? $this->getRouteKeyName();
        $scoped = $this->where($column, $value)->first();
        if ($scoped) {
            return $scoped;
        }

        $user = \Illuminate\Support\Facades\Auth::user();
        if ($user) {
            $empId = \App\Services\EmployeeAuthorizationService::getEmployeeIdForUser($user);
            $memberRecord = $this->withoutGlobalScope('company')
                ->where($column, $value)
                ->where(function ($q) use ($user, $empId) {
                    $q->where('created_by', $user->id);
                    if ($empId) {
                        $q->orWhereHas('members', fn($m) => $m->where('employee_id', $empId));
                    }
                })
                ->first();
            if ($memberRecord) {
                return $memberRecord;
            }
        }

        abort(404);
    }
}
