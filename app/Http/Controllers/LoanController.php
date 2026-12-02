<?php

namespace App\Http\Controllers;

use App\Models\Loan;
use App\Models\Employee;
use App\Models\Company;
use App\Models\DropdownOption;
use App\Models\Setting;
use App\Models\User;
use App\Mail\LoanNotificationMail;
use App\Notifications\LoanInstallmentPaidAdmin;
use App\Notifications\LoanStatusUpdated;
use App\Services\WhatsAppService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Log;
use Inertia\Inertia;

class LoanController extends Controller
{
    public function index(Request $request)
    {
        $status = $request->query('status');
        $search = $request->query('search');
        $query = Loan::with('employee');

        $user = auth()->user();
        if (!$user->isAdmin() && !$user->hasPermission('view-loans')) {
             // Default behavior for employees is to see their own
        }

        // Global multi-tenancy scope handles branch isolation automatically.

        // Role-based filtering (additional to global scope)
        if ($user->isEmployee() && $user->employee_id) {
            // Employees see only their own loans
            $query->where('employee_id', $user->employee_id);
        }

        if ($search) {
            $query->where(function ($q) use ($search) {
                $q->where('loan_type', 'like', "%{$search}%")
                    ->orWhere('purpose', 'like', "%{$search}%")
                    ->orWhereHas('employee', function ($emp) use ($search) {
                        $emp->where('name', 'like', "%{$search}%")
                            ->orWhere('employee_code', 'like', "%{$search}%");
                    });
            });
        }

        if ($status) {
            $query->where('status', $status);
        }

        $loans = $query->latest()->paginate(10)->withQueryString();
        return Inertia::render('Loan/Index', [
            'loans' => $loans,
            'status' => $status,
            'search' => $search,
            'userRole' => $user->role,
        ]);
    }

    public function create()
    {
        $user = auth()->user();
        if (!$user->isAdmin() && !$user->hasPermission('create-loans')) {
             // Employees can usually create for themselves
        }

        // Role-based employee selection (Global scope handles branch isolation)
        $empQuery = Employee::query()->orderBy('name');

        if ($user->isEmployee() && $user->employee_id) {
            $empQuery->where('id', $user->employee_id);
        }

        $employees = $empQuery->get(['id', 'name', 'employee_code', 'employee_image', 'designation']);

        $loanTypes = DropdownOption::where('category', 'Loan Type')
            ->where('is_active', true)
            ->orderBy('sort_order')
            ->pluck('value');

        return Inertia::render('Loan/Create', [
            'employees' => $employees,
            'loanTypes' => $loanTypes,
            'userRole' => $user->role,
            'authEmployeeId' => $user->employee_id,
        ]);
    }

