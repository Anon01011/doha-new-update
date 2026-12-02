<?php

namespace App\Services;

use App\Models\Setting;
use Carbon\Carbon;
use Illuminate\Support\Facades\Schema;

class ShiftTimingService
{
    public const SHIFT_DEFINITIONS = [
        'morning' => [
            'name'          => 'Morning Shift',
            'type'          => 'Morning',
            'start_default' => '06:00',
            'end_default'   => '14:00',
        ],
        'evening' => [
            'name'          => 'Evening Shift',
            'type'          => 'Evening',
            'start_default' => '14:00',
            'end_default'   => '22:00',
        ],
        'night' => [
            'name'          => 'Night Shift',
            'type'          => 'Night',
            'start_default' => '22:00',
            'end_default'   => '06:00',
        ],
        'full_day' => [
            'name'          => 'Full Day',
            'type'          => 'Full Day',
            'start_default' => '08:00',
            'end_default'   => '17:00',
        ],
        'half_day' => [
            'name'          => 'Half Day',
            'type'          => 'Half Day',
            'start_default' => '08:00',
            'end_default'   => '12:00',
        ],
    ];

    /**
     * Return all setting keys managed for shift timings.
     *
     * @return array<int, string>
     */
    public static function settingKeys(): array
    {
        $keys = [];
        foreach (array_keys(self::SHIFT_DEFINITIONS) as $key) {
            $keys[] = "shift_{$key}_start";
            $keys[] = "shift_{$key}_end";
        }
        return $keys;
    }

    /**
     * Shared validation rules for shift timing fields.
     *
     * @return array<string, string>
     */
    public static function validationRules(): array
    {
        $rules = [];
        foreach (self::settingKeys() as $key) {
            $rules[$key] = 'nullable|date_format:H:i';
        }
        return $rules;
    }

    /**
     * Format start and end time (H:i) to standard 12-hour AM/PM range.
     */
    public static function formatShiftTimeRange(?string $startTime, ?string $endTime): string
    {
        if (empty($startTime) || empty($endTime)) {
            return '';
        }

        try {
            $startClean = trim(substr($startTime, 0, 5));
            $startFormatted = Carbon::createFromFormat('H:i', $startClean)->format('g:i A');
        } catch (\Throwable $e) {
            $startFormatted = $startTime;
        }

        try {
            $endClean = trim(substr($endTime, 0, 5));
            $endFormatted = Carbon::createFromFormat('H:i', $endClean)->format('g:i A');
        } catch (\Throwable $e) {
            $endFormatted = $endTime;
        }

        return "{$startFormatted} - {$endFormatted}";
    }

    /**
     * Return default hardcoded shift timing key-value map.
     *
     * @return array<string, string>
     */
    public static function defaultTimings(): array
    {
        $defaults = [];
        foreach (self::SHIFT_DEFINITIONS as $key => $meta) {
            $defaults["shift_{$key}_start"] = $meta['start_default'];
            $defaults["shift_{$key}_end"] = $meta['end_default'];
        }
        return $defaults;
    }

    /**
     * Get global attendance shift timings (company_id = null) with defaults filled in.
     *
     * @return array<string, string>
     */
    public static function getGlobalShiftSettings(): array
    {
        $timings = [];
        foreach (self::SHIFT_DEFINITIONS as $key => $meta) {
            $start = Setting::get("shift_{$key}_start", $meta['start_default'], null);
            $end = Setting::get("shift_{$key}_end", $meta['end_default'], null);
            $timings["shift_{$key}_start"] = $start ?: $meta['start_default'];
            $timings["shift_{$key}_end"] = $end ?: $meta['end_default'];
        }
        return $timings;
    }

    /**
     * Check whether a branch has custom shift timing overrides saved in settings.
     */
    public static function branchHasCustomShifts(?int $companyId): bool
    {
        if (!$companyId) {
            return false;
        }

        $query = Setting::where('company_id', $companyId)
            ->whereIn('key', self::settingKeys());

        if (Schema::hasColumn('settings', 'department_id')) {
            $query->whereNull('department_id');
        }

        return $query->exists();
    }

    /**
     * Get full branch shift configuration including custom flag, effective values, and global fallback values.
     *
     * @return array{use_custom_shifts: bool, timings: array<string, string>, global_timings: array<string, string>}
     */
    public static function getBranchShiftConfig(?int $companyId): array
    {
        $globalTimings = self::getGlobalShiftSettings();
        $hasCustom = self::branchHasCustomShifts($companyId);

        $timings = [];
        foreach (self::SHIFT_DEFINITIONS as $key => $meta) {
            $startKey = "shift_{$key}_start";
            $endKey = "shift_{$key}_end";
            $start = $companyId ? Setting::get($startKey, $globalTimings[$startKey], $companyId) : $globalTimings[$startKey];
            $end = $companyId ? Setting::get($endKey, $globalTimings[$endKey], $companyId) : $globalTimings[$endKey];

            $timings[$startKey] = $start ?: $globalTimings[$startKey];
            $timings[$endKey] = $end ?: $globalTimings[$endKey];
        }

        return [
            'use_custom_shifts' => $hasCustom,
            'timings' => $timings,
            'global_timings' => $globalTimings,
        ];
    }

    /**
     * Save or reset shift timings for a specific branch (or globally when $companyId is null).
     */
    public static function saveShiftTimings(?int $companyId, bool $useCustom, array $input): void
    {
        if ($companyId !== null && !$useCustom) {
            self::clearBranchShiftTimings($companyId);
            return;
        }

        $fallback = $companyId === null ? self::defaultTimings() : self::getGlobalShiftSettings();

        foreach (self::settingKeys() as $key) {
            $value = $input[$key] ?? null;
            if ($value === null || $value === '') {
                $value = $fallback[$key] ?? null;
            }
            if ($value !== null && $value !== '') {
                Setting::set($key, $value, 'attendance', 'string', $companyId);
            }
        }
    }

    /**
     * Remove branch-level shift timing overrides so the branch inherits Global Attendance Settings.
     */
    public static function clearBranchShiftTimings(int $companyId): void
    {
        $keys = self::settingKeys();
        $query = Setting::where('company_id', $companyId)
            ->whereIn('key', $keys);

        if (Schema::hasColumn('settings', 'department_id')) {
            $query->whereNull('department_id');
        }

        $query->delete();

        foreach ($keys as $key) {
            Setting::flushCacheForKey($key, $companyId);
        }
    }

    /**
     * Retrieve configurable shift templates dynamically for a branch (falls back to global defaults).
     *
     * @return array<string, array<string, string>>
     */
    public static function getTemplates(?int $companyId = null): array
    {
        $hasBranchOverrides = self::branchHasCustomShifts($companyId);
        $templates = [];

        foreach (self::SHIFT_DEFINITIONS as $key => $meta) {
            $start = Setting::get("shift_{$key}_start", $meta['start_default'], $companyId) ?: $meta['start_default'];
            $end = Setting::get("shift_{$key}_end", $meta['end_default'], $companyId) ?: $meta['end_default'];
            $timeRange = self::formatShiftTimeRange($start, $end);

            $templates[$key] = [
                'name'       => $meta['name'],
                'time'       => $timeRange,
                'start_time' => $start,
                'end_time'   => $end,
                'type'       => $meta['type'],
                'source'     => $hasBranchOverrides ? 'branch' : 'global',
            ];
        }

        $templates['custom'] = [
            'name'       => 'Custom',
            'time'       => '',
            'start_time' => '',
            'end_time'   => '',
            'type'       => '',
            'source'     => 'custom',
        ];

        return $templates;
    }
}
