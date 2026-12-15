<?php

namespace App\Http\Controllers;

use App\Models\Task;
use App\Models\Employee;
use App\Models\Setting;
use Illuminate\Http\Request;
use App\Http\Requests\Task\StoreTaskRequest;
use App\Http\Requests\Task\UpdateTaskRequest;
use Illuminate\Support\Facades\Auth;
use Inertia\Inertia;
use App\Services\NotificationService;
use App\Notifications\TaskCompletedNotification;

class TaskController extends Controller
{
    public function index(Request $request)
    {
        $status = $request->query('status');
        $priority = $request->query('priority');
        $search = $request->query('search');
        $projectId = $request->query('project_id');

        $query = Task::with(['creator', 'assignments.employee', 'project', 'subtasks']);

        $user = Auth::user();
        if (!$user->isAdmin() && !$user->hasPermission('view-tasks')) {
            // Employees see tasks assigned to them OR tasks in projects they are members of
            $query->where(function ($q) use ($user) {
                $q->whereHas('assignments', function ($sq) use ($user) {
                    $sq->where('employee_id', $user->employee_id);
                })->orWhereHas('project.members', function ($sq) use ($user) {
                    $sq->where('employee_id', $user->employee_id);
                });
            });
        }

        // BelongsToCompany handles branch isolation.

        if ($search) {
            $query->where(function ($q) use ($search) {
                $q->where('title', 'like', "%{$search}%")
                    ->orWhere('description', 'like', "%{$search}%")
                    ->orWhere('category', 'like', "%{$search}%");
            });
        }

        $this->applyStatusFilter($query, $status);

        if ($priority) {
            $query->where('priority', $priority);
        }

        if ($projectId) {
            $query->where('project_id', $projectId);
        }

        $tasks = $query->latest()->paginate(10)->withQueryString();

        $projectsQuery = \App\Models\Project::query();
        if ($user && !$user->isAdmin() && !$user->hasPermission('view-tasks')) {
            $projectsQuery->whereHas('members', function ($q) use ($user) {
                $q->where('employee_id', $user->employee_id);
            });
        }
        $projects = $projectsQuery->get(['id', 'name']);

        $leadProjectIds = [];
        if ($user && $user->isEmployee() && $user->employee_id) {
            $leadProjectIds = \App\Models\ProjectMember::where('employee_id', $user->employee_id)
                ->where('role', 'lead')
                ->pluck('project_id')
                ->toArray();
        }

        return Inertia::render('Task/Index', [
            'tasks' => $tasks,
            'projects' => $projects,
            'status' => $status,
            'priority' => $priority,
            'search' => $search,
            'projectId' => $projectId,
            'userRole' => $user ? $user->role : 'guest',
            'leadProjectIds' => $leadProjectIds,
        ]);
    }

    public function create(Request $request)
    {
        $user = Auth::user();
        $projectId = $request->query('project_id');

        if (!$user->isAdmin() && !$user->hasPermission('create-tasks')) {
             // Check if project lead
             $isProjectLead = false;
             if ($projectId && $user->employee_id) {
                 $isProjectLead = \App\Models\ProjectMember::where('project_id', $projectId)
                    ->where('employee_id', $user->employee_id)
                    ->where('role', 'lead')
                    ->exists();
             }
             if (!$isProjectLead) {
                  abort(403, 'Unauthorized.');
             }
        }

        // BelongsToCompany handles isolation.
        $branches = \App\Models\Company::all(['id', 'name']);
        $employees = Employee::all(['id', 'name', 'company_id', 'employee_image']);
        $projects = \App\Models\Project::all(['id', 'name', 'branch_id']);
        if (!$user->isAdmin() && $user->employee_id) {
            $leadProjects = \App\Models\Project::withoutGlobalScope('company')
                ->whereHas('members', fn($q) => $q->where('employee_id', $user->employee_id)->where('role', 'lead'))
                ->get(['id', 'name', 'branch_id']);
            $projects = $projects->merge($leadProjects)->unique('id')->values();
        }
        $parentTasks = Task::whereNull('parent_id')->get(['id', 'title', 'project_id']);

        $companyId = $user->employee_id ? $user->employee->company_id : null;
        $settings = [
            'default_priority' => Setting::get('default_task_priority', 'medium', $companyId),
            'mail_configured' => $this->isMailConfigured(),
        ];

        return Inertia::render('Task/Create', [
            'branches' => $branches,
            'employees' => $employees,
            'projects' => $projects,
            'parentTasks' => $parentTasks,
            'selectedProjectId' => $request->query('project_id'),
            'selectedParentId' => $request->query('parent_id'),
            'settings' => $settings,
        ]);
    }

