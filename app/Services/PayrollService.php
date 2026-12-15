<?php

namespace App\Services;

use App\Models\Employee;
use App\Models\EmployeeAttendance;
use App\Models\Holiday;
use App\Models\Setting;
use Carbon\Carbon;

class PayrollService
{
    protected WeeklyOffService $weeklyOffService;

    public function __construct(WeeklyOffService $weeklyOffService)
    {
        $this->weeklyOffService = $weeklyOffService;
    }

    public function calculateMonthlyPayroll($employeeId, $month, $year): array
    {
        $employee = Employee::with(['salaryStructures.component', 'weeklyOffs', 'company', 'department'])
            ->findOrFail($employeeId);

        $companyId = $employee->company_id;
        $departmentId = $employee->department_id;

        $startDate = Carbon::createFromDate($year, $month, 1)->startOfMonth();
        $endDate = $startDate->copy()->endOfMonth();

        // 1. Basic Salary — guard against null/0
        $basicSalary = (float) ($employee->basic_salary ?? 0);

        // 2. Allowances & Deductions from Salary Structure
        $allowances = [];
        $deductions = [];

        foreach ($employee->salaryStructures as $structure) {
            $component = $structure->component;
            if (!$component) {
                continue;
            }

            $calculatedAmount = $structure->value_type === 'percentage'
                ? ($basicSalary * ($structure->amount / 100))
                : $structure->amount;

            if ($component->type === 'allowance') {
                $allowances[$component->name] = $calculatedAmount;
            } elseif ($component->type === 'deduction') {
                $deductions[$component->name] = $calculatedAmount;
            }
        }

        // Include Approved Expense Reimbursements marked for payroll (Step 31)
        if (class_exists(\App\Models\ExpenseClaim::class)) {
            $approvedExpensesTotal = (float) \App\Models\ExpenseClaim::where('employee_id', $employeeId)
                ->where('status', 'finance_approved')
                ->where('reimbursement_method', 'payroll')
                ->where('reimbursement_status', 'pending')
                ->where('expense_date', '<=', $endDate->toDateString())
                ->sum('amount');

            if ($approvedExpensesTotal > 0) {
                $allowances['Expense Reimbursements'] = ($allowances['Expense Reimbursements'] ?? 0) + $approvedExpensesTotal;
            }
        }

        // 3. Preload ShiftRoster date overrides & Count Weekly Off Days for this employee in this month
        $rosterDateMap = $this->weeklyOffService->buildRosterDateMap([$employee->id], $startDate, $endDate);
        $weeklyOffDaysCount = $this->weeklyOffService->countWeeklyOffDaysInRange(
            $employee, $startDate, $endDate, $rosterDateMap
        );

        // 4. Count Holidays for this company in this month
        // Holiday model uses start_date/end_date (may span multiple days)
        $holidayCount = 0;
        $holidayDates = [];
        if ($employee->company_id) {
            $holidays = Holiday::where('company_id', $employee->company_id)
                ->where('start_date', '<=', $endDate->toDateString())
                ->where('end_date', '>=', $startDate->toDateString())
                ->get();

            foreach ($holidays as $holiday) {
                $hStart = max(Carbon::parse($holiday->start_date)->toDateString(), $startDate->toDateString());
                $hEnd   = min(Carbon::parse($holiday->end_date)->toDateString(),   $endDate->toDateString());
                $holidayCount += Carbon::parse($hStart)->diffInDays(Carbon::parse($hEnd)) + 1;

                $hCurrent = Carbon::parse($hStart);
                $hEndCarbon = Carbon::parse($hEnd);
                while ($hCurrent->lte($hEndCarbon)) {
                    $holidayDates[$hCurrent->toDateString()] = true;
                    $hCurrent->addDay();
                }
            }
        }

        // 5. Attendance Based Calculations
        $attendances = EmployeeAttendance::with('shift')->where('employee_id', $employeeId)
            ->whereBetween('date', [$startDate->toDateString(), $endDate->toDateString()])
            ->get();

        $totalOtHours = 0;
        $overtimeAmount = 0;
        $totalAbsentDays = 0;
        $totalHoursWorked = 0.0;

        $shiftCounts = [
            'rostered' => ['Morning' => 0, 'Evening' => 0, 'Night' => 0, 'Day' => 0, 'Other' => 0],
            'attended' => ['Morning' => 0, 'Evening' => 0, 'Night' => 0, 'Day' => 0, 'Other' => 0]
        ];

        $otBreakdown = [
            'Morning' => ['hours' => 0.0, 'multiplier' => 0.0, 'amount' => 0.0],
            'Day'     => ['hours' => 0.0, 'multiplier' => 0.0, 'amount' => 0.0],
            'Evening' => ['hours' => 0.0, 'multiplier' => 0.0, 'amount' => 0.0],
            'Night'   => ['hours' => 0.0, 'multiplier' => 0.0, 'amount' => 0.0],
            'Holiday' => ['hours' => 0.0, 'multiplier' => 0.0, 'amount' => 0.0]
        ];

        $summary = [
            'present'      => 0,
            'absent'       => 0,
            'leave'        => 0,
            'leave_paid'   => 0,
            'leave_unpaid' => 0,
            'weekly_off'   => 0,
            'half_day'     => 0,
        ];

        // Index attendance records by date for quick lookup
        $attendanceByDate = $attendances->keyBy(fn($a) => $a->date instanceof Carbon
            ? $a->date->toDateString()
            : (string) $a->date
        );

        $hourlyRate = $this->getHourlyRate($employee);

        // Iterate every calendar day in the month cleanly honoring mid-month weekly off changes
        $current = $startDate->copy();
        while ($current->lte($endDate)) {
            $dateStr = $current->toDateString();
            $attendance = $attendanceByDate[$dateStr] ?? null;

            $rosterForDay = $this->weeklyOffService->getRosterFromDateMap($employee->id, $current, $rosterDateMap);
            $isWeeklyOffDay = $this->weeklyOffService->isWeeklyOff($employee, $current, $rosterForDay);
            $isHoliday = isset($holidayDates[$dateStr]);

            if ($isWeeklyOffDay) {
                $summary['weekly_off']++;
            }

            // Resolve rostered shift type (exact week roster first, then latest prior schedule)
            $rosteredShiftType = null;
            $roster = $rosterForDay ?: \App\Models\ShiftRoster::where('employee_id', $employeeId)
                ->where('day', $current->format('l'))
                ->where('week_start', '<=', $dateStr)
                ->orderBy('week_start', 'desc')
                ->first();
            if ($roster) {
                $rosteredShiftType = $roster->shift_type;
            }

            if ($rosteredShiftType) {
                $key = in_array($rosteredShiftType, ['Morning', 'Evening', 'Night', 'Day']) ? $rosteredShiftType : 'Other';
                $shiftCounts['rostered'][$key]++;
            }

            $dailyOtHours = 0;

            if ($attendance) {
                $attStatus = $attendance->attendance ?? '';

                if (in_array($attStatus, ['Leave', 'Sick Leave', 'Annual Leave'])) {
                    $isPaid = filter_var($attendance->is_paid ?? true, FILTER_VALIDATE_BOOLEAN);
                    if ($isPaid) {
                        $summary['leave_paid']++;
                        $summary['leave']++;
                    } else {
                        $summary['leave_unpaid']++;
                        $summary['leave']++;
                        $totalAbsentDays++;
                    }
                } elseif ($attStatus === 'Absent') {
                    $summary['absent']++;
                    $totalAbsentDays++;
                } elseif ($attStatus === 'Half Day') {
                    $summary['half_day']++;
                    $totalAbsentDays += 0.5;
                } elseif (in_array($attStatus, ['Present', 'Late', 'On Duty'])) {
                    $summary['present']++;
                }

                // Track attended shift
                $attendedShiftType = $attendance->shift ? $attendance->shift->shift_type : ($rosteredShiftType ?? 'Day');
                $attKey = in_array($attendedShiftType, ['Morning', 'Evening', 'Night', 'Day']) ? $attendedShiftType : 'Other';
                $shiftCounts['attended'][$attKey]++;

                // Calculate working hours and daily OT
                if ($attendance->check_in && $attendance->check_out) {
                    $cIn  = Carbon::parse($attendance->check_in);
                    $cOut = Carbon::parse($attendance->check_out);
                    if ($cOut->gt($cIn)) {
                        $hours = $cOut->diffInMinutes($cIn) / 60.0;
                        $totalHoursWorked += $hours;
                    }
                }

                $dailyOtHours = (float) ($attendance->overtime_hours ?? 0);
            } else {
                if (!$isWeeklyOffDay) {
                    if ($current->lte(now())) {
                        if ($isHoliday) {
                            $summary['present']++;
                        } else {
                            $totalAbsentDays++;
                            $summary['absent']++;
                        }
                    }
                }
            }

            // Calculate overtime for this day if hours exist
            if ($dailyOtHours > 0) {
                $otMode = Setting::get('overtime_calculation_mode', 'base_salary', $companyId, $departmentId);
                
                if ($otMode === 'none' || $otMode === 'no_overtime') {
                    $multiplier = 0;
                    $baseOtRate = 0;
                } else {
                    // Resolve shift type
                    $shiftType = 'Day';
                    if ($attendance && $attendance->shift && $attendance->shift->shift_type) {
                        $shiftType = $attendance->shift->shift_type;
                    } elseif ($roster && $roster->shift_type) {
                        $shiftType = $roster->shift_type;
                    }

                    // Resolve base OT rate based on calculation mode
                    if ($otMode === 'fixed') {
                        $baseOtRate = (float) Setting::get('payroll_overtime_rate', 0, $companyId, $departmentId);
                    } else {
                        $baseOtRate = $hourlyRate;
                    }

                    // Determine shift multiplier from settings
                    if ($isHoliday) {
                        $multiplier = (float) Setting::get('overtime_holiday_multiplier', 2.25, $companyId, $departmentId);
                    } elseif ($shiftType === 'Morning') {
                        $multiplier = (float) Setting::get('overtime_morning_multiplier', Setting::get('overtime_day_multiplier', 1.25, $companyId, $departmentId), $companyId, $departmentId);
                    } elseif ($shiftType === 'Evening') {
                        $multiplier = (float) Setting::get('overtime_evening_multiplier', Setting::get('overtime_day_multiplier', 1.25, $companyId, $departmentId), $companyId, $departmentId);
                    } elseif ($shiftType === 'Night') {
                        $multiplier = (float) Setting::get('overtime_night_multiplier', 1.50, $companyId, $departmentId);
                    } else {
                        $multiplier = (float) Setting::get('overtime_day_multiplier', 1.25, $companyId, $departmentId);
                    }
                }

                // Apply "No Overtime" rules
                $isNoOvertime = $employee->no_overtime || ($attendance && $attendance->no_overtime);
                if (!$isNoOvertime) {
                    $dailyOtAmount = $dailyOtHours * ($baseOtRate * $multiplier);
                    $overtimeAmount += $dailyOtAmount;
                    
                    $totalOtHours += $dailyOtHours;

                    $breakdownKey = $isHoliday ? 'Holiday' : (in_array($shiftType, ['Morning', 'Day', 'Evening', 'Night']) ? $shiftType : 'Day');
                    $otBreakdown[$breakdownKey]['hours'] += $dailyOtHours;
                    $otBreakdown[$breakdownKey]['multiplier'] = $multiplier;
                    $otBreakdown[$breakdownKey]['amount'] += $dailyOtAmount;
                }
            }

            $current->addDay();
        }

        // 6. Rates & Salary Calculation Method
        $otRate = $this->getOvertimeRate($employee);
        $daysPerMonth = $employee->department
            ? $employee->department->getWorkingDaysPerMonth($companyId)
            : (int) Setting::get('default_working_days_per_month', 30, $companyId, $departmentId);
        $calcMethod = Setting::get('salary_calculation_method', 'fixed', $companyId, $departmentId);

        // True working days = calendar days - weekly offs - holidays
        $calendarDays = $startDate->daysInMonth;
        $workingDays = max(1, $calendarDays - $weeklyOffDaysCount - $holidayCount);

        // Determine effective days per month and daily rate based on configuration
        if ($calcMethod === 'attendance') {
            // Attendance-based: Daily rate is based on the actual working days in the month
            $effectiveDaysPerMonth = $workingDays;
        } else {
            // Fixed mode: Daily rate uses default working days per month (default 30)
            $effectiveDaysPerMonth = $daysPerMonth > 0 ? $daysPerMonth : 30;
        }

        $dailyRate = $effectiveDaysPerMonth > 0 ? ($basicSalary / $effectiveDaysPerMonth) : 0;

        // Absent/Unpaid days deduction (inclusive of unpaid leaves)
        $absentDeduction = $totalAbsentDays * $dailyRate;

        $totalAllowances = array_sum($allowances);
        $totalDeductions = array_sum($deductions);

        // 7. Loan Deductions
        $loanDeduction = $employee->getLoanDeduction($month, $year);
        if ($loanDeduction > 0) {
            $deductions['Loan Repayment'] = $loanDeduction;
            $totalDeductions += $loanDeduction;
        }

        // 8. Advance Deductions
        $advanceDeduction = $employee->getAdvanceDeduction($month, $year);
        if ($advanceDeduction > 0) {
            $deductions['Advance Repayment'] = $advanceDeduction;
            $totalDeductions += $advanceDeduction;
        }

        $netSalary = $basicSalary + $totalAllowances + $overtimeAmount - $totalDeductions - $absentDeduction;

        return [
            'basic_salary'           => round($basicSalary, 2),
            'allowances'             => $allowances,
            'deductions'             => $deductions,
            'overtime_hours'         => round($totalOtHours, 2),
            'hourly_rate'            => round($hourlyRate, 2),
            'overtime_rate'          => round($otRate, 2),
            'overtime_amount'        => round($overtimeAmount, 2),
            'absent_days'            => $totalAbsentDays,
            'leave_deduction'        => round($absentDeduction, 2),
            'net_salary'             => round(max(0, $netSalary), 2),
            'gross_salary'           => round($basicSalary + $totalAllowances + $overtimeAmount, 2),
            'attendance_summary'     => $summary,
            'weekly_off_days'        => $weeklyOffDaysCount,
            'holiday_days'           => $holidayCount,
            'working_days_in_month'  => $workingDays,
            'calendar_days'          => $calendarDays,

            // Detailed fields for modal breakdown
            'total_hours_worked'     => round($totalHoursWorked, 2),
            'shift_summary'          => $shiftCounts,
            'overtime_breakdown'     => $otBreakdown,
            'overtime_base_rate'     => isset($baseOtRate) ? round($baseOtRate, 2) : round($hourlyRate, 2),
            'overtime_calculation_mode' => Setting::get('overtime_calculation_mode', 'base_salary', $companyId, $departmentId),
            'salary_calculation_method' => $calcMethod,
            'effective_days_per_month'  => $effectiveDaysPerMonth,
            'daily_rate'             => round($dailyRate, 2),

            // Effective Scope & Applied Multipliers
            'effective_scope_info'   => [
                'branch_name'     => $employee->company->name ?? null,
                'department_name' => $employee->department->name ?? null,
                'multipliers'     => [
                    'Morning' => (float) Setting::get('overtime_morning_multiplier', Setting::get('overtime_day_multiplier', 1.25, $companyId, $departmentId), $companyId, $departmentId),
                    'Day'     => (float) Setting::get('overtime_day_multiplier', 1.25, $companyId, $departmentId),
                    'Evening' => (float) Setting::get('overtime_evening_multiplier', Setting::get('overtime_day_multiplier', 1.25, $companyId, $departmentId), $companyId, $departmentId),
                    'Night'   => (float) Setting::get('overtime_night_multiplier', 1.50, $companyId, $departmentId),
                    'Holiday' => (float) Setting::get('overtime_holiday_multiplier', 2.25, $companyId, $departmentId),
                ],
            ],

            // Leave details — one entry per leave-status attendance record
            'leave_breakdown'        => $this->buildLeaveBreakdown($attendances),

            // Employee shift info from roster
            'employee_shift_info'    => $this->buildShiftInfo($employee, $startDate, $endDate),
        ];
    }

