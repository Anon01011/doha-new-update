<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use App\Models\Company;
use App\Models\EmployeeAttendance;
use App\Models\Setting;
use Illuminate\Support\Facades\DB;
use Carbon\Carbon;
use App\Models\Employee;
use App\Models\ShiftRoster;
use Illuminate\Support\Facades\Log;
use App\Services\WeeklyOffService;

class EmployeeAttendanceController extends Controller
{
    public function import(Request $request)
    {
        $user = auth()->user();
        if (!$user->isAdmin() && !$user->isHR() && !$user->hasPermission('import-attendance')) {
            abort(403, 'Unauthorized. You do not have permission to import attendance.');
        }

        // Validate file upload (company_id is now optional for import)
        $request->validate([
            'file' => [
                'required',
                'file',
                'mimes:csv,txt',
                'max:10240', // 10MB max
            ],
            'company_id' => 'nullable|exists:companies,id',
        ], [
            'file.required' => 'Please select a CSV file to upload.',
            'file.mimes' => 'Only CSV files are supported. Please upload a .csv or .txt file.',
            'file.max' => 'File size must not exceed 10MB.',
            'company_id.exists' => 'Selected company does not exist.',
        ]);

        $file = $request->file('file');
        $companyId = $request->input('company_id');

        // Multi-tenancy check (For non-admins, ensure if they pass a company_id it matches their own)
        if (!$user->isAdmin() && !$user->isHR() && $user->employee_id) {
            if ($companyId && $companyId != $user->employee->company_id) {
                abort(403, 'Unauthorized access to another branch.');
            }
        }

        // Validate file is readable
        if (!$file->isValid()) {
            return back()->withErrors(['file' => 'The uploaded file is invalid or corrupted. Please try again.']);
        }

        $path = $file->getRealPath();

        // Detect CSV delimiter (comma or semicolon)
        $firstLine = file_exists($path) ? file_get_contents($path, false, null, 0, 1024) : '';
        $delimiter = ',';
        if (strpos($firstLine, ';') !== false && substr_count($firstLine, ';') > substr_count($firstLine, ',')) {
            $delimiter = ';';
        }

        try {
            $lines = file($path);
            $data = [];
            foreach ($lines as $line) {
                if (trim($line) === '') {
                    continue;
                }
                $data[] = str_getcsv($line, $delimiter);
            }
        } catch (\Exception $e) {
            return back()->withErrors(['file' => 'Failed to read CSV file. Please ensure the file is a valid CSV format.']);
        }

        if (empty($data)) {
            return back()->withErrors(['file' => 'The CSV file is empty. Please upload a file with attendance data.']);
        }

        // Find the actual header row
        $header = null;
        $headerIndex = -1;

        foreach ($data as $index => $row) {
            if (empty($row) || count($row) < 3) {
                continue;
            }

            $rowLower = array_map(function ($val) {
                $val = preg_replace('/[\x00-\x1F\x7F-\x9F\xEF\xBB\xBF]/', '', $val);
                return strtolower(trim($val));
            }, $row);

            $hasIdColumn = in_array('id', $rowLower) ||
                in_array('employee id', $rowLower) ||
                in_array('emp id', $rowLower) ||
                in_array('employee_id', $rowLower);
            $hasDateColumn = in_array('date', $rowLower);

            if ($hasIdColumn || $hasDateColumn) {
                $header = $row;
                $headerIndex = $index;
                break;
            }
        }

        // If no header found, try the first row
        if ($header === null) {
            $header = array_shift($data);
            $headerIndex = 0;
        } else {
            // Remove all rows before and including the header
            $data = array_slice($data, $headerIndex + 1);
        }

        if (empty($header) || count($header) < 3) {
            return back()->withErrors([
                'file' => 'Invalid CSV format. The file must have a header row with column names.'
            ]);
        }

        // Detect column indices for template and biometric formats
        $colMap = [
            'id' => -1,
            'name' => -1,
            'date' => -1,
            'clock_in_time' => -1,
            'clock_out_time' => -1,
            'worked_hours' => -1,
            'absent_duration' => -1,
            'overtime' => -1,
            'leave_type' => -1,
        ];

        foreach ($header as $index => $col) {
            $col = preg_replace('/[\x00-\x1F\x7F-\x9F\xEF\xBB\xBF]/', '', $col);
            $col = strtolower(trim($col));

            if ($col === 'id' || $col === 'employee id' || $col === 'emp id' || $col === 'employee_id') {
                $colMap['id'] = $index;
            }
            if ($col === 'full name' || $col === 'name' || $col === 'employee name' || $col === 'employee_name') {
                $colMap['name'] = $index;
            }
            if ($col === 'date') {
                $colMap['date'] = $index;
            }
            if ($col === 'clock-in time' || $col === 'clock-in' || $col === 'clock in' || $col === 'clock_in_time' || $col === 'clock in time') {
                $colMap['clock_in_time'] = $index;
            }
            if ($col === 'clock-out time' || $col === 'clock-out' || $col === 'clock out' || $col === 'clock_out_time' || $col === 'clock out time') {
                $colMap['clock_out_time'] = $index;
            }
            if ($col === 'worked hours' || $col === 'work hours' || $col === 'worked_hours' || $col === 'actual hours' || $col === 'actual_hours') {
                $colMap['worked_hours'] = $index;
            }
            if ($col === 'absent duration' || $col === 'absent_duration' || $col === 'absent hours' || $col === 'absent_hours') {
                $colMap['absent_duration'] = $index;
            }
            if ($col === 'overtime duration' || $col === 'overtime_duration' || $col === 'overtime' || $col === 'ot') {
                $colMap['overtime'] = $index;
            }
            if ($col === 'leave type' || $col === 'leave_type') {
                $colMap['leave_type'] = $index;
            }
        }

        // Validate required columns
        if ($colMap['id'] === -1 || $colMap['date'] === -1) {
            $foundColumns = implode(', ', array_map(function ($col) {
                return trim($col);
            }, $header));

            return back()->withErrors([
                'file' => "Required columns 'ID' and 'Date' not found in CSV file. Your CSV has these columns: {$foundColumns}"
            ]);
        }

        $importedCount = 0;
        $skippedCount = 0;
        $errors = [];

        $weeklyOffService = app(WeeklyOffService::class);

        foreach ($data as $rowIndex => $row) {
            // Skip empty rows
            if (empty($row) || (count($row) === 1 && trim($row[0]) === '')) {
                continue;
            }

            if (count($row) < 3) {
                $errors[] = "Row " . ($rowIndex + 2) . ": Invalid column count. Expected at least 3 columns, found " . count($row);
                $skippedCount++;
                continue;
            }

            try {
                // Get employee ID/code
                $empCode = trim($row[$colMap['id']]);
                if (empty($empCode)) {
                    $errors[] = "Row " . ($rowIndex + 2) . ": Employee ID is empty";
                    $skippedCount++;
                    continue;
                }

                // Parse date
                $dateStr = trim($row[$colMap['date']]);
                try {
                    if (preg_match('/^(\d{1,2})[\/\-](\d{1,2})[\/\-](\d{2}|\d{4})$/', $dateStr, $matches)) {
                        $year = strlen($matches[3]) == 2 ? 2000 + (int) $matches[3] : $matches[3];
                        $date = Carbon::createFromDate($year, $matches[2], $matches[1])->toDateString();
                    } else {
                        $date = Carbon::parse($dateStr)->toDateString();
                    }

                    if ($date > now()->toDateString()) {
                        $errors[] = "Row " . ($rowIndex + 2) . ": Future dates are not allowed ($date)";
                        $skippedCount++;
                        continue;
                    }
                } catch (\Exception $e) {
                    $errors[] = "Row " . ($rowIndex + 2) . ": Invalid date format ($dateStr)";
                    $skippedCount++;
                    continue;
                }

                // Find Employee by employee_code or id with fallback to padded format (scoped to company when provided)
                $employee = Employee::with(['weeklyOffs', 'company'])
                    ->when($companyId, fn($q) => $q->where('company_id', $companyId))
                    ->where(function ($query) use ($empCode) {
                        $query->where('employee_code', $empCode)
                            ->orWhere('id', $empCode);

                        if (is_numeric($empCode)) {
                            $empInt = (int)$empCode;
                            $query->orWhere('id', $empInt)
                                  ->orWhere('employee_code', $empInt)
                                  ->orWhere('employee_code', sprintf('%03d', $empInt))
                                  ->orWhere('employee_code', sprintf('%04d', $empInt))
                                  ->orWhere('employee_code', sprintf('%05d', $empInt))
                                  ->orWhere('employee_code', sprintf('%06d', $empInt));
                        }
                    })
                    ->first();

                if (!$employee) {
                    $errors[] = "Row " . ($rowIndex + 2) . ": Employee with ID {$empCode} not found";
                    $skippedCount++;
                    continue;
                }

                // Multi-tenancy verification for non-admins
                if (!$user->isAdmin() && !$user->isHR() && $user->employee_id) {
                    if ($employee->company_id != $user->employee->company_id) {
                        $errors[] = "Row " . ($rowIndex + 2) . ": Employee with ID {$empCode} does not belong to your branch";
                        $skippedCount++;
                        continue;
                    }
                }

                // Determine expected/standard normal hours for the shift
                $parsedDate = Carbon::parse($date);
                $dayName = $parsedDate->format('l');
                $roster = ShiftRoster::where('employee_id', $employee->id)
                    ->where('day', $dayName)
                    ->where('week_start', '<=', $date)
                    ->orderBy('week_start', 'desc')
                    ->first();
                $stdHours = $employee->department
                    ? $employee->department->getWorkingHours($employee->company_id)
                    : Setting::get('standard_working_hours', 9, $employee->company_id, $employee->department_id);
                $expectedNormalHours = $roster ? ($roster->shift_duration ?? $stdHours) : $stdHours;

                // Parse clock-in and clock-out times
                $clockInTime = null;
                $clockOutTime = null;
                $isAbsent = false;

                if ($colMap['clock_in_time'] !== -1) {
                    $clockInStr = trim($row[$colMap['clock_in_time']]);
                    if ($clockInStr && $clockInStr !== '--' && $clockInStr !== '') {
                        $clockInTime = $clockInStr;
                    } else {
                        $isAbsent = true;
                    }
                }

                if ($colMap['clock_out_time'] !== -1) {
                    $clockOutStr = trim($row[$colMap['clock_out_time']]);
                    if ($clockOutStr && $clockOutStr !== '--' && $clockOutStr !== '') {
                        $clockOutTime = $clockOutStr;
                    }
                }

                // Parse worked hours (format: HH:MM)
                $hoursWorked = 0;
                if ($colMap['worked_hours'] !== -1) {
                    $workedStr = trim($row[$colMap['worked_hours']]);
                    $hoursWorked = $this->parseTimeToDecimal($workedStr);
                }

                // Parse absent duration (format: HH:MM)
                $absentHours = 0;
                if ($colMap['absent_duration'] !== -1) {
                    $absentStr = trim($row[$colMap['absent_duration']]);
                    $absentHours = $this->parseTimeToDecimal($absentStr);
                }

                // If hours worked is 0 but we have times, calculate
                if ($hoursWorked == 0 && $clockInTime && $clockOutTime && $clockInTime !== '--' && $clockOutTime !== '--') {
                    try {
                        $timeIn = Carbon::parse($clockInTime);
                        $timeOut = Carbon::parse($clockOutTime);
                        if ($timeOut->lt($timeIn)) {
                            $timeOut->addDay();
                        }
                        $hoursWorked = round($timeOut->diffInMinutes($timeIn) / 60, 2);
                    } catch (\Exception $e) {
                        Log::error("Error calculating hours worked in import: " . $e->getMessage());
                    }
                }

                // Parse overtime (format: HH:MM)
                $overtimeHours = 0;
                if ($colMap['overtime'] !== -1) {
                    $overtimeStr = trim($row[$colMap['overtime']]);
                    $overtimeHours = $this->parseTimeToDecimal($overtimeStr);
                }

                // Parse leave type
                $leaveTypeStr = null;
                if ($colMap['leave_type'] !== -1) {
                    $leaveTypeStr = trim($row[$colMap['leave_type']]);
                }

                // Determine attendance status
                $attendanceStatus = 'Present';
                $isWorked = ($hoursWorked > 0 || ($clockInTime && $clockInTime !== '--') || ($clockOutTime && $clockOutTime !== '--'));

                // Approved leave check
                $isLeave = \App\Models\LeaveRequest::where('employee_id', $employee->id)
                    ->where('status', 'approved')
                    ->where('start_date', '<=', $date)
                    ->where('end_date', '>=', $date)
                    ->exists();

                $exactWeekStart = $parsedDate->copy()->startOfWeek(Carbon::MONDAY)->toDateString();
                $exactWeekRoster = ($roster && $roster->week_start && substr((string) $roster->week_start, 0, 10) === $exactWeekStart)
                    ? $roster
                    : null;

                if ($leaveTypeStr && $leaveTypeStr !== '--' && $leaveTypeStr !== '') {
                    $attendanceStatus = str_contains(strtolower($leaveTypeStr), 'sick') ? 'Sick Leave' : 'Leave';
                } elseif ($isLeave) {
                    $attendanceStatus = 'Leave';
                } elseif ($weeklyOffService->isWeeklyOff($employee, $parsedDate, $exactWeekRoster) && !$isWorked) {
                    $attendanceStatus = 'Weekly Off';
                } elseif (!$isWorked || $hoursWorked == 0) {
                    $attendanceStatus = 'Absent';
                } elseif ($hoursWorked < 4) {
                    $attendanceStatus = 'Half Day';
                }

                // Overtime amount
                $otAmount = null;
                if ($overtimeHours > 0) {
                    $calculatedOtRate = app(\App\Services\PayrollService::class)->getOvertimeRate($employee);
                    if ($calculatedOtRate > 0) {
                        $otAmount = $overtimeHours * $calculatedOtRate;
                    }
                }

                $isOffOrLeaveOrAbsent = in_array($attendanceStatus, ['Weekly Off', 'Leave', 'Sick Leave', 'Absent']);

                // Save/Update Attendance (omitting punches to avoid overwriting existing detailed punches)
                EmployeeAttendance::updateOrCreate(
                    [
                        'employee_id' => $employee->id,
                        'date' => $date,
                        'company_id' => $employee->company_id
                    ],
                    [
                        'shift_id' => $roster ? $roster->id : null,
                        'from_time' => $isOffOrLeaveOrAbsent ? null : $clockInTime,
                        'to_time' => $isOffOrLeaveOrAbsent ? null : $clockOutTime,
                        'hours_worked' => $isOffOrLeaveOrAbsent ? 0 : $hoursWorked,
                        'normal_hours' => in_array($attendanceStatus, ['Weekly Off', 'Leave', 'Sick Leave']) ? 0 : $expectedNormalHours,
                        'ot' => $isOffOrLeaveOrAbsent ? 0 : $overtimeHours,
                        'ot_amt' => $isOffOrLeaveOrAbsent ? 0 : $otAmount,
                        'attendance' => $attendanceStatus,
                        'is_paid' => false,
                        'total_break_minutes' => 0,
                    ]
                );
                $importedCount++;

            } catch (\Exception $e) {
                Log::error("Error importing attendance row " . ($rowIndex + 2) . ": " . $e->getMessage());
                $errors[] = "Row " . ($rowIndex + 2) . ": " . $e->getMessage();
                $skippedCount++;
            }
        }

        $message = "Successfully imported {$importedCount} attendance records.";
        if ($skippedCount > 0) {
            $message .= " Skipped {$skippedCount} records.";
        }

        if (count($errors) > 0) {
            $errorSummary = "The import had the following errors:\n" . implode("\n", array_slice($errors, 0, 10));
            if (count($errors) > 10) {
                $errorSummary .= "\n...and " . (count($errors) - 10) . " more errors.";
            }
            return back()->withErrors([
                'import_errors' => $errorSummary
            ]);
        }

        return back()->with('success', $message);
    }