    public function store(StoreTaskRequest $request)
    {
        $validated = $request->validated();

        // Authorization is handled by StoreTaskRequest

        // Branch ID is already handled/validated, but let's double check preference
        if ($request->project_id) {
            $project = \App\Models\Project::withoutGlobalScope('company')->find($request->project_id);
            $validated['branch_id'] = $project?->branch_id ?: ($request->branch_id ?: ($user->employee?->company_id ?: null));
        } elseif ($request->branch_id) {
            $validated['branch_id'] = $request->branch_id;
        } else {
            $user = Auth::user();
            if ($user->employee_id) {
                $validated['branch_id'] = $user->employee->company_id;
            }
        }

        $validated['status'] = $validated['status'] ?? 'pending';
        if ($validated['status'] === 'blocked') {
            $validated['is_blocked'] = true;
            $validated['blocked_reason'] = $validated['blocked_reason'] ?? null;
        }
        $validated['created_by'] = Auth::id();

        $task = Task::create($validated);
        $this->logTaskActivity($task, Auth::user()->name . ' created this task');

        // Handle assignments
        if ($request->has('assigned_employee_ids')) {
            $taskId = $task->id;
            $newEmployeeIds = $request->assigned_employee_ids;

            \Illuminate\Support\Facades\DB::transaction(function () use ($task, $newEmployeeIds) {
                // Helper to check membership efficiently
                $projectId = $task->project_id;
                $projectMembers = $projectId ? \App\Models\ProjectMember::where('project_id', $projectId)->pluck('employee_id')->toArray() : [];

                foreach ($newEmployeeIds as $employeeId) {
                    // Check if already assigned (shouldn't happen in create, but good practice)
                    $exists = \App\Models\TaskAssignment::where('task_id', $task->id)
                        ->where('employee_id', $employeeId)
                        ->exists();

                    if ($exists)
                        continue;

                    // Check project membership and Auto-Add if missing
                    if ($projectId && !in_array($employeeId, $projectMembers)) {
                        \App\Models\ProjectMember::create([
                            'project_id' => $projectId,
                            'employee_id' => $employeeId,
                            'role' => 'member',
                            'assigned_date' => now(),
                        ]);
                        $projectMembers[] = $employeeId;
                    }

                    \App\Models\TaskAssignment::create([
                        'task_id' => $task->id,
                        'employee_id' => $employeeId,
                        'assigned_by' => Auth::id(),
                        'assigned_date' => now(),
                        'acceptance_status' => 'pending',
                    ]);

                    // Send notification
                    $this->notifyEmployee($employeeId, new \App\Notifications\TaskAssigned($task));
                }
            });
        }

        // Notify Management Stakeholders (Admins, HR, Managers)
        $creatorUser = Auth::user();
        \App\Services\NotificationService::notifyManagementStakeholders(
            new \App\Notifications\GenericHrNotification(
                'Task Created',
                "{$creatorUser->name} created task '{$task->title}' for " . count($request->assigned_employee_ids ?? []) . " assignee(s).",
                route('tasks.show', $task),
                'task_assigned'
            ),
            $task->branch_id,
            $task->department_id,
            $creatorUser->id
        );

        return redirect()->route('tasks.index')->with('success', 'Task created successfully!');
    }

    /**
     * Helper to notify employee
     */
    private function notifyEmployee($employeeId, $notification)
    {
        \App\Services\NotificationService::notifyEmployee($employeeId, $notification);
    }

    /**
     * Check if mail is configured
     */
    private function isMailConfigured()
    {
        return config('mail.mailers.smtp.host') && 
               config('mail.mailers.smtp.host') !== '127.0.0.1' && 
               config('mail.mailers.smtp.username');
    }

