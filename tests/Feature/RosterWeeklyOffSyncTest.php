<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\Employee;
use App\Models\EmployeeWeeklyOff;
use App\Models\Permission;
use App\Models\Role;
use App\Models\Setting;
use App\Models\ShiftRoster;
use App\Models\User;
use App\Services\PayrollService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\TestCase;

class RosterWeeklyOffSyncTest extends TestCase
{
    use RefreshDatabase;

    protected Company $companyA;
    protected Company $companyB;
    protected User $admin;
    protected Employee $employeeA;
    protected Employee $employeeB;

    protected function setUp(): void
    {
        parent::setUp();

        $adminRole = Role::firstOrCreate(
            ['slug' => 'admin'],
            ['name' => 'Admin', 'is_active' => true, 'is_default' => true]
        );
        Role::firstOrCreate(
            ['slug' => 'manager'],
            ['name' => 'Manager', 'is_active' => true, 'is_default' => true]
        );

        $this->companyA = Company::create([
            'name' => 'Roster Sync Branch A',
            'weekly_off_days' => ['Friday'],
        ]);
        $this->companyB = Company::create([
            'name' => 'Roster Sync Branch B',
            'weekly_off_days' => ['Friday'],
        ]);

        $this->admin = User::create([
            'name' => 'Admin Sync',
            'email' => 'admin_sync@example.com',
            'password' => bcrypt('password'),
            'role' => 'admin',
            'company_id' => $this->companyA->id,
        ]);
        $this->admin->roles()->sync([$adminRole->id]);

        $this->employeeA = Employee::create([
            'name' => 'Alice Worker',
            'gender' => 'Female',
            'employee_code' => 'EMP-SYNC-A1',
            'company_id' => $this->companyA->id,
            'basic_salary' => 3000,
            'is_active' => true,
        ]);

        $this->employeeB = Employee::create([
            'name' => 'Bob Foreign',
            'gender' => 'Male',
            'employee_code' => 'EMP-SYNC-B1',
            'company_id' => $this->companyB->id,
            'basic_salary' => 3000,
            'is_active' => true,
        ]);

        Setting::set('standard_working_hours', '8', $this->companyA->id);
    }

