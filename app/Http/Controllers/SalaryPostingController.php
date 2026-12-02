<?php

namespace App\Http\Controllers;

use App\Models\SalaryPosting;
use App\Models\Employee;
use App\Models\Setting;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Inertia\Inertia;

use App\Services\PayrollService;

class SalaryPostingController extends Controller
{
    protected $payrollService;

    public function __construct(PayrollService $payrollService)
    {
        $this->payrollService = $payrollService;
    }

    /**
     * A validation rule that only accepts an employee of the caller's tenant.
     *
     * SECURITY (HIGH-05): the plain `exists:employees,id` rule queries the
     * table directly and therefore bypasses the BelongsToCompany global scope.
     * A payroll manager of company A could point a posting at an employee of
     * company B and the write succeeded. This rule adds the company
     * constraint to the lookup query, so a foreign employee fails validation
     * with a clean 422 and nothing is written.
     *
     * The constraint mirrors the global scope exactly: a non-admin is limited
     * to `employees.company_id = <their company>`, and admins are unrestricted
     * (the scope also exempts admins).
     */
    private function employeeExistsRule($user): \Illuminate\Validation\Rules\Exists
    {
        return Rule::exists('employees', 'id')->where(function ($query) use ($user) {
            // Admins are superusers across tenants - no restriction, exactly
            // like the BelongsToCompany scope.
            if ($user->isAdmin()) {
                return;
            }

            $companyId = $this->companyIdFor($user);

            if ($companyId === null) {
                // A non-admin without any tenant context may not reference any
                // employee. Deny by default rather than allow everything.
                $query->whereRaw('1 = 0');

                return;
            }

            $query->where('company_id', $companyId);
        });
    }

    /**
     * Resolve an employee for a payroll write and enforce tenant isolation.
     *
     * SECURITY (HIGH-05): the backstop for every write path. The employee is
     * resolved through the SCOPED model, so an employee of another tenant
     * resolves to null, and the company is then verified explicitly. A
     * mismatch is refused with 403 and an unknown employee with 404 - both
     * BEFORE any row is written.
     *
     * SECURITY (LOW-05): the previous code dereferenced the result of
     * Employee::find() without a null check, which produced a 500 ("Attempt
     * to read property on null") and leaked whether the id existed in another
     * tenant.
     */
    private function resolveEmployee(int $employeeId, $user)
    {
        // Scoped lookup: the BelongsToCompany global scope hides employees of
        // other tenants, so a foreign id resolves to null.
        $employee = Employee::find($employeeId);

        if ($employee === null) {
            abort(404, 'Employee not found.');
        }

        // Admins are trusted across tenants; everyone else must match.
        if (! $user->isAdmin()) {
            $companyId = $this->companyIdFor($user);

            if ($companyId === null || (int) $employee->company_id !== (int) $companyId) {
                abort(403, 'You are not authorized to manage payroll for this employee.');
            }
        }

        return $employee;
    }

    /**
     * The company the authenticated user acts for.
     *
     * `company_id` is read from the user row first; the employee profile is
     * only consulted as a fallback. The lookup uses a raw DB query on purpose:
     * resolving the employee through the model would trigger the
     * BelongsToCompany scope, which is exactly what is being determined here.
     */
    private function companyIdFor($user): ?int
    {
        if (! empty($user->company_id)) {
            return (int) $user->company_id;
        }

        if (! empty($user->employee_id)) {
            $companyId = \Illuminate\Support\Facades\DB::table('employees')
                ->where('id', $user->employee_id)
                ->value('company_id');

            return $companyId === null ? null : (int) $companyId;
        }

        return null;
    }

    /**
     * Get the authenticated user's company_id
     */
    private function getUserCompanyId()
    {
        $user = auth()->user();
        return $user && $user->employee_id && $user->employee
            ? $user->employee->company_id
            : null;
    }
    public function index(Request $request)
    {
        $month = $request->query('month', now()->month);
        $year = $request->query('year', now()->year);
        $companyId = $request->query('company_id');
        $departmentId = $request->query('department_id');
        $employeeId = $request->query('employee_id');

        $query = SalaryPosting::with(['employee.company', 'employee.department'])
            ->where('month', $month)
            ->where('year', $year);
        $user = auth()->user();

        if ($companyId) {
            $query->whereHas('employee', function ($q) use ($companyId) {
                $q->where('company_id', $companyId);
            });
        }
        if ($departmentId) {
            $query->whereHas('employee', function ($q) use ($departmentId) {
                $q->where('department_id', $departmentId);
            });
        }
        if ($employeeId) {
            $query->where('employee_id', $employeeId);
        }

        // Permission-based filtering: employees without view-salary-postings for all see only their own
        if (!$user->isAdmin() && !$user->hasPermission('view-salary-postings') && $user->employee_id) {
            // Employees can only see their own salary postings
            $query->where('employee_id', $user->employee_id);
        }

        $salaryPostings = $query->latest()->paginate(10)->withQueryString();

        $companies = [];
        if ($user->isAdmin()) {
            $companies = \App\Models\Company::orderBy('name')->get(['id', 'name']);
        }
        
        $departments = \App\Models\Department::orderBy('name')->get(['id', 'name', 'company_id']);
        $employees = Employee::active()->orderBy('name')->get(['id', 'name', 'employee_code', 'company_id', 'department_id']);

        return Inertia::render('Salary/Index', [
            'salaryPostings' => $salaryPostings,
            'month' => $month,
            'year' => $year,
            'companyId' => $companyId,
            'departmentId' => $departmentId,
            'employeeId' => $employeeId,
            'companies' => $companies,
            'departments' => $departments,
            'employees' => $employees,
            'userRole' => $user->role,
        ]);
    }