    public function show(Task $task)
    {
        $user = Auth::user();
        
        // BelongsToCompany handles branch isolation.
        if (!$user->isAdmin() && !$user->hasPermission('view-tasks')) {
            $isAssigned = $task->assignments()->where('employee_id', $user->employee_id)->exists();
            $isProjectMember = $task->project && $task->project->members()->where('employee_id', $user->employee_id)->exists();
            if (!$isAssigned && !$isProjectMember) {
                abort(403, 'Unauthorized access.');
            }
        }

        $task->load([
            'creator',
            'assignments.employee',
            'assignments.timers',
            'updates.employee',
            'comments.user',
            'project',
            'checklists',
            'subtasks'
        ]);

        $projectMemberRole = null;
        if ($user && $user->role === 'employee' && $user->employee_id && $task->project_id) {
            $member = \App\Models\ProjectMember::where('project_id', $task->project_id)
                ->where('employee_id', $user->employee_id)
                ->first();
            if ($member) {
                $projectMemberRole = $member->role;
            }
        }

        $companyId = $user->employee_id ? $user->employee->company_id : $task->branch_id;
        $settings = [
            'allow_rejection' => Setting::get('allow_task_rejection', true, $companyId),
        ];

        return Inertia::render('Task/Show', [
            'task' => $task,
            'userRole' => $user ? $user->role : 'guest',
            'projectMemberRole' => $projectMemberRole,
            'settings' => $settings,
        ]);
    }

    public function edit(Task $task)
    {
        $user = Auth::user();
        if (!$user->isAdmin() && !$user->hasPermission('manage-tasks')) {
             // Check if lead
             $isProjectLead = false;
             if ($task->project_id && $user->employee_id) {
                 $isProjectLead = \App\Models\ProjectMember::where('project_id', $task->project_id)
                    ->where('employee_id', $user->employee_id)
                    ->where('role', 'lead')
                    ->exists();
             }
             if (!$isProjectLead) {
                  abort(403, 'Unauthorized.');
             }
        }

        // BelongsToCompany handles branch isolation.
        $branches = \App\Models\Company::all(['id', 'name']);
        $employees = Employee::all(['id', 'name', 'company_id', 'employee_image']);
        $projects = \App\Models\Project::all(['id', 'name', 'branch_id']);
        $parentTasks = Task::whereNull('parent_id')
            ->where('id', '!=', $task->id)
            ->get(['id', 'title']);

        $task->load('assignments');

        return Inertia::render('Task/Edit', [
            'task' => $task,
            'branches' => $branches,
            'employees' => $employees,
            'projects' => $projects,
            'parentTasks' => $parentTasks,
            'userRole' => $user->role,
        ]);
    }