    public function test_permanent_weekly_off_update_during_roster_create_syncs_export_attendance_report_and_payroll(): void
    {
        $weekStart = Carbon::create(2026, 12, 7)->startOfWeek(Carbon::MONDAY); // Mon 2026-12-07 .. Sun 2026-12-13
        $weekStartStr = $weekStart->toDateString();
        $wednesdayStr = $weekStart->copy()->addDays(2)->toDateString(); // 2026-12-09 (new weekly off)
        $fridayStr = $weekStart->copy()->addDays(4)->toDateString();    // 2026-12-11 (formerly Friday off)

        $response = $this->actingAs($this->admin)->post(route('shift-rosters.store'), [
            'company_id' => $this->companyA->id,
            'week_start' => $weekStartStr,
            'weekly_off_updates' => [[
                'employee_ids' => [$this->employeeA->id],
                'weekly_off_days' => ['Wednesday'],
                'effective_date' => $weekStartStr,
                'mode' => 'upsert_date',
            ]],
            'entries' => [
                [
                    'employee_id' => $this->employeeA->id,
                    'day' => 'Wednesday',
                    'week_start' => $weekStartStr,
                    'shift_time' => 'Weekly Off',
                    'shift_type' => 'Weekly Off',
                ],
                [
                    'employee_id' => $this->employeeA->id,
                    'day' => 'Friday',
                    'week_start' => $weekStartStr,
                    'shift_time' => '09:00 AM - 05:00 PM',
                    'shift_type' => 'Morning',
                ],
            ],
        ]);

        $response->assertRedirect();
        $response->assertSessionHasNoErrors();

        // 1. EmployeeWeeklyOff persisted
        $this->assertDatabaseHas('employee_weekly_offs', [
            'employee_id' => $this->employeeA->id,
            'weekly_off_day' => 'Wednesday',
            'effective_date' => $weekStartStr,
        ]);

        // 2. Roster Export (.xlsx) shows Wednesday = Weekly Off, Friday = 09:00 AM - 05:00 PM
        $rosterExport = $this->actingAs($this->admin)->get(route('shift-rosters.exportWeek', [
            'company_id' => $this->companyA->id,
            'week_start' => $weekStartStr,
        ]));
        $rosterExport->assertOk();
        $rosterFile = $rosterExport->getFile()->getPathname();
        $rosterSheet = IOFactory::load($rosterFile)->getActiveSheet();
        $this->assertSame('Weekly Off', (string) $rosterSheet->getCell('F5')->getValue()); // Wednesday (col F)
        $this->assertStringContainsString('09:00 AM - 05:00 PM', (string) $rosterSheet->getCell('H5')->getValue()); // Friday (col H)

        // 3. Attendance CSV Export (employee-attendances.template?export_data=1) shows 00:00 absent duration on Wednesday, 08:00 on Friday
        $attExport = $this->actingAs($this->admin)->get(route('employee-attendances.template', [
            'company_id' => $this->companyA->id,
            'week_start' => $weekStartStr,
            'export_data' => '1',
        ]));
        $attExport->assertOk();
        $csvContent = $attExport->streamedContent();
        $rows = array_map('str_getcsv', array_filter(explode("\n", trim($csvContent))));
        $byDate = [];
        foreach (array_slice($rows, 1) as $cols) {
            if (count($cols) >= 7) {
                $byDate[$cols[2]] = $cols;
            }
        }
        $this->assertSame('00:00', $byDate[$wednesdayStr][6]);
        $this->assertSame('08:00', $byDate[$fridayStr][6]);

        // 4. Attendance Report Excel Export (Sheet 3 Status Matrix: Wed = WO, Fri = AB)
        $reportExport = $this->actingAs($this->admin)->get(route('reports.attendance.export.excel', [
            'start_date' => $weekStartStr,
            'end_date' => $weekStart->copy()->addDays(6)->toDateString(),
            'company_id' => $this->companyA->id,
            'employee_id' => $this->employeeA->id,
        ]));
        $reportExport->assertOk();
        $reportTmp = tempnam(sys_get_temp_dir(), 'attrep_');
        file_put_contents($reportTmp, $reportExport->streamedContent());
        $reportBook = IOFactory::load($reportTmp);
        $statusSheet = $reportBook->getSheetByName('Daily Status Matrix');
        @unlink($reportTmp);
        $this->assertNotNull($statusSheet);
        // Columns E..K = Mon..Sun -> Wed is G, Fri is I
        $this->assertSame('WO', (string) $statusSheet->getCell('G2')->getValue());
        $this->assertSame('AB', (string) $statusSheet->getCell('I2')->getValue());

        // 5. PayrollService sees Wednesday (Dec 9) as weekly off (while earlier Fri Dec 4 was still branch Friday off, and Dec 11 is NOT off!)
        $payroll = app(PayrollService::class)->calculatePayroll($this->employeeA->id, 12, 2026);
        // Dec 2026 before Dec 7 has Dec 4 (Fri) = 1; from Dec 7 onward has Dec 9, Dec 16, Dec 23, Dec 30 (Weds) = 4 -> total 5
        $this->assertSame(5, (int) $payroll['weekly_off_days']);
    }