    /**
     * Download the attendance import template
     */
    /**
     * Download the attendance import template or export attendance data
     */
    public function downloadTemplate(Request $request)
    {
        $includeEmployees = $request->input('include_employees');
        $companyId = $request->input('company_id');
        $exportData = $request->boolean('export_data');
        $weekStart = $request->input('week_start', now()->startOfWeek()->toDateString());

        $user = auth()->user();
        $canExportOnly = $exportData && (
            $user->isManager()
            || $user->hasPermission('view-attendance')
            || $user->hasPermission('view-employee-attendances')
            || $user->hasPermission('manage-attendance')
        );
        if (!$user->isAdmin() && !$user->isHR() && !$user->hasPermission('import-attendance') && !$canExportOnly) {
            abort(403, 'Unauthorized.');
        }

        $headers = [
            'Full Name',
            'ID',
            'Date',
            'Clock-In Time',
            'Clock-Out Time',
            'Worked Hours',
            'Absent Duration',
            'Overtime Duration',
            'Leave Type'
        ];

        if ($exportData) {
            $filename = "attendance_export_" . $weekStart . "_" . now()->format('YmdHis') . ".csv";

            // Get employees
            $employeesQuery = Employee::with(['weeklyOffs', 'company', 'department']);
            if ($companyId) {
                $employeesQuery->where('company_id', $companyId);
            } else {
                if (!$user->isAdmin() && !$user->isHR() && $user->employee_id && $user->employee?->company_id) {
                    $employeesQuery->where('company_id', $user->employee->company_id);
                }
            }
            if ($request->filled('search')) {
                $employeesQuery->where('name', 'like', '%' . $request->search . '%');
            }
            $employees = $employeesQuery->orderBy('name')->get();

            // Construct 7 days of the week
            $weekDays = [];
            $start = Carbon::parse($weekStart);
            for ($i = 0; $i < 7; $i++) {
                $weekDays[] = $start->copy()->addDays($i)->toDateString();
            }

            $employeeIds = $employees->pluck('id')->toArray();

            // Fetch actual attendances in bulk
            $attendances = EmployeeAttendance::whereIn('employee_id', $employeeIds)
                ->whereBetween('date', [$weekDays[0], $weekDays[6]])
                ->get()
                ->groupBy(function ($item) {
                    return $item->employee_id . '_' . $item->date;
                });

            // Fetch shift rosters in bulk across all overlapping Monday-based roster weeks
            $minRosterWeek = Carbon::parse($weekDays[0])->startOfWeek(Carbon::MONDAY)->toDateString();
            $maxRosterWeek = Carbon::parse($weekDays[6])->startOfWeek(Carbon::MONDAY)->toDateString();
            $rosters = ShiftRoster::whereIn('employee_id', $employeeIds)
                ->whereBetween('week_start', [$minRosterWeek, $maxRosterWeek])
                ->get()
                ->groupBy('employee_id');

            // Fetch approved leave requests in bulk
            $leaves = \App\Models\LeaveRequest::with('leaveType')
                ->whereIn('employee_id', $employeeIds)
                ->where('status', 'approved')
                ->where(function ($query) use ($weekDays) {
                    $query->whereBetween('start_date', [$weekDays[0], $weekDays[6]])
                        ->orWhereBetween('end_date', [$weekDays[0], $weekDays[6]])
                        ->orWhere(function ($q) use ($weekDays) {
                            $q->where('start_date', '<=', $weekDays[0])
                                ->where('end_date', '>=', $weekDays[6]);
                        });
                })
                ->get()
                ->groupBy('employee_id');

            $weeklyOffService = app(WeeklyOffService::class);

            $callback = function () use ($headers, $employees, $weekDays, $attendances, $rosters, $leaves, $weeklyOffService) {
                $file = fopen('php://output', 'w');
                fputcsv($file, $headers);

                // Export grouped by date first (just like in the template)
                foreach ($weekDays as $date) {
                    foreach ($employees as $employee) {
                        $attendanceKey = $employee->id . '_' . $date;
                        $att = isset($attendances[$attendanceKey]) ? $attendances[$attendanceKey]->first() : null;

                        // Roster expected normal hours
                        $dayName = Carbon::parse($date)->format('l');
                        $employeeRosters = $rosters->get($employee->id, collect());
                        $roster = $employeeRosters
                            ->filter(function ($r) use ($dayName, $date) {
                                $ws = $r->week_start ? Carbon::parse($r->week_start)->toDateString() : '';
                                return $r->day === $dayName && $ws !== '' && $ws <= $date;
                            })
                            ->sortByDesc('week_start')
                            ->first();
                        $stdHours = $employee->department
                            ? $employee->department->getWorkingHours($employee->company_id)
                            : Setting::get('standard_working_hours', 9, $employee->company_id, $employee->department_id);
                        $expectedNormalHours = $roster ? ($roster->shift_duration ?? $stdHours) : $stdHours;

                        // Determine approved leave
                        $employeeLeaves = $leaves->get($employee->id, collect());
                        $activeLeave = $employeeLeaves->first(function ($leave) use ($date) {
                            return Carbon::parse($date)->between($leave->start_date, $leave->end_date);
                        });

                        // Determine weekly off status (honors exact-week roster override first, then 4-tier schedule)
                        $parsedExportDate = Carbon::parse($date);
                        $exportWeekStart = $parsedExportDate->copy()->startOfWeek(Carbon::MONDAY)->toDateString();
                        $exactWeekRoster = ($roster && $roster->week_start && substr((string) $roster->week_start, 0, 10) === $exportWeekStart)
                            ? $roster
                            : null;
                        $isWeeklyOff = $weeklyOffService->isWeeklyOff($employee, $parsedExportDate, $exactWeekRoster);

                        $clockInTime = '--';
                        $clockOutTime = '--';
                        $hoursWorkedVal = 0;
                        $absentDurationVal = 0;
                        $otDurationVal = 0;
                        $leaveTypeStr = '--';

                        if ($att) {
                            if (in_array($att->attendance, ['Leave', 'Sick Leave'])) {
                                $leaveTypeStr = $activeLeave ? ($activeLeave->leaveType->name ?? $att->attendance) : $att->attendance;
                            } elseif ($att->attendance === 'Weekly Off') {
                                // Keep weekly off
                            } elseif ($att->attendance === 'Absent') {
                                $absentDurationVal = $expectedNormalHours;
                            } else {
                                // Present, Late, Half Day
                                $clockInTime = $att->from_time ?: '--';
                                $clockOutTime = $att->to_time ?: '--';
                                $hoursWorkedVal = $att->hours_worked ?: 0;
                                $otDurationVal = $att->ot ?: 0;
                                if ($hoursWorkedVal < $expectedNormalHours) {
                                    $absentDurationVal = $expectedNormalHours - $hoursWorkedVal;
                                }
                            }
                        } else {
                            // No attendance record exists
                            if ($activeLeave) {
                                $leaveTypeStr = $activeLeave->leaveType->name ?? 'Leave';
                            } elseif ($isWeeklyOff) {
                                // No record and is weekly off
                            } else {
                                // Not weekly off and no leave: Absent
                                $absentDurationVal = $expectedNormalHours;
                            }
                        }

                        fputcsv($file, [
                            $employee->name,
                            $employee->employee_code ?: $employee->id,
                            $date,
                            $clockInTime,
                            $clockOutTime,
                            $this->decimalToTime($hoursWorkedVal),
                            $this->decimalToTime($absentDurationVal),
                            $this->decimalToTime($otDurationVal),
                            $leaveTypeStr
                        ]);
                    }
                }

                fclose($file);
            };
        } elseif ($includeEmployees) {
            $filename = "employee_attendance_template_" . $weekStart . ".csv";

            $query = \App\Models\Employee::query();
            if ($companyId) {
                $query->where('company_id', $companyId);
            } else {
                if (!$user->isAdmin() && !$user->isHR() && $user->employee_id) {
                    $query->where('company_id', $user->employee->company_id);
                }
            }
            $employees = $query->orderBy('name')->get();

            $callback = function () use ($headers, $employees, $weekStart) {
                $file = fopen('php://output', 'w');
                fputcsv($file, $headers);

                foreach ($employees as $employee) {
                    fputcsv($file, [
                        $employee->name,
                        $employee->employee_code ?: $employee->id,
                        $weekStart,
                        '08:00',
                        '17:00',
                        '09:00',
                        '00:00',
                        '00:00',
                        '--'
                    ]);
                }

                fclose($file);
            };
        } else {
            $filename = "attendance_import_template_" . now()->format('Y-m-d') . ".csv";

            $callback = function () use ($headers) {
                $file = fopen('php://output', 'w');
                fputcsv($file, $headers);

                // Sample data row
                fputcsv($file, [
                    'Jane Marie Dela Cruz Abanto',
                    '0029',
                    date('Y-m-d'),
                    '16:15',
                    '01:58',
                    '09:43',
                    '00:00',
                    '00:43',
                    '--'
                ]);

                fclose($file);
            };
        }

        return response()->stream($callback, 200, [
            "Content-type" => "text/csv",
            "Content-Disposition" => "attachment; filename={$filename}",
            "Pragma" => "no-cache",
            "Cache-Control" => "must-revalidate, post-check=0, pre-check=0",
            "Expires" => "0"
        ]);
    }

