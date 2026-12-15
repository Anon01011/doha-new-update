<?php

namespace App\Http\Requests\Task;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Auth;

class UpdateTaskRequest extends FormRequest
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

        $task = $this->route('task');
        if ($user->isHR() || $user->isManager() || $user->hasPermission('manage-tasks') || $user->hasPermission('edit-tasks')) {
            return !$task || $user->canAccessCompany($task->branch_id);
        }

        $empId = \App\Services\EmployeeAuthorizationService::getEmployeeIdForUser($user);
        if ($task && $task->project_id && $empId) {
            return \App\Models\ProjectMember::where('project_id', $task->project_id)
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
            'status' => 'required|in:pending,in_progress,completed,cancelled,blocked',
            'due_date' => 'required|date',
            'estimated_hours' => 'nullable|numeric',
            'category' => 'nullable|string|max:255',
            'tags' => 'nullable|array',
            'is_blocked' => 'nullable|boolean',
            'blocked_reason' => 'nullable|string',
            'is_recurring' => 'nullable|boolean',
            'recurrence_pattern' => 'nullable|string',
            'assigned_employee_ids' => 'nullable|array',
            'assigned_employee_ids.*' => 'exists:employees,id',
        ];
    }
}
