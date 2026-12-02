<?php

namespace App\Http\Controllers;

use App\Models\Employee;
use App\Models\OffboardingRequest;
use App\Models\OffboardingTask;
use App\Models\OffboardingExitInterview;
use App\Models\Company;
use App\Models\Department;
use App\Models\LeaveBalance;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Inertia\Inertia;
use Carbon\Carbon;
use App\Models\Setting;
use App\Services\NotificationService;
use App\Notifications\OffboardingNotification;
use App\Mail\RelievingCertificateMail;
use Illuminate\Support\Facades\Mail;

class OffboardingController extends Controller
{
    // ─── Index ───────────────────────────────────────────────────────────────────

    public function index(Request $request)
    {
        $user       = Auth::user();
        $status     = $request->query('status', '');
        $reason     = $request->query('reason', '');
        $company    = $request->query('company_id', $request->query('company', ''));
        $department = $request->query('department_id', $request->query('department', ''));
        $search     = $request->query('search', '');
        $month      = $request->query('month', '');
        $year       = $request->query('year', now()->year);

        $query = OffboardingRequest::with([
            'employee.company',
            'employee.department',
            'initiator',
            'tasks',
            'exitInterview',
        ]);

        $isEmployeeOnly = !$this->isManagementActor($user);

        // Scope queries: employees see their own; HR/managers see their branches; Admins see all
        if ($isEmployeeOnly) {
            if ($user->employee_id) {
                $query->where('employee_id', $user->employee_id);
            } else {
                $query->whereRaw('1 = 0');
            }
        } elseif (!$user->isAdmin()) {
            $assignedCompanyIds = $user->getAssignedCompanyIds();
            if ($assignedCompanyIds->isNotEmpty()) {
                $query->whereHas('employee', fn($q) => $q->whereIn('company_id', $assignedCompanyIds));
            } else {
                $query->whereRaw('1 = 0');
            }
        } elseif ($company) {
            $query->byCompany($company);
        }

        if ($department) {
            $query->whereHas('employee', fn($q) => $q->where('department_id', $department));
        }

        if ($status) {
            $query->where('status', $status);
        }

        if ($reason) {
            $query->where('separation_reason', $reason);
        }

        if ($search) {
            $query->whereHas('employee', fn($q) => $q->where('name', 'like', "%{$search}%")
                ->orWhere('employee_code', 'like', "%{$search}%"));
        }

        if ($year) {
            $query->whereYear('proposed_last_working_day', $year);
        }

        if ($month) {
            $query->whereMonth('proposed_last_working_day', $month);
        }

        $requests = $query->latest()->paginate(20)->withQueryString();

        // KPI summary
        $base = OffboardingRequest::when($isEmployeeOnly, function ($q) use ($user) {
            if ($user->employee_id) {
                $q->where('employee_id', $user->employee_id);
            } else {
                $q->whereRaw('1 = 0');
            }
        })->when(!$isEmployeeOnly && !$user->isAdmin(), function ($q) use ($user) {
            $assignedCompanyIds = $user->getAssignedCompanyIds();
            if ($assignedCompanyIds->isNotEmpty()) {
                $q->whereHas('employee', fn($sub) => $sub->whereIn('company_id', $assignedCompanyIds));
            } else {
                $q->whereRaw('1 = 0');
            }
        });

        $summary = [
            'total'             => (clone $base)->count(),
            'pending_approval'  => (clone $base)->where('status', 'pending_approval')->count(),
            'in_progress'       => (clone $base)->whereIn('status', ['approved', 'in_progress', 'clearance_pending', 'exit_interview_pending', 'settlement_pending'])->count(),
            'completed_month'   => (clone $base)->where('status', 'completed')->whereMonth('completed_at', now()->month)->count(),
            'upcoming_30'       => (clone $base)->upcoming(30)->count(),
        ];

        $companies = $user->isAdmin()
            ? Company::orderBy('name')->get(['id', 'name'])
            : Company::whereIn('id', $user->getAssignedCompanyIds())->orderBy('name')->get(['id', 'name']);

        $departments = Department::orderBy('name')->get(['id', 'name', 'company_id']);

        return Inertia::render('Offboarding/Index', [
            'requests'    => $requests,
            'summary'     => $summary,
            'companies'   => $companies,
            'departments' => $departments,
            'filters'     => [
                'status'        => $status,
                'reason'        => $reason,
                'company'       => $company,
                'company_id'    => $company,
                'department'    => $department,
                'department_id' => $department,
                'search'        => $search,
                'month'         => $month,
                'year'          => $year,
            ],
        ]);
    }

    // ─── Create ──────────────────────────────────────────────────────────────────

    public function create(Request $request)
    {
        $user = Auth::user();
        $employeeId = $request->query('employee_id');
        $userRole = $user->role ?? 'employee';
        $isManagementRole = $this->isManagementActor($user);

        $currentEmployee = null;
        if ($user->employee_id) {
            $currentEmployee = Employee::with(['company', 'department'])->find($user->employee_id);
        }
        if (!$currentEmployee && $user->email) {
            $currentEmployee = Employee::with(['company', 'department'])->where('email', $user->email)->first();
        }

        if (!$isManagementRole && $currentEmployee) {
            // Employee submitting their own resignation/offboarding
            $preselected = $currentEmployee;
            $employees = collect([$currentEmployee]);
            $companies = collect();
            $departments = collect();
        } else {
            // Admin, HR, or Manager
            $employeesQuery = Employee::active()
                ->with('company', 'department')
                ->orderBy('name');

            if (!$user->isAdmin()) {
                $assignedIds = $user->getAssignedCompanyIds();
                if ($assignedIds->isNotEmpty()) {
                    $employeesQuery->whereIn('company_id', $assignedIds);
                } else {
                    $employeesQuery->whereRaw('1 = 0');
                }
            }

            $employees = $employeesQuery->get(['id', 'name', 'employee_code', 'company_id', 'department_id', 'designation', 'joined_date', 'employee_image']);
            $preselected = $employeeId
                ? Employee::with('company', 'department')->find($employeeId)
                : ($isManagementRole ? null : $currentEmployee);

            $companies = $user->isAdmin()
                ? Company::orderBy('name')->get(['id', 'name'])
                : Company::whereIn('id', $user->getAssignedCompanyIds())->orderBy('name')->get(['id', 'name']);
            $departments = Department::orderBy('name')->get(['id', 'name', 'company_id']);
        }

        return Inertia::render('Offboarding/Create', [
            'employees'        => $employees,
            'preselected'      => $preselected,
            'currentEmployee'  => $currentEmployee,
            'userRole'         => $userRole,
            'companies'        => $companies,
            'departments'      => $departments,
        ]);
    }

