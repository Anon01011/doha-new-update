<?php

namespace App\Services;

use App\Models\Company;
use App\Models\Employee;
use App\Models\EmployeeWeeklyOff;
use App\Models\Setting;
use App\Models\ShiftRoster;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class WeeklyOffService
{
    public const VALID_DAYS = ['Sunday', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday'];

    /**
     * Normalize a day-name array into unique valid day strings.
     */
    public function normalizeDays($days): array
    {
        if (!is_array($days)) {
            return [];
        }

        $filtered = array_filter($days, fn($d) => is_string($d) && in_array($d, self::VALID_DAYS, true));
        return array_values(array_unique($filtered));
    }

    /**
     * Bulk assign, update, or clear staff-wise weekly offs inside a transaction.
     *
     * @param  array<int, int>  $employeeIds
     * @param  array<int, string>  $days
     * @param  string|null  $effectiveDate
     * @param  string  $mode  upsert_date|replace_all|clear_to_default
     * @return array{created: int, updated: int, removed: int, days: array<int, string>, effective_date: string|null}
     */
    public function applyBulkWeeklyOffs(
        array $employeeIds,
        array $days,
        ?string $effectiveDate,
        string $mode = 'upsert_date'
    ): array {
        $employeeIds = array_values(array_unique(array_filter(array_map('intval', $employeeIds))));
        $selectedDays = $this->normalizeDays($days);
        $normalizedDate = ($mode !== 'clear_to_default' && $effectiveDate)
            ? Carbon::parse($effectiveDate)->toDateString()
            : null;

        if (empty($employeeIds)) {
            return [
                'created' => 0,
                'updated' => 0,
                'removed' => 0,
                'days' => $selectedDays,
                'effective_date' => $normalizedDate,
            ];
        }

        $stats = DB::transaction(function () use ($employeeIds, $selectedDays, $normalizedDate, $mode) {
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
                            'effective_date' => $normalizedDate,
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
                    ->whereDate('effective_date', $normalizedDate)
                    ->get();

                $existingDays = $existingRows->pluck('weekly_off_day')->all();
                $hadRowsOnDate = $existingRows->isNotEmpty();

                $toDeleteIds = $existingRows
                    ->filter(fn($row) => !in_array($row->weekly_off_day, $selectedDays, true))
                    ->pluck('id')
                    ->all();
                if (!empty($toDeleteIds)) {
                    $removed += EmployeeWeeklyOff::whereIn('id', $toDeleteIds)->delete();
                }

                $empCreated = 0;
                foreach ($selectedDays as $day) {
                    if (!in_array($day, $existingDays, true)) {
                        EmployeeWeeklyOff::create([
                            'employee_id'    => $empId,
                            'weekly_off_day' => $day,
                            'effective_date' => $normalizedDate,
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

        return [
            'created' => $stats['created'],
            'updated' => $stats['updated'],
            'removed' => $stats['removed'],
            'days' => $selectedDays,
            'effective_date' => $normalizedDate,
        ];
    }

    /**
     * Resolve configured Attendance Setting `weekend_days` for a branch (falling back to global).
     */
    public function getWeekendDaysSetting(?int $companyId = null): array
    {
        $map = $this->getAllWeekendSettingsMap();

        if ($companyId !== null && array_key_exists((int) $companyId, $map['branches'])) {
            return $map['branches'][(int) $companyId];
        }

        return $map['global'];
    }

    /**
     * Load all Global and Branch `weekend_days` attendance settings in one cached query.
     *
     * @return array{global: string[], branches: array<int, string[]>}
     */
    public function getAllWeekendSettingsMap(): array
    {
        return Cache::remember('settings_all_weekend_days', now()->addHours(24), function () {
            $query = Setting::where('key', 'weekend_days')->whereNull('department_id');
            $rows = $query->get(['company_id', 'type', 'value']);

            $global = [];
            $branches = [];

            foreach ($rows as $row) {
                $val = $row->getValue();
                $normalized = $this->normalizeDays($val);
                if ($row->company_id === null) {
                    $global = $normalized;
                } else {
                    $branches[(int) $row->company_id] = $normalized;
                }
            }

            return [
                'global' => $global,
                'branches' => $branches,
            ];
        });
    }

    /**
     * Resolve non-staff default weekly off days for a company:
     * Priority: Company `weekly_off_days` (if non-empty) > Branch `weekend_days` setting > Global `weekend_days` setting.
     */
    public function resolveDefaultWeekendDays(?Company $company = null, ?array $settingsMap = null): array
    {
        if ($company && !empty($company->weekly_off_days) && is_array($company->weekly_off_days)) {
            $branchDays = $this->normalizeDays($company->weekly_off_days);
            if (!empty($branchDays)) {
                return $branchDays;
            }
        }

        $map = $settingsMap ?? $this->getAllWeekendSettingsMap();
        $companyId = $company?->id ? (int) $company->id : null;

        if ($companyId !== null && array_key_exists($companyId, $map['branches'])) {
            return $map['branches'][$companyId];
        }

        return $map['global'];
    }

    /**
     * Get the resolved weekly off day names for a specific employee on a given date.
     * Priority:
     *   1. Staff-wise weekly offs (all rows sharing latest effective_date <= $date)
     *   2. Branch `weekly_off_days`
     *   3. Branch Attendance Settings `weekend_days`
     *   4. Global Attendance Settings `weekend_days`
     */
    public function getWeeklyOffDaysForEmployee(Employee $employee, $date): array
    {
        $date = Carbon::parse($date);
        $dateStr = $date->toDateString();

        // 1. Check staff-wise weekly offs — collect ALL rows sharing the latest effective_date <= $dateStr
        if ($employee->relationLoaded('weeklyOffs')) {
            $eligibleOffs = $employee->weeklyOffs
                ->filter(fn($w) => $w->effective_date && $w->effective_date->toDateString() <= $dateStr);

            if ($eligibleOffs->isNotEmpty()) {
                $latestEffectiveDate = $eligibleOffs
                    ->map(fn($w) => $w->effective_date->toDateString())
                    ->max();

                return $eligibleOffs
                    ->filter(fn($w) => $w->effective_date->toDateString() === $latestEffectiveDate)
                    ->pluck('weekly_off_day')
                    ->filter()
                    ->unique()
                    ->values()
                    ->all();
            }
        } else {
            $latestEffectiveDate = EmployeeWeeklyOff::where('employee_id', $employee->id)
                ->whereDate('effective_date', '<=', $dateStr)
                ->max('effective_date');

            if ($latestEffectiveDate) {
                $latestDateStr = Carbon::parse($latestEffectiveDate)->toDateString();
                return EmployeeWeeklyOff::where('employee_id', $employee->id)
                    ->whereDate('effective_date', '=', $latestDateStr)
                    ->pluck('weekly_off_day')
                    ->filter()
                    ->unique()
                    ->values()
                    ->all();
            }
        }

        // 2-4. Fallback: Branch `weekly_off_days` -> Branch Attendance Setting -> Global Attendance Setting
        $company = $employee->relationLoaded('company') ? $employee->company : $employee->load('company')->company;
        return $this->resolveDefaultWeekendDays($company);
    }

    /**
     * Check whether a specific date is a weekly off for the given employee.
     * When a ShiftRoster row (or auto-loaded roster for that date) is provided/present,
     * explicit per-roster Weekly Off / Working Day overrides take precedence over master defaults.
     */
    public function isWeeklyOff(Employee $employee, $date, ?ShiftRoster $roster = null, bool $checkRosterOverride = false): bool
    {
        $carbonDate = Carbon::parse($date);

        if ($roster === null && $checkRosterOverride) {
            $roster = $this->findRosterForEmployeeDate($employee->id, $carbonDate);
        }

        if ($roster) {
            if ($roster->isExplicitWeeklyOffOverride()) {
                return true;
            }
            if ($roster->isExplicitWorkingOverride()) {
                return false;
            }
        }

        $dayName = $carbonDate->format('l'); // e.g. "Friday"

        return in_array($dayName, $this->getWeeklyOffDaysForEmployee($employee, $carbonDate), true);
    }

    /**
     * Lookup a ShiftRoster row for a specific employee and calendar date.
     */
    public function findRosterForEmployeeDate(int $employeeId, Carbon $date): ?ShiftRoster
    {
        $weekStart = $date->copy()->startOfWeek(Carbon::MONDAY)->toDateString();
        $dayName = $date->format('l');

        return ShiftRoster::withoutGlobalScope('company')
            ->where('employee_id', $employeeId)
            ->where('week_start', $weekStart)
            ->where('day', $dayName)
            ->first();
    }

    /**
     * Preload ShiftRoster rows across a date range indexed by "{employee_id}_{week_start}_{day}".
     *
     * @param  array<int, int>  $employeeIds
     * @return array<string, ShiftRoster>
     */
    public function buildRosterDateMap(array $employeeIds, $startDate, $endDate): array
    {
        $employeeIds = array_values(array_unique(array_filter(array_map('intval', $employeeIds))));
        if (empty($employeeIds)) {
            return [];
        }

        $minWeekStart = Carbon::parse($startDate)->startOfWeek(Carbon::MONDAY)->toDateString();
        $maxWeekStart = Carbon::parse($endDate)->startOfWeek(Carbon::MONDAY)->toDateString();

        $rosters = ShiftRoster::withoutGlobalScope('company')
            ->whereIn('employee_id', $employeeIds)
            ->whereBetween('week_start', [$minWeekStart, $maxWeekStart])
            ->get();

        $map = [];
        foreach ($rosters as $roster) {
            $ws = is_string($roster->week_start)
                ? substr($roster->week_start, 0, 10)
                : ($roster->week_start ? $roster->week_start->toDateString() : '');
            if ($ws !== '') {
                $map[$roster->employee_id . '_' . $ws . '_' . $roster->day] = $roster;
            }
        }

        return $map;
    }

    /**
     * Resolve the ShiftRoster row for a date from a map returned by buildRosterDateMap().
     *
     * @param  array<string, ShiftRoster>  $rosterDateMap
     */
    public function getRosterFromDateMap(int $employeeId, $date, array $rosterDateMap): ?ShiftRoster
    {
        $carbonDate = Carbon::parse($date);
        $ws = $carbonDate->copy()->startOfWeek(Carbon::MONDAY)->toDateString();
        $dayName = $carbonDate->format('l');

        return $rosterDateMap[$employeeId . '_' . $ws . '_' . $dayName] ?? null;
    }

    /**
     * Build a bulk map of weekly off days for many employees.
     * Efficient: loads all staff weekly offs & default weekend settings once, then resolves per-employee.
     *
     * @param Collection $employees — must be eager-loaded with ['weeklyOffs', 'company']
     * @param Carbon $referenceDate  — used to resolve effective weekly offs
     */
    public function buildWeeklyOffMap(Collection $employees, Carbon $referenceDate = null): array
    {
        $map = [];

        $employeeIds = $employees->pluck('id')->toArray();
        $staffOffs = EmployeeWeeklyOff::whereIn('employee_id', $employeeIds)
            ->orderBy('effective_date', 'desc')
            ->get()
            ->groupBy('employee_id');

        $settingsMap = $this->getAllWeekendSettingsMap();

        foreach ($employees as $employee) {
            $map[$employee->id] = [
                'staff_offs' => isset($staffOffs[$employee->id]) ? $staffOffs[$employee->id]->toArray() : [],
                'branch_offs' => $this->resolveDefaultWeekendDays($employee->company, $settingsMap),
            ];
        }

        return $map;
    }

    /**
     * Check whether a given date falls on a weekly off for the given employee,
     * using a pre-built map (for performance in loops), optionally honoring an explicit roster override.
     */
    public function isWeeklyOffFromMap(int $employeeId, $date, array $weeklyOffMap, ?ShiftRoster $roster = null): bool
    {
        if ($roster) {
            if ($roster->isExplicitWeeklyOffOverride()) {
                return true;
            }
            if ($roster->isExplicitWorkingOverride()) {
                return false;
            }
        }

        if (!isset($weeklyOffMap[$employeeId])) {
            return false;
        }

        $carbonDate = Carbon::parse($date);
        $dateStr = $carbonDate->toDateString();
        $dayName = $carbonDate->format('l');

        // 1. Find ALL active staff weekly offs sharing the latest effective_date <= $dateStr
        $staffOffs = $weeklyOffMap[$employeeId]['staff_offs'] ?? [];
        $latestEffectiveDate = null;
        $activeDays = [];

        foreach ($staffOffs as $off) {
            if (empty($off['effective_date'])) {
                continue;
            }
            $effDate = is_string($off['effective_date'])
                ? substr($off['effective_date'], 0, 10)
                : $off['effective_date']->toDateString();

            if ($effDate <= $dateStr) {
                if ($latestEffectiveDate === null || $effDate > $latestEffectiveDate) {
                    $latestEffectiveDate = $effDate;
                    $activeDays = !empty($off['weekly_off_day']) ? [$off['weekly_off_day']] : [];
                } elseif ($effDate === $latestEffectiveDate && !empty($off['weekly_off_day'])) {
                    $activeDays[] = $off['weekly_off_day'];
                }
            }
        }

        if ($latestEffectiveDate !== null) {
            return in_array($dayName, $activeDays, true);
        }

        // 2. Fallback to branch-level weekly off days
        return in_array($dayName, $weeklyOffMap[$employeeId]['branch_offs'] ?? [], true);
    }

    /**
     * Count weekly off days within a date range for a specific employee.
     * Used in payroll to exclude off days from absent deduction.
     * Preloads weeklyOffs & company once (plus roster overrides) to avoid N+1 DB queries across days.
     *
     * @param  array<string, ShiftRoster>|null  $rosterDateMap
     */
    public function countWeeklyOffDaysInRange(Employee $employee, Carbon $startDate, Carbon $endDate, ?array $rosterDateMap = null): int
    {
        $employee->loadMissing(['weeklyOffs', 'company']);
        $rosterMap = $rosterDateMap ?? $this->buildRosterDateMap([$employee->id], $startDate, $endDate);
        $count = 0;
        $current = $startDate->copy();

        while ($current->lte($endDate)) {
            $roster = $this->getRosterFromDateMap($employee->id, $current, $rosterMap);
            if ($this->isWeeklyOff($employee, $current, $roster)) {
                $count++;
            }
            $current->addDay();
        }

        return $count;
    }
}