    public function create()
    {
        $user = auth()->user();
        if (!$user->isAdmin() && !$user->hasPermission('manage-payroll')) {
            abort(403, 'Unauthorized. You do not have permission to manage payroll.');
        }

        // Employee::active() is already scoped by BelongsToCompany
        $employees = Employee::active()->orderBy('name')
            ->with(['company:id,name', 'department:id,name'])
            ->get(['id', 'name', 'employee_code', 'basic_salary', 'company_id', 'department_id', 'manual_status', 'exit_status']);

        // Fetch all companies if super admin
        $companies = [];
        if ($user->isAdmin()) {
            $companies = \App\Models\Company::orderBy('name')->get(['id', 'name']);
        }

        // SalaryComponent is also scoped by BelongsToCompany
        $salaryComponents = \App\Models\SalaryComponent::where('is_active', true)->get();

        return Inertia::render('Salary/Create', [
            'employees' => $employees,
            'salaryComponents' => $salaryComponents,
            'companies' => $companies,
        ]);
    }

    public function store(Request $request)
    {
        $user = auth()->user();
        if (!$user->isAdmin() && !$user->hasPermission('manage-payroll')) {
            abort(403, 'Unauthorized. You do not have permission to manage payroll.');
        }

        $validated = $request->validate([
            // SECURITY (HIGH-05): tenant constrained - see employeeExistsRule().
            'employee_id' => ['required', $this->employeeExistsRule($user)],
            'month' => 'required|integer|between:1,12',
            'year' => 'required|integer|min:2000|max:2100',
            'basic_salary' => 'required|numeric|min:0',
            'allowances' => 'nullable|array',
            'deductions' => 'nullable|array',
            'overtime_amount' => 'nullable|numeric|min:0',
            'leave_deduction' => 'nullable|numeric|min:0',
        ]);

        // SECURITY (HIGH-05, LOW-05): resolve through the scoped model and
        // refuse a cross-tenant employee before anything is written.
        $employee = $this->resolveEmployee((int) $validated['employee_id'], $user);

        // 1. Check if employee is active
        if (!$employee->is_active) {
            return redirect()->back()->withErrors(['employee_id' => 'Cannot create salary for an inactive employee.']);
        }

        // 2. Check for duplicate posting
        $exists = SalaryPosting::where('employee_id', $validated['employee_id'])
            ->where('month', $validated['month'])
            ->where('year', $validated['year'])
            ->exists();

        if ($exists) {
            return redirect()->back()->withErrors(['employee_id' => 'Salary already created for this employee for the selected month and year.']);
        }


        // Ensure numeric fields are not null
        $validated['overtime_amount'] = $validated['overtime_amount'] ?? 0;
        $validated['leave_deduction'] = $validated['leave_deduction'] ?? 0;
        $validated['allowances'] = $validated['allowances'] ?? [];
        $validated['deductions'] = $validated['deductions'] ?? [];

        // Create missing salary components manually added
        $this->ensureComponentsExist($validated['allowances'], 'allowance', $employee->company_id);
        $this->ensureComponentsExist($validated['deductions'], 'deduction', $employee->company_id);

        // Calculate net salary
        $netSalary = $validated['basic_salary']
            + array_sum($validated['allowances'])
            + $validated['overtime_amount']
            - array_sum($validated['deductions'])
            - $validated['leave_deduction'];

        $validated['net_salary'] = max(0, $netSalary);
        $validated['status'] = 'draft';
        $validated['posted_by'] = auth()->id();

        SalaryPosting::create($validated);
        return redirect()->route('salary-postings.index')->with('success', 'Salary posting created successfully!');
    }

