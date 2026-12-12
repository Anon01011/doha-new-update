<?php

namespace App\Http\Controllers;

use App\Models\TaskAssignment;
use App\Models\Task;
use App\Models\Employee;
use Illuminate\Http\Request;
use Inertia\Inertia;

class TaskAssignmentController extends Controller
{
    public function index(Request $request)
    {
        $taskId = $request->query('task_id');
        $status = $request->query('status');

        $query = TaskAssignment::with(['task', 'employee', 'assigner']);

        // Multi-tenancy scoping
        $user = auth()->user();
        $canManage = $user->isAdmin() || $user->isHR() || $user->isManager() || $user->hasPermission('manage-tasks') || $user->hasPermission('view-tasks');

        if (!$user->isAdmin()) {
            if (!$canManage) {
                $empId = \App\Services\EmployeeAuthorizationService::getEmployeeIdForUser($user);
                $query->where('employee_id', $empId ?: -1);
            } else {
                $assignedIds = $user->getAssignedCompanyIds();
                if ($assignedIds->isNotEmpty()) {
                    $query->whereHas('employee', function ($q) use ($assignedIds) {
                        $q->whereIn('company_id', $assignedIds);
                    });
                } else {
                    $query->whereRaw('1 = 0');
                }
            }
        } elseif ($user->isAdmin() && $request->has('company_id')) {
            $query->whereHas('employee', function ($q) use ($request) {
                $q->where('company_id', $request->company_id);
            });
        }

        if ($taskId) {
            $query->where('task_id', $taskId);
        }

        if ($status) {
            $query->where('status', $status);
        }

        $assignments = $query->latest()->paginate(10)->withQueryString();

        return Inertia::render('Task/Assignments', [
            'assignments' => $assignments,
            'taskId' => $taskId,
            'status' => $status,
            'userRole' => $user->role,
        ]);
    }

    public function create(Request $request)
    {
        $user = auth()->user();
        if (!$user->isAdmin() && !$user->isHR() && !$user->isManager() && !$user->hasPermission('manage-tasks') && !$user->hasPermission('assign-tasks')) {
            abort(403, 'Unauthorized access.');
        }

        $taskId = $request->query('task_id');
        $tasksQuery = Task::query();
        $employeesQuery = Employee::query();
        $branches = $user->isAdmin() ? \App\Models\Company::orderBy('name')->get(['id', 'name']) : [];

        if (!$user->isAdmin()) {
            $assignedIds = $user->getAssignedCompanyIds();
            if ($assignedIds->isNotEmpty()) {
                $tasksQuery->whereIn('branch_id', $assignedIds);
                $employeesQuery->whereIn('company_id', $assignedIds);
            } else {
                $tasksQuery->whereRaw('1 = 0');
                $employeesQuery->whereRaw('1 = 0');
            }
        }

        $tasks = $tasksQuery->orderBy('title')->get(['id', 'title', 'project_id', 'branch_id']);
        $employees = $employeesQuery->orderBy('name')->get(['id', 'name', 'employee_code', 'company_id', 'designation', 'employee_image']);

        return Inertia::render('Task/Assign', [
            'tasks' => $tasks,
            'employees' => $employees,
            'branches' => $branches,
            'selectedTaskId' => $taskId,
            'userRole' => $user->role,
        ]);
    }