    public function test_roster_only_weekly_off_override_leaves_master_schedule_intact_but_updates_exports_reports_and_payroll(): void
    {
        $weekStart = Carbon::create(2026, 12, 7)->startOfWeek(Carbon::MONDAY);
        $weekStartStr = $weekStart->toDateString();
        $tuesdayStr = $weekStart->copy()->addDays(1)->toDateString(); // 2026-12-08 (swapped OFF for this week only)
        $fridayStr = $weekStart->copy()->addDays(4)->toDateString();  // 2026-12-11 (swapped WORKING for this week only)

        $response = $this->actingAs($this->admin)->post(route('shift-rosters.store'), [
            'company_id' => $this->companyA->id,
            'week_start' => $weekStartStr,
            'entries' => [
                [
                    'employee_id' => $this->employeeA->id,
                    'day' => 'Tuesday',
                    'week_start' => $weekStartStr,
                    'shift_time' => 'Weekly Off',
                    'shift_type' => 'Weekly Off',
                    'is_weekly_off_override' => true,
                ],
                [
                    'employee_id' => $this->employeeA->id,
                    'day' => 'Friday',
                    'week_start' => $weekStartStr,
                    'shift_time' => '10:00 AM - 06:00 PM',
                    'shift_type' => 'Morning',
                    'is_working_override' => true,
                ],
            ],
        ]);

        $response->assertRedirect();
        $response->assertSessionHasNoErrors();

        // Master EmployeeWeeklyOff stays untouched (still branch Friday default)
        $this->assertSame(0, EmployeeWeeklyOff::where('employee_id', $this->employeeA->id)->count());

        // Roster rows store override markers cleanly
        $this->assertDatabaseHas('shift_rosters', [
            'employee_id' => $this->employeeA->id,
            'week_start' => $weekStartStr,
            'day' => 'Tuesday',
            'shift_time' => 'Weekly Off',
            'notes' => ShiftRoster::NOTES_ROSTER_WEEKLY_OFF_OVERRIDE,
        ]);
        $this->assertDatabaseHas('shift_rosters', [
            'employee_id' => $this->employeeA->id,
            'week_start' => $weekStartStr,
            'day' => 'Friday',
            'shift_time' => '10:00 AM - 06:00 PM',
            'notes' => ShiftRoster::NOTES_ROSTER_WORKING_OVERRIDE,
        ]);

        // Roster Export reflects the swap: Tuesday (E) = Weekly Off, Friday (H) = 10:00 AM - 06:00 PM
        $rosterExport = $this->actingAs($this->admin)->get(route('shift-rosters.exportWeek', [
            'company_id' => $this->companyA->id,
            'week_start' => $weekStartStr,
        ]));
        $rosterSheet = IOFactory::load($rosterExport->getFile()->getPathname())->getActiveSheet();
        $this->assertSame('Weekly Off', (string) $rosterSheet->getCell('E5')->getValue());
        $this->assertStringContainsString('10:00 AM - 06:00 PM', (string) $rosterSheet->getCell('H5')->getValue());

        // Attendance CSV Export reflects Tuesday = 00:00 absent duration, Friday = 08:00 expected
        $attExport = $this->actingAs($this->admin)->get(route('employee-attendances.template', [
            'company_id' => $this->companyA->id,
            'week_start' => $weekStartStr,
            'export_data' => '1',
        ]));
        $rows = array_map('str_getcsv', array_filter(explode("\n", trim($attExport->streamedContent()))));
        $byDate = [];
        foreach (array_slice($rows, 1) as $cols) {
            if (count($cols) >= 7) {
                $byDate[$cols[2]] = $cols;
            }
        }
        $this->assertSame('00:00', $byDate[$tuesdayStr][6]);
        $this->assertSame('08:00', $byDate[$fridayStr][6]);

        // Report Excel reflects Tuesday = WO, Friday = AB
        $reportExport = $this->actingAs($this->admin)->get(route('reports.attendance.export.excel', [
            'start_date' => $weekStartStr,
            'end_date' => $weekStart->copy()->addDays(6)->toDateString(),
            'company_id' => $this->companyA->id,
            'employee_id' => $this->employeeA->id,
        ]));
        $reportTmp = tempnam(sys_get_temp_dir(), 'attrep_');
        file_put_contents($reportTmp, $reportExport->streamedContent());
        $statusSheet = IOFactory::load($reportTmp)->getSheetByName('Daily Status Matrix');
        @unlink($reportTmp);
        $this->assertSame('WO', (string) $statusSheet->getCell('F2')->getValue()); // Tuesday
        $this->assertSame('AB', (string) $statusSheet->getCell('I2')->getValue()); // Friday

        // Next week (Dec 14) reverts cleanly back to Branch Friday off
        $nextWeekStr = $weekStart->copy()->addWeek()->toDateString();
        $nextExport = $this->actingAs($this->admin)->get(route('shift-rosters.exportWeek', [
            'company_id' => $this->companyA->id,
            'week_start' => $nextWeekStr,
        ]));
        $nextSheet = IOFactory::load($nextExport->getFile()->getPathname())->getActiveSheet();
        $this->assertSame('-', (string) $nextSheet->getCell('E5')->getValue());
        $this->assertSame('Weekly Off', (string) $nextSheet->getCell('H5')->getValue());

        // Payroll for Dec 2026: 4 Fridays (4, 18, 25 + swapped Dec 8 instead of Dec 11) = still 4 weekly off days
        $payroll = app(PayrollService::class)->calculatePayroll($this->employeeA->id, 12, 2026);
        $this->assertSame(4, (int) $payroll['weekly_off_days']);
    }

