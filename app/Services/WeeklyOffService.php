<?php

namespace App\Services;

use App\Models\Company;
use App\Models\Employee;
use App\Models\EmployeeWeeklyOff;
use App\Models\Setting;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;

class WeeklyOffService
{
    /**
     * Normalize a day-name array into unique valid day strings.
     */
    public function normalizeDays($days): array
    {
        if (!is_array($days)) {
            return [];
        }

        $valid = ['Sunday', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday'];
        $filtered = array_filter($days, fn($d) => is_string($d) && in_array($d, $valid, true));
        return array_values(array_unique($filtered));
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
     */
    public function isWeeklyOff(Employee $employee, $date): bool
    {
        $date = Carbon::parse($date);
        $dayName = $date->format('l'); // e.g. "Friday"

        return in_array($dayName, $this->getWeeklyOffDaysForEmployee($employee, $date));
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
     * using a pre-built map (for performance in loops).
     */
    public function isWeeklyOffFromMap(int $employeeId, $date, array $weeklyOffMap): bool
    {
        if (!isset($weeklyOffMap[$employeeId])) {
            return false;
        }

        $dateStr = Carbon::parse($date)->toDateString();
        $dayName = Carbon::parse($date)->format('l');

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
     * Preloads weeklyOffs & company once to avoid N+1 DB queries across days.
     */
    public function countWeeklyOffDaysInRange(Employee $employee, Carbon $startDate, Carbon $endDate): int
    {
        $employee->loadMissing(['weeklyOffs', 'company']);
        $count = 0;
        $current = $startDate->copy();

        while ($current->lte($endDate)) {
            if ($this->isWeeklyOff($employee, $current)) {
                $count++;
            }
            $current->addDay();
        }

        return $count;
    }
}
