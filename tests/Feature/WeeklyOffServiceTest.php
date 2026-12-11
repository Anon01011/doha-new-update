<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\Employee;
use App\Models\EmployeeWeeklyOff;
use App\Models\Permission;
use App\Models\Role;
use App\Models\Setting;
use App\Models\User;
use App\Services\WeeklyOffService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class WeeklyOffServiceTest extends TestCase
{
    use RefreshDatabase;

    protected WeeklyOffService $weeklyOffService;

    protected function setUp(): void
    {
        parent::setUp();
        $this->weeklyOffService = app(WeeklyOffService::class);
    }

    public function test_fallback_to_branch_weekly_off_when_no_staff_off_exists()
    {
        // Create branch with Friday and Saturday as weekly offs
        $branch = Company::create([
            'name' => 'Test Branch',
            'weekly_off_days' => ['Friday', 'Saturday'],
        ]);

        $employee = Employee::create([
            'name' => 'John Doe',
            'gender' => 'Male',
            'company_id' => $branch->id,
            'employee_code' => 'EMP001',
        ]);

        // Query date: July 8, 2026 (Wednesday) - not a weekly off
        $this->assertFalse($this->weeklyOffService->isWeeklyOff($employee, '2026-07-08'));

        // July 10, 2026 (Friday) - should be weekly off
        $this->assertTrue($this->weeklyOffService->isWeeklyOff($employee, '2026-07-10'));

        // July 11, 2026 (Saturday) - should be weekly off
        $this->assertTrue($this->weeklyOffService->isWeeklyOff($employee, '2026-07-11'));
    }

    public function test_staff_wise_weekly_off_with_effective_date()
    {
        $branch = Company::create([
            'name' => 'Test Branch',
            'weekly_off_days' => ['Friday', 'Saturday'],
        ]);

        $employee = Employee::create([
            'name' => 'John Doe',
            'gender' => 'Male',
            'company_id' => $branch->id,
            'employee_code' => 'EMP001',
        ]);

        // Staff weekly off: Sunday, effective July 5, 2026
        EmployeeWeeklyOff::create([
            'employee_id' => $employee->id,
            'weekly_off_day' => 'Sunday',
            'effective_date' => '2026-07-05',
        ]);

        // July 3, 2026 (Friday) - Before effective date: should still fall back to branch weekly off (Friday)
        $this->assertTrue($this->weeklyOffService->isWeeklyOff($employee, '2026-07-03'));
        // July 5, 2026 (Sunday) - On effective date: should be weekly off (Sunday)
        $this->assertTrue($this->weeklyOffService->isWeeklyOff($employee, '2026-07-05'));
        // July 10, 2026 (Friday) - After effective date: should NOT be weekly off anymore (since overridden by staff-wise Sunday)
        $this->assertFalse($this->weeklyOffService->isWeeklyOff($employee, '2026-07-10'));
    }

    public function test_multiple_staff_wise_weekly_offs_over_time()
    {
        $branch = Company::create([
            'name' => 'Test Branch',
            'weekly_off_days' => ['Friday'],
        ]);

        $employee = Employee::create([
            'name' => 'John Doe',
            'gender' => 'Male',
            'company_id' => $branch->id,
            'employee_code' => 'EMP001',
        ]);

        // Sunday, effective July 1, 2026
        EmployeeWeeklyOff::create([
            'employee_id' => $employee->id,
            'weekly_off_day' => 'Sunday',
            'effective_date' => '2026-07-01',
        ]);

        // Monday, effective July 15, 2026
        EmployeeWeeklyOff::create([
            'employee_id' => $employee->id,
            'weekly_off_day' => 'Monday',
            'effective_date' => '2026-07-15',
        ]);

        // July 5, 2026 (Sunday) - falls in the first period: should be Sunday
        $this->assertTrue($this->weeklyOffService->isWeeklyOff($employee, '2026-07-05'));
        // July 6, 2026 (Monday) - falls in the first period: should NOT be weekly off
        $this->assertFalse($this->weeklyOffService->isWeeklyOff($employee, '2026-07-06'));

        // July 20, 2026 (Monday) - falls in the second period: should be Monday
        $this->assertTrue($this->weeklyOffService->isWeeklyOff($employee, '2026-07-20'));
        // July 19, 2026 (Sunday) - falls in the second period: should NOT be weekly off anymore
        $this->assertFalse($this->weeklyOffService->isWeeklyOff($employee, '2026-07-19'));
    }

    public function test_bulk_weekly_off_assigns_upserts_replaces_and_enforces_branch_security(): void
    {
        $branchA = Company::create(['name' => 'Branch A', 'weekly_off_days' => ['Friday']]);
        $branchB = Company::create(['name' => 'Branch B', 'weekly_off_days' => ['Friday']]);

        $adminRole = Role::firstOrCreate(['slug' => 'admin'], ['name' => 'Admin', 'is_active' => true]);
        $hrRole = Role::firstOrCreate(['slug' => 'hr'], ['name' => 'HR', 'is_active' => true]);
        $empRole = Role::firstOrCreate(['slug' => 'employee'], ['name' => 'Employee', 'is_active' => true]);
        $editEmpPerm = Permission::firstOrCreate(['slug' => 'edit-employees'], ['name' => 'Edit Employees', 'module' => 'employee']);
        $hrRole->permissions()->syncWithoutDetaching([$editEmpPerm->id]);

        $admin = User::create([
            'name' => 'Admin User',
            'email' => 'admin.wo@example.test',
            'password' => bcrypt('password'),
            'role' => 'admin',
        ]);
        $admin->roles()->sync([$adminRole->id]);

        $hrA = User::create([
            'name' => 'HR Branch A',
            'email' => 'hra.wo@example.test',
            'password' => bcrypt('password'),
            'role' => 'hr',
            'company_id' => $branchA->id,
        ]);
        $hrA->roles()->sync([$hrRole->id]);

        $empUser = User::create([
            'name' => 'Plain Employee',
            'email' => 'emp.wo@example.test',
            'password' => bcrypt('password'),
            'role' => 'employee',
            'company_id' => $branchA->id,
        ]);
        $empUser->roles()->sync([$empRole->id]);

        $empA1 = Employee::create(['name' => 'Emp A1', 'gender' => 'Male', 'company_id' => $branchA->id, 'employee_code' => 'WO-A1']);
        $empA2 = Employee::create(['name' => 'Emp A2', 'gender' => 'Female', 'company_id' => $branchA->id, 'employee_code' => 'WO-A2']);
        $empB1 = Employee::create(['name' => 'Emp B1', 'gender' => 'Male', 'company_id' => $branchB->id, 'employee_code' => 'WO-B1']);

        // Plain employee is denied 403
        $this->actingAs($empUser)
            ->post(route('employees.bulk-weekly-off'), [
                'employee_ids' => [$empA1->id],
                'weekly_off_day' => 'Sunday',
                'effective_date' => '2026-08-01',
            ])
            ->assertStatus(403);

        // Non-admin HR cannot set weekly off on Branch B employee
        $this->actingAs($hrA)
            ->post(route('employees.bulk-weekly-off'), [
                'employee_ids' => [$empA1->id, $empB1->id],
                'weekly_off_day' => 'Sunday',
                'effective_date' => '2026-08-01',
            ])
            ->assertStatus(403);

        // Branch A HR can bulk assign for Branch A employees
        $this->actingAs($hrA)
            ->post(route('employees.bulk-weekly-off'), [
                'employee_ids' => [$empA1->id, $empA2->id],
                'weekly_off_day' => 'Sunday',
                'effective_date' => '2026-08-01',
                'mode' => 'upsert_date',
            ])
            ->assertSessionHasNoErrors()
            ->assertSessionHas('success');

        $this->assertTrue($this->weeklyOffService->isWeeklyOff($empA1->fresh(), '2026-08-02')); // Sunday
        $this->assertTrue($this->weeklyOffService->isWeeklyOff($empA2->fresh(), '2026-08-02')); // Sunday
        $this->assertFalse($this->weeklyOffService->isWeeklyOff($empA1->fresh(), '2026-08-07')); // Friday overridden

        // Upsert on same effective_date updates instead of creating duplicate row
        $this->actingAs($admin)
            ->post(route('employees.bulk-weekly-off'), [
                'employee_ids' => [$empA1->id, $empA2->id],
                'weekly_off_day' => 'Tuesday',
                'effective_date' => '2026-08-01',
                'mode' => 'upsert_date',
            ])
            ->assertSessionHasNoErrors();

        $this->assertEquals(1, EmployeeWeeklyOff::where('employee_id', $empA1->id)->count());
        $this->assertTrue($this->weeklyOffService->isWeeklyOff($empA1->fresh(), '2026-08-04')); // Tuesday

        // Replace-all removes prior records and inserts clean new effective rule
        EmployeeWeeklyOff::create([
            'employee_id' => $empA1->id,
            'weekly_off_day' => 'Monday',
            'effective_date' => '2026-07-01',
        ]);
        $this->assertEquals(2, EmployeeWeeklyOff::where('employee_id', $empA1->id)->count());

        $this->actingAs($admin)
            ->post(route('employees.bulk-weekly-off'), [
                'employee_ids' => [$empA1->id],
                'weekly_off_day' => 'Wednesday',
                'effective_date' => '2026-08-10',
                'mode' => 'replace_all',
            ])
            ->assertSessionHasNoErrors();

        $this->assertEquals(1, EmployeeWeeklyOff::where('employee_id', $empA1->id)->count());
        $this->assertTrue($this->weeklyOffService->isWeeklyOff($empA1->fresh(), '2026-08-12')); // Wednesday

        // Null-company employee cannot be edited by non-admin HR (SQL NULL NOT IN bypass guard)
        $unassignedEmp = Employee::create([
            'name' => 'No Branch Emp',
            'gender' => 'Male',
            'company_id' => null,
            'employee_code' => 'WO-NONE',
        ]);
        $this->actingAs($hrA)
            ->post(route('employees.bulk-weekly-off'), [
                'employee_ids' => [$unassignedEmp->id],
                'weekly_off_days' => ['Friday', 'Saturday'],
                'effective_date' => '2026-08-15',
            ])
            ->assertStatus(403);
    }

    public function test_multi_day_weekly_off_works_across_service_map_model_and_bulk_upsert(): void
    {
        $branch = Company::create(['name' => 'Multi WO Branch', 'weekly_off_days' => ['Sunday']]);
        $adminRole = Role::firstOrCreate(['slug' => 'admin'], ['name' => 'Admin', 'is_active' => true]);
        $admin = User::create([
            'name' => 'Multi WO Admin',
            'email' => 'admin.multiwo@example.test',
            'password' => bcrypt('password'),
            'role' => 'admin',
        ]);
        $admin->roles()->sync([$adminRole->id]);

        $emp1 = Employee::create(['name' => 'Multi Emp 1', 'gender' => 'Male', 'company_id' => $branch->id, 'employee_code' => 'MWO-1']);
        $emp2 = Employee::create(['name' => 'Multi Emp 2', 'gender' => 'Female', 'company_id' => $branch->id, 'employee_code' => 'MWO-2']);

        // 1. Bulk assign TWO weekly off days (Friday & Saturday) starting 2026-09-01
        $this->actingAs($admin)
            ->post(route('employees.bulk-weekly-off'), [
                'employee_ids' => [$emp1->id, $emp2->id],
                'weekly_off_days' => ['Friday', 'Saturday'],
                'effective_date' => '2026-09-01',
                'mode' => 'upsert_date',
            ])
            ->assertSessionHasNoErrors()
            ->assertSessionHas('success');

        $this->assertEquals(2, EmployeeWeeklyOff::where('employee_id', $emp1->id)->count());

        // Verify direct service (both unloaded & eager-loaded) and Employee model methods
        $freshEmp1 = Employee::with(['weeklyOffs', 'company'])->find($emp1->id);
        // 2026-09-04 is Friday, 2026-09-05 is Saturday, 2026-09-06 is Sunday
        $this->assertEqualsCanonicalizing(['Friday', 'Saturday'], $this->weeklyOffService->getWeeklyOffDaysForEmployee($freshEmp1, '2026-09-04'));
        $this->assertEqualsCanonicalizing(['Friday', 'Saturday'], $this->weeklyOffService->getWeeklyOffDaysForEmployee($emp1->fresh(), '2026-09-04'));
        $this->assertEqualsCanonicalizing(['Friday', 'Saturday'], $freshEmp1->getWeeklyOffForDate('2026-09-04'));
        $this->assertTrue($this->weeklyOffService->isWeeklyOff($freshEmp1, '2026-09-04')); // Friday
        $this->assertTrue($this->weeklyOffService->isWeeklyOff($freshEmp1, '2026-09-05')); // Saturday
        $this->assertFalse($this->weeklyOffService->isWeeklyOff($freshEmp1, '2026-09-06')); // Sunday overridden

        // Verify map helper resolves ALL days sharing the latest effective_date
        $map = $this->weeklyOffService->buildWeeklyOffMap(collect([$freshEmp1]));
        $this->assertTrue($this->weeklyOffService->isWeeklyOffFromMap($freshEmp1->id, '2026-09-04', $map));
        $this->assertTrue($this->weeklyOffService->isWeeklyOffFromMap($freshEmp1->id, '2026-09-05', $map));
        $this->assertFalse($this->weeklyOffService->isWeeklyOffFromMap($freshEmp1->id, '2026-09-06', $map));

        // Sep 1..Sep 14, 2026 has 2 Fridays (Sep 4, 11) and 2 Saturdays (Sep 5, 12) = 4 days
        $this->assertEquals(4, $this->weeklyOffService->countWeeklyOffDaysInRange(
            $emp1->fresh(),
            Carbon::parse('2026-09-01'),
            Carbon::parse('2026-09-14')
        ));

        // 2. Updating the same effective_date to ['Saturday', 'Sunday'] via upsert_date removes stale Friday cleanly
        $this->actingAs($admin)
            ->post(route('employees.bulk-weekly-off'), [
                'employee_ids' => [$emp1->id],
                'weekly_off_days' => ['Saturday', 'Sunday'],
                'effective_date' => '2026-09-01',
                'mode' => 'upsert_date',
            ])
            ->assertSessionHasNoErrors();

        $daysAfterUpdate = $this->weeklyOffService->getWeeklyOffDaysForEmployee($emp1->fresh(), '2026-09-04');
        $this->assertEqualsCanonicalizing(['Saturday', 'Sunday'], $daysAfterUpdate);
        $this->assertFalse($this->weeklyOffService->isWeeklyOff($emp1->fresh(), '2026-09-04')); // Friday removed
        $this->assertTrue($this->weeklyOffService->isWeeklyOff($emp1->fresh(), '2026-09-05'));  // Saturday kept
        $this->assertTrue($this->weeklyOffService->isWeeklyOff($emp1->fresh(), '2026-09-06'));  // Sunday added

        // 3. Later effective_date ('2026-09-15' => ['Monday']) overrides cleanly after 2026-09-15 only
        $this->actingAs($admin)
            ->post(route('employees.bulk-weekly-off'), [
                'employee_ids' => [$emp1->id],
                'weekly_off_days' => ['Monday'],
                'effective_date' => '2026-09-15',
                'mode' => 'upsert_date',
            ])
            ->assertSessionHasNoErrors();

        $this->assertTrue($this->weeklyOffService->isWeeklyOff($emp1->fresh(), '2026-09-13'));  // Sun still off before Sep 15
        $this->assertFalse($this->weeklyOffService->isWeeklyOff($emp1->fresh(), '2026-09-19')); // Sat no longer off after Sep 15
        $this->assertTrue($this->weeklyOffService->isWeeklyOff($emp1->fresh(), '2026-09-21'));  // Monday is off after Sep 15

        // 4. Empty weekly_off_days array is rejected by validation
        $this->actingAs($admin)
            ->post(route('employees.bulk-weekly-off'), [
                'employee_ids' => [$emp1->id],
                'weekly_off_days' => [],
                'effective_date' => '2026-09-20',
            ])
            ->assertSessionHasErrors('weekly_off_days');

        // 5. Updating an employee via EmployeeController with sync_weekly_offs=1 and empty weekly_offs clears overrides
        $this->actingAs($admin)
            ->put(route('employees.update', $emp1->id), [
                'name' => $emp1->name,
                'gender' => 'Male',
                'company_id' => $branch->id,
                'sync_weekly_offs' => 1,
            ])
            ->assertSessionHasNoErrors();

        $this->assertEquals(0, EmployeeWeeklyOff::where('employee_id', $emp1->id)->count());
        // Falls back to branch Sunday
        $this->assertEquals(['Sunday'], $this->weeklyOffService->getWeeklyOffDaysForEmployee($emp1->fresh(), '2026-09-20'));
    }

    public function test_bulk_weekly_off_requires_manage_bulk_weekly_off_permission_and_default_roles(): void
    {
        $branchA = Company::create(['name' => 'Perm Branch A', 'weekly_off_days' => ['Friday']]);
        $branchB = Company::create(['name' => 'Perm Branch B', 'weekly_off_days' => ['Friday']]);

        // Ensure seeder creates/assigns permission properly on default roles
        $this->seed(\Database\Seeders\RolePermissionSeeder::class);

        $perm = Permission::where('slug', 'manage-bulk-weekly-off')->first();
        $this->assertNotNull($perm);
        $this->assertEquals('employee', $perm->module);

        $adminRole = Role::where('slug', 'admin')->firstOrFail();
        $hrRole = Role::where('slug', 'hr')->firstOrFail();
        $managerRole = Role::where('slug', 'manager')->firstOrFail();
        $financeRole = Role::where('slug', 'finance')->firstOrFail();
        $employeeRole = Role::where('slug', 'employee')->firstOrFail();

        $this->assertTrue($adminRole->permissions()->where('slug', 'manage-bulk-weekly-off')->exists());
        $this->assertTrue($hrRole->permissions()->where('slug', 'manage-bulk-weekly-off')->exists());
        $this->assertTrue($managerRole->permissions()->where('slug', 'manage-bulk-weekly-off')->exists());
        $this->assertFalse($financeRole->permissions()->where('slug', 'manage-bulk-weekly-off')->exists());
        $this->assertFalse($employeeRole->permissions()->where('slug', 'manage-bulk-weekly-off')->exists());

        $empA = Employee::create(['name' => 'Perm Emp A', 'gender' => 'Male', 'company_id' => $branchA->id, 'employee_code' => 'PWO-A']);
        $empB = Employee::create(['name' => 'Perm Emp B', 'gender' => 'Male', 'company_id' => $branchB->id, 'employee_code' => 'PWO-B']);

        // 1. Default Manager (has manage-bulk-weekly-off) can bulk-update Branch A employees, but blocked on Branch B
        $manager = User::create([
            'name' => 'Branch A Manager',
            'email' => 'mgr.pwo@example.test',
            'password' => bcrypt('password'),
            'role' => 'manager',
            'company_id' => $branchA->id,
        ]);
        $manager->roles()->sync([$managerRole->id]);

        $this->actingAs($manager)
            ->post(route('employees.bulk-weekly-off'), [
                'employee_ids' => [$empA->id],
                'weekly_off_days' => ['Saturday', 'Sunday'],
                'effective_date' => '2026-10-01',
            ])
            ->assertSessionHasNoErrors()
            ->assertSessionHas('success');

        $this->assertEqualsCanonicalizing(['Saturday', 'Sunday'], $this->weeklyOffService->getWeeklyOffDaysForEmployee($empA->fresh(), '2026-10-03'));

        $this->actingAs($manager)
            ->post(route('employees.bulk-weekly-off'), [
                'employee_ids' => [$empB->id],
                'weekly_off_days' => ['Sunday'],
                'effective_date' => '2026-10-01',
            ])
            ->assertStatus(403);

        // 2. Finance user without manage-bulk-weekly-off is denied 403
        $finance = User::create([
            'name' => 'Finance User',
            'email' => 'fin.pwo@example.test',
            'password' => bcrypt('password'),
            'role' => 'finance',
            'company_id' => $branchA->id,
        ]);
        $finance->roles()->sync([$financeRole->id]);

        $this->actingAs($finance)
            ->post(route('employees.bulk-weekly-off'), [
                'employee_ids' => [$empA->id],
                'weekly_off_days' => ['Monday'],
                'effective_date' => '2026-10-05',
            ])
            ->assertStatus(403);

        // 3. Even HR with edit-employees is denied 403 if manage-bulk-weekly-off is revoked from HR role
        $hrRole->permissions()->detach($perm->id);
        $hrUser = User::create([
            'name' => 'Revoked HR',
            'email' => 'hr.revoked.pwo@example.test',
            'password' => bcrypt('password'),
            'role' => 'hr',
            'company_id' => $branchA->id,
        ]);
        $hrUser->roles()->sync([$hrRole->id]);

        $this->actingAs($hrUser->fresh())
            ->post(route('employees.bulk-weekly-off'), [
                'employee_ids' => [$empA->id],
                'weekly_off_days' => ['Tuesday'],
                'effective_date' => '2026-10-06',
            ])
            ->assertStatus(403);

        // 4. Custom role (e.g. shiftmanager) explicitly granted manage-bulk-weekly-off can call route('employees.bulk-weekly-off')
        $customRole = Role::create(['slug' => 'shiftmanager', 'name' => 'Shift Manager', 'is_active' => true]);
        $customRole->permissions()->sync([$perm->id]);
        $customUser = User::create([
            'name' => 'Shift Supervisor',
            'email' => 'shift.sup.pwo@example.test',
            'password' => bcrypt('password'),
            'role' => 'shiftmanager',
            'company_id' => $branchA->id,
        ]);
        $customUser->roles()->sync([$customRole->id]);

        $this->actingAs($customUser)
            ->get(route('employees.index', ['bulk_mode' => 'weekly_off']))
            ->assertOk();

        $this->actingAs($customUser)
            ->post(route('employees.bulk-weekly-off'), [
                'employee_ids' => [$empA->id],
                'weekly_off_days' => ['Wednesday'],
                'effective_date' => '2026-10-07',
            ])
            ->assertSessionHasNoErrors()
            ->assertSessionHas('success');

        $this->assertEquals(['Wednesday'], $this->weeklyOffService->getWeeklyOffDaysForEmployee($empA->fresh(), '2026-10-07'));
    }

    public function test_four_tier_weekly_off_hierarchy_respects_staff_branch_and_attendance_settings(): void
    {
        $branchWithOffs = Company::create([
            'name' => 'Branch With Own Offs',
            'weekly_off_days' => ['Thursday'],
        ]);
        $branchUsingBranchSetting = Company::create([
            'name' => 'Branch Using Branch Setting',
            'weekly_off_days' => [],
        ]);
        $branchUsingGlobalSetting = Company::create([
            'name' => 'Branch Using Global Setting',
            'weekly_off_days' => null,
        ]);

        // Tier 4: Global Attendance Setting weekend_days = ['Sunday']
        Setting::set('weekend_days', ['Sunday'], 'attendance', 'json', null);
        // Tier 3: Branch-specific Attendance Setting weekend_days = ['Friday', 'Saturday']
        Setting::set('weekend_days', ['Friday', 'Saturday'], 'attendance', 'json', $branchUsingBranchSetting->id);

        $empTier2 = Employee::create([
            'name' => 'Emp Tier 2',
            'gender' => 'Male',
            'company_id' => $branchWithOffs->id,
            'employee_code' => 'T2-01',
        ]);
        $empTier3 = Employee::create([
            'name' => 'Emp Tier 3',
            'gender' => 'Female',
            'company_id' => $branchUsingBranchSetting->id,
            'employee_code' => 'T3-01',
        ]);
        $empTier4 = Employee::create([
            'name' => 'Emp Tier 4',
            'gender' => 'Male',
            'company_id' => $branchUsingGlobalSetting->id,
            'employee_code' => 'T4-01',
        ]);

        // 2026-11-06 = Friday, 2026-11-07 = Saturday, 2026-11-08 = Sunday, 2026-11-05 = Thursday
        $this->assertEquals(['Thursday'], $this->weeklyOffService->getWeeklyOffDaysForEmployee($empTier2, '2026-11-05'));
        $this->assertEqualsCanonicalizing(['Friday', 'Saturday'], $this->weeklyOffService->getWeeklyOffDaysForEmployee($empTier3, '2026-11-06'));
        $this->assertEquals(['Sunday'], $this->weeklyOffService->getWeeklyOffDaysForEmployee($empTier4, '2026-11-08'));

        // Map builder also resolves 4-tier hierarchy consistently
        $map = $this->weeklyOffService->buildWeeklyOffMap(collect([$empTier2, $empTier3, $empTier4]));
        $this->assertTrue($this->weeklyOffService->isWeeklyOffFromMap($empTier2->id, '2026-11-05', $map));
        $this->assertFalse($this->weeklyOffService->isWeeklyOffFromMap($empTier2->id, '2026-11-08', $map));
        $this->assertTrue($this->weeklyOffService->isWeeklyOffFromMap($empTier3->id, '2026-11-06', $map));
        $this->assertTrue($this->weeklyOffService->isWeeklyOffFromMap($empTier3->id, '2026-11-07', $map));
        $this->assertFalse($this->weeklyOffService->isWeeklyOffFromMap($empTier3->id, '2026-11-08', $map));
        $this->assertTrue($this->weeklyOffService->isWeeklyOffFromMap($empTier4->id, '2026-11-08', $map));
        $this->assertFalse($this->weeklyOffService->isWeeklyOffFromMap($empTier4->id, '2026-11-06', $map));

        // Tier 1: Staff-wise override on Tier 4 employee beats Global Attendance Setting
        EmployeeWeeklyOff::create([
            'employee_id' => $empTier4->id,
            'weekly_off_day' => 'Wednesday',
            'effective_date' => '2026-11-01',
        ]);
        $this->assertEquals(['Wednesday'], $this->weeklyOffService->getWeeklyOffDaysForEmployee($empTier4->fresh(), '2026-11-04'));
        $this->assertFalse($this->weeklyOffService->isWeeklyOff($empTier4->fresh(), '2026-11-08'));

        // Updating Global Setting flushes settings_all_weekend_days cache immediately
        Setting::set('weekend_days', ['Monday', 'Tuesday'], 'attendance', 'json', null);
        $empTier4Another = Employee::create([
            'name' => 'Emp Tier 4 Updated',
            'gender' => 'Female',
            'company_id' => $branchUsingGlobalSetting->id,
            'employee_code' => 'T4-02',
        ]);
        $this->assertEqualsCanonicalizing(['Monday', 'Tuesday'], $this->weeklyOffService->getWeeklyOffDaysForEmployee($empTier4Another, '2026-11-09'));
    }

    public function test_bulk_weekly_off_clear_to_default_reverts_staff_to_branch_or_attendance_settings(): void
    {
        $branchWithOff = Company::create(['name' => 'Revert Branch Off', 'weekly_off_days' => ['Friday']]);
        $branchGlobalOnly = Company::create(['name' => 'Revert Global Off', 'weekly_off_days' => []]);
        Setting::set('weekend_days', ['Saturday', 'Sunday'], 'attendance', 'json', null);

        $adminRole = Role::firstOrCreate(['slug' => 'admin'], ['name' => 'Admin', 'is_active' => true]);
        $admin = User::create([
            'name' => 'Revert Admin',
            'email' => 'admin.revert.wo@example.test',
            'password' => bcrypt('password'),
            'role' => 'admin',
        ]);
        $admin->roles()->sync([$adminRole->id]);

        $empBranch = Employee::create(['name' => 'Emp Revert Branch', 'gender' => 'Male', 'company_id' => $branchWithOff->id, 'employee_code' => 'REV-1']);
        $empGlobal = Employee::create(['name' => 'Emp Revert Global', 'gender' => 'Female', 'company_id' => $branchGlobalOnly->id, 'employee_code' => 'REV-2']);

        EmployeeWeeklyOff::create(['employee_id' => $empBranch->id, 'weekly_off_day' => 'Tuesday', 'effective_date' => '2026-12-01']);
        EmployeeWeeklyOff::create(['employee_id' => $empGlobal->id, 'weekly_off_day' => 'Wednesday', 'effective_date' => '2026-12-01']);

        $this->assertEquals(['Tuesday'], $this->weeklyOffService->getWeeklyOffDaysForEmployee($empBranch->fresh(), '2026-12-08'));
        $this->assertEquals(['Wednesday'], $this->weeklyOffService->getWeeklyOffDaysForEmployee($empGlobal->fresh(), '2026-12-09'));

        // Clear custom staff overrides back to default without requiring weekly_off_days or effective_date
        $this->actingAs($admin)
            ->post(route('employees.bulk-weekly-off'), [
                'employee_ids' => [$empBranch->id, $empGlobal->id],
                'mode' => 'clear_to_default',
            ])
            ->assertSessionHasNoErrors()
            ->assertSessionHas('success');

        $this->assertEquals(0, EmployeeWeeklyOff::whereIn('employee_id', [$empBranch->id, $empGlobal->id])->count());
        $this->assertEquals(['Friday'], $this->weeklyOffService->getWeeklyOffDaysForEmployee($empBranch->fresh(), '2026-12-11'));
        $this->assertEqualsCanonicalizing(['Saturday', 'Sunday'], $this->weeklyOffService->getWeeklyOffDaysForEmployee($empGlobal->fresh(), '2026-12-12'));
    }

    public function test_settings_controller_updates_and_clears_weekend_days_setting(): void
    {
        $adminRole = Role::firstOrCreate(['slug' => 'admin'], ['name' => 'Admin', 'is_active' => true]);
        $admin = User::create([
            'name' => 'Settings Admin',
            'email' => 'settings.wo@example.test',
            'password' => bcrypt('password'),
            'role' => 'admin',
        ]);
        $admin->roles()->sync([$adminRole->id]);

        $branch = Company::create(['name' => 'Settings Branch', 'weekly_off_days' => []]);
        $emp = Employee::create(['name' => 'Settings Emp', 'gender' => 'Male', 'company_id' => $branch->id, 'employee_code' => 'SET-1']);

        // Set global weekend_days via Attendance Settings endpoint
        $this->actingAs($admin)
            ->post(route('settings.attendance.update'), [
                'weekend_days' => ['Friday', 'Saturday'],
                'clock_in_grace_period' => 15,
            ])
            ->assertSessionHasNoErrors()
            ->assertSessionHas('success');

        $this->assertEqualsCanonicalizing(['Friday', 'Saturday'], $this->weeklyOffService->getWeeklyOffDaysForEmployee($emp, '2026-12-11'));

        // Explicitly clear weekend_days to empty array
        $this->actingAs($admin)
            ->post(route('settings.attendance.update'), [
                'weekend_days' => [],
                'clock_in_grace_period' => 15,
            ])
            ->assertSessionHasNoErrors()
            ->assertSessionHas('success');

        $this->assertEquals([], $this->weeklyOffService->getWeeklyOffDaysForEmployee($emp, '2026-12-11'));
    }
}
