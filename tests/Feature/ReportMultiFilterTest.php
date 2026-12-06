<?php

namespace Tests\Feature;

use App\Models\Advance;
use App\Models\Company;
use App\Models\Department;
use App\Models\Employee;
use App\Models\EmployeeAttendance;
use App\Models\EmployeeEvaluation;
use App\Models\ExpenseCategory;
use App\Models\ExpenseClaim;
use App\Models\Grievance;
use App\Models\LeaveRequest;
use App\Models\LeaveType;
use App\Models\Loan;
use App\Models\OffboardingRequest;
use App\Models\Permission;
use App\Models\Role;
use App\Models\SalaryPosting;
use App\Models\Task;
use App\Models\TaskAssignment;
use App\Models\Training;
use App\Models\TrainingAssignment;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class ReportMultiFilterTest extends TestCase
{
    use RefreshDatabase;

    protected Company $branchA;
    protected Company $branchB;
    protected Department $deptASales;
    protected Department $deptAKitchen;
    protected Department $deptBTech;
    protected Department $deptBEmpty;
    protected Employee $empA1;
    protected Employee $empA2Multi;
    protected Employee $empB1;
    protected User $adminUser;
    protected User $hrUserA;

    protected function setUp(): void
    {
        parent::setUp();

        $this->branchA = Company::create(['name' => 'Branch Alpha']);
        $this->branchB = Company::create(['name' => 'Branch Beta']);

        $this->deptASales = Department::create(['name' => 'Sales', 'company_id' => $this->branchA->id]);
        $this->deptAKitchen = Department::create(['name' => 'Kitchen', 'company_id' => $this->branchA->id]);
        $this->deptBTech = Department::create(['name' => 'Tech', 'company_id' => $this->branchB->id]);
        $this->deptBEmpty = Department::create(['name' => 'Empty Dept', 'company_id' => $this->branchB->id]);

        $adminRole = Role::firstOrCreate(['slug' => 'admin'], ['name' => 'Admin', 'is_active' => true]);
        $hrRole = Role::firstOrCreate(['slug' => 'hr'], ['name' => 'HR', 'is_active' => true]);
        $viewReportsPerm = Permission::firstOrCreate(['slug' => 'view-reports'], ['name' => 'View Reports', 'module' => 'Reports']);
        $hrRole->permissions()->syncWithoutDetaching([$viewReportsPerm->id]);

        $this->adminUser = User::create([
            'name' => 'Admin User',
            'email' => 'admin.reports@example.test',
            'password' => bcrypt('password'),
            'role' => 'admin',
        ]);
        $this->adminUser->roles()->sync([$adminRole->id]);

        $this->hrUserA = User::create([
            'name' => 'HR Alpha',
            'email' => 'hr.alpha@example.test',
            'password' => bcrypt('password'),
            'role' => 'hr',
            'company_id' => $this->branchA->id,
        ]);
        $this->hrUserA->roles()->sync([$hrRole->id]);

        $this->empA1 = Employee::create([
            'name' => 'Alice Sales',
            'gender' => 'Female',
            'employee_code' => 'EMP-A1',
            'company_id' => $this->branchA->id,
            'department_id' => $this->deptASales->id,
            'basic_salary' => 3000,
        ]);

        // Multi-branch & multi-department employee: primary Branch A / Kitchen + secondary Branch B / Tech
        $this->empA2Multi = Employee::create([
            'name' => 'Bob Multi',
            'gender' => 'Male',
            'employee_code' => 'EMP-M2',
            'company_id' => $this->branchA->id,
            'department_id' => $this->deptAKitchen->id,
            'basic_salary' => 4000,
        ]);
        $this->empA2Multi->companies()->sync([$this->branchA->id, $this->branchB->id]);
        $this->empA2Multi->departments()->sync([$this->deptAKitchen->id, $this->deptBTech->id]);

        $this->empB1 = Employee::create([
            'name' => 'Charlie Beta',
            'gender' => 'Male',
            'employee_code' => 'EMP-B1',
            'company_id' => $this->branchB->id,
            'department_id' => $this->deptBTech->id,
            'basic_salary' => 3500,
        ]);
    }

    public function test_attendance_and_salary_reports_expose_org_filter_metadata_and_support_multibranch_multidept(): void
    {
        $today = now()->toDateString();

        EmployeeAttendance::create([
            'employee_id' => $this->empA1->id,
            'company_id' => $this->branchA->id,
            'date' => $today,
            'attendance' => 'Present',
            'hours_worked' => 8,
        ]);
        EmployeeAttendance::create([
            'employee_id' => $this->empA2Multi->id,
            'company_id' => $this->branchA->id,
            'date' => $today,
            'attendance' => 'Present',
            'hours_worked' => 9,
        ]);
        EmployeeAttendance::create([
            'employee_id' => $this->empB1->id,
            'company_id' => $this->branchB->id,
            'date' => $today,
            'attendance' => 'Present',
            'hours_worked' => 8,
        ]);

        // Attendance Report exposes companies, departments, and employees with primary + pivot IDs
        $this->actingAs($this->adminUser)
            ->get(route('reports.attendance', [
                'start_date' => $today,
                'end_date' => $today,
                'company_id' => [$this->branchB->id],
                'department_id' => [$this->deptBTech->id],
            ]))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Reports/Attendance')
                ->has('companies', 2)
                ->has('departments', 4)
                ->has('employees', 3)
                ->where('employees.1.name', 'Bob Multi')
                ->where('employees.1.department_id', $this->deptAKitchen->id)
                ->where('employees.1.company_ids', [$this->branchA->id, $this->branchB->id])
                ->where('employees.1.department_ids', [$this->deptAKitchen->id, $this->deptBTech->id])
                // Both Bob Multi (pivot Branch B / Tech) and Charlie Beta match Branch B + Tech
                ->has('attendances', 2)
            );

        // Selecting an empty department returns 0 attendance logs
        $this->actingAs($this->adminUser)
            ->get(route('reports.attendance', [
                'start_date' => $today,
                'end_date' => $today,
                'company_id' => [$this->branchB->id],
                'department_id' => [$this->deptBEmpty->id],
            ]))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->has('attendances', 0));

        // Attendance exports succeed with multi-branch + department filters
        $this->actingAs($this->adminUser)
            ->get(route('reports.attendance.export.pdf', [
                'start_date' => $today,
                'end_date' => $today,
                'company_id' => [$this->branchA->id, $this->branchB->id],
                'department_id' => [$this->deptASales->id, $this->deptBTech->id],
            ]))
            ->assertOk();

        $this->actingAs($this->adminUser)
            ->get(route('reports.attendance.export.excel', [
                'start_date' => $today,
                'end_date' => $today,
                'company_id' => [$this->branchB->id],
                'department_id' => [$this->deptBTech->id],
                'employee_id' => [$this->empA2Multi->id],
            ]))
            ->assertOk();

        // Salary report includes department_id + pivots in employees prop (regression check) and filters correctly
        foreach ([$this->empA1, $this->empA2Multi, $this->empB1] as $emp) {
            SalaryPosting::create([
                'employee_id' => $emp->id,
                'month' => now()->month,
                'year' => now()->year,
                'basic_salary' => $emp->basic_salary,
                'allowances' => [],
                'deductions' => [],
                'overtime_amount' => 0,
                'leave_deduction' => 0,
                'net_salary' => $emp->basic_salary,
                'status' => 'approved',
                'posted_by' => $this->adminUser->id,
                'posted_at' => now(),
            ]);
        }

        $this->actingAs($this->adminUser)
            ->get(route('reports.salary', [
                'month' => [now()->month],
                'year' => now()->year,
                'company_id' => [$this->branchA->id],
                'department_id' => [$this->deptASales->id],
            ]))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Reports/Salary')
                ->has('salaryPostings', 1)
                ->where('employees.0.department_id', $this->deptASales->id)
            );

        $this->actingAs($this->adminUser)
            ->get(route('reports.salary.export.excel', [
                'month' => [now()->month],
                'year' => now()->year,
                'company_id' => [$this->branchB->id],
                'department_id' => [$this->deptBTech->id],
            ]))
            ->assertOk();

        $this->actingAs($this->adminUser)
            ->get(route('reports.salary.export.pdf', [
                'month' => [now()->month],
                'year' => now()->year,
                'department_id' => [$this->deptBEmpty->id],
            ]))
            ->assertOk();

        // Non-admin HR cannot enumerate or pull Branch B even if manually specifying company_id[]=branchB
        $this->actingAs($this->hrUserA)
            ->get(route('reports.salary', [
                'month' => [now()->month],
                'year' => now()->year,
                'company_id' => [$this->branchB->id],
                'employee_id' => [$this->empB1->id],
            ]))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->has('salaryPostings', 0)
                ->has('companies', 1)
                ->has('departments', 2)
                ->has('employees', 2)
            );
    }

    public function test_all_remaining_reports_and_exports_support_branch_department_and_employee_filters(): void
    {
        $today = now()->toDateString();

        $leaveType = LeaveType::create([
            'name' => 'Annual Leave',
            'code' => 'ANN',
            'max_days_per_year' => 30,
            'is_active' => true,
            'company_id' => $this->branchA->id,
        ]);
        LeaveRequest::create([
            'employee_id' => $this->empA1->id,
            'company_id' => $this->branchA->id,
            'leave_type_id' => $leaveType->id,
            'start_date' => $today,
            'end_date' => $today,
            'days_requested' => 1,
            'status' => 'approved',
            'reason' => 'Trip',
        ]);
        LeaveRequest::create([
            'employee_id' => $this->empB1->id,
            'company_id' => $this->branchB->id,
            'leave_type_id' => $leaveType->id,
            'start_date' => $today,
            'end_date' => $today,
            'days_requested' => 1,
            'status' => 'approved',
            'reason' => 'Personal',
        ]);

        Loan::create([
            'employee_id' => $this->empA1->id,
            'company_id' => $this->branchA->id,
            'loan_type' => 'personal',
            'amount' => 1000,
            'interest_rate' => 0,
            'tenure_months' => 5,
            'monthly_installment' => 200,
            'start_date' => $today,
            'status' => 'approved',
        ]);
        Loan::create([
            'employee_id' => $this->empB1->id,
            'company_id' => $this->branchB->id,
            'loan_type' => 'personal',
            'amount' => 2000,
            'interest_rate' => 0,
            'tenure_months' => 5,
            'monthly_installment' => 400,
            'start_date' => $today,
            'status' => 'approved',
        ]);

        Advance::create([
            'employee_id' => $this->empA1->id,
            'company_id' => $this->branchA->id,
            'amount' => 500,
            'request_date' => $today,
            'purpose' => 'Emergency',
            'status' => 'approved',
        ]);
        Advance::create([
            'employee_id' => $this->empB1->id,
            'company_id' => $this->branchB->id,
            'amount' => 800,
            'request_date' => $today,
            'purpose' => 'Travel',
            'status' => 'approved',
        ]);

        $expCategory = ExpenseCategory::create([
            'name' => 'Travel',
            'code' => 'TRV',
            'company_id' => $this->branchA->id,
            'is_active' => true,
        ]);
        ExpenseClaim::create([
            'claim_number' => 'EXP-FLT-001',
            'company_id' => $this->branchA->id,
            'department_id' => $this->deptASales->id,
            'employee_id' => $this->empA1->id,
            'expense_category_id' => $expCategory->id,
            'amount' => 150,
            'expense_date' => $today,
            'business_purpose' => 'Flight',
            'status' => 'submitted',
        ]);
        ExpenseClaim::create([
            'claim_number' => 'EXP-FLT-002',
            'company_id' => $this->branchB->id,
            'department_id' => $this->deptBTech->id,
            'employee_id' => $this->empB1->id,
            'expense_category_id' => $expCategory->id,
            'amount' => 250,
            'expense_date' => $today,
            'business_purpose' => 'Hotel',
            'status' => 'submitted',
        ]);

        EmployeeEvaluation::create([
            'reference_no' => 'EV-FLT-1',
            'employee_id' => $this->empA1->id,
            'evaluator_id' => $this->adminUser->id,
            'evaluation_date' => $today,
            'month' => now()->month,
            'year' => now()->year,
            'overall_score' => 90,
            'status' => 'approved',
        ]);
        EmployeeEvaluation::create([
            'reference_no' => 'EV-FLT-2',
            'employee_id' => $this->empB1->id,
            'evaluator_id' => $this->adminUser->id,
            'evaluation_date' => $today,
            'month' => now()->month,
            'year' => now()->year,
            'overall_score' => 75,
            'status' => 'approved',
        ]);

        Grievance::create([
            'employee_id' => $this->empA1->id,
            'company_id' => $this->branchA->id,
            'category' => 'Workplace',
            'priority' => 'medium',
            'subject' => 'Desk issue',
            'description' => 'Need ergonomic chair',
            'status' => 'submitted',
            'submitted_date' => $today,
        ]);
        Grievance::create([
            'employee_id' => $this->empB1->id,
            'company_id' => $this->branchB->id,
            'category' => 'Workplace',
            'priority' => 'high',
            'subject' => 'AC issue',
            'description' => 'Cold office',
            'status' => 'submitted',
            'submitted_date' => $today,
        ]);

        $training = Training::create([
            'title' => 'Sales Excellence',
            'category' => 'Soft Skills',
            'duration_hours' => 4,
            'trainer_name' => 'Coach',
            'start_date' => $today,
            'end_date' => $today,
            'status' => 'scheduled',
            'created_by' => $this->adminUser->id,
            'company_id' => $this->branchA->id,
        ]);
        TrainingAssignment::create([
            'training_id' => $training->id,
            'employee_id' => $this->empA1->id,
            'company_id' => $this->branchA->id,
            'assigned_by' => $this->adminUser->id,
            'assigned_date' => $today,
            'status' => 'assigned',
        ]);

        $task = Task::create([
            'branch_id' => $this->branchA->id,
            'title' => 'Quarterly Audit',
            'priority' => 'high',
            'status' => 'pending',
            'due_date' => $today,
            'created_by' => $this->adminUser->id,
        ]);
        TaskAssignment::create([
            'task_id' => $task->id,
            'employee_id' => $this->empA1->id,
            'assigned_by' => $this->adminUser->id,
            'assigned_date' => $today,
            'status' => 'pending',
        ]);

        OffboardingRequest::create([
            'employee_id' => $this->empA1->id,
            'initiated_by' => $this->adminUser->id,
            'separation_reason' => 'resignation',
            'proposed_last_working_day' => $today,
            'notice_period_days' => 30,
            'status' => 'pending_approval',
        ]);
        OffboardingRequest::create([
            'employee_id' => $this->empB1->id,
            'initiated_by' => $this->adminUser->id,
            'separation_reason' => 'resignation',
            'proposed_last_working_day' => $today,
            'notice_period_days' => 30,
            'status' => 'pending_approval',
        ]);

        $filterParams = [
            'company_id' => [$this->branchA->id],
            'department_id' => [$this->deptASales->id],
            'employee_id' => [$this->empA1->id],
        ];

        $assertions = [
            ['reports.leave', 'Reports/Leave', 'leaveRequests', 1, array_merge($filterParams, ['start_date' => $today, 'end_date' => $today])],
            ['reports.loan', 'Reports/Loan', 'loans', 1, $filterParams],
            ['reports.advance', 'Reports/Advance', 'advances', 1, array_merge($filterParams, ['start_date' => $today, 'end_date' => $today])],
            ['reports.expense', 'Reports/Expense', 'claims', 1, array_merge($filterParams, ['year' => now()->year])],
            ['reports.evaluation', 'Reports/Evaluation', 'evaluations', 1, array_merge($filterParams, ['month' => now()->month, 'year' => now()->year])],
            ['reports.grievance', 'Reports/Grievance', 'grievances', 1, $filterParams],
            ['reports.training', 'Reports/Training', 'trainings', 1, $filterParams],
            ['reports.task', 'Reports/Task', 'tasks', 1, $filterParams],
            ['reports.offboarding', 'Reports/Offboarding', 'requests', 1, array_merge($filterParams, ['year' => now()->year])],
        ];

        foreach ($assertions as [$routeName, $component, $propKey, $expectedCount, $params]) {
            $this->actingAs($this->adminUser)
                ->get(route($routeName, $params))
                ->assertOk()
                ->assertInertia(fn (Assert $page) => $page
                    ->component($component)
                    ->has('companies', 2)
                    ->has('departments', 4)
                    ->has('employees', 3)
                    ->has($propKey, $expectedCount)
                );

            // Empty department combination yields 0 results
            $emptyParams = array_merge($params, [
                'company_id' => [$this->branchB->id],
                'department_id' => [$this->deptBEmpty->id],
                'employee_id' => [],
            ]);
            $this->actingAs($this->adminUser)
                ->get(route($routeName, $emptyParams))
                ->assertOk()
                ->assertInertia(fn (Assert $page) => $page->has($propKey, 0));

            // Excel export works cleanly
            $this->actingAs($this->adminUser)
                ->get(route($routeName . '.export.excel', $params))
                ->assertOk();

            // PDF export (for all except offboarding which only has excel export)
            if ($routeName !== 'reports.offboarding') {
                $this->actingAs($this->adminUser)
                    ->get(route($routeName . '.export.pdf', $params))
                    ->assertOk();
            }
        }
    }
}