    public function test_unauthorized_user_or_cross_branch_weekly_off_update_via_roster_is_rejected(): void
    {
        $createPerm = Permission::firstOrCreate(
            ['slug' => 'create-shift-rosters'],
            ['name' => 'Create Shift Rosters', 'module' => 'rosters', 'description' => 'Create rosters']
        );
        $managerRole = Role::where('slug', 'manager')->firstOrFail();

        $restrictedUser = User::create([
            'name' => 'Roster Clerk',
            'email' => 'clerk_sync@example.com',
            'password' => bcrypt('password'),
            'role' => 'manager',
            'company_id' => $this->companyA->id,
        ]);
        $restrictedUser->roles()->sync([$managerRole->id]);
        $restrictedUser->permissions()->sync([$createPerm->id]);

        $weekStartStr = Carbon::create(2026, 12, 7)->startOfWeek(Carbon::MONDAY)->toDateString();

        // User can create rosters, but does NOT have manage-bulk-weekly-off / edit-employees
        $resForbiddenPerm = $this->actingAs($restrictedUser)->post(route('shift-rosters.store'), [
            'company_id' => $this->companyA->id,
            'week_start' => $weekStartStr,
            'weekly_off_updates' => [[
                'employee_ids' => [$this->employeeA->id],
                'weekly_off_days' => ['Wednesday'],
                'effective_date' => $weekStartStr,
                'mode' => 'upsert_date',
            ]],
            'entries' => [[
                'employee_id' => $this->employeeA->id,
                'day' => 'Monday',
                'week_start' => $weekStartStr,
                'shift_time' => '09:00 AM - 05:00 PM',
            ]],
        ]);
        $resForbiddenPerm->assertForbidden();

        // Admin cannot slip a foreign-branch employee into companyA's weekly_off_updates payload cleanly or wait: companyA vs employeeB check runs for ALL users
        $resForeignEmp = $this->actingAs($this->admin)->post(route('shift-rosters.store'), [
            'company_id' => $this->companyA->id,
            'week_start' => $weekStartStr,
            'weekly_off_updates' => [[
                'employee_ids' => [$this->employeeB->id],
                'weekly_off_days' => ['Wednesday'],
                'effective_date' => $weekStartStr,
                'mode' => 'upsert_date',
            ]],
            'entries' => [[
                'employee_id' => $this->employeeA->id,
                'day' => 'Monday',
                'week_start' => $weekStartStr,
                'shift_time' => '09:00 AM - 05:00 PM',
            ]],
        ]);
        $resForeignEmp->assertForbidden();
    }
}
