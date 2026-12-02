<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\Employee;
use App\Models\Permission;
use App\Models\Role;
use App\Models\Setting;
use App\Models\ShiftRoster;
use App\Models\User;
use App\Services\ShiftTimingService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class BranchShiftTimingTest extends TestCase
{
    use RefreshDatabase;

    protected User $adminUser;
    protected Company $branchA;
    protected Company $branchB;
    protected Employee $empA;

    protected function setUp(): void
    {
        parent::setUp();

        $adminRole = Role::firstOrCreate(['slug' => 'admin'], ['name' => 'Admin', 'is_active' => true]);

        $this->branchA = Company::create(['name' => 'Branch Alpha']);
        $this->branchB = Company::create(['name' => 'Branch Beta']);

        $this->adminUser = User::create([
            'name' => 'Admin User',
            'email' => 'admin_shift@example.com',
            'password' => bcrypt('password'),
            'role' => 'admin',
        ]);
        $this->adminUser->roles()->sync([$adminRole->id]);

        $this->empA = Employee::create([
            'name' => 'Alpha Staff',
            'gender' => 'Male',
            'employee_code' => 'EMP-SH-1',
            'company_id' => $this->branchA->id,
            'basic_salary' => 1500,
        ]);
    }

    public function test_creating_branch_with_custom_shift_timings_persists_branch_overrides(): void
    {
        $response = $this->actingAs($this->adminUser)->post(route('companies.store'), [
            'name' => 'Branch Custom Shifts',
            'use_custom_shifts' => true,
            'shift_morning_start' => '07:00',
            'shift_morning_end' => '15:30',
            'shift_evening_start' => '15:30',
            'shift_evening_end' => '23:30',
            'shift_night_start' => '23:30',
            'shift_night_end' => '07:00',
            'shift_full_day_start' => '09:00',
            'shift_full_day_end' => '18:00',
            'shift_half_day_start' => '09:00',
            'shift_half_day_end' => '13:00',
        ]);

        $branch = Company::where('name', 'Branch Custom Shifts')->firstOrFail();
        $response->assertRedirect(route('companies.show', $branch));

        $this->assertTrue(ShiftTimingService::branchHasCustomShifts($branch->id));
        $templates = ShiftTimingService::getTemplates($branch->id);
        $this->assertSame('7:00 AM - 3:30 PM', $templates['morning']['time']);
        $this->assertSame('branch', $templates['morning']['source']);

        // Global timings remain unaffected
        $globalTemplates = ShiftTimingService::getTemplates(null);
        $this->assertSame('6:00 AM - 2:00 PM', $globalTemplates['morning']['time']);
        $this->assertSame('global', $globalTemplates['morning']['source']);
    }

    public function test_branch_without_custom_shifts_inherits_global_attendance_settings_and_can_reset(): void
    {
        // Update Global shift timings
        $this->actingAs($this->adminUser)->post(route('settings.attendance.update'), [
            'shift_morning_start' => '05:30',
            'shift_morning_end' => '13:30',
        ])->assertSessionHasNoErrors();

        $this->assertFalse(ShiftTimingService::branchHasCustomShifts($this->branchA->id));
        $inherited = ShiftTimingService::getTemplates($this->branchA->id);
        $this->assertSame('5:30 AM - 1:30 PM', $inherited['morning']['time']);
        $this->assertSame('global', $inherited['morning']['source']);

        // Apply custom timings on branchA via edit/update
        $this->actingAs($this->adminUser)->put(route('companies.update', $this->branchA), [
            'name' => $this->branchA->name,
            'use_custom_shifts' => true,
            'shift_morning_start' => '08:00',
            'shift_morning_end' => '16:00',
        ])->assertRedirect(route('companies.index'));

        $this->assertTrue(ShiftTimingService::branchHasCustomShifts($this->branchA->id));
        $this->assertSame('8:00 AM - 4:00 PM', ShiftTimingService::getTemplates($this->branchA->id)['morning']['time']);

        // Reset branchA back to Global defaults via company edit
        $this->actingAs($this->adminUser)->put(route('companies.update', $this->branchA), [
            'name' => $this->branchA->name,
            'use_custom_shifts' => false,
        ])->assertRedirect(route('companies.index'));

        $this->assertFalse(ShiftTimingService::branchHasCustomShifts($this->branchA->id));
        $this->assertSame('5:30 AM - 1:30 PM', ShiftTimingService::getTemplates($this->branchA->id)['morning']['time']);
    }

    public function test_shift_roster_create_and_index_expose_both_branch_and_global_templates(): void
    {
        Setting::set('shift_morning_start', '06:30', 'attendance', 'string', null);
        Setting::set('shift_morning_end', '14:30', 'attendance', 'string', null);

        Setting::set('shift_morning_start', '08:30', 'attendance', 'string', $this->branchA->id);
        Setting::set('shift_morning_end', '16:30', 'attendance', 'string', $this->branchA->id);

        $createRes = $this->actingAs($this->adminUser)->getJson(route('shift-rosters.create', [
            'company' => $this->branchA->id,
        ]));

        $createRes->assertStatus(200);
        $createRes->assertJsonPath('branchHasCustomShifts', true);
        $createRes->assertJsonPath('shiftTemplates.morning.time', '8:30 AM - 4:30 PM');
        $createRes->assertJsonPath('globalShiftTemplates.morning.time', '6:30 AM - 2:30 PM');

        $indexRes = $this->actingAs($this->adminUser)->getJson(route('shift-rosters.index', [
            'company_id' => $this->branchA->id,
        ]));

        $indexRes->assertStatus(200);
        $indexRes->assertJsonPath('branchHasCustomShifts', true);
        $indexRes->assertJsonPath('shiftTemplates.morning.time', '8:30 AM - 4:30 PM');
        $indexRes->assertJsonPath('globalShiftTemplates.morning.time', '6:30 AM - 2:30 PM');
    }

    public function test_hr_cannot_modify_another_branch_or_global_attendance_settings(): void
    {
        $hrRole = Role::firstOrCreate(['slug' => 'hr'], ['name' => 'HR', 'is_active' => true]);
        $perm = Permission::firstOrCreate(
            ['slug' => 'manage-settings'],
            ['name' => 'Manage Settings', 'module' => 'settings', 'is_active' => true]
        );
        $hrRole->permissions()->syncWithoutDetaching([$perm->id]);

        $hrEmp = Employee::create([
            'name' => 'HR Alpha',
            'gender' => 'Female',
            'employee_code' => 'EMP-HR-1',
            'company_id' => $this->branchA->id,
            'basic_salary' => 2000,
        ]);

        $hrUser = User::create([
            'name' => 'HR User',
            'email' => 'hr_shift@example.com',
            'password' => bcrypt('password'),
            'role' => 'hr',
            'company_id' => $this->branchA->id,
            'employee_id' => $hrEmp->id,
        ]);
        $hrUser->roles()->sync([$hrRole->id]);

        // Cross-branch update blocked with 403
        $this->actingAs($hrUser)->post(route('settings.attendance.update'), [
            'company_id' => $this->branchB->id,
            'shift_morning_start' => '09:00',
            'shift_morning_end' => '17:00',
        ])->assertStatus(403);

        // Own branch update succeeds
        $this->actingAs($hrUser)->post(route('settings.attendance.update'), [
            'company_id' => $this->branchA->id,
            'use_custom_shifts' => true,
            'shift_morning_start' => '09:00',
            'shift_morning_end' => '17:00',
        ])->assertSessionHasNoErrors();

        $this->assertSame('9:00 AM - 5:00 PM', ShiftTimingService::getTemplates($this->branchA->id)['morning']['time']);
    }

    public function test_clock_picker_formatted_shift_time_parses_accurately_on_shift_roster_model(): void
    {
        $weekStart = Carbon::now()->startOfWeek(Carbon::MONDAY)->toDateString();

        $roster = ShiftRoster::create([
            'employee_id' => $this->empA->id,
            'company_id' => $this->branchA->id,
            'week_start' => $weekStart,
            'day' => 'Monday',
            'shift_time' => '9:15 AM - 6:45 PM',
            'shift_type' => 'Full Day',
            'status' => 'approved',
        ]);

        $this->assertNotNull($roster->shift_start_time);
        $this->assertNotNull($roster->shift_end_time);
        $this->assertSame('09:15', $roster->shift_start_time->format('H:i'));
        $this->assertSame('18:45', $roster->shift_end_time->format('H:i'));
    }
}