    /**
     * Build a leave breakdown array from attendance records.
     */
    private function buildLeaveBreakdown($attendances): array
    {
        $leaves = [];
        foreach ($attendances as $att) {
            $status = $att->attendance ?? '';
            if (in_array($status, ['Leave', 'Sick Leave', 'Annual Leave'])) {
                $isPaid = filter_var($att->is_paid ?? true, FILTER_VALIDATE_BOOLEAN);
                $dateStr = $att->date instanceof \Carbon\Carbon
                    ? $att->date->toDateString()
                    : (string) $att->date;
                $leaves[] = [
                    'date'    => $dateStr,
                    'type'    => $status,
                    'is_paid' => $isPaid,
                    'reason'  => $att->reason ?? null,
                ];
            }
        }
        usort($leaves, fn($a, $b) => strcmp($a['date'], $b['date']));
        return $leaves;
    }

    /**
     * Build employee primary shift info from the most recent roster entries in the month.
     */
    private function buildShiftInfo($employee, $startDate, $endDate): array
    {
        $rosters = \App\Models\ShiftRoster::where('employee_id', $employee->id)
            ->where('week_start', '<=', $endDate->toDateString())
            ->orderBy('week_start', 'desc')
            ->get();

        $shiftTypes = [];
        $shiftTimes = [];
        foreach ($rosters as $roster) {
            if ($roster->shift_type && !in_array($roster->shift_type, $shiftTypes)) {
                $shiftTypes[] = $roster->shift_type;
            }
            if ($roster->shift_time && !in_array($roster->shift_time, $shiftTimes)) {
                $shiftTimes[] = $roster->shift_time;
            }
        }

        return [
            'shift_types'        => $shiftTypes,
            'shift_times'        => $shiftTimes,
            'primary_shift_type' => $shiftTypes[0] ?? 'Day',
            'primary_shift_time' => $shiftTimes[0] ?? null,
        ];
    }

