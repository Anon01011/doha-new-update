<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\Department;
use App\Models\Employee;
use App\Models\ExpenseCategory;
use App\Models\ExpenseClaim;
use App\Models\LeaveBalance;
use App\Models\LeaveRequest;
use App\Models\LeaveType;
use App\Models\OffboardingRequest;
use App\Models\Permission;
use App\Models\Role;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class OffboardingLeaveSettingsWorkflowTest extends TestCase
{
    use RefreshDatabase;

    protected Company $branchA;
    protected Company $branchB;
    protected Department $deptA;
    protected Role $adminRole;
    protected Role $hrRole;
    protected Role $managerRole;
    protected Role $employeeRole;
    protected User $adminUser;
    protected User $hrUserA;
    protected User $managerUserA;
    protected User $managerUserB;
    protected User $employeeUserA;
    protected Employee $managerEmpA;
    protected Employee $hrEmpA;
    protected Employee $empA;

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();

        $this->branchA = Company::create(['name' => 'Doha HQ Branch']);
        $this->branchB = Company::create(['name' => 'Wakrah Branch']);
        $this->deptA = Department::create(['name' => 'Engineering', 'company_id' => $this->branchA->id]);

        $this->adminRole = Role::firstOrCreate(['slug' => 'admin'], ['name' => 'Admin', 'is_active' => true, 'is_default' => true]);
        $this->hrRole = Role::firstOrCreate(['slug' => 'hr'], ['name' => 'HR', 'is_active' => true, 'is_default' => true]);
        $this->managerRole = Role::firstOrCreate(['slug' => 'manager'], ['name' => 'Manager', 'is_active' => true, 'is_default' => true]);
        $this->employeeRole = Role::firstOrCreate(['slug' => 'employee'], ['name' => 'Employee', 'is_active' => true, 'is_default' => true]);

        $permL1 = Permission::firstOrCreate(['slug' => 'approve-leave-manager'], ['name' => 'Approve Leave (Manager Level 1)', 'module' => 'Leave Management']);
        $permL2 = Permission::firstOrCreate(['slug' => 'approve-leave-hr'], ['name' => 'Approve Leave (Branch HR Level 2)', 'module' => 'Leave Management']);
        $permManageLeaves = Permission::firstOrCreate(['slug' => 'manage-leaves'], ['name' => 'Manage Leaves', 'module' => 'Leave Management']);

        $this->managerRole->permissions()->syncWithoutDetaching([$permL1->id]);
        $this->hrRole->permissions()->syncWithoutDetaching([$permL2->id]);
        $this->adminRole->permissions()->syncWithoutDetaching([$permL1->id, $permL2->id, $permManageLeaves->id]);

        $this->managerEmpA = Employee::create([
            'name' => 'Manager Branch A',
            'email' => 'manager.a@example.test',
            'employee_code' => 'MGR-A01',
            'company_id' => $this->branchA->id,
            'department_id' => $this->deptA->id,
            'basic_salary' => 5000,
            'gender' => 'Male',
            'is_active' => true,
        ]);

        $this->hrEmpA = Employee::create([
            'name' => 'HR Branch A',
            'email' => 'hr.a@example.test',
            'employee_code' => 'HR-A01',
            'company_id' => $this->branchA->id,
            'department_id' => $this->deptA->id,
            'basic_salary' => 4500,
            'gender' => 'Female',
            'is_active' => true,
        ]);

        $this->empA = Employee::create([
            'name' => 'Worker Branch A',
            'email' => 'worker.a@example.test',
            'employee_code' => 'WRK-A01',
            'company_id' => $this->branchA->id,
            'department_id' => $this->deptA->id,
            'reports_to_id' => $this->managerEmpA->id,
            'basic_salary' => 3000,
            'joining_date' => now()->subYear()->toDateString(),
            'gender' => 'Male',
            'is_active' => true,
        ]);

        $this->adminUser = User::create([
            'name' => 'Super Admin',
            'email' => 'admin@example.test',
            'password' => bcrypt('password'),
            'role' => 'admin',
            'company_id' => $this->branchA->id,
        ]);
        $this->adminUser->roles()->sync([$this->adminRole->id]);

        $this->managerUserA = User::create([
            'name' => 'Manager Branch A',
            'email' => 'manager.a@example.test',
            'password' => bcrypt('password'),
            'role' => 'manager',
            'employee_id' => $this->managerEmpA->id,
            'company_id' => $this->branchA->id,
        ]);
        $this->managerUserA->roles()->sync([$this->managerRole->id]);

        $this->managerUserB = User::create([
            'name' => 'Manager Branch B',
            'email' => 'manager.b@example.test',
            'password' => bcrypt('password'),
            'role' => 'manager',
            'company_id' => $this->branchB->id,
        ]);
        $this->managerUserB->roles()->sync([$this->managerRole->id]);

        $this->hrUserA = User::create([
            'name' => 'HR Branch A',
            'email' => 'hr.a@example.test',
            'password' => bcrypt('password'),
            'role' => 'hr',
            'employee_id' => $this->hrEmpA->id,
            'company_id' => $this->branchA->id,
        ]);
        $this->hrUserA->roles()->sync([$this->hrRole->id]);

        $this->employeeUserA = User::create([
            'name' => 'Worker Branch A',
            'email' => 'worker.a@example.test',
            'password' => bcrypt('password'),
            'role' => 'employee',
            'employee_id' => $this->empA->id,
            'company_id' => $this->branchA->id,
        ]);
        $this->employeeUserA->roles()->sync([$this->employeeRole->id]);
    }

    public function test_offboarding_sequential_flow_requires_exit_interview_before_settlement_and_archival(): void
    {
        $offboarding = OffboardingRequest::create([
            'employee_id' => $this->empA->id,
            'initiated_by' => $this->employeeUserA->id,
            'separation_reason' => 'resignation',
            'remarks' => 'Relocation',
            'proposed_last_working_day' => now()->addDays(15)->toDateString(),
            'notice_period_days' => 15,
            'status' => 'pending_approval',
        ]);

        // Plain employee cannot approve or mutate clearance tasks
        $this->actingAs($this->employeeUserA)
            ->post(route('offboarding.approve', $offboarding), ['role' => 'manager'])
            ->assertStatus(403);

        // HR Branch A approves -> generates clearance tasks (excluding exit_interview/salary_settlement rows)
        $this->actingAs($this->hrUserA)
            ->post(route('offboarding.approve', $offboarding), ['role' => 'hr'])
            ->assertRedirect();

        $offboarding->refresh();
        $this->assertEquals('in_progress', $offboarding->status);
        $this->assertGreaterThan(0, $offboarding->clearanceTasks()->count());
        $this->assertEquals(0, $offboarding->tasks()->whereIn('task_type', ['exit_interview', 'salary_settlement'])->count());

        // Plain employee cannot update clearance tasks or calculate settlement
        $firstTask = $offboarding->clearanceTasks()->first();
        $this->actingAs($this->employeeUserA)
            ->post(route('offboarding.tasks.update', [$offboarding, $firstTask->id]), ['status' => 'completed'])
            ->assertStatus(403);

        $this->actingAs($this->employeeUserA)
            ->post(route('offboarding.settlement', $offboarding))
            ->assertStatus(403);

        // HR completes all clearance tasks -> transitions automatically to exit_interview_pending
        foreach ($offboarding->clearanceTasks as $task) {
            $this->actingAs($this->hrUserA)
                ->post(route('offboarding.tasks.update', [$offboarding, $task->id]), [
                    'status' => 'completed',
                    'notes' => 'Cleared',
                ])
                ->assertRedirect();
        }

        $offboarding->refresh();
        $this->assertEquals('exit_interview_pending', $offboarding->status);

        // Cannot skip directly to completion before exit interview when policy requires it
        $this->actingAs($this->hrUserA)
            ->post(route('offboarding.complete', $offboarding), [
                'actual_last_working_day' => now()->toDateString(),
            ])
            ->assertSessionHasErrors();

        $offboarding->refresh();
        $this->assertEquals('exit_interview_pending', $offboarding->status);

        // HR records Exit Interview with confidential notes -> transitions to settlement_pending
        $this->actingAs($this->hrUserA)
            ->post(route('offboarding.exit-interview.store', $offboarding), [
                'overall_experience_rating' => 4,
                'management_rating' => 4,
                'work_environment_rating' => 5,
                'compensation_rating' => 3,
                'would_recommend_company' => true,
                'primary_reason_for_leaving' => 'Relocation',
                'liked_most' => 'Great team',
                'areas_for_improvement' => 'More parking',
                'additional_comments' => 'CONFIDENTIAL_HR_INTERNAL_NOTE',
                'eligible_for_rehire' => true,
            ])
            ->assertRedirect(route('offboarding.show', $offboarding));

        $offboarding->refresh();
        $this->assertEquals('settlement_pending', $offboarding->status);

        // Departing employee sees Exit Interview page with confidential additional_comments redacted
        $this->actingAs($this->employeeUserA)
            ->get(route('offboarding.exit-interview', $offboarding))
            ->assertOk()
            ->assertDontSee('CONFIDENTIAL_HR_INTERNAL_NOTE');

        // Settlement preview uses actual Employee::basic_salary (3000) rather than broken relation
        $this->actingAs($this->hrUserA)
            ->post(route('offboarding.settlement', $offboarding))
            ->assertRedirect()
            ->assertSessionHas('settlement');

        $offboarding->refresh();
        $this->assertGreaterThan(0, (float) $offboarding->basic_salary_till_lwd);
        $this->assertGreaterThan(0, (float) $offboarding->net_settlement_amount);

        // Complete offboarding -> archives/deactivates employee & sets completion metadata
        $this->actingAs($this->hrUserA)
            ->post(route('offboarding.complete', $offboarding), [
                'actual_last_working_day' => now()->toDateString(),
            ])
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('offboarding.show', $offboarding));

        $offboarding->refresh();
        $this->empA->refresh();
        $this->assertEquals('completed', $offboarding->status);
        $this->assertNotNull($offboarding->completed_at);
        $this->assertTrue((bool) $offboarding->settlement_approved);
        $this->assertEquals('Resigned', $this->empA->exit_status);
    }

    public function test_multilevel_branch_leave_approval_enforces_manager_then_hr_and_branch_isolation(): void
    {
        // Configure Branch A multi-level workflow & roles; disallow admin override
        Setting::set('leave_approval_workflow', 'multi', 'leave', 'string', $this->branchA->id);
        Setting::set('leave_require_manager_before_hr', '1', 'leave', 'boolean', $this->branchA->id);
        Setting::set('leave_allow_admin_override', '0', 'leave', 'boolean', $this->branchA->id);
        Setting::set('leave_l1_approver_roles', json_encode(['manager']), 'leave', 'json', $this->branchA->id);
        Setting::set('leave_l2_approver_roles', json_encode(['hr']), 'leave', 'json', $this->branchA->id);

        $leaveType = LeaveType::create([
            'name' => 'Annual Leave',
            'code' => 'AL',
            'max_days_per_year' => 30,
            'is_paid' => true,
            'is_active' => true,
            'company_id' => $this->branchA->id,
        ]);

        LeaveBalance::create([
            'employee_id' => $this->empA->id,
            'leave_type_id' => $leaveType->id,
            'year' => now()->addDays(5)->year,
            'total_days' => 20,
            'used_days' => 0,
            'remaining_days' => 20,
        ]);

        $startDate = now()->addDays(5)->toDateString();
        $endDate = now()->addDays(6)->toDateString();

        $this->actingAs($this->employeeUserA)
            ->post(route('leave-requests.store'), [
                'leave_type_id' => $leaveType->id,
                'start_date' => $startDate,
                'end_date' => $endDate,
                'reason' => 'Family trip',
            ])
            ->assertRedirect();

        $leave = LeaveRequest::where('employee_id', $this->empA->id)->latest('id')->firstOrFail();
        $this->assertEquals('pending', $leave->status);
        $this->assertEquals('pending', $leave->manager_approval_status);

        // HR cannot approve Level 2 before Manager Level 1 completes
        $this->actingAs($this->hrUserA)
            ->post(route('leave-requests.approve', $leave->id))
            ->assertRedirect();
        $leave->refresh();
        $this->assertEquals('pending', $leave->status);
        $this->assertNull($leave->hr_approved_by);

        // Admin cannot override before Manager Level 1 when leave_allow_admin_override=false
        $this->actingAs($this->adminUser)
            ->post(route('leave-requests.approve', $leave->id))
            ->assertRedirect();
        $leave->refresh();
        $this->assertEquals('pending', $leave->status);
        $this->assertEquals('pending', $leave->manager_approval_status);

        // Manager from Branch B is denied cross-branch approval
        $this->actingAs($this->managerUserB)
            ->post(route('leave-requests.approve', $leave->id))
            ->assertStatus(403);

        // Manager Branch A approves Level 1 -> status remains pending awaiting HR
        $this->actingAs($this->managerUserA)
            ->post(route('leave-requests.approve', $leave->id), [
                'manager_notes' => 'Team coverage arranged',
            ])
            ->assertRedirect();

        $leave->refresh();
        $this->assertEquals('pending', $leave->status);
        $this->assertEquals('approved', $leave->manager_approval_status);
        $this->assertEquals($this->managerUserA->id, $leave->manager_approved_by);

        // Branch A HR gives Level 2 final approval -> approved & balance deducted
        $this->actingAs($this->hrUserA)
            ->post(route('leave-requests.approve', $leave->id), [
                'hr_notes' => 'Verified with policy',
            ])
            ->assertRedirect();

        $leave->refresh();
        $this->assertEquals('approved', $leave->status);
        $this->assertEquals($this->hrUserA->id, $leave->hr_approved_by);
        $this->assertNotNull($leave->hr_approved_at);

        $balance = LeaveBalance::where('employee_id', $this->empA->id)
            ->where('leave_type_id', $leaveType->id)
            ->firstOrFail();
        $this->assertGreaterThan(0, (float) $balance->used_days);
    }

    public function test_probation_months_setting_blocks_early_leave_submission(): void
    {
        Setting::set('probation_leave_eligibility', '0', 'leave', 'boolean', $this->branchA->id);
        Setting::set('default_probation_months', '6', 'employee', 'integer', $this->branchA->id);

        $newEmp = Employee::create([
            'name' => 'Probation Hire',
            'email' => 'probation@example.test',
            'employee_code' => 'PRB-01',
            'company_id' => $this->branchA->id,
            'department_id' => $this->deptA->id,
            'basic_salary' => 2500,
            'joining_date' => now()->subMonths(2)->toDateString(),
            'joined_date' => now()->subMonths(2)->toDateString(),
            'gender' => 'Female',
            'is_active' => true,
        ]);

        $newUser = User::create([
            'name' => 'Probation Hire',
            'email' => 'probation@example.test',
            'password' => bcrypt('password'),
            'role' => 'employee',
            'employee_id' => $newEmp->id,
            'company_id' => $this->branchA->id,
        ]);
        $newUser->roles()->sync([$this->employeeRole->id]);

        $leaveType = LeaveType::create([
            'name' => 'Annual Leave',
            'code' => 'AL2',
            'max_days_per_year' => 20,
            'is_paid' => true,
            'is_active' => true,
            'company_id' => $this->branchA->id,
        ]);

        $this->actingAs($newUser)
            ->post(route('leave-requests.store'), [
                'leave_type_id' => $leaveType->id,
                'start_date' => now()->addDays(5)->toDateString(),
                'end_date' => now()->addDays(5)->toDateString(),
                'reason' => 'Break',
            ])
            ->assertSessionHas('error');

        $this->assertDatabaseMissing('leave_requests', ['employee_id' => $newEmp->id]);
    }

    public function test_settings_pages_render_without_error_and_expense_settings_are_enforced(): void
    {
        // Regression check for fixed getSystemSettings() Undefined $request HTTP 500 bug
        $this->actingAs($this->adminUser)->get(route('settings.index'))->assertOk();
        $this->actingAs($this->adminUser)->get(route('settings.system'))->assertOk();
        $this->actingAs($this->adminUser)->get(route('settings.leave', ['company_id' => $this->branchA->id]))->assertOk();
        $this->actingAs($this->adminUser)->get(route('settings.offboarding', ['company_id' => $this->branchA->id]))->assertOk();

        // Save multi-level branch leave settings
        $this->actingAs($this->adminUser)
            ->post(route('settings.leave.update'), [
                'scope_type' => 'company',
                'company_id' => $this->branchA->id,
                'annual_leave_days' => 24,
                'carry_forward_enabled' => false,
                'leave_approval_workflow' => 'multi',
                'leave_l1_approver_roles' => ['manager'],
                'leave_l2_approver_roles' => ['hr'],
                'leave_require_manager_before_hr' => true,
                'leave_allow_admin_override' => true,
                'leave_no_manager_fallback' => 'hr',
            ])
            ->assertSessionHasNoErrors()
            ->assertRedirect();

        $this->assertEquals('multi', Setting::where('key', 'leave_approval_workflow')->where('company_id', $this->branchA->id)->value('value'));

        // Expense policy auto-flag & payment method enforcement
        Setting::set('policy_violation_auto_flag', '1', 'expense', 'boolean', $this->branchA->id);
        Setting::set('allow_direct_payment', '0', 'expense', 'boolean', $this->branchA->id);

        $category = ExpenseCategory::create([
            'name' => 'Travel',
            'company_id' => $this->branchA->id,
            'policy_limit_amount' => 100,
            'requires_receipt' => false,
            'is_active' => true,
        ]);

        $this->actingAs($this->employeeUserA)
            ->post(route('expenses.store'), [
                'expense_category_id' => $category->id,
                'expense_date' => now()->toDateString(),
                'amount' => 350.00,
                'business_purpose' => 'Client Flight Booking',
                'payment_method' => 'personal_card',
                'submit_now' => true,
            ])
            ->assertSessionHasNoErrors()
            ->assertRedirect();

        $claim = ExpenseClaim::where('employee_id', $this->empA->id)->latest('id')->firstOrFail();
        $this->assertTrue((bool) $claim->policy_violation_flag);

        $claim->update(['status' => 'finance_approved']);

        // Direct bank payment must be blocked when allow_direct_payment is disabled
        $this->actingAs($this->adminUser)
            ->post(route('expenses.process-payment', $claim->id), [
                'payment_reference' => 'TRX-999',
                'paid_at' => now()->toDateString(),
            ])
            ->assertSessionHas('error');
    }
}