    public function show(SalaryPosting $salaryPosting)
    {
        $user = auth()->user();
        if (!$user->isAdmin() && !$user->hasPermission('view-salary-postings') && $salaryPosting->employee_id != $user->employee_id) {
            abort(403, 'Unauthorized access.');
        }

        // Global scope BelongsToCompany already ensures users can only see records from their company.
        // Super admins bypass this as per the trait logic.

        $salaryPosting->load(['employee.company', 'employee.department', 'poster', 'approver']);

        $startDate = \Carbon\Carbon::create($salaryPosting->year, $salaryPosting->month, 1)->startOfMonth();
        $endDate = $startDate->copy()->endOfMonth();

        $loanInstallments = \App\Models\LoanInstallment::whereHas('loan', function ($query) use ($salaryPosting) {
            $query->where('employee_id', $salaryPosting->employee_id)
                  ->where('repayment_method', 'salary_deduction')
                  ->where('status', 'disbursed');
        })
            ->with('loan')
            ->whereBetween('due_date', [$startDate->toDateString(), $endDate->toDateString()])
            ->get();

        $advances = \App\Models\Advance::where('employee_id', $salaryPosting->employee_id)
            ->whereBetween('repayment_date', [$startDate->toDateString(), $endDate->toDateString()])
            ->get();

        $payrollDetails = null;
        try {
            $payrollDetails = $this->payrollService->calculateMonthlyPayroll(
                $salaryPosting->employee_id,
                $salaryPosting->month,
                $salaryPosting->year
            );
        } catch (\Exception $e) {
            \Illuminate\Support\Facades\Log::error("Failed to load payroll details for Show page: " . $e->getMessage());
        }

        return Inertia::render('Salary/Show', [
            'salaryPosting' => $salaryPosting,
            'loanInstallments' => $loanInstallments,
            'advances' => $advances,
            'userRole' => $user->role,
            'payrollDetails' => $payrollDetails,
        ]);
    }

    public function edit(SalaryPosting $salaryPosting)
    {
        $user = auth()->user();
        if (!$user->isAdmin() && !$user->hasPermission('manage-payroll')) {
            abort(403, 'Unauthorized. You do not have permission to manage payroll.');
        }

        $query = Employee::active()->orderBy('name');

        // If current employee is inactive, we still need them in the list to avoid empty selection
        if ($salaryPosting->employee && !$salaryPosting->employee->is_active) {
            $query->orWhere('id', $salaryPosting->employee_id);
        }

        $employees = $query->with(['company:id,name', 'department:id,name'])
            ->get(['id', 'name', 'employee_code', 'basic_salary', 'company_id', 'department_id', 'manual_status', 'exit_status']);

        // Fetch all companies if admin
        $companies = [];
        if ($user->isAdmin()) {
            $companies = \App\Models\Company::orderBy('name')->get(['id', 'name']);
        }

        $salaryComponents = \App\Models\SalaryComponent::where('is_active', true)->get();

        $payrollDetails = null;
        try {
            $payrollDetails = $this->payrollService->calculateMonthlyPayroll(
                $salaryPosting->employee_id,
                $salaryPosting->month,
                $salaryPosting->year
            );
        } catch (\Exception $e) {
            \Illuminate\Support\Facades\Log::error("Failed to load payroll details for Edit page: " . $e->getMessage());
        }

        return Inertia::render('Salary/Edit', [
            'salaryPosting' => $salaryPosting,
            'employees' => $employees,
            'salaryComponents' => $salaryComponents,
            'companies' => $companies,
            'payrollDetails' => $payrollDetails,
        ]);
    }

    public function update(Request $request, SalaryPosting $salaryPosting)
    {
        $user = auth()->user();
        if (!$user->isAdmin() && !$user->hasPermission('manage-payroll')) {
            abort(403, 'Unauthorized. You do not have permission to manage payroll.');
        }

        if (!$user->isAdmin() && !$user->canAccessCompany($salaryPosting->employee?->company_id)) {
            abort(403, 'Unauthorized access.');
        }

        if ($salaryPosting->status === 'approved') {
            return redirect()->back()->with('error', 'Approved salary postings cannot be modified.');
        }

        $validated = $request->validate([
            // SECURITY (HIGH-05): tenant constrained - see employeeExistsRule().
            'employee_id' => ['required', $this->employeeExistsRule($user)],
            'month' => 'required|integer|between:1,12',
            'year' => 'required|integer|min:2000|max:2100',
            'basic_salary' => 'required|numeric|min:0',
            'allowances' => 'nullable|array',
            'deductions' => 'nullable|array',
            'overtime_amount' => 'nullable|numeric|min:0',
            'leave_deduction' => 'nullable|numeric|min:0',
        ]);

        // SECURITY (HIGH-05, LOW-05): resolve through the scoped model and
        // refuse a cross-tenant employee before anything is written.
        $employee = $this->resolveEmployee((int) $validated['employee_id'], $user);

        // 1. Check if employee is active
        if (!$employee->is_active && $employee->id != $salaryPosting->employee_id) {
            return redirect()->back()->withErrors(['employee_id' => 'Cannot assign salary to an inactive employee.']);
        }

        // 2. Check for duplicate posting if employee/month/year changed
        if (
            $validated['employee_id'] != $salaryPosting->employee_id ||
            $validated['month'] != $salaryPosting->month ||
            $validated['year'] != $salaryPosting->year
        ) {

            $exists = SalaryPosting::where('employee_id', $validated['employee_id'])
                ->where('month', $validated['month'])
                ->where('year', $validated['year'])
                ->where('id', '!=', $salaryPosting->id)
                ->exists();

            if ($exists) {
                return redirect()->back()->withErrors(['employee_id' => 'Salary already exists for this employee for the selected month and year.']);
            }
        }

        // Ensure numeric fields are not null
        $validated['overtime_amount'] = $validated['overtime_amount'] ?? 0;
        $validated['leave_deduction'] = $validated['leave_deduction'] ?? 0;
        $validated['allowances'] = $validated['allowances'] ?? [];
        $validated['deductions'] = $validated['deductions'] ?? [];

        // Create missing salary components manually added
        $this->ensureComponentsExist($validated['allowances'], 'allowance', $employee->company_id);
        $this->ensureComponentsExist($validated['deductions'], 'deduction', $employee->company_id);

        // Recalculate net salary
        $netSalary = $validated['basic_salary']
            + array_sum($validated['allowances'])
            + $validated['overtime_amount']
            - array_sum($validated['deductions'])
            - $validated['leave_deduction'];

        $validated['net_salary'] = max(0, $netSalary);
        $salaryPosting->update($validated);

        return redirect()->route('salary-postings.show', $salaryPosting)->with('success', 'Salary posting updated successfully!');
    }

