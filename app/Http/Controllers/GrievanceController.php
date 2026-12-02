<?php

namespace App\Http\Controllers;

use App\Models\Grievance;
use App\Models\Employee;
use App\Models\User;
use App\Models\Setting;
use Illuminate\Http\Request;
use Inertia\Inertia;

class GrievanceController extends Controller
{
    public function index(Request $request)
    {
        $status = $request->query('status');
        $priority = $request->query('priority');
        $search = $request->query('search');
        $query = Grievance::with('employee', 'assignee');

        $user = auth()->user();
        // Enforce access: only admins, HR, managers, or users with explicit permission may view all grievances.
        // Plain employees are allowed through so they can see their own (filtered below).
        if (!$user->isAdmin() && !$user->isHR() && !$user->isManager()
            && !$user->hasPermission('view-grievances') && !$user->isEmployee()) {
            abort(403, 'Unauthorized access.');
        }

        // Global multi-tenancy scope handles branch isolation automatically.

        // Role-based filtering (additional to global scope)
        if ($user->isEmployee() && $user->employee_id) {
            // Employees can only see their own grievances
            $query->where('employee_id', $user->employee_id);
        }

        if ($search) {
            $query->where(function ($q) use ($search) {
                $q->where('subject', 'like', "%{$search}%")
                    ->orWhere('description', 'like', "%{$search}%")
                    ->orWhere('category', 'like', "%{$search}%")
                    ->orWhereHas('employee', function ($emp) use ($search) {
                        $emp->where('name', 'like', "%{$search}%")
                            ->orWhere('employee_code', 'like', "%{$search}%");
                    });
            });
        }

        if ($status) {
            $query->where('status', $status);
        }

        if ($priority) {
            $query->where('priority', $priority);
        }

        $grievances = $query->latest()->paginate(10);

        // Calculate SLA status
        $grievances->getCollection()->transform(function ($grievance) {
            if ($grievance->status !== 'resolved' && $grievance->status !== 'closed') {
                $companyId = $grievance->company_id;
                $slaHours = Setting::get('response_sla_hours', 24, $companyId);
                $deadline = $grievance->created_at->addHours($slaHours);

                $grievance->sla_deadline = $deadline;
                $grievance->is_overdue = now()->greaterThan($deadline);
            }
            return $grievance;
        });

        return Inertia::render('Grievance/Index', [
            'grievances' => $grievances,
            'status' => $status,
            'priority' => $priority,
            'search' => $search,
            'userRole' => $user->role,
        ]);
    }

    public function create()
    {
        $user = auth()->user();
        // Allow admins, HR, managers, permission holders, and employees (create their own).
        // Any other role (null/unknown) is denied.
        if (!$user->isAdmin() && !$user->isHR() && !$user->isManager()
            && !$user->hasPermission('create-grievances') && !$user->isEmployee()) {
            abort(403, 'Unauthorized access.');
        }

        // Role-based employee selection (Global scope handles branch isolation)
        if ($user->isEmployee() && $user->employee_id) {
            $employees = Employee::where('id', $user->employee_id)->get(['id', 'name', 'employee_code', 'employee_image', 'designation']);
        } else {
            $employees = Employee::orderBy('name')->get(['id', 'name', 'employee_code', 'employee_image', 'designation']);
        }

        $companyId = $user->employee_id ? $user->employee->company_id : null;
        $settings = [
            'anonymous_allowed' => Setting::get('anonymous_submission_allowed', false, $companyId),
            'require_evidence' => Setting::get('require_evidence_attachment', false, $companyId),
        ];

        return Inertia::render('Grievance/Create', [
            'employees' => $employees,
            'userRole' => $user->role,
            'settings' => $settings,
            'authEmployeeId' => $user->employee_id,
            'categories' => Setting::get('grievance_categories', ['Harassment', 'Pay & Benefits', 'Work Conditions', 'Discrimination', 'Interpersonal Conflict', 'Other'], $companyId),
        ]);
    }

