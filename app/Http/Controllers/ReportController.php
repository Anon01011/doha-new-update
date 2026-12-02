<?php

namespace App\Http\Controllers;

use App\Models\Employee;
use App\Models\EmployeeAttendance;
use App\Models\Advance;
use App\Models\LeaveRequest;
use App\Models\SalaryPosting;
use App\Models\Loan;
use App\Models\Training;
use App\Models\Task;
use App\Models\Grievance;
use App\Models\EmployeeEvaluation;
use App\Models\Department;
use App\Models\ExpenseClaim;
use App\Models\ExpenseCategory;
use App\Models\OffboardingRequest;
use App\Models\OffboardingTask;
use App\Models\Company;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Carbon\Carbon;
use Barryvdh\DomPDF\Facade\Pdf;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use App\Models\Setting;
use App\Services\CurrencyService;
use App\Services\WeeklyOffService;

class ReportController extends Controller
{
    public function index()
    {
        return Inertia::render('Reports/Index');
    }

    public function attendance(Request $request)
    {
        $context = $this->buildAttendanceReportContext($request);
        $user = auth()->user();
        $attendances = $context['attendances'];
        $summary = $context['summary'];
        $companyIds = $context['companyIds'];

        $companies = $user->isAdmin()
            ? Company::orderBy('name')->get(['id', 'name'])
            : ($context['accessibleCompanyIds']->isNotEmpty()
                ? Company::withoutGlobalScope('company')->whereIn('id', $context['accessibleCompanyIds'])->orderBy('name')->get(['id', 'name'])
                : collect());

        $employees = $user->isAdmin()
            ? Employee::withoutGlobalScope('company')->orderBy('name')->get(['id', 'name', 'company_id'])
            : Employee::withoutGlobalScope('company')->where(function ($q) use ($user) {
                $assigned = $user->getAssignedCompanyIds();
                $subs = \App\Services\EmployeeAuthorizationService::getSubordinateEmployeeIds($user, true);
                if ($assigned->isNotEmpty()) {
                    $q->whereIn('company_id', $assigned);
                }
                if ($subs->isNotEmpty()) {
                    $q->orWhereIn('id', $subs);
                }
                if ($assigned->isEmpty() && $subs->isEmpty()) {
                    $q->whereRaw('1 = 0');
                }
            })->orderBy('name')->get(['id', 'name', 'company_id']);

        return Inertia::render('Reports/Attendance', [
            'attendances' => $attendances,
            'summary' => $summary,
            'startDate' => $context['startDate'],
            'endDate' => $context['endDate'],
            'companyId' => $context['companyId'],
            'employeeId' => $context['employeeId'],
            'companies' => $companies,
            'employees' => $employees,
            'settings' => [
                'standard_working_hours' => Setting::get('standard_working_hours', 9, !empty($companyIds) ? reset($companyIds) : null)
            ],
        ]);
    }

    public function leave(Request $request)
    {
        $startDate = $request->query('start_date', now()->startOfYear()->toDateString());
        $endDate = $request->query('end_date', now()->endOfYear()->toDateString());
        $status = $request->query('status');
        $leaveTypeId = $request->query('leave_type_id');

        $user = auth()->user();
        $query = LeaveRequest::with(['employee', 'leaveType'])
            ->whereBetween('start_date', [$startDate, $endDate]);

        if (!$user->isAdmin()) {
            $assignedCompanyIds = $user->getAssignedCompanyIds();
            $subordinateIds = \App\Services\EmployeeAuthorizationService::getSubordinateEmployeeIds($user, true);
            $query->where(function ($q) use ($assignedCompanyIds, $subordinateIds) {
                if ($assignedCompanyIds->isNotEmpty()) {
                    $q->whereIn('company_id', $assignedCompanyIds);
                }
                if ($subordinateIds->isNotEmpty()) {
                    $q->orWhereIn('employee_id', $subordinateIds);
                }
            });
        }

        if ($status) {
            $query->where('status', $status);
        }

        if ($leaveTypeId) {
            $query->where('leave_type_id', $leaveTypeId);
        }

        $leaveRequests = $query->orderBy('start_date')->get();

        $summary = [
            'total_requests' => $leaveRequests->count(),
            'pending' => $leaveRequests->where('status', 'pending')->count(),
            'approved' => $leaveRequests->where('status', 'approved')->count(),
            'rejected' => $leaveRequests->where('status', 'rejected')->count(),
            'total_days' => $leaveRequests->sum('days_requested'),
        ];

        return Inertia::render('Reports/Leave', [
            'leaveRequests' => $leaveRequests,
            'summary' => $summary,
            'startDate' => $startDate,
            'endDate' => $endDate,
            'status' => $status,
            'leaveTypeId' => $leaveTypeId,
            'leaveTypes' => \App\Models\LeaveType::orderBy('name')->get(['id', 'name']),
        ]);
    }

    public function salary(Request $request)
    {
        $month = $request->query('month');
        $year = $request->query('year', now()->year);
        $companyId = $request->query('company_id');
        $departmentId = $request->query('department_id');
        $employeeId = $request->query('employee_id');

        $user = auth()->user();
        $query = SalaryPosting::with(['employee.company', 'employee.department'])
            ->where('year', $year);

        $months = [];
        if ($month) {
            $months = is_array($month) ? $month : explode(',', $month);
            $months = array_filter(array_map('intval', $months));
        } else {
            $months = [now()->month];
        }

        if (!empty($months)) {
            $query->whereIn('month', $months);
        }

        $companyIds = [];
        if (!$user->isAdmin()) {
            $companyIds = $user->getAssignedCompanyIds()->all();
            if (!empty($companyIds)) {
                $query->whereHas('employee', function ($q) use ($companyIds) {
                    $q->whereIn('company_id', $companyIds);
                });
            } else {
                $query->whereRaw('1 = 0');
            }
        } elseif (!empty($companyId)) {
            $companyIds = is_array($companyId) ? $companyId : explode(',', $companyId);
            $companyIds = array_filter($companyIds);
            if (!empty($companyIds)) {
                $query->whereHas('employee', function ($q) use ($companyIds) {
                    $q->whereIn('company_id', $companyIds);
                });
            }
        }

        if ($departmentId) {
            $departmentIds = is_array($departmentId) ? $departmentId : explode(',', $departmentId);
            $departmentIds = array_filter($departmentIds);
            if (!empty($departmentIds)) {
                $query->whereHas('employee', function ($q) use ($departmentIds) {
                    $q->whereIn('department_id', $departmentIds);
                });
            }
        }

        if ($employeeId) {
            $employeeIds = is_array($employeeId) ? $employeeId : explode(',', $employeeId);
            $employeeIds = array_filter($employeeIds);
            if (!empty($employeeIds)) {
                $query->whereIn('employee_id', $employeeIds);
            }
        }

        $salaryPostings = $query->orderBy('employee_id')->get();

        $summary = [
            'total_employees' => $salaryPostings->count(),
            'total_basic' => $salaryPostings->sum('basic_salary'),
            'total_allowances' => $salaryPostings->sum(function ($posting) {
                return is_array($posting->allowances) ? array_sum($posting->allowances) : 0;
            }),
            'total_deductions' => $salaryPostings->sum(function ($posting) {
                return is_array($posting->deductions) ? array_sum($posting->deductions) : 0;
            }),
            'total_net_salary' => $salaryPostings->sum('net_salary'),
        ];

        $departments = !empty($companyIds)
            ? Department::whereIn('company_id', $companyIds)->orderBy('name')->get(['id', 'name', 'company_id'])
            : ($user->isAdmin()
                ? Department::orderBy('name')->get(['id', 'name', 'company_id'])
                : collect()
            );

        return Inertia::render('Reports/Salary', [
            'salaryPostings' => $salaryPostings,
            'summary' => $summary,
            'month' => $months,
            'year' => $year,
            'companyId' => $companyId,
            'departmentId' => $departmentId,
            'employeeId' => $employeeId,
            'companies' => $user->isAdmin() ? Company::orderBy('name')->get(['id', 'name']) : [],
            'departments' => $departments,
            'employees' => !empty($companyIds)
                ? Employee::whereIn('company_id', $companyIds)->orderBy('name')->get(['id', 'name', 'company_id'])
                : ($user->isAdmin()
                    ? Employee::orderBy('name')->get(['id', 'name', 'company_id'])
                    : collect()
                ),
        ]);
    }

    public function loan(Request $request)
    {
        $status = $request->query('status');
        $loanType = $request->query('loan_type');
        $companyId = $request->query('company_id');
        $employeeId = $request->query('employee_id');

        $user = auth()->user();
        $query = Loan::with(['employee']);

        $companyIds = [];
        if (!$user->isAdmin()) {
            $companyIds = $user->getAssignedCompanyIds()->all();
            if (!empty($companyIds)) {
                $query->whereHas('employee', function ($q) use ($companyIds) {
                    $q->whereIn('company_id', $companyIds);
                });
            } else {
                $query->whereRaw('1 = 0');
            }
        } elseif (!empty($companyId)) {
            $companyIds = is_array($companyId) ? $companyId : explode(',', $companyId);
            $companyIds = array_filter($companyIds);
            if (!empty($companyIds)) {
                $query->whereHas('employee', function ($q) use ($companyIds) {
                    $q->whereIn('company_id', $companyIds);
                });
            }
        }

        if ($employeeId) {
            $employeeIds = is_array($employeeId) ? $employeeId : explode(',', $employeeId);
            $employeeIds = array_filter($employeeIds);
            if (!empty($employeeIds)) {
                $query->whereIn('employee_id', $employeeIds);
            }
        }

        if ($status) {
            $query->where('status', $status);
        }

        if ($loanType) {
            $query->where('loan_type', $loanType);
        }

        $loans = $query->latest()->get();

        $summary = [
            'total_loans' => $loans->count(),
            'pending' => $loans->where('status', 'pending')->count(),
            'approved' => $loans->where('status', 'approved')->count(),
            'disbursed' => $loans->where('status', 'disbursed')->count(),
            'completed' => $loans->where('status', 'completed')->count(),
            'total_amount' => $loans->sum('amount'),
            'total_outstanding' => $loans->whereIn('status', ['approved', 'disbursed'])->sum('amount'),
        ];

        return Inertia::render('Reports/Loan', [
            'loans' => $loans,
            'summary' => $summary,
            'status' => $status,
            'loanType' => $loanType,
            'companyId' => $companyId,
            'employeeId' => $employeeId,
            'companies' => $user->isAdmin() ? Company::orderBy('name')->get(['id', 'name']) : [],
            'employees' => !empty($companyIds)
                ? Employee::whereIn('company_id', $companyIds)->orderBy('name')->get(['id', 'name', 'company_id'])
                : ($user->isAdmin()
                    ? Employee::orderBy('name')->get(['id', 'name', 'company_id'])
                    : collect()
                ),
        ]);
    }

    public function training(Request $request)
    {
        $status = $request->query('status');
        $category = $request->query('category');

        $user = auth()->user();
        $query = Training::with(['creator', 'assignments']);

        if (!$user->isAdmin()) {
            $assignedIds = $user->getAssignedCompanyIds();
            if ($assignedIds->isNotEmpty()) {
                $query->whereIn('company_id', $assignedIds);
            } else {
                $query->whereRaw('1 = 0');
            }
        }

        if ($status) {
            $query->where('status', $status);
        }

        if ($category) {
            $query->where('category', $category);
        }

        $trainings = $query->latest()->get();

        $summary = [
            'total_trainings' => $trainings->count(),
            'scheduled' => $trainings->where('status', 'scheduled')->count(),
            'ongoing' => $trainings->where('status', 'ongoing')->count(),
            'completed' => $trainings->where('status', 'completed')->count(),
            'total_participants' => $trainings->sum(function ($training) {
                return $training->assignments->count();
            }),
        ];

        return Inertia::render('Reports/Training', [
            'trainings' => $trainings,
            'summary' => $summary,
            'status' => $status,
            'category' => $category,
        ]);
    }

    public function task(Request $request)
    {
        $status = $request->query('status');
        $priority = $request->query('priority');

        $user = auth()->user();
        $query = Task::with(['creator', 'assignments']);

        if (!$user->isAdmin()) {
            $assignedIds = $user->getAssignedCompanyIds();
            if ($assignedIds->isNotEmpty()) {
                $query->whereIn('branch_id', $assignedIds);
            } else {
                $query->whereRaw('1 = 0');
            }
        }

        if ($status) {
            $query->where('status', $status);
        }

        if ($priority) {
            $query->where('priority', $priority);
        }

        $tasks = $query->latest()->get();

        $summary = [
            'total_tasks' => $tasks->count(),
            'pending' => $tasks->where('status', 'pending')->count(),
            'in_progress' => $tasks->where('status', 'in_progress')->count(),
            'completed' => $tasks->where('status', 'completed')->count(),
            'cancelled' => $tasks->where('status', 'cancelled')->count(),
        ];

        return Inertia::render('Reports/Task', [
            'tasks' => $tasks,
            'summary' => $summary,
            'status' => $status,
            'priority' => $priority,
        ]);
    }

    public function grievance(Request $request)
    {
        $status = $request->query('status');
        $priority = $request->query('priority');

        $user = auth()->user();
        $query = Grievance::with(['employee']);

        if (!$user->isAdmin()) {
            $assignedCompanyIds = $user->getAssignedCompanyIds();
            $subordinateIds = \App\Services\EmployeeAuthorizationService::getSubordinateEmployeeIds($user, true);
            $query->where(function ($q) use ($assignedCompanyIds, $subordinateIds) {
                if ($assignedCompanyIds->isNotEmpty()) {
                    $q->whereIn('company_id', $assignedCompanyIds);
                }
                if ($subordinateIds->isNotEmpty()) {
                    $q->orWhereIn('employee_id', $subordinateIds);
                }
            });
        }

        if ($status) {
            $query->where('status', $status);
        }

        if ($priority) {
            $query->where('priority', $priority);
        }

        $grievances = $query->latest()->get();

        $summary = [
            'total_grievances' => $grievances->count(),
            'submitted' => $grievances->where('status', 'submitted')->count(),
            'under_review' => $grievances->where('status', 'under_review')->count(),
            'resolved' => $grievances->where('status', 'resolved')->count(),
            'closed' => $grievances->where('status', 'closed')->count(),
        ];

        return Inertia::render('Reports/Grievance', [
            'grievances' => $grievances,
            'summary' => $summary,
            'status' => $status,
            'priority' => $priority,
        ]);
    }



    public function advance(Request $request)
    {
        $startDate = $request->query('start_date', now()->startOfMonth()->toDateString());
        $endDate = $request->query('end_date', now()->endOfMonth()->toDateString());
        $status = $request->query('status');

        $user = auth()->user();
        $query = Advance::with(['employee'])
            ->whereBetween('request_date', [$startDate, $endDate]);

        if (!$user->isAdmin()) {
            $assignedCompanyIds = $user->getAssignedCompanyIds();
            $subordinateIds = \App\Services\EmployeeAuthorizationService::getSubordinateEmployeeIds($user, true);
            $query->where(function ($q) use ($assignedCompanyIds, $subordinateIds) {
                if ($assignedCompanyIds->isNotEmpty()) {
                    $q->whereIn('company_id', $assignedCompanyIds);
                }
                if ($subordinateIds->isNotEmpty()) {
                    $q->orWhereIn('employee_id', $subordinateIds);
                }
            });
        }

        if ($status) {
            $query->where('status', $status);
        }

        $advances = $query->latest()->get();

        $summary = [
            'total_count' => $advances->count(),
            'total_amount' => $advances->sum('amount'),
            'pending' => $advances->where('status', 'pending')->count(),
            'approved' => $advances->where('status', 'approved')->count(),
            'repaid' => $advances->where('status', 'repaid')->count(),
        ];

        return Inertia::render('Reports/Advance', [
            'advances' => $advances,
            'summary' => $summary,
            'startDate' => $startDate,
            'endDate' => $endDate,
            'status' => $status,
        ]);
    }

    // --- Export Methods ---

