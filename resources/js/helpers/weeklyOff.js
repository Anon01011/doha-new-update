export const WEEK_DAYS = [
    'Sunday',
    'Monday',
    'Tuesday',
    'Wednesday',
    'Thursday',
    'Friday',
    'Saturday',
];

function normalizeDateOnly(value) {
    if (!value) return '';
    return String(value).slice(0, 10);
}

/**
 * Resolve all active weekly off day names for an employee on a given YYYY-MM-DD date.
 * Collects every staff-wise record sharing the latest effective_date <= dateStr;
 * falls back to branch weekly_off_days when no eligible staff-wise record exists.
 */
export function getEmployeeWeeklyOffDays(employee, dateStr) {
    if (!employee) return [];
    const targetDate = normalizeDateOnly(dateStr) || new Date().toLocaleDateString('en-CA');

    const staffOffs = employee.weekly_offs || employee.weeklyOffs || [];
    if (Array.isArray(staffOffs) && staffOffs.length > 0) {
        const eligible = staffOffs
            .map((w) => ({
                day: w.weekly_off_day,
                effectiveDate: normalizeDateOnly(w.effective_date),
            }))
            .filter((w) => w.effectiveDate && w.effectiveDate <= targetDate && w.day);

        if (eligible.length > 0) {
            const latestDate = eligible.reduce(
                (max, item) => (item.effectiveDate > max ? item.effectiveDate : max),
                eligible[0].effectiveDate,
            );
            return Array.from(
                new Set(eligible.filter((item) => item.effectiveDate === latestDate).map((item) => item.day)),
            );
        }
    }

    const branchOffs = employee.company?.weekly_off_days;
    return Array.isArray(branchOffs) ? branchOffs : [];
}

/**
 * Determine whether a specific date is a weekly off for an employee (supports multi-day offs).
 */
export function isEmployeeWeeklyOff(employee, dateStr, dayNameOverride = null) {
    if (!employee || !dateStr) return false;

    let dayName = dayNameOverride;
    if (!dayName) {
        const parsed = new Date(`${normalizeDateOnly(dateStr)}T00:00:00`);
        if (Number.isNaN(parsed.getTime())) return false;
        dayName = parsed.toLocaleDateString('en-US', { weekday: 'long' });
    }

    return getEmployeeWeeklyOffDays(employee, dateStr).includes(dayName);
}