    // ─── Store ───────────────────────────────────────────────────────────────────

    public function store(Request $request)
    {
        $user = Auth::user();
        $isManagementRole = $this->isManagementActor($user);

        $validated = $request->validate([
            'employee_id'             => [$isManagementRole ? 'required' : 'nullable', 'exists:employees,id'],
            'separation_reason'       => ['required', 'in:resignation,retirement,termination,contract_completion,redundancy,mutual_separation,absconding,other'],
            'proposed_last_working_day' => ['required', 'date', 'after_or_equal:today'],
            'notice_pay_applicable'   => ['boolean'],
            'notice_pay_amount'       => ['nullable', 'numeric', 'min:0'],
            'remarks'                 => ['nullable', 'string', 'max:2000'],
            'supporting_document'     => ['nullable', 'file', 'mimes:pdf,doc,docx,jpg,jpeg,png', 'max:5120'],
        ]);

        // If employee role, ensure request is strictly for themselves
        if (!$isManagementRole) {
            $currentEmpId = $user->employee_id ?: Employee::where('email', $user->email)->value('id');
            if (!$currentEmpId) {
                return back()->withErrors(['employee_id' => 'No employee profile linked to your account. Please contact HR.']);
            }
            $validated['employee_id'] = $currentEmpId;
            $validated['notice_pay_applicable'] = false;
            $validated['notice_pay_amount'] = null;
        }

        $employee = Employee::find($validated['employee_id']);
        if (!$employee) {
            return back()->withErrors(['employee_id' => 'Selected employee was not found.']);
        }
        if ($isManagementRole && !$user->isAdmin() && !$user->canAccessCompany($employee->company_id) && !$user->isReportingManagerFor($employee)) {
            abort(403, 'Unauthorized branch access for this employee.');
        }

        // Check no active offboarding for this employee
        $existing = OffboardingRequest::where('employee_id', $validated['employee_id'])
            ->whereNotIn('status', ['completed', 'cancelled'])
            ->first();

        if ($existing) {
            return back()->withErrors(['employee_id' => 'This employee already has an active offboarding request.']);
        }

        $docPath = null;
        if ($request->hasFile('supporting_document')) {
            $docPath = $request->file('supporting_document')->store('offboarding/documents', 'public');
        }

        $noticeDays = max(0, (int) Carbon::today()->diffInDays(Carbon::parse($validated['proposed_last_working_day']), false));

        $offboarding = OffboardingRequest::create([
            'employee_id'             => $validated['employee_id'],
            'initiated_by'            => Auth::id(),
            'separation_reason'       => $validated['separation_reason'],
            'proposed_last_working_day' => $validated['proposed_last_working_day'],
            'notice_period_days'      => $noticeDays,
            'notice_pay_applicable'   => $validated['notice_pay_applicable'] ?? false,
            'notice_pay_amount'       => $validated['notice_pay_amount'] ?? null,
            'remarks'                 => $validated['remarks'] ?? null,
            'supporting_document'     => $docPath,
            'status'                  => 'pending_approval',
        ]);

        if ($employee) {
            NotificationService::notifyApprovers(
                $employee->id,
                new OffboardingNotification(
                    $offboarding,
                    'Offboarding Request Submitted',
                    "Offboarding request for {$employee->name} has been submitted.",
                    'offboarding_submitted'
                )
            );
        }

        return redirect()->route('offboarding.show', $offboarding)
            ->with('success', 'Offboarding request submitted for approval.');
    }

    // ─── Show ────────────────────────────────────────────────────────────────────

    public function show(OffboardingRequest $offboarding)
    {
        // Canonical redirect: if accessed via raw database ID in URL (e.g. /offboarding/1), redirect to canonical request_number URL
        if (is_numeric(request()->segment(2)) && !empty($offboarding->request_number)) {
            return redirect()->route('offboarding.show', $offboarding);
        }

        $user = Auth::user();
        $userRole = $user->role ?? 'employee';
        $isManagementRole = $this->isManagementActor($user);

        $this->assertCanManageOffboarding($user, $offboarding);

        $offboarding->load([
            'employee.company',
            'employee.department',
            'employee.leaveBalances.leaveType',
            'initiator',
            'manager',
            'hrUser',
            'settlementApprover',
            'tasks.assignedUser',
            'exitInterview.conductor',
        ]);

        // Hide confidential HR remarks from departing employee self-service view
        if (!$isManagementRole && $offboarding->exitInterview) {
            $offboarding->exitInterview->additional_comments = null;
        }

        // Group departmental clearance tasks by role (hide redundant post-clearance placeholder tasks if legacy)
        $clearanceTasks = $offboarding->tasks->filter(
            fn ($t) => !in_array($t->task_type, ['exit_interview', 'salary_settlement'], true)
        );
        $tasksByRole = $clearanceTasks->groupBy('assigned_role');

        $empCompanyId = $offboarding->employee?->company_id;
        $policies = $this->getOffboardingPolicies($empCompanyId);
        $clearanceSummary = $this->computeClearanceSummary($offboarding, $policies);

        // Leave balance summary for settlement preview
        $leaveBalances = LeaveBalance::where('employee_id', $offboarding->employee_id)
            ->with('leaveType')
            ->get();

        $canApprove = $user->isAdmin()
            || $user->isHR()
            || $user->isManager()
            || $user->hasPermission('approve-offboarding')
            || ($offboarding->employee && $user->isReportingManagerFor($offboarding->employee));

        $canUpdateTasks = !in_array($offboarding->status, ['completed', 'cancelled'], true)
            && ($user->isAdmin() || $user->isHR() || $user->isManager() || $userRole === 'payroll' || $user->hasPermission('manage-offboarding-tasks')
                || ($offboarding->employee && $user->isReportingManagerFor($offboarding->employee)));

        $canSettle = $user->isAdmin()
            || $user->isHR()
            || in_array($userRole, ['payroll', 'finance'], true)
            || $user->hasPermission('manage-offboarding-settlement');

        $canUnlock = $user->isAdmin()
            || $user->isHR()
            || $user->hasPermission('unlock-employee-profile');

        $canConductExitInterview = !in_array($offboarding->status, ['completed', 'cancelled'], true)
            && ($isManagementRole || ($user->employee_id && (int) $user->employee_id === (int) $offboarding->employee_id));

        return Inertia::render('Offboarding/Show', [
            'offboarding'             => $offboarding,
            'tasksByRole'             => $tasksByRole,
            'clearanceSummary'        => $clearanceSummary,
            'offboardingPolicies'     => $policies,
            'leaveBalances'           => $leaveBalances,
            'userRole'                => $userRole,
            'isManagementRole'        => $isManagementRole,
            'canApprove'              => $canApprove,
            'canUpdateTasks'          => $canUpdateTasks,
            'canSettle'               => $canSettle,
            'canUnlock'               => $canUnlock,
            'canConductExitInterview' => $canConductExitInterview,
        ]);
    }

