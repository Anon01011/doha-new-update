<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\Employee;
use App\Models\LeaveType;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class LeaveTypeTest extends TestCase
{
    use RefreshDatabase;

    protected Company $branch1;
    protected Company $branch2;
    protected User $adminUser;
    protected User $hrUser;
    protected User $employeeUser;

    protected function setUp(): void
    {
        parent::setUp();

        $this->branch1 = Company::create(['name' => 'Branch One']);
        $this->branch2 = Company::create(['name' => 'Branch Two']);

        $adminRole = Role::firstOrCreate(['slug' => 'admin'], ['name' => 'Admin', 'is_active' => true]);
        $hrRole = Role::firstOrCreate(['slug' => 'hr'], ['name' => 'HR', 'is_active' => true]);
        $perm = Permission::firstOrCreate(
            ['slug' => 'manage-leave-types'],
            ['name' => 'Manage Leave Types', 'module' => 'leave', 'is_active' => true]
        );
        $hrRole->permissions()->syncWithoutDetaching([$perm->id]);

        $this->adminUser = User::create([
            'name' => 'Admin User',
            'email' => 'admin_lt@example.com',
            'password' => bcrypt('password'),
            'role' => 'admin',
        ]);
        $this->adminUser->roles()->sync([$adminRole->id]);

        $this->hrUser = User::create([
            'name' => 'HR User',
            'email' => 'hr_lt@example.com',
            'password' => bcrypt('password'),
            'role' => 'hr',
            'company_id' => $this->branch1->id,
        ]);
        $this->hrUser->roles()->sync([$hrRole->id]);

        $emp = Employee::create([
            'name' => 'Plain Employee',
            'gender' => 'Male',
            'employee_code' => 'EMP-LT-1',
            'company_id' => $this->branch1->id,
            'basic_salary' => 1000,
        ]);

        $this->employeeUser = User::create([
            'name' => 'Employee User',
            'email' => 'emp_lt@example.com',
            'password' => bcrypt('password'),
            'role' => 'employee',
            'company_id' => $this->branch1->id,
            'employee_id' => $emp->id,
        ]);
    }

    public function test_admin_can_create_and_update_leave_type_without_company_id(): void
    {
        $response = $this->actingAs($this->adminUser)->post(route('leave-types.store'), [
            'name' => 'Annual Leave',
            'code' => 'AL',
            'max_days_per_year' => 21,
            'min_notice_days' => null,
            'carry_forward_allowed' => true,
            'carry_forward_max_days' => 5,
            'requires_approval' => true,
            'requires_attachment' => false,
            'is_paid' => true,
            'description' => 'Standard annual leave policy',
            'is_active' => true,
        ]);

        $response->assertRedirect(route('leave-types.index'));
        $response->assertSessionHasNoErrors();

        $this->assertDatabaseHas('leave_types', [
            'name' => 'Annual Leave',
            'code' => 'AL',
            'company_id' => null,
        ]);

        $leaveType = LeaveType::withoutGlobalScope('company')->where('code', 'AL')->firstOrFail();

        $updateResponse = $this->actingAs($this->adminUser)->put(route('leave-types.update', $leaveType), [
            'name' => 'Annual Leave Updated',
            'code' => 'AL',
            'max_days_per_year' => 25,
            'carry_forward_allowed' => false,
            'requires_approval' => true,
            'requires_attachment' => false,
            'is_paid' => true,
            'is_active' => true,
        ]);

        $updateResponse->assertRedirect(route('leave-types.show', $leaveType));
        $updateResponse->assertSessionHasNoErrors();
        $this->assertDatabaseHas('leave_types', [
            'id' => $leaveType->id,
            'name' => 'Annual Leave Updated',
            'max_days_per_year' => 25,
        ]);
    }

    public function test_non_admin_leave_type_creation_is_scoped_to_own_company(): void
    {
        $response = $this->actingAs($this->hrUser)->post(route('leave-types.store'), [
            'name' => 'Sick Leave',
            'code' => 'SL',
            'company_id' => $this->branch2->id, // spoofed different branch
            'max_days_per_year' => 14,
            'requires_approval' => true,
            'is_paid' => true,
            'is_active' => true,
        ]);

        $response->assertRedirect(route('leave-types.index'));
        $this->assertDatabaseHas('leave_types', [
            'code' => 'SL',
            'company_id' => $this->branch1->id,
        ]);
    }

    public function test_unauthorized_user_cannot_create_leave_type(): void
    {
        $response = $this->actingAs($this->employeeUser)->post(route('leave-types.store'), [
            'name' => 'Blocked Leave',
            'code' => 'BL',
            'max_days_per_year' => 5,
        ]);

        $response->assertStatus(403);
    }
}
