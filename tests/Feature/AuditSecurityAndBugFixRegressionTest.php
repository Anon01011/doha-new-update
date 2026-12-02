<?php

namespace Tests\Feature;

use App\Models\Advance;
use App\Models\AuditLog;
use App\Models\Company;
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
use App\Models\Project;
use App\Models\Role;
use App\Models\EmployeeSalaryStructure;
use App\Models\SalaryComponent;
use App\Models\SalaryPosting;
use App\Models\Setting;
use App\Models\Task;
use App\Models\Training;
use App\Models\TrainingAssignment;
use App\Models\TrainingQuiz;
use App\Models\TrainingQuizQuestion;
use App\Models\User;
use App\Services\PayrollService;
use App\Services\UrlSafetyService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\TestCase;

class AuditSecurityAndBugFixRegressionTest extends TestCase
{
    use RefreshDatabase;

    protected Company $branchA;
    protected Company $branchB;
    protected Employee $empA;
    protected Employee $empB;
    protected User $employeeUserA;
    protected User $hrUserA;
    protected User $adminUser;

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();

        $this->branchA = Company::create(['name' => 'Branch A']);
        $this->branchB = Company::create(['name' => 'Branch B']);

        $adminRole = Role::firstOrCreate(['slug' => 'admin'], ['name' => 'Admin', 'is_active' => true, 'is_default' => true]);
        $hrRole = Role::firstOrCreate(['slug' => 'hr'], ['name' => 'HR', 'is_active' => true, 'is_default' => true]);
        $empRole = Role::firstOrCreate(['slug' => 'employee'], ['name' => 'Employee', 'is_active' => true, 'is_default' => true]);

        $this->empA = Employee::create([
            'name' => 'Alice BranchA',
            'email' => 'alice.a@example.test',
            'employee_code' => 'EMP-A01',
            'company_id' => $this->branchA->id,
            'basic_salary' => 2000.00,
            'gender' => 'Female',
            'is_active' => true,
        ]);

        $this->empB = Employee::create([
            'name' => 'Bob BranchB',
            'email' => 'bob.b@example.test',
            'employee_code' => 'EMP-B01',
            'company_id' => $this->branchB->id,
            'basic_salary' => 3000.00,
            'gender' => 'Male',
            'is_active' => true,
        ]);

        $this->employeeUserA = User::create([
            'name' => 'Alice BranchA',
            'email' => 'alice.a@example.test',
            'password' => bcrypt('password'),
            'role' => 'employee',
            'employee_id' => $this->empA->id,
            'company_id' => $this->branchA->id,
        ]);
        $this->employeeUserA->roles()->sync([$empRole->id]);

        $this->hrUserA = User::create([
            'name' => 'HR BranchA',
            'email' => 'hr.a@example.test',
            'password' => bcrypt('password'),
            'role' => 'hr',
            'employee_id' => null,
            'company_id' => $this->branchA->id,
        ]);
        $this->hrUserA->roles()->sync([$hrRole->id]);