    // ─── Edit ────────────────────────────────────────────────────────────────────

    public function edit(OffboardingRequest $offboarding)
    {
        // Canonical redirect: if accessed via raw database ID in URL, redirect to canonical request_number URL
        if (is_numeric(request()->segment(2)) && !empty($offboarding->request_number)) {
            return redirect()->route('offboarding.edit', $offboarding);
        }

        $user = Auth::user();
        $userRole = $user->role ?? 'employee';
        $isManagementRole = in_array($userRole, ['admin', 'hr', 'manager']);

        $currentEmployeeId = $user->employee_id ?: Employee::where('email', $user->email)->value('id');

        if (!$isManagementRole && $currentEmployeeId && $offboarding->employee_id != $currentEmployeeId) {
            abort(403, 'Unauthorized to edit this offboarding request.');
        }

        if (!in_array($offboarding->status, ['draft', 'pending_approval'])) {
            return back()->withErrors(['error' => 'Only draft or pending requests can be edited.']);
        }

        $offboarding->load('employee.company', 'employee.department');

        return Inertia::render('Offboarding/Edit', [
            'offboarding'      => $offboarding,
            'userRole'         => $userRole,
            'isManagementRole' => $isManagementRole,
        ]);
    }

    // ─── Update ──────────────────────────────────────────────────────────────────

    public function update(Request $request, OffboardingRequest $offboarding)
    {
        $user = Auth::user();
        $userRole = $user->role ?? 'employee';
        $isManagementRole = in_array($userRole, ['admin', 'hr', 'manager']);

        $currentEmployeeId = $user->employee_id ?: Employee::where('email', $user->email)->value('id');

        if (!$isManagementRole && $currentEmployeeId && $offboarding->employee_id != $currentEmployeeId) {
            abort(403, 'Unauthorized to edit this offboarding request.');
        }

        if (!in_array($offboarding->status, ['draft', 'pending_approval'])) {
            return back()->withErrors(['error' => 'Only draft or pending requests can be edited.']);
        }

        $validated = $request->validate([
            'separation_reason'         => ['required', 'in:resignation,retirement,termination,contract_completion,redundancy,mutual_separation,absconding,other'],
            'proposed_last_working_day' => ['required', 'date', 'after_or_equal:today'],
            'notice_pay_applicable'     => ['boolean'],
            'notice_pay_amount'         => ['nullable', 'numeric', 'min:0'],
            'remarks'                   => ['nullable', 'string', 'max:2000'],
            'supporting_document'       => ['nullable', 'file', 'mimes:pdf,doc,docx,jpg,jpeg,png', 'max:5120'],
        ]);

        if (!$isManagementRole) {
            unset($validated['notice_pay_applicable'], $validated['notice_pay_amount']);
        }

        if ($request->hasFile('supporting_document')) {
            if ($offboarding->supporting_document) {
                Storage::disk('public')->delete($offboarding->supporting_document);
            }
            $validated['supporting_document'] = $request->file('supporting_document')
                ->store('offboarding/documents', 'public');
        } else {
            unset($validated['supporting_document']);
        }

        $validated['notice_period_days'] = max(0, (int) Carbon::today()->diffInDays(Carbon::parse($validated['proposed_last_working_day']), false));

        $offboarding->update($validated);

        return redirect()->route('offboarding.show', $offboarding)
            ->with('success', 'Offboarding request updated successfully.');
    }

    /**
     * Assert that the acting user is allowed to manage offboarding records.
     *
     * A management role (admin / hr / manager) may manage any request, subject
     * to the branch check. A plain employee may only act on a request that
     * belongs to them.
     *
     * @param  \App\Models\User|null  $user
     * @param  \App\Models\OffboardingRequest|null  $offboarding
     */
    private function isManagementActor($user): bool
    {
        if (!$user) {
            return false;
        }

        $userRole = $user->role ?? 'employee';
        return in_array($userRole, ['admin', 'hr', 'manager', 'payroll', 'finance'], true)
            || $user->isAdmin()
            || $user->isHR()
            || $user->isManager()
            || $user->hasPermission('approve-offboarding')
            || $user->hasPermission('manage-offboarding-tasks')
            || $user->hasPermission('conduct-exit-interview')
            || $user->hasPermission('manage-offboarding-settlement')
            || $user->hasPermission('unlock-employee-profile');
    }