    /**
     * Helper function to convert decimal hours to HH:MM format
     */
    private function decimalToTime($decimalHours)
    {
        if (empty($decimalHours) || $decimalHours <= 0) {
            return '00:00';
        }
        $hours = floor($decimalHours);
        $minutes = round(($decimalHours - $hours) * 60);
        if ($minutes == 60) {
            $hours += 1;
            $minutes = 0;
        }
        return sprintf('%02d:%02d', $hours, $minutes);
    }

    /**
     * Helper function to parse time in HH:MM format to decimal hours
     */
    private function parseTimeToDecimal($timeStr)
    {
        if (empty($timeStr) || $timeStr === '--' || $timeStr === '00:00') {
            return 0;
        }

        // Handle HH:MM format
        if (preg_match('/^(\d{1,2}):(\d{2})$/', $timeStr, $matches)) {
            $hours = (int) $matches[1];
            $minutes = (int) $matches[2];
            return round($hours + ($minutes / 60), 2);
        }

        // Try to parse as decimal directly
        if (is_numeric($timeStr)) {
            return round((float) $timeStr, 2);
        }

        return 0;
    }

    /**
     * Display a listing of the resource.
     */
    public function index(Request $request)
    {
        $user = auth()->user();
        if (!$user->isAdmin() && !$user->hasPermission('view-attendance')) {
            // Employees see their own (handled below)
        }

        // Fetch all branches (companies) for the dropdown
        $branches = Company::orderBy('name')->get(['id', 'name']);

        // Determine selected branch and week
        $company_id = $request->input('company_id');

        // Multi-tenancy scoping (Non-admins are isolated to their own branch by global scopes, 
        // but for the UI we force the company_id)
        if (!$user->isAdmin() && !$user->isHR() && $user->employee_id) {
            $company_id = $user->employee->company_id;
        }

        $week_start = $request->input('week_start', now()->startOfWeek()->toDateString());

        // Fetch roster/attendance data
        $employeesQuery = Employee::with(['weeklyOffs', 'company'])->orderBy('name');
        $subordinateIds = $user->getSubordinateEmployeeIds(true);

        if ($company_id) {
            if ($subordinateIds->isNotEmpty()) {
                $employeesQuery->where(function ($q) use ($company_id, $subordinateIds) {
                    $q->where('company_id', $company_id)->orWhereIn('id', $subordinateIds);
                });
            } else {
                $employeesQuery->where('company_id', $company_id);
            }
        }

        if (!$user->isAdmin() && !$user->isHR() && !$user->isManager() && $user->employee_id) {
            if ($subordinateIds->isNotEmpty()) {
                $employeesQuery->where(function ($q) use ($user, $subordinateIds) {
                    $q->where('id', $user->employee_id)->orWhereIn('id', $subordinateIds);
                });
            } else {
                $employeesQuery->where('id', $user->employee_id);
            }
        }

        // Search filter
        if ($request->has('search') && $request->search) {
            $employeesQuery->where('name', 'like', '%' . $request->search . '%');
        }

        // Paginate employees (20 per page) to optimize performance
        $employees = $employeesQuery->paginate(20)->withQueryString();
        $employeeIds = $employees->pluck('id')->toArray();

        $attendancesQuery = EmployeeAttendance::whereIn('employee_id', $employeeIds) // OPTIMIZATION: Scope to displayed employees
            ->whereBetween('date', [
                $week_start,
                Carbon::parse($week_start)->addDays(6)->toDateString()
            ]);

        if ($company_id) {
            $attendancesQuery->where('company_id', $company_id);
        }

        if (!$user->isAdmin() && !$user->isHR() && !$user->isManager() && $user->employee_id) {
            $attendancesQuery->where('employee_id', $user->employee_id);
        }

        $attendances = $attendancesQuery->get();

        // Fetch planned roster for reference
        $rostersQuery = ShiftRoster::whereIn('employee_id', $employeeIds) // OPTIMIZATION: Scope to displayed employees
            ->where('week_start', $week_start);

        if ($company_id) {
            $rostersQuery->where('company_id', $company_id);
        }

        if (!$user->isAdmin() && !$user->isHR() && !$user->isManager() && $user->employee_id) {
            $rostersQuery->where('employee_id', $user->employee_id);
        }

        $rosters = $rostersQuery->with(['employee.weeklyOffs', 'employee.company'])->get()->map(function ($roster) {
            $roster->is_weekly_off = $roster->isWeeklyOffDay();
            return $roster;
        });

        // Fetch dynamic options
        $attendanceOptions = \App\Models\DropdownOption::where('category', 'Attendance Status')
            ->where('is_active', true)
            ->orderBy('sort_order')
            ->pluck('value');

        // Find roster for today
        $dayName = now()->format('l');
        $weekStart = now()->startOfWeek()->toDateString();
        $todayRoster = null;
        if ($user->employee_id) {
            $todayRoster = ShiftRoster::where('employee_id', $user->employee_id)
                ->where('week_start', $weekStart)
                ->where('day', $dayName)
                ->first();
        }

        $companyId = $user->employee_id ? $user->employee->company_id : $company_id;
        $settings = [
            'grace_period_minutes' => Setting::get('clock_in_grace_period', 15, $companyId),
            'company_opening_time' => Setting::get('company_opening_time', '09:30', $companyId),
            'company_closing_time' => Setting::get('company_closing_time', '03:00', $companyId),
            'standard_working_hours' => Setting::get('standard_working_hours', 9, $companyId),
        ];

        $view = (!$user->isAdmin() && !$user->isHR() && !$user->isManager()) ? 'Employee/Attendance' : 'EmployeeAttendance/Index';
        return \Inertia\Inertia::render($view, [
            'branches' => $branches,
            'employees' => $employees,
            'attendances' => $attendances,
            'rosters' => $rosters ?? [],
            'initialCompanyId' => $company_id,
            'initialWeekStart' => $week_start,
            'attendanceOptions' => $attendanceOptions,
            'userRole' => $user->role,
            'todayAttendance' => ($user->isEmployee() || $user->employee_id) ? EmployeeAttendance::where('employee_id', $user->employee_id)->where('date', now()->toDateString())->first() : null,
            'todayRoster' => $todayRoster,
            'settings' => $settings,
        ]);
    }