    public function store(Request $request)
    {
        $user = auth()->user();

        $validated = $request->validate([
            'employee_id' => 'required|exists:employees,id',
            'loan_type' => 'required|string|max:255',
            'amount' => 'required|numeric|min:0',
            'interest_rate' => 'nullable|numeric|min:0|max:100',
            'tenure_months' => 'required|integer|min:1',
            'start_date' => 'required|date',
            'purpose' => 'nullable|string',
            'remarks' => 'nullable|string|max:2000',
            'repayment_method' => 'nullable|string|in:salary_deduction,manual',
        ]);

        // Employees can only create loans for themselves.
        // BelongsToCompany handles multi-tenancy for managers/admins.
        if ($user->isEmployee() && $user->employee_id) {
            $validated['employee_id'] = $user->employee_id;
            $validated['interest_rate'] = 0; // Default interest 0 for employee requests
        } else {
            $validated['interest_rate'] = $validated['interest_rate'] ?? 0;
        }

        // Check Loan Limits
        $employee = Employee::findOrFail($validated['employee_id']);
        $companyId = $employee->company_id;
        $maxAmount = Setting::get('max_loan_amount', 0, $companyId);
        $maxActiveLoans = Setting::get('maximum_active_loans', 0, $companyId);

        if ($maxAmount > 0 && $validated['amount'] > $maxAmount) {
            return back()->with('error', "Loan amount exceeds the maximum limit of {$maxAmount}.");
        }

        if ($maxActiveLoans > 0) {
            $activeLoans = Loan::where('employee_id', $validated['employee_id'])
                ->whereIn('status', ['pending', 'approved', 'disbursed'])
                ->count();
            if ($activeLoans >= $maxActiveLoans) {
                return back()->with('error', "Employee has reached the maximum active loans limit of {$maxActiveLoans}.");
            }
        }

        // Calculate monthly installment
        $principal = $validated['amount'];
        $rate = ($validated['interest_rate'] ?? 0) / 100 / 12; // Monthly interest rate
        $months = $validated['tenure_months'];

        if ($rate > 0) {
            $monthlyInstallment = ($principal * $rate * pow(1 + $rate, $months)) / (pow(1 + $rate, $months) - 1);
        } else {
            $monthlyInstallment = $principal / $months;
        }

        $validated['monthly_installment'] = round($monthlyInstallment, 2);
        $validated['repayment_method'] = $validated['repayment_method'] ?? 'salary_deduction';
        $validated['status'] = 'pending';

        $loan = Loan::create($validated);
        
        // Notify designated approvers (Reporting Manager + Branch HR/Admin)
        if ($employee) {
            \App\Services\NotificationService::notifyApprovers(
                $employee,
                new \App\Notifications\LoanRequested($loan, $employee->name),
                $user->id,
                'disburse-loans'
            );
        }

        return redirect()->route('loans.index')->with('success', 'Loan request created successfully!');
    }

    public function show(Loan $loan)
    {
        $user = auth()->user();

        // Default-deny: non-privileged users must own this record.
        // The old `if ($user->isEmployee())` check was insufficient because a user
        // with role=null would bypass it — isEmployee() returns false for null roles.
        if (!$user->isAdmin() && !$user->isHR() && !$user->isManager() && !$user->hasPermission('view-loans')) {
            if ((int) $loan->employee_id !== (int) $user->employee_id) {
                abort(403, 'Unauthorized access.');
            }
        }

        $loan->load('employee', 'approver', 'installments');
        return Inertia::render('Loan/Show', [
            'loan' => $loan,
            'userRole' => $user->role,
        ]);
    }

    public function edit(Loan $loan)
    {
        $user = auth()->user();
        if ($user->isEmployee()) {
            if ($loan->employee_id != $user->employee_id) {
                abort(403, 'Unauthorized access.');
            }
            if ($loan->status !== 'pending') {
                abort(403, 'You cannot edit a loan request that is already processed.');
            }
        }

        $empQuery = Employee::query()->orderBy('name');
        if ($user->isEmployee() && $user->employee_id) {
            $empQuery->where('id', $loan->employee_id);
        }
        $employees = $empQuery->get(['id', 'name', 'employee_code']);
        $loanTypes = DropdownOption::where('category', 'Loan Type')
            ->where('is_active', true)
            ->orderBy('sort_order')
            ->pluck('value');

        return Inertia::render('Loan/Edit', [
            'loan' => $loan,
            'employees' => $employees,
            'loanTypes' => $loanTypes,
            'userRole' => $user->role,
        ]);
    }