    /**
     * Normalize attendance records ensuring work hours, normal hours, OT hours, and OT amount are accurately computed.
     */
    protected function normalizeAttendanceCollection($attendances, $defaultCompanyId = null)
    {
        $payrollService = app(\App\Services\PayrollService::class);
        $cachedOtRates = [];
        $cachedStdHours = [];

        foreach ($attendances as $attendance) {
            $emp = $attendance->employee;
            $companyId = $attendance->company_id ?: $defaultCompanyId;

            // Determine normal standard hours for this record
            if (!empty($attendance->normal_hours) && floatval($attendance->normal_hours) > 0) {
                $stdHours = floatval($attendance->normal_hours);
            } else {
                $cacheKey = ($companyId ?: 0) . '_' . ($emp && $emp->department_id ? $emp->department_id : 0);
                if (!isset($cachedStdHours[$cacheKey])) {
                    $cachedStdHours[$cacheKey] = floatval(
                        $emp && $emp->department
                            ? $emp->department->getWorkingHours($companyId)
                            : Setting::get('standard_working_hours', 9, $companyId, $emp ? $emp->department_id : null)
                    );
                }
                $stdHours = $cachedStdHours[$cacheKey];
                $attendance->normal_hours = $stdHours;
            }

            // Calculate / verify hours worked
            $workedHours = floatval($attendance->hours_worked ?: 0);
            if (($workedHours == 0 || empty($attendance->hours_worked)) && $attendance->from_time && $attendance->to_time && $attendance->attendance !== 'Absent') {
                $fromParts = explode(':', $attendance->from_time);
                $toParts = explode(':', $attendance->to_time);
                if (count($fromParts) >= 2 && count($toParts) >= 2) {
                    $fromM = intval($fromParts[0]) * 60 + intval($fromParts[1]);
                    $toM = intval($toParts[0]) * 60 + intval($toParts[1]);
                    $elapsedMins = $toM >= $fromM ? ($toM - $fromM) : (($toM + 1440) - $fromM);
                    $breakMins = intval($attendance->total_break_minutes ?: 0);
                    $netMins = max(0, $elapsedMins - $breakMins);
                    $workedHours = round($netMins / 60, 2);
                    $attendance->hours_worked = $workedHours;
                }
            }

            // Calculate Overtime (OT)
            $storedOt = floatval($attendance->ot ?: 0);
            $calculatedOt = ($workedHours > $stdHours) ? round($workedHours - $stdHours, 3) : 0;

            // If stored OT is 0 but worked > stdHours, or if stored OT equals full workedHours (legacy bug), use calculated OT
            if (($storedOt == 0 && $calculatedOt > 0) || ($storedOt > 0 && abs($storedOt - $workedHours) < 0.01)) {
                $attendance->ot = $calculatedOt;
            } elseif ($workedHours == 0) {
                $attendance->ot = 0;
            } else {
                $attendance->ot = $storedOt;
            }

            // Calculate Overtime Amount
            $otHours = floatval($attendance->ot ?: 0);
            $storedOtAmt = floatval($attendance->ot_amt ?: 0);
            if ($otHours > 0 && $storedOtAmt == 0 && $emp) {
                if (!isset($cachedOtRates[$emp->id])) {
                    $cachedOtRates[$emp->id] = $payrollService->getOvertimeRate($emp);
                }
                $otRate = $cachedOtRates[$emp->id];
                if ($otRate > 0) {
                    $attendance->ot_amt = round($otHours * $otRate, 2);
                }
            } elseif ($otHours == 0) {
                $attendance->ot_amt = 0;
            }
        }

        return $attendances;
    }

    private function getReportSettings()
    {
        return Setting::pluck('value', 'key')->toArray();
    }

    /**
     * Resolve the company whose currency settings should drive the exported
     * amounts. Every export is company scoped, so the currency has to follow
     * the same scope: the current user's company for non-admins, the filtered
     * company for admins, and the global setting when neither applies.
     *
     * @param  mixed  $companyId
     */
    private function resolveCurrencyCompanyId($companyId = null)
    {
        $user = auth()->user();

        if ($user && !$user->isAdmin()) {
            return $user->getAssignedCompanyIds()->first();
        }

        if (! empty($companyId)) {
            $ids = is_array($companyId) ? $companyId : explode(',', (string) $companyId);
            $ids = array_values(array_filter($ids));

            if (! empty($ids)) {
                return $ids[0];
            }
        }

        return $user && $user->company_id ? $user->company_id : null;
    }

