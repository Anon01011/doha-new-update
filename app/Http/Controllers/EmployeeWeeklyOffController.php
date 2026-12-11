<?php

namespace App\Http\Controllers;

use App\Models\Employee;
use App\Models\EmployeeWeeklyOff;
use App\Services\EmployeeAuthorizationService;
use App\Services\WeeklyOffService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Carbon\Carbon;

class EmployeeWeeklyOffController extends Controller
{
    private array $validDays = [
        'Sunday', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday'
    ];

    private function assertCanEditWeeklyOff($user, ?Employee $employee = null, string $requiredPermission = 'edit-employees'): void
    {
        if ($requiredPermission === 'manage-bulk-weekly-off') {
            if (!$user->isAdmin() && !$user->hasPermission('manage-bulk-weekly-off')) {
                abort(403, 'Unauthorized. You do not have permission to update bulk weekly off.');
            }
        } elseif (!$user->isAdmin() && !$user->isHR() && !$user->hasPermission('edit-employees')) {
            abort(403, 'Unauthorized.');
        }

        if ($employee && !$user->isAdmin()) {
            $hasAccess = $user->canManageEmployee($employee, 'edit')
                || $user->canAccessCompany($employee->company_id);
            if (!$hasAccess) {
                abort(403, 'Unauthorized. Employee does not belong to your assigned branch.');
            }
        }
    }

    /**
     * Bulk assign/update/clear staff-wise weekly offs (one or more days) for multiple selected employees.
     */
    public function bulkStore(Request $request)
    {
        $user = auth()->user();
        $this->assertCanEditWeeklyOff($user, null, 'manage-bulk-weekly-off');

        $modeInput = $request->input('mode', 'upsert_date');

        $rules = [
            'employee_ids'   => 'required|array|min:1',
            'employee_ids.*' => 'integer|exists:employees,id',
            'mode'           => 'nullable|string|in:upsert_date,replace_all,clear_to_default',
        ];

        if ($modeInput !== 'clear_to_default') {
            $rules['weekly_off_days']   = 'required_without:weekly_off_day|array|min:1';
            $rules['weekly_off_days.*'] = 'required|string|in:' . implode(',', $this->validDays);
            $rules['weekly_off_day']    = 'required_without:weekly_off_days|nullable|string|in:' . implode(',', $this->validDays);
            $rules['effective_date']    = 'required|date';
        } else {
            $rules['effective_date']    = 'nullable|date';
        }

        $validated = $request->validate($rules);

        $employeeIds = array_values(array_unique(array_map('intval', $validated['employee_ids'])));
        $mode = $validated['mode'] ?? 'upsert_date';

        if ($mode !== 'clear_to_default') {
            $rawDays = !empty($validated['weekly_off_days'])
                ? $validated['weekly_off_days']
                : [$validated['weekly_off_day']];
            $selectedDays = array_values(array_unique(array_filter($rawDays)));
            $effectiveDate = Carbon::parse($validated['effective_date'])->toDateString();
        } else {
            $selectedDays = [];
            $effectiveDate = null;
        }

        if (!$user->isAdmin()) {
            $assignedCompanyIds = $user->getAssignedCompanyIds();
            $subordinateIds = EmployeeAuthorizationService::getSubordinateEmployeeIds($user, true);

            $unauthorizedCount = Employee::withoutGlobalScope('company')
                ->whereIn('id', $employeeIds)
                ->where(function ($q) use ($assignedCompanyIds, $subordinateIds) {
                    $q->where(function ($cq) use ($assignedCompanyIds) {
                        $cq->whereNull('company_id');
                        if ($assignedCompanyIds->isNotEmpty()) {
                            $cq->orWhereNotIn('company_id', $assignedCompanyIds);
                        }
                    })->whereDoesntHave('companies', function ($cq) use ($assignedCompanyIds) {
                        $cq->withoutGlobalScope('company')
                            ->whereIn('companies.id', $assignedCompanyIds->isNotEmpty() ? $assignedCompanyIds : [-1]);
                    });
                    if ($subordinateIds->isNotEmpty()) {
                        $q->whereNotIn('id', $subordinateIds);
                    }
                })
                ->count();

            if ($unauthorizedCount > 0) {
                abort(403, 'Unauthorized. One or more selected employees belong to another branch.');
            }
        }

        $stats = DB::transaction(function () use ($employeeIds, $selectedDays, $effectiveDate, $mode) {
            $created = 0;
            $updated = 0;
            $removed = 0;

            if ($mode === 'clear_to_default') {
                $removed = EmployeeWeeklyOff::whereIn('employee_id', $employeeIds)->delete();
                return compact('created', 'updated', 'removed');
            }

            if ($mode === 'replace_all') {
                $removed = EmployeeWeeklyOff::whereIn('employee_id', $employeeIds)->delete();
                foreach ($employeeIds as $empId) {
                    foreach ($selectedDays as $day) {
                        EmployeeWeeklyOff::create([
                            'employee_id'    => $empId,
                            'weekly_off_day' => $day,
                            'effective_date' => $effectiveDate,
                        ]);
                        $created++;
                    }
                    if ($removed > 0) {
                        $updated++;
                    }
                }
                return compact('created', 'updated', 'removed');
            }

            foreach ($employeeIds as $empId) {
                $existingRows = EmployeeWeeklyOff::where('employee_id', $empId)
                    ->whereDate('effective_date', $effectiveDate)
                    ->get();

                $existingDays = $existingRows->pluck('weekly_off_day')->all();
                $hadRowsOnDate = $existingRows->isNotEmpty();

                // Remove days on this effective_date that are no longer selected
                $toDeleteIds = $existingRows
                    ->filter(fn($row) => !in_array($row->weekly_off_day, $selectedDays, true))
                    ->pluck('id')
                    ->all();
                if (!empty($toDeleteIds)) {
                    $removed += EmployeeWeeklyOff::whereIn('id', $toDeleteIds)->delete();
                }

                // Add any newly selected days not yet present on this effective_date
                $empCreated = 0;
                foreach ($selectedDays as $day) {
                    if (!in_array($day, $existingDays, true)) {
                        EmployeeWeeklyOff::create([
                            'employee_id'    => $empId,
                            'weekly_off_day' => $day,
                            'effective_date' => $effectiveDate,
                        ]);
                        $created++;
                        $empCreated++;
                    }
                }

                if ($hadRowsOnDate && (!empty($toDeleteIds) || $empCreated === 0 || count($existingDays) > 0)) {
                    $updated++;
                }
            }

            return compact('created', 'updated', 'removed');
        });

        $total = count($employeeIds);
        if ($mode === 'clear_to_default') {
            return back()->with(
                'success',
                "Cleared individual weekly off overrides for {$total} employee(s) ({$stats['removed']} removed). Branch / Global defaults now apply."
            );
        }

        $daysLabel = implode(', ', $selectedDays);
        return back()->with(
            'success',
            "Weekly off ({$daysLabel}, effective {$effectiveDate}) applied to {$total} employee(s) ({$stats['created']} added, {$stats['updated']} updated)."
        );
    }