    public function store(Request $request)
    {
        $user = auth()->user();
        $employee = Employee::findOrFail($request->employee_id);
        $companyId = $employee->company_id;

        $requireEvidence = Setting::get('require_evidence_attachment', false, $companyId);
        $anonymousAllowed = Setting::get('anonymous_submission_allowed', false, $companyId);

        $validated = $request->validate([
            'employee_id' => 'required|exists:employees,id',
            'category' => 'required|string|max:255',
            'priority' => 'required|in:low,medium,high,urgent',
            'subject' => 'required|string|max:255',
            'description' => 'required|string|max:10000',
            'is_confidential' => 'boolean',
            'is_anonymous' => 'boolean',
            'attachments' => ($requireEvidence ? 'required|' : 'nullable|') . 'array',
            'attachments.*' => 'file|mimes:jpg,jpeg,png,webp,pdf,doc,docx,txt,zip|max:10240', // 10MB max per file
        ]);

        $validated['company_id'] = $employee->company_id;

        // BUG FIX: `is_anonymous` and `is_confidential` are declared as
        // `boolean` (not `required`), so they are ABSENT from $validated
        // whenever the client does not send them. Reading the array key
        // directly raised "Undefined array key" and turned a legitimate
        // grievance submission into an HTTP 500. The null coalescing
        // operator restores the intended default (unchecked) and keeps the
        // anonymous-submission policy check working.
        $validated['is_anonymous'] = (bool) ($validated['is_anonymous'] ?? false);
        $validated['is_confidential'] = (bool) ($validated['is_confidential'] ?? false);

        if ($validated['is_anonymous'] && !$anonymousAllowed) {
            return back()->with('error', 'Anonymous submission is not allowed by system settings.');
        }

        // Default-deny: unauthorized/null roles cannot file; plain employees can only file for themselves
        if (!$user->isAdmin() && !$user->isHR() && !$user->isManager()
            && !$user->hasPermission('manage-grievances') && !$user->hasPermission('create-grievances') && !$user->isEmployee()) {
            abort(403, 'Unauthorized access.');
        }

        $userEmpId = \App\Services\EmployeeAuthorizationService::getEmployeeIdForUser($user);
        $canManageAny = $user->isAdmin() || $user->isHR() || $user->isManager()
            || $user->hasPermission('manage-grievances') || $user->hasPermission('create-grievances');
        if (!$canManageAny) {
            if (!$userEmpId || (int) $validated['employee_id'] !== (int) $userEmpId) {
                abort(403, 'You can only create grievances for yourself.');
            }
        } elseif (!$user->isAdmin() && !$user->canAccessCompany($employee->company_id) && !$user->isReportingManagerFor($employee)) {
            abort(403, 'Unauthorized. Employee does not belong to your assigned branch.');
        }

        // Handle file uploads
        $attachmentPaths = [];
        if ($request->hasFile('attachments')) {
            foreach ($request->file('attachments') as $file) {
                $path = $file->store('grievances', 'public');
                $attachmentPaths[] = [
                    'name' => $file->getClientOriginalName(),
                    'path' => $path,
                    'size' => $file->getSize(),
                    'type' => $file->getClientMimeType(),
                ];
            }
        }

        $validated['attachments'] = $attachmentPaths;
        $validated['status'] = 'submitted';
        $validated['submitted_date'] = now()->toDateString();

        $grievance = Grievance::create($validated);
        // Notify Branch HR, Admins across all branches, and reporting managers
        \App\Services\NotificationService::notifyApprovers(
            $employee,
            new \App\Notifications\GrievanceSubmitted($grievance, $employee->name),
            auth()->id()
        );

        return redirect()->route('grievances.index')->with('success', 'Grievance submitted successfully!');
    }

    public function show(Grievance $grievance)
    {
        $user = auth()->user();
        $userEmpId = \App\Services\EmployeeAuthorizationService::getEmployeeIdForUser($user);
        $canViewBranch = $user->isAdmin() || $user->isHR() || $user->isManager() || $user->hasPermission('manage-grievances') || $user->hasPermission('view-grievances');

        if (!$canViewBranch) {
            if (!$userEmpId || (int) $grievance->employee_id !== (int) $userEmpId) {
                abort(403, 'Unauthorized access.');
            }
        } elseif (!$user->isAdmin() && !$user->canAccessCompany($grievance->company_id) && !$user->isReportingManagerFor($grievance->employee)) {
            if (!$userEmpId || (int) $grievance->employee_id !== (int) $userEmpId) {
                abort(403, 'Unauthorized access.');
            }
        }

        // BelongsToCompany handles branch isolation.

        $grievance->load('employee', 'assignee', 'responses.responder', 'warningLetters.sender');

        // Calculate SLA for single view
        if ($grievance->status !== 'resolved' && $grievance->status !== 'closed') {
            $companyId = $grievance->company_id;
            $slaHours = Setting::get('response_sla_hours', 24, $companyId);
            $deadline = $grievance->created_at->addHours($slaHours);

            $grievance->sla_deadline = $deadline;
            $grievance->is_overdue = now()->greaterThan($deadline);
            $grievance->escalation_enabled = Setting::get('escalation_enabled', false, $companyId);
        }

        if ($user->isAdmin()) {
            $users = User::orderBy('name')->get(['id', 'name', 'email']);
        } elseif ($canViewBranch) {
            $assignedIds = $user->getAssignedCompanyIds();
            $users = $assignedIds->isNotEmpty()
                ? User::whereIn('company_id', $assignedIds)->orderBy('name')->get(['id', 'name', 'email'])
                : collect();
        } else {
            $users = collect();
        }

        return Inertia::render('Grievance/Show', [
            'grievance' => $grievance,
            'users' => $users,
            'userRole' => $user->role,
            'warningTypes' => Setting::get('warning_letter_types', ['Warning', 'Strict Warning', 'Show Cause', 'Termination'], $grievance->employee?->company_id),
        ]);
    }