    private function getOffboardingPolicies(?int $companyId): array
    {
        return [
            'minimum_notice_days'               => (int) Setting::get('minimum_notice_days', 30, $companyId),
            'require_asset_clearance'           => filter_var(Setting::get('require_asset_clearance', true, $companyId), FILTER_VALIDATE_BOOLEAN),
            'require_finance_clearance'         => filter_var(Setting::get('require_finance_clearance', true, $companyId), FILTER_VALIDATE_BOOLEAN),
            'require_exit_interview'            => filter_var(Setting::get('require_exit_interview', true, $companyId), FILTER_VALIDATE_BOOLEAN),
            'auto_archive_employee_on_complete' => filter_var(Setting::get('auto_archive_employee_on_complete', true, $companyId), FILTER_VALIDATE_BOOLEAN),
            'offboarding_send_email'            => filter_var(Setting::get('offboarding_send_email', true, $companyId), FILTER_VALIDATE_BOOLEAN),
            'offboarding_send_sms'              => filter_var(Setting::get('offboarding_send_sms', false, $companyId), FILTER_VALIDATE_BOOLEAN),
        ];
    }

    private function computeClearanceSummary(OffboardingRequest $offboarding, ?array $policies = null): array
    {
        $policies = $policies ?? $this->getOffboardingPolicies($offboarding->employee?->company_id);
        $tasks = $offboarding->tasks()
            ->whereNotIn('task_type', ['exit_interview', 'salary_settlement'])
            ->get();

        $total = $tasks->count();
        $completed = $tasks->where('status', 'completed')->count();
        $skipped = $tasks->where('status', 'skipped')->count();
        $pendingTasks = $tasks->whereNotIn('status', ['completed', 'skipped']);
        $pending = $pendingTasks->count();

        $assetPending = $policies['require_asset_clearance']
            ? $pendingTasks->whereIn('task_type', ['asset_return', 'access_revocation'])->count()
            : 0;
        $financePending = $policies['require_finance_clearance']
            ? $pendingTasks->where('assigned_role', 'finance')->count()
            : 0;

        return [
            'total'           => $total,
            'completed'       => $completed,
            'skipped'         => $skipped,
            'pending'         => $pending,
            'asset_pending'   => $assetPending,
            'finance_pending' => $financePending,
            'all_cleared'     => $pending === 0 && $assetPending === 0 && $financePending === 0,
        ];
    }

    private function assertCanManageOffboarding($user, $offboarding = null): void
    {
        if (!$user) {
            abort(403, 'Unauthorized.');
        }

        if ($this->isManagementActor($user)) {
            if (!$user->isAdmin() && $offboarding) {
                $offboarding->loadMissing('employee');
                $targetCompanyId = $offboarding->employee?->company_id;
                $isReportingMgr = $offboarding->employee && $user->isReportingManagerFor($offboarding->employee);
                if ($targetCompanyId && !$user->canAccessCompany($targetCompanyId) && !$isReportingMgr) {
                    abort(403, 'Unauthorized branch access.');
                }
            }

            return;
        }

        if ($offboarding && $user->isEmployee()) {
            $currentEmployeeId = $user->employee_id ?: \App\Models\Employee::where('email', $user->email)->value('id');
            if (!$currentEmployeeId || (int) $offboarding->employee_id !== (int) $currentEmployeeId) {
                abort(403, 'Unauthorized access to this offboarding request.');
            }

            return;
        }

        abort(403, 'You are not authorized to perform this action.');
    }

    // ─── Approve ─────────────────────────────────────────────────────────────────
    public function approve(Request $request, OffboardingRequest $offboarding)
    {
        $user = Auth::user();
        $request->validate([
            'role'     => ['required', 'in:manager,hr'],
            'comments' => ['nullable', 'string', 'max:1000'],
        ]);

        if (!$this->isManagementActor($user)) {
            abort(403, 'Unauthorized. Only management or offboarding approvers can approve.');
        }
        $this->assertCanManageOffboarding($user, $offboarding);

        // Separation of duties: the "manager" approval must be performed by a
        // manager / reporting manager, the "hr" approval by HR. Admin or approve-offboarding permission holder may act.
        $isPermittedApprover = $user->hasPermission('approve-offboarding');
        $isManagerActor = $user->isAdmin() || $user->isManager() || $isPermittedApprover
            || ($offboarding->employee && $user->isReportingManagerFor($offboarding->employee));
        $isHrActor = $user->isAdmin() || $user->isHR() || $isPermittedApprover;

        if ($request->role === 'manager' && !$isManagerActor) {
            abort(403, 'Only a manager may record the manager approval.');
        }

        if ($request->role === 'hr' && !$isHrActor) {
            abort(403, 'Only HR may record the HR approval.');
        }

        $approved = DB::transaction(function () use ($offboarding, $user, $request) {
            $locked = OffboardingRequest::whereKey($offboarding->id)->lockForUpdate()->firstOrFail();

            if (in_array($locked->status, ['approved', 'in_progress', 'clearance_pending', 'exit_interview_pending', 'settlement_pending', 'completed'], true)) {
                return false;
            }

            if ($request->role === 'manager') {
                $locked->update([
                    'manager_id'          => $user->id,
                    'manager_approved_at' => now(),
                ]);
            } else {
                $locked->update([
                    'hr_user_id'     => $user->id,
                    'hr_approved_at' => now(),
                    'status'         => 'in_progress',
                ]);
                // Generate default departmental clearance checklist on HR approval
                if ($locked->clearanceTasks()->count() === 0) {
                    $locked->generateDefaultTasks();
                }
            }

            return true;
        });

        if (!$approved) {
            return back()->withErrors(['error' => 'This offboarding request has already been approved.']);
        }

        $offboarding->refresh();

        NotificationService::notifyEmployee(
            $offboarding->employee_id,
            new OffboardingNotification(
                $offboarding,
                'Offboarding Request Approved',
                "Your offboarding request has been approved ({$request->role} approval).",
                'offboarding_approved'
            )
        );

        return back()->with('success', 'Offboarding request approved.');
    }