        $this->adminUser = User::create([
            'name' => 'Super Admin',
            'email' => 'admin@example.test',
            'password' => bcrypt('password'),
            'role' => 'admin',
        ]);
        $this->adminUser->roles()->sync([$adminRole->id]);
    }

    public function test_unprotected_exit_interview_training_and_task_routes_block_plain_employees(): void
    {
        $otherEmpA = Employee::create([
            'name' => 'Charlie BranchA',
            'email' => 'charlie.a@example.test',
            'employee_code' => 'EMP-A02',
            'company_id' => $this->branchA->id,
            'basic_salary' => 1500.00,
            'gender' => 'Male',
            'is_active' => true,
        ]);

        $offboarding = OffboardingRequest::create([
            'request_number' => 'OFF-TEST-001',
            'employee_id' => $otherEmpA->id,
            'initiated_by' => $this->adminUser->id,
            'separation_reason' => 'resignation',
            'proposed_last_working_day' => now()->addDays(15)->toDateString(),
            'status' => 'exit_interview_pending',
        ]);

        $this->actingAs($this->employeeUserA)
            ->get(route('offboarding.exit-interview', $offboarding))
            ->assertForbidden();

        $this->actingAs($this->employeeUserA)
            ->post(route('offboarding.exit-interview.store', $offboarding), [
                'reason_for_leaving' => 'Tampered',
            ])
            ->assertForbidden();

        $training = Training::create([
            'title' => 'Safety Training',
            'category' => 'Safety',
            'duration_hours' => 2,
            'trainer_name' => 'Instructor',
            'start_date' => now()->toDateString(),
            'end_date' => now()->addDay()->toDateString(),
            'status' => 'scheduled',
            'created_by' => $this->adminUser->id,
            'company_id' => $this->branchA->id,
        ]);

        $this->actingAs($this->employeeUserA)
            ->post(route('training-quizzes.store', $training), [
                'title' => 'Unauthorized Quiz',
                'passing_score' => 70,
                'questions' => [[
                    'question_text' => 'Q1?',
                    'question_type' => 'true_false',
                    'correct_answer' => 'true',
                    'points' => 1,
                ]],
            ])
            ->assertForbidden();

        $this->actingAs($this->employeeUserA)
            ->post(route('training-assignments.store'), [
                'training_id' => $training->id,
                'employee_ids' => [$otherEmpA->id],
            ])
            ->assertForbidden();

        $quiz = TrainingQuiz::create([
            'training_id' => $training->id,
            'title' => 'Official Quiz',
            'passing_score' => 70,
        ]);
        TrainingQuizQuestion::create([
            'training_quiz_id' => $quiz->id,
            'question_text' => 'Secret?',
            'question_type' => 'true_false',
            'options' => ['true', 'false'],
            'correct_answer' => 'true',
            'points' => 1,
        ]);
        $assignment = TrainingAssignment::create([
            'training_id' => $training->id,
            'employee_id' => $this->empA->id,
            'company_id' => $this->branchA->id,
            'assigned_by' => $this->adminUser->id,
            'assigned_date' => now()->toDateString(),
            'status' => 'assigned',
            'progress_percentage' => 0,
        ]);

        // Answer key must not leak in Inertia props to assigned trainee
        $this->actingAs($this->employeeUserA)
            ->get(route('trainings.show', $training))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->missing('training.quiz.questions.0.correct_answer')
            );

        // Progress update at 100% must not auto-complete without evaluation/quiz gates
        $this->actingAs($this->employeeUserA)
            ->post(route('training-assignments.updateProgress', $assignment), [
                'progress_percentage' => 100,
            ])
            ->assertOk();
        $this->assertNotEquals('completed', $assignment->fresh()->status);

        $task = Task::create([
            'branch_id' => $this->branchA->id,
            'title' => 'Team Task',
            'priority' => 'medium',
            'status' => 'pending',
            'created_by' => $this->adminUser->id,
        ]);

        $this->actingAs($this->employeeUserA)
            ->post(route('task-assignments.store'), [
                'task_id' => $task->id,
                'employee_ids' => [$otherEmpA->id],
            ])
            ->assertForbidden();

        $this->actingAs($this->employeeUserA)
            ->post(route('tasks.block', $task), ['blocked_reason' => 'Test'])
            ->assertForbidden();

        $this->actingAs($this->employeeUserA)
            ->post(route('tasks.add-checklist', $task), ['item_text' => 'Inject'])
            ->assertForbidden();
    }

    public function test_role_and_permission_controllers_prevent_self_escalation_and_cross_tenant_edits(): void
    {
        $manageRolesPerm = Permission::create(['name' => 'Manage Roles', 'slug' => 'manage-roles', 'module' => 'rbac', 'is_active' => true]);
        $managePermsPerm = Permission::create(['name' => 'Manage Permissions', 'slug' => 'manage-permissions', 'module' => 'rbac', 'is_active' => true]);
        $approvePayrollPerm = Permission::create(['name' => 'Approve Payroll', 'slug' => 'approve-salary-postings', 'module' => 'payroll', 'is_active' => true]);

        $subHrRole = Role::create(['name' => 'Branch HR Editor', 'slug' => 'branch-hr-editor', 'is_active' => true]);
        $subHrRole->permissions()->sync([$manageRolesPerm->id, $managePermsPerm->id]);

        $userA = User::create([
            'name' => 'HR Editor A',
            'email' => 'editor.a@example.test',
            'password' => bcrypt('password'),
            'role' => 'branch-hr-editor',
            'company_id' => $this->branchA->id,
        ]);
        $userA->roles()->sync([$subHrRole->id]);

        $otherRole = Role::create(['name' => 'Payroll Viewer', 'slug' => 'payroll-viewer', 'is_active' => true]);

        $foreignUser = User::create([
            'name' => 'User B',
            'email' => 'user.b@example.test',
            'password' => bcrypt('password'),
            'role' => 'employee',
            'employee_id' => $this->empB->id,
            'company_id' => $this->branchB->id,
        ]);

        // Cannot modify own role
        $this->actingAs($userA)
            ->put(route('roles.update', $subHrRole), [
                'name' => 'Branch HR Editor',
                'slug' => 'branch-hr-editor',
                'permissions' => [$manageRolesPerm->id, $approvePayrollPerm->id],
            ])
            ->assertForbidden();

        // Cannot grant unheld permission to another role
        $this->actingAs($userA)
            ->put(route('roles.update', $otherRole), [
                'name' => 'Payroll Viewer',
                'slug' => 'payroll-viewer',
                'permissions' => [$approvePayrollPerm->id],
            ])
            ->assertForbidden();

        // Cannot assign permission to user of another branch or self-assign unheld permission
        $this->actingAs($userA)
            ->post(route('users.assign-permission', $foreignUser->id), [
                'permission_id' => $manageRolesPerm->id,
            ])
            ->assertForbidden();

        $this->actingAs($userA)
            ->post(route('users.assign-permission', $userA->id), [
                'permission_id' => $approvePayrollPerm->id,
            ])
            ->assertForbidden();
    }

    public function test_plain_employee_blocked_from_department_enumeration_and_null_role_blocked(): void
    {
        $this->actingAs($this->employeeUserA)
            ->getJson(route('api.employees.byDepartment', ['company_ids' => [$this->branchB->id]]))
            ->assertForbidden();

        $nullRoleUser = User::create([
            'name' => 'Null Role User',
            'email' => 'nullrole@example.test',
            'password' => bcrypt('password'),
            'role' => null,
            'employee_id' => $this->empA->id,
            'company_id' => $this->branchA->id,
        ]);

        $otherLoan = Loan::create([
            'employee_id' => $this->empA->id,
            'company_id' => $this->branchA->id,
            'loan_type' => 'Personal',
            'amount' => 500,
            'interest_rate' => 0,
            'tenure_months' => 5,
            'monthly_installment' => 100,
            'start_date' => now()->toDateString(),
            'status' => 'approved',
        ]);

        $this->actingAs($nullRoleUser)
            ->delete(route('loans.destroy', $otherLoan))
            ->assertForbidden();

        $this->actingAs($nullRoleUser)
            ->post(route('training-categories.store'), ['name' => 'Hacked Category'])
            ->assertForbidden();
    }

    public function test_settings_isolation_and_ssrf_url_validation(): void
    {
        // HR of branch A cannot write global payroll settings
        $this->actingAs($this->hrUserA)
            ->post(route('settings.payroll.update'), [
                'scope_type' => 'global',
                'pay_period' => 'monthly',
            ])
            ->assertForbidden();

        // SSRF URL blocked both by service and IntegrationSettings endpoint
        $this->assertFalse(UrlSafetyService::isSafeExternalUrl('http://127.0.0.1/hook'));
        $this->assertFalse(UrlSafetyService::isSafeExternalUrl('https://169.254.169.254/latest/meta-data'));
        $this->assertTrue(UrlSafetyService::isSafeExternalUrl('https://graph.facebook.com/v21.0'));

        $this->actingAs($this->adminUser)
            ->post(route('settings.integrations.update'), [
                'whatsapp_api_url' => 'https://169.254.169.254/latest/meta-data',
            ])
            ->assertSessionHasErrors('whatsapp_api_url');
    }

    public function test_financial_bulk_approve_requires_approve_permission_and_prevents_double_evaluation_increment(): void
    {
        $managePayroll = Permission::create(['name' => 'Manage Payroll', 'slug' => 'manage-payroll', 'module' => 'payroll', 'is_active' => true]);
        $payrollClerkRole = Role::create(['name' => 'Payroll Clerk', 'slug' => 'payroll-clerk', 'is_active' => true]);
        $payrollClerkRole->permissions()->sync([$managePayroll->id]);

        $clerk = User::create([
            'name' => 'Payroll Clerk',
            'email' => 'clerk@example.test',
            'password' => bcrypt('password'),
            'role' => 'payroll-clerk',
            'company_id' => $this->branchA->id,
        ]);
        $clerk->roles()->sync([$payrollClerkRole->id]);

        $posting = SalaryPosting::create([
            'employee_id' => $this->empA->id,
            'month' => 5,
            'year' => 2026,
            'basic_salary' => 2000,
            'allowances' => [],
            'deductions' => [],
            'overtime_amount' => 0,
            'leave_deduction' => 0,
            'net_salary' => 2000,
            'status' => 'draft',
            'posted_by' => $clerk->id,
            'posted_at' => now(),
        ]);

        // manage-payroll without approve-salary-postings cannot bulk approve
        $this->actingAs($clerk)
            ->post(route('salary-postings.bulk-action'), [
                'ids' => [$posting->id],
                'action' => 'approve',
            ])
            ->assertForbidden();
        $this->assertEquals('draft', $posting->fresh()->status);

        // Evaluation approve-close must only increment salary once
        $evaluation = EmployeeEvaluation::create([
            'reference_no' => 'EVA-TEST-9991',
            'employee_id' => $this->empA->id,
            'evaluator_id' => $this->adminUser->id,
            'evaluation_date' => now()->toDateString(),
            'month' => 5,
            'year' => 2026,
            'overall_score' => 95,
            'increment_recommended' => 500,
            'status' => 'submitted',
        ]);

        $this->actingAs($this->adminUser)
            ->post(route('evaluations.approve-close', $evaluation))
            ->assertRedirect();
        $this->assertEquals(2500.00, (float) $this->empA->fresh()->basic_salary);

        $this->actingAs($this->adminUser)
            ->post(route('evaluations.approve-close', $evaluation))
            ->assertSessionHas('error');
        $this->assertEquals(2500.00, (float) $this->empA->fresh()->basic_salary);
    }

    public function test_functional_bugs_attendance_store_expense_category_dashboard_reports_and_payroll(): void
    {
        // BUG-01: Attendance store without Undefined array key "status"
        $this->actingAs($this->adminUser)
            ->post(route('employee-attendances.store'), [
                'employee_id' => $this->empA->id,
                'company_id' => $this->branchA->id,
                'date' => now()->toDateString(),
                'attendance' => 'Absent',
                'reason' => 'Personal reason',
            ])
            ->assertRedirect(route('employee-attendances.index'));
        $this->assertDatabaseHas('employee_attendances', [
            'employee_id' => $this->empA->id,
            'attendance' => 'Absent',
        ]);

        // BUG-03: ExpenseCategoryController update and destroy work on {expense_category}
        $category = ExpenseCategory::create([
            'company_id' => $this->branchA->id,
            'name' => 'Meals',
            'code' => 'MLS',
            'is_active' => true,
        ]);

        $this->actingAs($this->adminUser)
            ->put(route('expense-categories.update', $category), [
                'name' => 'Travel Meals',
                'code' => 'TML',
                'company_id' => $this->branchA->id,
            ])
            ->assertRedirect();
        $this->assertEquals('Travel Meals', $category->fresh()->name);

        // BUG-04: EmployeeDashboardController counts reimbursement_status = 'paid'
        ExpenseClaim::create([
            'claim_number' => 'EXP-PAID-001',
            'company_id' => $this->branchA->id,
            'employee_id' => $this->empA->id,
            'expense_category_id' => $category->id,
            'amount' => 125.50,
            'expense_date' => now()->toDateString(),
            'business_purpose' => 'Client dinner',
            'status' => 'finance_approved',
            'reimbursement_status' => 'paid',
        ]);

        $this->actingAs($this->employeeUserA)
            ->get(route('employee.dashboard'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('totalReimbursedAmount', 125.5)
            );

        // Destroy works after removing reference
        ExpenseClaim::where('expense_category_id', $category->id)->delete();
        $this->actingAs($this->adminUser)
            ->delete(route('expense-categories.destroy', $category))
            ->assertRedirect();
        $this->assertDatabaseMissing('expense_categories', ['id' => $category->id]);

        // BUG-02: advanceExportPdf works without undefined $companyId
        Advance::create([
            'employee_id' => $this->empA->id,
            'company_id' => $this->branchA->id,
            'amount' => 400,
            'request_date' => now()->toDateString(),
            'purpose' => 'Medical',
            'status' => 'approved',
        ]);

        $this->actingAs($this->adminUser)
            ->get(route('reports.advance.export.pdf', [
                'start_date' => now()->startOfMonth()->toDateString(),
                'end_date' => now()->endOfMonth()->toDateString(),
            ]))
            ->assertOk();

        // BUG-05 & SEC-10: Leave Excel export streams cleanly & neutralizes formula injection
        $leaveType = LeaveType::create([
            'name' => 'Annual',
            'code' => 'ANN',
            'company_id' => $this->branchA->id,
            'max_days_per_year' => 21,
            'is_active' => true,
        ]);
        LeaveRequest::create([
            'employee_id' => $this->empA->id,
            'company_id' => $this->branchA->id,
            'leave_type_id' => $leaveType->id,
            'start_date' => now()->addDays(2)->toDateString(),
            'end_date' => now()->addDays(3)->toDateString(),
            'days_requested' => 2,
            'status' => 'approved',
            'reason' => '=CMD|\' /C calc\'!A0',
        ]);

        $excelResp = $this->actingAs($this->adminUser)
            ->get(route('reports.leave.export.excel', [
                'start_date' => now()->toDateString(),
                'end_date' => now()->addDays(10)->toDateString(),
            ]));
        $excelResp->assertOk();
        $binary = $excelResp->streamedContent();
        $tmpFile = tempnam(sys_get_temp_dir(), 'xlsx_');
        file_put_contents($tmpFile, $binary);
        try {
            $spreadsheet = IOFactory::load($tmpFile);
            $reasonVal = $spreadsheet->getActiveSheet()->getCell('G2')->getValue();
            $this->assertSame("'=CMD|' /C calc'!A0", $reasonVal);
        } finally {
            @unlink($tmpFile);
        }

        // BUG-06: PayrollService tolerates orphaned salary structure without SalaryComponent crash
        $comp = SalaryComponent::create([
            'company_id' => $this->branchA->id,
            'name' => 'Temp Allowance',
            'type' => 'allowance',
            'is_active' => true,
        ]);
        $structure = EmployeeSalaryStructure::create([
            'employee_id' => $this->empA->id,
            'component_id' => $comp->id,
            'amount' => 100,
            'value_type' => 'fixed',
            'effective_from' => now()->toDateString(),
        ]);
        // Simulate orphaned SalaryComponent reference (e.g. deleted component row while FK disabled)
        DB::statement('PRAGMA foreign_keys = OFF');
        $comp->delete();
        DB::statement('PRAGMA foreign_keys = ON');

        $payroll = app(PayrollService::class)->calculateMonthlyPayroll($this->empA->id, now()->month, now()->year);
        $this->assertIsArray($payroll);
        $this->assertEquals(2000.0, (float) $payroll['basic_salary']);
    }
}