    public function update(UpdateTaskRequest $request, Task $task)
    {
        $user = Auth::user();
        if (!$user->isAdmin() && !$user->hasPermission('manage-tasks')) {
             $isProjectLead = false;
             if ($task->project_id && $user->employee_id) {
                 $isProjectLead = \App\Models\ProjectMember::where('project_id', $task->project_id)
                    ->where('employee_id', $user->employee_id)
                    ->where('role', 'lead')
                    ->exists();
             }
             if (!$isProjectLead) {
                  abort(403, 'Unauthorized.');
             }
        }

        $validated = $request->validated();

        // Authorization is handled by UpdateTaskRequest

        // Update branch_id if project changes or branch is explicitly set
        if ($request->has('project_id') && $request->project_id != $task->project_id) {
            if ($request->project_id) {
                $project = \App\Models\Project::withoutGlobalScope('company')->find($request->project_id);
                $validated['branch_id'] = $project?->branch_id ?: ($request->branch_id ?: ($user->employee?->company_id ?: null));
            } else {
                $validated['branch_id'] = $request->branch_id;
            }
        } elseif (!$request->project_id && $request->has('branch_id')) {
            $validated['branch_id'] = $request->branch_id;
        }

        $previousStatus = $task->is_blocked ? 'blocked' : $task->status;
        if (($validated['status'] ?? null) === 'blocked') {
            $validated['is_blocked'] = true;
        } elseif (!empty($validated['status'])) {
            $validated['is_blocked'] = false;
            $validated['blocked_reason'] = null;
        }

        $task->update($validated);
        $task->refresh();

        if ($task->status === 'completed') {
            $task->assignments()->where('status', '!=', 'cancelled')->update([
                'status' => 'completed',
                'progress_percentage' => 100,
                'completed_date' => now()->toDateString(),
            ]);
        } elseif ($task->status === 'cancelled') {
            $task->assignments()->where('status', '!=', 'completed')->update([
                'status' => 'cancelled',
            ]);
        } elseif ($task->status === 'in_progress') {
            $task->assignments()->where('status', 'pending')->update([
                'status' => 'in_progress',
                'acceptance_status' => 'accepted',
            ]);
        } elseif ($task->status === 'blocked') {
            $task->assignments()->whereNotIn('status', ['completed', 'cancelled'])->update([
                'status' => 'blocked',
            ]);
        }

        $currentStatus = $task->is_blocked ? 'blocked' : $task->status;
        if ($previousStatus !== $currentStatus) {
            $this->logTaskActivity(
                $task,
                Auth::user()->name . ' changed status from ' . $this->statusLabel($previousStatus) . ' to ' . $this->statusLabel($currentStatus)
                    . ($currentStatus === 'blocked' && $task->blocked_reason ? ': ' . $task->blocked_reason : '')
            );
        }

        // Handle assignments sync
        if ($request->has('assigned_employee_ids')) {
            $newEmployeeIds = $request->assigned_employee_ids;

            \Illuminate\Support\Facades\DB::transaction(function () use ($task, $newEmployeeIds) {
                // 1. Identify assignments to remove
                $assignmentsToRemove = $task->assignments()->whereNotIn('employee_id', $newEmployeeIds)->get();
                $skippedRemovalCount = 0;

                foreach ($assignmentsToRemove as $assignment) {
                    // Check if safe to delete
                    $hasStarted = $assignment->status !== 'pending' && $assignment->status !== 'cancelled';
                    $hasTimers = $assignment->timers()->exists();
                    $hasProgress = $assignment->progress_percentage > 0;

                    if ($hasStarted || $hasTimers || $hasProgress) {
                        $assignment->update([
                            'status' => 'cancelled',
                            'acceptance_status' => 'rejected', // or 'revoked'
                            'rejection_reason' => 'Assignment removed by manager'
                        ]);
                        // $skippedRemovalCount++; // Count if needed for warning, but maybe just log
                    } else {
                        $assignment->delete();
                    }
                }

                // 2. Identify new assignments to add
                // Helper to check membership efficiently
                $projectId = $task->project_id;
                $projectMembers = $projectId ? \App\Models\ProjectMember::where('project_id', $projectId)->pluck('employee_id')->toArray() : [];

                foreach ($newEmployeeIds as $employeeId) {
                    // Check if already exists (might have been kept)
                    $existingAssignment = \App\Models\TaskAssignment::where('task_id', $task->id)
                        ->where('employee_id', $employeeId)
                        ->first();

                    if ($existingAssignment) {
                        // If it was cancelled, reactivate it
                        if ($existingAssignment->status === 'cancelled') {
                            $existingAssignment->update(['status' => 'pending', 'acceptance_status' => 'pending']);
                            // Maybe notify again?
                        }
                        continue;
                    }

                    // Check project membership and Auto-Add if missing
                    if ($projectId && !in_array($employeeId, $projectMembers)) {
                        // Auto-add to project
                        \App\Models\ProjectMember::create([
                            'project_id' => $projectId,
                            'employee_id' => $employeeId,
                            'role' => 'member', // Default role
                            'assigned_date' => now(),
                        ]);
                        // Update local list to avoid query spam (though loop is usually small)
                        $projectMembers[] = $employeeId;
                    }

                    $assignment = \App\Models\TaskAssignment::create([
                        'task_id' => $task->id,
                        'employee_id' => $employeeId,
                        'assigned_by' => Auth::id(),
                        'assigned_date' => now(),
                        'acceptance_status' => 'pending',
                    ]);

                    // Send notification
                    $this->notifyEmployee($employeeId, new \App\Notifications\TaskAssigned($task));
                }
            });

            // Notify Management Stakeholders (Admins, HR, Managers)
            $updater = Auth::user();
            \App\Services\NotificationService::notifyManagementStakeholders(
                new \App\Notifications\GenericHrNotification(
                    'Task Updated',
                    "{$updater->name} updated task '{$task->title}'.",
                    route('tasks.show', $task),
                    'task_assigned'
                ),
                $task->branch_id,
                $task->department_id,
                $updater->id
            );

            return redirect()->route('tasks.show', $task)->with('success', 'Task updated successfully!');
        }

        // Notify Management Stakeholders on non-assignment updates
        $updater = Auth::user();
        \App\Services\NotificationService::notifyManagementStakeholders(
            new \App\Notifications\GenericHrNotification(
                'Task Updated',
                "{$updater->name} updated task '{$task->title}'.",
                route('tasks.show', $task),
                'task_assigned'
            ),
            $task->branch_id,
            $task->department_id,
            $updater->id
        );

        return redirect()->route('tasks.show', $task)->with('success', 'Task updated successfully!');
    }