    // ─── Reject ──────────────────────────────────────────────────────────────────

    public function reject(Request $request, OffboardingRequest $offboarding)
    {
        $request->validate(['reason' => ['required', 'string', 'max:1000']]);

        $user = Auth::user();
        if (!$this->isManagementActor($user)) {
            abort(403, 'Unauthorized.');
        }
        $this->assertCanManageOffboarding($user, $offboarding);

        if ($offboarding->status === 'completed') {
            return back()->withErrors(['error' => 'Completed offboarding requests cannot be rejected.']);
        }

        $offboarding->update([
            'status'  => 'cancelled',
            'remarks' => ($offboarding->remarks ? $offboarding->remarks . "\n" : '') . 'Rejected: ' . $request->reason,
        ]);

        NotificationService::notifyEmployee(
            $offboarding->employee_id,
            new OffboardingNotification(
                $offboarding,
                'Offboarding Request Rejected',
                "Your offboarding request has been rejected. Reason: {$request->reason}",
                'offboarding_rejected'
            )
        );

        return back()->with('success', 'Offboarding request rejected/cancelled.');
    }

    // ─── Update Task ─────────────────────────────────────────────────────────────

    public function updateTask(Request $request, OffboardingRequest $offboarding, OffboardingTask $task)
    {
        if ((int) $task->offboarding_request_id !== (int) $offboarding->id) {
            abort(404, 'Clearance task does not belong to this offboarding request.');
        }

        $user = Auth::user();
        if (!$this->isManagementActor($user)) {
            abort(403, 'Unauthorized. Only management or clearance operators can update clearance tasks.');
        }
        $this->assertCanManageOffboarding($user, $offboarding);

        if (in_array($offboarding->status, ['completed', 'cancelled'], true)) {
            return back()->withErrors(['error' => 'Clearance tasks cannot be modified after offboarding is completed or cancelled.']);
        }

        $request->validate([
            'status'           => ['required', 'in:pending,in_progress,completed,skipped'],
            'completion_notes' => ['nullable', 'string', 'max:1000'],
        ]);

        DB::transaction(function () use ($offboarding, $task, $request) {
            $task->update([
                'status'           => $request->status,
                'completion_notes' => $request->completion_notes,
                'completed_at'     => $request->status === 'completed' ? now() : null,
                'assigned_to'      => $task->assigned_to ?? Auth::id(),
            ]);

            $offboarding->loadMissing('employee');
            $summary = $this->computeClearanceSummary($offboarding);

            if ($summary['all_cleared'] && in_array($offboarding->status, ['in_progress', 'clearance_pending', 'approved'], true)) {
                $nextStatus = $offboarding->exitInterview()->exists()
                    ? 'settlement_pending'
                    : 'exit_interview_pending';
                $offboarding->update(['status' => $nextStatus]);
            } elseif (!$summary['all_cleared'] && in_array($offboarding->status, ['exit_interview_pending', 'settlement_pending'], true)) {
                $offboarding->update(['status' => 'in_progress']);
            }
        });

        return back()->with('success', 'Task updated.');
    }

    // ─── Exit Interview ──────────────────────────────────────────────────────────

    private function authorizeExitInterview(OffboardingRequest $offboarding): void
    {
        $user = Auth::user();
        $isOwner = $user->employee_id && (int) $user->employee_id === (int) $offboarding->employee_id;
        $isAuthorizedApprover = $user->isAdmin()
            || $user->isHR()
            || $user->hasPermission('approve-offboarding')
            || $user->hasPermission('conduct-exit-interview')
            || ($offboarding->employee && $user->isReportingManagerFor($offboarding->employee));

        if (!$isOwner && !$isAuthorizedApprover) {
            abort(403, 'Unauthorized access to exit interview.');
        }

        if (!$user->isAdmin() && !$isOwner && $offboarding->employee) {
            if (!$user->canAccessCompany($offboarding->employee->company_id) && !$user->isReportingManagerFor($offboarding->employee)) {
                abort(403, 'Unauthorized access to offboarding record of another branch.');
            }
        }
    }

    public function exitInterview(OffboardingRequest $offboarding)
    {
        $offboarding->load('employee.company', 'employee.department', 'exitInterview.conductor');
        $this->authorizeExitInterview($offboarding);

        $user = Auth::user();
        $isManagementUser = $user->isAdmin()
            || $user->isHR()
            || $user->isManager()
            || $user->hasPermission('conduct-exit-interview')
            || $user->hasPermission('approve-offboarding');

        $exitInterview = $offboarding->exitInterview;
        if ($exitInterview && !$isManagementUser) {
            $exitInterview->additional_comments = null;
        }

        return Inertia::render('Offboarding/ExitInterview', [
            'offboarding'      => $offboarding,
            'exitInterview'    => $exitInterview,
            'isManagementUser' => $isManagementUser,
        ]);
    }