    public function destroy(SalaryPosting $salaryPosting)
    {
        $user = auth()->user();
        if (!$user->isAdmin() && !$user->hasPermission('manage-payroll')) {
            abort(403, 'Unauthorized. You do not have permission to manage payroll.');
        }

        if (!$user->isAdmin() && !$user->canAccessCompany($salaryPosting->employee?->company_id)) {
            abort(403, 'Unauthorized access.');
        }

        if ($salaryPosting->status === 'approved') {
            return redirect()->back()->with('error', 'Approved salary postings cannot be deleted.');
        }

        $salaryPosting->delete();
        return redirect()->route('salary-postings.index')->with('success', 'Salary posting deleted successfully!');
    }

    public function generateSlip(SalaryPosting $salaryPosting, \Illuminate\Http\Request $request)
    {
        $user = auth()->user();
        if (!$user->isAdmin() && !$user->hasPermission('view-salary-postings') && $salaryPosting->employee_id != $user->employee_id) {
            abort(403, 'Unauthorized access.');
        }

        if (!$user->isAdmin() && $user->employee_id && $salaryPosting->employee->company_id != $user->employee->company_id) {
            abort(403, 'Unauthorized access.');
        }

        $salaryPosting->load(['employee.company', 'employee.department', 'poster', 'approver']);

        // Load loan installments for this month
        $month = $salaryPosting->month;
        $year = $salaryPosting->year;
        $employeeId = $salaryPosting->employee_id;
        $startDate = \Carbon\Carbon::create($year, $month, 1)->startOfMonth();
        $endDate = $startDate->copy()->endOfMonth();

        $loanInstallments = \App\Models\LoanInstallment::with('loan')
            ->whereHas('loan', function ($query) use ($employeeId) {
                $query->where('employee_id', $employeeId)
                      ->where('status', 'disbursed');
            })
            ->whereBetween('due_date', [$startDate->toDateString(), $endDate->toDateString()])
            ->get();

        $advances = \App\Models\Advance::where('employee_id', $employeeId)
            ->whereBetween('repayment_date', [$startDate->toDateString(), $endDate->toDateString()])
            ->get();

        // Calculate Overtime Details Breakdown
        $employee = $salaryPosting->employee;
        $companyId = $employee ? $employee->company_id : null;
        $departmentId = $employee ? $employee->department_id : null;
        $payrollService = app(\App\Services\PayrollService::class);

        $daysPerMonth = $employee && $employee->department
            ? $employee->department->getWorkingDaysPerMonth($companyId)
            : (int) \App\Models\Setting::get('default_working_days_per_month', 30, $companyId, $departmentId);
        if ($daysPerMonth <= 0) $daysPerMonth = 30;

        $workHoursPerDay = $employee && $employee->department
            ? $employee->department->getWorkingHours($companyId)
            : (float) \App\Models\Setting::get('default_working_hours_per_day', 8, $companyId, $departmentId);
        if ($workHoursPerDay <= 0) $workHoursPerDay = 8;

        $hourlyRate = $employee ? $payrollService->getHourlyRate($employee) : 0;
        $otRate = $employee ? $payrollService->getOvertimeRate($employee) : 0;

        $totalOtHours = \App\Models\EmployeeAttendance::where('employee_id', $employeeId)
            ->whereBetween('date', [$startDate->toDateString(), $endDate->toDateString()])
            ->sum('ot') ?: 0;

        if ($salaryPosting->overtime_amount > 0 && $totalOtHours == 0 && $otRate > 0) {
            $totalOtHours = round($salaryPosting->overtime_amount / $otRate, 2);
        }

        $overtimeDetails = [
            'hours' => (float) round($totalOtHours, 2),
            'hourly_rate' => (float) round($hourlyRate, 2),
            'overtime_rate' => (float) round($otRate, 2),
            'days_per_month' => $daysPerMonth,
            'hours_per_day' => $workHoursPerDay,
            'mode' => \App\Models\Setting::get('overtime_calculation_mode', 'base_salary', $companyId, $departmentId),
        ];

        if ($request->has('download')) {
            if ($salaryPosting->status !== 'approved') {
                return back()->with('error', 'You cannot download an unapproved salary slip.');
            }
            $globalSettings = \App\Models\Setting::whereNull('company_id')->pluck('value', 'key')->toArray();
            $companySettings = $companyId ? \App\Models\Setting::where('company_id', $companyId)->pluck('value', 'key')->toArray() : [];
            $appSettings = array_merge($globalSettings, $companySettings);
            $pdf = \Barryvdh\DomPDF\Facade\Pdf::loadView('pdf.salary_slip', [
                'salaryPosting' => $salaryPosting,
                'loanInstallments' => $loanInstallments,
                'advances' => $advances,
                'appSettings' => $appSettings,
                'overtimeDetails' => $overtimeDetails,
            ]);
            $safeEmpName = preg_replace('/[\/\\\\\x00-\x1F]+/', '_', (string) ($salaryPosting->employee?->name ?? 'Employee'));
            return $pdf->download('Salary_Slip_' . str_replace(' ', '_', $safeEmpName) . '_' . $month . '_' . $year . '.pdf');
        }

        return inertia('Salary/Slip', [
            'salaryPosting' => $salaryPosting,
            'loanInstallments' => $loanInstallments,
            'advances' => $advances,
            'overtimeDetails' => $overtimeDetails,
        ]);
    }