    public function destroy(Task $task)
    {
        $user = Auth::user();
        if (!$user->isAdmin() && !$user->hasPermission('manage-tasks')) {
             $isProjectLead = false;
             if ($task->project_id && $user->employee_id) {
                 $isProjectLead = \App\Models\ProjectMember::where('project_id', $task->project_id)
                    ->where('employee_id', $user->employee_id)
                    ->where('role', 'lead')
                    ->exists();
             }
             if (!$isProjectLead) {
                  abort(403, 'Unauthorized.');
             }
        }

        // Soft Delete (handled by Model trait)
        $task->delete();
        return redirect()->route('tasks.index')->with('success', 'Task deleted successfully!');
    }

    public function acceptTask(Request $request, Task $task)
    {
        $user = Auth::user();
        $assignment = $task->assignments()->where('employee_id', $user->employee_id)->firstOrFail();

        $assignment->update([
            'acceptance_status' => 'accepted',
            'status' => 'in_progress'
        ]);

        if (in_array($task->status, ['pending', 'cancelled'], true) && !$task->is_blocked) {
            $task->update(['status' => 'in_progress']);
        }

        $this->logTaskActivity($task, Auth::user()->name . ' accepted the task');

        return back()->with('success', 'Task accepted successfully!');
    }

    public function rejectTask(Request $request, Task $task)
    {
        $user = Auth::user();
        $companyId = $user->employee_id ? $user->employee->company_id : null;

        $allowRejection = Setting::get('allow_task_rejection', true, $companyId);
        if (!$allowRejection) {
            return back()->with('error', 'Task rejection is not allowed by system settings.');
        }

        $request->validate(['rejection_reason' => 'required|string']);
        $assignment = $task->assignments()->where('employee_id', $user->employee_id)->firstOrFail();

        $assignment->update([
            'acceptance_status' => 'rejected',
            'rejection_reason' => $request->rejection_reason,
            'status' => 'cancelled'
        ]);

        $this->logTaskActivity($task, Auth::user()->name . ' rejected the task: ' . $request->rejection_reason);

        return back()->with('success', 'Task rejected.');
    }

    private function authorizeTaskModification(Task $task): void
    {
        $user = Auth::user();
        if ($user->isAdmin()) {
            return;
        }

        $empId = \App\Services\EmployeeAuthorizationService::getEmployeeIdForUser($user);
        $isAssigneeOrCreator = (int) $task->created_by === (int) $user->id
            || ($empId && $task->assignments()->where('employee_id', $empId)->exists());

        $hasBranchAccess = $user->canAccessCompany($task->branch_id)
            && ($user->isHR() || $user->isManager() || $user->hasPermission('manage-tasks') || $user->hasPermission('edit-tasks'));

        $isProjectLead = false;
        if ($task->project_id && $empId) {
            $isProjectLead = \App\Models\ProjectMember::where('project_id', $task->project_id)
                ->where('employee_id', $empId)
                ->where('role', 'lead')
                ->exists();
        }

        if (!$isAssigneeOrCreator && !$hasBranchAccess && !$isProjectLead) {
            abort(403, 'Unauthorized access to modify this task.');
        }
    }

    public function blockTask(Request $request, Task $task)
    {
        $this->authorizeTaskModification($task);
        $request->validate(['blocked_reason' => 'required|string|max:1000']);
        $task->update([
            'status' => 'blocked',
            'is_blocked' => true,
            'blocked_reason' => $request->blocked_reason
        ]);

        $task->assignments()->whereNotIn('status', ['completed', 'cancelled'])->update([
            'status' => 'blocked',
        ]);

        $this->logTaskActivity($task, Auth::user()->name . ' blocked the task: ' . $request->blocked_reason);

        return back()->with('success', 'Task marked as blocked.');
    }