    public function edit(Grievance $grievance)
    {
        $user = auth()->user();
        if (!$user->isAdmin() && !$user->hasPermission('manage-grievances')) {
            abort(403, 'Unauthorized access.');
        }

        if (!$user->isAdmin() && !$user->canAccessCompany($grievance->company_id)) {
            abort(403, 'Unauthorized access.');
        }

        // BelongsToCompany handles branch isolation.

        $employees = Employee::orderBy('name')->get(['id', 'name', 'employee_code']);
        if ($user->isAdmin()) {
            $users = User::orderBy('name')->get(['id', 'name', 'email']);
        } else {
            $assignedIds = $user->getAssignedCompanyIds();
            $users = $assignedIds->isNotEmpty()
                ? User::whereIn('company_id', $assignedIds)->orderBy('name')->get(['id', 'name', 'email'])
                : collect();
        }

        return Inertia::render('Grievance/Edit', [
            'grievance' => $grievance,
            'employees' => $employees,
            'users' => $users,
            'userRole' => $user->role,
            'categories' => Setting::get('grievance_categories', ['Harassment', 'Pay & Benefits', 'Work Conditions', 'Discrimination', 'Interpersonal Conflict', 'Other'], $grievance->employee?->company_id),
        ]);
    }

    public function update(Request $request, Grievance $grievance)
    {
        $user = auth()->user();

        if (!$user->isAdmin() && !$user->hasPermission('manage-grievances')) {
            abort(403, 'Unauthorized access.');
        }

        if (!$user->isAdmin() && !$user->canAccessCompany($grievance->company_id)) {
            abort(403, 'Unauthorized access.');
        }

        // Admin, HR, Manager can update all fields
        $validated = $request->validate([
            'employee_id' => 'required|exists:employees,id',
            'category' => 'required|string|max:255',
            'priority' => 'required|in:low,medium,high,urgent',
            'subject' => 'required|string|max:255',
            'description' => 'required|string|max:10000',
            'status' => 'required|in:submitted,under_review,resolved,closed',
            'assigned_to' => 'nullable|exists:users,id',
            'resolution_notes' => 'nullable|string|max:5000',
            'resolution_action' => 'nullable|string|max:5000',
            'is_confidential' => 'boolean',
            'attachments' => 'nullable|array',
        ]);

        $targetEmployee = Employee::findOrFail($validated['employee_id']);
        if ($targetEmployee->company_id !== $grievance->company_id) {
            return back()->withErrors(['employee_id' => 'The selected employee must belong to the same branch.'])->withInput();
        }

        if ($validated['status'] === 'resolved' && !$grievance->resolved_date) {
            $validated['resolved_date'] = now()->toDateString();
        }

        $oldAssignee = $grievance->assigned_to;
        $grievance->update($validated);

        // Notify Employee if status changed
        if ($grievance->wasChanged('status')) {
            $this->notifyEmployee($grievance->employee_id, new \App\Notifications\GrievanceStatusUpdated($grievance, $grievance->status));
        }

        // Notify Assignee if changed
        if ($grievance->wasChanged('assigned_to') && $grievance->assigned_to) {
            $this->notifyUser($grievance->assigned_to, new \App\Notifications\GrievanceStatusUpdated($grievance, 'assigned to you', "You have been assigned to investigate grievance regarding '{$grievance->subject}'."));
        }

        return redirect()->route('grievances.show', $grievance)->with('success', 'Grievance updated successfully!');
    }

    public function destroy(Grievance $grievance)
    {
        $user = auth()->user();

        if (!$user->isAdmin() && !$user->isHR() && !$user->hasPermission('manage-grievances')) {
            abort(403, 'Unauthorized access.');
        }

        $grievance->delete();
        return redirect()->route('grievances.index')->with('success', 'Grievance deleted successfully!');
    }
    /**
     * Helper to notify user
     */
    private function notifyUser($userId, $notification)
    {
        $user = User::find($userId);
        if ($user) {
            try {
                $user->notify($notification);
            } catch (\Exception $e) {
                \Illuminate\Support\Facades\Log::error('Notification failed: ' . $e->getMessage());
            }
        }
    }

    /**
     * Helper to notify employee
     */
    private function notifyEmployee($employeeId, $notification)
    {
        \App\Services\NotificationService::notifyEmployee($employeeId, $notification);
    }
}