    public function reject(Request $request, SalaryPosting $salaryPosting)
    {
        $user = auth()->user();
        if (!$user->isAdmin() && !$user->isHR() && !$user->isManager() && !$user->hasPermission('approve-salary-postings')) {
            abort(403, 'Unauthorized.');
        }

        if (!$user->isAdmin() && !$user->canAccessCompany($salaryPosting->employee?->company_id)) {
            abort(403, 'Unauthorized access.');
        }

        if ($salaryPosting->status === 'approved') {
            return redirect()->back()->with('error', 'Approved salary postings cannot be rejected.');
        }

        $salaryPosting->update([
            'status' => 'rejected',
            'approved_by' => null,
            'approved_at' => null,
        ]);

        return redirect()->back()->with('success', 'Salary posting rejected.');
    }

    public function approve(Request $request, SalaryPosting $salaryPosting)
    {
        // Only admin, HR, and authorized users can approve salary postings
        $user = auth()->user();
        if (!$user->isAdmin() && !$user->isHR() && !$user->isManager() && !$user->hasPermission('approve-salary-postings')) {
            abort(403, 'Unauthorized. Only authorized users can approve salary postings.');
        }

        $salaryPosting->loadMissing('employee');
        if (!$user->isAdmin() && !$user->canAccessCompany($salaryPosting->employee?->company_id)) {
            abort(403, 'Unauthorized access.');
        }

        if (!$user->isAdmin() && $user->employee_id && (int) $salaryPosting->employee_id === (int) $user->employee_id) {
            abort(403, 'Unauthorized. You cannot approve your own salary posting.');
        }

        $approvedNow = DB::transaction(function () use ($salaryPosting, $user) {
            $locked = SalaryPosting::whereKey($salaryPosting->id)->lockForUpdate()->first();
            if (!$locked || $locked->status === 'approved') {
                return false;
            }

            $locked->update([
                'status' => 'approved',
                'approved_by' => $user->id,
                'approved_at' => now(),
            ]);

            $this->markRepaymentsAsPaid($locked);

            if (class_exists(\App\Models\ExpenseClaim::class)) {
                $monthEnd = \Carbon\Carbon::create($locked->year, $locked->month, 1)->endOfMonth();
                \App\Models\ExpenseClaim::where('employee_id', $locked->employee_id)
                    ->where('status', 'finance_approved')
                    ->where('reimbursement_method', 'payroll')
                    ->where('reimbursement_status', 'pending')
                    ->where('expense_date', '<=', $monthEnd->toDateString())
                    ->update([
                        'reimbursement_status' => 'included_in_payroll',
                        'salary_posting_id' => $locked->id,
                        'paid_at' => now(),
                        'paid_by' => $user->id,
                        'payment_reference' => "Payroll " . date('F Y', mktime(0, 0, 0, $locked->month, 1, $locked->year)) . " (Slip #{$locked->id})",
                        'is_locked' => true,
                    ]);
            }

            return true;
        });

        if (!$approvedNow) {
            return redirect()->back()->with('error', 'This salary posting has already been approved.');
        }

        $salaryPosting->refresh();
        $this->notifyEmployee($salaryPosting->employee_id, new \App\Notifications\SalaryGenerated($salaryPosting));

        // Notify Management Stakeholders (Admins, HR, Managers)
        \App\Services\NotificationService::notifyManagementStakeholders(
            new \App\Notifications\GenericHrNotification(
                'Salary Posting Approved',
                "{$user->name} approved salary posting for {$salaryPosting->employee?->name} ({$salaryPosting->month}/{$salaryPosting->year}).",
                route('salary-postings.show', $salaryPosting),
                'salary_approved'
            ),
            $salaryPosting->employee?->company_id,
            $salaryPosting->employee?->department_id,
            $user->id
        );

        return redirect()->back()->with('success', 'Salary posting approved successfully!');
    }