    public function update(Request $request, Loan $loan)
    {
        $user = auth()->user();
        if ($user->isEmployee()) {
            if ($loan->employee_id != $user->employee_id) {
                abort(403, 'Unauthorized access.');
            }
            if ($loan->status !== 'pending') {
                abort(403, 'You cannot update a loan request that is already processed.');
            }
        }

        $validated = $request->validate([
            'employee_id' => 'required|exists:employees,id',
            'loan_type' => 'required|string|max:255',
            'amount' => 'required|numeric|min:0',
            'interest_rate' => 'required|numeric|min:0|max:100',
            'tenure_months' => 'required|integer|min:1',
            'start_date' => 'required|date',
            'purpose' => 'nullable|string',
            'remarks' => 'nullable|string|max:2000',
            'repayment_method' => 'nullable|string|in:salary_deduction,manual',
        ]);

        if ($user->isEmployee()) {
            $validated['employee_id'] = $user->employee_id;
        } else {
            $targetEmployee = Employee::findOrFail($validated['employee_id']);
            if ($targetEmployee->company_id !== $loan->company_id) {
                return back()->withErrors(['employee_id' => 'The selected employee must belong to the same branch.'])->withInput();
            }
        }

        // Recalculate monthly installment if amount, rate, or tenure changed
        if (
            $loan->amount != $validated['amount'] ||
            $loan->interest_rate != ($validated['interest_rate'] ?? 0) ||
            $loan->tenure_months != $validated['tenure_months']
        ) {

            $principal = $validated['amount'];
            $rate = ($validated['interest_rate'] ?? 0) / 100 / 12;
            $months = $validated['tenure_months'];

            if ($rate > 0) {
                $monthlyInstallment = ($principal * $rate * pow(1 + $rate, $months)) / (pow(1 + $rate, $months) - 1);
            } else {
                $monthlyInstallment = $principal / $months;
            }

            $validated['monthly_installment'] = round($monthlyInstallment, 2);
        }

        $loan->update($validated);
        return redirect()->route('loans.show', $loan)->with('success', 'Loan updated successfully!');
    }

    public function destroy(Loan $loan)
    {
        $user = auth()->user();
        $canManage = $user->isAdmin() || $user->isHR() || $user->hasPermission('manage-loans') || $user->hasPermission('delete-loans');
        $empId = \App\Services\EmployeeAuthorizationService::getEmployeeIdForUser($user);

        if (!$canManage) {
            if (!$empId || (int) $loan->employee_id !== (int) $empId) {
                abort(403, 'Unauthorized access.');
            }
            if ($loan->status !== 'pending') {
                abort(403, 'You cannot delete a loan request that is already processed.');
            }
        } elseif (!$user->isAdmin() && !$user->canAccessCompany($loan->company_id)) {
            abort(403, 'Unauthorized access.');
        }

        $loan->delete();
        return redirect()->route('loans.index')->with('success', 'Loan deleted successfully!');
    }

    public function approve(Request $request, Loan $loan)
    {
        $user = auth()->user();
        if (!$user->isAdmin() && !$user->isHR() && !$user->hasPermission('approve-loans')) {
            abort(403, 'Unauthorized. Only admin and HR (or those with permission) can approve loans.');
        }

        if (!$user->isAdmin() && !$user->canAccessCompany($loan->company_id)) {
            abort(403, 'Unauthorized access.');
        }
        if (!$user->isAdmin() && $user->employee_id && (int) $loan->employee_id === (int) $user->employee_id) {
            abort(403, 'Unauthorized. You cannot approve your own loan.');
        }

        $approved = DB::transaction(function () use ($loan, $user) {
            $locked = Loan::whereKey($loan->id)->lockForUpdate()->first();
            if (!$locked || $locked->status !== 'pending') {
                return false;
            }
            $locked->update([
                'status' => 'approved',
                'approved_by' => $user->id,
                'approved_at' => now(),
            ]);
            return true;
        });

        if (!$approved) {
            return redirect()->back()->with('error', 'Only pending loans can be approved.');
        }

        // Installments are activated ONLY after disbursement (for both manual and salary deduction)
        $this->notifyEmployee($loan->employee_id, new \App\Notifications\LoanStatusUpdated($loan, 'approved'));

        return redirect()->back()->with('success', 'Loan approved successfully. Installment schedule will become active upon disbursement.');
    }