    public function unblockTask(Task $task)
    {
        $this->authorizeTaskModification($task);
        $task->update([
            'status' => 'in_progress',
            'is_blocked' => false,
            'blocked_reason' => null
        ]);

        $task->assignments()->where('status', 'blocked')->update([
            'status' => 'in_progress',
        ]);

        $this->logTaskActivity($task, Auth::user()->name . ' unblocked the task');

        return back()->with('success', 'Task unblocked.');
    }

    public function startTimer(Request $request, Task $task)
    {
        $user = Auth::user();
        $assignment = $task->assignments()->where('employee_id', $user->employee_id)->firstOrFail();

        // Stop any running timers for this user
        \App\Models\TaskTimer::whereHas('assignment', function ($q) use ($user) {
            $q->where('employee_id', $user->employee_id);
        })->whereNull('end_time')->update(['end_time' => now()]);

        // Auto-update status
        if ($assignment->status === 'pending' || $assignment->status === 'cancelled') {
            $assignment->update([
                'status' => 'in_progress',
                'acceptance_status' => 'accepted' // Assume starting work implies acceptance
            ]);
        }

        \App\Models\TaskTimer::create([
            'task_assignment_id' => $assignment->id,
            'start_time' => now(),
        ]);

        return back()->with('success', 'Timer started.');
    }

    public function stopTimer(Request $request, Task $task)
    {
        $user = Auth::user();
        $assignment = $task->assignments()->where('employee_id', $user->employee_id)->firstOrFail();

        $timer = $assignment->timers()->whereNull('end_time')->firstOrFail();
        $endTime = now();
        $duration = (int) round($endTime->diffInMinutes($timer->start_time, true));

        $timer->update([
            'end_time' => $endTime,
            'duration_minutes' => $duration
        ]);

        return back()->with('success', 'Timer stopped. Duration: ' . $duration . ' mins');
    }

    public function addChecklistItem(Request $request, Task $task)
    {
        $this->authorizeTaskModification($task);
        $request->validate(['item_text' => 'required|string|max:255']);
        $task->checklists()->create(['item_text' => $request->item_text]);
        return back()->with('success', 'Checklist item added.');
    }

    public function toggleChecklistItem(Request $request, \App\Models\TaskChecklist $item)
    {
        $item->loadMissing('task');
        if ($item->task) {
            $this->authorizeTaskModification($item->task);
        } elseif (!Auth::user()->isAdmin()) {
            abort(403, 'Unauthorized access.');
        }
        $item->update(['is_completed' => !$item->is_completed]);
        return back()->with('success', 'Checklist item updated.');
    }

    public function requestExtension(Request $request, Task $task)
    {
        $request->validate([
            'extension_request_date' => 'required|date|after:today',
            'extension_reason' => 'required|string|max:2000',
        ]);

        $user = Auth::user();
        $assignment = $task->assignments()->where('employee_id', $user->employee_id)->firstOrFail();

        $assignment->update([
            'extension_request_date' => $request->extension_request_date,
            'extension_reason' => $request->extension_reason
        ]);

        $this->logTaskActivity($task, Auth::user()->name . ' requested an extension to ' . $request->extension_request_date . ': ' . $request->extension_reason);

        return back()->with('success', 'Extension request submitted.');
    }

    public function addComment(Request $request, Task $task)
    {
        $this->authorizeTaskModification($task);

        $request->validate([
            'comment' => 'nullable|string|max:2000|required_without:file',
            'file' => 'nullable|file|mimes:jpg,jpeg,png,webp,pdf,doc,docx,txt,zip|max:10240|required_without:comment',
        ]);

        $filePath = null;
        $fileName = null;

        if ($request->hasFile('file')) {
            $filePath = $request->file('file')->store('task_attachments', 'public');
            $fileName = $request->file('file')->getClientOriginalName();
        }

        $commentText = trim((string) $request->input('comment', ''));
        if ($commentText === '') {
            $commentText = $fileName ? 'Uploaded a file' : '';
        }

        $comment = $task->comments()->create([
            'user_id' => Auth::id(),
            'comment' => $commentText,
            'file_path' => $filePath,
            'file_name' => $fileName,
        ]);

        // Notify assigned employees and task creator
        $currentUserId = Auth::id();
        $notifiableUsers = collect();

        // 1. Task creator
        if ($task->created_by && $task->created_by !== $currentUserId) {
            $creator = \App\Models\User::find($task->created_by);
            if ($creator) {
                $notifiableUsers->push($creator);
            }
        }

        // 2. Assigned employees
        $task->loadMissing('assignments.employee.user');
        foreach ($task->assignments as $assignment) {
            $assignedUser = $assignment->employee?->user;
            if ($assignedUser && $assignedUser->id !== $currentUserId) {
                $notifiableUsers->push($assignedUser);
            }
        }

        $notifiableUsers = $notifiableUsers->unique('id');
        foreach ($notifiableUsers as $targetUser) {
            try {
                $targetUser->notify(new \App\Notifications\TaskCommentNotification($task, Auth::user(), $commentText));
            } catch (\Throwable $e) {
                \Illuminate\Support\Facades\Log::warning('Task comment notification failed: ' . $e->getMessage());
            }
        }

        return back()->with('success', 'Comment added successfully.');
    }