    public function calculateSalary(Request $request)
    {
        $user = auth()->user();
        $request->validate([
            'employee_id' => 'required|exists:employees,id',
            'month' => 'required|integer|between:1,12',
            'year' => 'required|integer|min:2000|max:2100',
        ]);

        $employee = Employee::findOrFail($request->employee_id);
        if (!$user->isAdmin() && $user->employee_id && $employee->company_id != $user->employee->company_id) {
            abort(403, 'Unauthorized access.');
        }

        try {
            $data = $this->payrollService->calculateMonthlyPayroll(
                $request->employee_id,
                $request->month,
                $request->year
            );
            return response()->json(array_merge(['success' => true], $data));
        } catch (\Exception $e) {
            return response()->json(['error' => $e->getMessage()], 500);
        }
    }

    /**
     * Mark loan installments and advances for the salary month as repaid.
     */
    private function markRepaymentsAsPaid(SalaryPosting $salaryPosting)
    {
        $month = $salaryPosting->month;
        $year = $salaryPosting->year;
        $employeeId = $salaryPosting->employee_id;
        $startDate = \Carbon\Carbon::create($year, $month, 1)->startOfMonth();
        $endDate = $startDate->copy()->endOfMonth();

        // 1. Mark Loan Installments as paid if "Loan Repayment" deduction exists
        $loanDeduction = isset($salaryPosting->deductions['Loan Repayment']) ? (float)$salaryPosting->deductions['Loan Repayment'] : 0;
        
        if ($loanDeduction > 0) {
            $installments = \App\Models\LoanInstallment::whereHas('loan', function ($query) use ($employeeId) {
                $query->where('employee_id', $employeeId)
                      ->where('repayment_method', 'salary_deduction')
                      ->where('status', 'disbursed');
            })
                ->whereBetween('due_date', [$startDate->toDateString(), $endDate->toDateString()])
                ->where('status', '!=', 'paid')
                ->orderBy('due_date')
                ->get();

            $remainingAmount = $loanDeduction;
            foreach ($installments as $installment) {
                if ($remainingAmount <= 0) break;

                $payAmount = min($remainingAmount, $installment->amount);
                $installment->update([
                    'status' => $payAmount >= $installment->amount ? 'paid' : 'pending',
                    'paid_amount' => $payAmount,
                    'paid_date' => now(),
                    'remarks' => $payAmount < $installment->amount ? "Partial payment of $payAmount from salary." : "Full payment from salary.",
                ]);
                $remainingAmount -= $payAmount;

                $loan = $installment->loan;
                if ($loan) {
                    $allPaid = $loan->installments()->where('status', '!=', 'paid')->count() === 0;
                    if ($allPaid) {
                        $loan->update(['status' => 'completed']);
                        \App\Services\NotificationService::notifyEmployee($employeeId, new \App\Notifications\LoanStatusUpdated($loan, 'completed'));
                    } else {
                        \App\Services\NotificationService::notifyEmployee($employeeId, new \App\Notifications\LoanStatusUpdated($loan, 'installment_paid'));
                    }
                }
            }
        }

        // 2. Mark Advances as repaid if "Advance Repayment" deduction exists
        $advanceDeduction = isset($salaryPosting->deductions['Advance Repayment']) ? (float)$salaryPosting->deductions['Advance Repayment'] : 0;
        
        if ($advanceDeduction > 0) {
            $advances = \App\Models\Advance::where('employee_id', $employeeId)
                ->whereBetween('repayment_date', [$startDate->toDateString(), $endDate->toDateString()])
                ->where('status', 'approved')
                ->whereNull('repaid_at')
                ->orderBy('repayment_date')
                ->get();

            $remainingAmount = $advanceDeduction;
            foreach ($advances as $advance) {
                if ($remainingAmount <= 0) break;

                $payAmount = min($remainingAmount, $advance->amount);
                $isFull = $payAmount >= $advance->amount;
                $advance->update([
                    'repaid_amount' => $payAmount,
                    'repaid_at' => now(),
                    'status' => $isFull ? 'repaid' : 'approved',
                    'remarks' => $advance->remarks . (!$isFull ? "\nPartial repayment of $payAmount from salary." : "\nFull repayment from salary."),
                ]);
                $remainingAmount -= $payAmount;

                \App\Services\NotificationService::notifyEmployee(
                    $employeeId,
                    new \App\Notifications\AdvanceRepaidNotification($advance, $payAmount, $isFull)
                );
            }
        }
    }
    public function bulkAction(Request $request)
    {
        $user = auth()->user();
        if (!$user->isAdmin() && !$user->hasPermission('manage-payroll')) {
            abort(403, 'Unauthorized. You do not have permission to manage payroll.');
        }

        $request->validate([
            'ids' => 'required|array',
            'ids.*' => 'exists:salary_postings,id',
            'action' => 'required|in:approve,delete,reject',
        ]);

        // BelongsToCompany handles isolation for non-admins automatically on find/query.

        $ids = $request->ids;
        $action = $request->action;

        if (in_array($action, ['approve', 'reject'], true)) {
            if (!$user->isAdmin() && !$user->isHR() && !$user->isManager() && !$user->hasPermission('approve-salary-postings')) {
                abort(403, 'Unauthorized. You do not have permission to approve or reject salary postings.');
            }
        }

        if ($action === 'approve') {
            $count = 0;
            $firstCompanyId = null;
            DB::transaction(function () use ($ids, $user, &$count, &$firstCompanyId) {
                foreach ($ids as $id) {
                    $posting = SalaryPosting::with('employee')->whereKey($id)->lockForUpdate()->first();
                    if (!$posting || $posting->status !== 'draft') {
                        continue;
                    }
                    if (!$user->isAdmin() && !$user->canAccessCompany($posting->employee?->company_id)) {
                        continue;
                    }
                    if (!$user->isAdmin() && $user->employee_id && (int) $posting->employee_id === (int) $user->employee_id) {
                        continue;
                    }
                    $posting->update([
                        'status' => 'approved',
                        'approved_by' => $user->id,
                        'approved_at' => now(),
                    ]);
                    $this->markRepaymentsAsPaid($posting);
                    $this->notifyEmployee($posting->employee_id, new \App\Notifications\SalaryGenerated($posting));
                    if ($firstCompanyId === null) {
                        $firstCompanyId = $posting->employee?->company_id;
                    }
                    $count++;
                }
            });

            // Notify Management Stakeholders (Admins, HR, Managers)
            if ($count > 0) {
                \App\Services\NotificationService::notifyManagementStakeholders(
                    new \App\Notifications\GenericHrNotification(
                        'Salary Postings Approved',
                        "{$user->name} approved {$count} salary postings.",
                        route('salary-postings.index'),
                        'salary_approved'
                    ),
                    $firstCompanyId,
                    null,
                    $user->id
                );
            }

            return redirect()->back()->with('success', $count . ' salary postings approved successfully!');
        } elseif ($action === 'reject') {
            SalaryPosting::whereIn('id', $ids)
                ->where('status', '!=', 'approved')
                ->update(['status' => 'rejected']);
            return redirect()->back()->with('success', 'Selected salary postings rejected.');
        } elseif ($action === 'delete') {
            $deleted = SalaryPosting::whereIn('id', $ids)
                ->where('status', '!=', 'approved')
                ->delete();
            return redirect()->back()->with('success', $deleted . ' draft/rejected salary postings deleted successfully!');
        }
    }
    public function bulkGenerate(Request $request)
    {
        $user = auth()->user();
        if (!$user->isAdmin() && !$user->hasPermission('manage-payroll')) {
            abort(403, 'Unauthorized. You do not have permission to manage payroll.');
        }

        $request->validate([
            'month' => 'required|integer|between:1,12',
            'year' => 'required|integer|min:2000|max:2100',
            'company_ids' => 'nullable|array',
            'company_ids.*' => 'exists:companies,id',
            'department_ids' => 'nullable|array',
            'department_ids.*' => 'exists:departments,id',
            'employee_ids' => 'nullable|array',
            // SECURITY (HIGH-05): tenant constrained - see employeeExistsRule().
            'employee_ids.*' => ['integer', $this->employeeExistsRule($user)],
            // Keep single inputs for backward compatibility if any client triggers it
            'company_id' => 'nullable|exists:companies,id',
            'department_id' => 'nullable|exists:departments,id',
        ]);

        $month = $request->month;
        $year = $request->year;

        // Scoping is handled by BelongsToCompany on Employee::active()
        $query = Employee::active();

        // Filter by employee selection if provided
        if ($request->has('employee_ids') && is_array($request->employee_ids) && count($request->employee_ids) > 0) {
            $query->whereIn('id', $request->employee_ids);
        } else {
            // Handle multiple/single company selections
            if ($user->isAdmin()) {
                if ($request->has('company_ids') && is_array($request->company_ids) && count($request->company_ids) > 0) {
                    $query->whereIn('company_id', $request->company_ids);
                } elseif ($request->company_id) {
                    $query->where('company_id', $request->company_id);
                }
            }

            // Handle multiple/single department selections
            if ($request->has('department_ids') && is_array($request->department_ids) && count($request->department_ids) > 0) {
                $query->whereIn('department_id', $request->department_ids);
            } elseif ($request->department_id) {
                $query->where('department_id', $request->department_id);
            }
        }

        $employees = $query->get();
        $count = 0;

        foreach ($employees as $employee) {
            // Check if posting already exists
            $exists = SalaryPosting::where('employee_id', $employee->id)
                ->where('month', $month)
                ->where('year', $year)
                ->exists();

            if ($exists)
                continue;

            try {
                // Calculate salary
                $data = $this->payrollService->calculateMonthlyPayroll($employee->id, $month, $year);

                SalaryPosting::create([
                    'employee_id' => $employee->id,
                    'month' => $month,
                    'year' => $year,
                    'basic_salary' => $data['basic_salary'],
                    'allowances' => $data['allowances'],
                    'deductions' => $data['deductions'],
                    'overtime_amount' => $data['overtime_amount'],
                    'leave_deduction' => $data['leave_deduction'],
                    'net_salary' => $data['net_salary'],
                    'status' => 'draft',
                    'posted_by' => auth()->id(),
                ]);
                $count++;
            } catch (\Exception $e) {
                // Log error or continue
                continue;
            }
        }

        return redirect()->route('salary-postings.index')->with('success', "Generated salary postings for $count employees.");
    }

