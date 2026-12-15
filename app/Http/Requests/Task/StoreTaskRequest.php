<?php

namespace App\Http\Requests\Task;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Auth;
use App\Models\Setting;

class StoreTaskRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        $user = Auth::user();
        if (!$user) {
            return false;
        }

        if ($user->isAdmin()) {
            return true;
        }

        $projectId = $this->input('project_id');
        if ($user->isHR() || $user->isManager() || $user->hasPermission('manage-tasks') || $user->hasPermission('create-tasks')) {
            $branchId = $this->input('branch_id');
            if ($branchId && !$user->canAccessCompany($branchId)) {
                return false;
            }
            if ($projectId) {
                $project = \App\Models\Project::withoutGlobalScope('company')->find($projectId);
                if ($project && $project->branch_id && !$user->canAccessCompany($project->branch_id)) {
                    $empId = \App\Services\EmployeeAuthorizationService::getEmployeeIdForUser($user);
                    $isLead = $empId && \App\Models\ProjectMember::where('project_id', $projectId)
                        ->where('employee_id', $empId)
                        ->where('role', 'lead')
                        ->exists();
                    if (!$isLead) {
                        return false;
                    }
                }
            }
            return true;
        }

        $empId = \App\Services\EmployeeAuthorizationService::getEmployeeIdForUser($user);
        if ($projectId && $empId) {
            return \App\Models\ProjectMember::where('project_id', $projectId)
                ->where('employee_id', $empId)
                ->where('role', 'lead')
                ->exists();
        }

        return false;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, \Illuminate\Contracts\Validation\ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'project_id' => 'nullable|exists:projects,id',
            'parent_id' => 'nullable|exists:tasks,id',
            'branch_id' => 'nullable|required_without:project_id|exists:companies,id',
            'title' => 'required|string|max:255',
            'description' => 'nullable|string',
            'priority' => 'required|in:low,medium,high,urgent',
            'status' => 'nullable|in:pending,in_progress,completed,cancelled,blocked',
            'blocked_reason' => 'nullable|string|max:1000',
            'due_date' => 'required|date',
            'estimated_hours' => 'nullable|numeric',
            'category' => 'nullable|string|max:255',
            'tags' => 'nullable|array',
            'is_recurring' => 'nullable|boolean',
            'recurrence_pattern' => 'nullable|string',
            'assigned_employee_ids' => 'nullable|array',
            'assigned_employee_ids.*' => 'exists:employees,id',
        ];
    }

    protected function prepareForValidation()
    {
        $user = Auth::user();
        $companyId = $user->employee_id ? $user->employee->company_id : null;

        if (!$this->has('priority')) {
            $this->merge([
                'priority' => Setting::get('default_task_priority', 'medium', $companyId),
            ]);
        }
    }
}