    /**
     * Clock in for the day.
     */
    public function clockIn(Request $request)
    {
        $user = auth()->user();
        if (!$user->employee_id) {
            return back()->with('error', 'No employee profile linked.');
        }

        $employee = Employee::with(['weeklyOffs', 'company'])->findOrFail($user->employee_id);
        $today = now()->toDateString();

        $attendance = EmployeeAttendance::where('employee_id', $employee->id)
            ->where('date', $today)
            ->first();

        // Check if already clocked in using punches history
        $punches = $attendance ? ($attendance->punches ?: []) : [];
        if (!empty($punches) && end($punches)['type'] === 'in') {
            return back()->with('error', 'You are already clocked in.');
        }

        // Find roster for today first so roster-level Weekly Off / Working overrides apply to clock-in
        $dayName = now()->format('l');
        $weekStart = now()->startOfWeek(Carbon::MONDAY)->toDateString();
        $roster = ShiftRoster::where('employee_id', $employee->id)
            ->where('week_start', $weekStart)
            ->where('day', $dayName)
            ->first();

        // --- WEEKLY OFF CHECK ---
        $weeklyOffService = app(WeeklyOffService::class);
        if ($weeklyOffService->isWeeklyOff($employee, Carbon::parse($today), $roster)) {
            // Auto-create/update attendance as Weekly Off (no clock-in allowed)
            EmployeeAttendance::updateOrCreate([
                'employee_id' => $employee->id,
                'date' => $today,
            ], [
                'company_id' => $employee->company_id,
                'attendance' => 'Weekly Off',
                'hours_worked' => 0,
                'normal_hours' => 0,
                'ot' => 0,
                'ot_amt' => 0,
            ]);
            return back()->with('error', 'Today is your weekly off. You cannot clock in.');
        }

        $attendanceStatus = 'Present';
        if ($roster && $roster->shift_start_time) {
            $gracePeriod = Setting::get('clock_in_grace_period', 15, $employee->company_id);
            $lateThreshold = Setting::get('late_arrival_threshold', 0, $employee->company_id);
            $startTime = $roster->shift_start_time;
            $clockInTime = now();

            // Set start time to today initially
            $startTime->setDate($clockInTime->year, $clockInTime->month, $clockInTime->day);

            // If clock-in is early morning (e.g. 1 AM) and start time is late evening (e.g. 10 PM)
            if ($clockInTime->hour < 8 && $startTime->hour > 18) {
                $startTime->subDay();
            }

            if ($clockInTime->gt($startTime->copy()->addMinutes($gracePeriod + $lateThreshold))) {
                $attendanceStatus = 'Late';
            }
        }

        $punches[] = [
            'type' => 'in',
            'time' => now()->toDateTimeString(),
        ];

        $updateData = [
            'company_id' => $employee->company_id,
            'to_time' => null,
            'punches' => $punches,
        ];

        // Only set from_time and attendance on first check-in
        if (!$attendance || !$attendance->from_time) {
            $updateData['from_time'] = now()->format('H:i');
            $updateData['attendance'] = $attendanceStatus;
            $updateData['shift_id'] = $roster ? $roster->id : null;
            $defaultStdHours = $employee->department
                ? $employee->department->getWorkingHours($employee->company_id)
                : Setting::get('standard_working_hours', 9, $employee->company_id, $employee->department_id);
            $updateData['normal_hours'] = $roster ? ($roster->shift_duration ?: $defaultStdHours) : $defaultStdHours;
        }

        EmployeeAttendance::updateOrCreate([
            'employee_id' => $employee->id,
            'date' => $today,
        ], $updateData);

        $clockInTimeFormatted = \App\Helpers\TimeHelper::now($employee->company_id)->format('h:i A');

        // Notify Management Stakeholders (Admins, Branch HR, Managers, Direct Reporting Manager)
        \App\Services\NotificationService::notifyManagementStakeholders(
            new \App\Notifications\AttendanceEventNotification(
                'Employee Clock In',
                "{$employee->name} clocked in at {$clockInTimeFormatted} ({$attendanceStatus}).",
                $today,
                'attendance_event',
                route('employee-attendances.index', ['date' => $today])
            ),
            $employee->company_id,
            $employee->department_id,
            $user->id,
            $employee
        );

        return back()->with('success', 'Clocked in successfully at ' . $clockInTimeFormatted);
    }