    public function myTasks(Request $request)
    {
        $user = Auth::user();
        if (!$user || $user->role !== 'employee' || !$user->employee_id) {
            abort(403, 'Unauthorized access.');
        }

        $status = $request->query('status');
        $priority = $request->query('priority');

        $query = Task::with([
            'creator',
            'project',
            'assignments' => function ($q) use ($user) {
                $q->where('employee_id', $user->employee_id);
            },
            'subtasks'
        ])
            ->whereHas('assignments', function ($q) use ($user) {
                $q->where('employee_id', $user->employee_id);
            });

        $this->applyStatusFilter($query, $status);

        if ($priority) {
            $query->where('priority', $priority);
        }

        $tasks = $query->latest()->paginate(10)->withQueryString();

        return Inertia::render('Task/MyTasks', [
            'tasks' => $tasks,
            'status' => $status,
            'priority' => $priority,
        ]);
    }

    public function updateProgress(Request $request, Task $task)
    {
        $request->validate([
            'progress_percentage' => 'required|integer|min:0|max:100',
        ]);

        $user = Auth::user();
        $assignment = $task->assignments()->where('employee_id', $user->employee_id)->firstOrFail();

        $percentage = (int) $request->progress_percentage;
        $assignment->update([
            'progress_percentage' => $percentage,
            'status' => $percentage === 100 ? 'completed' : 'in_progress',
            'acceptance_status' => 'accepted',
            'completed_date' => $percentage === 100 ? now()->toDateString() : null,
        ]);

        $this->rollUpTaskStatus($task);
        $this->logTaskActivity($task, Auth::user()->name . ' updated progress to ' . $percentage . '%');

        return back()->with('success', 'Progress updated successfully!');
    }

    public function completeTask(Request $request, Task $task)
    {
        $user = Auth::user();
        $companyId = $user->employee_id ? $user->employee->company_id : null;

        $requireNotes = Setting::get('require_completion_notes', false, $companyId);
        if ($requireNotes && empty($request->notes)) {
            return back()->with('error', 'Completion notes are required.');
        }

        $assignment = $task->assignments()->where('employee_id', $user->employee_id)->firstOrFail();

        // Check if time tracking is mandatory
        $timeTrackingMandatory = Setting::get('time_tracking_mandatory', false, $companyId);
        if ($timeTrackingMandatory) {
            $hasTimeLogged = $assignment->timers()->whereNotNull('end_time')->exists();
            if (!$hasTimeLogged) {
                return back()->with('error', 'Time tracking is mandatory. Please log some time before completing the task.');
            }
        }

        $assignment->update([
            'progress_percentage' => 100,
            'status' => 'completed',
            'completed_date' => now()->toDateString(),
        ]);

        $this->rollUpTaskStatus($task);
        $this->logTaskActivity($task, Auth::user()->name . ' marked the task as Completed');

        // Real-time Notification dispatch:
        // - Admin (receives notifications across all branches)
        // - HR (strictly same branch / company)
        // - Manager (strictly same branch / reporting & dept managers)
        $employee = $user->employee ?: ($user->employee_id ? Employee::find($user->employee_id) : null);
        NotificationService::notifyApprovers(
            $employee,
            new TaskCompletedNotification($task, $employee, $request->notes),
            $user->id
        );

        // Also notify the task creator if creator is another user
        if ($task->created_by && $task->created_by !== $user->id) {
            $creator = \App\Models\User::find($task->created_by);
            if ($creator) {
                try {
                    $creator->notify(new TaskCompletedNotification($task, $employee, $request->notes));
                } catch (\Throwable $e) {
                    \Illuminate\Support\Facades\Log::warning('Task complete notification to creator failed: ' . $e->getMessage());
                }
            }
        }

        return back()->with('success', 'Task marked as completed!');
    }