    /**
     * Calculate hourly rate based on employee basic salary.
     */
    public function getHourlyRate(Employee $employee): float
    {
        $companyId = $employee->company_id;
        $department = $employee->department;

        $daysPerMonth = $department
            ? $department->getWorkingDaysPerMonth($companyId)
            : (int) Setting::get('default_working_days_per_month', 30, $companyId, $employee->department_id);
        if ($daysPerMonth <= 0) {
            $daysPerMonth = 30;
        }

        $workHoursPerDay = $department
            ? $department->getWorkingHours($companyId)
            : (float) Setting::get('default_working_hours_per_day', 8, $companyId, $employee->department_id);
        if ($workHoursPerDay <= 0) {
            $workHoursPerDay = 8;
        }

        $basicSalary = (float) $employee->basic_salary;
        $dailyRate = $basicSalary / $daysPerMonth;
        return $dailyRate / $workHoursPerDay;
    }

    /**
     * Get overtime hourly rate based on overtime calculation mode in payroll settings.
     */
    public function getOvertimeRate(Employee $employee): float
    {
        $companyId = $employee->company_id;
        $departmentId = $employee->department_id;
        $otMode = Setting::get('overtime_calculation_mode', 'base_salary', $companyId, $departmentId);

        if ($otMode === 'none' || $otMode === 'no_overtime') {
            return 0.0;
        }

        if ($otMode === 'fixed') {
            $baseOtRate = (float) Setting::get('payroll_overtime_rate', 0, $companyId, $departmentId);
        } else {
            $baseOtRate = $this->getHourlyRate($employee);
        }

        $multiplier = (float) Setting::get('overtime_day_multiplier', 1.25, $companyId, $departmentId);
        return $baseOtRate * $multiplier;
    }
}