    /**
     * Clock out for the day.
     */
    public function clockOut(Request $request)
    {
        $user = auth()->user();
        if (!$user->employee_id) {
            return back()->with('error', 'No employee profile linked.');
        }

        $attendance = EmployeeAttendance::where('employee_id', $user->employee_id)
            ->where('date', now()->toDateString())
            ->first();

        // Check if clocked in using punches history
        $punches = $attendance ? ($attendance->punches ?: []) : [];
        $isClockedIn = false;
        if (!empty($punches)) {
            $isClockedIn = end($punches)['type'] === 'in';
        } elseif ($attendance && $attendance->from_time && !$attendance->to_time) {
            $isClockedIn = true;
        }

        if (!$isClockedIn) {
            return back()->with('error', 'You must clock in first.');
        }

        $toTime = now();

        // If punches is empty but we have from_time (legacy record), initialize punches
        if (empty($punches) && $attendance->from_time) {
            $punches[] = [
                'type' => 'in',
                'time' => Carbon::parse($attendance->date . ' ' . $attendance->from_time)->toDateTimeString()
            ];
        }

        $punches[] = [
            'type' => 'out',
            'time' => $toTime->toDateTimeString(),
        ];

        // Temporarily assign punches to calculate hours correctly
        $attendance->punches = $punches;
        $hoursWorked = $attendance->calculateFlexibleHours();
        $totalBreakMinutes = $attendance->calculateFlexibleBreaks();

        // Calculate OT
        $emp = $attendance->employee;
        $defaultStdHours = $emp && $emp->department
            ? $emp->department->getWorkingHours($attendance->company_id)
            : Setting::get('standard_working_hours', 9, $attendance->company_id, $emp ? $emp->department_id : null);
        $normalHours = $attendance->normal_hours ?: $defaultStdHours;
        $ot = $hoursWorked > $normalHours ? $hoursWorked - $normalHours : 0;

        // Get overtime rate from settings
        $overtimeRate = Setting::get('overtime_rate_multiplier', 1.5, $attendance->company_id);
        $otAmount = ($ot > 0 && $overtimeRate > 0) ? $ot * $overtimeRate : 0;

        // Check for early departure
        $earlyThreshold = Setting::get('early_departure_threshold', 0, $attendance->company_id);
        $isEarlyDeparture = false;
        if ($attendance->shift_id) {
            $roster = ShiftRoster::find($attendance->shift_id);
            if ($roster && $roster->shift_end_time) {
                $endTime = $roster->shift_end_time;
                $startTime = $roster->shift_start_time;
                $endTime->setDate($toTime->year, $toTime->month, $toTime->day);

                $isOvernight = ($startTime && $roster->shift_end_time->day !== $startTime->day);

                if ($isOvernight) {
                    if ($toTime->hour > 12 && $endTime->hour < 12) {
                        $endTime->addDay();
                    }
                }

                if ($toTime->lt($endTime->copy()->subMinutes($earlyThreshold))) {
                    $isEarlyDeparture = true;
                }
            }
        }

        $attendance->update([
            'to_time' => $toTime->format('H:i'),
            'hours_worked' => $hoursWorked,
            'total_break_minutes' => $totalBreakMinutes,
            'ot' => $ot,
            'ot_amt' => $otAmount,
            'punches' => $punches,
            'reason' => $isEarlyDeparture ? ($attendance->reason ? $attendance->reason . ' | Early Departure' : 'Early Departure') : $attendance->reason,
        ]);

        $formattedToTime = \App\Helpers\TimeHelper::inTz($toTime, $attendance->company_id)->format('h:i A');

        // Notify Management Stakeholders (Admins, Branch HR, Managers, Direct Reporting Manager)
        $emp = $attendance->employee ?: Employee::find($attendance->employee_id);
        if ($emp) {
            $msg = "{$emp->name} clocked out at " . $formattedToTime . " ({$hoursWorked} hrs worked";
            if ($totalBreakMinutes > 0) {
                $msg .= ", {$totalBreakMinutes} mins break";
            }
            if ($ot > 0) {
                $msg .= ", {$ot} hrs OT";
            }
            $msg .= ').';

            \App\Services\NotificationService::notifyManagementStakeholders(
                new \App\Notifications\AttendanceEventNotification(
                    'Employee Clock Out',
                    $msg,
                    $attendance->date,
                    'attendance_event',
                    route('employee-attendances.index', ['date' => $attendance->date])
                ),
                $attendance->company_id,
                $emp->department_id,
                $user->id,
                $emp
            );
        }

        return back()->with('success', 'Clocked out successfully at ' . $formattedToTime . '. Total hours: ' . $hoursWorked . ' (Break: ' . $totalBreakMinutes . ' mins)');
    }

    /**
     * Start a break.
     */
    public function startBreak(Request $request)
    {
        $user = auth()->user();
        if (!$user->employee_id) {
            return back()->with('error', 'No employee profile linked.');
        }

        $attendance = EmployeeAttendance::where('employee_id', $user->employee_id)
            ->where('date', now()->toDateString())
            ->first();

        // Check if clocked in using punches history
        $punches = $attendance ? ($attendance->punches ?: []) : [];
        $isClockedIn = false;
        if (!empty($punches)) {
            $isClockedIn = end($punches)['type'] === 'in';
        } elseif ($attendance && $attendance->from_time && !$attendance->to_time) {
            $isClockedIn = true;
        }

        if (!$isClockedIn) {
            return back()->with('error', 'You must clock in first.');
        }

        if ($attendance->current_break_start) {
            return back()->with('error', 'You are already on a break.');
        }

        // Initialize punches if empty (legacy record support)
        if (empty($punches) && $attendance->from_time) {
            $punches[] = [
                'type' => 'in',
                'time' => Carbon::parse($attendance->date . ' ' . $attendance->from_time)->toDateTimeString()
            ];
        }

        $punches[] = [
            'type' => 'out',
            'time' => now()->toDateTimeString(),
            'is_break' => true
        ];

        $attendance->update([
            'current_break_start' => now(),
            'punches' => $punches
        ]);

        $breakStartTimeFormatted = \App\Helpers\TimeHelper::now($attendance->company_id)->format('h:i A');

        // Notify Management Stakeholders (Admins, Branch HR, Managers, Direct Reporting Manager)
        $emp = $attendance->employee ?: Employee::find($attendance->employee_id);
        if ($emp) {
            \App\Services\NotificationService::notifyManagementStakeholders(
                new \App\Notifications\AttendanceEventNotification(
                    'Employee Break Started',
                    "{$emp->name} started a break at " . $breakStartTimeFormatted . ".",
                    $attendance->date,
                    'attendance_event',
                    route('employee-attendances.index', ['date' => $attendance->date])
                ),
                $attendance->company_id,
                $emp->department_id,
                $user->id,
                $emp
            );
        }

        return back()->with('success', 'Break started at ' . $breakStartTimeFormatted);
    }

    /**
     * End a break.
     */
    public function endBreak(Request $request)
    {
        $user = auth()->user();
        if (!$user->employee_id) {
            return back()->with('error', 'No employee profile linked.');
        }

        $attendance = EmployeeAttendance::where('employee_id', $user->employee_id)
            ->where('date', now()->toDateString())
            ->first();

        if (!$attendance || !$attendance->current_break_start) {
            return back()->with('error', 'You are not on a break.');
        }

        $breakStart = $attendance->current_break_start;
        $breakEnd = now();
        $duration = (int) round($breakEnd->diffInMinutes($breakStart, true));

        $punches = $attendance->punches ?: [];
        $punches[] = [
            'type' => 'in',
            'time' => $breakEnd->toDateTimeString(),
            'is_break' => true
        ];

        $history = $attendance->break_history ?: [];
        $history[] = [
            'start' => $breakStart->toDateTimeString(),
            'end' => $breakEnd->toDateTimeString(),
            'duration' => $duration,
        ];

        $maxBreak = Setting::get('max_break_duration', 0, $attendance->company_id);
        $overBreak = ($maxBreak > 0 && $duration > $maxBreak);

        $attendance->update([
            'current_break_start' => null,
            'total_break_minutes' => ($attendance->total_break_minutes ?: 0) + $duration,
            'break_history' => $history,
            'punches' => $punches,
            'reason' => $overBreak ? ($attendance->reason ? $attendance->reason . ' | Over Break' : 'Over Break') : $attendance->reason,
        ]);

        $breakEndTimeFormatted = \App\Helpers\TimeHelper::inTz($breakEnd, $attendance->company_id)->format('h:i A');

        // Notify Management Stakeholders (Admins, Branch HR, Managers, Direct Reporting Manager)
        $emp = $attendance->employee ?: Employee::find($attendance->employee_id);
        if ($emp) {
            $msg = "{$emp->name} resumed work from break at " . $breakEndTimeFormatted . " ({$duration} mins break)";
            if ($overBreak) {
                $msg .= ' [OVER BREAK]';
            }
            $msg .= '.';

            \App\Services\NotificationService::notifyManagementStakeholders(
                new \App\Notifications\AttendanceEventNotification(
                    'Employee Break Ended',
                    $msg,
                    $attendance->date,
                    'attendance_event',
                    route('employee-attendances.index', ['date' => $attendance->date])
                ),
                $attendance->company_id,
                $emp->department_id,
                $user->id,
                $emp
            );
        }

        return back()->with('success', 'Break ended. Duration: ' . $duration . ' minutes.');
    }