    public function storeExitInterview(Request $request, OffboardingRequest $offboarding)
    {
        $offboarding->loadMissing('employee');
        $this->authorizeExitInterview($offboarding);

        if (in_array($offboarding->status, ['completed', 'cancelled'], true)) {
            return back()->withErrors(['error' => 'Exit interview cannot be modified once offboarding is completed or cancelled.']);
        }

        $user = Auth::user();
        $isManagementUser = $user->isAdmin()
            || $user->isHR()
            || $user->isManager()
            || $user->hasPermission('conduct-exit-interview')
            || $user->hasPermission('approve-offboarding');

        $validated = $request->validate([
            'reason_for_leaving'          => ['nullable', 'string', 'max:2000'],
            'job_satisfaction_rating'     => ['nullable', 'integer', 'min:1', 'max:5'],
            'management_rating'           => ['nullable', 'integer', 'min:1', 'max:5'],
            'work_environment_rating'     => ['nullable', 'integer', 'min:1', 'max:5'],
            'compensation_rating'         => ['nullable', 'integer', 'min:1', 'max:5'],
            'growth_opportunity_rating'   => ['nullable', 'integer', 'min:1', 'max:5'],
            'best_part_of_job'            => ['nullable', 'string', 'max:2000'],
            'improvement_suggestions'     => ['nullable', 'string', 'max:2000'],
            'additional_comments'         => ['nullable', 'string', 'max:2000'],
            'rehire_eligible'             => ['boolean'],
        ]);

        if (!$isManagementUser) {
            unset($validated['additional_comments'], $validated['rehire_eligible']);
        }

        DB::transaction(function () use ($offboarding, $validated) {
            OffboardingExitInterview::updateOrCreate(
                ['offboarding_request_id' => $offboarding->id],
                array_merge($validated, [
                    'employee_id'  => $offboarding->employee_id,
                    'conducted_by' => Auth::id(),
                    'conducted_at' => now(),
                ])
            );

            // Sync any legacy exit_interview checklist row
            $offboarding->tasks()->where('task_type', 'exit_interview')->update([
                'status'       => 'completed',
                'completed_at' => now(),
            ]);

            $summary = $this->computeClearanceSummary($offboarding);
            if ($offboarding->status === 'exit_interview_pending'
                || ($summary['all_cleared'] && in_array($offboarding->status, ['in_progress', 'clearance_pending', 'approved'], true))) {
                $offboarding->update(['status' => 'settlement_pending']);
            }
        });

        return redirect()->route('offboarding.show', $offboarding)
            ->with('success', 'Exit interview recorded successfully.');
    }

    // ─── Proceed to Settlement (when Exit Interview is optional) ──────────────────

    public function proceedToSettlement(OffboardingRequest $offboarding)
    {
        $user = Auth::user();
        if (!$user->isAdmin() && !$user->isHR() && !in_array($user->role, ['payroll', 'finance'], true)
            && !$user->hasPermission('manage-offboarding-settlement') && !$user->hasPermission('approve-offboarding')) {
            abort(403, 'Unauthorized to advance offboarding to settlement.');
        }
        $this->assertCanManageOffboarding($user, $offboarding);

        $offboarding->loadMissing('employee');
        $policies = $this->getOffboardingPolicies($offboarding->employee?->company_id);
        $summary = $this->computeClearanceSummary($offboarding, $policies);

        if (!$summary['all_cleared']) {
            return back()->withErrors(['error' => 'All departmental clearance tasks must be completed before proceeding to settlement.']);
        }

        if ($policies['require_exit_interview'] && !$offboarding->exitInterview()->exists()) {
            return back()->withErrors(['error' => 'Exit interview is mandatory before F&F Settlement can begin. Please complete the Exit Interview first.']);
        }

        if (in_array($offboarding->status, ['in_progress', 'clearance_pending', 'exit_interview_pending'], true)) {
            $offboarding->update(['status' => 'settlement_pending']);
        }

        return back()->with('success', 'Offboarding moved to Final Settlement (F&F) stage.');
    }

    // ─── Settlement Preview ──────────────────────────────────────────────────────

    public function settlementPreview(Request $request, OffboardingRequest $offboarding)
    {
        $user = Auth::user();
        if (!$user->isAdmin() && !$user->isHR() && !in_array($user->role, ['payroll', 'finance'], true)
            && !$user->hasPermission('manage-offboarding-settlement')) {
            abort(403, 'Unauthorized. Only HR, Payroll, Finance, or Administrator can calculate F&F settlement.');
        }
        $this->assertCanManageOffboarding($user, $offboarding);

        if (in_array($offboarding->status, ['completed', 'cancelled'], true)) {
            return back()->withErrors(['error' => 'Settlement cannot be recalculated on a completed or cancelled offboarding request.']);
        }

        $offboarding->load('employee.salaryStructures.component', 'employee.leaveBalances.leaveType');
        $employee = $offboarding->employee;
        $policies = $this->getOffboardingPolicies($employee?->company_id);
        $summary = $this->computeClearanceSummary($offboarding, $policies);

        if ($policies['require_exit_interview'] && !$offboarding->exitInterview()->exists()) {
            return back()->withErrors(['error' => 'Please complete the Exit Interview before calculating Final Settlement (F&F).']);
        }

        $rawLwd = $offboarding->actual_last_working_day ?? $offboarding->proposed_last_working_day;
        $lwd    = $rawLwd instanceof Carbon ? $rawLwd : ($rawLwd ? Carbon::parse((string) $rawLwd) : Carbon::today());

        $basicMonthly = (float) ($employee->basic_salary ?? 0);
        $dailyRate    = $basicMonthly > 0 ? $basicMonthly / 26 : 0;

        // Days worked in final month
        $startOfMonth = $lwd->copy()->startOfMonth();
        $workedDays   = $startOfMonth->diffInWeekdays($lwd) + 1;
        $basicTillLwd = round($dailyRate * $workedDays, 2);

        // Leave encashment (earned / annual encashable balance × daily rate)
        $earnedLeaveBalance = $employee->leaveBalances
            ->filter(fn($b) => $b->leaveType && in_array(strtolower(trim($b->leaveType->name)), ['earned leave', 'annual leave'], true))
            ->sum(fn($b) => (float) ($b->remaining_days ?? $b->balance ?? 0));
        $leaveEncashment = round($dailyRate * max(0, $earnedLeaveBalance), 2);

        // Gratuity: 15/26 × last drawn basic × years of service (≥5 years)
        $joiningDate    = $employee->joined_date instanceof Carbon ? $employee->joined_date : ($employee->joined_date ? Carbon::parse($employee->joined_date) : null);
        $yearsOfService = $joiningDate ? $joiningDate->diffInYears($lwd) : 0;
        $gratuity       = $yearsOfService >= 5 ? round((15 / 26) * $basicMonthly * $yearsOfService, 2) : 0;

        // Notice pay
        $noticePay = $offboarding->notice_pay_applicable ? (float) ($offboarding->notice_pay_amount ?? 0) : 0;

        // Loan/Advance deductions (outstanding)
        $loanDeduction    = $employee->getLoanDeduction($lwd->month, $lwd->year) ?? 0;
        $advanceDeduction = $employee->getAdvanceDeduction($lwd->month, $lwd->year) ?? 0;
        $deductionsTotal  = round($loanDeduction + $advanceDeduction, 2);

        $netSettlement = round($basicTillLwd + $leaveEncashment + $gratuity + $noticePay - $deductionsTotal, 2);

        DB::transaction(function () use ($offboarding, $summary, $policies, $basicTillLwd, $leaveEncashment, $gratuity, $deductionsTotal, $netSettlement) {
            $updateData = [
                'basic_salary_till_lwd'   => $basicTillLwd,
                'leave_encashment_amount' => $leaveEncashment,
                'gratuity_amount'         => $gratuity,
                'deductions_total'        => $deductionsTotal,
                'net_settlement_amount'   => max(0, $netSettlement),
            ];

            if ($summary['all_cleared']
                && (!$policies['require_exit_interview'] || $offboarding->exitInterview()->exists())
                && in_array($offboarding->status, ['in_progress', 'clearance_pending', 'exit_interview_pending'], true)) {
                $updateData['status'] = 'settlement_pending';
            }

            $offboarding->update($updateData);

            // Sync any legacy settlement checklist row
            $offboarding->tasks()->where('task_type', 'salary_settlement')->update([
                'status'       => 'completed',
                'completed_at' => now(),
            ]);
        });

        return back()->with([
            'success'    => 'Settlement preview calculated.',
            'settlement' => [
                'basic_till_lwd'    => $basicTillLwd,
                'leave_encashment'  => $leaveEncashment,
                'gratuity'          => $gratuity,
                'notice_pay'        => $noticePay,
                'deductions_total'  => $deductionsTotal,
                'net_settlement'    => max(0, $netSettlement),
                'years_of_service'  => $yearsOfService,
                'worked_days'       => $workedDays,
                'daily_rate'        => round($dailyRate, 2),
            ],
        ]);
    }