    public function store(Request $request)
    {
        $user = auth()->user();
        if (!$user->isAdmin() && !$user->isHR() && !$user->isManager() && !$user->hasPermission('manage-tasks') && !$user->hasPermission('assign-tasks')) {
            abort(403, 'Unauthorized access.');
        }

        $validated = $request->validate([
            'task_id' => 'required|exists:tasks,id',
            'employee_ids' => 'required|array|min:1',
            'employee_ids.*' => 'exists:employees,id',
            'remarks' => 'nullable|string|max:2000',
        ]);

        $task = Task::with('project.members')->findOrFail($validated['task_id']);

        // Multi-tenancy check
        if (!$user->isAdmin() && !$user->canAccessCompany($task->branch_id)) {
            abort(403, 'Unauthorized access to this task.');
        }

        if (!$user->isAdmin()) {
            $assignedIds = $user->getAssignedCompanyIds();
            $subordinateIds = \App\Services\EmployeeAuthorizationService::getSubordinateEmployeeIds($user, true);
            $foreignCount = Employee::withoutGlobalScope('company')
                ->whereIn('id', $validated['employee_ids'])
                ->where(function ($q) use ($assignedIds, $subordinateIds) {
                    $q->whereNotIn('company_id', $assignedIds);
                    if ($subordinateIds->isNotEmpty()) {
                        $q->whereNotIn('id', $subordinateIds);
                    }
                })
                ->count();
            if ($foreignCount > 0) {
                abort(403, 'Unauthorized. Cannot assign employees from another branch.');
            }
        }

        $assignedCount = 0;
        $errors = [];

        foreach ($validated['employee_ids'] as $employeeId) {
            // Check if already assigned
            $exists = TaskAssignment::where('task_id', $task->id)
                ->where('employee_id', $employeeId)
                ->exists();

            if ($exists) {
                $employeeName = Employee::find($employeeId)?->name ?? 'Employee';
                $errors[] = "$employeeName is already assigned to this task.";
                continue;
            }

            // Check or Auto-Add project membership
            if ($task->project_id) {
                $isMember = $task->project->members->contains('employee_id', $employeeId);

                if (!$isMember) {
                    // Auto-add to project
                    \App\Models\ProjectMember::create([
                        'project_id' => $task->project_id,
                        'employee_id' => $employeeId,
                        'role' => 'member',
                        'assigned_date' => now(),
                    ]);
                    // Refresh relation if needed for subsequent checks, but local var $isMember is just for this check
                    // We don't need to refresh $task->project->members for the next iteration unless we re-fetch, 
                    // but simple create is enough.
                }
            }

            $assignment = TaskAssignment::create([
                'task_id' => $validated['task_id'],
                'employee_id' => $employeeId,
                'assigned_by' => auth()->id(),
                'assigned_date' => now()->toDateString(),
                'status' => 'pending',
                'progress_percentage' => 0,
                'remarks' => $validated['remarks'] ?? null,
            ]);

            $assignedCount++;

            // Notify employee
            $employee = Employee::find($employeeId);
            if ($employee && $employee->user) {
                try {
                    $employee->user->notify(new \App\Notifications\TaskAssigned($task));
                } catch (\Exception $e) {
                    \Illuminate\Support\Facades\Log::error("Notification failed for user {$employee->id}: " . $e->getMessage());
                }
            }
        }

        if (count($errors) > 0) {
            $message = "$assignedCount employees assigned. Errors: " . implode(' ', $errors);
            return redirect()->route('task-assignments.index', ['task_id' => $validated['task_id']])
                ->with($assignedCount > 0 ? 'warning' : 'error', $message);
        }

        return redirect()->route('task-assignments.index', ['task_id' => $validated['task_id']])
            ->with('success', 'Task assignments created successfully and employees notified!');
    }

    public function update(Request $request, TaskAssignment $assignment)
    {
        $validated = $request->validate([
            'status' => 'required|in:pending,in_progress,completed,cancelled,blocked',
            'progress_percentage' => 'nullable|integer|min:0|max:100',
            'remarks' => 'nullable|string|max:2000',
        ]);

        $user = auth()->user();
        $assignment->loadMissing('employee');
        $userEmpId = \App\Services\EmployeeAuthorizationService::getEmployeeIdForUser($user);
        $canManage = $user->isAdmin() || $user->isHR() || $user->isManager() || $user->hasPermission('manage-tasks') || $user->hasPermission('assign-tasks');

        if (!$canManage) {
            if (!$userEmpId || (int) $assignment->employee_id !== (int) $userEmpId) {
                abort(403, 'Unauthorized. You may only update your own task assignments.');
            }
        } elseif (!$user->isAdmin() && !$user->canAccessCompany($assignment->employee?->company_id)) {
            abort(403, 'Unauthorized access to assignment of another branch.');
        }

        if (!$user->isAdmin() && $user->employee_id && $assignment->employee->company_id != $user->employee->company_id) {
            abort(403, 'Unauthorized access.');
        }

        if ($validated['status'] === 'completed' && !$assignment->completed_date) {
            $validated['completed_date'] = now()->toDateString();
            $validated['progress_percentage'] = 100;
        }

        $assignment->update($validated);
        $assignment->loadMissing('task');

        if ($assignment->task) {
            $task = $assignment->task;
            if ($validated['status'] === 'blocked') {
                $task->update([
                    'status' => 'blocked',
                    'is_blocked' => true,
                ]);
            } elseif (!$task->is_blocked) {
                $statuses = $task->assignments()->pluck('status');
                $active = $statuses->reject(fn ($item) => $item === 'cancelled');
                if ($active->isEmpty()) {
                    $next = 'cancelled';
                } elseif ($active->every(fn ($item) => $item === 'completed')) {
                    $next = 'completed';
                } elseif ($active->contains(fn ($item) => in_array($item, ['in_progress', 'completed', 'blocked'], true))) {
                    $next = 'in_progress';
                } else {
                    $next = 'pending';
                }
                $task->update([
                    'status' => $next,
                    'is_blocked' => false,
                    'blocked_reason' => null,
                ]);
            }
        }

        return redirect()->back()->with('success', 'Assignment updated successfully!');
    }

    public function destroy(TaskAssignment $assignment)
    {
        $user = auth()->user();
        // Regular employees cannot delete assignments unless they assigned it
        if ($user->isEmployee() && $assignment->assigned_by !== $user->id) {
            abort(403, 'Unauthorized. Regular employees cannot delete task assignments.');
        }

        if (!$user->isAdmin() && $user->employee_id && $assignment->employee->company_id != $user->employee->company_id) {
            abort(403, 'Unauthorized access.');
        }

        $assignment->delete();
        return redirect()->back()->with('success', 'Assignment deleted successfully!');
    }
}