    /**
     * Show the form for creating a new resource.
     */
    public function create()
    {
        $user = auth()->user();
        if (!$user->isAdmin() && !$user->hasPermission('manage-attendance')) {
            abort(403, 'Unauthorized.');
        }
        $companies = Company::orderBy('name')->get(['id', 'name']);

        // Fetch dynamic options
        $attendanceOptions = \App\Models\DropdownOption::where('category', 'Attendance Status')
            ->where('is_active', true)
            ->orderBy('sort_order')
            ->pluck('value');

        return \Inertia\Inertia::render('EmployeeAttendance/Create', [
            'branches' => $companies,
            'attendanceOptions' => $attendanceOptions,
        ]);
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(Request $request)
    {
        $user = auth()->user();

        if (!$user->isAdmin() && !$user->isHR() && !$user->hasPermission('manage-attendance')) {
            abort(403, 'Unauthorized. Only admin, HR, and managers (with permission) can create attendance records.');
        }

        $validated = $request->validate([
            'employee_id' => 'required|exists:employees,id',
            'company_id' => 'required|exists:companies,id',
            'date' => 'required|date',
            'attendance' => 'nullable|string',
            'from_time' => 'nullable',
            'to_time' => 'nullable',
            'hours_worked' => 'nullable|numeric',
            'normal_hours' => 'nullable|numeric',
            'ot' => 'nullable|numeric',
            'ot_amt' => 'nullable|numeric',
            'reason' => 'nullable|string|max:2000',
        ]);

        $validated['company_id'] = $validated['company_id'] ?? ($user->employee ? $user->employee->company_id : null);

        // Auto-detect and enforce Weekly Off status
        $employee = Employee::with(['weeklyOffs', 'company'])->findOrFail($validated['employee_id']);
        $weeklyOffService = app(WeeklyOffService::class);
        $hasWorkData = !empty($validated['hours_worked']) ||
            !empty($validated['from_time']) ||
            !empty($validated['to_time']) ||
            ($validated['attendance'] ?? '') === 'Present';

        $storeDate = Carbon::parse($validated['date']);
        $storeRoster = $weeklyOffService->findRosterForEmployeeDate($employee->id, $storeDate);
        if ($weeklyOffService->isWeeklyOff($employee, $storeDate, $storeRoster) && !$hasWorkData) {
            $validated['attendance'] = 'Weekly Off';
            $validated['hours_worked'] = 0;
            $validated['normal_hours'] = 0;
            $validated['ot'] = 0;
            $validated['ot_amt'] = 0;
            $validated['from_time'] = null;
            $validated['to_time'] = null;
        } else {
            // Calculate hours worked if missing but times exist
            if ((empty($validated['hours_worked']) || floatval($validated['hours_worked']) == 0) && !empty($validated['from_time']) && !empty($validated['to_time']) && ($validated['attendance'] ?? '') !== 'Absent') {
                $fromParts = explode(':', $validated['from_time']);
                $toParts = explode(':', $validated['to_time']);
                if (count($fromParts) >= 2 && count($toParts) >= 2) {
                    $fromM = intval($fromParts[0]) * 60 + intval($fromParts[1]);
                    $toM = intval($toParts[0]) * 60 + intval($toParts[1]);
                    $elapsedMins = $toM >= $fromM ? ($toM - $fromM) : (($toM + 1440) - $fromM);
                    $validated['hours_worked'] = round($elapsedMins / 60, 2);
                }
            }

            // Determine normal standard hours
            if (empty($validated['normal_hours']) || floatval($validated['normal_hours']) == 0) {
                $stdHours = $employee->department
                    ? $employee->department->getWorkingHours($validated['company_id'])
                    : Setting::get('standard_working_hours', 9, $validated['company_id'], $employee->department_id);
                $validated['normal_hours'] = floatval($stdHours);
            }

            // Calculate overtime
            $workedHours = floatval($validated['hours_worked'] ?? 0);
            $normalHours = floatval($validated['normal_hours'] ?? 9);
            if (!isset($validated['ot']) || $validated['ot'] === '' || $validated['ot'] === null) {
                $validated['ot'] = $workedHours > $normalHours ? round($workedHours - $normalHours, 3) : 0;
            }

            // Calculate overtime amount
            $otHours = floatval($validated['ot'] ?? 0);
            if ($otHours > 0 && (empty($validated['ot_amt']) || floatval($validated['ot_amt']) == 0)) {
                $calculatedOtRate = app(\App\Services\PayrollService::class)->getOvertimeRate($employee);
                if ($calculatedOtRate > 0) {
                    $validated['ot_amt'] = round($otHours * $calculatedOtRate, 2);
                }
            }
        }

        $attRecord = EmployeeAttendance::create($validated);
        $emp = \App\Models\Employee::find($validated['employee_id']);

        if ($user->employee_id !== (int)$validated['employee_id']) {
            \App\Services\NotificationService::notifyEmployee(
                $validated['employee_id'],
                new \App\Notifications\AttendanceEventNotification(
                    'Attendance Logged',
                    "An attendance record for {$validated['date']} has been recorded by management (" . ($validated['attendance'] ?? 'Updated') . ").",
                    $validated['date'],
                    'attendance_event'
                )
            );
        }

        // Notify Management Stakeholders (Admins, HR, Managers)
        if ($emp) {
            \App\Services\NotificationService::notifyManagementStakeholders(
                new \App\Notifications\AttendanceEventNotification(
                    'Attendance Recorded',
                    "{$user->name} recorded attendance for {$emp->name} on {$validated['date']} (" . ($validated['attendance'] ?? 'Updated') . ").",
                    $validated['date'],
                    'attendance_event'
                ),
                $emp->company_id,
                $emp->department_id,
                $user->id
            );
        }

        return redirect()->route('employee-attendances.index')
            ->with('success', 'Attendance created successfully!');
    }

    /**
     * Display the specified resource.
     */
    public function show(string $id)
    {
        $user = auth()->user();
        $attendance = EmployeeAttendance::with(['employee', 'company'])->findOrFail($id);

        $canViewAny = $user->isAdmin() || $user->isHR() || $user->isManager() || $user->hasPermission('view-attendance') || $user->hasPermission('manage-attendance');
        $userEmpId = \App\Services\EmployeeAuthorizationService::getEmployeeIdForUser($user);
        $isOwner = $userEmpId && (int) $attendance->employee_id === (int) $userEmpId;

        if (!$canViewAny && !$isOwner && !$user->isReportingManagerFor($attendance->employee_id)) {
            abort(403, 'Unauthorized access.');
        }
        if (!$user->isAdmin() && !$isOwner && !$user->canAccessCompany($attendance->company_id) && !$user->isReportingManagerFor($attendance->employee_id)) {
            abort(403, 'Unauthorized access.');
        }
        return \Inertia\Inertia::render('EmployeeAttendance/Show', [
            'attendance' => $attendance,
        ]);
    }

    /**
     * Show the form for editing the specified resource.
     */
    public function edit(string $id)
    {
        $user = auth()->user();
        if (!$user->isAdmin() && !$user->isHR() && !$user->hasPermission('manage-attendance')) {
            abort(403, 'Unauthorized access.');
        }
        $attendance = EmployeeAttendance::with(['employee', 'company'])->findOrFail($id);

        if (!$user->isAdmin() && !$user->canAccessCompany($attendance->company_id) && !$user->isReportingManagerFor($attendance->employee_id)) {
            abort(403, 'Unauthorized access.');
        }

        $compQuery = Company::orderBy('name');
        if (!$user->isAdmin()) {
            $assignedIds = $user->getAssignedCompanyIds();
            if ($assignedIds->isNotEmpty()) {
                $compQuery->whereIn('id', $assignedIds);
            } else {
                $compQuery->whereRaw('1 = 0');
            }
        }
        $companies = $compQuery->get(['id', 'name']);

        $empQuery = Employee::where('company_id', $attendance->company_id)->orderBy('name');
        $employees = $empQuery->get(['id', 'name', 'employee_code']);

        // Fetch dynamic options
        $attendanceOptions = \App\Models\DropdownOption::where('category', 'Attendance Status')
            ->where('is_active', true)
            ->orderBy('sort_order')
            ->pluck('value');

        return \Inertia\Inertia::render('EmployeeAttendance/Edit', [
            'attendance' => $attendance,
            'branches' => $companies,
            'employees' => $employees,
            'attendanceOptions' => $attendanceOptions,
        ]);
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(Request $request, string $id)
    {
        $user = auth()->user();

        // Only admin, HR, and managers holding the manage-attendance permission
        // can update attendance records.
        //
        // This check is deliberately identical to the one in store() so that the
        // two entry points cannot drift apart. It must use the role helpers
        // (isAdmin() / isHR()) rather than reading the legacy users.role
        // column, because a user's role may live solely in the user_roles
        // pivot table.
        if (!$user->isAdmin() && !$user->isHR() && !$user->hasPermission('manage-attendance')) {
            abort(403, 'Unauthorized. Only admin, HR, and managers (with permission) can update attendance records.');
        }

        $attendance = EmployeeAttendance::findOrFail($id);

        // Multi-tenancy check for existing record
        if (!$user->isAdmin() && !$user->canAccessCompany($attendance->company_id) && !$user->isReportingManagerFor($attendance->employee_id)) {
            abort(403, 'Unauthorized access.');
        }

        $validated = $request->validate([
            'employee_id' => 'required|exists:employees,id',
            'company_id' => 'required|exists:companies,id',
            'date' => 'required|date',
            'attendance' => 'nullable|string',
            'from_time' => 'nullable',
            'to_time' => 'nullable',
            'hours_worked' => 'nullable|numeric',
            'normal_hours' => 'nullable|numeric',
            'ot' => 'nullable|numeric',
            'ot_amt' => 'nullable|numeric',
            'reason' => 'nullable|string|max:2000',
        ]);

        // Multi-tenancy check for target company
        if (!$user->isAdmin()) {
            $isSubordinate = !empty($validated['employee_id']) && $user->isReportingManagerFor((int) $validated['employee_id']);
            if (!$user->canAccessCompany($validated['company_id']) && !$isSubordinate) {
                abort(403, 'Unauthorized access to another branch.');
            }
        }

        // Enforce Weekly Off or Leave status (cannot override weekly off or approved leave with other statuses)
        $empForCheck = Employee::with(['weeklyOffs', 'company'])->find($validated['employee_id']);
        if ($empForCheck) {
            $weeklyOffService = app(WeeklyOffService::class);
            $updateDate = Carbon::parse($validated['date']);
            $updateRoster = $weeklyOffService->findRosterForEmployeeDate($empForCheck->id, $updateDate);
            $isWeeklyOff = $weeklyOffService->isWeeklyOff($empForCheck, $updateDate, $updateRoster);
            $isLeave = \App\Models\LeaveRequest::where('employee_id', $empForCheck->id)
                ->where('status', 'approved')
                ->where('start_date', '<=', $validated['date'])
                ->where('end_date', '>=', $validated['date'])
                ->exists();

            $hasWorkData = !empty($validated['hours_worked']) ||
                !empty($validated['from_time']) ||
                !empty($validated['to_time']) ||
                ($validated['attendance'] ?? '') === 'Present';

            if ($isWeeklyOff && !$hasWorkData) {
                $validated['attendance'] = 'Weekly Off';
                $validated['hours_worked'] = 0;
                $validated['normal_hours'] = 0;
                $validated['ot'] = 0;
                $validated['ot_amt'] = 0;
                $validated['from_time'] = null;
                $validated['to_time'] = null;
            } elseif ($isLeave) {
                $validated['attendance'] = 'Leave';
                $validated['hours_worked'] = 0;
                $validated['normal_hours'] = 0;
                $validated['ot'] = 0;
                $validated['ot_amt'] = 0;
                $validated['from_time'] = null;
                $validated['to_time'] = null;
            } elseif (!$isWeeklyOff && !$isLeave) {
                // Calculate hours worked if missing but times exist
                $fromTime = $validated['from_time'] ?? $attendance->from_time;
                $toTime = $validated['to_time'] ?? $attendance->to_time;
                if ((empty($validated['hours_worked']) || floatval($validated['hours_worked']) == 0) && !empty($fromTime) && !empty($toTime) && ($validated['attendance'] ?? $attendance->attendance) !== 'Absent') {
                    $fromParts = explode(':', $fromTime);
                    $toParts = explode(':', $toTime);
                    if (count($fromParts) >= 2 && count($toParts) >= 2) {
                        $fromM = intval($fromParts[0]) * 60 + intval($fromParts[1]);
                        $toM = intval($toParts[0]) * 60 + intval($toParts[1]);
                        $elapsedMins = $toM >= $fromM ? ($toM - $fromM) : (($toM + 1440) - $fromM);
                        $validated['hours_worked'] = round($elapsedMins / 60, 2);
                    }
                }

                // Determine normal standard hours
                $companyId = $validated['company_id'] ?? $attendance->company_id;
                if (empty($validated['normal_hours']) || floatval($validated['normal_hours']) == 0) {
                    $emp = $attendance->employee ?: Employee::find($validated['employee_id'] ?? $attendance->employee_id);
                    $stdHours = $emp && $emp->department
                        ? $emp->department->getWorkingHours($companyId)
                        : Setting::get('standard_working_hours', 9, $companyId, $emp ? $emp->department_id : null);
                    $validated['normal_hours'] = floatval($attendance->normal_hours ?: $stdHours);
                }

                // Calculate overtime
                $workedHours = floatval($validated['hours_worked'] ?? $attendance->hours_worked ?? 0);
                $normalHours = floatval($validated['normal_hours'] ?? $attendance->normal_hours ?? 9);
                if (!isset($validated['ot']) || $validated['ot'] === '' || $validated['ot'] === null) {
                    $validated['ot'] = $workedHours > $normalHours ? round($workedHours - $normalHours, 3) : 0;
                }

                // Calculate overtime amount
                $otHours = floatval($validated['ot'] ?? 0);
                if ($otHours > 0 && (empty($validated['ot_amt']) || floatval($validated['ot_amt']) == 0)) {
                    $emp = $attendance->employee ?: Employee::find($validated['employee_id'] ?? $attendance->employee_id);
                    $calculatedOtRate = $emp ? app(\App\Services\PayrollService::class)->getOvertimeRate($emp) : 0;
                    if ($calculatedOtRate > 0) {
                        $validated['ot_amt'] = round($otHours * $calculatedOtRate, 2);
                    }
                }
            }
        }

        $attendance->update($validated);
        $emp = $attendance->employee ?: \App\Models\Employee::find($attendance->employee_id);

        if ($user->employee_id !== (int)$attendance->employee_id) {
            \App\Services\NotificationService::notifyEmployee(
                $attendance->employee_id,
                new \App\Notifications\AttendanceEventNotification(
                    'Attendance Adjusted',
                    "Your attendance record for {$attendance->date} was updated by management (" . ($attendance->attendance ?? 'Updated') . ").",
                    $attendance->date,
                    'attendance_event'
                )
            );
        }

        // Notify Management Stakeholders (Admins, HR, Managers)
        if ($emp) {
            \App\Services\NotificationService::notifyManagementStakeholders(
                new \App\Notifications\AttendanceEventNotification(
                    'Attendance Adjusted',
                    "{$user->name} adjusted attendance for {$emp->name} on {$attendance->date} (" . ($attendance->attendance ?? 'Updated') . ").",
                    $attendance->date,
                    'attendance_event'
                ),
                $emp->company_id,
                $emp->department_id,
                $user->id
            );
        }

        return redirect()->route('employee-attendances.index')
            ->with('success', 'Attendance updated successfully!');
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy(string $id)
    {
        $user = auth()->user();

        // Only admin and HR can delete attendance records
        if (!$user->isAdmin() && !$user->isHR()) {
            abort(403, 'Unauthorized. Only admin and HR can delete attendance records.');
        }

        $attendance = EmployeeAttendance::findOrFail($id);
        if (!$user->isAdmin() && !$user->canAccessCompany($attendance->company_id)) {
            abort(403, 'Unauthorized access.');
        }
        $attendance->delete();

        return redirect()->route('employee-attendances.index')
            ->with('success', 'Attendance deleted successfully!');
    }

    /**
     * Batch fetch attendances for a company and week.
     */
    public function week(Request $request)
    {
        $company_id = $request->input('company_id');
        $week_start = $request->input('week_start', now()->startOfWeek()->toDateString());
        $companies = Company::orderBy('name')->get(['id', 'name']);

        $employees = [];
        $attendances = [];

        if ($company_id) {
            $employees = Employee::where('company_id', $company_id)->orderBy('name')->get(['id', 'name', 'designation', 'company_id']);
            $attendances = EmployeeAttendance::where('company_id', $company_id)
                ->whereBetween('date', [
                    $week_start,
                    Carbon::parse($week_start)->addDays(6)->toDateString()
                ])->get();
        }

        // Fetch dynamic options
        $attendanceOptions = \App\Models\DropdownOption::where('category', 'Attendance Status')
            ->where('is_active', true)
            ->orderBy('sort_order')
            ->pluck('value');

        $user = auth()->user();
        $companyId = $user->employee_id ? $user->employee->company_id : $company_id;
        $settings = [
            'grace_period_minutes' => Setting::get('clock_in_grace_period', 15, $companyId),
            'company_opening_time' => Setting::get('company_opening_time', '09:30', $companyId),
            'company_closing_time' => Setting::get('company_closing_time', '03:00', $companyId),
            'standard_working_hours' => Setting::get('standard_working_hours', 9, $companyId),
        ];

        return \Inertia\Inertia::render('EmployeeAttendance/Index', [
            'branches' => $companies,
            'employees' => $employees,
            'attendances' => $attendances,
            'initialCompanyId' => $company_id,
            'initialWeekStart' => $week_start,
            'attendanceOptions' => $attendanceOptions,
            'settings' => $settings,
        ]);
    }

    /**
     * Batch store attendances for a week.
     */
    public function batchStore(Request $request)
    {
        $user = auth()->user();

        // Only admin and HR can batch store attendance
        if (!in_array($user->role, ['admin', 'hr'])) {
            abort(403, 'Unauthorized. Only admin and HR can batch store attendance.');
        }

        $validated = $request->validate([
            'attendances' => 'required|array',
            'attendances.*.employee_id' => 'required|exists:employees,id',
            'attendances.*.company_id' => 'required|exists:companies,id',
            'attendances.*.date' => 'required|date',
            'attendances.*.attendance' => 'nullable|string',
            'attendances.*.from_time' => 'nullable',
            'attendances.*.to_time' => 'nullable',
            'attendances.*.hours_worked' => 'nullable',
            'attendances.*.normal_hours' => 'nullable',
            'attendances.*.ot' => 'nullable',
            'attendances.*.ot_amt' => 'nullable',
            'attendances.*.reason' => 'nullable',
        ]);

        $attendances = $validated['attendances'];
        $companyId = $attendances[0]['company_id'] ?? null;

        // Eager-load employees to avoid N+1 queries in the loop
        $employeeIds = collect($attendances)->pluck('employee_id')->unique()->all();
        $employeesMap = Employee::with(['weeklyOffs', 'company'])->whereIn('id', $employeeIds)->get()->keyBy('id');

        // Eager-load shift rosters and existing attendances in bulk to eliminate N+1 queries in loop
        $maxDate = collect($attendances)->pluck('date')->max();
        $rosters = ShiftRoster::whereIn('employee_id', $employeeIds)
            ->where('week_start', '<=', $maxDate)
            ->get()
            ->groupBy('employee_id');

        $dates = collect($attendances)->pluck('date')->unique()->all();
        $minDate = collect($dates)->min();
        $existingAttendances = EmployeeAttendance::whereIn('employee_id', $employeeIds)
            ->whereIn('date', $dates)
            ->get()
            ->groupBy(function ($item) {
                return $item->employee_id . '_' . $item->date;
            });

        // Bulk load approved leaves to prevent N+1 queries in loop
        $leaves = \App\Models\LeaveRequest::whereIn('employee_id', $employeeIds)
            ->where('status', 'approved')
            ->where(function ($query) use ($minDate, $maxDate) {
                $query->whereBetween('start_date', [$minDate, $maxDate])
                    ->orWhereBetween('end_date', [$minDate, $maxDate])
                    ->orWhere(function ($q) use ($minDate, $maxDate) {
                        $q->where('start_date', '<=', $minDate)
                            ->where('end_date', '>=', $maxDate);
                    });
            })
            ->get();

        // Get overtime rate from settings
        $overtimeRate = Setting::get('overtime_rate_multiplier', 1.5, $companyId);
        $weeklyOffService = app(WeeklyOffService::class);
        $rosterDateMap = $weeklyOffService->buildRosterDateMap($employeeIds, $minDate, $maxDate);

        DB::beginTransaction();
        try {
            $now = now();
            $insertData = [];

            foreach ($attendances as $entry) {
                // Skip empty entries
                if (empty($entry['attendance']) && empty($entry['hours_worked'])) {
                    continue;
                }

                $employee = $employeesMap->get($entry['employee_id']);
                $isWeeklyOff = false;
                $isLeave = false;
                if ($employee) {
                    $entryDate = Carbon::parse($entry['date']);
                    $entryRoster = $weeklyOffService->getRosterFromDateMap($employee->id, $entryDate, $rosterDateMap);
                    $isWeeklyOff = $weeklyOffService->isWeeklyOff($employee, $entryDate, $entryRoster);
                    $isLeave = $leaves->contains(function ($leave) use ($entry) {
                        return $leave->employee_id == $entry['employee_id'] &&
                            Carbon::parse($entry['date'])->between($leave->start_date, $leave->end_date);
                    });
                }

                $hasWorkData = !empty($entry['hours_worked']) ||
                    !empty($entry['from_time']) ||
                    !empty($entry['to_time']) ||
                    ($entry['attendance'] ?? '') === 'Present';

                if ($isWeeklyOff && !$hasWorkData) {
                    $entry['attendance'] = 'Weekly Off';
                    $entry['from_time'] = null;
                    $entry['to_time'] = null;
                    $hoursWorked = 0;
                    $normalHours = 0;
                    $otHours = 0;
                    $otAmount = 0;
                    $roster = null;
                } elseif ($isLeave) {
                    $entry['attendance'] = 'Leave';
                    $entry['from_time'] = null;
                    $entry['to_time'] = null;
                    $hoursWorked = 0;
                    $normalHours = 0;
                    $otHours = 0;
                    $otAmount = 0;
                    $roster = null;
                } else {
                    // Fetch rostered shift for this day (from in-memory eager loaded collection)
                    $dayName = Carbon::parse($entry['date'])->format('l');
                    $employeeRosters = $rosters->get($entry['employee_id'], collect());
                    $roster = $employeeRosters
                        ->filter(function ($r) use ($dayName, $entry) {
                            return $r->day === $dayName && $r->week_start <= $entry['date'];
                        })
                        ->sortByDesc('week_start')
                        ->first();

                    // Determine normal hours — prefer entry value (if not empty/0), then roster shift duration, then dept/company setting
                    $empDeptHours = $employee && $employee->department ? $employee->department->getWorkingHours($entry['company_id'] ?? $companyId) : null;
                    $stdHours = $empDeptHours ?? Setting::get('standard_working_hours', 9, $entry['company_id'] ?? $companyId);
                    $normalHours = (!empty($entry['normal_hours']) && $entry['normal_hours'] > 0) ? $entry['normal_hours'] : ($roster ? ($roster->shift_duration ?? $stdHours) : $stdHours);
                    $hoursWorked = $entry['hours_worked'] ?? 0;

                    // Auto-calculate OT Hours: hours worked beyond the standard shift
                    $otHours = $entry['ot'] ?? 0;
                    if ($hoursWorked > 0) {
                        $calculatedOt = $hoursWorked > $normalHours ? round($hoursWorked - $normalHours, 3) : 0;
                        // Ensure OT is recalculated if it doesn't align with current normal hours
                        if ($otHours == 0 || $otHours != $calculatedOt) {
                            $otHours = $calculatedOt;
                        }
                    }

                    // Auto-calculate OT Amount if OT hours exist and Amount is not manually provided
                    $otAmount = $entry['ot_amt'] ?? null;
                    if ($otHours > 0 && empty($otAmount)) {
                        $empForOt = $employee ?? Employee::find($entry['employee_id']);
                        $calculatedOtRate = $empForOt ? app(\App\Services\PayrollService::class)->getOvertimeRate($empForOt) : 0;
                        if ($calculatedOtRate > 0) {
                            $otAmount = $otHours * $calculatedOtRate;
                        }
                    }
                }

                $key = $entry['employee_id'] . '_' . $entry['date'];
                $existing = $existingAttendances->get($key)?->first();

                $entryAttendance = $entry['attendance'] ?? null;
                // If they have worked hours (> 0), default to Present if status is Absent or empty
                if ($hoursWorked > 0 && ($entryAttendance === 'Absent' || empty($entryAttendance))) {
                    $entryAttendance = 'Present';
                }

                if ($existing) {
                    $existing->update([
                        'shift_id' => $roster ? $roster->id : null,
                        'attendance' => $entryAttendance ?? ($hoursWorked > 0 ? 'Present' : null),
                        'from_time' => $entry['from_time'] ?? null,
                        'to_time' => $entry['to_time'] ?? null,
                        'hours_worked' => $hoursWorked,
                        'normal_hours' => $normalHours,
                        'ot' => $otHours,
                        'ot_amt' => $otAmount,
                        'reason' => $entry['reason'] ?? null,
                    ]);
                } else {
                    $insertData[] = [
                        'employee_id' => $entry['employee_id'],
                        'company_id' => $entry['company_id'],
                        'date' => $entry['date'],
                        'shift_id' => $roster ? $roster->id : null,
                        'attendance' => $entryAttendance ?? ($hoursWorked > 0 ? 'Present' : null),
                        'from_time' => $entry['from_time'] ?? null,
                        'to_time' => $entry['to_time'] ?? null,
                        'hours_worked' => $hoursWorked,
                        'normal_hours' => $normalHours,
                        'ot' => $otHours,
                        'ot_amt' => $otAmount,
                        'reason' => $entry['reason'] ?? null,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ];
                }
            }

            if (!empty($insertData)) {
                EmployeeAttendance::insert($insertData);
            }

            DB::commit();
        } catch (\Exception $e) {
            DB::rollBack();
            Log::error('Batch attendance store failed: ' . $e->getMessage());
            return back()->withErrors(['error' => 'Failed to save attendance: ' . $e->getMessage()]);
        }

        return back()->with('success', 'Attendance saved successfully!');
    }
}