    /**
     * Sanitize spreadsheet cells against formula injection (=, +, -, @, tab, CR)
     * across all worksheets and stream the workbook cleanly as an HTTP download.
     */
    private function downloadSpreadsheetResponse(Spreadsheet $spreadsheet, string $fileName)
    {
        foreach ($spreadsheet->getAllSheets() as $sheet) {
            foreach ($sheet->getCoordinates() as $coordinate) {
                $cell = $sheet->getCell($coordinate);
                $val = $cell->getValue();
                if (is_string($val) && $val !== '' && !is_numeric($val) && preg_match('/^[=+\-@\t\r]/', $val)) {
                    $cell->setValueExplicit("'" . $val, \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING);
                }
            }
        }

        $safeFileName = preg_replace('/[^A-Za-z0-9._-]/', '_', $fileName);
        $writer = new Xlsx($spreadsheet);

        return response()->stream(function () use ($writer) {
            $writer->save('php://output');
        }, 200, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Content-Disposition' => 'attachment; filename="' . $safeFileName . '"',
            'Cache-Control' => 'max-age=0',
        ]);
    }

    /**
     * Build scoped attendance query results, summary stats, and normalized filter inputs
     * shared across the Attendance report view and PDF/Excel exports.
     */
    private function buildAttendanceReportContext(Request $request, bool $withDepartment = false): array
    {
        $startDate = $request->query('start_date') ?: now()->startOfMonth()->toDateString();
        $endDate = $request->query('end_date') ?: now()->endOfMonth()->toDateString();
        $companyId = $request->query('company_id');
        $employeeId = $request->query('employee_id');

        $user = auth()->user();
        $relations = [
            'employee' => function ($q) use ($withDepartment) {
                $q->withoutGlobalScope('company');
                if ($withDepartment) {
                    $q->with('department');
                }
            },
            'company' => fn ($q) => $q->withoutGlobalScope('company'),
        ];

        $query = EmployeeAttendance::withoutGlobalScope('company')
            ->with($relations)
            ->whereBetween('date', [$startDate, $endDate]);

        $requestedCompanyIds = [];
        if (!empty($companyId)) {
            $rawCompanyIds = is_array($companyId) ? $companyId : explode(',', (string) $companyId);
            $requestedCompanyIds = array_values(array_filter($rawCompanyIds));
        }

        $companyIds = [];
        $accessibleCompanyIds = collect();

        if (!$user->isAdmin()) {
            $assignedCompanyIds = $user->getAssignedCompanyIds();
            $subordinateIds = \App\Services\EmployeeAuthorizationService::getSubordinateEmployeeIds($user, true);

            $query->where(function ($q) use ($assignedCompanyIds, $subordinateIds) {
                if ($assignedCompanyIds->isNotEmpty()) {
                    $q->whereIn('company_id', $assignedCompanyIds);
                }
                if ($subordinateIds->isNotEmpty()) {
                    $q->orWhereIn('employee_id', $subordinateIds);
                }
                if ($assignedCompanyIds->isEmpty() && $subordinateIds->isEmpty()) {
                    $q->whereRaw('1 = 0');
                }
            });

            if (!empty($requestedCompanyIds)) {
                $query->whereIn('company_id', $requestedCompanyIds);
            }

            $subordinateCompanyIds = $subordinateIds->isNotEmpty()
                ? Employee::withoutGlobalScope('company')->whereIn('id', $subordinateIds)->pluck('company_id')->filter()
                : collect();
            $accessibleCompanyIds = $assignedCompanyIds->merge($subordinateCompanyIds)->unique()->values();
            $companyIds = !empty($requestedCompanyIds) ? $requestedCompanyIds : $assignedCompanyIds->all();
        } elseif (!empty($requestedCompanyIds)) {
            $companyIds = $requestedCompanyIds;
            $query->whereIn('company_id', $companyIds);
        }

        if ($employeeId) {
            $employeeIds = is_array($employeeId) ? $employeeId : explode(',', (string) $employeeId);
            $employeeIds = array_values(array_filter($employeeIds));
            if (!empty($employeeIds)) {
                $query->whereIn('employee_id', $employeeIds);
            }
        }

        $attendances = $this->normalizeAttendanceCollection(
            $query->orderBy('date')->get(),
            !empty($companyIds) ? reset($companyIds) : null
        );

        $daysCount = ($startDate && $endDate) ? (Carbon::parse($startDate)->diffInDays(Carbon::parse($endDate)) + 1) : 0;

        $summary = [
            'total_days' => $daysCount,
            'total_records' => $attendances->count(),
            'present' => $attendances->whereIn('attendance', ['Present', 'Late'])->count(),
            'late' => $attendances->where('attendance', 'Late')->count(),
            'absent' => $attendances->where('attendance', 'Absent')->count(),
            'leave' => $attendances->whereIn('attendance', ['Leave', 'Sick Leave', 'Annual Leave'])->count(),
            'weekly_off' => $attendances->where('attendance', 'Weekly Off')->count(),
            'half_day' => $attendances->where('attendance', 'Half Day')->count(),
            'total_hours' => round($attendances->sum('hours_worked'), 2),
            'total_ot_hours' => round($attendances->sum('ot'), 2),
            'total_ot_amount' => round($attendances->sum('ot_amt'), 2),
        ];

        return [
            'startDate' => $startDate,
            'endDate' => $endDate,
            'companyId' => $companyId,
            'employeeId' => $employeeId,
            'companyIds' => $companyIds,
            'requestedCompanyIds' => $requestedCompanyIds,
            'accessibleCompanyIds' => $accessibleCompanyIds,
            'attendances' => $attendances,
            'summary' => $summary,
        ];
    }

    /**
     * Safely compute total elapsed, break, and incomplete hours for an attendance record.
     */
    private function computeAttendanceTimeMetrics(EmployeeAttendance $attendance, float $stdHours): array
    {
        $workedHours = floatval($attendance->hours_worked ?: 0);
        $totalHours = 0;
        $elapsedMins = 0;

        if ($attendance->from_time && $attendance->to_time) {
            try {
                $from = Carbon::parse($attendance->from_time);
                $to = Carbon::parse($attendance->to_time);
                $totalHours = round($to->diffInMinutes($from) / 60, 2);
            } catch (\Throwable $e) {
                $totalHours = 0;
            }

            $fromParts = explode(':', (string) $attendance->from_time);
            $toParts = explode(':', (string) $attendance->to_time);
            if (count($fromParts) >= 2 && count($toParts) >= 2) {
                $fromMin = intval($fromParts[0]) * 60 + intval($fromParts[1]);
                $toMin = intval($toParts[0]) * 60 + intval($toParts[1]);
                $elapsedMins = $toMin >= $fromMin ? ($toMin - $fromMin) : (($toMin + 1440) - $fromMin);
            }
        }

        $workedMins = round($workedHours * 60);
        $diffMins = $elapsedMins > $workedMins ? ($elapsedMins - $workedMins) : 0;
        $breakMins = max(intval($attendance->total_break_minutes ?: 0), $diffMins > 2 ? $diffMins : 0);
        $breakHours = round($breakMins / 60, 2);
        $incompleteHours = $workedHours < $stdHours ? round($stdHours - $workedHours, 2) : 0;

        return [
            'workedHours' => $workedHours,
            'totalHours' => $totalHours,
            'breakHours' => $breakHours,
            'incompleteHours' => $incompleteHours,
        ];
    }

    public function attendanceExportPdf(Request $request)
    {
        $context = $this->buildAttendanceReportContext($request);
        $reportType = $request->query('report_type', 'detail');
        $currencyCompanyId = $this->resolveCurrencyCompanyId($context['companyId']);

        $pdf = Pdf::loadView('reports.attendance', [
            'attendances' => $context['attendances'],
            'summary' => $context['summary'],
            'startDate' => $context['startDate'],
            'endDate' => $context['endDate'],
            'reportType' => $reportType,
            'settings' => $this->getReportSettings(),
            'currencyCode' => CurrencyService::code($currencyCompanyId),
            'currencySymbol' => CurrencyService::symbol($currencyCompanyId),
            'currencyLabel' => CurrencyService::label($currencyCompanyId),
        ]);

        return $pdf->download($reportType . '_report_' . now()->format('YmdHis') . '.pdf');
    }

    public function attendanceExportExcel(Request $request)
    {
        $context = $this->buildAttendanceReportContext($request, true);
        $startDate = $context['startDate'];
        $endDate = $context['endDate'];
        $employeeId = $context['employeeId'];
        $requestedCompanyIds = $context['requestedCompanyIds'];
        $attendances = $context['attendances'];
        $reportType = $request->query('report_type', 'detail');

        $user = auth()->user();
        $spreadsheet = new Spreadsheet();

        if ($reportType === 'overtime') {
            $sheet = $spreadsheet->getActiveSheet();
            $sheet->setTitle('Overtime Report');
            $headers = ['Date', 'Employee ID', 'Employee Name', 'Company', 'Normal Hours', 'Actual Hours', 'OT Hours', 'OT Rate', 'OT Amount'];
            foreach ($headers as $key => $header) {
                $colLetter = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($key + 1);
                $sheet->setCellValue($colLetter . '1', $header);
            }

            $row = 2;
            foreach ($attendances->where('ot', '>', 0) as $attendance) {
                $sheet->setCellValue('A' . $row, $attendance->date);
                $sheet->setCellValue('B' . $row, $attendance->employee?->employee_code ?? '-');
                $sheet->setCellValue('C' . $row, $attendance->employee?->name ?? 'Unknown');
                $sheet->setCellValue('D' . $row, $attendance->company?->name ?? '-');
                $sheet->setCellValue('E' . $row, $attendance->normal_hours ?: 8);
                $sheet->setCellValue('F' . $row, $attendance->hours_worked);
                $sheet->setCellValue('G' . $row, $attendance->ot);
                $sheet->setCellValue('H' . $row, Setting::get('overtime_rate_multiplier', 1.5, $attendance->company_id));
                $sheet->setCellValue('I' . $row, $attendance->ot_amt);
                $row++;
            }

            // Style Overtime Report
            $lastRow = $row - 1;
            $totalCols = count($headers);
            $lastColLetter = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($totalCols);

            $sheet->getStyle('A1:' . $lastColLetter . '1')->applyFromArray([
                'font' => ['bold' => true, 'color' => ['rgb' => 'FFFFFF'], 'size' => 10],
                'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => '1E293B']],
                'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER, 'vertical' => Alignment::VERTICAL_CENTER, 'wrapText' => true],
            ]);
            $sheet->getRowDimension(1)->setRowHeight(32);

            if ($lastRow >= 2) {
                $sheet->getStyle('A1:' . $lastColLetter . $lastRow)->applyFromArray([
                    'borders' => ['allBorders' => ['borderStyle' => Border::BORDER_THIN, 'color' => ['rgb' => 'E2E8F0']]],
                ]);
                for ($r = 2; $r <= $lastRow; $r++) {
                    $sheet->getRowDimension($r)->setRowHeight(22);
                    if ($r % 2 === 0) {
                        $sheet->getStyle('A' . $r . ':' . $lastColLetter . $r)->applyFromArray([
                            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => 'F8FAFC']],
                        ]);
                    }
                }
                $centerCols = ['A', 'B'];
                $rightCols = ['E', 'F', 'G', 'H', 'I'];
                foreach ($centerCols as $col) {
                    $sheet->getStyle($col . '2:' . $col . $lastRow)->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
                }
                foreach ($rightCols as $col) {
                    $sheet->getStyle($col . '2:' . $col . $lastRow)->getAlignment()->setHorizontal(Alignment::HORIZONTAL_RIGHT);
                }
            }
            for ($i = 1; $i <= $totalCols; $i++) {
                $colLetter = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($i);
                $sheet->getColumnDimension($colLetter)->setAutoSize(true);
            }
        } else {
            // Eager load employees that match current filter (avoid N+1)
            $employeeQuery = Employee::withoutGlobalScope('company')->with([
                'weeklyOffs',
                'company' => fn ($q) => $q->withoutGlobalScope('company'),
                'department' => fn ($q) => $q->withoutGlobalScope('company'),
            ]);
            if (!$user->isAdmin()) {
                $assigned = $user->getAssignedCompanyIds();
                $subs = \App\Services\EmployeeAuthorizationService::getSubordinateEmployeeIds($user, true);
                $employeeQuery->where(function ($q) use ($assigned, $subs) {
                    if ($assigned->isNotEmpty()) {
                        $q->whereIn('company_id', $assigned);
                    }
                    if ($subs->isNotEmpty()) {
                        $q->orWhereIn('id', $subs);
                    }
                    if ($assigned->isEmpty() && $subs->isEmpty()) {
                        $q->whereRaw('1 = 0');
                    }
                });
                if (!empty($requestedCompanyIds)) {
                    $employeeQuery->whereIn('company_id', $requestedCompanyIds);
                }
            } elseif (!empty($requestedCompanyIds)) {
                $employeeQuery->whereIn('company_id', $requestedCompanyIds);
            }
            if ($employeeId) {
                $employeeIds = is_array($employeeId) ? $employeeId : explode(',', (string) $employeeId);
                $employeeIds = array_values(array_filter($employeeIds));
                if (!empty($employeeIds)) {
                    $employeeQuery->whereIn('id', $employeeIds);
                }
            }
            $employeesList = $employeeQuery->orderBy('name')->get();

            $weeklyOffService = new WeeklyOffService();
            $weeklyOffMap = $weeklyOffService->buildWeeklyOffMap($employeesList);

            $attendanceMap = [];
            foreach ($attendances as $att) {
                $attendanceMap[$att->employee_id][$att->date] = $att;
            }

            $start = Carbon::parse($startDate);
            $end = Carbon::parse($endDate);

            $dates = [];
            for ($date = $start->copy(); $date->lte($end); $date->addDay()) {
                $dates[] = $date->toDateString();
            }

            // ----------------------------------------------------
            // SHEET 1: Attendance Detail Report
            // ----------------------------------------------------
            $sheet1 = $spreadsheet->getActiveSheet();
            $sheet1->setTitle('Attendance Detail Report');

            $headers1 = [
                'Date',
                'Day',
                'shift hours eg branch hours',
                'Employee ID',
                'Employee Name',
                'branch',
                'Department',
                'Hours Worked',
                'OT Hours',
                'check in',
                'check out',
                'Total hours',
                'break hours',
                'overtime',
                'incomplete h',
                'Status'
            ];

            foreach ($headers1 as $key => $header) {
                $colLetter = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($key + 1);
                $sheet1->setCellValue($colLetter . '1', $header);
            }

            $row1 = 2;
            foreach ($attendances as $attendance) {
                $dayOfWeek = strtoupper(Carbon::parse($attendance->date)->format('l'));
                $emp = $attendance->employee;
                $stdHours = floatval($attendance->normal_hours ?: ($emp && $emp->department ? $emp->department->getWorkingHours($attendance->company_id) : Setting::get('standard_working_hours', 9, $attendance->company_id, $emp ? $emp->department_id : null)));
                $metrics = $this->computeAttendanceTimeMetrics($attendance, $stdHours);
                $workedHours = $metrics['workedHours'];
                $otHours = floatval($attendance->ot ?: 0);
                $totalHours = $metrics['totalHours'];
                $breakHours = $metrics['breakHours'];
                $incompleteHours = $metrics['incompleteHours'];

                // Status mapping
                $rawStatus = $attendance->attendance;
                $statusDisplay = $rawStatus;
                if (stripos($rawStatus, 'leave') !== false) {
                    $statusDisplay = 'Leave';
                } elseif (stripos($rawStatus, 'off') !== false || stripos($rawStatus, 'weekly') !== false) {
                    $statusDisplay = 'Weekoff';
                } else {
                    if ($workedHours > 0 && $workedHours < $stdHours) {
                        $statusDisplay = 'Incomplete';
                    } elseif ($workedHours >= $stdHours) {
                        $statusDisplay = 'Present';
                    } else {
                        $statusDisplay = $rawStatus ?: 'Absent';
                    }
                }

                $sheet1->setCellValue('A' . $row1, $attendance->date);
                $sheet1->setCellValue('B' . $row1, $dayOfWeek);
                $sheet1->setCellValue('C' . $row1, floatval($stdHours));
                $sheet1->setCellValue('D' . $row1, $attendance->employee?->employee_code ?? '-');
                $sheet1->setCellValue('E' . $row1, $attendance->employee?->name ?? 'Unknown');
                $sheet1->setCellValue('F' . $row1, $attendance->company?->name ?? '-');
                $sheet1->setCellValue('G' . $row1, $attendance->employee?->department?->name ?? '-');
                $sheet1->setCellValue('H' . $row1, $workedHours);
                $sheet1->setCellValue('I' . $row1, $otHours);
                $sheet1->setCellValue('J' . $row1, $attendance->from_time ?: '');
                $sheet1->setCellValue('K' . $row1, $attendance->to_time ?: '');
                $sheet1->setCellValue('L' . $row1, $totalHours ?: '');
                $sheet1->setCellValue('M' . $row1, $breakHours ?: '');
                $sheet1->setCellValue('N' . $row1, $otHours ?: '');
                $sheet1->setCellValue('O' . $row1, $incompleteHours ?: '');
                $sheet1->setCellValue('P' . $row1, $statusDisplay);

                // Apply status color styling
                $statusStyle = [];
                if ($statusDisplay === 'Present') {
                    $statusStyle = [
                        'font' => ['color' => ['rgb' => '166534'], 'bold' => true],
                        'fill' => [
                            'fillType' => Fill::FILL_SOLID,
                            'startColor' => ['rgb' => 'DCFCE7'],
                        ],
                    ];
                } elseif ($statusDisplay === 'Incomplete') {
                    $statusStyle = [
                        'font' => ['color' => ['rgb' => '9A3412'], 'bold' => true],
                        'fill' => [
                            'fillType' => Fill::FILL_SOLID,
                            'startColor' => ['rgb' => 'FFEDD5'],
                        ],
                    ];
                } elseif ($statusDisplay === 'Leave') {
                    $statusStyle = [
                        'font' => ['color' => ['rgb' => '1E40AF'], 'bold' => true],
                        'fill' => [
                            'fillType' => Fill::FILL_SOLID,
                            'startColor' => ['rgb' => 'DBEAFE'],
                        ],
                    ];
                } elseif ($statusDisplay === 'Weekoff') {
                    $statusStyle = [
                        'font' => ['color' => ['rgb' => '374151'], 'bold' => true],
                        'fill' => [
                            'fillType' => Fill::FILL_SOLID,
                            'startColor' => ['rgb' => 'F3F4F6'],
                        ],
                    ];
                } elseif ($statusDisplay === 'Absent') {
                    $statusStyle = [
                        'font' => ['color' => ['rgb' => '991B1B'], 'bold' => true],
                        'fill' => [
                            'fillType' => Fill::FILL_SOLID,
                            'startColor' => ['rgb' => 'FEE2E2'],
                        ],
                    ];
                }

                if (!empty($statusStyle)) {
                    $sheet1->getStyle('P' . $row1)->applyFromArray($statusStyle);
                }

                $row1++;
            }

            // Style Sheet 1
            $lastRow1 = $row1 - 1;
            $totalCols1 = count($headers1);
            $lastColLetter1 = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($totalCols1);

            $sheet1->getStyle('A1:' . $lastColLetter1 . '1')->applyFromArray([
                'font' => ['bold' => true, 'color' => ['rgb' => 'FFFFFF'], 'size' => 10],
                'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => '1E293B']],
                'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER, 'vertical' => Alignment::VERTICAL_CENTER, 'wrapText' => true],
            ]);
            $sheet1->getRowDimension(1)->setRowHeight(32);

            if ($lastRow1 >= 2) {
                $sheet1->getStyle('A1:' . $lastColLetter1 . $lastRow1)->applyFromArray([
                    'borders' => ['allBorders' => ['borderStyle' => Border::BORDER_THIN, 'color' => ['rgb' => 'E2E8F0']]],
                ]);
                for ($r = 2; $r <= $lastRow1; $r++) {
                    $sheet1->getRowDimension($r)->setRowHeight(22);
                    if ($r % 2 === 0) {
                        $sheet1->getStyle('A' . $r . ':' . $lastColLetter1 . $r)->applyFromArray([
                            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => 'F8FAFC']],
                        ]);
                    }
                }
                $centerCols1 = ['A', 'B', 'D', 'J', 'K', 'P'];
                $rightCols1 = ['C', 'H', 'I', 'L', 'M', 'N', 'O'];
                foreach ($centerCols1 as $col) {
                    $sheet1->getStyle($col . '2:' . $col . $lastRow1)->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
                }
                foreach ($rightCols1 as $col) {
                    $sheet1->getStyle($col . '2:' . $col . $lastRow1)->getAlignment()->setHorizontal(Alignment::HORIZONTAL_RIGHT);
                }
            }
            for ($i = 1; $i <= $totalCols1; $i++) {
                $colLetter = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($i);
                $sheet1->getColumnDimension($colLetter)->setAutoSize(true);
            }

            // ----------------------------------------------------
            // SHEET 2: Attendance Summary report
            // ----------------------------------------------------
            $sheet2 = $spreadsheet->createSheet();
            $sheet2->setTitle('Attendance Summary report');

            $headers2 = ['Employee ID', 'Employee Name', 'branch', 'Department'];
            foreach ($dates as $dateStr) {
                $headers2[] = Carbon::parse($dateStr)->format('d-M');
            }
            $summaryHeaders = [
                'Total worked hours',
                'Total Overtime',
                'total incomplete Hour',
                'Total Break Hours',
                'Total',
                'TOTAL ABSENT HRS',
                'TOTAL PL HRS',
                'TOTAL UL HRS',
                'TOTAL WO'
            ];
            foreach ($summaryHeaders as $sh) {
                $headers2[] = $sh;
            }

            foreach ($headers2 as $key => $header) {
                $colLetter = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($key + 1);
                $sheet2->setCellValue($colLetter . '1', $header);
            }

            $row2 = 2;
            foreach ($employeesList as $emp) {
                $sheet2->setCellValue('A' . $row2, $emp->employee_code ?? '-');
                $sheet2->setCellValue('B' . $row2, $emp->name);
                $sheet2->setCellValue('C' . $row2, $emp->company->name ?? '-');
                $sheet2->setCellValue('D' . $row2, $emp->department->name ?? '-');

                $totalWorkedHours = 0;
                $totalOvertime = 0;
                $totalIncompleteHours = 0;
                $totalBreakHours = 0;

                $presentDays = 0;
                $absentDays = 0;
                $paidLeaveDays = 0;
                $unpaidLeaveDays = 0;
                $weeklyOffDays = 0;

                $colIdx = 5;
                foreach ($dates as $dateStr) {
                    $cellVal = '';
                    $stdHours = $emp->department ? $emp->department->getWorkingHours($emp->company_id) : Setting::get('standard_working_hours', 9, $emp->company_id, $emp->department_id);

                    $attendance = $attendanceMap[$emp->id][$dateStr] ?? null;
                    if ($attendance) {
                        $stdHours = floatval($attendance->normal_hours ?: $stdHours);
                        $metrics = $this->computeAttendanceTimeMetrics($attendance, $stdHours);
                        $workedHours = $metrics['workedHours'];
                        $otHours = floatval($attendance->ot ?: 0);
                        $breakHours = $metrics['breakHours'];
                        $incompleteHours = $metrics['incompleteHours'];

                        $totalWorkedHours += $workedHours;
                        $totalOvertime += $otHours;
                        $totalIncompleteHours += $incompleteHours;
                        $totalBreakHours += $breakHours;

                        $rawStatus = $attendance->attendance;
                        if (stripos($rawStatus, 'leave') !== false) {
                            if (stripos($rawStatus, 'unpaid') !== false) {
                                $cellVal = 'UL';
                                $unpaidLeaveDays++;
                            } else {
                                $cellVal = 'PL';
                                $paidLeaveDays++;
                            }
                        } elseif (stripos($rawStatus, 'off') !== false || stripos($rawStatus, 'weekly') !== false) {
                            $cellVal = 'WO';
                            $weeklyOffDays++;
                        } else {
                            if ($workedHours > 0) {
                                $cellVal = floatval($workedHours);
                                $presentDays++;
                            } else {
                                $cellVal = 'AB';
                                $absentDays++;
                            }
                        }
                    } else {
                        $isWO = $weeklyOffService->isWeeklyOffFromMap($emp->id, $dateStr, $weeklyOffMap);
                        if ($isWO) {
                            $cellVal = 'WO';
                            $weeklyOffDays++;
                        } else {
                            $cellVal = 'AB';
                            $absentDays++;
                        }
                    }

                    $colLetter = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($colIdx);
                    $sheet2->setCellValue($colLetter . $row2, $cellVal);

                    if ($cellVal === 'WO') {
                        $sheet2->getStyle($colLetter . $row2)->applyFromArray([
                            'font' => ['color' => ['rgb' => '475569'], 'bold' => true],
                            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => 'F3F4F6']]
                        ]);
                    } elseif ($cellVal === 'PL' || $cellVal === 'UL') {
                        $sheet2->getStyle($colLetter . $row2)->applyFromArray([
                            'font' => ['color' => ['rgb' => '1E40AF'], 'bold' => true],
                            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => 'DBEAFE']]
                        ]);
                    } elseif ($cellVal === 'AB') {
                        $sheet2->getStyle($colLetter . $row2)->applyFromArray([
                            'font' => ['color' => ['rgb' => '991B1B'], 'bold' => true],
                            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => 'FEE2E2']]
                        ]);
                    }

                    $colIdx++;
                }

                $empStdHours = $emp->department ? $emp->department->getWorkingHours($emp->company_id) : Setting::get('standard_working_hours', 9, $emp->company_id, $emp->department_id);
                $sheet2->setCellValue(\PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($colIdx) . $row2, floatval($totalWorkedHours));
                $sheet2->setCellValue(\PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($colIdx + 1) . $row2, floatval($totalOvertime));
                $sheet2->setCellValue(\PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($colIdx + 2) . $row2, floatval($totalIncompleteHours));
                $sheet2->setCellValue(\PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($colIdx + 3) . $row2, floatval($totalBreakHours));
                $sheet2->setCellValue(\PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($colIdx + 4) . $row2, intval($presentDays));
                $sheet2->setCellValue(\PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($colIdx + 5) . $row2, floatval($absentDays * $empStdHours));
                $sheet2->setCellValue(\PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($colIdx + 6) . $row2, floatval($paidLeaveDays * $empStdHours));
                $sheet2->setCellValue(\PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($colIdx + 7) . $row2, floatval($unpaidLeaveDays * $empStdHours));
                $sheet2->setCellValue(\PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($colIdx + 8) . $row2, intval($weeklyOffDays));

                $row2++;
            }

            // Style Sheet 2
            $lastRow2 = $row2 - 1;
            $totalCols2 = count($headers2);
            $lastColLetter2 = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($totalCols2);

            $sheet2->getStyle('A1:' . $lastColLetter2 . '1')->applyFromArray([
                'font' => ['bold' => true, 'color' => ['rgb' => 'FFFFFF'], 'size' => 10],
                'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => '1E293B']],
                'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER, 'vertical' => Alignment::VERTICAL_CENTER, 'wrapText' => true],
            ]);
            $sheet2->getRowDimension(1)->setRowHeight(32);

            if ($lastRow2 >= 2) {
                $sheet2->getStyle('A1:' . $lastColLetter2 . $lastRow2)->applyFromArray([
                    'borders' => ['allBorders' => ['borderStyle' => Border::BORDER_THIN, 'color' => ['rgb' => 'E2E8F0']]],
                ]);
                for ($r = 2; $r <= $lastRow2; $r++) {
                    $sheet2->getRowDimension($r)->setRowHeight(22);
                    if ($r % 2 === 0) {
                        $sheet2->getStyle('A' . $r . ':D' . $r)->applyFromArray([
                            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => 'F8FAFC']],
                        ]);
                        $startSumCol = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($colIdx);
                        $sheet2->getStyle($startSumCol . $r . ':' . $lastColLetter2 . $r)->applyFromArray([
                            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => 'F8FAFC']],
                        ]);
                    }
                }

                $sheet2->getStyle('A2:A' . $lastRow2)->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
                $sheet2->getStyle('B2:D' . $lastRow2)->getAlignment()->setHorizontal(Alignment::HORIZONTAL_LEFT);
                $startSumCol = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex(5);
                $sheet2->getStyle($startSumCol . '2:' . $lastColLetter2 . $lastRow2)->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
            }

            for ($i = 1; $i <= $totalCols2; $i++) {
                $colLetter = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($i);
                $sheet2->getColumnDimension($colLetter)->setAutoSize(true);
            }

            // Legend / Key at the bottom
            $legendRow2 = $lastRow2 + 3;
            $sheet2->setCellValue('A' . $legendRow2, 'Legend / Key:');
            $sheet2->getStyle('A' . $legendRow2)->getFont()->setBold(true);
            $sheet2->setCellValue('B' . $legendRow2, 'PL: Paid Leave  |  UL: Unpaid Leave  |  WO: Weekly Off  |  AB: Absent');
            $sheet2->getStyle('B' . $legendRow2)->getFont()->setItalic(true);

            // ----------------------------------------------------
            // SHEET 3: Attendance Status
            // ----------------------------------------------------
            $sheet3 = $spreadsheet->createSheet();
            $sheet3->setTitle('Attendance Status');

            $headers3 = ['Employee ID', 'Employee Name', 'branch', 'Department'];
            foreach ($dates as $dateStr) {
                $headers3[] = Carbon::parse($dateStr)->format('d-M');
            }
            $statusHeaders = [
                'Total present days',
                'Total incomplete days',
                'Total absent days',
                'Total leave days',
                'Total weekly off days'
            ];
            foreach ($statusHeaders as $sh) {
                $headers3[] = $sh;
            }

            foreach ($headers3 as $key => $header) {
                $colLetter = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($key + 1);
                $sheet3->setCellValue($colLetter . '1', $header);
            }

            $row3 = 2;
            foreach ($employeesList as $emp) {
                $sheet3->setCellValue('A' . $row3, $emp->employee_code ?? '-');
                $sheet3->setCellValue('B' . $row3, $emp->name);
                $sheet3->setCellValue('C' . $row3, $emp->company->name ?? '-');
                $sheet3->setCellValue('D' . $row3, $emp->department->name ?? '-');

                $presentDays = 0;
                $incompleteDays = 0;
                $absentDays = 0;
                $leaveDays = 0;
                $weeklyOffDays = 0;

                $colIdx = 5;
                foreach ($dates as $dateStr) {
                    $cellVal = '';
                    $stdHours = $emp->department ? $emp->department->getWorkingHours($emp->company_id) : Setting::get('standard_working_hours', 9, $emp->company_id, $emp->department_id);

                    $attendance = $attendanceMap[$emp->id][$dateStr] ?? null;
                    if ($attendance) {
                        $stdHours = $attendance->normal_hours ?: $stdHours;
                        $workedHours = floatval($attendance->hours_worked ?: 0);
                        $rawStatus = $attendance->attendance;

                        if (stripos($rawStatus, 'leave') !== false) {
                            $cellVal = 'PL';
                            $leaveDays++;
                        } elseif (stripos($rawStatus, 'off') !== false || stripos($rawStatus, 'weekly') !== false) {
                            $cellVal = 'WO';
                            $weeklyOffDays++;
                        } else {
                            if ($workedHours > 0 && $workedHours < $stdHours) {
                                $cellVal = 'INC';
                                $incompleteDays++;
                            } elseif ($workedHours >= $stdHours) {
                                $cellVal = 'P';
                                $presentDays++;
                            } else {
                                $cellVal = 'AB';
                                $absentDays++;
                            }
                        }
                    } else {
                        $isWO = $weeklyOffService->isWeeklyOffFromMap($emp->id, $dateStr, $weeklyOffMap);
                        if ($isWO) {
                            $cellVal = 'WO';
                            $weeklyOffDays++;
                        } else {
                            $cellVal = 'AB';
                            $absentDays++;
                        }
                    }

                    $colLetter = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($colIdx);
                    $sheet3->setCellValue($colLetter . $row3, $cellVal);

                    if ($cellVal === 'P') {
                        $sheet3->getStyle($colLetter . $row3)->applyFromArray([
                            'font' => ['color' => ['rgb' => '166534'], 'bold' => true],
                            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => 'DCFCE7']]
                        ]);
                    } elseif ($cellVal === 'INC') {
                        $sheet3->getStyle($colLetter . $row3)->applyFromArray([
                            'font' => ['color' => ['rgb' => '9A3412'], 'bold' => true],
                            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => 'FFEDD5']]
                        ]);
                    } elseif ($cellVal === 'PL') {
                        $sheet3->getStyle($colLetter . $row3)->applyFromArray([
                            'font' => ['color' => ['rgb' => '1E40AF'], 'bold' => true],
                            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => 'DBEAFE']]
                        ]);
                    } elseif ($cellVal === 'WO') {
                        $sheet3->getStyle($colLetter . $row3)->applyFromArray([
                            'font' => ['color' => ['rgb' => '374151'], 'bold' => true],
                            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => 'F3F4F6']]
                        ]);
                    } elseif ($cellVal === 'AB') {
                        $sheet3->getStyle($colLetter . $row3)->applyFromArray([
                            'font' => ['color' => ['rgb' => '991B1B'], 'bold' => true],
                            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => 'FEE2E2']]
                        ]);
                    }

                    $colIdx++;
                }

                $sheet3->setCellValue(\PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($colIdx) . $row3, intval($presentDays));
                $sheet3->setCellValue(\PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($colIdx + 1) . $row3, intval($incompleteDays));
                $sheet3->setCellValue(\PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($colIdx + 2) . $row3, intval($absentDays));
                $sheet3->setCellValue(\PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($colIdx + 3) . $row3, intval($leaveDays));
                $sheet3->setCellValue(\PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($colIdx + 4) . $row3, intval($weeklyOffDays));

                $row3++;
            }

            // Style Sheet 3
            $lastRow3 = $row3 - 1;
            $totalCols3 = count($headers3);
            $lastColLetter3 = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($totalCols3);

            $sheet3->getStyle('A1:' . $lastColLetter3 . '1')->applyFromArray([
                'font' => ['bold' => true, 'color' => ['rgb' => 'FFFFFF'], 'size' => 10],
                'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => '1E293B']],
                'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER, 'vertical' => Alignment::VERTICAL_CENTER, 'wrapText' => true],
            ]);
            $sheet3->getRowDimension(1)->setRowHeight(32);

            if ($lastRow3 >= 2) {
                $sheet3->getStyle('A1:' . $lastColLetter3 . $lastRow3)->applyFromArray([
                    'borders' => ['allBorders' => ['borderStyle' => Border::BORDER_THIN, 'color' => ['rgb' => 'E2E8F0']]],
                ]);
                for ($r = 2; $r <= $lastRow3; $r++) {
                    $sheet3->getRowDimension($r)->setRowHeight(22);
                    if ($r % 2 === 0) {
                        $sheet3->getStyle('A' . $r . ':D' . $r)->applyFromArray([
                            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => 'F8FAFC']],
                        ]);
                        $startSumCol3 = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($colIdx);
                        $sheet3->getStyle($startSumCol3 . $r . ':' . $lastColLetter3 . $r)->applyFromArray([
                            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => 'F8FAFC']],
                        ]);
                    }
                }

                $sheet3->getStyle('A2:A' . $lastRow3)->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
                $sheet3->getStyle('B2:D' . $lastRow3)->getAlignment()->setHorizontal(Alignment::HORIZONTAL_LEFT);
                $startSumCol3 = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex(5);
                $sheet3->getStyle($startSumCol3 . '2:' . $lastColLetter3 . $lastRow3)->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
            }

            for ($i = 1; $i <= $totalCols3; $i++) {
                $colLetter = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($i);
                $sheet3->getColumnDimension($colLetter)->setAutoSize(true);
            }

            // Legend / Key at the bottom
            $legendRow3 = $lastRow3 + 3;
            $sheet3->setCellValue('A' . $legendRow3, 'Legend / Key:');
            $sheet3->getStyle('A' . $legendRow3)->getFont()->setBold(true);
            $sheet3->setCellValue('B' . $legendRow3, 'P: Present  |  INC: Incomplete  |  PL: Paid Leave  |  WO: Weekly Off  |  AB: Absent');
            $sheet3->getStyle('B' . $legendRow3)->getFont()->setItalic(true);

            $spreadsheet->setActiveSheetIndex(0);
        }

        $fileName = $reportType . '_report_' . now()->format('YmdHis') . '.xlsx';

        return $this->downloadSpreadsheetResponse($spreadsheet, $fileName);
    }

    public function leaveExportPdf(Request $request)
    {
        $startDate = $request->query('start_date');
        $endDate = $request->query('end_date');
        $status = $request->query('status');
        $leaveTypeId = $request->query('leave_type_id');

        $user = auth()->user();
        $query = LeaveRequest::with(['employee', 'leaveType'])
            ->whereBetween('start_date', [$startDate, $endDate]);

        if (!$user->isAdmin()) {
            $assignedCompanyIds = $user->getAssignedCompanyIds();
            $subordinateIds = \App\Services\EmployeeAuthorizationService::getSubordinateEmployeeIds($user, true);
            $query->where(function ($q) use ($assignedCompanyIds, $subordinateIds) {
                if ($assignedCompanyIds->isNotEmpty()) {
                    $q->whereIn('company_id', $assignedCompanyIds);
                }
                if ($subordinateIds->isNotEmpty()) {
                    $q->orWhereIn('employee_id', $subordinateIds);
                }
            });
        }

        if ($status) {
            $query->where('status', $status);
        }
        if ($leaveTypeId) {
            $query->where('leave_type_id', $leaveTypeId);
        }

        $leaveRequests = $query->orderBy('start_date')->get();

        $summary = [
            'total_requests' => $leaveRequests->count(),
            'pending' => $leaveRequests->where('status', 'pending')->count(),
            'approved' => $leaveRequests->where('status', 'approved')->count(),
            'rejected' => $leaveRequests->where('status', 'rejected')->count(),
            'total_days' => $leaveRequests->sum('days_requested'),
        ];

        $pdf = Pdf::loadView('reports.leave', [
            'leaveRequests' => $leaveRequests,
            'summary' => $summary,
            'startDate' => $startDate,
            'endDate' => $endDate,
            'settings' => $this->getReportSettings()
        ]);

        return $pdf->download('leave_report_' . now()->format('YmdHis') . '.pdf');
    }

    public function leaveExportExcel(Request $request)
    {
        $startDate = $request->query('start_date');
        $endDate = $request->query('end_date');
        $status = $request->query('status');
        $leaveTypeId = $request->query('leave_type_id');

        $user = auth()->user();
        $query = LeaveRequest::with(['employee', 'leaveType'])
            ->whereBetween('start_date', [$startDate, $endDate]);

        if (!$user->isAdmin()) {
            $assignedCompanyIds = $user->getAssignedCompanyIds();
            $subordinateIds = \App\Services\EmployeeAuthorizationService::getSubordinateEmployeeIds($user, true);
            $query->where(function ($q) use ($assignedCompanyIds, $subordinateIds) {
                if ($assignedCompanyIds->isNotEmpty()) {
                    $q->whereIn('company_id', $assignedCompanyIds);
                }
                if ($subordinateIds->isNotEmpty()) {
                    $q->orWhereIn('employee_id', $subordinateIds);
                }
            });
        }

        if ($status) {
            $query->where('status', $status);
        }
        if ($leaveTypeId) {
            $query->where('leave_type_id', $leaveTypeId);
        }

        $leaveRequests = $query->orderBy('start_date')->get();

        $spreadsheet = new Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle('Leave Report');

        $headers = ['Employee', 'Leave Type', 'Start Date', 'End Date', 'Days', 'Status', 'Reason'];
        foreach ($headers as $key => $header) {
            $colLetter = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($key + 1);
            $sheet->setCellValue($colLetter . '1', $header);
            $sheet->getStyle($colLetter . '1')->getFont()->setBold(true);
        }

        $row = 2;
        foreach ($leaveRequests as $req) {
            $sheet->setCellValue('A' . $row, $req->employee?->name ?? 'Unknown');
            $sheet->setCellValue('B' . $row, $req->leaveType?->name ?? '-');
            $sheet->setCellValue('C' . $row, $req->start_date);
            $sheet->setCellValue('D' . $row, $req->end_date);
            $sheet->setCellValue('E' . $row, $req->days_requested);
            $sheet->setCellValue('F' . $row, ucfirst($req->status));
            $sheet->setCellValue('G' . $row, $req->reason);
            $row++;
        }

        $fileName = 'leave_report_' . now()->format('YmdHis') . '.xlsx';
        return $this->downloadSpreadsheetResponse($spreadsheet, $fileName);
    }
    public function salaryExportPdf(Request $request)
    {
        $month = $request->query('month');
        $year = $request->query('year');
        $companyId = $request->query('company_id');
        $departmentId = $request->query('department_id');
        $employeeId = $request->query('employee_id');

        $user = auth()->user();
        $query = SalaryPosting::with(['employee'])
            ->where('year', $year);

        $months = [];
        if ($month) {
            $months = is_array($month) ? $month : explode(',', $month);
            $months = array_filter(array_map('intval', $months));
        }
        if (!empty($months)) {
            $query->whereIn('month', $months);
        }

        if (!$user->isAdmin()) {
            $companyIds = $user->getAssignedCompanyIds()->all();
            if (!empty($companyIds)) {
                $query->whereHas('employee', function ($q) use ($companyIds) {
                    $q->whereIn('company_id', $companyIds);
                });
            } else {
                $query->whereRaw('1 = 0');
            }
        } elseif (!empty($companyId) && $user->isAdmin()) {
            $companyIds = is_array($companyId) ? $companyId : explode(',', $companyId);
            $companyIds = array_filter($companyIds);
            if (!empty($companyIds)) {
                $query->whereHas('employee', function ($q) use ($companyIds) {
                    $q->whereIn('company_id', $companyIds);
                });
            }
        }

        if ($departmentId) {
            $departmentIds = is_array($departmentId) ? $departmentId : explode(',', $departmentId);
            $departmentIds = array_filter($departmentIds);
            if (!empty($departmentIds)) {
                $query->whereHas('employee', function ($q) use ($departmentIds) {
                    $q->whereIn('department_id', $departmentIds);
                });
            }
        }

        if ($employeeId) {
            $employeeIds = is_array($employeeId) ? $employeeId : explode(',', $employeeId);
            $employeeIds = array_filter($employeeIds);
            if (!empty($employeeIds)) {
                $query->whereIn('employee_id', $employeeIds);
            }
        }

        $salaryPostings = $query->orderBy('employee_id')->get();

        $summary = [
            'total_employees' => $salaryPostings->count(),
            'total_basic' => $salaryPostings->sum('basic_salary'),
            'total_allowances' => $salaryPostings->sum(function ($posting) {
                return is_array($posting->allowances) ? array_sum($posting->allowances) : 0;
            }),
            'total_deductions' => $salaryPostings->sum(function ($posting) {
                return is_array($posting->deductions) ? array_sum($posting->deductions) : 0;
            }),
            'total_net_salary' => $salaryPostings->sum('net_salary'),
        ];

        $monthNames = [];
        $monthsArray = [
            1 => 'January',
            2 => 'February',
            3 => 'March',
            4 => 'April',
            5 => 'May',
            6 => 'June',
            7 => 'July',
            8 => 'August',
            9 => 'September',
            10 => 'October',
            11 => 'November',
            12 => 'December'
        ];
        foreach ($months as $m) {
            if (isset($monthsArray[$m])) {
                $monthNames[] = $monthsArray[$m];
            }
        }
        $monthLabel = implode(', ', $monthNames);

        $currencyCompanyId = $this->resolveCurrencyCompanyId($companyId);

        $pdf = Pdf::loadView('reports.salary', [
            'salaryPostings' => $salaryPostings,
            'summary' => $summary,
            'month' => $monthLabel ?: 'All',
            'year' => $year,
            'settings' => $this->getReportSettings(),
            'currencyCode' => CurrencyService::code($currencyCompanyId),
            'currencySymbol' => CurrencyService::symbol($currencyCompanyId),
            'currencyLabel' => CurrencyService::label($currencyCompanyId),
        ]);

        return $pdf->download('salary_report_' . $year . '_' . implode('_', $months) . '.pdf');
    }

    public function salaryExportExcel(Request $request)
    {
        $month = $request->query('month');
        $year = $request->query('year');
        $companyId = $request->query('company_id');
        $departmentId = $request->query('department_id');
        $employeeId = $request->query('employee_id');

        $user = auth()->user();
        $query = SalaryPosting::with(['employee.company', 'employee.department', 'poster', 'approver'])
            ->where('year', $year);

        $months = [];
        if ($month) {
            $months = is_array($month) ? $month : explode(',', $month);
            $months = array_filter(array_map('intval', $months));
        }
        if (!empty($months)) {
            $query->whereIn('month', $months);
        }

        $companyIds = [];
        if (!$user->isAdmin()) {
            $companyIds = $user->getAssignedCompanyIds()->all();
            if (!empty($companyIds)) {
                $query->whereHas('employee', function ($q) use ($companyIds) {
                    $q->whereIn('company_id', $companyIds);
                });
            } else {
                $query->whereRaw('1 = 0');
            }
        } elseif (!empty($companyId)) {
            $companyIds = is_array($companyId) ? $companyId : explode(',', $companyId);
            $companyIds = array_filter($companyIds);
            if (!empty($companyIds)) {
                $query->whereHas('employee', function ($q) use ($companyIds) {
                    $q->whereIn('company_id', $companyIds);
                });
            }
        }

        if ($departmentId) {
            $departmentIds = is_array($departmentId) ? $departmentId : explode(',', $departmentId);
            $departmentIds = array_filter($departmentIds);
            if (!empty($departmentIds)) {
                $query->whereHas('employee', function ($q) use ($departmentIds) {
                    $q->whereIn('department_id', $departmentIds);
                });
            }
        }

        if ($employeeId) {
            $employeeIds = is_array($employeeId) ? $employeeId : explode(',', $employeeId);
            $employeeIds = array_filter($employeeIds);
            if (!empty($employeeIds)) {
                $query->whereIn('employee_id', $employeeIds);
            }
        }

        $salaryPostings = $query->orderBy('employee_id')->get();

        // Fetch active employees for status sheet matching filters
        $employeeQuery = Employee::with(['company', 'department'])->active();
        if (!$user->isAdmin()) {
            $assignedIds = $user->getAssignedCompanyIds();
            if ($assignedIds->isNotEmpty()) {
                $employeeQuery->whereIn('company_id', $assignedIds);
            } else {
                $employeeQuery->whereRaw('1 = 0');
            }
        } elseif (!empty($companyId) && $user->isAdmin()) {
            if (!empty($companyIds)) {
                $employeeQuery->whereIn('company_id', $companyIds);
            }
        }
        if ($departmentId) {
            $departmentIds = is_array($departmentId) ? $departmentId : explode(',', $departmentId);
            $departmentIds = array_filter($departmentIds);
            if (!empty($departmentIds)) {
                $employeeQuery->whereIn('department_id', $departmentIds);
            }
        }
        if ($employeeId) {
            $employeeIds = is_array($employeeId) ? $employeeId : explode(',', $employeeId);
            $employeeIds = array_filter($employeeIds);
            if (!empty($employeeIds)) {
                $employeeQuery->whereIn('id', $employeeIds);
            }
        }
        $employeesList = $employeeQuery->orderBy('name')->get();

        $spreadsheet = new Spreadsheet();

        $monthsArray = [
            1 => 'January',
            2 => 'February',
            3 => 'March',
            4 => 'April',
            5 => 'May',
            6 => 'June',
            7 => 'July',
            8 => 'August',
            9 => 'September',
            10 => 'October',
            11 => 'November',
            12 => 'December'
        ];

        // ----------------------------------------------------
        // SHEET 1: Payroll Detail Report
        // ----------------------------------------------------
        $sheet1 = $spreadsheet->getActiveSheet();
        $sheet1->setTitle('Payroll Detail Report');

        $headers1 = ['Month', 'Year', 'Employee ID', 'Employee Name', 'Branch', 'Department', 'Basic Salary', 'Allowances', 'Overtime Amount', 'Leave Deduction', 'Deductions', 'Net Salary', 'Status', 'Posted By', 'Approved By'];
        foreach ($headers1 as $key => $header) {
            $colLetter = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($key + 1);
            $sheet1->setCellValue($colLetter . '1', $header);
        }

        $row1 = 2;
        foreach ($salaryPostings as $post) {
            $allowances = is_array($post->allowances) ? array_sum($post->allowances) : 0;
            $deductions = is_array($post->deductions) ? array_sum($post->deductions) : 0;
            $totalDeductions = $deductions + ($post->leave_deduction ?? 0);

            $sheet1->setCellValue('A' . $row1, $monthsArray[$post->month] ?? $post->month);
            $sheet1->setCellValue('B' . $row1, $post->year);
            $sheet1->setCellValue('C' . $row1, $post->employee?->employee_code ?? '-');
            $sheet1->setCellValue('D' . $row1, $post->employee?->name ?? 'Unknown');
            $sheet1->setCellValue('E' . $row1, $post->employee->company->name ?? '-');
            $sheet1->setCellValue('F' . $row1, $post->employee->department->name ?? '-');
            $sheet1->setCellValue('G' . $row1, floatval($post->basic_salary));
            $sheet1->setCellValue('H' . $row1, floatval($allowances));
            $sheet1->setCellValue('I' . $row1, floatval($post->overtime_amount ?? 0));
            $sheet1->setCellValue('J' . $row1, floatval($totalDeductions));
            $sheet1->setCellValue('K' . $row1, floatval($post->net_salary));
            $sheet1->setCellValue('L' . $row1, ucfirst($post->status));
            $sheet1->setCellValue('M' . $row1, $post->poster->name ?? '-');
            $sheet1->setCellValue('N' . $row1, $post->approver->name ?? '-');
            $row1++;
        }

        // ----------------------------------------------------
        // SHEET 2: Payroll Summary Report
        // ----------------------------------------------------
        $sheet2 = $spreadsheet->createSheet();
        $sheet2->setTitle('Payroll Summary Report');

        $headers2 = ['Branch', 'Department', 'Total Employees', 'Total Basic Salary', 'Total Allowances', 'Total Overtime Amount', 'Total Deductions', 'Total Net Salary'];
        foreach ($headers2 as $key => $header) {
            $colLetter = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($key + 1);
            $sheet2->setCellValue($colLetter . '1', $header);
        }

        $grouped = $salaryPostings->groupBy(function ($post) {
            $compId = $post->employee->company_id ?? 0;
            $deptId = $post->employee->department_id ?? 0;
            return $compId . '_' . $deptId;
        });

        $row2 = 2;
        foreach ($grouped as $posts) {
            $first = $posts->first();
            $compName = $first->employee->company->name ?? '-';
            $deptName = $first->employee->department->name ?? '-';

            $totalBasic = $posts->sum('basic_salary');
            $totalAllowances = $posts->sum(function ($p) {
                return is_array($p->allowances) ? array_sum($p->allowances) : 0;
            });
            $totalOt = $posts->sum('overtime_amount');
            $totalDeductions = $posts->sum(function ($p) {
                $ded = is_array($p->deductions) ? array_sum($p->deductions) : 0;
                return $ded + ($p->leave_deduction ?? 0);
            });
            $totalNet = $posts->sum('net_salary');

            $sheet2->setCellValue('A' . $row2, $compName);
            $sheet2->setCellValue('B' . $row2, $deptName);
            $sheet2->setCellValue('C' . $row2, $posts->count());
            $sheet2->setCellValue('D' . $row2, floatval($totalBasic));
            $sheet2->setCellValue('E' . $row2, floatval($totalAllowances));
            $sheet2->setCellValue('F' . $row2, floatval($totalOt));
            $sheet2->setCellValue('G' . $row2, floatval($totalDeductions));
            $sheet2->setCellValue('H' . $row2, floatval($totalNet));
            $row2++;
        }

        // ----------------------------------------------------
        // SHEET 3: Payroll Status Report
        // ----------------------------------------------------
        $sheet3 = $spreadsheet->createSheet();
        $sheet3->setTitle('Payroll Status Report');

        $headers3 = ['Employee ID', 'Employee Name', 'Branch', 'Department', 'Month', 'Year', 'Net Salary', 'Status'];
        foreach ($headers3 as $key => $header) {
            $colLetter = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($key + 1);
            $sheet3->setCellValue($colLetter . '1', $header);
        }

        $postLookup = [];
        foreach ($salaryPostings as $post) {
            $postLookup[$post->employee_id][$post->month] = $post;
        }

        $monthsToProcess = !empty($months) ? $months : [now()->month];

        $row3 = 2;
        foreach ($employeesList as $emp) {
            foreach ($monthsToProcess as $m) {
                $post = $postLookup[$emp->id][$m] ?? null;

                $sheet3->setCellValue('A' . $row3, $emp->employee_code ?? '-');
                $sheet3->setCellValue('B' . $row3, $emp->name);
                $sheet3->setCellValue('C' . $row3, $emp->company->name ?? '-');
                $sheet3->setCellValue('D' . $row3, $emp->department->name ?? '-');
                $sheet3->setCellValue('E' . $row3, $monthsArray[$m] ?? $m);
                $sheet3->setCellValue('F' . $row3, $year);
                $sheet3->setCellValue('G' . $row3, $post ? floatval($post->net_salary) : 0);
                $sheet3->setCellValue('H' . $row3, $post ? ucfirst($post->status) : 'Not Generated');
                $row3++;
            }
        }

        // ----------------------------------------------------
        // SHEET 4: Bank Payment Statement
        // ----------------------------------------------------
        $sheet4 = $spreadsheet->createSheet();
        $sheet4->setTitle('Bank Payment Statement');

        $currencyCompanyId = $this->resolveCurrencyCompanyId($companyId);
        $headers4 = ['Employee ID', 'Employee Name', 'Branch', 'Department', 'Payment Mode', 'Net Salary (' . CurrencyService::code($currencyCompanyId) . ')', 'Payroll Month', 'Year', 'Status'];
        foreach ($headers4 as $key => $header) {
            $colLetter = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($key + 1);
            $sheet4->setCellValue($colLetter . '1', $header);
        }

        $row4 = 2;
        foreach ($salaryPostings as $post) {
            $sheet4->setCellValue('A' . $row4, $post->employee?->employee_code ?? '-');
            $sheet4->setCellValue('B' . $row4, $post->employee?->name ?? 'Unknown');
            $sheet4->setCellValue('C' . $row4, $post->employee->company->name ?? '-');
            $sheet4->setCellValue('D' . $row4, $post->employee->department->name ?? '-');
            $sheet4->setCellValue('E' . $row4, $post->employee->payment_type ?? 'Bank Transfer');
            $sheet4->setCellValue('F' . $row4, floatval($post->net_salary));
            $sheet4->setCellValue('G' . $row4, $monthsArray[$post->month] ?? $post->month);
            $sheet4->setCellValue('H' . $row4, $post->year);
            $sheet4->setCellValue('I' . $row4, ucfirst($post->status));
            $row4++;
        }

        // Style all sheets
        foreach ([$sheet1, $sheet2, $sheet3, $sheet4] as $s) {
            $lastRow = $s->getHighestRow();
            $lastColLetter = $s->getHighestColumn();
            $totalCols = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::columnIndexFromString($lastColLetter);

            $s->getStyle('A1:' . $lastColLetter . '1')->applyFromArray([
                'font' => ['bold' => true, 'color' => ['rgb' => 'FFFFFF'], 'size' => 10],
                'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => '1E293B']],
                'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER, 'vertical' => Alignment::VERTICAL_CENTER, 'wrapText' => true],
            ]);
            $s->getRowDimension(1)->setRowHeight(30);

            if ($lastRow >= 2) {
                $s->getStyle('A1:' . $lastColLetter . $lastRow)->applyFromArray([
                    'borders' => ['allBorders' => ['borderStyle' => Border::BORDER_THIN, 'color' => ['rgb' => 'E2E8F0']]],
                ]);
                for ($r = 2; $r <= $lastRow; $r++) {
                    $s->getRowDimension($r)->setRowHeight(20);
                    if ($r % 2 === 0) {
                        $s->getStyle('A' . $r . ':' . $lastColLetter . $r)->applyFromArray([
                            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => 'F8FAFC']],
                        ]);
                    }
                }
            }

            for ($i = 1; $i <= $totalCols; $i++) {
                $colLetter = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($i);
                $s->getColumnDimension($colLetter)->setAutoSize(true);
            }
        }

        $fileName = 'salary_report_' . $year . '_' . implode('_', $monthsToProcess) . '.xlsx';
        return $this->downloadSpreadsheetResponse($spreadsheet, $fileName);
    }
    public function loanExportPdf(Request $request)
    {
        $status = $request->query('status');
        $loanType = $request->query('loan_type');
        $companyId = $request->query('company_id');
        $employeeId = $request->query('employee_id');

        $user = auth()->user();
        $query = Loan::with(['employee']);

        if (!$user->isAdmin()) {
            $companyIds = $user->getAssignedCompanyIds()->all();
            if (!empty($companyIds)) {
                $query->whereHas('employee', function ($q) use ($companyIds) {
                    $q->whereIn('company_id', $companyIds);
                });
            } else {
                $query->whereRaw('1 = 0');
            }
        } elseif (!empty($companyId) && $user->isAdmin()) {
            $companyIds = is_array($companyId) ? $companyId : explode(',', $companyId);
            $companyIds = array_filter($companyIds);
            if (!empty($companyIds)) {
                $query->whereHas('employee', function ($q) use ($companyIds) {
                    $q->whereIn('company_id', $companyIds);
                });
            }
        }

        if ($employeeId) {
            $employeeIds = is_array($employeeId) ? $employeeId : explode(',', $employeeId);
            $employeeIds = array_filter($employeeIds);
            if (!empty($employeeIds)) {
                $query->whereIn('employee_id', $employeeIds);
            }
        }

        if ($status) {
            $query->where('status', $status);
        }
        if ($loanType) {
            $query->where('loan_type', $loanType);
        }

        $loans = $query->latest()->get();

        $summary = [
            'total_loans' => $loans->count(),
            'pending' => $loans->where('status', 'pending')->count(),
            'approved' => $loans->where('status', 'approved')->count(),
            'disbursed' => $loans->where('status', 'disbursed')->count(),
            'completed' => $loans->where('status', 'completed')->count(),
            'total_amount' => $loans->sum('amount'),
            'total_outstanding' => $loans->whereIn('status', ['approved', 'disbursed'])->sum('amount'),
        ];

        $currencyCompanyId = $this->resolveCurrencyCompanyId($companyId);

        $pdf = Pdf::loadView('reports.loan', [
            'loans' => $loans,
            'summary' => $summary,
            'settings' => $this->getReportSettings(),
            'currencyCode' => CurrencyService::code($currencyCompanyId),
            'currencySymbol' => CurrencyService::symbol($currencyCompanyId),
            'currencyLabel' => CurrencyService::label($currencyCompanyId),
        ]);

        return $pdf->download('loan_report_' . now()->format('YmdHis') . '.pdf');
    }

    public function loanExportExcel(Request $request)
    {
        $status = $request->query('status');
        $loanType = $request->query('loan_type');
        $companyId = $request->query('company_id');
        $employeeId = $request->query('employee_id');

        $user = auth()->user();
        $query = Loan::with(['employee']);

        if (!$user->isAdmin()) {
            $companyIds = $user->getAssignedCompanyIds()->all();
            if (!empty($companyIds)) {
                $query->whereHas('employee', function ($q) use ($companyIds) {
                    $q->whereIn('company_id', $companyIds);
                });
            } else {
                $query->whereRaw('1 = 0');
            }
        } elseif (!empty($companyId) && $user->isAdmin()) {
            $companyIds = is_array($companyId) ? $companyId : explode(',', $companyId);
            $companyIds = array_filter($companyIds);
            if (!empty($companyIds)) {
                $query->whereHas('employee', function ($q) use ($companyIds) {
                    $q->whereIn('company_id', $companyIds);
                });
            }
        }

        if ($employeeId) {
            $employeeIds = is_array($employeeId) ? $employeeId : explode(',', $employeeId);
            $employeeIds = array_filter($employeeIds);
            if (!empty($employeeIds)) {
                $query->whereIn('employee_id', $employeeIds);
            }
        }

        if ($status) {
            $query->where('status', $status);
        }
        if ($loanType) {
            $query->where('loan_type', $loanType);
        }

        $loans = $query->latest()->get();

        $spreadsheet = new Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle('Loan Report');

        $headers = ['Employee', 'Loan Type', 'Amount', 'Interest', 'Total Payable', 'Total Paid', 'Status', 'Applied Date'];
        foreach ($headers as $key => $header) {
            $colLetter = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($key + 1);
            $sheet->setCellValue($colLetter . '1', $header);
            $sheet->getStyle($colLetter . '1')->getFont()->setBold(true);
        }

        $row = 2;
        foreach ($loans as $loan) {
            $sheet->setCellValue('A' . $row, $loan->employee?->name ?? 'Unknown');
            $sheet->setCellValue('B' . $row, ucfirst($loan->loan_type));
            $sheet->setCellValue('C' . $row, $loan->amount);
            $sheet->setCellValue('D' . $row, $loan->interest_amount);
            $sheet->setCellValue('E' . $row, $loan->total_payable);
            $sheet->setCellValue('F' . $row, $loan->total_paid);
            $sheet->setCellValue('G' . $row, ucfirst($loan->status));
            $sheet->setCellValue('H' . $row, $loan->created_at?->toDateString() ?? '-');
            $row++;
        }

        $fileName = 'loan_report_' . now()->format('YmdHis') . '.xlsx';
        return $this->downloadSpreadsheetResponse($spreadsheet, $fileName);
    }
    public function trainingExportPdf(Request $request)
    {
        $status = $request->query('status');
        $category = $request->query('category');

        $user = auth()->user();
        $query = Training::with(['creator', 'assignments']);

        if (!$user->isAdmin()) {
            $assignedIds = $user->getAssignedCompanyIds();
            if ($assignedIds->isNotEmpty()) {
                $query->whereIn('company_id', $assignedIds);
            } else {
                $query->whereRaw('1 = 0');
            }
        }

        if ($status) {
            $query->where('status', $status);
        }
        if ($category) {
            $query->where('category', $category);
        }

        $trainings = $query->latest()->get();

        $summary = [
            'total_trainings' => $trainings->count(),
            'scheduled' => $trainings->where('status', 'scheduled')->count(),
            'ongoing' => $trainings->where('status', 'ongoing')->count(),
            'completed' => $trainings->where('status', 'completed')->count(),
            'total_participants' => $trainings->sum(function ($training) {
                return $training->assignments->count();
            }),
        ];

        $pdf = Pdf::loadView('reports.training', [
            'trainings' => $trainings,
            'summary' => $summary,
            'settings' => $this->getReportSettings()
        ]);

        return $pdf->download('training_report_' . now()->format('YmdHis') . '.pdf');
    }

    public function trainingExportExcel(Request $request)
    {
        $status = $request->query('status');
        $category = $request->query('category');

        $user = auth()->user();
        $query = Training::with(['creator', 'assignments']);

        if (!$user->isAdmin()) {
            $assignedIds = $user->getAssignedCompanyIds();
            if ($assignedIds->isNotEmpty()) {
                $query->whereIn('company_id', $assignedIds);
            } else {
                $query->whereRaw('1 = 0');
            }
        }

        if ($status) {
            $query->where('status', $status);
        }
        if ($category) {
            $query->where('category', $category);
        }

        $trainings = $query->latest()->get();

        $spreadsheet = new Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle('Training Report');

        $headers = ['Title', 'Category', 'Trainer', 'Start Date', 'End Date', 'Participants', 'Status'];
        foreach ($headers as $key => $header) {
            $colLetter = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($key + 1);
            $sheet->setCellValue($colLetter . '1', $header);
            $sheet->getStyle($colLetter . '1')->getFont()->setBold(true);
        }

        $row = 2;
        foreach ($trainings as $tr) {
            $sheet->setCellValue('A' . $row, $tr->title);
            $sheet->setCellValue('B' . $row, $tr->category);
            $sheet->setCellValue('C' . $row, $tr->trainer_name);
            $sheet->setCellValue('D' . $row, $tr->start_date);
            $sheet->setCellValue('E' . $row, $tr->end_date);
            $sheet->setCellValue('F' . $row, $tr->assignments->count());
            $sheet->setCellValue('G' . $row, ucfirst($tr->status));
            $row++;
        }

        $fileName = 'training_report_' . now()->format('YmdHis') . '.xlsx';
        return $this->downloadSpreadsheetResponse($spreadsheet, $fileName);
    }
    public function taskExportPdf(Request $request)
    {
        $status = $request->query('status');
        $priority = $request->query('priority');

        $user = auth()->user();
        $query = Task::with(['creator', 'assignments']);

        if (!$user->isAdmin()) {
            $assignedIds = $user->getAssignedCompanyIds();
            if ($assignedIds->isNotEmpty()) {
                $query->whereIn('branch_id', $assignedIds);
            } else {
                $query->whereRaw('1 = 0');
            }
        }

        if ($status) {
            $query->where('status', $status);
        }
        if ($priority) {
            $query->where('priority', $priority);
        }

        $tasks = $query->latest()->get();

        $summary = [
            'total_tasks' => $tasks->count(),
            'pending' => $tasks->where('status', 'pending')->count(),
            'in_progress' => $tasks->where('status', 'in_progress')->count(),
            'completed' => $tasks->where('status', 'completed')->count(),
            'cancelled' => $tasks->where('status', 'cancelled')->count(),
        ];

        $pdf = Pdf::loadView('reports.task', [
            'tasks' => $tasks,
            'summary' => $summary,
            'settings' => $this->getReportSettings()
        ]);

        return $pdf->download('task_report_' . now()->format('YmdHis') . '.pdf');
    }

    public function taskExportExcel(Request $request)
    {
        $status = $request->query('status');
        $priority = $request->query('priority');

        $user = auth()->user();
        $query = Task::with(['creator', 'assignments']);

        if (!$user->isAdmin()) {
            $assignedIds = $user->getAssignedCompanyIds();
            if ($assignedIds->isNotEmpty()) {
                $query->whereIn('branch_id', $assignedIds);
            } else {
                $query->whereRaw('1 = 0');
            }
        }

        if ($status) {
            $query->where('status', $status);
        }
        if ($priority) {
            $query->where('priority', $priority);
        }

        $tasks = $query->latest()->get();

        $spreadsheet = new Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle('Task Report');

        $headers = ['Title', 'Priority', 'Due Date', 'Progress', 'Assignments', 'Status'];
        foreach ($headers as $key => $header) {
            $colLetter = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($key + 1);
            $sheet->setCellValue($colLetter . '1', $header);
            $sheet->getStyle($colLetter . '1')->getFont()->setBold(true);
        }

        $row = 2;
        foreach ($tasks as $task) {
            $sheet->setCellValue('A' . $row, $task->title);
            $sheet->setCellValue('B' . $row, ucfirst($task->priority));
            $sheet->setCellValue('C' . $row, $task->due_date);
            $sheet->setCellValue('D' . $row, $task->progress . '%');
            $sheet->setCellValue('E' . $row, $task->assignments->count());
            $sheet->setCellValue('F' . $row, str_replace('_', ' ', ucfirst($task->status)));
            $row++;
        }

        $fileName = 'task_report_' . now()->format('YmdHis') . '.xlsx';
        return $this->downloadSpreadsheetResponse($spreadsheet, $fileName);
    }
    public function grievanceExportPdf(Request $request)
    {
        $status = $request->query('status');
        $priority = $request->query('priority');

        $user = auth()->user();
        $query = Grievance::with(['employee']);

        if (!$user->isAdmin()) {
            $assignedCompanyIds = $user->getAssignedCompanyIds();
            $subordinateIds = \App\Services\EmployeeAuthorizationService::getSubordinateEmployeeIds($user, true);
            $query->where(function ($q) use ($assignedCompanyIds, $subordinateIds) {
                if ($assignedCompanyIds->isNotEmpty()) {
                    $q->whereIn('company_id', $assignedCompanyIds);
                }
                if ($subordinateIds->isNotEmpty()) {
                    $q->orWhereIn('employee_id', $subordinateIds);
                }
            });
        }

        if ($status) {
            $query->where('status', $status);
        }
        if ($priority) {
            $query->where('priority', $priority);
        }

        $grievances = $query->latest()->get();

        $summary = [
            'total_grievances' => $grievances->count(),
            'submitted' => $grievances->where('status', 'submitted')->count(),
            'under_review' => $grievances->where('status', 'under_review')->count(),
            'resolved' => $grievances->where('status', 'resolved')->count(),
            'closed' => $grievances->where('status', 'closed')->count(),
        ];

        $pdf = Pdf::loadView('reports.grievance', [
            'grievances' => $grievances,
            'summary' => $summary,
            'settings' => $this->getReportSettings()
        ]);

        return $pdf->download('grievance_report_' . now()->format('YmdHis') . '.pdf');
    }

    public function grievanceExportExcel(Request $request)
    {
        $status = $request->query('status');
        $priority = $request->query('priority');

        $user = auth()->user();
        $query = Grievance::with(['employee']);

        if (!$user->isAdmin()) {
            $assignedCompanyIds = $user->getAssignedCompanyIds();
            $subordinateIds = \App\Services\EmployeeAuthorizationService::getSubordinateEmployeeIds($user, true);
            $query->where(function ($q) use ($assignedCompanyIds, $subordinateIds) {
                if ($assignedCompanyIds->isNotEmpty()) {
                    $q->whereIn('company_id', $assignedCompanyIds);
                }
                if ($subordinateIds->isNotEmpty()) {
                    $q->orWhereIn('employee_id', $subordinateIds);
                }
            });
        }

        if ($status) {
            $query->where('status', $status);
        }
        if ($priority) {
            $query->where('priority', $priority);
        }

        $grievances = $query->latest()->get();

        $spreadsheet = new Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle('Grievance Report');

        $headers = ['Employee', 'Subject', 'Priority', 'Status', 'Date Filed'];
        foreach ($headers as $key => $header) {
            $colLetter = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($key + 1);
            $sheet->setCellValue($colLetter . '1', $header);
            $sheet->getStyle($colLetter . '1')->getFont()->setBold(true);
        }

        $row = 2;
        foreach ($grievances as $gr) {
            $sheet->setCellValue('A' . $row, $gr->employee?->name ?? 'Unknown');
            $sheet->setCellValue('B' . $row, $gr->subject);
            $sheet->setCellValue('C' . $row, ucfirst($gr->priority));
            $sheet->setCellValue('D' . $row, str_replace('_', ' ', ucfirst($gr->status)));
            $sheet->setCellValue('E' . $row, $gr->created_at?->toDateString() ?? '-');
            $row++;
        }

        $fileName = 'grievance_report_' . now()->format('YmdHis') . '.xlsx';
        return $this->downloadSpreadsheetResponse($spreadsheet, $fileName);
    }



    public function advanceExportPdf(Request $request)
    {
        $startDate = $request->query('start_date');
        $endDate = $request->query('end_date');
        $status = $request->query('status');
        $companyId = $request->query('company_id');

        $user = auth()->user();
        $query = Advance::with(['employee'])
            ->whereBetween('request_date', [$startDate, $endDate]);

        if (!$user->isAdmin()) {
            $assignedCompanyIds = $user->getAssignedCompanyIds();
            $subordinateIds = \App\Services\EmployeeAuthorizationService::getSubordinateEmployeeIds($user, true);
            $query->where(function ($q) use ($assignedCompanyIds, $subordinateIds) {
                if ($assignedCompanyIds->isNotEmpty()) {
                    $q->whereIn('company_id', $assignedCompanyIds);
                }
                if ($subordinateIds->isNotEmpty()) {
                    $q->orWhereIn('employee_id', $subordinateIds);
                }
            });
        }

        if ($status) {
            $query->where('status', $status);
        }

        $advances = $query->latest()->get();

        $summary = [
            'total_count' => $advances->count(),
            'total_amount' => $advances->sum('amount'),
        ];

        $currencyCompanyId = $this->resolveCurrencyCompanyId($companyId);

        $pdf = Pdf::loadView('reports.advance', [
            'advances' => $advances,
            'summary' => $summary,
            'startDate' => $startDate,
            'endDate' => $endDate,
            'settings' => $this->getReportSettings(),
            'currencyCode' => CurrencyService::code($currencyCompanyId),
            'currencySymbol' => CurrencyService::symbol($currencyCompanyId),
            'currencyLabel' => CurrencyService::label($currencyCompanyId),
        ]);

        return $pdf->download('advance_report_' . now()->format('YmdHis') . '.pdf');
    }

    public function advanceExportExcel(Request $request)
    {
        $startDate = $request->query('start_date');
        $endDate = $request->query('end_date');
        $status = $request->query('status');

        $user = auth()->user();
        $query = Advance::with(['employee'])
            ->whereBetween('request_date', [$startDate, $endDate]);

        if (!$user->isAdmin()) {
            $assignedCompanyIds = $user->getAssignedCompanyIds();
            $subordinateIds = \App\Services\EmployeeAuthorizationService::getSubordinateEmployeeIds($user, true);
            $query->where(function ($q) use ($assignedCompanyIds, $subordinateIds) {
                if ($assignedCompanyIds->isNotEmpty()) {
                    $q->whereIn('company_id', $assignedCompanyIds);
                }
                if ($subordinateIds->isNotEmpty()) {
                    $q->orWhereIn('employee_id', $subordinateIds);
                }
            });
        }

        if ($status) {
            $query->where('status', $status);
        }

        $advances = $query->latest()->get();

        $spreadsheet = new Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle('Advance Report');

        $headers = ['Employee', 'Amount', 'Date', 'Purpose', 'Status', 'Repayment Date'];
        foreach ($headers as $key => $header) {
            $colLetter = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($key + 1);
            $sheet->setCellValue($colLetter . '1', $header);
            $sheet->getStyle($colLetter . '1')->getFont()->setBold(true);
        }

        $row = 2;
        foreach ($advances as $adv) {
            $sheet->setCellValue('A' . $row, $adv->employee?->name ?? 'Unknown');
            $sheet->setCellValue('B' . $row, $adv->amount);
            $sheet->setCellValue('C' . $row, $adv->request_date ? $adv->request_date->toDateString() : '-');
            $sheet->setCellValue('D' . $row, $adv->purpose);
            $sheet->setCellValue('E' . $row, ucfirst($adv->status));
            $sheet->setCellValue('F' . $row, $adv->repayment_date ? $adv->repayment_date->toDateString() : '-');
            $row++;
        }

        $fileName = 'advance_report_' . now()->format('YmdHis') . '.xlsx';
        return $this->downloadSpreadsheetResponse($spreadsheet, $fileName);
    }

    public function evaluation(Request $request)
    {
        $month = (int) $request->query('month', now()->month);
        $year = (int) $request->query('year', now()->year);
        $companyId = $request->query('company_id');

        $user = auth()->user();
        $query = EmployeeEvaluation::with(['employee.company', 'employee.department', 'evaluator', 'approver'])
            ->where('year', $year);

        if ($month) {
            $query->where('month', $month);
        }

        if (!$user->isAdmin()) {
            $companyIds = $user->getAssignedCompanyIds()->all();
            if (!empty($companyIds)) {
                $query->whereHas('employee', function ($q) use ($companyIds) {
                    $q->whereIn('company_id', $companyIds);
                });
            } else {
                $query->whereRaw('1 = 0');
            }
        } elseif (!empty($companyId)) {
            $companyIds = is_array($companyId) ? $companyId : explode(',', $companyId);
            $companyIds = array_filter($companyIds);
            if (!empty($companyIds)) {
                $query->whereHas('employee', function ($q) use ($companyIds) {
                    $q->whereIn('company_id', $companyIds);
                });
            }
        }

        $rawEvaluations = $query->latest()->get();

        $deptAverages = [];
        $deptGroups = $rawEvaluations->groupBy(function ($item) {
            return $item->employee && $item->employee->department ? $item->employee->department->name : 'General';
        });

        foreach ($deptGroups as $deptName => $items) {
            $deptAverages[$deptName] = round($items->avg('overall_score'), 1);
        }

        $summary = [
            'total_evaluations' => $rawEvaluations->count(),
            'avg_score' => $rawEvaluations->count() > 0 ? round($rawEvaluations->avg('overall_score'), 1) : 0,
            'top_performers' => $rawEvaluations->where('overall_score', '>=', 80)->count(),
            'low_performers' => $rawEvaluations->filter(fn($e) => $e->overall_score < 50 || $e->pip_required)->count(),
            'dept_averages' => $deptAverages,
            'pending_self' => $rawEvaluations->where('status', 'self_assessment')->count(),
            'pending_manager' => $rawEvaluations->where('status', 'manager_review')->count(),
            'pip_cases' => $rawEvaluations->where('pip_required', true)->count(),
            'increments_total' => $rawEvaluations->sum('increment_recommended'),
            'promotions_count' => $rawEvaluations->where('promotion_recommended', true)->count(),
        ];

        $evaluations = $rawEvaluations->map(function ($ev) {
            return [
                'id' => $ev->id,
                'employee' => [
                    'id' => $ev->employee?->id,
                    'name' => $ev->employee?->name ?? 'Unknown Staff',
                    'department' => $ev->employee?->department?->name ?? 'General',
                    'designation' => $ev->employee?->designation ?? 'Staff',
                    'company' => $ev->employee?->company?->name ?? 'Main Unit',
                ],
                'evaluator' => [
                    'name' => $ev->evaluator?->name ?? 'System/HR',
                ],
                'month' => $ev->month,
                'year' => $ev->year,
                'cycle_type' => $ev->cycle_type,
                'status' => $ev->status,
                'overall_score' => (float) $ev->overall_score,
                'criteria_scores' => $ev->criteria_scores ?: [],
                'self_scores' => $ev->self_scores ?: [],
                'comments' => $ev->comments,
                'increment_recommended' => (float) $ev->increment_recommended,
                'increment_percentage' => (float) $ev->increment_percentage,
                'promotion_recommended' => (bool) $ev->promotion_recommended,
                'recommended_designation' => $ev->recommended_designation,
                'pip_required' => (bool) $ev->pip_required,
                'created_at' => $ev->created_at?->format('d M Y') ?? '-',
            ];
        });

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

        return Inertia::render('Reports/Evaluation', [
            'evaluations' => $evaluations,
            'summary' => $summary,
            'month' => $month,
            'year' => $year,
            'companyId' => $companyId,
            'companies' => $companies,
        ]);
    }

    public function evaluationExportPdf(Request $request)
    {
        $month = (int) $request->query('month', now()->month);
        $year = (int) $request->query('year', now()->year);
        $companyId = $request->query('company_id');

        $user = auth()->user();
        $query = EmployeeEvaluation::with(['employee.company', 'employee.department', 'evaluator'])
            ->where('year', $year);

        if ($month) {
            $query->where('month', $month);
        }

        if (!$user->isAdmin()) {
            $companyIds = $user->getAssignedCompanyIds()->all();
            if (!empty($companyIds)) {
                $query->whereHas('employee', function ($q) use ($companyIds) {
                    $q->whereIn('company_id', $companyIds);
                });
            } else {
                $query->whereRaw('1 = 0');
            }
        } elseif (!empty($companyId)) {
            $companyIds = is_array($companyId) ? $companyId : explode(',', $companyId);
            $companyIds = array_filter($companyIds);
            if (!empty($companyIds)) {
                $query->whereHas('employee', function ($q) use ($companyIds) {
                    $q->whereIn('company_id', $companyIds);
                });
            }
        }

        $rawEvaluations = $query->latest()->get();

        $summary = [
            'total_evaluations' => $rawEvaluations->count(),
            'avg_score' => $rawEvaluations->count() > 0 ? round($rawEvaluations->avg('overall_score'), 1) : 0,
            'top_performers' => $rawEvaluations->where('overall_score', '>=', 80)->count(),
            'low_performers' => $rawEvaluations->filter(fn($e) => $e->overall_score < 50 || $e->pip_required)->count(),
        ];

        $evaluations = $rawEvaluations->map(function ($ev) {
            return [
                'id' => $ev->id,
                'employee' => [
                    'name' => $ev->employee?->name ?? 'Staff',
                    'department' => $ev->employee?->department?->name ?? 'General',
                ],
                'overall_score' => (float) $ev->overall_score,
                'criteria_scores' => $ev->criteria_scores ?: [],
                'comments' => $ev->comments,
                'increment_recommended' => (float) $ev->increment_recommended,
                'promotion_recommended' => (bool) $ev->promotion_recommended,
                'pip_required' => (bool) $ev->pip_required,
            ];
        });

        $pdf = Pdf::loadView('reports.evaluation', [
            'evaluations' => $evaluations,
            'summary' => $summary,
            'month' => $month,
            'year' => $year,
            'settings' => $this->getReportSettings(),
        ]);

        return $pdf->download('performance_evaluation_report_' . $year . '_' . $month . '.pdf');
    }

    public function evaluationExportExcel(Request $request)
    {
        $month = (int) $request->query('month', now()->month);
        $year = (int) $request->query('year', now()->year);
        $companyId = $request->query('company_id');

        $user = auth()->user();
        $query = EmployeeEvaluation::with(['employee.company', 'employee.department', 'evaluator', 'approver'])
            ->where('year', $year);

        if ($month) {
            $query->where('month', $month);
        }

        if (!$user->isAdmin()) {
            $companyIds = $user->getAssignedCompanyIds()->all();
            if (!empty($companyIds)) {
                $query->whereHas('employee', function ($q) use ($companyIds) {
                    $q->whereIn('company_id', $companyIds);
                });
            } else {
                $query->whereRaw('1 = 0');
            }
        } elseif (!empty($companyId)) {
            $companyIds = is_array($companyId) ? $companyId : explode(',', $companyId);
            $companyIds = array_filter($companyIds);
            if (!empty($companyIds)) {
                $query->whereHas('employee', function ($q) use ($companyIds) {
                    $q->whereIn('company_id', $companyIds);
                });
            }
        }

        $evaluations = $query->latest()->get();

        $spreadsheet = new Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle('Performance Appraisals');

        $currencyCompanyId = $this->resolveCurrencyCompanyId($companyId);
        $currencySymbol = CurrencyService::symbol($currencyCompanyId);
        $headers = [
            'Employee Code',
            'Employee Name',
            'Branch / Company',
            'Department',
            'Designation',
            'Cycle Type',
            'Month/Period',
            'Year',
            'Overall Score (%)',
            'Status',
            'Increment Recommended (' . $currencySymbol . ')',
            'Promotion Recommended',
            'Recommended Designation',
            'PIP Required',
            'Evaluator',
            'Acknowledged Date',
            'Approved By'
        ];

        foreach ($headers as $key => $header) {
            $colLetter = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($key + 1);
            $sheet->setCellValue($colLetter . '1', $header);
            $sheet->getStyle($colLetter . '1')->getFont()->setBold(true);
            $sheet->getStyle($colLetter . '1')->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setARGB('FF0F172A');
            $sheet->getStyle($colLetter . '1')->getFont()->getColor()->setARGB('FFFFFFFF');
        }

        $row = 2;
        foreach ($evaluations as $ev) {
            $sheet->setCellValue('A' . $row, $ev->employee?->employee_code ?? '-');
            $sheet->setCellValue('B' . $row, $ev->employee?->name ?? 'Unknown');
            $sheet->setCellValue('C' . $row, $ev->employee?->company?->name ?? '-');
            $sheet->setCellValue('D' . $row, $ev->employee?->department?->name ?? '-');
            $sheet->setCellValue('E' . $row, $ev->employee?->designation ?? '-');
            $sheet->setCellValue('F' . $row, ucfirst($ev->cycle_type ?? 'monthly'));
            $sheet->setCellValue('G' . $row, $ev->month);
            $sheet->setCellValue('H' . $row, $ev->year);
            $sheet->setCellValue('I' . $row, $ev->overall_score . '%');
            $sheet->setCellValue('J' . $row, ucfirst(str_replace('_', ' ', $ev->status ?? 'approved')));
            $sheet->setCellValue('K' . $row, $ev->increment_recommended ? CurrencyService::format($ev->increment_recommended, $currencyCompanyId) : '-');
            $sheet->setCellValue('L' . $row, $ev->promotion_recommended ? 'Yes' : 'No');
            $sheet->setCellValue('M' . $row, $ev->recommended_designation ?? '-');
            $sheet->setCellValue('N' . $row, $ev->pip_required ? 'Yes (Under Watch)' : 'No');
            $sheet->setCellValue('O' . $row, $ev->evaluator?->name ?? 'HR/System');
            $sheet->setCellValue('P' . $row, $ev->employee_acknowledged_at ? $ev->employee_acknowledged_at->format('d M Y') : 'Pending');
            $sheet->setCellValue('Q' . $row, $ev->approver?->name ?? '-');
            $row++;
        }

        foreach (range(1, count($headers)) as $col) {
            $sheet->getColumnDimensionByColumn($col)->setAutoSize(true);
        }

        $fileName = 'performance_appraisal_report_' . now()->format('YmdHis') . '.xlsx';
        return $this->downloadSpreadsheetResponse($spreadsheet, $fileName);
    }

    /**
     * Expense Reports & Analytics Suite (Section 3.3)
     */
    public function expense(Request $request)
    {
        $year = (int) $request->query('year', now()->year);
        $month = $request->query('month');
        $companyId = $request->query('company_id');
        $categoryId = $request->query('category_id');
        $departmentId = $request->query('department_id');
        $status = $request->query('status');
        $reportType = $request->query('report_type', 'all'); // employee, department, category, pending, rejected, reimbursement, violations, trend, project

        $user = auth()->user();
        $query = ExpenseClaim::with(['employee.company', 'employee.department', 'category', 'manager', 'financeReviewer', 'payer', 'salaryPosting'])
            ->whereYear('expense_date', $year);

        if ($month) {
            $query->whereMonth('expense_date', (int) $month);
        }

        if (!$user->isAdmin()) {
            $companyIds = $user->getAssignedCompanyIds()->all();
            if (!empty($companyIds)) {
                $query->whereHas('employee', function ($q) use ($companyIds) {
                    $q->whereIn('company_id', $companyIds);
                });
            } else {
                $query->whereRaw('1 = 0');
            }
        } elseif (!empty($companyId)) {
            $companyIds = is_array($companyId) ? $companyId : explode(',', $companyId);
            $companyIds = array_filter($companyIds);
            if (!empty($companyIds)) {
                $query->whereHas('employee', function ($q) use ($companyIds) {
                    $q->whereIn('company_id', $companyIds);
                });
            }
        }

        if ($categoryId) {
            $query->where('expense_category_id', $categoryId);
        }

        if ($departmentId) {
            $query->where('department_id', $departmentId);
        }

        if ($status) {
            $query->where('status', $status);
        }

        $allClaims = $query->latest('expense_date')->get();

        // 1. Employee-wise aggregation
        $employeeWise = $allClaims->groupBy('employee_id')->map(function ($items) {
            $first = $items->first();
            return [
                'employee_id' => $first->employee_id,
                'employee_name' => $first->employee?->name ?? 'Unknown',
                'employee_code' => $first->employee?->employee_code ?? '-',
                'department' => $first->employee?->department?->name ?? 'General',
                'total_claims' => $items->count(),
                'total_amount' => (float) $items->sum('amount'),
                'approved_amount' => (float) $items->whereIn('status', ['finance_approved', 'paid'])->sum('amount'),
                'paid_amount' => (float) $items->whereIn('reimbursement_status', ['paid', 'included_in_payroll'])->sum('amount'),
            ];
        })->values();

        // 2. Department & Cost-Centre breakdown
        $departmentWise = $allClaims->groupBy(function ($item) {
            return $item->department?->name ?? 'General';
        })->map(function ($items, $deptName) {
            return [
                'department_name' => $deptName,
                'total_claims' => $items->count(),
                'total_amount' => (float) $items->sum('amount'),
                'cost_centres' => $items->pluck('cost_center')->filter()->unique()->values(),
            ];
        })->values();

        // 3. Category-wise expense distribution
        $categoryWise = $allClaims->groupBy(function ($item) {
            return $item->category?->name ?? 'Uncategorized';
        })->map(function ($items, $catName) {
            return [
                'category_name' => $catName,
                'total_claims' => $items->count(),
                'total_amount' => (float) $items->sum('amount'),
                'avg_claim' => $items->count() > 0 ? round($items->avg('amount'), 2) : 0,
            ];
        })->values();

        // 4. Monthly Trend (12 Months of selected year)
        $monthlyTrend = [];
        for ($m = 1; $m <= 12; $m++) {
            $monthClaims = $allClaims->filter(fn($c) => (int) Carbon::parse($c->expense_date)->format('n') === $m);
            $monthlyTrend[] = [
                'month' => $m,
                'month_name' => date('M', mktime(0, 0, 0, $m, 1)),
                'total_amount' => (float) $monthClaims->sum('amount'),
                'paid_amount' => (float) $monthClaims->whereIn('reimbursement_status', ['paid', 'included_in_payroll'])->sum('amount'),
                'count' => $monthClaims->count(),
            ];
        }

        // 5. Project-wise aggregation
        $projectWise = $allClaims->filter(fn($c) => !empty($c->project_name))->groupBy('project_name')->map(function ($items, $projName) {
            return [
                'project_name' => $projName,
                'total_claims' => $items->count(),
                'total_amount' => (float) $items->sum('amount'),
            ];
        })->values();

        // Summary KPI Metrics
        $summary = [
            'total_claims' => $allClaims->count(),
            'total_claimed_amount' => (float) $allClaims->sum('amount'),
            'total_tax_amount' => (float) $allClaims->sum('tax_amount'),
            'pending_manager_approval' => $allClaims->where('status', 'submitted')->count(),
            'pending_finance_review' => $allClaims->where('status', 'manager_approved')->count(),
            'approved_pending_payment' => (float) $allClaims->where('status', 'finance_approved')->where('reimbursement_status', 'pending')->sum('amount'),
            'total_reimbursed' => (float) $allClaims->whereIn('reimbursement_status', ['paid', 'included_in_payroll'])->sum('amount'),
            'payroll_reimbursements' => (float) $allClaims->where('reimbursement_method', 'payroll')->whereIn('reimbursement_status', ['paid', 'included_in_payroll'])->sum('amount'),
            'direct_payments' => (float) $allClaims->where('reimbursement_method', 'direct_payment')->where('reimbursement_status', 'paid')->sum('amount'),
            'rejected_claims_count' => $allClaims->where('status', 'rejected')->count(),
            'returned_claims_count' => $allClaims->where('status', 'returned_to_employee')->count(),
            'policy_violations_count' => $allClaims->where('policy_violation_flag', true)->count(),
        ];

        $compQuery = Company::orderBy('name');
        if (!$user->isAdmin()) {
            $assignedIds = $user->getAssignedCompanyIds();
            if ($assignedIds->isNotEmpty()) {
                $compQuery->whereIn('id', $assignedIds);
            } else {
                $compQuery->whereRaw('1 = 0');
            }
        }

        return Inertia::render('Reports/Expense', [
            'claims' => $allClaims,
            'summary' => $summary,
            'employeeWise' => $employeeWise,
            'departmentWise' => $departmentWise,
            'categoryWise' => $categoryWise,
            'monthlyTrend' => $monthlyTrend,
            'projectWise' => $projectWise,
            'year' => $year,
            'month' => $month ? (int) $month : null,
            'companyId' => $companyId,
            'categoryId' => $categoryId ? (int) $categoryId : null,
            'status' => $status,
            'reportType' => $reportType,
            'companies' => $compQuery->get(['id', 'name']),
            'categories' => ExpenseCategory::active()->orderBy('name')->get(['id', 'name']),
            'departments' => Department::orderBy('name')->get(['id', 'name']),
        ]);
    }

    public function expenseExportPdf(Request $request)
    {
        $year = (int) $request->query('year', now()->year);
        $month = $request->query('month');
        $companyId = $request->query('company_id');

        $user = auth()->user();
        $query = ExpenseClaim::with(['employee.company', 'employee.department', 'category', 'manager', 'financeReviewer'])
            ->whereYear('expense_date', $year);

        if ($month) {
            $query->whereMonth('expense_date', (int) $month);
        }

        if (!$user->isAdmin()) {
            $companyIds = $user->getAssignedCompanyIds()->all();
            if (!empty($companyIds)) {
                $query->whereHas('employee', function ($q) use ($companyIds) {
                    $q->whereIn('company_id', $companyIds);
                });
            } else {
                $query->whereRaw('1 = 0');
            }
        } elseif (!empty($companyId)) {
            $companyIds = is_array($companyId) ? $companyId : explode(',', $companyId);
            $companyIds = array_filter($companyIds);
            if (!empty($companyIds)) {
                $query->whereHas('employee', function ($q) use ($companyIds) {
                    $q->whereIn('company_id', $companyIds);
                });
            }
        }

        $claims = $query->latest('expense_date')->get();

        $summary = [
            'total_claims' => $claims->count(),
            'total_amount' => (float) $claims->sum('amount'),
            'total_reimbursed' => (float) $claims->whereIn('reimbursement_status', ['paid', 'included_in_payroll'])->sum('amount'),
            'pending_approval' => $claims->whereIn('status', ['submitted', 'manager_approved'])->count(),
            'violations_count' => $claims->where('policy_violation_flag', true)->count(),
        ];

        $currencyCompanyId = $this->resolveCurrencyCompanyId($companyId);

        $pdf = Pdf::loadView('reports.expense', [
            'claims' => $claims,
            'summary' => $summary,
            'month' => $month,
            'year' => $year,
            'settings' => $this->getReportSettings(),
            'currencyCode' => CurrencyService::code($currencyCompanyId),
            'currencySymbol' => CurrencyService::symbol($currencyCompanyId),
            'currencyLabel' => CurrencyService::label($currencyCompanyId),
        ]);

        return $pdf->download('employee_expense_report_' . $year . ($month ? '_' . $month : '') . '.pdf');
    }

    public function expenseExportExcel(Request $request)
    {
        $year = (int) $request->query('year', now()->year);
        $month = $request->query('month');
        $companyId = $request->query('company_id');

        $user = auth()->user();
        $query = ExpenseClaim::with(['employee.company', 'employee.department', 'category', 'manager', 'financeReviewer', 'payer'])
            ->whereYear('expense_date', $year);

        if ($month) {
            $query->whereMonth('expense_date', (int) $month);
        }

        if (!$user->isAdmin()) {
            $companyIds = $user->getAssignedCompanyIds()->all();
            if (!empty($companyIds)) {
                $query->whereHas('employee', function ($q) use ($companyIds) {
                    $q->whereIn('company_id', $companyIds);
                });
            } else {
                $query->whereRaw('1 = 0');
            }
        } elseif (!empty($companyId)) {
            $companyIds = is_array($companyId) ? $companyId : explode(',', $companyId);
            $companyIds = array_filter($companyIds);
            if (!empty($companyIds)) {
                $query->whereHas('employee', function ($q) use ($companyIds) {
                    $q->whereIn('company_id', $companyIds);
                });
            }
        }

        $claims = $query->latest('expense_date')->get();

        $spreadsheet = new Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle('Employee Expense Report');

        $currencyCompanyId = $this->resolveCurrencyCompanyId($companyId);
        $currencyLabel = CurrencyService::label($currencyCompanyId);
        $headers = [
            'Claim Number',
            'Employee Code',
            'Employee Name',
            'Branch / Company',
            'Department',
            'Expense Date',
            'Category',
            'Amount (' . $currencyLabel . ')',
            'Tax (' . $currencyLabel . ')',
            'Vendor',
            'Business Purpose',
            'Cost Centre',
            'Project',
            'Payment Method',
            'Status',
            'Reimbursement Method',
            'Reimbursement Status',
            'Payment Reference',
            'Policy Violation Flag',
            'Violation Reason'
        ];

        foreach ($headers as $key => $header) {
            $colLetter = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($key + 1);
            $sheet->setCellValue($colLetter . '1', $header);
            $sheet->getStyle($colLetter . '1')->getFont()->setBold(true);
            $sheet->getStyle($colLetter . '1')->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setARGB('FF0F172A');
            $sheet->getStyle($colLetter . '1')->getFont()->getColor()->setARGB('FFFFFFFF');
        }

        $row = 2;
        foreach ($claims as $cl) {
            $sheet->setCellValue('A' . $row, $cl->claim_number);
            $sheet->setCellValue('B' . $row, $cl->employee?->employee_code ?? '-');
            $sheet->setCellValue('C' . $row, $cl->employee?->name ?? 'Unknown');
            $sheet->setCellValue('D' . $row, $cl->employee?->company?->name ?? '-');
            $sheet->setCellValue('E' . $row, $cl->employee?->department?->name ?? '-');
            $sheet->setCellValue('F' . $row, $cl->expense_date ? $cl->expense_date->format('Y-m-d') : '-');
            $sheet->setCellValue('G' . $row, $cl->category?->name ?? 'Other');
            $sheet->setCellValue('H' . $row, CurrencyService::format($cl->amount, $currencyCompanyId));
            $sheet->setCellValue('I' . $row, CurrencyService::format($cl->tax_amount, $currencyCompanyId));
            $sheet->setCellValue('J' . $row, $cl->vendor_name ?? '-');
            $sheet->setCellValue('K' . $row, $cl->business_purpose);
            $sheet->setCellValue('L' . $row, $cl->cost_center ?? '-');
            $sheet->setCellValue('M' . $row, $cl->project_name ?? '-');
            $sheet->setCellValue('N' . $row, ucfirst(str_replace('_', ' ', $cl->payment_method)));
            $sheet->setCellValue('O' . $row, ucfirst(str_replace('_', ' ', $cl->status)));
            $sheet->setCellValue('P' . $row, ucfirst(str_replace('_', ' ', $cl->reimbursement_method)));
            $sheet->setCellValue('Q' . $row, ucfirst(str_replace('_', ' ', $cl->reimbursement_status)));
            $sheet->setCellValue('R' . $row, $cl->payment_reference ?? '-');
            $sheet->setCellValue('S' . $row, $cl->policy_violation_flag ? 'YES' : 'NO');
            $sheet->setCellValue('T' . $row, $cl->violation_reason ?? '-');
            $row++;
        }

        foreach (range(1, count($headers)) as $col) {
            $sheet->getColumnDimensionByColumn($col)->setAutoSize(true);
        }

        $fileName = 'employee_expense_claims_' . now()->format('YmdHis') . '.xlsx';
        return $this->downloadSpreadsheetResponse($spreadsheet, $fileName);
    }

    // ─── Offboarding Report ──────────────────────────────────────────────────────

    public function offboarding(Request $request)
    {
        $user = auth()->user();
        $year = (int) $request->query('year', now()->year);
        $status = $request->query('status', '');
        $reason = $request->query('reason', '');
        $company = $request->query('company_id', '');

        $query = OffboardingRequest::with([
            'employee.company',
            'employee.department',
            'tasks',
            'exitInterview',
        ])->whereYear('proposed_last_working_day', $year);

        if (!$user->isAdmin()) {
            $assignedIds = $user->getAssignedCompanyIds();
            if ($assignedIds->isNotEmpty()) {
                $query->whereHas('employee', fn($q) => $q->whereIn('company_id', $assignedIds));
            } else {
                $query->whereRaw('1 = 0');
            }
        } elseif ($company) {
            $query->byCompany($company);
        }

        if ($status)
            $query->where('status', $status);
        if ($reason)
            $query->where('separation_reason', $reason);

        $all = $query->latest('proposed_last_working_day')->get();

        // Upcoming separations (next 30 days)
        $upcoming = $all->filter(
            fn($r) =>
                in_array($r->status, ['approved', 'in_progress', 'clearance_pending']) &&
                $r->proposed_last_working_day->gte(now()) &&
                $r->proposed_last_working_day->lte(now()->addDays(30))
        )->values();

        // Pending tasks by role
        $pendingTasksByRole = OffboardingTask::whereHas(
            'offboardingRequest',
            fn($q) =>
                $q->whereNotIn('status', ['completed', 'cancelled'])
        )->where('status', 'pending')
            ->selectRaw('assigned_role, count(*) as count')
            ->groupBy('assigned_role')
            ->pluck('count', 'assigned_role');

        // Reason distribution
        $byReason = $all->groupBy('separation_reason')->map(fn($group) => $group->count())->sortDesc();

        // Monthly trend
        $monthlyTrend = [];
        for ($m = 1; $m <= 12; $m++) {
            $monthlyTrend[] = [
                'month' => $m,
                'month_name' => date('M', mktime(0, 0, 0, $m, 1)),
                'total' => $all->filter(function ($r) use ($m) {
                    $d = $r->proposed_last_working_day ? Carbon::parse($r->proposed_last_working_day) : null;
                    return $d && (int) $d->format('n') === $m;
                })->count(),
                'completed' => $all->filter(function ($r) use ($m) {
                    $d = $r->proposed_last_working_day ? Carbon::parse($r->proposed_last_working_day) : null;
                    return $d && (int) $d->format('n') === $m && $r->status === 'completed';
                })->count(),
            ];
        }

        // Exit interview stats
        $exitInterviews = $all->filter(fn($r) => $r->exitInterview)->map(fn($r) => $r->exitInterview);
        $avgRatings = [
            'job_satisfaction' => $exitInterviews->avg('job_satisfaction_rating'),
            'management' => $exitInterviews->avg('management_rating'),
            'work_environment' => $exitInterviews->avg('work_environment_rating'),
            'compensation' => $exitInterviews->avg('compensation_rating'),
            'growth_opportunity' => $exitInterviews->avg('growth_opportunity_rating'),
        ];
        $rehireEligibleCount = $exitInterviews->where('rehire_eligible', true)->count();

        $summary = [
            'total' => $all->count(),
            'completed' => $all->where('status', 'completed')->count(),
            'in_progress' => $all->whereIn('status', ['approved', 'in_progress', 'clearance_pending', 'exit_interview_pending', 'settlement_pending'])->count(),
            'pending_approval' => $all->where('status', 'pending_approval')->count(),
            'upcoming_30' => $upcoming->count(),
            'exit_interviews' => $exitInterviews->count(),
            'rehire_eligible' => $rehireEligibleCount,
        ];

        $companies = $user->role === 'admin'
            ? Company::orderBy('name')->get(['id', 'name'])
            : collect();

        return Inertia::render('Reports/Offboarding', [
            'requests' => $all,
            'upcoming' => $upcoming,
            'summary' => $summary,
            'byReason' => $byReason,
            'monthlyTrend' => $monthlyTrend,
            'pendingTasksByRole' => $pendingTasksByRole,
            'avgRatings' => $avgRatings,
            'year' => $year,
            'status' => $status,
            'reason' => $reason,
            'companies' => $companies,
        ]);
    }

    public function offboardingExportExcel(Request $request)
    {
        $user = auth()->user();
        $year = (int) $request->query('year', now()->year);
        $status = $request->query('status', '');
        $reason = $request->query('reason', '');
        $company = $request->query('company_id', '');

        $query = OffboardingRequest::with([
            'employee.company',
            'employee.department',
            'tasks',
            'exitInterview',
        ])->whereYear('proposed_last_working_day', $year);

        if (!$user->isAdmin()) {
            $assignedIds = $user->getAssignedCompanyIds();
            if ($assignedIds->isNotEmpty()) {
                $query->whereHas('employee', fn($q) => $q->whereIn('company_id', $assignedIds));
            } else {
                $query->whereRaw('1 = 0');
            }
        } elseif ($company) {
            $query->byCompany($company);
        }

        if ($status) $query->where('status', $status);
        if ($reason) $query->where('separation_reason', $reason);

        $all = $query->latest('proposed_last_working_day')->get();

        $spreadsheet = new Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle('Offboarding Report');

        $currencyCompanyId = $this->resolveCurrencyCompanyId($company);
        $currencyCode = CurrencyService::code($currencyCompanyId);
        $headers = [
            'Employee Code',
            'Employee Name',
            'Company / Branch',
            'Department',
            'Designation',
            'Separation Reason',
            'Last Working Day',
            'Notice Pay Applicable',
            'Notice Pay Amount (' . $currencyCode . ')',
            'Status',
            'Clearance Completed',
            'Exit Interview Done',
            'Net Settlement (' . $currencyCode . ')',
            'Completed Date'
        ];

        foreach ($headers as $key => $header) {
            $colLetter = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($key + 1);
            $sheet->setCellValue($colLetter . '1', $header);
            $sheet->getStyle($colLetter . '1')->getFont()->setBold(true);
            $sheet->getStyle($colLetter . '1')->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setARGB('FF0F172A');
            $sheet->getStyle($colLetter . '1')->getFont()->getColor()->setARGB('FFFFFFFF');
        }

        $row = 2;
        foreach ($all as $req) {
            $sheet->setCellValue('A' . $row, $req->employee?->employee_code ?? '-');
            $sheet->setCellValue('B' . $row, $req->employee?->name ?? 'Unknown');
            $sheet->setCellValue('C' . $row, $req->employee?->company?->name ?? '-');
            $sheet->setCellValue('D' . $row, $req->employee?->department?->name ?? '-');
            $sheet->setCellValue('E' . $row, $req->employee?->designation ?? '-');
            $sheet->setCellValue('F' . $row, ucfirst(str_replace('_', ' ', $req->separation_reason)));
            $sheet->setCellValue('G' . $row, $req->proposed_last_working_day ? $req->proposed_last_working_day->format('Y-m-d') : '-');
            $sheet->setCellValue('H' . $row, $req->notice_pay_applicable ? 'Yes' : 'No');
            $sheet->setCellValue('I' . $row, $req->notice_pay_amount ? CurrencyService::format($req->notice_pay_amount, $currencyCompanyId) : '-');
            $sheet->setCellValue('J' . $row, ucfirst(str_replace('_', ' ', $req->status)));
            $sheet->setCellValue('K' . $row, $req->clearance_completed_at ? 'Yes (' . $req->clearance_completed_at->format('Y-m-d') . ')' : 'Pending');
            $sheet->setCellValue('L' . $row, $req->exitInterview ? 'Yes' : 'No');
            $sheet->setCellValue('M' . $row, $req->net_settlement_amount !== null ? CurrencyService::format($req->net_settlement_amount, $currencyCompanyId) : '-');
            $sheet->setCellValue('N' . $row, $req->completed_at ? $req->completed_at->format('Y-m-d') : '-');
            $row++;
        }

        foreach (range(1, count($headers)) as $col) {
            $sheet->getColumnDimensionByColumn($col)->setAutoSize(true);
        }

        $fileName = 'offboarding_report_' . now()->format('YmdHis') . '.xlsx';
        return $this->downloadSpreadsheetResponse($spreadsheet, $fileName);
    }
}

