<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\Employee;
use App\Models\Role;
use App\Models\ShiftRoster;
use App\Models\User;
use App\Services\ShiftRosterExportService;
use App\Services\ShiftRosterNotificationService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ShiftRosterExportTest extends TestCase
{
    use RefreshDatabase;

    protected User $admin;
    protected Company $company;
    protected Employee $employee;

    protected function setUp(): void
    {
        parent::setUp();

        $adminRole = Role::firstOrCreate(
            ['slug' => 'admin'],
            ['name' => 'Admin', 'is_active' => true, 'is_default' => true]
        );

        $this->company = Company::create(['name' => 'Doha HQ']);

        $this->admin = User::create([
            'name' => 'Admin',
            'email' => 'admin_export@example.com',
            'password' => bcrypt('password'),
            'role' => 'admin',
        ]);
        $this->admin->roles()->sync([$adminRole->id]);

        $this->employee = Employee::create([
            'name' => 'John Doe',
            'gender' => 'Male',
            'employee_code' => 'EMP-TEST-99',
            'company_id' => $this->company->id,
            'basic_salary' => 2000,
        ]);
    }

    public function test_day_offset_calculation()
    {
        $this->assertSame(0, ShiftRosterNotificationService::getDayOffset('Monday'));
        $this->assertSame(2, ShiftRosterNotificationService::getDayOffset('Wednesday'));
        $this->assertSame(6, ShiftRosterNotificationService::getDayOffset('Sunday'));
        $this->assertSame(0, ShiftRosterNotificationService::getDayOffset('InvalidDay'));
    }

    public function test_export_week_endpoint_streams_excel_download()
    {
        $weekStart = Carbon::now()->startOfWeek(Carbon::MONDAY)->format('Y-m-d');

        ShiftRoster::create([
            'company_id' => $this->company->id,
            'employee_id' => $this->employee->id,
            'week_start' => $weekStart,
            'day' => 'Monday',
            'shift_time' => '08:00 - 16:00',
            'shift_type' => 'Morning',
            'status' => 'approved',
        ]);

        $response = $this->actingAs($this->admin)->get(route('shift-rosters.exportWeek', [
            'week_start' => $weekStart,
            'company_id' => $this->company->id,
        ]));

        $response->assertStatus(200);
        $this->assertTrue(str_contains(
            $response->headers->get('content-type', ''),
            'spreadsheetml.sheet'
        ));
    }

    public function test_dispatch_notifications_returns_gracefully_when_no_channels_enabled()
    {
        $weekStart = Carbon::now()->startOfWeek(Carbon::MONDAY)->format('Y-m-d');

        \App\Models\Setting::set('roster_send_email', '0', $this->company->id);
        \App\Models\Setting::set('roster_send_whatsapp', '0', $this->company->id);
        \App\Models\Setting::set('roster_send_sms', '0', $this->company->id);

        $result = ShiftRosterNotificationService::dispatchRosterNotifications($this->company, $weekStart);

        $this->assertFalse($result['dispatched']);
        $this->assertSame(0, $result['recipients_count']);
    }

    public function test_export_week_reflects_updated_weekly_off_days_and_normalizes_non_monday_week_start()
    {
        $monday = Carbon::now()->startOfWeek(Carbon::MONDAY);
        $weekStart = $monday->format('Y-m-d');
        $midWeekDate = $monday->copy()->addDays(2)->format('Y-m-d'); // Wednesday

        // Initially Sunday was Weekly Off and Tuesday had an assigned shift
        ShiftRoster::create([
            'company_id' => $this->company->id,
            'employee_id' => $this->employee->id,
            'week_start' => $weekStart,
            'day' => 'Monday',
            'shift_time' => '09:00 AM - 06:00 PM',
            'shift_type' => 'Morning',
            'status' => 'approved',
        ]);
        ShiftRoster::create([
            'company_id' => $this->company->id,
            'employee_id' => $this->employee->id,
            'week_start' => $weekStart,
            'day' => 'Tuesday',
            'shift_time' => '09:00 AM - 06:00 PM',
            'shift_type' => 'Morning',
            'status' => 'approved',
        ]);
        ShiftRoster::create([
            'company_id' => $this->company->id,
            'employee_id' => $this->employee->id,
            'week_start' => $weekStart,
            'day' => 'Sunday',
            'shift_time' => 'Weekly Off',
            'shift_type' => 'Weekly Off',
            'notes' => 'Auto: Weekly Off Day',
            'status' => 'approved',
        ]);

        // Now edit weekly off to Tuesday effective this Monday
        \App\Models\EmployeeWeeklyOff::create([
            'employee_id' => $this->employee->id,
            'weekly_off_day' => 'Tuesday',
            'effective_date' => $weekStart,
        ]);

        // Export passing a mid-week date (Wednesday) to test Monday normalization too
        $response = $this->actingAs($this->admin)->get(route('shift-rosters.exportWeek', [
            'week_start' => $midWeekDate,
            'company_id' => $this->company->id,
        ]));

        $response->assertStatus(200);
        $file = $response->getFile();
        $spreadsheet = \PhpOffice\PhpSpreadsheet\IOFactory::load($file->getPathname());
        $sheet = $spreadsheet->getActiveSheet();

        // Columns: D = Mon, E = Tue, ..., J = Sun (data starts at row 5)
        $this->assertStringContainsString('09:00 AM - 06:00 PM', (string) $sheet->getCell('D5')->getValue());
        $this->assertSame('Weekly Off', (string) $sheet->getCell('E5')->getValue());
        $this->assertSame('-', (string) $sheet->getCell('J5')->getValue());
    }

    public function test_export_week_allows_hr_role_for_assigned_branch_and_denies_other_branch()
    {
        $otherCompany = Company::create(['name' => 'Al Khor Branch']);
        $hrRole = Role::firstOrCreate(
            ['slug' => 'hr'],
            ['name' => 'HR Manager', 'is_active' => true, 'is_default' => true]
        );

        $hrUser = User::create([
            'name' => 'Branch HR',
            'email' => 'branch_hr_export@example.com',
            'password' => bcrypt('password'),
            'role' => 'hr',
            'company_id' => $this->company->id,
        ]);
        $hrUser->roles()->sync([$hrRole->id]);
        $hrUser->companies()->sync([$this->company->id]);

        $weekStart = Carbon::now()->startOfWeek(Carbon::MONDAY)->format('Y-m-d');

        $okResponse = $this->actingAs($hrUser)->get(route('shift-rosters.exportWeek', [
            'week_start' => $weekStart,
            'company_id' => $this->company->id,
        ]));
        $okResponse->assertStatus(200);

        $forbiddenResponse = $this->actingAs($hrUser)->get(route('shift-rosters.exportWeek', [
            'week_start' => $weekStart,
            'company_id' => $otherCompany->id,
        ]));
        $forbiddenResponse->assertStatus(403);
    }
}