    public function autoUpdate(Request $request)
    {
        $user = auth()->user();
        if (!$user->isAdmin() && !$user->hasPermission('manage-payroll')) {
            abort(403, 'Unauthorized. You do not have permission to manage payroll.');
        }

        $request->validate([
            'month' => 'required|integer|between:1,12',
            'year' => 'required|integer|min:2000|max:2100',
            'company_ids' => 'nullable|array',
            'company_ids.*' => 'exists:companies,id',
            'department_ids' => 'nullable|array',
            'department_ids.*' => 'exists:departments,id',
            'employee_ids' => 'nullable|array',
            // SECURITY (HIGH-05): tenant constrained - see employeeExistsRule().
            'employee_ids.*' => ['integer', $this->employeeExistsRule($user)],
        ]);

        $month = $request->month;
        $year = $request->year;

        $query = Employee::active();

        if ($request->filled('employee_ids')) {
            $query->whereIn('id', $request->employee_ids);
        } else {
            return redirect()->back()->with('error', 'Please select at least one employee to update.');
        }

        $employees = $query->get();
        $updatedCount = 0;
        $createdCount = 0;

        foreach ($employees as $employee) {
            try {
                $data = $this->payrollService->calculateMonthlyPayroll($employee->id, $month, $year);

                $posting = SalaryPosting::where('employee_id', $employee->id)
                    ->where('month', $month)
                    ->where('year', $year)
                    ->first();

                $postingData = [
                    'basic_salary' => $data['basic_salary'],
                    'allowances' => $data['allowances'],
                    'deductions' => $data['deductions'],
                    'overtime_amount' => $data['overtime_amount'],
                    'leave_deduction' => $data['leave_deduction'],
                    'net_salary' => $data['net_salary'],
                    'posted_by' => auth()->id(),
                ];

                if ($posting) {
                    if ($posting->status !== 'approved') {
                        $posting->update($postingData);
                        $updatedCount++;
                    }
                } else {
                    $postingData['employee_id'] = $employee->id;
                    $postingData['month'] = $month;
                    $postingData['year'] = $year;
                    $postingData['status'] = 'draft';
                    SalaryPosting::create($postingData);
                    $createdCount++;
                }
            } catch (\Exception $e) {
                \Illuminate\Support\Facades\Log::error('Auto-update payroll error for employee ' . $employee->id . ': ' . $e->getMessage());
                continue;
            }
        }

        return redirect()->back()->with('success', "Payroll auto-update completed successfully. (Updated: $updatedCount, Created: $createdCount records). Approved records were skipped.");
    }

    private function ensureComponentsExist(array $components, string $type, $companyId = null)
    {
        // Fallback to user's company only if no specific company provided (and not admin)
        if (!$companyId) {
            $companyId = $this->getUserCompanyId();
        }

        // Optimization: Fetch existing components for this company OR global components first
        $existing = \App\Models\SalaryComponent::where('type', $type)
            ->where(function($query) use ($companyId) {
                $query->where('company_id', $companyId)
                      ->orWhereNull('company_id');
            })
            ->whereIn('name', array_keys($components))
            ->pluck('name')
            ->toArray();

        foreach ($components as $name => $amount) {
            if (in_array($name, $existing))
                continue;

            \App\Models\SalaryComponent::create([
                'name' => $name,
                'type' => $type,
                'is_active' => true,
                'default_amount' => $amount,
                'company_id' => $companyId,
            ]);
        }
    }
    private function notifyEmployee($employeeId, $notification)
    {
        \App\Services\NotificationService::notifyEmployee($employeeId, $notification);
    }
}