    public function disburse(Request $request, Loan $loan)
    {
        $user = auth()->user();
        if (!$user->isAdmin() && !$user->isHR() && !$user->hasPermission('disburse-loans')) {
            abort(403, 'Unauthorized. Only admin and HR (or those with permission) can disburse loans.');
        }

        if (!$user->isAdmin() && !$user->canAccessCompany($loan->company_id)) {
            abort(403, 'Unauthorized access.');
        }

        $disbursed = DB::transaction(function () use ($loan) {
            $locked = Loan::whereKey($loan->id)->lockForUpdate()->first();
            if (!$locked || $locked->status !== 'approved') {
                return false;
            }
            $locked->update([
                'status'       => 'disbursed',
                'disbursed_at' => now(),
            ]);
            // Generate installments upon disbursement
            $this->generateInstallments($locked);
            return true;
        });

        if (!$disbursed) {
            return redirect()->back()->with('error', 'Loan must be approved (and not yet disbursed) before disbursement.');
        }

        $loan->refresh();
        $employee = Employee::with('company')->find($loan->employee_id);
        $company  = $employee?->company ?? Company::find($employee?->company_id);

        // -- Notify employee via Laravel notification (database) --
        $this->notifyEmployee($loan->employee_id, new LoanStatusUpdated($loan, 'disbursed'));

        if ($employee && $company) {
            $sendEmail    = Setting::get('loan_send_email', true, $company->id);
            $sendWhatsapp = Setting::get('loan_send_whatsapp', false, $company->id);

            // -- Email --
            try {
                if ($sendEmail && !empty($employee->email)) {
                    Mail::to($employee->email)->queue(
                        new LoanNotificationMail($employee, $loan, $company, 'disbursed')
                    );
                }
            } catch (\Exception $e) {
                Log::error('Loan disburse email failed: ' . $e->getMessage());
            }

            // -- WhatsApp --
            try {
                if ($sendWhatsapp && !empty($employee->mobile)) {
                    \App\Jobs\SendWhatsAppLoanNotification::dispatch($employee, $company, $loan, 'disbursed');
                }
            } catch (\Exception $e) {
                Log::error('Loan disburse WhatsApp failed: ' . $e->getMessage());
            }

            // -- SMS (always checks loan_send_sms internally) --
            try {
                $this->sendLoanSms($employee, $company, $loan, 'disbursed');
            } catch (\Exception $e) {
                Log::error('Loan disburse SMS failed: ' . $e->getMessage());
            }
        }

        return redirect()->back()->with('success', 'Loan disbursed successfully!');
    }

    public function reject(Request $request, Loan $loan)
    {
        $user = auth()->user();
        if (!$user->isAdmin() && !$user->isHR() && !$user->hasPermission('approve-loans')) {
            abort(403, 'Unauthorized. Only admin and HR (or those with permission) can reject loans.');
        }

        if (!$user->isAdmin() && !$user->canAccessCompany($loan->company_id)) {
            abort(403, 'Unauthorized access.');
        }

        $rejected = DB::transaction(function () use ($loan, $request) {
            $locked = Loan::whereKey($loan->id)->lockForUpdate()->first();
            if (!$locked || $locked->status !== 'pending') {
                return false;
            }
            $locked->update([
                'status' => 'rejected',
                'remarks' => $request->remarks ? $locked->remarks . "\nRejection Reason: " . $request->remarks : $locked->remarks,
            ]);
            return true;
        });

        if (!$rejected) {
            return redirect()->back()->with('error', 'Only pending loans can be rejected.');
        }

        $this->notifyEmployee($loan->employee_id, new \App\Notifications\LoanStatusUpdated($loan, 'rejected'));

        return redirect()->back()->with('success', 'Loan request rejected.');
    }

    public function generateInstallments(Loan $loan)
    {
        // Delete existing installments if any
        $loan->installments()->delete();

        $installments = [];
        $startDate = \Carbon\Carbon::parse($loan->start_date);
        $totalExpected = round($loan->monthly_installment * $loan->tenure_months, 2);
        $cumulative = 0;

        for ($i = 1; $i <= $loan->tenure_months; $i++) {
            $dueDate = $startDate->copy()->addMonths($i);
            $amount = $loan->monthly_installment;

            // Adjust last installment to match total expected exactly
            if ($i == $loan->tenure_months) {
                $amount = round($totalExpected - $cumulative, 2);
            }

            $installments[] = [
                'loan_id' => $loan->id,
                'installment_number' => $i,
                'due_date' => $dueDate->toDateString(),
                'amount' => $amount,
                'status' => 'pending',
                'created_at' => now(),
                'updated_at' => now(),
            ];

            $cumulative += $amount;
        }

    \App\Models\LoanInstallment::insert($installments);
    }

