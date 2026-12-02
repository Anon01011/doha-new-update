<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\Employee;
use App\Models\User;
use App\Models\Role;
use App\Models\EmployeeAttendance;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ReportControllerTest extends TestCase
{
    use RefreshDatabase;

    protected User $adminUser;
    protected Company $branch;
    protected Employee $employee;

    protected function setUp(): void
    {
        parent::setUp();

        $this->branch = Company::create(['name' => 'Test Branch']);

        // Create Admin role
        $adminRole = Role::firstOrCreate(['slug' => 'admin'], [
            'name' => 'Admin',
        ]);

        $this->adminUser = User::create([
            'name' => 'Admin User',
            'email' => 'admin@earthdoha.com',
            'password' => bcrypt('password'),
            'role' => 'admin',
        ]);
        $this->adminUser->roles()->sync([$adminRole->id]);

        $this->employee = Employee::create([
            'name' => 'Test Employee',
            'gender' => 'Male',
            'employee_code' => 'EMP001',
            'company_id' => $this->branch->id,
            'basic_salary' => 1000,
        ]);

        // Create some attendance records
        EmployeeAttendance::create([
            'employee_id' => $this->employee->id,
            'company_id' => $this->branch->id,
            'date' => '2026-07-01',
            'from_time' => '09:00',
            'to_time' => '17:00',
            'hours_worked' => 8.0,
            'normal_hours' => 8.0,
            'ot' => 0.0,
            'attendance' => 'Present',
        ]);

        EmployeeAttendance::create([
            'employee_id' => $this->employee->id,
            'company_id' => $this->branch->id,
            'date' => '2026-07-02',
            'from_time' => '09:00',
            'to_time' => '19:00',
            'hours_worked' => 10.0,
            'normal_hours' => 8.0,
            'ot' => 2.0,
            'ot_amt' => 3.0,
            'attendance' => 'Present',
        ]);
    }

    public function test_admin_can_access_reports_index_and_attendance_report()
    {
        $response = $this->actingAs($this->adminUser)
            ->get(route('reports.index'));
        $response->assertStatus(200);

        $response = $this->actingAs($this->adminUser)
            ->get(route('reports.attendance'));
        $response->assertStatus(200);
        $response->assertInertia(fn (\Inertia\Testing\AssertableInertia $page) => $page
            ->component('Reports/Attendance')
            ->has('employees', 1)
            ->where('employees.0.name', 'Test Employee')
        );
    }

    public function test_admin_sees_all_employees_across_all_branches_in_attendance_report(): void
    {
        $branch2 = Company::create(['name' => 'Second Branch']);
        $emp2 = Employee::create([
            'name' => 'Second Employee',
            'gender' => 'Female',
            'employee_code' => 'EMP002',
            'company_id' => $branch2->id,
            'basic_salary' => 1200,
        ]);

        // No branch selected ("All Branches") still populates all employee names
        $response = $this->actingAs($this->adminUser)
            ->get(route('reports.attendance'));
        $response->assertStatus(200);
        $response->assertInertia(fn (\Inertia\Testing\AssertableInertia $page) => $page
            ->component('Reports/Attendance')
            ->has('employees', 2)
        );

        // Selecting all branches also returns all employee names
        $allSelected = $this->actingAs($this->adminUser)
            ->get(route('reports.attendance', [
                'company_id' => [$this->branch->id, $branch2->id],
            ]));
        $allSelected->assertStatus(200);
        $allSelected->assertInertia(fn (\Inertia\Testing\AssertableInertia $page) => $page
            ->component('Reports/Attendance')
            ->has('employees', 2)
        );
    }

    public function test_admin_can_export_pdf_reports_by_type()
    {
        $this->travelTo(now()->startOfSecond());

        // Detail report PDF
        $response = $this->actingAs($this->adminUser)
            ->get(route('reports.attendance.export.pdf', [
                'start_date' => '2026-07-01',
                'end_date' => '2026-07-31',
                'report_type' => 'detail'
            ]));
        $response->assertStatus(200);
        $this->assertStringContainsString('detail_report_' . now()->format('YmdHis') . '.pdf', (string) $response->headers->get('Content-Disposition'));

        // Summary report PDF
        $response = $this->actingAs($this->adminUser)
            ->get(route('reports.attendance.export.pdf', [
                'start_date' => '2026-07-01',
                'end_date' => '2026-07-31',
                'report_type' => 'summary'
            ]));
        $response->assertStatus(200);
        $this->assertStringContainsString('summary_report_' . now()->format('YmdHis') . '.pdf', (string) $response->headers->get('Content-Disposition'));

        // Overtime report PDF
        $response = $this->actingAs($this->adminUser)
            ->get(route('reports.attendance.export.pdf', [
                'start_date' => '2026-07-01',
                'end_date' => '2026-07-31',
                'report_type' => 'overtime'
            ]));
        $response->assertStatus(200);
        $this->assertStringContainsString('overtime_report_' . now()->format('YmdHis') . '.pdf', (string) $response->headers->get('Content-Disposition'));
    }

    public function test_admin_can_export_excel_reports_by_type()
    {
        $this->travelTo(now()->startOfSecond());

        // Detail report Excel
        $response = $this->actingAs($this->adminUser)
            ->get(route('reports.attendance.export.excel', [
                'start_date' => '2026-07-01',
                'end_date' => '2026-07-31',
                'report_type' => 'detail'
            ]));
        $response->assertStatus(200);
        $response->assertHeader('Content-Disposition', 'attachment; filename="detail_report_' . now()->format('YmdHis') . '.xlsx"');

        // Summary report Excel
        $response = $this->actingAs($this->adminUser)
            ->get(route('reports.attendance.export.excel', [
                'start_date' => '2026-07-01',
                'end_date' => '2026-07-31',
                'report_type' => 'summary'
            ]));
        $response->assertStatus(200);
        $response->assertHeader('Content-Disposition', 'attachment; filename="summary_report_' . now()->format('YmdHis') . '.xlsx"');

        // Overtime report Excel
        $response = $this->actingAs($this->adminUser)
            ->get(route('reports.attendance.export.excel', [
                'start_date' => '2026-07-01',
                'end_date' => '2026-07-31',
                'report_type' => 'overtime'
            ]));
        $response->assertStatus(200);
        $response->assertHeader('Content-Disposition', 'attachment; filename="overtime_report_' . now()->format('YmdHis') . '.xlsx"');
    }

    public function test_attendance_exports_handle_malformed_times_and_empty_dates_without_errors(): void
    {
        EmployeeAttendance::create([
            'employee_id' => $this->employee->id,
            'company_id' => $this->branch->id,
            'date' => now()->toDateString(),
            'from_time' => '--',
            'to_time' => 'N/A',
            'hours_worked' => 0,
            'attendance' => 'Absent',
        ]);

        foreach (['detail', 'summary', 'overtime'] as $type) {
            $pdf = $this->actingAs($this->adminUser)
                ->get(route('reports.attendance.export.pdf', ['report_type' => $type]));
            $pdf->assertStatus(200);

            $excel = $this->actingAs($this->adminUser)
                ->get(route('reports.attendance.export.excel', ['report_type' => $type]));
            $excel->assertStatus(200);
        }
    }
}