    /**
     * List all weekly off records for a given employee.
     */
    public function index(Employee $employee)
    {
        $user = auth()->user();
        $this->assertCanEditWeeklyOff($user, $employee);

        $employee->load(['weeklyOffs', 'company']);

        return response()->json([
            'employee'   => $employee->only(['id', 'name', 'employee_code']),
            'weekly_offs' => $employee->weeklyOffs,
            'branch_weekly_off_days' => $employee->company->weekly_off_days ?? [],
            'effective_default_days' => app(WeeklyOffService::class)->resolveDefaultWeekendDays($employee->company),
        ]);
    }

    /**
     * Store a new staff-wise weekly off record.
     */
    public function store(Request $request, Employee $employee)
    {
        $user = auth()->user();
        $this->assertCanEditWeeklyOff($user, $employee);

        $validated = $request->validate([
            'weekly_off_day' => 'required|string|in:' . implode(',', $this->validDays),
            'effective_date' => 'required|date',
        ]);

        $effectiveDate = Carbon::parse($validated['effective_date'])->toDateString();

        // Prevent duplicate: same day + same effective_date for this employee
        $existing = EmployeeWeeklyOff::where('employee_id', $employee->id)
            ->where('weekly_off_day', $validated['weekly_off_day'])
            ->whereDate('effective_date', $effectiveDate)
            ->first();

        if ($existing) {
            return back()->withErrors(['weekly_off_day' => 'A weekly off record for this day and date already exists.']);
        }

        EmployeeWeeklyOff::create([
            'employee_id'    => $employee->id,
            'weekly_off_day' => $validated['weekly_off_day'],
            'effective_date' => $effectiveDate,
        ]);

        return back()->with('success', 'Weekly off configured successfully.');
    }

    /**
     * Update an existing weekly off record.
     */
    public function update(Request $request, Employee $employee, EmployeeWeeklyOff $weeklyOff)
    {
        $user = auth()->user();
        $this->assertCanEditWeeklyOff($user, $employee);

        if ((int) $weeklyOff->employee_id !== (int) $employee->id) {
            abort(403, 'Record does not belong to this employee.');
        }

        $validated = $request->validate([
            'weekly_off_day' => 'required|string|in:' . implode(',', $this->validDays),
            'effective_date' => 'required|date',
        ]);

        $effectiveDate = Carbon::parse($validated['effective_date'])->toDateString();

        $duplicate = EmployeeWeeklyOff::where('employee_id', $employee->id)
            ->where('weekly_off_day', $validated['weekly_off_day'])
            ->whereDate('effective_date', $effectiveDate)
            ->where('id', '!=', $weeklyOff->id)
            ->exists();

        if ($duplicate) {
            return back()->withErrors(['weekly_off_day' => 'A weekly off record for this day and date already exists.']);
        }

        $weeklyOff->update([
            'weekly_off_day' => $validated['weekly_off_day'],
            'effective_date' => $effectiveDate,
        ]);

        return back()->with('success', 'Weekly off updated successfully.');
    }

    /**
     * Delete a weekly off record.
     */
    public function destroy(Employee $employee, EmployeeWeeklyOff $weeklyOff)
    {
        $user = auth()->user();
        $this->assertCanEditWeeklyOff($user, $employee);

        if ((int) $weeklyOff->employee_id !== (int) $employee->id) {
            abort(403, 'Record does not belong to this employee.');
        }

        $weeklyOff->delete();

        return back()->with('success', 'Weekly off record removed.');
    }
}