    public function payInstallment(\App\Models\LoanInstallment $installment)
    {
        $user = auth()->user();
        if (!$user->isAdmin() && !$user->isHR() && !$user->hasPermission('disburse-loans')) {
            abort(403, 'Unauthorized. Only admin and HR (or those with permission) can mark installments as paid.');
        }

        $installment->loadMissing('loan');
        $loan = $installment->loan;
        if (!$loan || (!$user->isAdmin() && !$user->canAccessCompany($loan->company_id))) {
            abort(403, 'Unauthorized access.');
        }

        $outcome = DB::transaction(function () use ($installment, $loan) {
            $lockedLoan = Loan::whereKey($loan->id)->lockForUpdate()->first();
            $lockedInst = \App\Models\LoanInstallment::whereKey($installment->id)->lockForUpdate()->first();

            if (!$lockedLoan || $lockedLoan->status !== 'disbursed') {
                return 'not_disbursed';
            }
            if (!$lockedInst || $lockedInst->status === 'paid') {
                return 'already_paid';
            }

            $isLate = now()->startOfDay()->gt(\Carbon\Carbon::parse($lockedInst->due_date));
            $lockedInst->update([
                'status'      => 'paid',
                'paid_amount' => $lockedInst->amount,
                'paid_date'   => now(),
                'remarks'     => $isLate
                    ? ($lockedInst->remarks ? $lockedInst->remarks . ' (Late Payment)' : 'Late Payment')
                    : $lockedInst->remarks,
            ]);

            $allPaid = $lockedLoan->installments()->where('status', '!=', 'paid')->count() === 0;
            if ($allPaid) {
                $lockedLoan->update(['status' => 'completed']);
                return 'completed';
            }

            return 'paid';
        });

        if ($outcome === 'not_disbursed') {
            return back()->with('error', 'Installments cannot be marked as paid until the loan has been disbursed.');
        }
        if ($outcome === 'already_paid') {
            return back()->with('error', 'This installment has already been paid.');
        }

        $allPaid = ($outcome === 'completed');
        $loan->refresh();
        $employee = Employee::with('company')->find($loan->employee_id);
        $company  = $employee?->company ?? Company::find($employee?->company_id);

        if ($allPaid) {
            $this->notifyEmployee($loan->employee_id, new LoanStatusUpdated($loan, 'completed'));

            if ($employee && $company) {
                $sendEmail    = Setting::get('loan_send_email', true, $company->id);
                $sendWhatsapp = Setting::get('loan_send_whatsapp', false, $company->id);

                try {
                    if ($sendEmail && !empty($employee->email)) {
                        Mail::to($employee->email)->queue(
                            new LoanNotificationMail($employee, $loan, $company, 'completed', (float) $installment->amount)
                        );
                    }
                } catch (\Exception $e) {
                    Log::error('Loan completed email failed: ' . $e->getMessage());
                }

                try {
                    if ($sendWhatsapp && !empty($employee->mobile)) {
                        \App\Jobs\SendWhatsAppLoanNotification::dispatch($employee, $company, $loan, 'completed', (float) $installment->amount);
                    }
                } catch (\Exception $e) {
                    Log::error('Loan completed WhatsApp failed: ' . $e->getMessage());
                }

                try {
                    $this->sendLoanSms($employee, $company, $loan, 'completed', (float) $installment->amount);
                } catch (\Exception $e) {
                    Log::error('Loan completed SMS failed: ' . $e->getMessage());
                }
            }
        } else {
            // Installment paid notification to employee
            $this->notifyEmployee($loan->employee_id, new LoanStatusUpdated($loan, 'installment_paid'));

            if ($employee && $company) {
                $sendEmail    = Setting::get('loan_send_email', true, $company->id);
                $sendWhatsapp = Setting::get('loan_send_whatsapp', false, $company->id);

                try {
                    if ($sendEmail && !empty($employee->email)) {
                        Mail::to($employee->email)->queue(
                            new LoanNotificationMail($employee, $loan, $company, 'installment_paid', (float) $installment->amount)
                        );
                    }
                } catch (\Exception $e) {
                    Log::error('Loan installment email failed: ' . $e->getMessage());
                }

                try {
                    if ($sendWhatsapp && !empty($employee->mobile)) {
                        \App\Jobs\SendWhatsAppLoanNotification::dispatch($employee, $company, $loan, 'installment_paid', (float) $installment->amount);
                    }
                } catch (\Exception $e) {
                    Log::error('Loan installment WhatsApp failed: ' . $e->getMessage());
                }

                try {
                    $this->sendLoanSms($employee, $company, $loan, 'installment_paid', (float) $installment->amount);
                } catch (\Exception $e) {
                    Log::error('Loan installment SMS failed: ' . $e->getMessage());
                }
            }
        }

        // -- Dashboard notification to matching HR/Admin/Managers in same branch/dept --
        if ($employee) {
            try {
                $adminNotification = new LoanInstallmentPaidAdmin(
                    $loan,
                    $employee,
                    (float) $installment->amount,
                    $installment->installment_number
                );

                // Find admins in the same company (branch)
                $adminUsers = User::where('company_id', $employee->company_id)
                    ->whereIn('role', ['admin', 'hr', 'manager', 'hr manager', 'super admin', 'system admin'])
                    ->get();

                // Also check users whose employee record is in same company + department
                $deptEmployeeIds = Employee::where('company_id', $employee->company_id)
                    ->where('department_id', $employee->department_id)
                    ->pluck('id');

                $deptAdminUsers = User::whereIn('employee_id', $deptEmployeeIds)
                    ->whereIn('role', ['admin', 'hr', 'manager', 'hr manager', 'super admin', 'system admin'])
                    ->get();

                $allAdmins = $adminUsers->merge($deptAdminUsers)->unique('id');

                foreach ($allAdmins as $adminUser) {
                    try {
                        $adminUser->notify($adminNotification);
                    } catch (\Exception $e) {
                        Log::error('Admin loan notification failed for user ' . $adminUser->id . ': ' . $e->getMessage());
                    }
                }
            } catch (\Exception $e) {
                Log::error('Loan admin dashboard notification failed: ' . $e->getMessage());
            }
        }

        return redirect()->back()->with('success', 'Installment marked as paid.');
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
                Log::error('Notification failed: ' . $e->getMessage());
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

    /**
     * Send a simple SMS notification for loan events.
     * Reads SMS credentials from Settings (same pattern as the roster SMS).
     */
    private function sendLoanSms($employee, $company, $loan, string $type, float $installmentAmount = 0): void
    {
        $companyId = $company->id;
        $sendSms   = Setting::get('loan_send_sms', false, $companyId);
        if (!$sendSms || empty($employee->mobile)) {
            return;
        }

        $mobile = preg_replace('/[^0-9]/', '', $employee->mobile);
        if (empty($mobile)) return;

        $amount  = number_format($loan->amount, 2);
        $instAmt = number_format($installmentAmount, 2);

        switch ($type) {
            case 'disbursed':
                $message = "Dear {$employee->name}, your loan of {$amount} has been disbursed by {$company->name}. Contact HR for details.";
                break;
            case 'installment_paid':
                $message = "Dear {$employee->name}, your loan installment of {$instAmt} has been paid on " . now()->format('d M Y') . ". Contact HR for details.";
                break;
            case 'completed':
                $message = "Congratulations {$employee->name}! Your loan of {$amount} with {$company->name} is now fully repaid. Thank you!";
                break;
            default:
                $message = "Dear {$employee->name}, your loan status has been updated. Contact HR for details.";
        }

        \App\Jobs\SendLoanSmsNotification::dispatch($employee, $companyId, $mobile, $message, $type);
    }
}