    // ─── Complete ────────────────────────────────────────────────────────────────

    public function complete(Request $request, OffboardingRequest $offboarding)
    {
        $user = Auth::user();
        if (!$user->isAdmin() && !$user->isHR() && !in_array($user->role, ['payroll', 'finance'], true)
            && !$user->hasPermission('manage-offboarding-settlement')) {
            abort(403, 'Unauthorized. Only HR, Payroll, or Administrator can complete offboarding.');
        }
        $this->assertCanManageOffboarding($user, $offboarding);

        $request->validate([
            'actual_last_working_day' => ['required', 'date'],
        ]);

        $offboarding->loadMissing('employee');
        $empCompanyId = $offboarding->employee?->company_id;
        $policies = $this->getOffboardingPolicies($empCompanyId);
        $summary = $this->computeClearanceSummary($offboarding, $policies);

        if (!$summary['all_cleared']) {
            return back()->withErrors(['error' => 'Cannot complete offboarding until all required departmental clearances are finished.']);
        }

        if ($policies['require_exit_interview'] && !$offboarding->exitInterview()->exists()) {
            return back()->withErrors(['error' => 'Exit interview is required by company policy before completing offboarding.']);
        }

        $completedNow = DB::transaction(function () use ($offboarding, $request, $policies) {
            $locked = OffboardingRequest::whereKey($offboarding->id)->lockForUpdate()->firstOrFail();

            if (in_array($locked->status, ['completed', 'cancelled'], true)) {
                return false;
            }

            $locked->update([
                'status'                  => 'completed',
                'actual_last_working_day' => $request->actual_last_working_day,
                'completed_at'            => now(),
                'settlement_approved'     => true,
                'settlement_approved_by'  => Auth::id(),
                'settlement_approved_at'  => now(),
            ]);

            $exitStatus = match($locked->separation_reason) {
                'termination'         => 'Terminated',
                'contract_completion' => 'End of Contract',
                'absconding'          => 'Abscond',
                default               => 'Resigned',
            };

            $empUpdate = [
                'exit_status' => $exitStatus,
                'exit_date'   => $request->actual_last_working_day,
                'exit_reason' => $locked->remarks ?? 'Separation completed through Offboarding process.',
            ];
            if ($policies['auto_archive_employee_on_complete']) {
                $empUpdate['manual_status'] = 'inactive';
            }

            $locked->employee?->update($empUpdate);

            return true;
        });

        if (!$completedNow) {
            return back()->withErrors(['error' => 'This offboarding request is already completed or cancelled.']);
        }

        $offboarding->refresh();

        // Notify the employee about completion
        NotificationService::notifyEmployee(
            $offboarding->employee_id,
            new OffboardingNotification(
                $offboarding,
                'Offboarding Completed',
                'Your offboarding process has been completed. Your experience & relieving certificate is now available for download.',
                'offboarding_completed'
            )
        );

        // Auto-send relieving certificate by email if setting is enabled
        if ($policies['offboarding_send_email']) {
            try {
                $this->dispatchRelievingEmail($offboarding);
            } catch (\Exception $e) {
                \Illuminate\Support\Facades\Log::error('Auto relieving email failed: ' . $e->getMessage());
            }
        }

        // Optional SMS alert if enabled
        if ($policies['offboarding_send_sms'] && !empty($offboarding->employee?->mobile)) {
            try {
                app(\App\Services\SmsService::class)->sendSms(
                    $offboarding->employee->mobile,
                    "Your offboarding ({$offboarding->request_number}) has been completed.",
                    $empCompanyId
                );
            } catch (\Exception $e) {
                \Illuminate\Support\Facades\Log::error('Offboarding SMS notification failed: ' . $e->getMessage());
            }
        }

        return redirect()->route('offboarding.show', $offboarding)
            ->with('success', 'Offboarding completed. Employee record updated and relieving certificate processed.');
    }