    public function updateStatus(Request $request, Task $task)
    {
        $request->validate([
            'status' => 'required|in:pending,in_progress,completed,cancelled,blocked',
            'blocked_reason' => 'nullable|string|max:1000',
        ]);

        if ($request->status === 'blocked' && !$request->filled('blocked_reason') && !$task->blocked_reason) {
            return back()->withErrors(['blocked_reason' => 'A reason is required to block a task.']);
        }

        $this->authorizeTaskModification($task);

        $previous = $task->is_blocked ? 'blocked' : $task->status;
        $status = $request->status;

        if ($status === 'blocked') {
            $task->update([
                'status' => 'blocked',
                'is_blocked' => true,
                'blocked_reason' => $request->blocked_reason ?: $task->blocked_reason,
            ]);
            $task->assignments()->whereNotIn('status', ['completed', 'cancelled'])->update([
                'status' => 'blocked',
            ]);
        } else {
            $task->update([
                'status' => $status,
                'is_blocked' => false,
                'blocked_reason' => null,
            ]);

            if ($status === 'completed') {
                $task->assignments()->where('status', '!=', 'cancelled')->update([
                    'status' => 'completed',
                    'progress_percentage' => 100,
                    'completed_date' => now()->toDateString(),
                ]);
            } elseif ($status === 'cancelled') {
                $task->assignments()->where('status', '!=', 'completed')->update([
                    'status' => 'cancelled',
                ]);
            } elseif ($status === 'in_progress') {
                $task->assignments()->whereIn('status', ['pending', 'blocked'])->update([
                    'status' => 'in_progress',
                    'acceptance_status' => 'accepted',
                ]);
            } elseif ($status === 'pending') {
                $task->assignments()->whereIn('status', ['blocked'])->update([
                    'status' => 'pending',
                ]);
            }
        }

        if ($previous !== $status) {
            $this->logTaskActivity(
                $task,
                Auth::user()->name . ' changed status from ' . $this->statusLabel($previous) . ' to ' . $this->statusLabel($status)
                    . ($status === 'blocked' && $task->blocked_reason ? ': ' . $task->blocked_reason : '')
            );
        }

        return back()->with('success', 'Task status updated.');
    }

    private function applyStatusFilter($query, ?string $status): void
    {
        if (!$status) {
            return;
        }

        if ($status === 'blocked') {
            $query->where(function ($q) {
                $q->where('status', 'blocked')->orWhere('is_blocked', true);
            });
            return;
        }

        $query->where('status', $status)->where(function ($q) {
            $q->where('is_blocked', false)->orWhereNull('is_blocked');
        });
    }

    private function statusLabel(?string $status): string
    {
        return match ($status) {
            'in_progress' => 'Progress',
            'completed' => 'Completed',
            'cancelled' => 'Cancelled',
            'blocked' => 'Blocked',
            default => 'Pending',
        };
    }

    private function logTaskActivity(Task $task, string $text, ?array $attachments = null): void
    {
        $user = Auth::user();
        $task->updates()->create([
            'employee_id' => $user?->employee_id,
            'update_text' => $text,
            'attachments' => $attachments,
            'update_date' => now(),
        ]);
    }

    private function rollUpTaskStatus(Task $task): void
    {
        $task->refresh();
        if ($task->is_blocked || $task->status === 'blocked') {
            return;
        }

        $statuses = $task->assignments()->pluck('status');
        if ($statuses->isEmpty()) {
            return;
        }

        $active = $statuses->reject(fn ($status) => $status === 'cancelled');
        if ($active->isEmpty()) {
            $next = 'cancelled';
        } elseif ($active->every(fn ($status) => $status === 'completed')) {
            $next = 'completed';
        } elseif ($active->contains(fn ($status) => in_array($status, ['in_progress', 'completed', 'blocked'], true))) {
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