    // ─── Unlock / Reactivate Profile ─────────────────────────────────────────────

    public function unlockProfile(Request $request, OffboardingRequest $offboarding)
    {
        $user = Auth::user();
        if (!$user->isAdmin() && !$user->isHR() && !$user->hasPermission('unlock-employee-profile')) {
            abort(403, 'Unauthorized. Only HR or Administrator can unlock an employee profile.');
        }
        $this->assertCanManageOffboarding($user, $offboarding);

        DB::transaction(function () use ($offboarding) {
            $offboarding->employee->update([
                'manual_status'     => 'active',
                'exit_status'       => null,
                'exit_date'         => null,
                'exit_reason'       => null,
            ]);

            $offboarding->update([
                'status' => 'settlement_pending',
            ]);
        });

        return back()->with('success', 'Employee profile has been successfully unlocked and reactivated.');
    }

    // ─── Destroy ─────────────────────────────────────────────────────────────────

    public function destroy(OffboardingRequest $offboarding)
    {
        // Only management roles (or the employee who raised the request) may
        // delete an offboarding request. Without this guard any authenticated
        // employee could delete another employee's request and its document.
        $this->assertCanManageOffboarding(Auth::user(), $offboarding);

        if (!in_array($offboarding->status, ['draft', 'pending_approval', 'cancelled'])) {
            return back()->withErrors(['error' => 'Only draft or cancelled requests can be deleted.']);
        }

        if ($offboarding->supporting_document) {
            Storage::disk('public')->delete($offboarding->supporting_document);
        }

        $offboarding->delete();

        return redirect()->route('offboarding.index')
            ->with('success', 'Offboarding request deleted.');
    }

    /**
     * Build the relieving certificate PDF using configured template and signatory settings.
     */
    private function buildRelievingLetterPdf(OffboardingRequest $offboarding)
    {
        $offboarding->loadMissing(['employee.company', 'employee.department']);
        $employee = $offboarding->employee;
        $company  = $employee?->company;
        $companyId = $company?->id ?? null;

        $allowed  = ['relieving_letter', 'relieving_letter_classic', 'relieving_letter_modern', 'relieving_letter_comprehensive'];
        $template = Setting::get('relieving_letter_template', 'relieving_letter', $companyId);
        if (!in_array($template, $allowed, true)) {
            $template = 'relieving_letter';
        }

        $signatoryName = Setting::get('relieving_letter_signatory_name', 'Authorized Signatory', $companyId);
        $signatoryTitle = Setting::get('relieving_letter_signatory_title', 'Human Resources & People Operations', $companyId);

        return \Barryvdh\DomPDF\Facade\Pdf::loadView('pdf.' . $template, [
            'offboarding'    => $offboarding,
            'employee'       => $employee,
            'company'        => $company,
            'signatoryName'  => $signatoryName,
            'signatoryTitle' => $signatoryTitle,
        ])->setPaper('a4', 'portrait');
    }

    // ─── Relieving Letter: Download PDF ─────────────────────────────────────────

    public function generateRelievingLetter(OffboardingRequest $offboarding)
    {
        $this->assertCanManageOffboarding(Auth::user(), $offboarding);
        $pdf = $this->buildRelievingLetterPdf($offboarding);
        $employee = $offboarding->employee;

        $safeEmpName = preg_replace('/[\/\\\\\x00-\x1F]+/', '_', (string) ($employee?->name ?? 'Employee'));
        $fileName = 'Relieving_Certificate_' . str_replace(' ', '_', $safeEmpName) . '_' . now()->format('Ymd') . '.pdf';
        return $pdf->download($fileName);
    }

    // ─── Relieving Letter: Inline Preview ────────────────────────────────────────

    public function previewRelievingLetter(OffboardingRequest $offboarding)
    {
        $this->assertCanManageOffboarding(Auth::user(), $offboarding);
        $pdf = $this->buildRelievingLetterPdf($offboarding);
        $employee = $offboarding->employee;

        $fileName = 'Preview_Relieving_' . ($employee?->employee_code ?? $employee?->id ?? $offboarding->id) . '.pdf';
        return $pdf->stream($fileName);
    }

    // ─── Relieving Letter: Send by Email ─────────────────────────────────────────

    public function sendRelievingEmail(Request $request, OffboardingRequest $offboarding)
    {
        $user = Auth::user();
        if (!$user->isAdmin() && !$user->isHR()) {
            abort(403, 'Unauthorized. Only HR or Administrator can send relieving certificates.');
        }
        $this->assertCanManageOffboarding($user, $offboarding);

        if ($offboarding->status !== 'completed') {
            return back()->withErrors(['error' => 'Relieving certificate can only be sent after offboarding is fully completed.']);
        }

        try {
            $this->dispatchRelievingEmail($offboarding);
            return back()->with('success', 'Relieving certificate successfully sent to ' . ($offboarding->employee->email ?? 'employee') . ' by email.');
        } catch (\Exception $e) {
            \Illuminate\Support\Facades\Log::error('Relieving email failed: ' . $e->getMessage());
            return back()->withErrors(['error' => 'Failed to send email: ' . $e->getMessage()]);
        }
    }

    /**
     * Shared helper: build the PDF and dispatch RelievingCertificateMail.
     */
    private function dispatchRelievingEmail(OffboardingRequest $offboarding): void
    {
        $offboarding->loadMissing(['employee.company', 'employee.department']);
        $employee = $offboarding->employee;

        if (!$employee || !$employee->email) {
            return;
        }

        $pdf = $this->buildRelievingLetterPdf($offboarding);
        $pdfContent = $pdf->output();
        $safeName   = preg_replace('/[\/\\\\\x00-\x1F]+/', '_', (string) $employee->name);
        $fileName   = 'Relieving_Certificate_' . str_replace(' ', '_', $safeName) . '_' . now()->format('Ymd') . '.pdf';

        Mail::to($employee->email)
            ->queue(new RelievingCertificateMail($offboarding, $pdfContent, $fileName));
    }
}
